<?php
/**
 * Strains CRUD operations - Performance Optimized
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_Strains class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_Strains {

	/** Cache key prefix */
	const CACHE_PREFIX      = 'adc_strains_';
	const CACHE_VERSION_KEY = 'adc_strains_cache_v';
	const CACHE_EXPIRY      = 3600; // 1 hour

	/** Get versioned cache prefix (works with external object caches like Redis) */
	private static function cache_prefix() {
		$version = (int) get_option( self::CACHE_VERSION_KEY, 1 );
		return self::CACHE_PREFIX . $version . '_';
	}

	/**
	 * Get all strains (with caching for common queries)
	 *
	 * @param array $args Query arguments.
	 * @return array Array of strain rows.
	 */
	public static function get_all( $args = array() ) {
		global $wpdb;
		$table = ADC_DB::table( 'strains' );

		$defaults = array(
			'active_only' => true,
			'category'    => null,
			'search'      => null,
			'min_potency' => null,
			'max_potency' => null,
			'orderby'     => 'name',
			'order'       => 'ASC',
			'limit'       => 0,
			'use_cache'   => true,
		);

		$args = wp_parse_args( $args, $defaults );

		// Allowlist orderby/order to prevent accidental SQL interpolation if usage changes.
		$allowed_orderby = array( 'name', 'psilocybin', 'psilocin', 'sort_order', 'created_at', 'id' );
		if ( ! in_array( $args['orderby'], $allowed_orderby, true ) ) {
			$args['orderby'] = 'name';
		}
		$args['order'] = ( 'DESC' === strtoupper( $args['order'] ) ) ? 'DESC' : 'ASC';

		// Generate deterministic cache key from query params (versioned for object cache compat)
		$cache_key = self::cache_prefix() . 'all_'
			. ( $args['active_only'] ? '1' : '0' ) . '_'
			. ( $args['category'] ?: '-' ) . '_'
			. ( $args['search'] ?: '-' ) . '_'
			. ( null !== $args['min_potency'] ? $args['min_potency'] : '-' ) . '_'
			. ( null !== $args['max_potency'] ? $args['max_potency'] : '-' );
		// Transient keys max 172 chars; truncate if needed
		if ( strlen( $cache_key ) > 170 ) {
			$cache_key = self::CACHE_PREFIX . 'all_' . md5( $cache_key );
		}

		// Try to get from cache (only for active_only queries with default ordering)
		if ( $args['use_cache'] && $args['active_only'] && 0 === $args['limit'] ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$where  = array( '1=1' );
		$values = array();

		if ( $args['active_only'] ) {
			$where[] = 'is_active = 1';
		}

		if ( $args['category'] ) {
			$where[]  = 'category = %s';
			$values[] = $args['category'];
		}

		if ( $args['search'] ) {
			$where[]  = 'name LIKE %s';
			$values[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
		}

		if ( null !== $args['min_potency'] ) {
			$where[]  = '(psilocybin + psilocin) >= %d';
			$values[] = $args['min_potency'];
		}

		if ( null !== $args['max_potency'] ) {
			$where[]  = '(psilocybin + psilocin) <= %d';
			$values[] = $args['max_potency'];
		}

		// Prefix where clauses with table alias
		$where     = array_map(
			function ( $w ) {
				$w = str_replace( 'is_active =', 's.is_active =', $w );
				$w = str_replace( 'category =', 's.category =', $w );
				$w = str_replace( 'name LIKE', 's.name LIKE', $w );
				$w = str_replace( '(psilocybin', '(s.psilocybin', $w );
				$w = str_replace( 'psilocin)', 's.psilocin)', $w );
				return $w;
			},
			$where
		);
		$where_sql = implode( ' AND ', $where );
		$cat_table = ADC_DB::table( 'categories' );

		// Join categories to get sort_order (used by PHP usort below)
		// Note: SQL ORDER BY is redundant with the PHP usort but kept as a fallback
		$sql = "SELECT s.*, COALESCE(c.sort_order, 999) as cat_sort_order 
                FROM $table s 
                LEFT JOIN $cat_table c ON s.category = c.slug 
                WHERE $where_sql";

		if ( $args['limit'] > 0 ) {
			$sql .= ' LIMIT ' . intval( $args['limit'] );
		}

		if ( ! empty( $values ) ) {
			$sql = $wpdb->prepare( $sql, $values );
		}

		$results = $wpdb->get_results( $sql, ARRAY_A );

		// Smart sort: category sort_order first, then base name alpha, then mcg ascending.
		usort(
			$results,
			function ( $a, $b ) {
				// Category order first.
				$cat_a = (int) ( $a['cat_sort_order'] ?? 999 );
				$cat_b = (int) ( $b['cat_sort_order'] ?? 999 );
				if ( $cat_b !== $cat_a ) {
					return $cat_a - $cat_b;
				}

				// Then base name alpha, with mcg as tiebreaker.
				list($name_a, $mcg_a) = ADC_DB::parse_name_for_sort( $a['name'] );
				list($name_b, $mcg_b) = ADC_DB::parse_name_for_sort( $b['name'] );
				$cmp                  = strcmp( $name_a, $name_b );
				return 0 !== $cmp ? $cmp : ( $mcg_a - $mcg_b );
			}
		);

		// Cache the results
		if ( $args['use_cache'] && $args['active_only'] && 0 === $args['limit'] ) {
			set_transient( $cache_key, $results, self::CACHE_EXPIRY );
		}

		return $results;
	}

	/**
	 * Invalidate strains cache by bumping the version key.
	 * Works with external object caches (Redis/Memcached) unlike direct SQL DELETE.
	 */
	public static function clear_cache() {
		ADC_DB::bump_catalog_version( self::CACHE_VERSION_KEY );
		// Also clear the categories cache since strain counts may change
		delete_transient( 'adc_categories_with_counts' );
		// Clear REST API transient caches (pattern-based deletion)
		self::clear_rest_cache();
	}

	/**
	 * Clear all REST API transient caches for strains.
	 *
	 * @since 2.19.0
	 */
	private static function clear_rest_cache() {
		ADC_DB::clear_rest_transients( 'adc_rest_strains_' );
	}

	/**
	 * Get strain by ID
	 *
	 * @param int $id Strain ID.
	 * @return array|null Strain row or null if not found.
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = ADC_DB::table( 'strains' );

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE id = %d",
				$id
			),
			ARRAY_A
		);
	}

	/**
	 * Get strain by short code
	 *
	 * @param string $short_code Short code identifier.
	 * @return array|null Strain row or null if not found.
	 */
	public static function get_by_code( $short_code ) {
		global $wpdb;
		$table = ADC_DB::table( 'strains' );

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE short_code = %s",
				$short_code
			),
			ARRAY_A
		);
	}

	/**
	 * Validate a row without writing or changing caches. Sheets stages a full catalog
	 * with the same defaults, sanitization and validation as individual saves.
	 *
	 * @param array      $data     Values to save.
	 * @param array|null $existing Current database row for an update, null for an insert.
	 * @return array|WP_Error Database fields or a validation error.
	 */
	public static function prepare_for_save( $data, $existing = null ) {
		$defaults = $existing ?? array(
			'short_code'      => '',
			'name'            => '',
			'batch_number'    => '',
			'category'        => 'uncategorized',
			'psilocybin'      => 0,
			'psilocin'        => 0,
			'norpsilocin'     => 0,
			'baeocystin'      => 0,
			'norbaeocystin'   => 0,
			'aeruginascin'    => 0,
			'extra_compounds' => null,
			'is_active'       => 1,
			'notes'           => '',
			'sort_order'      => 0,
		);

		$data = wp_parse_args( $data, $defaults );

		if ( null === $existing && empty( $data['short_code'] ) ) {
			$data['short_code'] = ADC_DB::generate_short_code( 'strain', $data['name'] );
		}

		$data = self::sanitize( $data );

		$validation = self::validate( $data, $existing );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		if ( null !== $existing ) {
			$data['updated_at'] = current_time( 'mysql' );
		}

		return $data;
	}

	/**
	 * Create a new strain
	 *
	 * @param array $data Strain data.
	 * @return int|WP_Error Insert ID on success, WP_Error on failure.
	 */
	public static function create( $data ) {
		return ADC_Catalog_Guard::with_lock(
			static function () use ( $data ) {
				global $wpdb;
				$table = ADC_DB::table( 'strains' );

				$data = self::prepare_for_save( $data );
				if ( is_wp_error( $data ) ) {
					return $data;
				}

				$result = $wpdb->insert( $table, $data );

				if ( false === $result ) {
					error_log( '[ADC] Strain create failed: ' . $wpdb->last_error );
					return new WP_Error( 'db_error', $wpdb->last_error );
				}

				// Cache invalidation also writes to the database and resets insert_id.
				$new_id = $wpdb->insert_id;

				self::clear_cache();

				return $new_id;
			}
		);
	}

	/**
	 * Update a strain
	 *
	 * @param int   $id   Strain ID.
	 * @param array $data Strain data to update.
	 * @return int|WP_Error Strain ID on success, WP_Error on failure.
	 */
	public static function update( $id, $data ) {
		return ADC_Catalog_Guard::with_lock(
			static function () use ( $id, $data ) {
				global $wpdb;
				$table = ADC_DB::table( 'strains' );

				$existing = self::get( $id );
				if ( ! $existing ) {
					return new WP_Error( 'not_found', 'Strain not found' );
				}

				// An empty admin PATCH supplies null instead of an array of changes.
				$data     = wp_parse_args( $data ?? array() );
				$prepared = self::prepare_for_save( $data, $existing );
				if ( is_wp_error( $prepared ) ) {
					return $prepared;
				}

				// Text sanitizers convert legacy SQL NULLs to empty strings even on unrelated edits.
				foreach ( array( 'batch_number', 'notes' ) as $field ) {
					if ( null === $existing[ $field ] && ! array_key_exists( $field, $data ) ) {
						unset( $prepared[ $field ] );
					}
				}
				$result = $wpdb->update( $table, $prepared, array( 'id' => $id ) );

				if ( false === $result ) {
					error_log( '[ADC] Strain update failed (id=' . $id . '): ' . $wpdb->last_error );
					return new WP_Error( 'db_error', $wpdb->last_error );
				}

				self::clear_cache();

				return $id;
			}
		);
	}

	/**
	 * Delete a strain
	 *
	 * @param int $id Strain ID.
	 * @return int|WP_Error Strain ID on success, WP_Error on failure.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$table = ADC_DB::table( 'strains' );

		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		if ( false === $result ) {
			error_log( '[ADC] Strain delete failed (id=' . $id . '): ' . $wpdb->last_error );
			return new WP_Error( 'db_error', $wpdb->last_error ?: 'Delete failed' );
		}

		self::clear_cache();
		return $id;
	}

	/**
	 * Sanitize strain data
	 *
	 * @param array $data Raw strain data to sanitize.
	 * @return array Sanitized strain data.
	 */
	private static function sanitize( $data ) {
		return array(
			'short_code'      => sanitize_text_field( $data['short_code'] ),
			'name'            => ADC_Catalog_Guard::sanitize_product_name( $data['name'] ),
			'batch_number'    => sanitize_text_field( $data['batch_number'] ),
			'category'        => sanitize_key( $data['category'] ),
			'psilocybin'      => absint( $data['psilocybin'] ),
			'psilocin'        => absint( $data['psilocin'] ),
			'norpsilocin'     => absint( $data['norpsilocin'] ),
			'baeocystin'      => absint( $data['baeocystin'] ),
			'norbaeocystin'   => absint( $data['norbaeocystin'] ),
			'aeruginascin'    => absint( $data['aeruginascin'] ),
			'extra_compounds' => is_array( $data['extra_compounds'] ) ? wp_json_encode( $data['extra_compounds'] ) : $data['extra_compounds'],
			'is_active'       => (int) (bool) $data['is_active'],
			'notes'           => sanitize_textarea_field( $data['notes'] ),
			'sort_order'      => intval( $data['sort_order'] ),
		);
	}

	/**
	 * Validate strain data
	 *
	 * @param array      $data     Strain data to validate.
	 * @param array|null $existing Original record, if editing.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private static function validate( $data, $existing ) {
		// Required fields
		if ( empty( $data['name'] ) ) {
			return new WP_Error( 'validation_error', 'Name is required' );
		}

		if ( empty( $data['short_code'] ) ) {
			return new WP_Error( 'validation_error', 'Short code is required' );
		}

		// Enforce the generated-code format. short_code is interpolated into
		// HTML attributes and QR URLs on the public calculator, and it can
		// arrive via the public submit endpoint inside approved submissions —
		// sanitize_text_field() alone preserves quotes and equals signs, which
		// is a stored-XSS vector.
		if ( ! preg_match( '/^[A-Za-z0-9-]{1,20}$/D', $data['short_code'] ) ) {
			return new WP_Error( 'validation_error', 'Short code may only contain letters, numbers, and dashes (max 20 characters)' );
		}

		$check = ADC_Catalog_Guard::check( 'strain', $data, $existing['id'] ?? null );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$check = ADC_DB::validate_short_code( 'strain', $data, $existing );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		// Validate potency values
		if ( $data['psilocybin'] < 0 || $data['psilocybin'] > 100000 ) {
			return new WP_Error( 'validation_error', 'Invalid psilocybin value' );
		}

		return true;
	}

	/**
	 * Get categories with counts (cached)
	 */
	public static function get_categories_with_counts() {
		$cache_key = 'adc_categories_with_counts';
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$strains_table = ADC_DB::table( 'strains' );
		$cat_table     = ADC_DB::table( 'categories' );

		$sql = "SELECT c.*, COUNT(s.id) as strain_count 
                FROM $cat_table c 
                LEFT JOIN $strains_table s ON s.category = c.slug AND s.is_active = 1
                WHERE c.type IN ('strain', 'both') AND c.is_active = 1
                GROUP BY c.id
                ORDER BY c.sort_order ASC";

		$results = $wpdb->get_results( $sql, ARRAY_A );

		// Cache for 1 hour
		set_transient( $cache_key, $results, self::CACHE_EXPIRY );

		return $results;
	}

	/**
	 * Format strain for API response
	 *
	 * @param array $strain Strain row from database.
	 * @return array Formatted strain data for API.
	 */
	public static function format_for_api( $strain ) {
		// Raw active sum for compatibility with existing filters and clients.
		$active_mcg = intval( $strain['psilocybin'] ) + intval( $strain['psilocin'] );

		// Total all compounds (for display)
		$total_mcg = $active_mcg +
					intval( $strain['norpsilocin'] ) +
					intval( $strain['baeocystin'] ) +
					intval( $strain['norbaeocystin'] ) +
					intval( $strain['aeruginascin'] );

		return array(
			'id'                => intval( $strain['id'] ),
			'shortCode'         => $strain['short_code'],
			'name'              => $strain['name'],
			'category'          => $strain['category'],
			'batchNumber'       => $strain['batch_number'],
			'compounds'         => array(
				'psilocybin'    => intval( $strain['psilocybin'] ),
				'psilocin'      => intval( $strain['psilocin'] ),
				'norpsilocin'   => intval( $strain['norpsilocin'] ),
				'baeocystin'    => intval( $strain['baeocystin'] ),
				'norbaeocystin' => intval( $strain['norbaeocystin'] ),
				'aeruginascin'  => intval( $strain['aeruginascin'] ),
			),
			'equivalentMcgPerG' => ADC_Product_Service::stored_equivalent( $strain ),
			'activeMcgPerG'     => $active_mcg, // Unweighted active sum.
			'totalMcgPerG'      => $total_mcg,   // All compounds total (for display)
		);
	}
}
