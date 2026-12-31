<?php
/**
 * BUG-027. Public submission tests previously exercised quotas and validation
 * without an equivalent product already in the catalog.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Check duplicate handling before a pending submission or email is created. */
class Test_ADC_Submission_Duplicates extends WP_UnitTestCase {

	/**
	 * Original client address.
	 *
	 * @var string|null
	 */
	private $ip;

	/**
	 * Number of intercepted notifications.
	 *
	 * @var int
	 */
	private $sent = 0;

	/** Install plugin tables before each test runs in its own transaction. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** Enable both public submission paths and capture notifications. */
	public function set_up(): void {
		parent::set_up();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Save the original address for restoration.
		$this->ip               = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '192.0.2.127';
		ADC_DB::invalidate_cache();
		ADC_DB::update_settings(
			array(
				'allow_submit'                  => true,
				'auto_submit_unknown_qr'        => true,
				'submission_notification_email' => 'fixture@example.org',
			)
		);
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->sent;
				return true;
			}
		);
	}

	/** Restore the client address and cached settings. */
	public function tear_down(): void {
		$_SERVER['REMOTE_ADDR'] = $this->ip;
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/**
	 * Submit through the public JSON route.
	 *
	 * @param string $type Product type.
	 * @param array  $data Submitted fields.
	 * @return WP_REST_Response
	 */
	private function submit( $type, $data ) {
		$request = new WP_REST_Request( 'POST', '/adc/v1/submit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( compact( 'type', 'data' ) ) );
		return rest_do_request( $request );
	}

	/**
	 * Both public and hidden products must prevent duplicate submissions.
	 *
	 * @return array
	 */
	public static function products(): array {
		return array(
			'active strain'   => array( 'strain', 1 ),
			'active edible'   => array( 'edible', 1 ),
			'inactive strain' => array( 'strain', 0 ),
			'inactive edible' => array( 'edible', 0 ),
		);
	}

	/**
	 * Show a usable code only for an active product, even on a direct POST.
	 *
	 * @dataProvider products
	 * @param string $type   Product type.
	 * @param int    $active Catalog visibility.
	 */
	public function test_bug027_public_duplicate_never_enters_queue( $type, $active ): void {
		$data = array(
			'name'       => 'BUG027 ' . wp_generate_uuid4(),
			'psilocybin' => 1000,
		);
		if ( 'edible' === $type ) {
			$data['pieces_per_package'] = 12;
		}
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$id    = $model::create( $data + array( 'is_active' => $active ) );
		$this->assertIsInt( $id );
		$original = $model::get( $id );
		$before   = ADC_Submissions::count_by_status();
		if ( 'edible' === $type ) {
			unset( $data['pieces_per_package'] );
			$data['piecesPerPackage'] = '12';
		}
		$data['psilocybin'] = '1000.0';
		$response           = $this->submit( $type, $data );
		$this->assertSame( 409, $response->get_status() );
		$body = $response->get_data();
		$this->assertSame( 'duplicate_product', $body['code'] );
		if ( $active ) {
			$this->assertSame( $original['short_code'], $body['data']['short_code'] );
			$this->assertStringNotContainsString( $original['short_code'], $body['message'] );
			$this->assertStringContainsString( 'already in the catalog', $body['message'] );
		} else {
			$this->assertArrayNotHasKey( 'short_code', $body['data'] );
			$this->assertStringNotContainsString( $original['short_code'], wp_json_encode( $body ) );
		}
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
		$this->assertSame( $original, $model::get( $id ) );
	}

	/** Two active legacy catalogs can share a code. Never suggest an untyped link. */
	public function test_bug030_public_edible_duplicate_names_the_product_type_without_the_ambiguous_code(): void {
		global $wpdb;
		$code = 'SHARED-030';
		$data = array(
			'name'               => 'BUG030 ' . wp_generate_uuid4(),
			'psilocybin'         => 1000,
			'pieces_per_package' => 8,
		);
		$this->assertIsInt( ADC_Strains::create( array( 'short_code' => $code ) + $data ) );
		$id = ADC_Edibles::create( $data );
		$this->assertIsInt( $id );
		$this->assertSame( 1, $wpdb->update( ADC_DB::table( 'edibles' ), array( 'short_code' => $code ), array( 'id' => $id ) ) );
		$before   = ADC_Submissions::count_by_status();
		$response = $this->submit( 'edible', $data );
		$this->assertSame( 409, $response->get_status() );
		$body = $response->get_data();
		$this->assertStringNotContainsString( $code, $body['message'] );
		$this->assertStringContainsString( 'Edibles', $body['message'] );
		$this->assertStringNotContainsString( 'short link', $body['message'] );
		$this->assertArrayNotHasKey( 'short_code', $body['data'] );
		$this->assertSame( $id, ADC_Edibles::update( $id, array( 'is_active' => 0 ) ) );
		$hidden = $this->submit( 'edible', $data );
		$this->assertSame( 409, $hidden->get_status() );
		$this->assertStringNotContainsString( $code, wp_json_encode( $hidden->get_data() ) );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
	}

	/** A real change to potency under the same name should reach moderation. */
	public function test_bug027_public_distinct_product_enters_queue_once(): void {
		$data = array(
			'name'       => 'BUG027 ' . wp_generate_uuid4(),
			'psilocybin' => 1000,
		);
		$this->assertIsInt( ADC_Strains::create( $data ) );
		$before           = ADC_Submissions::count_by_status();
		$data['psilocin'] = 1;
		$response         = $this->submit( 'strain', $data );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before['pending'] + 1, ADC_Submissions::count_by_status()['pending'] );
		$this->assertSame( 1, $this->sent );
	}

	/** Passive scans of known products must still load the calculator locally. */
	public function test_bug027_known_legacy_scan_skips_queue_mail_and_quota(): void {
		$name = 'BUG027 ' . wp_generate_uuid4();
		$this->assertIsInt(
			ADC_Strains::create(
				array(
					'name'       => $name,
					'psilocybin' => 1000,
				)
			)
		);
		$before   = ADC_Submissions::count_by_status();
		$key      = 'adc_qr_scan_rl_' . md5( ADC_REST_API::get_client_ip() );
		$attempts = get_transient( $key );
		// phpcs:ignore WordPress.Security.NonceVerification -- Restore the original query after exercising the scan.
		$original = $_GET;
		try {
			$_GET   = array(
				'strain'     => $name,
				'psilocybin' => '1000',
			);
			$parsed = ADC_QR_Handler::process_legacy_request();
		} finally {
			$_GET = $original;
		}
		$this->assertSame( $name, $parsed['name'] );
		$this->assertSame( 1000, $parsed['psilocybin'] );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
		$this->assertSame( $attempts, get_transient( $key ) );
	}

	/** Another writer can add the name with a different batch before the scan gets the lock. */
	public function test_bug031_recheck_legacy_name_when_waiting_for_catalog_writer(): void {
		global $wpdb;
		$name    = 'BUG031 ' . wp_generate_uuid4();
		$written = false;
		$at_lock = static function ( $sql ) use ( $wpdb, $name, &$written ) {
			if ( ! $written && str_contains( $sql, 'GET_LOCK(' ) ) {
				$written = $wpdb->insert(
					ADC_DB::table( 'strains' ),
					array(
						'short_code'   => 'TEST-LATE-031',
						'name'         => $name,
						'batch_number' => 'Later',
						'psilocybin'   => 1200,
					)
				);
			}
			return $sql;
		};
		$before  = ADC_Submissions::count_by_status();
		$key     = 'adc_qr_scan_rl_' . md5( ADC_REST_API::get_client_ip() );
		$prior   = get_transient( $key );
		// phpcs:ignore WordPress.Security.NonceVerification -- Restore the original query after exercising the scan.
		$original = $_GET;
		add_filter( 'query', $at_lock );
		try {
			$_GET = array(
				'strain'     => $name,
				'batch'      => 'Original',
				'psilocybin' => '1000',
			);
			$this->assertSame( 'Original', ADC_QR_Handler::process_legacy_request()['batch_number'] );
		} finally {
			remove_filter( 'query', $at_lock );
			$_GET = $original;
		}
		$this->assertSame( 1, $written );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
		$this->assertSame( $prior, get_transient( $key ) );
	}

	/** The catalog guard treats the missing final unit in an older label as equivalent. */
	public function test_bug031_known_legacy_label_does_not_charge_scan_quota(): void {
		$name = 'BUG031 ' . wp_generate_uuid4();
		$this->assertIsInt(
			ADC_Strains::create(
				array(
					'name'       => $name . ' (1,000 mcg)',
					'psilocybin' => 1000,
				)
			)
		);
		$key      = 'adc_qr_scan_rl_' . md5( ADC_REST_API::get_client_ip() );
		$before   = ADC_Submissions::count_by_status();
		$attempts = get_transient( $key );
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the request when exercising a legacy scan.
		$original = $_GET;
		try {
			$_GET = array(
				'strain'     => $name . ' (1,000)',
				'psilocybin' => '1000',
			);
			$this->assertSame( 1000, ADC_QR_Handler::process_legacy_request()['psilocybin'] );
		} finally {
			$_GET = $original;
		}
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
		$this->assertSame( $attempts, get_transient( $key ) );
	}

	/** Quota and duplicate tests never forced a database diagnostic. */
	public function test_private_insert_failure(): void {
		global $wpdb;
		$table  = ADC_DB::table( 'submissions' );
		$fail   = static fn( $sql ) => str_starts_with( $sql, "INSERT INTO `$table`" ) ? 'INSERT INTO missing_private_marker VALUES (1)' : $sql;
		$data   = array(
			'name'       => 'PrivateFixture',
			'psilocybin' => 1200,
		);
		$before = ADC_Submissions::count_by_status();
		$file   = tempnam( sys_get_temp_dir(), 'adc' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Capture and restore the test process log.
		$old = ini_set( 'error_log', $file );
		add_filter( 'query', $fail );
		try {
			$response = $this->submit( 'strain', $data );
			$log      = file_get_contents( $file );
		} finally {
			remove_filter( 'query', $fail );
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Capture and restore the test process log.
			ini_set( 'error_log', $old );
			wp_delete_file( $file );
		}
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
		$body = $response->get_data();
		$this->assertDoesNotMatchRegularExpression( '/private_marker|INSERT INTO|PrivateFixture/i', wp_json_encode( $body ) . $log );
		$this->assertSame( 'db_error', $body['code'] );
		$this->assertStringContainsString( $body['data']['reference'], $log );
		$this->assertSame( 200, $this->submit( 'strain', $data )->get_status() );
		$this->assertSame( 1, $this->sent );
	}

	/** Check the queue boundary independently of product validation. */
	public function test_private_moderation_fields(): void {
		$mail = '';
		add_filter(
			'pre_wp_mail',
			static function ( $result, $args ) use ( &$mail ) {
				$mail .= $args['subject'] . $args['message'];
				return true;
			},
			20,
			2
		);
		foreach ( array( 'strain', 'edible' ) as $type ) {
			foreach ( array( 'qr_scan', 'user_submit' ) as $source ) {
				$id = ADC_Submissions::create(
					array(
						'type'            => $type,
						'source'          => $source,
						'data'            => array(
							'name'               => wp_generate_uuid4(),
							'psilocybin'         => 500,
							'pieces_per_package' => 4,
						),
						'submitter_name'  => 'PrivateName',
						'submitter_email' => 'privateemail@example.org',
						'submitter_notes' => 'PrivateNote',
						'ip_address'      => '192.0.2.199',
						'user_agent'      => 'PrivateAgent',
					)
				);
				$this->assertSame( 'PrivateNote', ADC_Submissions::get( $id )['submitter_notes'] );
				$product = ADC_Submissions::approve( $id, 'PrivateReview' );
				$this->assertIsInt( $product );
				ADC_Submissions::delete( $id );
				$model   = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
				$row     = $model::get( $product );
				$pattern = '/Private(?:Name|Note|Review|Agent|Email)|192\.0\.2\.199/i';
				$this->assertDoesNotMatchRegularExpression( $pattern, wp_json_encode( $row ) . $mail );
				$this->assertDoesNotMatchRegularExpression( $pattern, wp_json_encode( $model::format_for_api( $row ) ) );
				$request  = new WP_REST_Request( 'GET', '/adc/v1/admin/' . $type . 's/export' );
				$callback = 'admin_export_' . $type . 's';
				foreach ( array( 'csv', 'json' ) as $format ) {
					$request->set_param( 'format', $format );
					$body = ADC_REST_API::$callback( $request )->get_data();
					$this->assertStringContainsString( $row['short_code'], $body );
					$this->assertDoesNotMatchRegularExpression( $pattern, $body );
				}
				$items  = array_column( json_decode( $body, true ), null, 'short_code' );
				$backup = $items[ $row['short_code'] ];
				$model::delete( $product );
				require_once ADC_PLUGIN_DIR . 'admin/class-adc-json-importer.php';
				$restore  = new ReflectionMethod( ADC_JSON_Importer::class, 'save_product' );
				$restored = $restore->invoke( null, $type, 'skip', $backup, $backup );
				$this->assertIsInt( $restored );
				$this->assertDoesNotMatchRegularExpression( $pattern, wp_json_encode( $model::get( $restored ) ) );
			}
		}
		$this->assertStringContainsString( 'admin.php?page=dosage-calculator-submissions', $mail );
	}

	/** Bound metadata too, even for a tiny product. */
	public function test_private_request_limit(): void {
		$request = new WP_REST_Request( 'POST', '/adc/v1/submit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'type'  => 'strain',
					'data'  => array(
						'name'       => 'Bound',
						'psilocybin' => 1,
					),
					'notes' => str_repeat( 'a', 65536 ),
				)
			)
		);
		$this->assertSame( 413, rest_do_request( $request )->get_status() );
	}
}
