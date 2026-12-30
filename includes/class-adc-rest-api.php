<?php
/**
 * REST API endpoints - Version 2.0 - Performance Optimized
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_REST_API class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_REST_API {

	/**
	 * Withhold likely legacy moderation copies without modifying stored rows.
	 *
	 * @param string|null $notes Catalog notes.
	 */
	public static function editorial_notes( $notes ): string {
		return str_starts_with( (string) $notes, 'User submitted by ' ) ? '' : (string) $notes;
	}

	/**
	 * Guard text fields only. Both formatters already cast numbers to integers.
	 *
	 * @param array $row Formatted catalog row.
	 */
	public static function spreadsheet_row( array $row ): array {
		foreach ( $row as $key => $value ) {
			if ( is_string( $value ) && preg_match( '/^(?:[\t\r\n]|[\p{Z}\p{C}]*[=+@\-＝＋－＠])/u', $value ) ) {
				$row[ $key ] = "'" . $value;
			}
		}
		return $row;
	}

	/**
	 * Serve already encoded downloads without a second JSON encoding.
	 *
	 * @param bool             $served Already served.
	 * @param WP_REST_Response $response Outgoing response.
	 * @param WP_REST_Request  $request Current route.
	 */
	public static function serve_export( $served, $response, $request ) {
		if ( ! $served && 'GET' === $request->get_method() &&
			in_array( $request->get_route(), array( '/adc/v1/admin/strains/export', '/adc/v1/admin/edibles/export' ), true ) &&
			isset( $response->get_headers()['Content-Disposition'] ) && is_string( $response->get_data() ) ) {
			echo $response->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encoded attachment.
			return true;
		}
		return $served;
	}

	/** Cache expiry for reference data */
	const REF_CACHE_EXPIRY = 3600; // 1 hour

	/**
	 * Register all REST API routes for the plugin.
	 *
	 * @return void
	 */
	public static function register_routes() {
		$namespace = 'adc/v1';

		// =========== PUBLIC ROUTES ===========

		// Get all strains
		register_rest_route(
			$namespace,
			'/strains',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_strains' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'category'         => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'include_inactive' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Include inactive strains for users with manage_options.',
					),
					'search'           => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $param ) {
							return is_string( $param ) && mb_strlen( $param ) <= 200;
						},
						'description'       => 'Search strain names (partial match).',
					),
					'min_potency'      => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && intval( $param ) >= 0;
						},
						'description'       => 'Minimum active potency in mcg/g (psilocybin + psilocin).',
					),
					'max_potency'      => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && intval( $param ) >= 0;
						},
						'description'       => 'Maximum active potency in mcg/g (psilocybin + psilocin).',
					),
				),
			)
		);

		// Get single strain by short code
		register_rest_route(
			$namespace,
			'/strains/(?P<code>[a-zA-Z0-9-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_strain' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'code' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $param ) {
							return preg_match( '/^[a-zA-Z0-9-]{1,50}$/', $param );
						},
					),
				),
			)
		);

		// Get all edibles
		register_rest_route(
			$namespace,
			'/edibles',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_edibles' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'product_type'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'include_inactive' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Include inactive edibles for users with manage_options.',
					),
					'search'           => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $param ) {
							return is_string( $param ) && mb_strlen( $param ) <= 200;
						},
						'description'       => 'Search edible names (partial match).',
					),
					'min_potency'      => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && intval( $param ) >= 0;
						},
						'description'       => 'Minimum active potency in mcg/piece (psilocybin + psilocin).',
					),
					'max_potency'      => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => function ( $param ) {
							return is_numeric( $param ) && intval( $param ) >= 0;
						},
						'description'       => 'Maximum active potency in mcg/piece (psilocybin + psilocin).',
					),
				),
			)
		);

		// Get single edible by short code
		register_rest_route(
			$namespace,
			'/edibles/(?P<code>[a-zA-Z0-9-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_edible' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'code' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $param ) {
							return preg_match( '/^[a-zA-Z0-9-]{1,50}$/', $param );
						},
					),
				),
			)
		);

		// Lookup by short code (strains or edibles)
		register_rest_route(
			$namespace,
			'/lookup/(?P<code>[a-zA-Z0-9-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'lookup' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'code' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $param ) {
							return preg_match( '/^[a-zA-Z0-9-]{1,50}$/', $param );
						},
					),
				),
			)
		);

		// Get categories
		register_rest_route(
			$namespace,
			'/categories',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_categories' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'type' => array(
						'type'              => 'string',
						'enum'              => array( 'strain', 'edible', 'both' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'strain', 'edible', 'both' ), true );
						},
					),
				),
			)
		);

		// Get product types
		register_rest_route(
			$namespace,
			'/product-types',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_product_types' ),
				'permission_callback' => '__return_true',
			)
		);

		// Get compounds
		register_rest_route(
			$namespace,
			'/compounds',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_compounds' ),
				'permission_callback' => '__return_true',
			)
		);

		// Get calculator settings
		register_rest_route(
			$namespace,
			'/settings',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_settings' ),
				'permission_callback' => '__return_true',
			)
		);

		// Submit custom strain/edible
		register_rest_route(
			$namespace,
			'/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'submit_custom' ),
				'permission_callback' => '__return_true',
			)
		);

		// =========== ADMIN ROUTES ===========

		// Admin: Create strain
		register_rest_route(
			$namespace,
			'/admin/strains',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'admin_create_strain' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Update strain
		register_rest_route(
			$namespace,
			'/admin/strains/(?P<id>\d+)',
			array(
				'methods'             => array( 'PUT', 'PATCH' ),
				'callback'            => array( __CLASS__, 'admin_update_strain' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Delete strain
		register_rest_route(
			$namespace,
			'/admin/strains/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'admin_delete_strain' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Create edible
		register_rest_route(
			$namespace,
			'/admin/edibles',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'admin_create_edible' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Update edible
		register_rest_route(
			$namespace,
			'/admin/edibles/(?P<id>\d+)',
			array(
				'methods'             => array( 'PUT', 'PATCH' ),
				'callback'            => array( __CLASS__, 'admin_update_edible' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Delete edible
		register_rest_route(
			$namespace,
			'/admin/edibles/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'admin_delete_edible' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Get submissions
		register_rest_route(
			$namespace,
			'/admin/submissions',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'admin_get_submissions' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Approve submission
		register_rest_route(
			$namespace,
			'/admin/submissions/(?P<id>\d+)/approve',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'admin_approve_submission' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Reject submission
		register_rest_route(
			$namespace,
			'/admin/submissions/(?P<id>\d+)/reject',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'admin_reject_submission' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
			)
		);

		// Admin: Export strains
		register_rest_route(
			$namespace,
			'/admin/strains/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'admin_export_strains' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
				'args'                => array(
					'format' => array(
						'type'              => 'string',
						'default'           => 'json',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'csv', 'json' ), true );
						},
					),
				),
			)
		);

		// Admin: Export edibles
		register_rest_route(
			$namespace,
			'/admin/edibles/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'admin_export_edibles' ),
				'permission_callback' => array( __CLASS__, 'admin_permission_check' ),
				'args'                => array(
					'format' => array(
						'type'              => 'string',
						'default'           => 'json',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => function ( $param ) {
							return in_array( $param, array( 'csv', 'json' ), true );
						},
					),
				),
			)
		);
	}

	/**
	 * Check admin permission
	 */
	public static function admin_permission_check() {
		return current_user_can( 'manage_options' ); // Admins only
	}

	/**
	 * Return the cache key for a public listing request, or null to skip caching.
	 *
	 * Only the bare, parameterless listing is cached — which is the sole shape
	 * the calculator ever requests (it lazy-loads the full set and filters
	 * client-side). Any query parameter (search, category, product_type,
	 * potency bounds, include_inactive) skips the cache entirely. Each endpoint
	 * has one key per catalog version, so anonymous clients cannot create
	 * unlimited transients by varying parameter values.
	 * An earlier version md5'd the params, which let random `category` or
	 * `min_potency` values each mint a fresh wp_options row.
	 *
	 * @since 2.26.1
	 * @param string          $prefix      Transient prefix (must start with adc_rest_ so invalidation sweeps it).
	 * @param string          $version_key Model cache version option.
	 * @param WP_REST_Request $request     Request object.
	 * @param array           $allowed     Parameter names that, if present, disable caching.
	 * @return string|null Cache key, or null when the response must not be cached.
	 */
	private static function build_cache_key( $prefix, $version_key, $request, $allowed ) {
		$params = array_merge( array( 'search' ), $allowed );
		foreach ( $params as $param ) {
			$value = $request->get_param( $param );
			if ( null !== $value && '' !== (string) $value ) {
				return null;
			}
		}

		// A read begun before deactivation can finish writing after the transient sweep.
		return $prefix . 'all_' . ADC_VERSION . '_' . (int) get_option( $version_key, 1 );
	}

	// =========== PUBLIC ENDPOINTS ===========

	/**
	 * Get all strains.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function get_strains( $request ) {
		$cache_key = self::build_cache_key( 'adc_rest_strains_', ADC_Strains::CACHE_VERSION_KEY, $request, array( 'category', 'include_inactive', 'min_potency', 'max_potency' ) );
		if ( null !== $cache_key ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached && is_array( $cached ) ) {
				return rest_ensure_response( $cached );
			}
		}

		$category         = $request->get_param( 'category' );
		$include_inactive = $request->get_param( 'include_inactive' ) && self::admin_permission_check();
		$search           = $request->get_param( 'search' );
		$min_potency      = $request->get_param( 'min_potency' );
		$max_potency      = $request->get_param( 'max_potency' );

		$args = array(
			'use_cache'   => null !== $cache_key,
			'active_only' => ! $include_inactive,
			'category'    => $category,
			'search'      => $search,
			'min_potency' => null !== $min_potency ? absint( $min_potency ) : null,
			'max_potency' => null !== $max_potency ? absint( $max_potency ) : null,
		);

		$strains = ADC_Strains::get_all( $args );

		$formatted = array_map( array( 'ADC_Strains', 'format_for_api' ), $strains );

		// Group by category
		$grouped = array();
		foreach ( $formatted as $strain ) {
			$cat = $strain['category'] ?: 'uncategorized';
			if ( ! isset( $grouped[ $cat ] ) ) {
				$grouped[ $cat ] = array();
			}
			$grouped[ $cat ][] = $strain;
		}

		$response_data = array(
			'strains' => $formatted,
			'grouped' => $grouped,
			'total'   => count( $formatted ),
		);

		// Cache for 5 minutes
		if ( null !== $cache_key ) {
			set_transient( $cache_key, $response_data, 5 * MINUTE_IN_SECONDS );
		}

		return rest_ensure_response( $response_data );
	}

	/**
	 * Get single strain by short code.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_strain( $request ) {
		$code = $request->get_param( 'code' );

		$strain = ADC_Strains::get_by_code( $code );

		if ( ! ADC_Catalog_Guard::can_view( $strain ) ) {
			return new WP_Error( 'not_found', 'Strain not found', array( 'status' => 404 ) );
		}

		return rest_ensure_response( ADC_Strains::format_for_api( $strain ) );
	}

	/**
	 * Get all edibles.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function get_edibles( $request ) {
		$cache_key = self::build_cache_key( 'adc_rest_edibles_', ADC_Edibles::CACHE_VERSION_KEY, $request, array( 'product_type', 'include_inactive', 'min_potency', 'max_potency' ) );
		if ( null !== $cache_key ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached && is_array( $cached ) ) {
				return rest_ensure_response( $cached );
			}
		}

		$product_type     = $request->get_param( 'product_type' );
		$include_inactive = $request->get_param( 'include_inactive' ) && self::admin_permission_check();
		$search           = $request->get_param( 'search' );
		$min_potency      = $request->get_param( 'min_potency' );
		$max_potency      = $request->get_param( 'max_potency' );

		$args = array(
			'use_cache'    => null !== $cache_key,
			'active_only'  => ! $include_inactive,
			'product_type' => $product_type,
			'search'       => $search,
			'min_potency'  => null !== $min_potency ? absint( $min_potency ) : null,
			'max_potency'  => null !== $max_potency ? absint( $max_potency ) : null,
		);

		$edibles = ADC_Edibles::get_all( $args );

		$formatted = array_map( array( 'ADC_Edibles', 'format_for_api' ), $edibles );

		// Group by product type
		$grouped = array();
		foreach ( $formatted as $edible ) {
			$type = $edible['productType'] ?: 'other';
			if ( ! isset( $grouped[ $type ] ) ) {
				$grouped[ $type ] = array();
			}
			$grouped[ $type ][] = $edible;
		}

		// Build unit name map from product_types table
		$product_types = ADC_Edibles::get_product_types();
		$unit_map      = array();
		foreach ( $product_types as $pt ) {
			$unit_map[ $pt['slug'] ] = $pt['unit_name'] ?? 'pieces';
		}

		$response_data = array(
			'edibles' => $formatted,
			'grouped' => $grouped,
			'total'   => count( $formatted ),
			'unitMap' => $unit_map,
		);

		// Cache for 5 minutes
		if ( null !== $cache_key ) {
			set_transient( $cache_key, $response_data, 5 * MINUTE_IN_SECONDS );
		}

		return rest_ensure_response( $response_data );
	}

	/**
	 * Get single edible by short code.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_edible( $request ) {
		$code = $request->get_param( 'code' );

		$edible = ADC_Edibles::get_by_code( $code );

		if ( ! ADC_Catalog_Guard::can_view( $edible ) ) {
			return new WP_Error( 'not_found', 'Edible not found', array( 'status' => 404 ) );
		}

		return rest_ensure_response( ADC_Edibles::format_for_api( $edible ) );
	}

	/**
	 * Lookup by short code (strain or edible).
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function lookup( $request ) {
		$code = $request->get_param( 'code' );

		// Try strains first
		$strain = ADC_Strains::get_by_code( $code );
		if ( ADC_Catalog_Guard::can_view( $strain ) ) {
			return rest_ensure_response(
				array(
					'type' => 'strain',
					'data' => ADC_Strains::format_for_api( $strain ),
				)
			);
		}

		// Try edibles
		$edible = ADC_Edibles::get_by_code( $code );
		if ( ADC_Catalog_Guard::can_view( $edible ) ) {
			return rest_ensure_response(
				array(
					'type' => 'edible',
					'data' => ADC_Edibles::format_for_api( $edible ),
				)
			);
		}

		return new WP_Error( 'not_found', 'Item not found', array( 'status' => 404 ) );
	}

	/**
	 * Get categories (cached).
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function get_categories( $request ) {
		$type = $request->get_param( 'type' ); // strain, edible, or null for all

		// Create cache key based on type parameter
		$cache_key = 'adc_categories_' . ( $type ?: 'all' );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return rest_ensure_response( $cached );
		}

		global $wpdb;
		$table = ADC_DB::table( 'categories' );

		if ( $type ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is from ADC_DB::table()
			$categories = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, name, slug, type, sort_order FROM {$table} WHERE is_active = 1 AND type IN (%s, 'both') ORDER BY sort_order ASC",
					$type
				),
				ARRAY_A
			);
		} else {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is from ADC_DB::table()
			$categories = $wpdb->get_results(
				"SELECT id, name, slug, type, sort_order FROM {$table} WHERE is_active = 1 ORDER BY sort_order ASC",
				ARRAY_A
			);
		}

		// Cache for 1 hour
		set_transient( $cache_key, $categories, self::REF_CACHE_EXPIRY );

		return rest_ensure_response( $categories );
	}

	/**
	 * Get product types (cached via ADC_Edibles).
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function get_product_types( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by REST API callback signature.
		$types = ADC_Edibles::get_product_types();
		return rest_ensure_response( $types );
	}

	/**
	 * Get compounds (cached).
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function get_compounds( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by REST API callback signature.
		$cache_key = 'adc_compounds';
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return rest_ensure_response( $cached );
		}

		global $wpdb;
		$table = ADC_DB::table( 'compounds' );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is from ADC_DB::table()
		$compounds = $wpdb->get_results(
			"SELECT id, compound_key, display_name, unit, description, is_active, sort_order, affects_dosing, calculation_weight FROM {$table} WHERE is_active = 1 ORDER BY sort_order ASC",
			ARRAY_A
		);

		// Cache for 1 hour
		set_transient( $cache_key, $compounds, self::REF_CACHE_EXPIRY );

		return rest_ensure_response( $compounds );
	}

	/**
	 * Get public calculator settings
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function get_settings( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by REST API callback signature.
		$settings = ADC_DB::get_settings();

		// Return only public settings (filter out sensitive ones)
		$public_settings = array(
			'visual_theme'        => isset( $settings['visual_theme'] ) ? $settings['visual_theme'] : 'default',
			'default_weight_unit' => isset( $settings['default_weight_unit'] ) ? $settings['default_weight_unit'] : 'lbs',
			'show_safety_warning' => isset( $settings['show_safety_warning'] ) ? (bool) $settings['show_safety_warning'] : true,
			'allow_submissions'   => (bool) ( $settings['allow_submit'] ?? true ),
			'default_sensitivity' => isset( $settings['default_sensitivity'] ) ? (int) $settings['default_sensitivity'] : 100,
		);

		return rest_ensure_response( $public_settings );
	}

	/**
	 * Clear categories cache (call when categories change)
	 */
	public static function clear_categories_cache() {
		delete_transient( 'adc_categories_all' );
		delete_transient( 'adc_categories_strain' );
		delete_transient( 'adc_categories_edible' );
	}

	/**
	 * Clear compounds cache (call when compounds change)
	 */
	public static function clear_compounds_cache() {
		delete_transient( 'adc_compounds' );
	}

	/**
	 * Submit custom strain/edible.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function submit_custom( $request ) {
		global $wpdb;
		if ( strlen( $request->get_body() ) > 65536 ) {
			return new WP_Error( 'payload_too_large', 'Submission exceeds maximum size', array( 'status' => 413 ) );
		}
		$previous = $wpdb->suppress_errors();
		try {
			return self::handle_submission( $request );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Validate and queue a bounded request.
	 *
	 * @param WP_REST_Request $request Incoming submission.
	 * @return WP_Error|WP_REST_Response
	 */
	private static function handle_submission( $request ) {
		if ( ! ADC_DB::get_setting( 'allow_submit', true ) ) {
			return new WP_Error( 'submissions_disabled', 'Submissions are disabled.', array( 'status' => 403 ) );
		}

		$body = $request->get_json_params();

		foreach ( array( 'name', 'email', 'notes', 'lab' ) as $field ) {
			if ( isset( $body[ $field ] ) && ! is_string( $body[ $field ] ) ) {
				return new WP_Error( 'invalid_data', 'Invalid submission field', array( 'status' => 400 ) );
			}
		}

		// Honeypot: bots fill the website field; humans leave it empty (BUG-004).
		if ( ! empty( $body['website'] ) ) {
			return new WP_Error( 'spam_detected', 'Invalid submission', array( 'status' => 400 ) );
		}

		// Validate
		if ( empty( $body['type'] ) || ! in_array( $body['type'], array( 'strain', 'edible' ), true ) ) {
			return new WP_Error( 'invalid_type', 'Invalid submission type', array( 'status' => 400 ) );
		}

		if ( empty( $body['data'] ) ) {
			return new WP_Error( 'invalid_data', 'No data provided', array( 'status' => 400 ) );
		}

		// Enforce 64KB size limit on submission data
		$json_data = wp_json_encode( $body['data'] );
		if ( strlen( $json_data ) > 65536 ) {
			return new WP_Error( 'payload_too_large', 'Submission data exceeds maximum size', array( 'status' => 413 ) );
		}

		$normalized = ADC_Submissions::normalize_manual_data( $body['type'], $body['data'] );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		$body['data'] = $normalized;

		// Rate limiting - Two-tier approach (transient + DB)
		$ip              = self::get_client_ip();
		$rate_limit_pass = self::check_rate_limit( $ip );

		if ( is_wp_error( $rate_limit_pass ) ) {
			return $rate_limit_pass;
		}

		// Secondary check: DB-based rate limit (5 per hour)
		global $wpdb;
		$table  = ADC_DB::table( 'submissions' );
		$recent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table WHERE ip_address = %s AND (source IS NULL OR source <> 'qr_scan') AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)",
				$ip
			)
		);

		if ( null === $recent ) {
			return ADC_Submissions::storage_failure();
		}
		if ( $recent >= 5 ) {
			return new WP_Error( 'rate_limited', 'Too many submissions. Please try again later.', array( 'status' => 429 ) );
		}

		// Create submission
		$result = ADC_Submissions::create(
			array(
				'type'            => $body['type'],
				'source'          => 'user_submit',
				'data'            => $body['data'],
				'submitter_name'  => $body['name'] ?? '',
				'submitter_email' => $body['email'] ?? '',
				'submitter_notes' => $body['notes'] ?? '',
				'testing_lab'     => $body['lab'] ?? '',
				'ip_address'      => $ip,
				'user_agent'      => sanitize_text_field( substr( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 500 ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'message' => 'Thank you! Your submission has been received and will be reviewed.',
				'id'      => $result,
			)
		);
	}

	// =========== ADMIN ENDPOINTS ===========

	/**
	 * Only input validation is a client error. Preserve storage failures as 500.
	 *
	 * @param WP_Error $error Catalog model error.
	 * @return WP_Error
	 */
	private static function catalog_error( $error ) {
		if ( 'validation_error' === $error->get_error_code() ) {
			$error->add_data( array( 'status' => 400 ) );
		}
		return $error;
	}

	/**
	 * Create a new strain via admin API.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_create_strain( $request ) {
		$data   = $request->get_json_params();
		$result = ADC_Strains::create( $data );

		if ( is_wp_error( $result ) ) {
			return self::catalog_error( $result );
		}

		$strain = ADC_Strains::get( $result );

		return rest_ensure_response(
			array(
				'success' => true,
				'strain'  => ADC_Strains::format_for_api( $strain ),
			)
		);
	}

	/**
	 * Update an existing strain via admin API.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_update_strain( $request ) {
		// A copied product may carry its original ID. Only the route identifies the target.
		$id   = $request->get_url_params()['id'] ?? 0;
		$data = $request->get_json_params();

		$result = ADC_Strains::update( $id, $data );

		if ( is_wp_error( $result ) ) {
			return self::catalog_error( $result );
		}

		$strain = ADC_Strains::get( $id );

		return rest_ensure_response(
			array(
				'success' => true,
				'strain'  => ADC_Strains::format_for_api( $strain ),
			)
		);
	}

	/**
	 * Delete a strain via admin API.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_delete_strain( $request ) {
		$id     = $request->get_url_params()['id'] ?? 0;
		$result = ADC_Strains::delete( $id );

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'delete_failed', $result->get_error_message(), array( 'status' => 500 ) );
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Create a new edible via admin API.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_create_edible( $request ) {
		$data   = $request->get_json_params();
		$result = ADC_Edibles::create( $data );

		if ( is_wp_error( $result ) ) {
			return self::catalog_error( $result );
		}

		$edible = ADC_Edibles::get( $result );

		return rest_ensure_response(
			array(
				'success' => true,
				'edible'  => ADC_Edibles::format_for_api( $edible ),
			)
		);
	}

	/**
	 * Update an existing edible via admin API.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_update_edible( $request ) {
		$id   = $request->get_url_params()['id'] ?? 0;
		$data = $request->get_json_params();

		$result = ADC_Edibles::update( $id, $data );

		if ( is_wp_error( $result ) ) {
			return self::catalog_error( $result );
		}

		$edible = ADC_Edibles::get( $id );

		return rest_ensure_response(
			array(
				'success' => true,
				'edible'  => ADC_Edibles::format_for_api( $edible ),
			)
		);
	}

	/**
	 * Delete an edible via admin API.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_delete_edible( $request ) {
		$id     = $request->get_url_params()['id'] ?? 0;
		$result = ADC_Edibles::delete( $id );

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'delete_failed', $result->get_error_message(), array( 'status' => 500 ) );
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Get all submissions for admin review.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response
	 */
	public static function admin_get_submissions( $request ) {
		$status = $request->get_param( 'status' );
		$type   = $request->get_param( 'type' );

		$submissions = ADC_Submissions::get_all(
			array(
				'status' => $status,
				'type'   => $type,
			)
		);

		$formatted = array_map( array( 'ADC_Submissions', 'format_for_api' ), $submissions );
		$counts    = ADC_Submissions::count_by_status();

		return rest_ensure_response(
			array(
				'submissions' => $formatted,
				'counts'      => $counts,
			)
		);
	}

	/**
	 * Approve a submission and create the corresponding strain/edible.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_approve_submission( $request ) {
		// Only the matched route identifies the review, even when the body repeats an ID.
		$id   = $request->get_url_params()['id'] ?? 0;
		$body = $request->get_json_params();

		$result = ADC_Submissions::approve( $id, $body['notes'] ?? '' );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'success'    => true,
				'created_id' => $result,
			)
		);
	}

	/**
	 * Reject a submission.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_reject_submission( $request ) {
		$id   = $request->get_url_params()['id'] ?? 0;
		$body = $request->get_json_params();

		$result = ADC_Submissions::reject( $id, $body['notes'] ?? '' );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error( 'reject_failed', 'Failed to reject submission', array( 'status' => 500 ) );
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	// =========== EXPORT ENDPOINTS ===========

	/**
	 * Export strains as CSV or JSON.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_export_strains( $request ) {
		$format  = $request->get_param( 'format' );
		$strains = ADC_Strains::get_all( array( 'active_only' => false ) );

		if ( false === $strains || null === $strains ) {
			return new WP_Error( 'export_error', 'Failed to retrieve strains from database', array( 'status' => 500 ) );
		}

		$filename = 'adc-strains-export-' . wp_date( 'Y-m-d' );

		if ( 'csv' === $format ) {
			return self::export_strains_csv( $strains, $filename );
		}

		// JSON format matching import structure
		$export_data = array_map(
			function ( $strain ) {
				return array(
					'name'          => $strain['name'],
					'short_code'    => $strain['short_code'],
					'batch_number'  => $strain['batch_number'],
					'category'      => $strain['category'],
					'psilocybin'    => intval( $strain['psilocybin'] ),
					'psilocin'      => intval( $strain['psilocin'] ),
					'norpsilocin'   => intval( $strain['norpsilocin'] ),
					'baeocystin'    => intval( $strain['baeocystin'] ),
					'norbaeocystin' => intval( $strain['norbaeocystin'] ),
					'aeruginascin'  => intval( $strain['aeruginascin'] ),
					'is_active'     => intval( $strain['is_active'] ),
					'notes'         => ADC_REST_API::editorial_notes( $strain['notes'] ),
					'sort_order'    => intval( $strain['sort_order'] ),
				);
			},
			$strains
		);

		return self::send_file_response( $export_data, $filename . '.json', 'application/json' );
	}

	/**
	 * Export edibles as CSV or JSON.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function admin_export_edibles( $request ) {
		$format  = $request->get_param( 'format' );
		$edibles = ADC_Edibles::get_all( array( 'active_only' => false ) );

		if ( false === $edibles || null === $edibles ) {
			return new WP_Error( 'export_error', 'Failed to retrieve edibles from database', array( 'status' => 500 ) );
		}

		$filename = 'adc-edibles-export-' . wp_date( 'Y-m-d' );

		if ( 'csv' === $format ) {
			return self::export_edibles_csv( $edibles, $filename );
		}

		// JSON format matching import structure
		$export_data = array_map(
			function ( $edible ) {
				return array(
					'name'               => $edible['name'],
					'short_code'         => $edible['short_code'],
					'brand'              => $edible['brand'],
					'product_type'       => $edible['product_type'],
					'batch_number'       => $edible['batch_number'],
					'pieces_per_package' => intval( $edible['pieces_per_package'] ),
					'psilocybin'         => intval( $edible['psilocybin'] ),
					'psilocin'           => intval( $edible['psilocin'] ),
					'norpsilocin'        => intval( $edible['norpsilocin'] ),
					'baeocystin'         => intval( $edible['baeocystin'] ),
					'norbaeocystin'      => intval( $edible['norbaeocystin'] ),
					'aeruginascin'       => intval( $edible['aeruginascin'] ),
					'is_active'          => intval( $edible['is_active'] ),
					'notes'              => ADC_REST_API::editorial_notes( $edible['notes'] ),
					'sort_order'         => intval( $edible['sort_order'] ),
				);
			},
			$edibles
		);

		return self::send_file_response( $export_data, $filename . '.json', 'application/json' );
	}

	/**
	 * Export strains as CSV with proper headers.
	 *
	 * @param array  $strains  Array of strain data.
	 * @param string $filename Base filename for the export.
	 * @return WP_REST_Response
	 */
	private static function export_strains_csv( $strains, $filename ) {
		$csv_headers = array(
			'name',
			'short_code',
			'batch_number',
			'category',
			'psilocybin',
			'psilocin',
			'norpsilocin',
			'baeocystin',
			'norbaeocystin',
			'aeruginascin',
			'is_active',
			'notes',
			'sort_order',
		);

		$rows = array();
		foreach ( $strains as $strain ) {
			$rows[] = array(
				$strain['name'],
				$strain['short_code'],
				$strain['batch_number'],
				$strain['category'],
				intval( $strain['psilocybin'] ),
				intval( $strain['psilocin'] ),
				intval( $strain['norpsilocin'] ),
				intval( $strain['baeocystin'] ),
				intval( $strain['norbaeocystin'] ),
				intval( $strain['aeruginascin'] ),
				intval( $strain['is_active'] ),
				self::editorial_notes( $strain['notes'] ),
				intval( $strain['sort_order'] ),
			);
		}

		return self::send_csv_response( $csv_headers, $rows, $filename . '.csv' );
	}

	/**
	 * Export edibles as CSV with proper headers.
	 *
	 * @param array  $edibles  Array of edible data.
	 * @param string $filename Base filename for the export.
	 * @return WP_REST_Response
	 */
	private static function export_edibles_csv( $edibles, $filename ) {
		$csv_headers = array(
			'name',
			'short_code',
			'brand',
			'product_type',
			'batch_number',
			'pieces_per_package',
			'psilocybin',
			'psilocin',
			'norpsilocin',
			'baeocystin',
			'norbaeocystin',
			'aeruginascin',
			'is_active',
			'notes',
			'sort_order',
		);

		// Unit contract: the DB stores compound values as mcg per PIECE, but the
		// CSV interchange format (matching the Google Sheet) carries mcg per
		// PACKAGE — the CSV importer divides by pieces_per_package on the way in.
		// Multiply back up here so export -> re-import round-trips unchanged.
		// (The JSON export/import pair stays per-piece throughout; only CSV converts.)
		$rows = array();
		foreach ( $edibles as $edible ) {
			$pieces = max( 1, intval( $edible['pieces_per_package'] ) );
			$rows[] = array(
				$edible['name'],
				$edible['short_code'],
				$edible['brand'],
				$edible['product_type'],
				$edible['batch_number'],
				$pieces,
				intval( $edible['psilocybin'] ) * $pieces,
				intval( $edible['psilocin'] ) * $pieces,
				intval( $edible['norpsilocin'] ) * $pieces,
				intval( $edible['baeocystin'] ) * $pieces,
				intval( $edible['norbaeocystin'] ) * $pieces,
				intval( $edible['aeruginascin'] ) * $pieces,
				intval( $edible['is_active'] ),
				self::editorial_notes( $edible['notes'] ),
				intval( $edible['sort_order'] ),
			);
		}

		return self::send_csv_response( $csv_headers, $rows, $filename . '.csv' );
	}

	/**
	 * Send CSV file response via REST API.
	 *
	 * @param array  $headers  CSV column headers.
	 * @param array  $rows     Array of row data arrays.
	 * @param string $filename Download filename.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function send_csv_response( $headers, $rows, $filename ) {
		// Build CSV in memory
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp stream for CSV generation.
		$output = fopen( 'php://temp', 'r+' );
		if ( false === $output ) {
			return new WP_Error( 'export_error', 'Could not create CSV output stream', array( 'status' => 500 ) );
		}

		// BOM for Excel UTF-8 compatibility
		fwrite( $output, "\xEF\xBB\xBF" );
		fputcsv( $output, $headers, ',', '"', '' );
		foreach ( $rows as $row ) {
			fputcsv( $output, self::spreadsheet_row( $row ), ',', '"', '' );
		}

		rewind( $output );
		$csv_content = stream_get_contents( $output );
		fclose( $output );

		// Return WP_REST_Response instead of calling exit
		$response = new WP_REST_Response( $csv_content );
		$response->header( 'Content-Type', 'text/csv; charset=UTF-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );
		$response->header( 'Content-Length', (string) strlen( $csv_content ) );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Expires', '0' );
		return $response;
	}

	/**
	 * Send JSON file response via REST API.
	 *
	 * @param array  $data         Data to encode as JSON.
	 * @param string $filename     Download filename.
	 * @param string $content_type HTTP content type header value.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function send_file_response( $data, $filename, $content_type ) {
		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );

		if ( false === $json ) {
			return new WP_Error( 'export_error', 'JSON encoding failed: ' . json_last_error_msg(), array( 'status' => 500 ) );
		}

		// Return WP_REST_Response instead of calling exit
		$response = new WP_REST_Response( $json );
		$response->header( 'Content-Type', $content_type . '; charset=UTF-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );
		$response->header( 'Content-Length', (string) strlen( $json ) );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Expires', '0' );
		return $response;
	}

	/**
	 * Get client IP — uses REMOTE_ADDR only (no proxy header trust).
	 *
	 * Public so ADC_QR_Handler can apply the same rate limiting to the
	 * legacy QR GET path as this class applies to REST submissions.
	 */
	public static function get_client_ip() {
		return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	}

	/**
	 * Check transient-based rate limiting (fast, in-memory check).
	 *
	 * @since 2.19.0
	 * @param string $ip Client IP address.
	 * @return true|WP_Error True if allowed, WP_Error if rate limited.
	 */
	public static function check_rate_limit( $ip ) {
		$transient_key = 'adc_rate_limit_' . md5( $ip );
		$attempts      = get_transient( $transient_key );

		if ( false === $attempts ) {
			// First attempt in this window
			set_transient( $transient_key, 1, 15 * MINUTE_IN_SECONDS );
			return true;
		}

		if ( $attempts >= 10 ) {
			// Exceeded burst limit (10 requests per 15 minutes)
			return new WP_Error(
				'rate_limit_burst',
				'Rate limit exceeded. Please wait before submitting again.',
				array( 'status' => 429 )
			);
		}

		// Increment counter
		set_transient( $transient_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );
		return true;
	}
}
