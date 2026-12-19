<?php
/**
 * REST and scan collection regression tests.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Public and admin REST behavior across the model boundary. */
class Test_ADC_Request_Contracts extends WP_UnitTestCase {
	/**
	 * Client address before the test overrides it.
	 *
	 * @var string|null
	 */
	private $ip;

	/**
	 * Initialize the plugin tables for this suite.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/**
	 * Isolate the client address and enable both collection paths.
	 */
	public function set_up(): void {
		parent::set_up();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restore the original test environment without transforming it.
		$this->ip               = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '192.0.2.107';
		ADC_DB::invalidate_cache();
		ADC_DB::update_settings(
			array(
				'allow_submit'           => true,
				'auto_submit_unknown_qr' => true,
			)
		);
	}

	/**
	 * Restore the client address and invalidate cached data.
	 */
	public function tear_down(): void {
		$_SERVER['REMOTE_ADDR'] = $this->ip;
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/**
	 * Dispatch a JSON POST request to the plugin API.
	 *
	 * @param string     $route Relative route within adc/v1.
	 * @param array|null $data  Request body or null for the strain fixture.
	 *
	 * @return WP_REST_Response Route response.
	 */
	private function post( $route = 'submit', $data = null ) {
		$request = new WP_REST_Request( 'POST', '/adc/v1/' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				$data ?? array(
					'type' => 'strain',
					'data' => array(
						'name'       => 'Fixture',
						'psilocybin' => 1000,
					),
				)
			)
		);
		return rest_do_request( $request );
	}

