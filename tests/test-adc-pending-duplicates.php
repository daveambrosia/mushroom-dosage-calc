<?php
/**
 * BUG-031. The catalog tests missed repeats while the first copy awaited review.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise public submissions, legacy QR collection and the shared queue. */
class Test_ADC_Pending_Duplicates extends WP_UnitTestCase {

	/**
	 * Intercepted notifications.
	 *
	 * @var int
	 */
	private $sent = 0;

	/** Install the catalog and queue before the test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** Enable both submission paths and keep notification mail local. */
	public function set_up(): void {
		parent::set_up();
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

	/** Discard test settings. */
	public function tear_down(): void {
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/** Even a different visitor must get a generic conflict without a second email. */
	public function test_bug031_repeat_manual_submission_returns_private_conflict(): void {
		$name = 'BUG031 ' . wp_generate_uuid4();
		$id   = ADC_Submissions::create(
			array(
				'data'            => array(
					'name'       => $name . ' (1,000)',
					'psilocybin' => 1000,
				),
				'submitter_email' => 'original@example.org',
				'ip_address'      => '192.0.2.31',
			)
		);
		$this->assertIsInt( $id );
		$first   = ADC_Submissions::get( $id );
		$before  = ADC_Submissions::count_by_status();
		$data    = array(
			'name'       => '  ' . strtolower( $name ) . '   (1,000 mcg)',
			'psilocybin' => '1000.0',
			'psilocin'   => 0,
			'category'   => 'ignored',
		);
		$request = new WP_REST_Request( 'POST', '/adc/v1/submit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'type' => 'strain',
					'data' => $data,
				)
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 409, $response->get_status() );
		$body = $response->get_data();
		$this->assertSame( 'duplicate_pending', $body['code'] );
		$this->assertSame( array( 'status' => 409 ), $body['data'] );
		$this->assertStringNotContainsString( $first['submitter_email'], $body['message'] );
		$this->assertStringNotContainsString( (string) $id, $body['message'] );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( $first, ADC_Submissions::get( $id ) );
		$this->assertSame( 1, $this->sent );
	}

	/** A second scan must count without storing the next visitor's information. */
	public function test_bug031_repeat_legacy_qr_counts_on_original_row(): void {
		$before = ADC_Submissions::count_by_status();
		// phpcs:ignore WordPress.Security.NonceVerification -- Restore the original query after exercising the scan.
		$query = $_GET;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Save the original client address for restoration.
		$ip = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_GET                   = array(
				'type'     => 'edible',
				'pname'    => 'BUG031 ' . wp_generate_uuid4(),
				'brand'    => 'First Brand',
				'total_mg' => '8',
				'pieces'   => '8',
			);
			$_SERVER['REMOTE_ADDR'] = '192.0.2.131';
			$product                = ADC_QR_Handler::process_legacy_request();
			$this->assertSame( $before['pending'] + 1, ADC_Submissions::count_by_status()['pending'] );
			$first                  = ADC_Submissions::get_all(
				array(
					'orderby' => 'id',
					'limit'   => 1,
				)
			)[0];
			$_SERVER['REMOTE_ADDR'] = '192.0.2.132';
			$_GET['brand']          = 'first brand';
			$this->assertSame( 'first brand', ADC_QR_Handler::process_legacy_request()['brand'] );
			ADC_QR_Handler::process_legacy_request();
		} finally {
			$_GET                   = $query;
			$_SERVER['REMOTE_ADDR'] = $ip;
		}
		$this->assertSame( $before['pending'] + 1, ADC_Submissions::count_by_status()['pending'] );
		$this->assertSame( 1, $this->sent );
		$this->assertSame( 1, ADC_Submissions::qr_scan_count( $first ) );
		$after = ADC_Submissions::get( $first['id'] );
		$this->assertSame( 3, ADC_Submissions::qr_scan_count( $after ) );
		$product['_adc_qr_scans'] = 3;
		$this->assertSame( $product, json_decode( $after['data'], true ) );
		$first['data'] = $after['data'];
		$this->assertSame( $first, $after );
	}

