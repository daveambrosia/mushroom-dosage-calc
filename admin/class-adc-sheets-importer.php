<?php
/**
 * Google Sheets Importer — Import strains & edibles from Google Sheets
 * with WP-Cron auto-sync support.
 *
 * @since 2.12.0
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_Sheets_Importer class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_Sheets_Importer {

	/** WP-Cron hook name */
	const CRON_HOOK = 'adc_google_sheets_sync';

	/**
	 * True while run_scheduled_sync() is executing a batch; skips per-type rate limiting.
	 *
	 * @var bool
	 */
	private static $batch_running = false;

	/** Option keys */
	const OPT_SETTINGS = 'adc_gsheets_settings';
	const OPT_LAST_LOG = 'adc_gsheets_last_log';

	/**
	 * Header mappings for fuzzy matching (reused from CSV importer pattern).
	 *
	 * @var array<string, array<string>>
	 */
	private static $header_mappings = array(
		'short_code'         => array( 'short_code', 'shortcode', 'short code', 'code', 'sku', 'id' ),
		'name'               => array( 'name', 'strain', 'strain name', 'product', 'product name', 'title' ),
		'batch_number'       => array( 'batch', 'batch number', 'batch_number', 'batch #', 'lot', 'lot number' ),
		'category'           => array( 'category', 'cat', 'strain type', 'species' ),
		'psilocybin'         => array( 'psilocybin', 'psilocybin %', 'psilocybin_mcg', 'psilocybin mcg/g', "psilocybin \u{00B5}g/g", "psilocybin \u{03BC}g/g", 'psilo' ),
		'psilocin'           => array( 'psilocin', 'psilocin %', 'psilocin_mcg', 'psilocin mcg/g', "psilocin \u{00B5}g/g", "psilocin \u{03BC}g/g" ),
		'norpsilocin'        => array( 'norpsilocin', 'norpsilocin %', 'norpsilocin_mcg', 'norpsilo' ),
		'baeocystin'         => array( 'baeocystin', 'baeocystin %', 'baeocystin_mcg', 'baeo' ),
		'norbaeocystin'      => array( 'norbaeocystin', 'norbaeocystin %', 'norbaeocystin_mcg', 'norbaeo' ),
		'aeruginascin'       => array( 'aeruginascin', 'aeruginascin %', 'aeruginascin_mcg', 'aerug' ),
		'brand'              => array( 'brand', 'manufacturer', 'maker', 'company' ),
		'product_type'       => array( 'product type', 'product_type', 'type', 'edible type' ),
		'pieces_per_package' => array( 'pieces', 'pieces per package', 'pieces_per_package', 'count', 'units' ),
		'total_mg'           => array( 'total mg', 'total_mg', 'mg total', 'total psilocybin mg', 'mg' ),
		'notes'              => array( 'notes', 'note', 'comments', 'description' ),
		'is_active'          => array( 'active', 'is_active', 'enabled', 'status' ),
	);

	/**
	 * Initialize cron hooks.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_sync' ) );
	}

	/**
	 * Get default settings.
	 */
	public static function get_defaults() {
		return array(
			'strains_url'    => 'https://docs.google.com/spreadsheets/d/1x50He5HTMD2ISYo61xVjOKh9Fcv18C1i1EcpXM18rFU/edit?gid=0#gid=0',
			'strains_gid'    => '0',
			'edibles_url'    => 'https://docs.google.com/spreadsheets/d/1x50He5HTMD2ISYo61xVjOKh9Fcv18C1i1EcpXM18rFU/edit?gid=1037373262#gid=1037373262',
			'edibles_gid'    => '1037373262',
			// phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- documenting valid options.
			'import_mode'    => 'update', // 'add_new', 'update', 'replace'
			'auto_sync'      => false,
			// phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- documenting valid options.
			'sync_frequency' => 'daily', // 'hourly', 'twicedaily', 'daily', 'weekly'
			'notify_admin'   => false,
		);
	}

	/**
	 * Get current settings.
	 *
	 * @param bool $use_fallbacks Use default URL and tab IDs for blank fields. Restores compare stored values.
	 * @return array
	 */
	public static function get_settings( bool $use_fallbacks = true ) {
		$saved    = get_option( self::OPT_SETTINGS, array() );
		$defaults = self::get_defaults();

		// For URL/GID fields only: if the saved value is an empty string, fall back to
		// the default so that new installs and reset sites get the pre-configured URLs.
		// Other fields (booleans, mode strings) are intentionally left as saved.
		foreach ( array( 'strains_url', 'strains_gid', 'edibles_url', 'edibles_gid' ) as $key ) {
			if ( $use_fallbacks && isset( $saved[ $key ] ) && '' === $saved[ $key ] && '' !== $defaults[ $key ] ) {
				unset( $saved[ $key ] );
			}
		}

		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * Validate backup fields before applying any changes. Missing fields retain
	 * their current values, including the original sheet IDs and sync mode.
	 *
	 * @param array $input Sheets settings supplied in a backup.
	 * @return array|WP_Error
	 */
	public static function prepare_restore( array $input ) {
		$defaults = self::get_defaults();
		foreach ( $input as $key => $value ) {
			if ( ! isset( $defaults[ $key ] ) ) {
				return new WP_Error( 'unknown_sync', 'The backup contains unsupported Google Sheets settings.' );
			}
			if ( is_bool( $defaults[ $key ] ) ) {
				if ( ! in_array( $value, array( true, false, 0, 1 ), true ) ) {
					return new WP_Error( 'invalid_sync', "Invalid value for $key." );
				}
				continue;
			}
			if ( ! is_string( $value ) ) {
				return new WP_Error( 'invalid_sync', "Invalid value for $key." );
			}
			if ( '' !== $value && str_ends_with( $key, '_url' ) && is_wp_error( ADC_Google_Sheets::parse_url( $value ) ) ) {
				return new WP_Error( 'invalid_sync', "Invalid spreadsheet URL or ID for $key." );
			}
			if ( '' !== $value && str_ends_with( $key, '_gid' ) && ! preg_match( '/^[0-9]+$/D', $value ) ) {
				return new WP_Error( 'invalid_sync', "Invalid tab ID for $key." );
			}
		}
		$clean = self::sanitize_settings( array_merge( self::get_settings( false ), $input ) );
		foreach ( array( 'import_mode', 'sync_frequency' ) as $key ) {
			if ( isset( $input[ $key ] ) && $input[ $key ] !== $clean[ $key ] ) {
				return new WP_Error( 'invalid_sync', "Invalid value for $key." );
			}
		}
		return $clean;
	}

	/**
	 * Normalize both form and backup values before preview or save.
	 *
	 * @param array $settings Sheets settings.
	 * @return array
	 */
	private static function sanitize_settings( $settings ) {
		return array(
			'strains_url'    => sanitize_text_field( $settings['strains_url'] ?? '' ),
			'strains_gid'    => sanitize_text_field( $settings['strains_gid'] ?? '' ),
			'edibles_url'    => sanitize_text_field( $settings['edibles_url'] ?? '' ),
			'edibles_gid'    => sanitize_text_field( $settings['edibles_gid'] ?? '' ),
			'import_mode'    => in_array( $settings['import_mode'] ?? '', array( 'add_new', 'update', 'replace' ), true )
								? $settings['import_mode'] : 'update',
			'auto_sync'      => ! empty( $settings['auto_sync'] ),
			'sync_frequency' => in_array( $settings['sync_frequency'] ?? '', array( 'hourly', 'twicedaily', 'daily', 'weekly' ), true )
								? $settings['sync_frequency'] : 'daily',
			'notify_admin'   => ! empty( $settings['notify_admin'] ),
		);
	}

	/**
	 * Get the recurrence that should be scheduled after saving these settings.
	 *
	 * @param array $settings Sanitized sync settings.
	 * @return string|false
	 */
	public static function expected_schedule( array $settings ) {
		return $settings['auto_sync'] && ( $settings['strains_url'] || $settings['edibles_url'] )
			? $settings['sync_frequency'] : false;
	}

	/**
	 * Save settings and manage cron schedule.
	 *
	 * @param array $settings Settings to save.
	 * @return array|WP_Error
	 */
	public static function save_settings( $settings ) {
		$clean = self::sanitize_settings( $settings );
		if ( ! update_option( self::OPT_SETTINGS, $clean ) && get_option( self::OPT_SETTINGS ) !== $clean ) {
			return new WP_Error( 'save_sync', 'Could not save Google Sheets settings.' );
		}

		$recurrence = self::expected_schedule( $clean );
		if ( wp_get_schedule( self::CRON_HOOK ) !== $recurrence ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			if ( $recurrence ) {
				wp_schedule_event( time(), $recurrence, self::CRON_HOOK );
			}
			if ( wp_get_schedule( self::CRON_HOOK ) !== $recurrence ) {
				return new WP_Error( 'sync_schedule', 'Google Sheets settings saved, but the sync schedule could not be updated. Review the Google Sheets tab.' );
			}
		}
		return $clean;
	}

	/**
	 * Run the scheduled sync (called by WP-Cron).
	 */
	public static function run_scheduled_sync() {
		self::$batch_running = true;
		$settings            = self::get_settings();
		$log                 = array(
			'time'    => current_time( 'mysql' ),
			'type'    => 'auto',
			'results' => array(),
		);

		if ( ! empty( $settings['strains_url'] ) ) {
			$log['results']['strains'] = self::import_type(
				'strain',
				$settings['strains_url'],
				$settings['strains_gid'] ?: null,
				$settings['import_mode']
			);
		}

		if ( ! empty( $settings['edibles_url'] ) ) {
			$log['results']['edibles'] = self::import_type(
				'edible',
				$settings['edibles_url'],
				$settings['edibles_gid'] ?: null,
				$settings['import_mode']
			);
		}

		ADC_Google_Sheets::record_sync_time();
		self::$batch_running = false;
		update_option( self::OPT_LAST_LOG, $log );

		// Notify admin if enabled
		if ( $settings['notify_admin'] ) {
			self::send_notification( $log );
		}

		return $log;
	}

	/**
	 * Run a manual import for a specific type.
	 *
	 * @param string $type    'strain' or 'edible'.
	 * @param string $url     Google Sheets URL.
	 * @param string $gid     Optional GID.
	 * @param string $mode    Import mode.
	 * @return array Result summary.
	 */
	public static function import_type( $type, $url, $gid = null, $mode = 'update' ) {
		$result = array(
			'type'        => $type,
			'imported'    => 0,
			'updated'     => 0,
			'skipped'     => 0,
			'duplicates'  => array(),
			'deactivated' => 0,
			'errors'      => array(),
			'success'     => false,
		);

		// Rate limit check (skipped during batch cron sync to avoid strains blocking edibles)
		if ( ! self::$batch_running ) {
			$rate_remaining = ADC_Google_Sheets::is_rate_limited();
			if ( false !== $rate_remaining ) {
				$result['errors'][] = 'Rate limited. Please wait ' . $rate_remaining . ' seconds.';
				return $result;
			}
		}

		// Fetch data
		$data = ADC_Google_Sheets::fetch( $url, $gid );
		if ( is_wp_error( $data ) ) {
			$result['errors'][] = $data->get_error_message();
			return $result;
		}

		// CSV parsing keys each row by header. Repeated quantities or two
		// aliases for the same quantity can silently discard a different value.
		if ( 'replace' === $mode ) {
			$fields = ADC_Constants::COMPOUNDS;
			if ( 'edible' === $type ) {
				$fields[] = 'pieces_per_package';
			}
			foreach ( $fields as $field ) {
				if ( count( array_intersect( $data['headers'], self::$header_mappings[ $field ] ) ) > 1 ) {
					$result['errors'][] = "Use a single column for $field before replacing the catalog.";
					return $result;
				}
			}
		}
		$column_map = self::map_headers( $data['headers'], $type );
		if ( ! isset( $column_map['name'] ) ) {
			$result['errors'][] = 'Could not find a "name" column in the sheet. At minimum, a name column is required.';
			return $result;
		}

		// Fetch outside the lock. Protect each snapshot until the last write.
		$changes = ADC_Catalog_Guard::with_lock(
			static function () use ( $type, $mode, $data, $column_map, $result ) {
				if ( 'replace' === $mode ) {
					return self::replace_catalog( $type, $data['rows'], $column_map );
				}

				$catalog = self::partial_catalog( $type, $data['rows'], $column_map );
				if ( is_wp_error( $catalog ) ) {
					return $catalog;
				}
				foreach ( $data['rows'] as $idx => $row ) {
					$row_result = self::process_row( $row, $column_map, $type, $mode, $catalog );
					if ( is_wp_error( $row_result ) ) {
						$result['errors'][] = sprintf( 'Row %d: %s', $idx + 2, $row_result->get_error_message() );
						continue;
					}
					if ( 'skipped' === $row_result ) {
						$result['duplicates'][] = sprintf( 'Row %d skipped. Existing short code %s.', $idx + 2, $catalog['skipped_code'] );
					}
					++$result[ $row_result ];
				}
				return $result;
			}
		);
		if ( is_wp_error( $changes ) ) {
			$result['errors'][] = $changes->get_error_message();
			return $result;
		}
		$result = array_merge( $result, $changes );

		// Clear caches
		if ( 'strain' === $type ) {
			ADC_Strains::clear_cache();
		} else {
			ADC_Edibles::clear_cache();
		}

		// Record the sync time so manual imports are rate-limited too. Skipped
		// during batch cron sync, where run_scheduled_sync() records once after
		// both types complete (the 2.25.4 fix for strains blocking edibles);
		// without this call here, the manual-import rate limit was dead code.
		if ( ! self::$batch_running ) {
			ADC_Google_Sheets::record_sync_time();
		}

		// Keep a mixed import's counts and row errors visible in the admin log.
		$result['success'] = empty( $result['errors'] ) || $result['imported'] + $result['updated'] + $result['skipped'] > 0;

		return $result;
	}

	/**
	 * Map sheet headers to database columns using fuzzy matching.
	 *
	 * @param array  $headers Sheet headers (lowercase).
	 * @param string $type    'strain' or 'edible'.
	 * @return array Map of db_column => sheet_header.
	 */
	public static function map_headers( $headers, $type = 'strain' ) {
		$map = array();

		foreach ( self::$header_mappings as $db_col => $aliases ) {
			// Skip edible-only fields for strains
			if ( 'strain' === $type && in_array( $db_col, array( 'brand', 'product_type', 'pieces_per_package', 'total_mg' ), true ) ) {
				continue;
			}

			foreach ( $aliases as $alias ) {
				$alias_lower = strtolower( $alias );
				foreach ( $headers as $header ) {
					if ( $header === $alias_lower ) {
						$map[ $db_col ] = $header;
						break 2;
					}
				}
			}
		}

		return $map;
	}

	/**
	 * Map one sheet row into the fields understood by the catalog models.
	 *
	 * @param array  $row        Row data keyed by sheet header.
	 * @param array  $column_map DB column => sheet header mapping.
	 * @param string $type       'strain' or 'edible'.
	 * @param bool   $replace    Reject malformed cells before a full replacement.
	 * @return array|WP_Error Mapped input or a validation error.
	 */
	private static function map_row( $row, $column_map, $type, $replace = false ) {
		// Build data array from mapped columns
		$data = array();
		foreach ( $column_map as $db_col => $header ) {
			$value           = $row[ $header ] ?? '';
			$data[ $db_col ] = $value;
		}

		// Name is required
		if ( empty( $data['name'] ) ) {
			return new WP_Error( 'missing_name', 'Name is empty' );
		}

		if ( $replace && 'edible' === $type && ! isset( $data['pieces_per_package'] ) ) {
			return new WP_Error( 'missing_count', 'Replacement requires the number of pieces per package.' );
		}

		// A replacement supplies the whole compound profile. Fill absent columns
		// before model defaults can reintroduce values from the previous product.
		if ( $replace ) {
			$data += array_fill_keys( ADC_Constants::COMPOUNDS, 0 );
		}
		$numeric_fields = ADC_Constants::COMPOUNDS;
		if ( 'edible' === $type ) {
			$numeric_fields = array_merge( $numeric_fields, array( 'pieces_per_package', 'total_mg' ) );
		}
		foreach ( $numeric_fields as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$raw = trim( (string) $data[ $field ] );
				if ( $replace ) {
					// Do not coerce negative values, bad counts or spreadsheet errors to usable numbers.
					if ( 'pieces_per_package' === $field && ( ! preg_match( '/^\d+$/', $raw ) || (int) $raw < 1 ) ) {
						return new WP_Error( 'invalid_count', 'Pieces per package must be a positive whole number.' );
					}
					if ( '' !== $raw && ! preg_match( '/^(?:(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d*)?|\.\d+)\s*%?$/', $raw ) ) {
						return new WP_Error( 'invalid_number', "Invalid number in $field." );
					}
				}
				// A column headed e.g. "psilocybin %" holds percentages even
				// when individual cells omit the % sign.
				$percent_header = isset( $column_map[ $field ] ) && false !== strpos( $column_map[ $field ], '%' );
				if ( $percent_header || strpos( $raw, '%' ) !== false ) {
					// Percent notation (e.g. "0.62%") means percent by weight:
					// 0.62% = 6200 mcg/g. The header list advertises
					// "psilocybin %" columns, but this conversion was missing —
					// intval(preg_replace(...)) turned "0.62%" into 0 and every
					// affected strain silently imported at zero potency.
					$val = floatval( str_replace( array( '%', ',' ), '', $raw ) ) * 10000;
				} else {
					// Strip thousands separators before parsing, and round
					// through floatval so sub-integer values are not truncated
					// to zero.
					$val = floatval( preg_replace( '/[^0-9.]/', '', $raw ) );
				}
				if ( $replace && $val >= PHP_INT_MAX ) {
					return new WP_Error( 'invalid_number', "Number out of range in $field." );
				}
				$data[ $field ] = max( 0, intval( round( $val ) ) );
			}
		}

		// The Google Sheet stores compound values as mcg per PACKAGE (total for the whole package).
		// The DB and calculator JS expect mcg per PIECE. Divide by pieces_per_package here.
		if ( 'edible' === $type ) {
			$pieces          = max( 1, intval( $data['pieces_per_package'] ?? 1 ) );
			$compound_fields = array( 'psilocybin', 'psilocin', 'norpsilocin', 'baeocystin', 'norbaeocystin', 'aeruginascin' );
			foreach ( $compound_fields as $field ) {
				if ( isset( $data[ $field ] ) ) {
					$data[ $field ] = intval( round( $data[ $field ] / $pieces ) );
				}
			}
		}

		// Slugify category/product_type for DB storage
		if ( ! empty( $data['category'] ) ) {
			$data['category'] = sanitize_title( $data['category'] );
		}
		if ( ! empty( $data['product_type'] ) ) {
			$data['product_type'] = sanitize_title( $data['product_type'] );
			// Normalize common plurals to match product_types table slugs
			$plural_map = array(
				'gummies'    => 'gummy',
				'capsules'   => 'capsule',
				'chocolates' => 'chocolate',
				'tinctures'  => 'tincture',
				'teas'       => 'tea',
			);
			if ( isset( $plural_map[ $data['product_type'] ] ) ) {
				$data['product_type'] = $plural_map[ $data['product_type'] ];
			}
		}

		// Handle is_active
		if ( isset( $data['is_active'] ) ) {
			$val               = strtolower( trim( $data['is_active'] ) );
			$data['is_active'] = in_array( $val, array( '1', 'yes', 'true', 'active', 'y' ), true ) ? 1 : 0;
			if ( $replace && ! $data['is_active'] && ! in_array( $val, array( '0', 'no', 'false', 'inactive', 'n' ), true ) ) {
				return new WP_Error( 'invalid_status', 'Unrecognized active status.' );
			}
		} elseif ( $replace ) {
			// Partial imports let the models retain visibility on updates and default new products to active.
			$data['is_active'] = 1;
		}

		if ( $replace && $data['is_active'] && empty( $data['psilocybin'] ) && empty( $data['psilocin'] ) ) {
			return new WP_Error( 'missing_potency', 'An active product needs a positive psilocybin or psilocin amount after rounding.' );
		}
		return $data;
	}

	/**
	 * Reserve explicit short codes before any generated code can claim one.
	 * Include inactive products and fail closed if either catalog cannot be read.
	 *
	 * @param string $type       Catalog model.
	 * @param array  $rows       Parsed sheet rows.
	 * @param array  $column_map DB column => sheet header mapping.
	 * @return array|WP_Error Product identities and reserved codes, or a lookup error.
	 */
	private static function partial_catalog( $type, $rows, $column_map ) {
		global $wpdb;
		$table = ADC_DB::table( 'edible' === $type ? 'edibles' : 'strains' );
		$other = ADC_DB::table( 'edible' === $type ? 'strains' : 'edibles' );
		if ( false === $wpdb->query( "SELECT id, short_code, name, batch_number FROM $table" ) ) {
			return new WP_Error( 'lookup_failed', 'Could not read the catalog. Import stopped.' );
		}
		$catalog = array();
		foreach ( $wpdb->last_result as $item ) {
			self::index_product( $catalog, $item->id, $item->short_code, self::clean_label( $item->name ), self::clean_label( $item->batch_number ?? '' ) );
		}
		if ( false === $wpdb->query( "SELECT short_code FROM $other" ) ) {
			return new WP_Error( 'lookup_failed', 'Could not verify short codes in the other catalog. Import stopped.' );
		}
		foreach ( $wpdb->last_result as $item ) {
			$catalog['other_codes'][ strtoupper( $item->short_code ) ] = true;
		}
		if ( isset( $column_map['short_code'] ) ) {
			$codes                  = array_column( $rows, $column_map['short_code'] );
			$catalog['sheet_codes'] = array_count_values( array_map( 'strtoupper', $codes ) );
		}
		return $catalog;
	}

	/**
	 * Process a single row in add-new or update mode.
	 *
	 * @param array      $row        Row data keyed by sheet header.
	 * @param array      $column_map DB column => sheet header mapping.
	 * @param string     $type       'strain' or 'edible'.
	 * @param string     $mode       Import mode.
	 * @param array|null $catalog    Product identities shared across rows of this import.
	 * @return string|WP_Error 'imported', 'updated', 'skipped', or WP_Error.
	 */
	private static function process_row( $row, $column_map, $type, $mode, &$catalog = null ) {
		global $wpdb;
		$data = self::map_row( $row, $column_map, $type );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$data['name'] = self::clean_label( $data['name'] );
		$batch        = self::clean_label( $data['batch_number'] ?? '' );
		$code         = $data['short_code'] ?? '';
		if ( '' === $data['name'] ) {
			return new WP_Error( 'missing_name', 'Name is empty.' );
		}
		if ( '' !== $code && ( '0' === $code || ! preg_match( '/^[A-Za-z0-9-]{1,20}$/D', $code ) ) ) {
			return new WP_Error( 'invalid_code', 'Invalid short code.' );
		}
		if ( '' === $batch ) {
			unset( $data['batch_number'] );
		} else {
			$data['batch_number'] = $batch;
		}

		if ( null === $catalog ) {
			$loaded = self::partial_catalog( $type, array( $row ), $column_map );
			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}
			$catalog = $loaded;
		}
		if ( '' !== $code && ( $catalog['sheet_codes'][ strtoupper( $code ) ] ?? 0 ) > 1 ) {
			return new WP_Error( 'duplicate_code', sprintf( 'Short code %s appears more than once in this sheet.', $code ) );
		}

		$name     = strtolower( remove_accents( $data['name'] ) );
		$existing = self::match_product( $catalog, $type, $name, $batch, $code );
		if ( is_wp_error( $existing ) ) {
			// An exact product can be identified even when a name is ambiguous.
			$duplicate = ADC_Catalog_Guard::check( $type, $data );
			return is_wp_error( $duplicate ) ? $duplicate : $existing;
		}
		$code = $existing['short_code'] ?? $code;
		if ( isset( $catalog['other_codes'][ strtoupper( $code ) ] ) ) {
			return new WP_Error( 'code_conflict', 'Short code belongs to the other catalog.' );
		}

		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		if ( $existing ) {
			if ( 'add_new' === $mode ) {
				// A supplied code may refer to a different namesake. Prefer the
				// original code for the actual profile when one exists.
				$duplicate = ADC_Catalog_Guard::check( $type, $data );
				if ( is_wp_error( $duplicate ) && 'duplicate_product' !== $duplicate->get_error_code() ) {
					return $duplicate;
				}
				$catalog['skipped_code'] = is_wp_error( $duplicate ) ? $duplicate->get_error_data()['short_code'] : $code;
				return 'skipped';
			}
			unset( $data['short_code'] );
			$id = $model::update( $existing['id'], $data );
		} else {
			if ( '' === $code ) {
				$code = ADC_DB::generate_short_code( $type, $data['name'] );
				if ( $wpdb->last_error ) {
					return new WP_Error( 'code_failed', 'Could not generate a short code.' );
				}
				$prefix = substr( $code, 0, strrpos( $code, '-' ) + 1 );
				$number = (int) substr( $code, strlen( $prefix ) );
				while ( isset( $catalog['sheet_codes'][ $code ] ) || isset( $catalog['other_codes'][ $code ] ) || isset( $catalog['codes'][ $code ] ) ) {
					$code = $prefix . sprintf( '%03d', ++$number );
				}
				$data['short_code'] = $code;
			}
			$id = $model::create( $data );
		}
		if ( is_wp_error( $id ) ) {
			return 'db_error' === $id->get_error_code() ? new WP_Error( 'write_failed', 'Could not save the product.' ) : $id;
		}

		// A later sheet row can refer to an insert or rename from this same sync.
		self::index_product( $catalog, $id, $code, $data['name'], $data['batch_number'] ?? $existing['batch_number'] ?? '' );
		return $existing ? 'updated' : 'imported';
	}

	/**
	 * Match the model's storage format, including common spreadsheet spaces.
	 *
	 * @param string $value Product name or batch.
	 * @return string
	 */
	private static function clean_label( $value ) {
		return sanitize_text_field( str_replace( array( "\u{00A0}", "\u{202F}", "\u{2007}" ), ' ', $value ) );
	}

	/**
	 * Keep short codes and all namesakes addressable, including after a rename.
	 *
	 * @param array  $catalog Current import's product identities.
	 * @param int    $id      Product ID.
	 * @param string $code    Stable short code.
	 * @param string $name    Clean product name.
	 * @param string $batch   Clean batch number.
	 */
	private static function index_product( &$catalog, $id, $code, $name, $batch ) {
		$key = strtoupper( $code );
		if ( isset( $catalog['codes'][ $key ] ) ) {
			$old_name = $catalog['codes'][ $key ]['name'];
			unset( $catalog['names'][ $old_name ][ $key ] );
		}
		$name = strtolower( remove_accents( $name ) );

		$catalog['codes'][ $key ]          = array(
			'id'           => (int) $id,
			'short_code'   => $code,
			'name'         => $name,
			'batch_number' => $batch,
		);
		$catalog['names'][ $name ][ $key ] = $batch;
	}

	/**
	 * Different known batches are distinct. A blank stored batch provides
	 * no evidence for choosing one of several namesakes.
	 *
	 * @param array  $matches Short codes mapped to batch numbers for this name.
	 * @param string $batch   Sheet batch number, if supplied.
	 * @return array Compatible candidates.
	 */
	private static function matching_batches( $matches, $batch ) {
		if ( '' === $batch || ( ! in_array( $batch, $matches, true ) && in_array( '', $matches, true ) ) ) {
			return $matches;
		}
		return array_filter( $matches, static fn( $saved ) => $batch === $saved );
	}

	/**
	 * Resolve an explicit code or an unambiguous name and batch.
	 *
	 * @param array  $catalog Current import's product identities.
	 * @param string $type    Catalog model.
	 * @param string $name    Normalized name key.
	 * @param string $batch   Clean batch number.
	 * @param string $code    Supplied short code, if any.
	 * @return array|WP_Error|null Existing product, conflict, or a new product.
	 */
	private static function match_product( $catalog, $type, $name, $batch, $code ) {
		$key      = strtoupper( $code );
		$existing = $catalog['codes'][ $key ] ?? null;
		$matches  = self::matching_batches( $catalog['names'][ $name ] ?? array(), $batch );

		// Historical strain labels sometimes omit "mcg" in a final amount.
		// Require a matching code to confirm that rename. Keep the numeric text intact.
		if ( 'strain' === $type && preg_match( '/^(.+ \(\d+(?:,\d{3})*)( mcg)?\)$/D', $name, $parts ) ) {
			$alternate = $parts[1] . ( isset( $parts[2] ) ? ')' : ' mcg)' );
			$legacy    = self::matching_batches( $catalog['names'][ $alternate ] ?? array(), $batch );
			if ( $legacy && ! isset( $matches[ $key ] ) && ! isset( $legacy[ $key ] ) ) {
				return new WP_Error( 'legacy_label', 'A similar strain label differs only by the mcg unit. Verify the short code.' );
			}
		}
		if ( '' !== $code ) {
			if ( $matches && ! isset( $matches[ $key ] ) ) {
				return new WP_Error( 'code_conflict', 'Short code conflicts with an existing product. Check the name and code.' );
			}
			if ( $existing && '' !== $batch && '' !== $existing['batch_number'] && $batch !== $existing['batch_number'] ) {
				return new WP_Error( 'batch_conflict', 'Short code belongs to a different batch.' );
			}
			return $existing;
		}

		if ( count( $matches ) > 1 ) {
			return new WP_Error( 'ambiguous_name', 'Multiple products match this name. Supply the short code or a unique batch.' );
		}
		return $matches ? $catalog['codes'][ array_key_first( $matches ) ] : null;
	}

	/**
	 * Replace one catalog, publishing counts only after a successful commit.
	 *
	 * @param string $type       'strain' or 'edible'.
	 * @param array  $rows       Parsed rows.
	 * @param array  $column_map DB column => sheet header mapping.
	 * @return array|WP_Error Committed counts or the replacement error.
	 */
	private static function replace_catalog( $type, $rows, $column_map ) {
		global $wpdb;
		if ( ! in_array( $type, array( 'strain', 'edible' ), true ) ) {
			return new WP_Error( 'invalid_type', 'Unknown catalog type.' );
		}

		// Reserve explicit codes before allocating any generated codes. A name alone
		// cannot distinguish products when the sheet contains it more than once.
		$codes = array();
		$names = array();
		foreach ( $rows as $idx => $row ) {
			$data = self::map_row( $row, $column_map, $type, true );
			if ( is_wp_error( $data ) ) {
				return new WP_Error( 'invalid_row', sprintf( 'Row %d: %s', $idx + 2, $data->get_error_message() ) );
			}
			$name = strtolower( remove_accents( sanitize_text_field( $data['name'] ) ) );
			$code = strtoupper( $data['short_code'] ?? '' );
			if ( isset( $names[ $name ] ) && ( '' === $code || '' === $names[ $name ] ) ) {
				return new WP_Error( 'duplicate_name', sprintf( 'Row %d: Repeated names require distinct short codes.', $idx + 2 ) );
			}
			if ( '' !== $code ) {
				if ( '0' === $code || isset( $codes[ $code ] ) || ! preg_match( '/^[A-Z0-9-]{1,20}$/D', $code ) ) {
					return new WP_Error( 'invalid_code', sprintf( 'Row %d: Invalid or duplicate short code.', $idx + 2 ) );
				}
				$codes[ $code ] = true;
			}
			$names[ $name ] = $code;
			$rows[ $idx ]   = $data;
		}
		if ( ! in_array( 1, array_column( $rows, 'is_active' ), true ) ) {
			return new WP_Error( 'no_active_rows', 'Replacement requires at least one active row.' );
		}

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'transaction_failed', 'Could not start a catalog replacement transaction.' );
		}
		try {
			$changes = self::write_replacement( $type, $rows, $codes );
			if ( ! is_wp_error( $changes ) ) {
				if ( false !== $wpdb->query( 'COMMIT' ) ) {
					return $changes;
				}
				$changes = new WP_Error( 'commit_failed', 'Could not commit the catalog replacement.' );
			}
		} catch ( Throwable $exception ) {
			$changes = new WP_Error( 'replacement_failed', 'Unexpected error during catalog replacement.' );
		}
		if ( false === $wpdb->query( 'ROLLBACK' ) ) {
			return new WP_Error( 'rollback_failed', 'Could not confirm the rollback. Verify the catalog before retrying.' );
		}
		return $changes;
	}

	/**
	 * Resolve identities, validate the complete replacement and write inside the transaction.
	 * Bypass per-row cache invalidation so only the committed catalog reaches readers.
	 *
	 * @param string $type  Catalog type.
	 * @param array  $rows  Mapped inputs.
	 * @param array  $codes Reserved short codes.
	 * @return array|WP_Error Pending counts or an error requiring rollback.
	 */
	private static function write_replacement( $type, $rows, $codes ) {
		global $wpdb;
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$table = ADC_DB::table( $type . 's' );

		// A short code resolves across both catalogs. Lock them in the same
		// order as CSV restore and reserve other products' codes before staging.
		$current     = array();
		$other_codes = array();
		foreach ( array( 'strain', 'edible' ) as $catalog ) {
			$locked  = ADC_DB::table( $catalog . 's' );
			$columns = $catalog === $type ? '*' : 'short_code';
			if ( false === $wpdb->query( "SELECT $columns FROM $locked FOR UPDATE" ) ) {
				return new WP_Error( 'lock_failed', 'Could not lock the current catalog.' );
			}
			if ( $catalog === $type ) {
				$current = $wpdb->last_result;
			} else {
				foreach ( $wpdb->last_result as $item ) {
					$other_codes[ strtoupper( $item->short_code ) ] = true;
				}
			}
			$engine = $wpdb->get_var(
				$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $locked )
			);
			if ( 'InnoDB' !== $engine ) {
				return new WP_Error( 'unsupported_engine', 'Replacement requires both catalog tables to use InnoDB.' );
			}
		}
		$codes += $other_codes;

		$by_code = array();
		$by_name = array();
		$omitted = array();
		foreach ( $current as $item ) {
			$by_code[ strtoupper( $item->short_code ) ]                          = $item;
			$by_name[ strtolower( remove_accents( $item->name ) ) ][ $item->id ] = $item;
			if ( $item->is_active ) {
				$omitted[ $item->id ] = $item->id;
			}
		}

		$matched = array();
		$staged  = array();
		$seen    = array();
		$counts  = array(
			'imported'    => 0,
			'updated'     => 0,
			'deactivated' => 0,
		);
		foreach ( $rows as $idx => $data ) {
			$name     = strtolower( remove_accents( sanitize_text_field( $data['name'] ) ) );
			$code     = strtoupper( $data['short_code'] ?? '' );
			$matches  = $by_name[ $name ] ?? array();
			$existing = $by_code[ $code ] ?? null;
			if ( '' === $code && 1 === count( $matches ) ) {
				$existing = reset( $matches );
			}
			if ( $matches && ! isset( $matches[ $existing->id ?? 0 ] ) ) {
				$duplicate = ADC_Catalog_Guard::check( $type, $data );
				$message   = is_wp_error( $duplicate ) ? $duplicate->get_error_message() : 'Ambiguous name or conflicting short code.';
				return new WP_Error( 'ambiguous_match', sprintf( 'Row %d: %s', $idx + 2, $message ) );
			}

			$target_code = $existing ? strtoupper( $existing->short_code ) : $code;
			if ( isset( $other_codes[ $target_code ] ) ) {
				return new WP_Error( 'code_conflict', sprintf( 'Row %d: Short code belongs to another catalog.', $idx + 2 ) );
			}
			if ( $existing ) {
				// A rename by code and a later lookup by the previous name may
				// refer to the same product even if no sheet cells are duplicates.
				if ( isset( $matched[ $existing->id ] ) ) {
					return new WP_Error( 'duplicate_target', sprintf( 'Row %d: Another row already matches this product.', $idx + 2 ) );
				}
				$matched[ $existing->id ] = true;
				unset( $data['short_code'], $omitted[ $existing->id ] );
				if ( $existing->is_active && ! $data['is_active'] ) {
					++$counts['deactivated'];
				}
			} elseif ( '' === $code ) {
				// The database generator cannot see other rows staged in this same sheet.
				$code   = ADC_DB::generate_short_code( $type, $data['name'] );
				$prefix = substr( $code, 0, strrpos( $code, '-' ) + 1 );
				$number = (int) substr( $code, strlen( $prefix ) );
				while ( isset( $codes[ $code ] ) ) {
					$code = $prefix . sprintf( '%03d', ++$number );
				}
				$codes[ $code ]     = true;
				$data['short_code'] = $code;
			}

			$prepared = $model::prepare_for_save( $data, $existing ? (array) $existing : null );
			if ( is_wp_error( $prepared ) ) {
				return new WP_Error( 'invalid_row', sprintf( 'Row %d: %s', $idx + 2, $prepared->get_error_message() ) );
			}
			if ( $wpdb->last_error ) {
				return new WP_Error( 'validation_failed', sprintf( 'Row %d: Could not verify the short code.', $idx + 2 ) );
			}
			// WordPress may disable strict SQL mode. Reject overflows before MySQL can
			// silently clamp an unsigned INT, including the computed edible total.
			foreach ( $prepared as $field => $value ) {
				if ( is_int( $value ) && $value > 4294967295 ) {
					return new WP_Error( 'invalid_number', sprintf( 'Row %d: Number out of range in %s.', $idx + 2, $field ) );
				}
			}
			$reserved = ADC_Catalog_Guard::reserve( $type, $prepared, $seen );
			if ( is_wp_error( $reserved ) ) {
				return new WP_Error( 'invalid_row', sprintf( 'Row %d: %s', $idx + 2, $reserved->get_error_message() ) );
			}
			$staged[ $idx ] = array( $existing->id ?? null, $prepared );
		}

		foreach ( $staged as $idx => list( $id, $data ) ) {
			if ( null === $id ) {
				$ok = 1 === $wpdb->insert( $table, $data );
				++$counts['imported'];
			} else {
				// An unchanged row is a successful update affecting zero rows.
				$ok = false !== $wpdb->update( $table, $data, array( 'id' => $id ) );
				++$counts['updated'];
			}
			if ( ! $ok ) {
				return new WP_Error( 'write_failed', sprintf( 'Row %d: Could not save the product.', $idx + 2 ) );
			}
		}

		if ( $omitted ) {
			$placeholders = implode( ', ', array_fill( 0, count( $omitted ), '%d' ) );
			$deactivated  = $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d placeholder per omitted ID above.
				$wpdb->prepare( "UPDATE $table SET is_active = 0 WHERE id IN ($placeholders)", array_values( $omitted ) )
			);
			if ( count( $omitted ) !== $deactivated ) {
				return new WP_Error( 'deactivate_failed', 'Could not deactivate all omitted products.' );
			}
			$counts['deactivated'] += $deactivated;
		}
		return $counts;
	}

	/**
	 * Send email notification about sync results.
	 *
	 * @param array $log Sync log data.
	 */
	private static function send_notification( $log ) {
		$admin_email = get_option( 'admin_email' );
		$site_name   = get_bloginfo( 'name' );
		$subject     = sprintf( '[%s] Dosage Calculator — Google Sheets Sync Report', $site_name );

		$body = 'Google Sheets auto-sync completed at ' . $log['time'] . "\n\n";

		foreach ( $log['results'] as $type => $result ) {
			$body .= strtoupper( $type ) . ":\n";
			$body .= "  Imported: {$result['imported']}\n";
			$body .= "  Updated: {$result['updated']}\n";
			$body .= "  Skipped: {$result['skipped']}\n";
			if ( $result['deactivated'] ) {
				$body .= "  Deactivated: {$result['deactivated']}\n";
			}
			foreach ( $result['duplicates'] ?? array() as $match ) {
				$body .= "    $match\n";
			}
			if ( ! empty( $result['errors'] ) ) {
				$body .= "  Errors:\n";
				foreach ( $result['errors'] as $err ) {
					$body .= "    - $err\n";
				}
			}
			$body .= "\n";
		}

		wp_mail( $admin_email, $subject, $body );
	}

	/**
	 * Get the last sync log.
	 */
	public static function get_last_log() {
		return get_option( self::OPT_LAST_LOG, null );
	}

	/**
	 * Get next scheduled sync time.
	 */
	public static function get_next_sync() {
		return wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Add custom cron schedule for weekly.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array Modified schedules.
	 */
	public static function add_cron_schedules( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => 604800,
				'display'  => __( 'Once Weekly', 'ambrosia-dosage-calc' ),
			);
		}
		return $schedules;
	}

	/**
	 * Clean up on plugin deactivation.
	 */
	public static function deactivate() {
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK );
		}
	}
}
