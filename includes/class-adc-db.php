<?php
/**
 * Database helper class.
 *
 * Provides table name helpers, settings CRUD, and short code generation
 * for the Ambrosia Dosage Calculator plugin.
 *
 * @package Ambrosia_Dosage_Calculator
 * @since   2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_DB class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_DB {

	/**
	 * Cached table prefix, e.g. "wp_adc_".
	 *
	 * @var string|null
	 */
	private static $prefix;

	/**
	 * In-memory settings cache for the current request.
	 *
	 * @var array|null
	 */
	private static $settings_cache = null;

	/**
	 * Refresh request-local state on startup, blog switches and restores.
	 *
	 * @return void
	 */
	public static function init() {
		global $wpdb;
		self::$prefix = $wpdb->prefix . 'adc_';
		self::invalidate_cache();
	}

	/**
	 * Get the ADC table prefix (e.g. wp_adc_).
	 *
	 * @return string
	 */
	public static function get_prefix() {
		if ( ! self::$prefix ) {
			self::init();
		}
		return self::$prefix;
	}

	/**
	 * Get a fully-qualified table name.
	 *
	 * @param string $name Table suffix (e.g. 'strains', 'edibles').
	 * @return string Full table name (e.g. wp_adc_strains).
	 */
	public static function table( $name ) {
		return self::get_prefix() . $name;
	}

	/**
	 * Generate a unique short code for a strain or edible.
	 *
	 * Format: ZD-{PREFIX}-{NNN} for strains, ZD-E-{PREFIX}-{NNN} for edibles.
	 *
	 * @param string $type 'strain' or 'edible'.
	 * @param string $name Item name (used to derive prefix).
	 * @return string Generated short code.
	 */
	public static function generate_short_code( $type, $name ) {
		global $wpdb;

		// Create prefix from name (first 2-3 letters)
		$clean_name = preg_replace( '/[^a-zA-Z0-9]/', '', $name );
		$prefix     = strtoupper( substr( $clean_name, 0, 3 ) );
		if ( strlen( $prefix ) < 2 ) {
			$prefix = 'XX';
		}

		// Type prefix
		$type_prefix = ( 'edible' === $type ) ? 'ZD-E-' : 'ZD-';

		// Both catalogs use the same short-link namespace. A manually supplied
		// code in either one can reserve part of the generated sequence.
		$strains = self::table( 'strains' );
		$edibles = self::table( 'edibles' );
		$pattern = $type_prefix . $prefix . '-%';
		$count   = $wpdb->query(
			$wpdb->prepare(
				"SELECT MAX(CAST(SUBSTRING_INDEX(short_code, '-', -1) AS UNSIGNED)) AS last_code
				FROM (
					SELECT short_code FROM $strains WHERE short_code LIKE %s
					UNION ALL
					SELECT short_code FROM $edibles WHERE short_code LIKE %s
				) AS catalog_codes",
				$pattern,
				$pattern
			)
		);

		// Let the model reject a missing code rather than restarting the
		// sequence when the lookup itself failed.
		if ( 1 !== $count ) {
			return '';
		}

		$next   = (int) $wpdb->last_result[0]->last_code + 1;
		$number = str_pad( (string) $next, 3, '0', STR_PAD_LEFT );

		return $type_prefix . $prefix . '-' . $number;
	}

	/**
	 * Check a code against both tables while the catalog writer owns the lock.
	 *
	 * @param string     $type     Product type.
	 * @param array      $data     Sanitized proposed record.
	 * @param array|null $existing Original record, if editing.
	 * @return true|WP_Error
	 */
	public static function validate_short_code( $type, $data, $existing ) {
		global $wpdb;
		$code = $data['short_code'];
		// An old code may exist in both catalogs. Always allow an admin to
		// take that product offline without having to change its printed code.
		if ( empty( $data['is_active'] ) && ( $existing['short_code'] ?? null ) === $code ) {
			return true;
		}
		$table = self::table( 'edible' === $type ? 'edibles' : 'strains' );
		$other = self::table( 'edible' === $type ? 'strains' : 'edibles' );
		$count = $wpdb->query(
			$wpdb->prepare(
				"SELECT id FROM $table WHERE short_code = %s AND id != %d
				UNION ALL SELECT id FROM $other WHERE short_code = %s",
				$code,
				$existing['id'] ?? 0,
				$code
			)
		);
		if ( false === $count ) {
			return new WP_Error( 'catalog_lookup_failed', 'Could not verify the short code. Please try again.' );
		}
		if ( $count ) {
			return new WP_Error( 'validation_error', 'Short code already exists' );
		}
		return true;
	}

	/**
	 * A shared active code needs a typed URL, even for the preferred catalog.
	 *
	 * @param string $type Requested catalog.
	 * @param string $code Stored short code.
	 * @return bool|WP_Error
	 */
	public static function shared_active_code( $type, $code ) {
		global $wpdb;
		$other = self::table( 'edible' === $type ? 'strains' : 'edibles' );
		$count = $wpdb->query( $wpdb->prepare( "SELECT id FROM $other WHERE short_code = %s AND is_active = 1", $code ) );
		if ( false === $count ) {
			return new WP_Error( 'catalog_lookup_failed', 'Could not verify the public code.' );
		}
		return $count > 0;
	}

	/**
	 * Read comparable products in age order without loading private notes.
	 * Locking reads see current rows even inside an outer transaction.
	 *
	 * @param string $type     Product type.
	 * @param array  $amounts  Normalized compound amounts in stored units.
	 * @return array|WP_Error
	 */
	public static function product_candidates( $type, $amounts ) {
		global $wpdb;
		$table   = self::table( 'edible' === $type ? 'edibles' : 'strains' );
		$details = 'edible' === $type ? 'brand, product_type, pieces_per_package' : 'category';
		$fields  = implode( ', ', ADC_Constants::COMPOUNDS );
		$count   = $wpdb->query(
			$wpdb->prepare(
				"SELECT id, short_code, name, batch_number, is_active, extra_compounds, $details, $fields
				FROM $table WHERE COALESCE(psilocybin, 0) = %d AND COALESCE(psilocin, 0) = %d
				ORDER BY created_at, id FOR UPDATE",
				$amounts['psilocybin'],
				$amounts['psilocin']
			)
		);
		if ( false === $count ) {
			return new WP_Error( 'catalog_lookup_failed', 'Could not check for existing products. Please try again.' );
		}
		return $wpdb->last_result;
	}

	/**
	 * Advance the shared model and REST version in one database statement.
	 * A request may have loaded an older alloptions value before acquiring
	 * the catalog lock. Reusing a version could republish a deactivated row.
	 *
	 * @param string $key Model cache version option name.
	 */
	public static function bump_catalog_version( $key ) {
		global $wpdb;
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, '2', 'yes')
				ON DUPLICATE KEY UPDATE option_value = GREATEST(1, CAST(option_value AS UNSIGNED)) + 1",
				$key
			)
		);
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		if ( false === $result ) {
			// Retry through the options API after removing any stale cached value.
			update_option( $key, (int) get_option( $key, 1 ) + 1, true );
		}
	}

	/**
	 * Get all plugin settings as an associative array.
	 *
	 * @return array Settings array (empty array if none saved).
	 */
	public static function get_settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}
		self::$settings_cache = get_option( 'adc_settings', array() );
		return self::$settings_cache;
	}

	/**
	 * Update plugin settings (merges with existing).
	 *
	 * @param array $settings Key-value pairs to merge into current settings.
	 * @return bool True if updated, false on failure.
	 */
	public static function update_settings( $settings ) {
		$merged = array_merge( self::get_settings(), $settings );
		// autoload=true: adc_settings is read on every calculator page load, saving one DB query (BUG-013).
		return update_option( 'adc_settings', $merged, true );
	}

	/**
	 * Invalidate the in-memory settings cache.
	 * Called automatically when adc_settings option is updated externally.
	 *
	 * @since 2.17.0
	 * @return void
	 */
	public static function invalidate_cache() {
		self::$settings_cache = null;
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Fallback value if key not found.
	 * @return mixed Setting value or fallback.
	 */
	public static function get_setting( $key, $fallback = null ) {
		$settings = self::get_settings();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : $fallback;
	}

	/**
	 * Delete all REST API transients for a given data type.
	 *
	 * Both the transient value row and the timeout row are removed so that
	 * WordPress does not serve stale data from the options table.
	 *
	 * @param string $prefix Transient prefix, e.g. 'adc_rest_strains_'.
	 * @return void
	 */
	public static function clear_rest_transients( $prefix ) {
		global $wpdb;

		// Delete from the DB (handles persistent object caches and direct DB storage).
		$like = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		$like_timeout = $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like_timeout ) );

		// Flush in-memory object cache so WP's transient layer sees the deletions.
		// In test environments transients live in the object cache; raw SQL bypasses it.
		// wp_cache_flush_group() is preferred but requires persistent cache support;
		// fall back to flushing the 'transient' and 'options' groups which WP uses.
		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
			wp_cache_flush_group( 'options' );
		} else {
			// Non-persistent cache: delete known WP internal cache keys for options/transients.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Parse a product name into a base name + potency tuple for smart sorting.
	 *
	 * Names like "Golden Teacher (6000 mcg)" are split so the base name sorts
	 * alphabetically first, then by mcg ascending as a tiebreaker.
	 * Names without an mcg suffix return a potency of 0.
	 *
	 * @param string $name Product name.
	 * @return array{ 0: string, 1: int } [ lowercase_base_name, mcg_value ]
	 */
	public static function parse_name_for_sort( $name ) {
		if ( preg_match( '/^(.+?)\s*\(\s*([\d,]+)\s*mcg\s*\)\s*$/', $name, $m ) ) {
			return array( strtolower( trim( $m[1] ) ), (int) str_replace( ',', '', $m[2] ) );
		}
		return array( strtolower( trim( $name ) ), 0 );
	}

	/**
	 * Truncate a plugin table and reset its AUTO_INCREMENT counter.
	 *
	 * Wraps FK checks around the DELETE so that foreign key constraints do not
	 * block the operation (plugin tables use InnoDB with FK relationships).
	 * Returns the number of rows that could NOT be deleted (0 = full success).
	 *
	 * @param string $table_key Table key as accepted by ADC_DB::table() e.g. 'strains'.
	 * @return int Remaining row count after deletion (0 on success).
	 */
	public static function reset_table( $table_key ) {
		global $wpdb;

		$table = self::table( $table_key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'DELETE FROM `' . esc_sql( $table ) . '`' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` AUTO_INCREMENT = 1' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . esc_sql( $table ) . '`' );
	}
}