	/** Neither path can create a second row or alter a different source's data. */
	public function test_bug031_cross_source_repeats_and_client_supplied_counts(): void {
		$data = array(
			'name'          => 'BUG031 ' . wp_generate_uuid4(),
			'psilocybin'    => 1000,
			'_adc_qr_scans' => 999,
		);
		$qr   = array(
			'source' => 'qr_scan',
			'data'   => wp_json_encode(
				$data + array(
					'type' => 'strain',
					't'    => 'm',
				)
			),
		);
		$id   = ADC_Submissions::create( compact( 'data' ) );
		$this->assertIsInt( $id );
		$manual = ADC_Submissions::get( $id );
		$before = ADC_Submissions::count_by_status();
		ADC_Submissions::create( $qr );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( $manual, ADC_Submissions::get( $id ) );
		$this->assertArrayNotHasKey( '_adc_qr_scans', json_decode( $manual['data'], true ) );
		$this->assertSame( 0, ADC_Submissions::qr_scan_count( $manual ) );
		$this->assertTrue( ADC_Submissions::reject( $id ) );

		$scan = ADC_Submissions::create( $qr );
		$this->assertIsInt( $scan );
		$first  = ADC_Submissions::get( $scan );
		$before = ADC_Submissions::count_by_status();
		$this->assertSame( 1, json_decode( $first['data'], true )['_adc_qr_scans'] );
		$result = ADC_Submissions::create( compact( 'data' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_pending', $result->get_error_code() );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( $first, ADC_Submissions::get( $scan ) );
		$this->assertSame( 2, $this->sent );
	}

	/** Historical duplicates can include an earlier manual copy and several QR rows. */
	public function test_bug031_mixed_history_counts_only_the_oldest_pending_qr(): void {
		global $wpdb;
		$data = array(
			'name'       => 'BUG031 ' . wp_generate_uuid4(),
			'psilocybin' => 1000,
		);
		$rows = array();
		foreach ( array( 'user_submit', 'unknown', 'qr_scan', 'qr_scan' ) as $source ) {
			$row = array(
				'type'   => 'strain',
				'source' => $source,
				'data'   => wp_json_encode( $data ),
			);
			$this->assertSame( 1, $wpdb->insert( ADC_DB::table( 'submissions' ), $row ) );
			$rows[] = ADC_Submissions::get( $wpdb->insert_id );
		}
		$before = ADC_Submissions::count_by_status();
		$result = ADC_Submissions::create( $row );
		$this->assertSame( 2, ADC_Submissions::qr_scan_count( ADC_Submissions::get( $rows[2]['id'] ) ) );
		$this->assertSame( (int) $rows[2]['id'], $result );
		foreach ( array( 0, 1, 3 ) as $index ) {
			$this->assertSame( $rows[ $index ], ADC_Submissions::get( $rows[ $index ]['id'] ) );
		}
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 0, $this->sent );
	}

	/** An old QR record starts at one. Keep its exact field names through approval. */
	public function test_bug031_legacy_payload_still_approves_after_repeat(): void {
		global $wpdb;
		$data = array(
			'name'             => 'BUG031 ' . wp_generate_uuid4(),
			'piecesPerPackage' => '4',
			'psilocybin'       => '1000',
			'product_type'     => 'chocolate',
		);
		$qr   = array(
			'type'   => 'edible',
			'source' => 'qr_scan',
		);
		$this->assertSame( 1, $wpdb->insert( ADC_DB::table( 'submissions' ), $qr + array( 'data' => wp_json_encode( $data ) ) ) );
		$id = $wpdb->insert_id;
		$this->assertSame( 1, ADC_Submissions::qr_scan_count( ADC_Submissions::get( $id ) ) );
		$qr['data'] = array(
			'name'               => $data['name'],
			'pieces_per_package' => 4,
			'psilocybin'         => 1000,
			'type'               => 'edible',
			't'                  => 'm',
			'product_type'       => 'other',
		);
		ADC_Submissions::create( $qr );
		$this->assertSame( 0, $this->sent );
		$data['_adc_qr_scans'] = 2;
		$this->assertSame( $data, json_decode( ADC_Submissions::get( $id )['data'], true ) );
		$product = ADC_Submissions::approve( $id );
		$this->assertIsInt( $product );
		$saved = ADC_Edibles::get( $product );
		$this->assertSame( 4, (int) $saved['pieces_per_package'] );
		$this->assertSame( 'chocolate', $saved['product_type'] );
	}

	/** Identity depends on all amounts, batch, brand and package size. */
	public function test_bug031_distinct_products_and_catalog_precedence(): void {
		$type = 'edible';
		$data = array(
			'name'               => 'BUG031 ' . wp_generate_uuid4(),
			'pieces_per_package' => 4,
			'psilocybin'         => 1000,
			'brand'              => 'Brand',
			'batch_number'       => 'Batch A',
		);
		$this->assertIsInt( ADC_Submissions::create( compact( 'type', 'data' ) ) );
		foreach ( array(
			'pieces_per_package' => 5,
			'brand'              => 'B',
			'batch_number'       => 'B',
			'norbaeocystin'      => 1,
		) as $key => $value ) {
			$other         = $data;
			$other[ $key ] = $value;
			$this->assertIsInt(
				ADC_Submissions::create(
					array(
						'type' => $type,
						'data' => $other,
					)
				)
			);
		}
		$catalog = ADC_Edibles::create( $data );
		$this->assertIsInt( $catalog );
		$result = ADC_Submissions::create( compact( 'type', 'data' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_product', $result->get_error_code() );
		$this->assertSame( ADC_Edibles::get( $catalog )['short_code'], $result->get_error_data()['short_code'] );
		$this->assertSame( 5, $this->sent );
	}

	/** A second connection holding the lock briefly must not lose a simultaneous scan. */
	public function test_bug031_simultaneous_qr_waits_for_the_first_writer(): void {
		$qr = array(
			'source' => 'qr_scan',
			'data'   => array(
				'name'       => 'BUG031 ' . wp_generate_uuid4(),
				'psilocybin' => 1200,
			),
		);
		$id = ADC_Submissions::create( $qr );
		$this->assertIsInt( $id );

		$peer = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$key  = 'adc_catalog_' . md5( DB_NAME . ':' . ADC_DB::table( 'strains' ) );
		try {
			$this->assertSame( '1', $peer->get_var( $peer->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) );
			// Release on the peer connection while the submission is waiting.
			$sql = $peer->prepare( 'SELECT IF(SLEEP(0.15) = 0, RELEASE_LOCK(%s), 0)', $key );
			$this->assertTrue( $peer->dbh->query( $sql, MYSQLI_ASYNC ) );
			$repeat = ADC_Submissions::create( $qr );
			$result = $peer->dbh->reap_async_query();
			$this->assertSame( 1, (int) $result->fetch_row()[0] );
			$result->free();
		} finally {
			$peer->close();
		}
		$this->assertSame( $id, $repeat );
		$this->assertSame( 2, ADC_Submissions::qr_scan_count( ADC_Submissions::get( $id ) ) );
		$this->assertSame( 1, $this->sent );
	}

	/** An entire page of incomplete historical records cannot hide later matches. */
	public function test_bug031_pending_lookup_checks_later_pages_and_stops_on_a_repeated_page(): void {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );
		$rows  = implode( ',', array_fill( 0, 100, "('strain', '{}')" ) );
		$this->assertSame( 100, $wpdb->query( "INSERT INTO $table (type, data) VALUES $rows" ) );
		$data = array(
			'name'       => 'BUG031 ' . wp_generate_uuid4(),
			'psilocybin' => 1000,
		);
		$this->assertIsInt( ADC_Submissions::create( compact( 'data' ) ) );
		$data['psilocin'] = 1;
		$this->assertIsInt( ADC_Submissions::create( compact( 'data' ) ) );
		$before = ADC_Submissions::count_by_status();
		$result = ADC_Submissions::create( compact( 'data' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_pending', $result->get_error_code() );

		// Simulate a filter returning the first page a second time, once only.
		$reads  = array();
		$filter = static function ( $sql ) use ( $table, &$reads ) {
			if ( str_starts_with( $sql, 'SELECT' ) && str_contains( $sql, $table ) ) {
				$reads[] = $sql;
				if ( 2 === count( $reads ) ) {
					return $reads[0];
				}
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		try {
			$result = ADC_Submissions::create( compact( 'data' ) );
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertWPError( $result );
		$this->assertSame( 'pending_lookup_failed', $result->get_error_code() );
		$this->assertCount( 2, $reads );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
		$this->assertSame( 2, $this->sent );
	}

	/** Failed reads and stale or failed updates must never fall through to insertion. */
	public function test_bug031_failed_queue_queries_never_create_another_row(): void {
		$qr = array(
			'source' => 'qr_scan',
			'data'   => array(
				'name'       => 'BUG031 ' . wp_generate_uuid4(),
				'psilocybin' => 1000,
			),
		);
		$id = ADC_Submissions::create( $qr );
		$this->assertIsInt( $id );
		$first  = ADC_Submissions::get( $id );
		$before = ADC_Submissions::count_by_status();
		$table  = ADC_DB::table( 'submissions' );
		foreach ( array( 'SELECT', 'UPDATE', 'stale' ) as $failure ) {
			$verb   = 'stale' === $failure ? 'UPDATE' : $failure;
			$filter = static function ( $sql ) use ( $table, $verb, $failure ) {
				if ( str_starts_with( $sql, $verb ) && str_contains( $sql, $table ) ) {
					return 'stale' === $failure ? $sql . ' AND 1 = 0' : '';
				}
				return $sql;
			};
			add_filter( 'query', $filter );
			try {
				$result = ADC_Submissions::create( $qr );
			} finally {
				remove_filter( 'query', $filter );
			}
			$this->assertWPError( $result );
			$this->assertSame( 'SELECT' === $failure ? 'pending_lookup_failed' : 'db_error', $result->get_error_code() );
			$this->assertSame( $before, ADC_Submissions::count_by_status() );
			$this->assertSame( $first, ADC_Submissions::get( $id ) );
			$this->assertSame( 1, $this->sent );
		}
	}
}
