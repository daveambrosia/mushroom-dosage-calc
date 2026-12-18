<?php
/**
 * BUG-013. Ordinary setup only exercised successful dbDelta calls.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise upgrades against fresh tables, including real database failures.
 */
class Test_ADC_Lifecycle extends WP_UnitTestCase {

	/**
	 * Original WordPress test table prefix.
	 *
	 * @var string
	 */
	private $original_prefix;

	/**
	 * Options to restore after DDL implicitly commits.
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * Real tables are needed because SHOW TABLES cannot see temporary tables.
	 */
	public function start_transaction(): void {}

	/**
	 * Isolate the plugin tables while keeping WordPress's own table names.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->original_prefix = $wpdb->prefix;
		$wpdb->prefix         .= 'life_' . wp_rand( 100000, 999999 ) . '_';
		ADC_DB::init();

		$options = array(
			'adc_settings',
			'adc_db_version',
			'adc_v2_migrated',
			'adc_activated_at',
			'adc_activation_errors',
			'adc_activation_warnings',
			'adc_flush_rewrite_needed',
			'_transient_adc_db_update_attempt',
			'_transient_timeout_adc_db_update_attempt',
		);
		foreach ( $options as $key ) {
			$this->options[ $key ] = get_option( $key );
			delete_option( $key );
		}
		ADC_DB::invalidate_cache();
	}

	/**
	 * Drop only this test's tables and restore the original site state.
	 */
	public function tear_down(): void {
		global $wpdb;
		foreach ( array( 'strains', 'edibles', 'categories', 'product_types', 'compounds', 'submissions', 'blacklist' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Remove only this test's isolated tables.
			$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}adc_{$table}`" );
		}
		$wpdb->prefix = $this->original_prefix;
		ADC_DB::init();
		foreach ( $this->options as $key => $value ) {
			if ( false === $value ) {
				delete_option( $key );
			} else {
				update_option( $key, $value );
			}
		}
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/**
	 * Intercept just the requested query, keeping induced SQL errors out of test output.
	 *
	 * @param callable $filter SQL failure injection.
	 */
	private function attempt_upgrade( callable $filter ): void {
		global $wpdb;
		update_option( 'adc_db_version', '2.0.0' );
		delete_option( 'adc_v2_migrated' );
		$previous = $wpdb->suppress_errors();
		add_filter( 'query', $filter );
		try {
			adc_check_db_update();
		} finally {
			remove_filter( 'query', $filter );
			$wpdb->suppress_errors( $previous );
		}
		$this->assertSame( '2.0.0', get_option( 'adc_db_version' ) );
		$this->assertFalse( get_option( 'adc_v2_migrated' ) );
		$this->assertNotEmpty( ADC_Activator::get_activation_errors() );
	}

	/**
	 * Check both initial seeding and idempotence after a successful retry.
	 */
	private function assert_installed(): void {
		global $wpdb;
		$this->assertSame( ADC_DB_VERSION, get_option( 'adc_db_version' ) );
		$this->assertNotEmpty( get_option( 'adc_v2_migrated' ) );
		$this->assertSame( array(), ADC_Activator::get_activation_errors() );
		$this->assertTrue( ADC_Activator::check_database_health()['ok'] );
		$seeds = array(
			'strains'       => 5,
			'categories'    => 10,
			'product_types' => 6,
			'compounds'     => 6,
		);
		foreach ( $seeds as $table => $count ) {
			$this->assertSame( $count, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}adc_{$table}" ), $table );
		}
	}

	/**
	 * Clean installation and reactivation must preserve the same seed rows.
	 */
	public function test_clean_activation_and_reactivation(): void {
		ADC_Activator::activate();
		$this->assert_installed();
		ADC_Activator::activate();
		$this->assert_installed();
	}

	/** IMP-008. Hyphens in valid short codes used to match SQL template cache wildcards. */
	public function test_imp008_activation_preserves_code_totals_while_clearing_template_cache(): void {
		global $wpdb;
		$key       = 'adc_code_opens_strain_adc-builtin-tpls';
		$transient = 'adc_builtin_tpls_' . md5( 'example' );
		$cache     = '_transient_' . $transient;
		$timeout   = '_transient_timeout_' . $transient;
		foreach ( array( $key, $cache, $timeout ) as $option ) {
			$this->options[ $option ] = get_option( $option );
			delete_option( $option );
		}
		ADC_Short_Code_Usage::record( 'strain', 'ADC-BUILTIN-TPLS' );
		set_transient( $transient, array( 'example' ), DAY_IN_SECONDS );
		$read = static function () use ( $wpdb, $key, $cache, $timeout ) {
			return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name IN (%s,%s,%s)", $key, $cache, $timeout ) );
		};
		$this->assertCount( 3, $read() );
		ADC_Activator::activate();
		$this->assertSame( array( $key ), $read() );
	}

	/**
	 * The update gate must throttle failed attempts without permanently skipping recovery.
	 */
	public function test_failed_table_creation_warns_and_retries_only_after_expiry(): void {
		$table = ADC_DB::table( 'blacklist' );
		$this->attempt_upgrade(
			static function ( $sql ) use ( $table ) {
				return str_starts_with( $sql, "CREATE TABLE $table " ) ? "CREATE TABLE $table (bad_column INVALID_TYPE)" : $sql;
			}
		);
		$this->assertFalse( ADC_Activator::check_database_health()['ok'] );
		ob_start();
		do_action( 'admin_notices' );
		$this->assertStringContainsString( 'Database update failed', ob_get_clean() );
		$this->assertNotFalse( get_transient( 'adc_db_update_attempt' ) );
		adc_check_db_update();
		$this->assertSame( '2.0.0', get_option( 'adc_db_version' ) );
		update_option( '_transient_timeout_adc_db_update_attempt', time() - 1 );
		adc_check_db_update();
		$this->assert_installed();
	}

	/** A named column may exist but be too narrow to store accepted values. */
	public function test_narrow_package_column_blocks_version_advance(): void {
		$this->attempt_upgrade(
			static function ( $sql ) {
				return str_replace( 'pieces_per_package INT UNSIGNED', 'pieces_per_package TINYINT UNSIGNED', $sql );
			}
		);
		$this->assertFalse( ADC_Activator::check_database_health()['ok'] );
		delete_transient( 'adc_db_update_attempt' );
		adc_check_db_update();
		$this->assert_installed();
	}

	/**
	 * A successful SQL statement can still leave an incomplete schema.
	 */
	public function test_missing_package_column_blocks_version_advance(): void {
		$this->attempt_upgrade(
			static function ( $sql ) {
				return str_replace( 'pieces_per_package INT UNSIGNED NOT NULL DEFAULT 1,', '', $sql );
			}
		);
		$this->assertFalse( ADC_Activator::check_database_health()['ok'] );
		delete_transient( 'adc_db_update_attempt' );
		adc_check_db_update();
		$this->assert_installed();
	}

	/**
	 * DDL success alone cannot prove that a code still identifies one record.
	 */
	public function test_missing_unique_key_blocks_upgrade_until_repair(): void {
		$this->attempt_upgrade(
			static function ( $sql ) {
				return str_replace( 'UNIQUE KEY uk_short_code (short_code),', '', $sql );
			}
		);
		$this->assertFalse( ADC_Activator::check_database_health()['ok'] );
		$this->assertTrue( ADC_Activator::repair_database()['success'] );
		$this->assert_installed();
	}

	/**
	 * Retrying a failed seed batch must fill all defaults exactly once.
	 */
	public function test_seed_failure_does_not_leave_an_incomplete_catalog(): void {
		$table = ADC_DB::table( 'strains' );
		$this->attempt_upgrade(
			static function ( $sql ) use ( $table ) {
				return str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, $table ) && str_contains( $sql, 'ZD-BP-001' )
					? "INSERT INTO `$table` (missing_column) VALUES (1)"
					: $sql;
			}
		);
		delete_transient( 'adc_db_update_attempt' );
		adc_check_db_update();
		$this->assert_installed();
	}

	/**
	 * A write error after schema creation must leave the upgrade retryable.
	 */
	public function test_unit_migration_failure_preserves_custom_units_and_retries(): void {
		global $wpdb;
		ADC_Activator::activate();
		$table = ADC_DB::table( 'product_types' );
		$wpdb->update( $table, array( 'unit_name' => 'pieces' ), array( 'slug' => 'gummy' ) );
		$wpdb->update( $table, array( 'unit_name' => 'mugs' ), array( 'slug' => 'tea' ) );
		$this->attempt_upgrade(
			static function ( $sql ) use ( $table ) {
				return str_starts_with( $sql, "UPDATE `$table` SET unit_name" ) && str_contains( $sql, "'gummy'" )
					? "UPDATE `$table` SET missing_column = 1"
					: $sql;
			}
		);
		$this->assertSame( 'pieces', $wpdb->get_var( "SELECT unit_name FROM $table WHERE slug = 'gummy'" ) );
		delete_transient( 'adc_db_update_attempt' );
		adc_check_db_update();
		$this->assert_installed();
		$this->assertSame( 'gummies', $wpdb->get_var( "SELECT unit_name FROM $table WHERE slug = 'gummy'" ) );
		$this->assertSame( 'mugs', $wpdb->get_var( "SELECT unit_name FROM $table WHERE slug = 'tea'" ) );
	}
}
