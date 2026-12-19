<?php
/**
 * BUG-007. Parser tests never exercised deactivation or a rejected model write.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise replacement through the normal Sheets fetch and public catalog reads.
 */
class Test_ADC_Sheet_Replace extends WP_UnitTestCase {

	/**
	 * Load the importers and create the plugin tables once.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-google-sheets.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-sheets-importer.php';
	}

	/**
	 * The importer needs to own its transaction, including the real commit.
	 */
	public function start_transaction(): void {
		// Leave transaction management to the importer.
	}

	/**
	 * Remove fixture data explicitly because the WP transaction is disabled.
	 */
	private function reset_catalog(): void {
		global $wpdb;
		foreach ( array( 'strains', 'edibles' ) as $key ) {
			$table = ADC_DB::table( $key );
			$wpdb->query( "DELETE FROM $table" );
		}
		ADC_Strains::clear_cache();
		ADC_Edibles::clear_cache();
		delete_option( 'adc_gsheets_last_sync_time' );
	}

	/**
	 * Start with an isolated catalog and REST server.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_catalog();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	/**
	 * Clean up after the importer transaction has finished.
	 */
	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->reset_catalog();
		parent::tear_down();
	}

	/**
	 * Enumerate the catalogs.
	 *
	 * @return array Both supported model types.
	 */
	public static function models(): array {
		return array( array( 'strain' ), array( 'edible' ) );
	}

	/**
	 * Create an active product.
	 *
	 * @param string $type Catalog model.
	 * @param string $name Product name.
	 * @return int Fixture ID.
	 */
	private function seed( $type, $name ): int {
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$id    = $model::create(
			array(
				'name'       => $name,
				'short_code' => strtoupper( $name ),
				'psilocybin' => 700,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Run a manual import without making a network request.
	 *
	 * @param string $type   Catalog model.
	 * @param string $rows   Sheet data after the header.
	 * @param int    $status Mock HTTP status.
	 * @param string $header CSV header.
	 * @param string $mode   Import mode.
	 * @return array Import summary.
	 */
	private function import_sheet( $type, $rows, $status = 200, $header = 'name,psilocybin,pieces', $mode = 'replace' ): array {
		$mock = static function () use ( $rows, $status, $header ) {
			return array(
				'response' => array( 'code' => $status ),
				'body'     => $header . "\n" . $rows,
			);
		};
		add_filter( 'pre_http_request', $mock );
		try {
			return ADC_Sheets_Importer::import_type( $type, 'synthetic-sheet-00000001', '0', $mode );
		} finally {
			remove_filter( 'pre_http_request', $mock );
		}
	}

	/**
	 * Read both the underlying data and the public response.
	 *
	 * @param string $type Catalog model.
	 * @return array Raw rows, including inactive products, and the cached public listing.
	 */
	private function snapshot( $type ): array {
		global $wpdb;
		$key      = $type . 's';
		$table    = ADC_DB::table( $key );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/adc/v1/' . $key ) );
		$this->assertSame( 200, $response->get_status() );
		return array(
			'rows' => $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A ),
			'rest' => $response->get_data(),
		);
	}

	/**
	 * Check that rejected data cannot replace any of the catalog.
	 *
	 * @param string $type   Catalog model.
	 * @param array  $before Original snapshot.
	 * @param array  $result Import summary.
	 */
	private function assert_failed_replace( $type, $before, $result ): void {
		$this->assertSame( $before, $this->snapshot( $type ) );
		$this->assertFalse( $result['success'] );
		$this->assertNotEmpty( $result['errors'] );
		foreach ( array( 'imported', 'updated', 'deactivated', 'skipped' ) as $key ) {
			$this->assertSame( 0, $result[ $key ], $key );
		}
	}

	/**
	 * Exercise model-specific validation rules for both new and existing rows.
	 *
	 * @return array Failures before and during row processing.
	 */
	public static function rejected_sheets(): array {
		$cases = array();
		foreach ( array(
			'strain' => 100001,
			'edible' => 0,
		) as $type => $invalid ) {
			$cases[ "$type fetch failed" ]   = array( $type, '', 503 );
			$cases[ "$type headers only" ]   = array( $type, '', 200 );
			$cases[ "$type invalid create" ] = array( $type, "Empty,$invalid,10", 200 );
			$cases[ "$type invalid update" ] = array( $type, "New,5000,10\nKeep,$invalid,10", 200 );
			$cases[ "$type blank name" ]     = array( $type, "Keep,5000,10\n,2000,10", 200 );
		}
		$cases['exchange incomplete'] = array( 'strain', 'Keep,5000', 200 );
		$cases['conflicting counts']  = array( 'edible', 'Keep,10000,10,2', 200, 'name,psilocybin,pieces,pieces_per_package' );
		$cases['duplicate potency']   = array( 'strain', 'Keep,1000,7000', 200, 'name,psilocybin,psilocybin' );
		$cases['missing pieces']      = array( 'edible', 'Keep,10000', 200, 'name,psilocybin' );
		$cases['missing potency']     = array( 'strain', 'Keep,cubensis', 200, 'name,category' );
		$cases['no active compound']  = array( 'strain', 'New,0,10', 200 );
		$cases['duplicate name']      = array( 'strain', "New,5000,10\nnew,1000,10", 200 );
		$cases['duplicate code']      = array( 'edible', "First,5000,ABC,10\nSecond,5000,abc,10", 200, 'name,psilocybin,code,pieces' );
		$cases['conflicting code']    = array( 'strain', 'Keep,5000,DIFFERENT', 200, 'name,psilocybin,code' );
		$cases['same target twice']   = array( 'edible', "Renamed,5000,KEEP,10\nKeep,1000,,10", 200, 'name,psilocybin,code,pieces' );
		$cases['bad count']           = array( 'edible', 'New,5000,1.5', 200 );
		$cases['negative value']      = array( 'strain', 'New,-5000,1', 200 );
		$cases['overflow']            = array( 'edible', 'New,4294967296,1', 200 );
		$cases['spreadsheet error']   = array( 'strain', 'New,#REF!,1', 200 );
		$cases['unrecognized status'] = array( 'edible', 'New,5000,10,broken', 200, 'name,psilocybin,pieces,status' );
		$cases['no active rows']      = array( 'strain', 'Keep,5000,inactive', 200, 'name,psilocybin,status' );
		return $cases;
	}

	/**
	 * Preserve the original published and stored data on any error.
	 *
	 * @dataProvider rejected_sheets
	 * @param string $type   Catalog model.
	 * @param string $rows   Sheet rows.
	 * @param int    $status HTTP status.
	 * @param string $header CSV header.
	 */
	public function test_rejected_sheet_preserves_catalog( $type, $rows, $status, $header = 'name,psilocybin,pieces' ): void {
		$id = $this->seed( $type, 'Keep' );
		if ( 'edible' === $type ) {
			ADC_Edibles::update( $id, array( 'pieces_per_package' => 10 ) );
		}
		$before = $this->snapshot( $type );
		$this->assertSame( array( $id ), array_column( $before['rest'][ $type . 's' ], 'id' ) );
		$this->assert_failed_replace( $type, $before, $this->import_sheet( $type, $rows, $status, $header ) );
	}

	/**
	 * Inject transaction failures without changing the table engine.
	 *
	 * @return array SQL fragment and its replacement.
	 */
	public static function transaction_failures(): array {
		return array(
			'transaction start' => array( 'START TRANSACTION', '' ),
			'engine'            => array( 'SELECT ENGINE FROM', "SELECT 'MyISAM'" ),
			'lock'              => array( 'FOR UPDATE', '' ),
			'update'            => array( "'Keep'", '' ),
			'deactivation'      => array( 'SET is_active = 0', '' ),
			'commit'            => array( 'COMMIT', '' ),
		);
	}

	/**
	 * Verify failure handling all the way through commit.
	 *
	 * @dataProvider transaction_failures
	 * @param string $fragment    SQL fragment.
	 * @param string $replacement Simulated failure.
	 */
	public function test_transaction_failure_preserves_catalog( $fragment, $replacement ): void {
		$this->seed( 'strain', 'Keep' );
		$this->seed( 'strain', 'Omitted' );
		$before = $this->snapshot( 'strain' );
		$failed = false;
		$fail   = static function ( $query ) use ( $fragment, $replacement, &$failed ) {
			if ( str_contains( $query, $fragment ) ) {
				$failed = true;
				return $replacement;
			}
			return $query;
		};
		add_filter( 'query', $fail );
		try {
			$result = $this->import_sheet( 'strain', "New,5000,10\nKeep,2000,10" );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertTrue( $failed );
		$this->assert_failed_replace( 'strain', $before, $result );
	}

	/**
	 * Reject an explicit code belonging to the other catalog.
	 *
	 * @dataProvider models
	 *
	 * @param string $type Product type being replaced.
	 */
	public function test_code_in_other_catalog_cannot_be_shadowed( $type ): void {
		$other = 'strain' === $type ? 'edible' : 'strain';
		$this->seed( $other, 'Taken' );
		$this->seed( $type, 'Keep' );
		$before = $this->snapshot( $type );
		$second = $this->snapshot( $other );
		$this->assert_failed_replace( $type, $before, $this->import_sheet( $type, 'New,5000,10,taken', 200, 'name,psilocybin,pieces,code' ) );
		$this->assertSame( $second, $this->snapshot( $other ) );
	}

	/**
	 * Skip codes reserved by the other catalog during generation.
	 *
	 * @dataProvider models
	 *
	 * @param string $type Product type being replaced.
	 */
	public function test_generated_code_skips_other_catalog( $type ): void {
		$other = 'strain' === $type ? 'edible' : 'strain';
		$code  = ADC_DB::generate_short_code( $type, 'New' );
		$this->seed( $other, $code );
		$result = $this->import_sheet( $type, 'New,5000,10' );
		$this->assertTrue( $result['success'] );
		$this->assertNotSame( $code, $this->snapshot( $type )['rows'][0]['short_code'] );
	}

	/**
	 * Replace takes all six amounts from the sheet, including zeroes for omissions.
	 *
	 * @dataProvider models
	 * @param string $type Catalog model.
	 */
	public function test_replacement_uses_only_provided_compounds( $type ): void {
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$id    = $this->seed( $type, 'Keep' );
		foreach ( array( 'omitted', 'blank', 'zero', 'psilocin only' ) as $case ) {
			delete_option( 'adc_gsheets_last_sync_time' );
			$this->assertNotWPError( $model::update( $id, array_fill_keys( ADC_Constants::COMPOUNDS, 100 ) ) );
			$active = 'psilocin only' === $case ? 'psilocin' : 'psilocybin';
			$header = "name,$active,pieces";
			$row    = 'Keep,10000,10';
			if ( 'blank' === $case || 'zero' === $case ) {
				$header .= ',psilocin';
				$row    .= 'blank' === $case ? ',' : ',0';
			}
			$result = $this->import_sheet( $type, $row, 200, $header );
			$this->assertTrue( $result['success'], $case . ' ' . implode( ', ', $result['errors'] ) );
			$this->assertSame( 1, $result['updated'] );
			$stored = $model::get( $id );
			$amount = 'strain' === $type ? 10000 : 1000;
			foreach ( ADC_Constants::COMPOUNDS as $key ) {
				$this->assertSame( $key === $active ? $amount : 0, (int) $stored[ $key ], $case . ' ' . $key );
			}
			if ( 'edible' === $type ) {
				$this->assertSame( 10, (int) $stored['pieces_per_package'] );
				$this->assertSame( $amount, (int) $stored['total_mg'] );
			}
			$public = $this->snapshot( $type )['rest'][ $type . 's' ][0];
			$this->assertSame( $amount, 'strain' === $type ? $public['activeMcgPerG'] : $public['psilocybin'] + $public['psilocin'] );
		}
	}

	/**
	 * Omitted columns keep existing values in the partial import modes.
	 *
	 * @dataProvider models
	 * @param string $type Catalog model.
	 */
	public function test_partial_imports_keep_omitted_compounds( $type ): void {
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$id    = $this->seed( $type, 'Keep' );
		$this->assertNotWPError( $model::update( $id, array( 'psilocin' => 100 ) ) );
		foreach ( array( 'add_new', 'update' ) as $mode ) {
			delete_option( 'adc_gsheets_last_sync_time' );
			$result = $this->import_sheet( $type, 'Keep,10000,10', 200, 'name,psilocybin,pieces', $mode );
			$this->assertTrue( $result['success'] );
			$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
			$this->assertSame( 100, (int) $model::get( $id )['psilocin'] );
		}
	}

	/**
	 * Generated codes must be distinct even when the rows have the same prefix.
	 */
	public function test_new_rows_reserve_generated_and_explicit_codes(): void {
		$result = $this->import_sheet( 'strain', "New One,5000,\nNew Two,6000,\nNew Three,7000,ZD-NEW-001", 200, 'name,psilocybin,code' );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 3, $result['imported'] );
		$codes = array_column( $this->snapshot( 'strain' )['rows'], 'short_code', 'name' );
		$this->assertCount( 3, array_unique( $codes ) );
		$this->assertSame( 'ZD-NEW-001', $codes['New Three'] );
	}

	/**
	 * Let the first product change, then force wpdb to return false on the insert.
	 *
	 * @dataProvider models
	 * @param string $type Catalog model.
	 */
	public function test_late_write_failure_rolls_back_existing_product( $type ): void {
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$id    = $this->seed( $type, 'Keep' );
		$this->assertNotWPError( $model::update( $id, array( 'psilocin' => 100 ) ) );
		$this->seed( $type, 'Omitted' );
		$before = $this->snapshot( $type );
		$table  = ADC_DB::table( $type . 's' );
		$writes = array();
		$fail   = static function ( $query ) use ( $table, &$writes ) {
			if ( str_contains( $query, $table ) && preg_match( '/^(UPDATE|INSERT) /i', $query, $match ) ) {
				if ( str_contains( $query, "'Keep'" ) || str_contains( $query, "'New'" ) ) {
					$writes[] = $match[1];
					if ( 'INSERT' === $match[1] ) {
						return '';
					}
				}
			}
			return $query;
		};
		add_filter( 'query', $fail );
		try {
			$result = $this->import_sheet( $type, "Keep,5000,10\nNew,2000,10" );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( array( 'UPDATE', 'INSERT' ), $writes );
		$this->assert_failed_replace( $type, $before, $result );
	}

	/**
	 * A second short code cannot turn the same product into a second entry.
	 *
	 * @dataProvider models
	 * @param string $type Catalog model.
	 */
	public function test_bug027_replace_rejects_identical_rows_before_deactivating_products( $type ): void {
		$this->seed( $type, 'Keep' );
		$before = $this->snapshot( $type );
		$result = $this->import_sheet(
			$type,
			"New,5000,10,FIRST\nNEW,5000,10,SECOND",
			200,
			'name,psilocybin,pieces,short_code'
		);
		$this->assert_failed_replace( $type, $before, $result );
		$this->assertStringContainsString( 'FIRST', $result['errors'][0] );
	}

	/**
	 * A conflicting code in the sheet must report the code already in use.
	 *
	 * @dataProvider models
	 * @param string $type Catalog model.
	 */
	public function test_bug027_replace_reports_original_code( $type ): void {
		$this->seed( $type, 'Original' );
		$before = $this->snapshot( $type );
		$result = $this->import_sheet( $type, 'Original,700,1,NEW', 200, 'name,psilocybin,pieces,short_code' );
		$this->assert_failed_replace( $type, $before, $result );
		$this->assertStringContainsString( 'ORIGINAL', $result['errors'][0] );
	}

	/**
	 * Count only actual deactivations and preserve identities on reruns.
	 *
	 * @dataProvider models
	 * @param string $type Catalog model.
	 */
	public function test_valid_replace_refreshes_cached_list_and_repeats_without_duplicates( $type ): void {
		$keep    = $this->seed( $type, 'Keep' );
		$omitted = $this->seed( $type, 'Omitted' );
		$before  = $this->snapshot( $type );
		$this->assertSame( 2, $before['rest']['total'] );
		$rows   = "Keep,5000,10\nNew,2000,10";
		$result = $this->import_sheet( $type, $rows );
		$this->assertTrue( $result['success'] );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 1, $result['updated'] );
		$this->assertSame( 1, $result['imported'] );
		$this->assertSame( 1, $result['deactivated'] );

		$after  = $this->snapshot( $type );
		$stored = array_column( $after['rows'], null, 'id' );
		$this->assertCount( 3, $stored );
		$this->assertSame( 0, (int) $stored[ $omitted ]['is_active'] );
		$this->assertSame( 'KEEP', $stored[ $keep ]['short_code'] );
		$this->assertSame( 'edible' === $type ? 500 : 5000, (int) $stored[ $keep ]['psilocybin'] );
		$this->assertSame( 2, $after['rest']['total'] );
		$active = array_column( $after['rest'][ $type . 's' ], 'id', 'name' );
		$this->assertSame( $keep, $active['Keep'] );
		$this->assertSame( 'edible' === $type ? 200 : 2000, (int) $stored[ $active['New'] ]['psilocybin'] );

		// Simulate the next manual sync outside the five-second cooldown.
		delete_option( 'adc_gsheets_last_sync_time' );
		$repeat = $this->import_sheet( $type, $rows );
		$this->assertTrue( $repeat['success'] );
		$this->assertSame( array(), $repeat['errors'] );
		$this->assertSame( 2, $repeat['updated'] );
		$this->assertSame( 0, $repeat['imported'] );
		$this->assertSame( 0, $repeat['deactivated'] );
		$again = $this->snapshot( $type );
		$this->assertCount( 3, $again['rows'] );
		$this->assertSame( $after['rest'], $again['rest'] );
	}
	/** An apparently valid final row can be clipped by the transport. */
	public function test_exchange_truncated_response(): void {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-length' => '5000' ),
				'body'     => "name,psilocybin\nKeep,5000",
			)
		);
		$this->assertWPError( ADC_Google_Sheets::fetch( 'synthetic-sheet-00000001' ) );
	}

	/** Follow an approved hop and distinguish an exact response from a clipped one. */
	public function test_security_remote_bounds(): void {
		$body   = "name,psilocybin,notes\nKeep,1000,";
		$body   = str_pad( $body, ADC_Remote::SHEET, 'x' );
		$target = 'https://doc-example-sheets.googleusercontent.com/export';
		$calls  = 0;
		add_filter(
			'pre_http_request',
			function ( $result, $args, $url ) use ( &$body, &$target, &$calls ) {
				++$calls;
				$this->assertTrue( $args['reject_unsafe_urls'] );
				$this->assertSame( 0, $args['redirection'] );
				$this->assertSame( ADC_Remote::SHEET + 1, $args['limit_response_size'] );
				if ( $url !== $target ) {
					return array(
						'response' => array( 'code' => 302 ),
						'headers'  => array( 'location' => $target ),
					);
				}
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $body,
				);
			},
			10,
			3
		);
		$this->assertIsArray( ADC_Google_Sheets::fetch( 'synthetic-sheet-00000001' ) );
		$body .= 'x';
		$this->assertWPError( ADC_Google_Sheets::fetch( 'synthetic-sheet-00000001' ) );
		$target = 'https://other.example.org/export';
		$this->assertWPError( ADC_Google_Sheets::fetch( 'synthetic-sheet-00000001' ) );
		$this->assertSame( 5, $calls );
		$this->assertWPError( ADC_Google_Sheets::parse_csv( "name,notes\nKeep,\"unfinished" ) );
	}

	/** A scheduled fetch failure must leave replacement data and configuration intact. */
	public function test_security_scheduled_timeout(): void {
		$id       = $this->seed( 'strain', 'Keep' );
		$before   = ADC_Strains::get( $id );
		$settings = array(
			'strains_url'  => 'synthetic-sheet-00000001',
			'import_mode'  => 'replace',
			'notify_admin' => false,
		);
		update_option( ADC_Sheets_Importer::OPT_SETTINGS, $settings );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'timeout', 'PrivateFixture' ) );
		try {
			$log = ADC_Sheets_Importer::run_scheduled_sync();
			$this->assertFalse( $log['results']['strains']['success'] );
			$this->assertStringNotContainsString( 'PrivateFixture', wp_json_encode( $log ) );
			$this->assertSame( $before, ADC_Strains::get( $id ) );
			$this->assertSame( $settings, get_option( ADC_Sheets_Importer::OPT_SETTINGS ) );
		} finally {
			delete_option( ADC_Sheets_Importer::OPT_SETTINGS );
			delete_option( ADC_Sheets_Importer::OPT_LAST_LOG );
		}
	}
}
