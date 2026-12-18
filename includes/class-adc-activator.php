<?php
/**
 * Plugin activation handler - Version 2.1
 * With improved error handling and diagnostics
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_Activator class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_Activator {

	/**
	 * Activation errors collected during activate().
	 *
	 * @var array
	 */
	private static $activation_errors = array();

	/**
	 * Run plugin activation tasks: create tables, insert defaults, set options.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( ! self::install_database( true ) ) {
			return;
		}

		// Clear cached templates for all versions. Match the transient prefixes
		// literally so a code like ADC-BUILTIN-TPLS keeps its open count.
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_adc_builtin_tpls_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_adc_builtin_tpls_' ) . '%'
			)
		);

		// Store activation time for diagnostics
		update_option( 'adc_activated_at', current_time( 'mysql' ) );

		// Do NOT flush_rewrite_rules() here: activation runs after this
		// request's `init`, so the plugin's rewrite rules were never
		// registered and a flush would persist a ruleset WITHOUT them —
		// every /c/... QR short URL then 404s until something else flushes.
		// Instead flag it; the main plugin flushes on the next `init`, after
		// register_rewrite_rules() has run.
		update_option( 'adc_flush_rewrite_needed', 1 );
	}

	/**
	 * Run plugin deactivation tasks: flush rules, clear transients.
	 *
	 * @return void
	 */
	public static function deactivate() {
		flush_rewrite_rules();
		if ( class_exists( 'ADC_Sheets_Importer' ) ) {
			ADC_Sheets_Importer::deactivate();
		}

		// Clear all plugin transients
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_adc\_%' OR option_name LIKE '_transient_timeout_adc\_%'" );
	}

	/**
	 * Get activation errors (for admin display)
	 */
	public static function get_activation_errors() {
		return get_option( 'adc_activation_errors', array() );
	}

	/**
	 * Get activation warnings
	 */
	public static function get_activation_warnings() {
		return get_option( 'adc_activation_warnings', array() );
	}

	/**
	 * Verify the actual database against the same columns and keys used by dbDelta.
	 *
	 * @return array Table details, seed counts and any missing schema requirements.
	 */
	public static function check_database_health() {
		global $wpdb;
		$status = array(
			'tables' => array(),
			'errors' => array(),
		);

		foreach ( self::schema() as $table => $definition ) {
			$name   = $wpdb->prefix . 'adc_' . $table;
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
			if ( $name !== $exists ) {
				$status['tables'][ $table ] = array(
					'exists'    => false,
					'row_count' => 0,
				);
				$status['errors'][]         = "Table {$table} does not exist";
				continue;
			}

			$details = $wpdb->get_results( "SHOW COLUMNS FROM `$name`", ARRAY_A );
			$columns = array_column( $details, 'Field' );
			$missing = array_diff( array_keys( $definition['columns'] ), $columns );
			if ( $missing ) {
				$status['errors'][] = "Table {$table} is missing columns: " . implode( ', ', $missing );
			}

			// MySQL 8 can omit integer display widths, while MariaDB reports
			// them. Compare the storage type and signedness independently of width.
			foreach ( $details as $column ) {
				$field = $column['Field'];
				if ( ! isset( $definition['columns'][ $field ] ) ) {
					continue;
				}
				$spec = $definition['columns'][ $field ];
				preg_match( '/^\S+(?: UNSIGNED)?/', $spec, $type );
				$expected = preg_replace( '/INT\(\d+\)/', 'INT', $type[0] );
				$actual   = preg_replace( '/INT\(\d+\)/', 'INT', strtoupper( $column['Type'] ) );
				if ( $actual !== $expected ||
					( str_contains( $spec, 'AUTO_INCREMENT' ) && ! str_contains( $column['Extra'], 'auto_increment' ) ) ) {
					$status['errors'][] = "Table {$table} requires {$field} {$spec}";
				}
			}

			$indexes = array();
			foreach ( $wpdb->get_results( "SHOW INDEX FROM `$name`", ARRAY_A ) as $index ) {
				$key = 'PRIMARY KEY';
				if ( 'PRIMARY' !== $index['Key_name'] ) {
					$key = ( $index['Non_unique'] ? 'KEY ' : 'UNIQUE KEY ' ) . $index['Key_name'];
				}
				// A prefix-only index does not enforce uniqueness of the full code.
				$suffix = null === $index['Sub_part'] ? '' : '(' . $index['Sub_part'] . ')';
				$indexes[ $key ][ (int) $index['Seq_in_index'] ] = $index['Column_name'] . $suffix;
			}
			foreach ( $definition['indexes'] as $key => $expected ) {
				$actual = $indexes[ $key ] ?? array();
				ksort( $actual );
				if ( implode( ', ', $actual ) !== $expected ) {
					$status['errors'][] = "Table {$table} requires {$key} ({$expected})";
				}
			}

			$count = $wpdb->get_var( "SELECT COUNT(*) FROM `$name`" );
			if ( null === $count ) {
				$status['errors'][] = "Could not count rows in table {$table}";
			}
			$status['tables'][ $table ] = array(
				'exists'          => true,
				'columns'         => $columns,
				'missing_columns' => $missing,
				'row_count'       => (int) $count,
			);
		}

		$status['ok'] = empty( $status['errors'] );
		return $status;
	}

	/**
	 * Run the same verified migration for activation and manual repair.
	 *
	 * @param bool $activating Whether to merge default plugin settings.
	 * @return bool True once all required steps have completed.
	 */
	private static function install_database( $activating ) {
		self::$activation_errors = array();

		self::create_tables();
		$health = self::check_database_health();
		if ( ! $health['ok'] ) {
			self::$activation_errors = array_merge( self::$activation_errors, $health['errors'] );
		}

		if ( empty( self::$activation_errors ) ) {
			self::insert_default_data( $health['tables'] );
		}
		if ( empty( self::$activation_errors ) ) {
			self::sync_product_type_units();
		}
		if ( $activating ) {
			self::set_default_options();
		}

		// dbDelta already adds blacklist.is_active and product_types.unit_name.
		// Their presence and the data migration must be verified before either marker.
		if ( empty( self::$activation_errors ) ) {
			update_option( 'adc_v2_migrated', true );
			if ( ! get_option( 'adc_v2_migrated' ) ) {
				self::$activation_errors[] = 'Could not record the completed data migration.';
			}
		}
		if ( empty( self::$activation_errors ) ) {
			update_option( 'adc_db_version', ADC_DB_VERSION );
			if ( ADC_DB_VERSION !== get_option( 'adc_db_version' ) ) {
				self::$activation_errors[] = 'Could not record the database version.';
			}
		}

		delete_transient( 'adc_db_health' );
		delete_option( 'adc_activation_warnings' );
		if ( ! empty( self::$activation_errors ) ) {
			update_option( 'adc_activation_errors', self::$activation_errors );
			// Direct activation can fail outside the automatic update gate.
			if ( ! get_transient( 'adc_db_update_attempt' ) ) {
				set_transient( 'adc_db_update_attempt', time(), HOUR_IN_SECONDS );
			}
			return false;
		}

		delete_option( 'adc_activation_errors' );
		delete_transient( 'adc_db_update_attempt' );
		return true;
	}

	/**
	 * Repair tables, seeds and product units without changing site settings.
	 */
	public static function repair_database() {
		$result = self::install_database( false );
		return array(
			'success'  => $result,
			'errors'   => self::$activation_errors,
			'warnings' => array(),
		);
	}

	/**
	 * Keep table creation and verification on the same schema.
	 *
	 * @return array SQL column definitions and index column lists, by table suffix.
	 */
	private static function schema() {
		return array(
			'strains'       => array(
				'columns' => array(
					'id'              => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'short_code'      => 'VARCHAR(20) NOT NULL',
					'name'            => 'VARCHAR(255) NOT NULL',
					'batch_number'    => 'VARCHAR(100)',
					'category'        => "VARCHAR(100) NOT NULL DEFAULT 'uncategorized'",
					'psilocybin'      => 'INT UNSIGNED DEFAULT 0',
					'psilocin'        => 'INT UNSIGNED DEFAULT 0',
					'norpsilocin'     => 'INT UNSIGNED DEFAULT 0',
					'baeocystin'      => 'INT UNSIGNED DEFAULT 0',
					'norbaeocystin'   => 'INT UNSIGNED DEFAULT 0',
					'aeruginascin'    => 'INT UNSIGNED DEFAULT 0',
					'extra_compounds' => 'LONGTEXT',
					'is_active'       => 'TINYINT(1) DEFAULT 1',
					'notes'           => 'TEXT',
					'sort_order'      => 'INT DEFAULT 0',
					'created_at'      => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
					'updated_at'      => 'DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
				),
				'indexes' => array(
					'PRIMARY KEY'              => 'id',
					'UNIQUE KEY uk_short_code' => 'short_code',
					'KEY idx_category'         => 'category',
					'KEY idx_active'           => 'is_active',
				),
			),
			'edibles'       => array(
				'columns' => array(
					'id'                 => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'short_code'         => 'VARCHAR(20) NOT NULL',
					'name'               => 'VARCHAR(255) NOT NULL',
					'brand'              => 'VARCHAR(255)',
					'product_type'       => "VARCHAR(50) NOT NULL DEFAULT 'other'",
					'batch_number'       => 'VARCHAR(100)',
					'pieces_per_package' => 'INT UNSIGNED NOT NULL DEFAULT 1',
					'total_mg'           => 'INT UNSIGNED NOT NULL DEFAULT 0',
					'psilocybin'         => 'INT UNSIGNED DEFAULT 0',
					'psilocin'           => 'INT UNSIGNED DEFAULT 0',
					'norpsilocin'        => 'INT UNSIGNED DEFAULT 0',
					'baeocystin'         => 'INT UNSIGNED DEFAULT 0',
					'norbaeocystin'      => 'INT UNSIGNED DEFAULT 0',
					'aeruginascin'       => 'INT UNSIGNED DEFAULT 0',
					'extra_compounds'    => 'LONGTEXT',
					'image_id'           => 'BIGINT UNSIGNED',
					'is_active'          => 'TINYINT(1) DEFAULT 1',
					'notes'              => 'TEXT',
					'sort_order'         => 'INT DEFAULT 0',
					'created_at'         => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
					'updated_at'         => 'DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
				),
				'indexes' => array(
					'PRIMARY KEY'              => 'id',
					'UNIQUE KEY uk_short_code' => 'short_code',
					'KEY idx_product_type'     => 'product_type',
					'KEY idx_brand'            => 'brand',
					'KEY idx_active'           => 'is_active',
				),
			),
			'categories'    => array(
				'columns' => array(
					'id'         => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'name'       => 'VARCHAR(100) NOT NULL',
					'slug'       => 'VARCHAR(100) NOT NULL',
					'type'       => "VARCHAR(20) DEFAULT 'both'",
					'sort_order' => 'INT DEFAULT 0',
					'is_active'  => 'TINYINT(1) DEFAULT 1',
				),
				'indexes' => array(
					'PRIMARY KEY'        => 'id',
					'UNIQUE KEY uk_slug' => 'slug',
				),
			),
			'product_types' => array(
				'columns' => array(
					'id'         => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'name'       => 'VARCHAR(100) NOT NULL',
					'unit_name'  => "VARCHAR(50) NOT NULL DEFAULT 'pieces'",
					'slug'       => 'VARCHAR(100) NOT NULL',
					'sort_order' => 'INT DEFAULT 0',
					'is_active'  => 'TINYINT(1) DEFAULT 1',
				),
				'indexes' => array(
					'PRIMARY KEY'        => 'id',
					'UNIQUE KEY uk_slug' => 'slug',
				),
			),
			'compounds'     => array(
				'columns' => array(
					'id'                 => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'compound_key'       => 'VARCHAR(50) NOT NULL',
					'display_name'       => 'VARCHAR(100) NOT NULL',
					'unit'               => "VARCHAR(20) DEFAULT 'mcg/g'",
					'affects_dosing'     => 'TINYINT(1) DEFAULT 0',
					'calculation_weight' => 'DECIMAL(5,2) DEFAULT 1.00',
					'description'        => 'TEXT',
					'is_active'          => 'TINYINT(1) DEFAULT 1',
					'sort_order'         => 'INT DEFAULT 0',
					'created_at'         => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
				),
				'indexes' => array(
					'PRIMARY KEY'                => 'id',
					'UNIQUE KEY uk_compound_key' => 'compound_key',
				),
			),
			'submissions'   => array(
				'columns' => array(
					'id'               => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'type'             => 'VARCHAR(20) NOT NULL',
					'source'           => "VARCHAR(50) DEFAULT 'user_submit'",
					'data'             => 'LONGTEXT NOT NULL',
					'submitter_name'   => 'VARCHAR(255)',
					'submitter_email'  => 'VARCHAR(255)',
					'submitter_notes'  => 'TEXT',
					'submitter_source' => 'VARCHAR(255)',
					'testing_lab'      => 'VARCHAR(255)',
					'status'           => "VARCHAR(20) DEFAULT 'pending'",
					'admin_notes'      => 'TEXT',
					'reviewed_by'      => 'BIGINT UNSIGNED',
					'reviewed_at'      => 'DATETIME',
					'created_at'       => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
					'ip_address'       => 'VARCHAR(45)',
					'user_agent'       => 'TEXT',
				),
				'indexes' => array(
					'PRIMARY KEY'     => 'id',
					'KEY idx_status'  => 'status',
					'KEY idx_type'    => 'type',
					'KEY idx_source'  => 'source',
					'KEY idx_created' => 'created_at',
				),
			),
			'blacklist'     => array(
				'columns' => array(
					'id'         => 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT',
					'type'       => 'VARCHAR(20) NOT NULL',
					'value'      => 'VARCHAR(255) NOT NULL',
					'reason'     => 'TEXT',
					'is_active'  => 'TINYINT(1) DEFAULT 1',
					'created_at' => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
					'created_by' => 'BIGINT UNSIGNED',
				),
				'indexes' => array(
					'PRIMARY KEY'              => 'id',
					'UNIQUE KEY uk_type_value' => 'type, value',
					'KEY idx_type'             => 'type',
				),
			),
		);
	}

	/**
	 * Create missing tables and columns. dbDelta's report describes attempted
	 * changes, so install_database() also checks the resulting schema.
	 */
	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();

		foreach ( self::schema() as $table => $definition ) {
			$name  = $wpdb->prefix . 'adc_' . $table;
			$lines = array();
			foreach ( $definition['columns'] as $column => $type ) {
				$lines[] = "$column $type";
			}
			foreach ( $definition['indexes'] as $key => $columns ) {
				$lines[] = 'PRIMARY KEY' === $key ? "PRIMARY KEY  ($columns)" : "$key ($columns)";
			}
			dbDelta( "CREATE TABLE $name (\n" . implode( ",\n", $lines ) . "\n) $charset_collate;" );
			if ( $wpdb->last_error ) {
				self::$activation_errors[] = "Table {$table}: " . $wpdb->last_error;
			}
		}
	}

	/**
	 * Seed unit names for known product types and register missing types.
	 *
	 * Unit names drive the calculator's dose display ("5 gummies" instead of
	 * "5 pieces"). Idempotent: only rows still carrying the schema default
	 * ('pieces') are updated, so unit names an admin customized in the
	 * Product Types page are never overwritten. Product types referenced by
	 * edibles but absent from the types table (imported from the sheet before
	 * types auto-registration existed) are inserted so they appear in both
	 * the unit map and the admin UI.
	 *
	 * @since 2.26.1 (DB 2.1.0)
	 * @return void
	 */
	private static function sync_product_type_units() {
		global $wpdb;
		$prefix = $wpdb->prefix . 'adc_';

		$types_table   = $prefix . 'product_types';
		$edibles_table = $prefix . 'edibles';
		$unit_defaults = array(
			'chocolate'         => 'pieces',
			'gummy'             => 'gummies',
			'gummies'           => 'gummies',
			'capsule'           => 'capsules',
			'capsules'          => 'capsules',
			'tea'               => 'cups',
			'tincture'          => 'droppers',
			'microdose-candies' => 'candies',
			'drink-mix'         => 'packets',
			'granola'           => 'bars',
			'taffy'             => 'pieces',
			'other'             => 'pieces',
		);

		foreach ( $unit_defaults as $slug => $unit ) {
			if ( 'pieces' === $unit ) {
				continue; // Schema default already says pieces.
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$types_table}` SET unit_name = %s WHERE slug = %s AND ( unit_name = '' OR unit_name = 'pieces' )",
					$unit,
					$slug
				)
			);
			if ( false === $updated ) {
				self::$activation_errors[] = "Could not migrate product units for {$slug}. " . $wpdb->last_error;
				return;
			}
		}

		// Register product types that edibles reference but the table lacks.
		$missing = $wpdb->get_col(
			"SELECT DISTINCT e.product_type FROM `{$edibles_table}` e
			 LEFT JOIN `{$types_table}` t ON t.slug = e.product_type
			 WHERE t.id IS NULL AND e.product_type != ''"
		);
		if ( $wpdb->last_error ) {
			self::$activation_errors[] = 'Could not read missing product types. ' . $wpdb->last_error;
			return;
		}
		foreach ( $missing as $slug ) {
			$inserted = $wpdb->insert(
				$types_table,
				array(
					'name'       => ucwords( str_replace( '-', ' ', $slug ) ),
					'slug'       => $slug,
					'unit_name'  => $unit_defaults[ $slug ] ?? 'pieces',
					'sort_order' => 50,
				)
			);
			if ( false === $inserted ) {
				self::$activation_errors[] = 'Could not register a product type. ' . $wpdb->last_error;
				return;
			}
		}
	}

	/**
	 * Seed each empty table in one statement. A mid-batch failure must not leave
	 * a nonempty table that a retry would mistake for a complete catalog.
	 *
	 * @param string $table Plugin table suffix.
	 * @param array  $rows  Built-in defaults with matching column order.
	 */
	private static function seed_table( $table, $rows ) {
		global $wpdb;
		$name         = $wpdb->prefix . 'adc_' . $table;
		$columns      = implode( ', ', array_keys( $rows[0] ) );
		$placeholders = '(' . implode( ', ', array_fill( 0, count( $rows[0] ), '%s' ) ) . ')';
		$values       = implode( ', ', array_fill( 0, count( $rows ), $placeholders ) );
		$params       = array_merge( ...array_map( 'array_values', $rows ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per value, generated above.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT INTO `$name` ($columns) VALUES $values", $params ) );
		if ( count( $rows ) !== $inserted ) {
			self::$activation_errors[] = "Failed to insert defaults for {$table}. " . $wpdb->last_error;
		}
	}

	/**
	 * Insert default rows only for tables that passed the health check and are empty.
	 *
	 * @param array $tables Verified table details.
	 */
	private static function insert_default_data( $tables ) {
		if ( 0 === $tables['categories']['row_count'] ) {
			$categories = array(
				array(
					'name'       => 'Lab Tested',
					'slug'       => 'lab-tested',
					'type'       => 'both',
					'sort_order' => 1,
				),
				array(
					'name'       => 'House Strain',
					'slug'       => 'house-strain',
					'type'       => 'strain',
					'sort_order' => 2,
				),
				array(
					'name'       => 'Community',
					'slug'       => 'community',
					'type'       => 'both',
					'sort_order' => 3,
				),
				array(
					'name'       => 'Psilocybe cubensis',
					'slug'       => 'psilocybe-cubensis',
					'type'       => 'strain',
					'sort_order' => 10,
				),
				array(
					'name'       => 'Psilocybe cyanescens',
					'slug'       => 'psilocybe-cyanescens',
					'type'       => 'strain',
					'sort_order' => 11,
				),
				array(
					'name'       => 'Panaeolus cyanescens',
					'slug'       => 'panaeolus-cyanescens',
					'type'       => 'strain',
					'sort_order' => 12,
				),
				array(
					'name'       => 'Standard Potency',
					'slug'       => 'standard-potency',
					'type'       => 'strain',
					'sort_order' => 20,
				),
				array(
					'name'       => 'Moderate Potency',
					'slug'       => 'moderate-potency',
					'type'       => 'strain',
					'sort_order' => 21,
				),
				array(
					'name'       => 'High Potency',
					'slug'       => 'high-potency',
					'type'       => 'strain',
					'sort_order' => 22,
				),
				array(
					'name'       => 'Very High Potency',
					'slug'       => 'very-high-potency',
					'type'       => 'strain',
					'sort_order' => 23,
				),
			);
			self::seed_table( 'categories', $categories );
		}

		if ( 0 === $tables['product_types']['row_count'] ) {
			$product_types = array(
				array(
					'name'       => 'Chocolate',
					'slug'       => 'chocolate',
					'unit_name'  => 'pieces',
					'sort_order' => 1,
				),
				array(
					'name'       => 'Gummy',
					'slug'       => 'gummy',
					'unit_name'  => 'gummies',
					'sort_order' => 2,
				),
				array(
					'name'       => 'Capsule',
					'slug'       => 'capsule',
					'unit_name'  => 'capsules',
					'sort_order' => 3,
				),
				array(
					'name'       => 'Tea',
					'slug'       => 'tea',
					'unit_name'  => 'cups',
					'sort_order' => 4,
				),
				array(
					'name'       => 'Tincture',
					'slug'       => 'tincture',
					'unit_name'  => 'droppers',
					'sort_order' => 5,
				),
				array(
					'name'       => 'Other',
					'slug'       => 'other',
					'unit_name'  => 'pieces',
					'sort_order' => 99,
				),
			);
			self::seed_table( 'product_types', $product_types );
		}

		if ( 0 === $tables['compounds']['row_count'] ) {
			$compounds = array(
				array(
					'compound_key'       => 'psilocybin',
					'display_name'       => 'Psilocybin',
					'unit'               => 'mcg/g',
					'affects_dosing'     => 1,
					'calculation_weight' => 1.00,
					'sort_order'         => 1,
				),
				array(
					'compound_key'       => 'psilocin',
					'display_name'       => 'Psilocin',
					'unit'               => 'mcg/g',
					'affects_dosing'     => 1,
					'calculation_weight' => 1.00,
					'sort_order'         => 2,
				),
				array(
					'compound_key'       => 'norpsilocin',
					'display_name'       => 'Norpsilocin',
					'unit'               => 'mcg/g',
					'affects_dosing'     => 0,
					'calculation_weight' => 0.00,
					'sort_order'         => 3,
				),
				array(
					'compound_key'       => 'baeocystin',
					'display_name'       => 'Baeocystin',
					'unit'               => 'mcg/g',
					'affects_dosing'     => 0,
					'calculation_weight' => 0.00,
					'sort_order'         => 4,
				),
				array(
					'compound_key'       => 'norbaeocystin',
					'display_name'       => 'Norbaeocystin',
					'unit'               => 'mcg/g',
					'affects_dosing'     => 0,
					'calculation_weight' => 0.00,
					'sort_order'         => 5,
				),
				array(
					'compound_key'       => 'aeruginascin',
					'display_name'       => 'Aeruginascin',
					'unit'               => 'mcg/g',
					'affects_dosing'     => 0,
					'calculation_weight' => 0.00,
					'sort_order'         => 6,
				),
			);
			self::seed_table( 'compounds', $compounds );
		}

		if ( 0 === $tables['strains']['row_count'] ) {
			$strains = array(
				array(
					'short_code' => 'ZD-GT-001',
					'name'       => 'Golden Teacher',
					'category'   => 'standard-potency',
					'psilocybin' => 6200,
					'psilocin'   => 800,
				),
				array(
					'short_code' => 'ZD-BP-001',
					'name'       => 'B+',
					'category'   => 'standard-potency',
					'psilocybin' => 7000,
					'psilocin'   => 0,
				),
				array(
					'short_code' => 'ZD-PE-001',
					'name'       => 'Penis Envy',
					'category'   => 'high-potency',
					'psilocybin' => 12000,
					'psilocin'   => 3000,
				),
				array(
					'short_code' => 'ZD-APE-001',
					'name'       => 'Albino Penis Envy',
					'category'   => 'high-potency',
					'psilocybin' => 18000,
					'psilocin'   => 0,
				),
				array(
					'short_code' => 'ZD-EN-001',
					'name'       => 'Enigma',
					'category'   => 'very-high-potency',
					'psilocybin' => 18000,
					'psilocin'   => 4000,
				),
			);
			self::seed_table( 'strains', $strains );
		}
	}

	/**
	 * Set default plugin options, merging with any existing values.
	 *
	 * @return void
	 */
	private static function set_default_options() {
		$defaults = array(
			'template'                      => 'default',
			'default_tab'                   => 'mushrooms',
			'show_edibles'                  => true,
			'show_mushrooms'                => true,
			'show_quick_converter'          => true,
			'show_compound_breakdown'       => true,
			'show_safety_warning'           => true,
			'allow_custom'                  => true,
			'allow_submit'                  => true,
			'short_url_path'                => 'c',
			'short_code_prefix'             => 'ZD',
			'calculator_title'              => '🍄 Psilocybin Dosage Calculator',
			'calculator_subtitle'           => 'Psilocybin Dosage Calculator: For use with lab-tested mushrooms and edibles. Every mushroom is different; even ones growing side by side can be twice as strong as the other. Lab tests show some can be up to 80 times stronger than others. Strength depends on the strain, the grower, what they\'re grown on, how they\'re dried, and how they\'re stored.',
			'safety_items'                  => '<ul><li><strong>DO NOT</strong> drive or operate heavy machinery</li><li><strong>DO NOT</strong> mix with alcohol</li><li>RESEARCH all medications before use</li><li><strong>DO NOT</strong> take if you have heart problems</li></ul>',
			'disclaimer_text'               => 'For educational and spiritual purposes only.',
			'custom_css'                    => '',
			'auto_submit_unknown_qr'        => true,
			'submission_notification_email' => '',
		);

		$existing = get_option( 'adc_settings', array() );
		if ( ! is_array( $existing ) ) {
			self::$activation_errors[] = 'The existing calculator settings could not be read.';
			return;
		}
		$merged = array_merge( $defaults, $existing );
		if ( $merged !== $existing && ! update_option( 'adc_settings', $merged ) ) {
			self::$activation_errors[] = 'Could not save the default calculator settings.';
		}
	}
}