	/**
	 * Enforce the advertised submission setting on manual writes.
	 */
	public function test_bug009_settings_and_manual_collection() {
		ADC_DB::update_settings(
			array(
				'allow_submit'                  => false,
				'submission_notification_email' => 'fixture@example.org',
			)
		);
		$sent = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$sent ) {
				++$sent;
				return true;
			}
		);
		$before   = ADC_Submissions::get_all();
		$response = $this->post();
		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( rest_do_request( '/adc/v1/settings' )->get_data()['allow_submissions'] );
		$this->assertSame( $before, ADC_Submissions::get_all() );
		$this->assertSame( 0, $sent );
		ADC_DB::update_settings( array( 'allow_submit' => true ) );
		$this->assertTrue( rest_do_request( '/adc/v1/settings' )->get_data()['allow_submissions'] );
		$this->assertSame( 200, $this->post()->get_status() );
		$this->assertSame( 1, $sent );
	}

	/**
	 * Process a legacy scan and restore the original query parameters.
	 *
	 * @param array $args Scan query parameters.
	 */
	private function scan( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the test environment for exact restoration in finally.
		$original = $_GET;
		try {
			$_GET = $args;
			ADC_QR_Handler::process_legacy_request();
		} finally {
			$_GET = $original;
		}
	}

	/**
	 * Fill the hourly quota for one client and source.
	 *
	 * @param string $source Submission origin.
	 * @param string $ip     Client address.
	 */
	private function seed_quota( $source, $ip = '192.0.2.107' ) {
		for ( $i = 0; $i < 5; ++$i ) {
			$this->assertIsInt(
				ADC_Submissions::create(
					array(
						'source'     => $source,
						'ip_address' => $ip,
					)
				)
			);
		}
	}

	/**
	 * Prevent legacy parameters on compact links from creating submissions.
	 */
	public function test_bug011_compact_link_with_legacy_query_never_enqueues() {
		$before = ADC_Submissions::get_all();
		$this->scan(
			array(
				'd'    => 't_s~n_Scan~pb_1000',
				'data' => 'name:Other,psilocybin:1000',
			)
		);
		$this->assertSame( $before, ADC_Submissions::get_all() );
	}

	/**
	 * Allow manual submissions after the scan quota fills.
	 */
	public function test_bug011_scans_do_not_exhaust_manual_quota() {
		$this->seed_quota( 'qr_scan' );
		$this->assertSame( 200, $this->post()->get_status() );
		$before = ADC_Submissions::get_all();
		$this->scan(
			array(
				'strain'     => 'Scan extra',
				'psilocybin' => '1000',
			)
		);
		$this->assertSame( $before, ADC_Submissions::get_all() );
	}

	/**
	 * Allow legacy scans after the manual quota fills.
	 */
	public function test_bug011_manual_quota_does_not_prevent_legacy_scan() {
		$this->seed_quota( 'user_submit' );
		$this->assertSame( 429, $this->post()->get_status() );
		ADC_DB::update_settings( array( 'allow_submit' => false ) );
		$before = count( ADC_Submissions::get_all() );
		$this->scan( array( 'd' => 't_s~n_Scan~pb_1000' ) );
		$this->assertCount( $before, ADC_Submissions::get_all() );
		$this->scan(
			array(
				'strain'     => 'Scan allowed',
				'psilocybin' => '1000',
			)
		);
		$this->assertCount( $before + 1, ADC_Submissions::get_all() );
		ADC_DB::update_settings( array( 'auto_submit_unknown_qr' => false ) );
		$this->scan(
			array(
				'strain'     => 'Scan disabled',
				'psilocybin' => '1000',
			)
		);
		$this->assertCount( $before + 1, ADC_Submissions::get_all() );
	}

	/**
	 * Charge unknown records to both quotas until they expire.
	 */
	public function test_bug011_unknown_sources_charge_both_until_hour_boundary() {
		global $wpdb;
		$this->seed_quota( 'unknown' );
		$this->seed_quota( 'unknown', '192.0.2.108' );
		$this->assertSame( 429, $this->post()->get_status() );
		$before = count( ADC_Submissions::get_all() );
		$this->scan(
			array(
				'strain'     => 'Scan unknown',
				'psilocybin' => '1000',
			)
		);
		$this->assertCount( $before, ADC_Submissions::get_all() );
		$table = ADC_DB::table( 'submissions' );
		$wpdb->query( "UPDATE $table SET created_at = NOW() - INTERVAL 1 HOUR WHERE ip_address = '192.0.2.107'" );
		$this->assertSame( 200, $this->post()->get_status() );
		$this->scan(
			array(
				'strain'     => 'Scan expired',
				'psilocybin' => '1000',
			)
		);
		$this->assertCount( $before + 2, ADC_Submissions::get_all() );
	}

	/**
	 * Exercise both catalog APIs with their corresponding models.
	 *
	 * @return array Route names, model classes and grouping parameters.
	 */
	public static function catalogs() {
		return array( array( 'strains', 'ADC_Strains', 'category' ), array( 'edibles', 'ADC_Edibles', 'product_type' ) );
	}

	/**
	 * Check combined potency boundaries and cache reuse for unfiltered lists.
	 *
	 * @dataProvider catalogs
	 *
	 * @param string $kind  Catalog route segment.
	 * @param string $model Catalog model class.
	 * @param string $group Grouping filter name.
	 */
	public function test_bug012_cache_and_combined_filter( $kind, $model, $group ) {
		$id = $model::create(
			array(
				'name'       => 'FilterProbe',
				'psilocybin' => 4000,
				'psilocin'   => 709,
				$group       => 'testgroup',
			)
		);
		$this->assertIsInt( $id );
		$keys    = array();
		$queries = 0;
		add_action(
			version_compare( get_bloginfo( 'version' ), '6.8', '<' ) ? 'setted_transient' : 'set_transient',
			static function ( $key ) use ( &$keys, $kind ) {
				if ( preg_match( '/^adc_(rest_)?' . $kind . '_/', $key ) ) {
					$keys[] = $key;
				}
			}
		);
		$table = ADC_DB::table( $kind );
		add_filter(
			'query',
			static function ( $sql ) use ( &$queries, $table ) {
				if ( preg_match( "/SELECT .*FROM $table\b/is", $sql ) ) {
					++$queries;
				}
				return $sql;
			}
		);
		$list = static function ( $params = array() ) use ( $kind ) {
			$request = new WP_REST_Request( 'GET', '/adc/v1/' . $kind );
			$request->set_query_params( $params );
			return array_column( rest_do_request( $request )->get_data()[ $kind ], 'name' );
		};
		$this->assertContains( 'FilterProbe', $list() );
		$this->assertContains( 'FilterProbe', $list() );
		$this->assertSame( 1, $queries );
		$this->assertCount( 2, $keys );
		$keys = array();
		foreach ( array(
			'search'      => 'Probe',
			$group        => 'testgroup',
			'min_potency' => 4709,
			'max_potency' => 4709,
		) as $key => $filter ) {
			$this->assertContains( 'FilterProbe', $list( array( $key => $filter ) ) );
		}
		$this->assertNotContains( 'FilterProbe', $list( array( 'max_potency' => 4708 ) ) );
		$this->assertSame( array(), $keys );
		$this->assertSame( 6, $queries );
		$model::update( $id, array( 'name' => 'UpdatedProbe' ) );
		$this->assertContains( 'UpdatedProbe', $list() );
		$model::delete( $id );
		$this->assertNotContains( 'UpdatedProbe', $list() );
	}

	/**
	 * Distinguish catalog validation failures from storage errors.
	 *
	 * @dataProvider catalogs
	 *
	 * @param string $kind  Catalog route segment.
	 * @param string $model Catalog model class.
	 */
	public function test_imp005_create_errors( $kind, $model ) {
		global $wpdb;
		$route = 'admin/' . $kind;
		$valid = array(
			'name'       => 'CreatedProbe',
			'psilocybin' => 4000,
		);
		$this->assertSame( 401, $this->post( $route, $valid )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post( $route, $valid )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$table    = ADC_DB::table( $kind );
		$before   = $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		$response = $this->post( $route, array() );
		$this->assertSame( 'validation_error', $response->get_data()['code'] );
		$this->assertSame( 400, $response->get_status() );
		$fail = static function ( $sql ) use ( $table ) {
			return str_starts_with( $sql, "INSERT INTO `$table`" ) ? '' : $sql;
		};
		add_filter( 'query', $fail );
		$response = $this->post( $route, $valid );
		remove_filter( 'query', $fail );
		$this->assertSame( 'db_error', $response->get_data()['code'] );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( $before, $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) );
		$this->assertSame( 200, $this->post( $route, $valid )->get_status() );
	}

	/** Cover every declared method, including both update verbs and Sheets. */
	public function test_security_privileged_methods(): void {
		$routes = rest_get_server()->get_routes();
		$roles  = array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ), self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$before = ADC_Submissions::count_by_status();
		foreach ( $roles as $index => $id ) {
			wp_set_current_user( $id );
			$count = 0;
			foreach ( $routes as $route => $handlers ) {
				if ( ! preg_match( '#^/adc/v1/(admin|sheets)/#', $route ) ) {
					continue;
				}
				foreach ( $handlers as $handler ) {
					foreach ( array_keys( $handler['methods'] ) as $method ) {
						++$count;
						$request = new WP_REST_Request( $method, str_replace( '(?P<id>\d+)', '9999999', $route ) );
						$this->assertSame( 2 === $index, call_user_func( $handler['permission_callback'], $request ), $route );
						if ( 2 !== $index ) {
							$this->assertContains( rest_do_request( $request )->get_status(), array( 401, 403 ), $route );
						}
					}
				}
			}
			$this->assertSame( 15, $count );
		}
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
	}
}
