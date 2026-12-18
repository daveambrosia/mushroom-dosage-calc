<?php
/**
 * BUG-026. Partial imports previously covered only names already in storage format.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise matching through the Sheets fetcher and both catalog models.
 */
class Test_ADC_Sheet_Matching extends WP_UnitTestCase {

	/**
	 * Install the plugin tables before individual test transactions.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-google-sheets.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-sheets-importer.php';
	}

	/**
	 * Exclude seeded products from the catalog counts.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'strains', 'edibles' ) as $catalog ) {
			$table = ADC_DB::table( $catalog );
			$wpdb->query( "DELETE FROM $table" );
		}
	}

	/**
	 * Exercise partial import modes independently.
	 *
	 * @return array Catalog and mode pairs.
	 */
	public static function modes(): array {
		return array(
			'update strains' => array( 'strain', 'update' ),
			'add strains'    => array( 'strain', 'add_new' ),
			'update edibles' => array( 'edible', 'update' ),
			'add edibles'    => array( 'edible', 'add_new' ),
		);
	}

	/**
	 * Simulate a sync outside the manual cooldown without a network request.
	 *
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 * @param string $csv  Complete sheet.
	 * @return array Import summary.
	 */
	private function import_sheet( $type, $mode, $csv ): array {
		delete_option( 'adc_gsheets_last_sync_time' );
		$mock = static function () use ( $csv ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => $csv,
			);
		};
		add_filter( 'pre_http_request', $mock );
		try {
			return ADC_Sheets_Importer::import_type( $type, 'synthetic-sheet-00000026', '0', $mode );
		} finally {
			remove_filter( 'pre_http_request', $mock );
		}
	}

	/**
	 * Include inactive rows and bypass list caches.
	 *
	 * @param string $type Catalog model.
	 * @return array Saved products.
	 */
	private function catalog( $type ): array {
		global $wpdb;
		$table = ADC_DB::table( $type . 's' );
		return $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A );
	}

	/**
	 * A second sync must find the name as stored by sanitize_text_field().
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_repeated_spaces_keep_one_product_and_its_generated_code( $type, $mode ): void {
		$csv   = "name,psilocybin,pieces\nSample  Product,5000,10";
		$first = $this->import_sheet( $type, $mode, $csv );
		$this->assertSame( 1, $first['imported'] );
		$before = $this->catalog( $type );
		$this->assertCount( 1, $before );
		$this->assertSame( 'Sample Product', $before[0]['name'] );
		$this->assertNotEmpty( $before[0]['short_code'] );

		$spaced = "name,psilocybin,pieces\nSample\u{00A0}\tProduct,6000,10";
		foreach ( array( $csv, $spaced ) as $sheet ) {
			$result = $this->import_sheet( $type, $mode, $sheet );
			$after  = $this->catalog( $type );
			$this->assertCount( 1, $after );
			$this->assertSame( $before[0]['id'], $after[0]['id'] );
			$this->assertSame( $before[0]['short_code'], $after[0]['short_code'] );
			$this->assertTrue( $result['success'] );
			$this->assertSame( array(), $result['errors'] );
			$this->assertSame( 0, $result['imported'] );
			$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		}
		$amount = 'update' === $mode ? 6000 : 5000;
		$this->assertSame( 'edible' === $type ? intdiv( $amount, 10 ) : $amount, (int) $after[0]['psilocybin'] );
	}

	/**
	 * A missing unit in a trailing amount needs review, while a new amount is distinct.
	 */
	public function test_legacy_strain_amount_labels_are_flagged_in_both_directions(): void {
		$header = "name,psilocybin\n";
		$first  = $this->import_sheet( 'strain', 'update', $header . "\"Example (1,200)\",1200\n\"Reverse (1,200 mcg)\",1200" );
		$this->assertSame( 2, $first['imported'] );
		$before = $this->catalog( 'strain' );
		foreach ( array( 'update', 'add_new' ) as $mode ) {
			$result = $this->import_sheet( 'strain', $mode, $header . "\"Example (1,200 mcg)\",1200\n\"Reverse (1,200)\",1200" );
			$this->assertSame( $before, $this->catalog( 'strain' ) );
			$this->assertFalse( $result['success'] );
			$this->assertCount( 2, $result['errors'] );
			$this->assertSame( 0, $result['imported'] );
			$this->assertSame( 0, $result['updated'] );
		}
		$new = $this->import_sheet( 'strain', 'update', $header . '"Example (1,300 mcg)",1300' );
		$this->assertSame( 1, $new['imported'] );
		$this->assertCount( 3, $this->catalog( 'strain' ) );
	}

	/**
	 * A legacy suffix only conflicts within compatible batches.
	 */
	public function test_legacy_strain_labels_allow_distinct_nonblank_batches(): void {
		$header = "name,batch,psilocybin\n";
		$first  = $this->import_sheet( 'strain', 'update', $header . '"Example (1,200)",A,1200' );
		$this->assertSame( 1, $first['imported'] );
		$sheet = $header . '"Example (1,200 mcg)",B,1200';
		$added = $this->import_sheet( 'strain', 'add_new', $sheet );
		$this->assertSame( 1, $added['imported'] );
		$again = $this->import_sheet( 'strain', 'update', $sheet );
		$this->assertSame( 1, $again['updated'] );
		$this->assertSame( array( 'A', 'B' ), array_column( $this->catalog( 'strain' ), 'batch_number' ) );
	}

	/**
	 * A code from another product cannot authorize a legacy label change.
	 */
	public function test_unrelated_code_cannot_claim_another_strains_legacy_label(): void {
		$header = "name,code,psilocybin\n";
		$first  = $this->import_sheet( 'strain', 'update', $header . "\"Example (1,200)\",FIRST,1200\nOther,SECOND,600" );
		$this->assertSame( 2, $first['imported'] );
		$before = $this->catalog( 'strain' );
		$result = $this->import_sheet( 'strain', 'update', $header . '"Example (1,200 mcg)",SECOND,1200' );
		$this->assertSame( $before, $this->catalog( 'strain' ) );
		$this->assertFalse( $result['success'] );
		$this->assertStringStartsWith( 'Row 2:', $result['errors'][0] );
	}

	/**
	 * A code can resolve a legacy name change. Later rows see the new name.
	 */
	public function test_code_can_rename_a_legacy_label_and_later_rows_see_the_change(): void {
		$header = "name,code,psilocybin\n";
		$first  = $this->import_sheet( 'strain', 'update', $header . '"Example (1,200)",STABLE,1200' );
		$this->assertSame( 1, $first['imported'] );
		$before = $this->catalog( 'strain' );
		$result = $this->import_sheet( 'strain', 'update', $header . "\"Example (1,200 mcg)\",STABLE,1200\n\"Example (1,200 mcg)\",,1200" );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 2, $result['updated'] );
		$after = $this->catalog( 'strain' );
		$this->assertCount( 1, $after );
		$this->assertSame( $before[0]['id'], $after[0]['id'] );
		$this->assertSame( 'STABLE', $after[0]['short_code'] );
		$this->assertSame( 'Example (1,200 mcg)', $after[0]['name'] );
	}

	/**
	 * A failed lookup must never be treated as an empty catalog.
	 */
	public function test_failed_lookup_prevents_writes(): void {
		$table = ADC_DB::table( 'strains' );
		$fail  = static function ( $query ) use ( $table ) {
			return str_starts_with( $query, 'SELECT' ) && str_contains( $query, $table ) ? '' : $query;
		};
		add_filter( 'query', $fail );
		try {
			$result = $this->import_sheet( 'strain', 'update', "name,psilocybin\nNew,1200" );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertFalse( $result['success'] );
		$this->assertNotEmpty( $result['errors'] );
		$this->assertSame( 0, $result['imported'] );
		$this->assertSame( array(), $this->catalog( 'strain' ) );
	}

	/**
	 * Cover contention, a null result and a failed query across all import modes.
	 *
	 * @return array Catalog, mode and simulated GET_LOCK response.
	 */
	public static function unavailable_locks(): array {
		return array(
			'busy'         => array( 'strain', 'update', 'SELECT 0 AS acquired' ),
			'null'         => array( 'edible', 'add_new', 'SELECT NULL AS acquired' ),
			'query failed' => array( 'strain', 'replace', '' ),
		);
	}

	/**
	 * Do not read a stale snapshot or write products when the lock is unavailable.
	 *
	 * @dataProvider unavailable_locks
	 * @param string $type     Catalog model.
	 * @param string $mode     Import mode.
	 * @param string $response Simulated SQL response.
	 */
	public function test_unavailable_import_lock_blocks_catalog_access( $type, $mode, $response ): void {
		$table    = ADC_DB::table( $type . 's' );
		$attempts = 0;
		$releases = 0;
		$read     = false;
		$fail     = static function ( $query ) use ( $table, $response, &$attempts, &$releases, &$read ) {
			if ( str_contains( $query, 'GET_LOCK(' ) ) {
				++$attempts;
				return $response;
			}
			if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
				++$releases;
			}
			if ( str_contains( $query, " FROM $table" ) ) {
				$read = true;
				return '';
			}
			return $query;
		};
		add_filter( 'query', $fail );
		try {
			$result = $this->import_sheet( $type, $mode, "name,psilocybin,pieces\nSample,1200,1" );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( 1, $attempts );
		$this->assertSame( 0, $releases );
		$this->assertFalse( $read );
		$this->assertFalse( $result['success'] );
		$this->assertNotEmpty( $result['errors'] );
		$this->assertSame( array(), $this->catalog( $type ) );
	}

	/**
	 * A successful partial import and both error paths must release the same site lock.
	 *
	 * @return array Catalog, mode and whether to fail the catalog read.
	 */
	public static function lock_paths(): array {
		return array(
			'update'         => array( 'strain', 'update', false ),
			'add new'        => array( 'edible', 'add_new', false ),
			'lookup failed'  => array( 'edible', 'update', true ),
			'replace failed' => array( 'strain', 'replace', true ),
		);
	}

	/**
	 * Check actual connection ownership at the first read and release after return.
	 *
	 * @dataProvider lock_paths
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 * @param bool   $fail Force the first read to fail.
	 */
	public function test_import_lock_covers_catalog_read_and_is_released( $type, $mode, $fail ): void {
		global $wpdb;
		$lock  = 'adc_catalog_' . md5( DB_NAME . ':' . ADC_DB::table( 'strains' ) );
		$table = ADC_DB::table( $type . 's' );
		$held  = null;
		$check = static function ( $query ) use ( $wpdb, $table, $lock, $fail, &$held ) {
			if ( null === $held && str_contains( $query, " FROM $table" ) ) {
				$held = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) );
				if ( $fail ) {
					return '';
				}
			}
			return $query;
		};
		add_filter( 'query', $check );
		try {
			$result = $this->import_sheet( $type, $mode, "name,psilocybin,pieces\nSample,1200,1" );
		} finally {
			remove_filter( 'query', $check );
			$owner = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) );
			if ( null !== $owner ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		$this->assertSame( 1, $held );
		$this->assertNull( $owner );
		$this->assertSame( ! $fail, $result['success'] );
	}

	/**
	 * An earlier generated code cannot claim a later product's explicit code.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_generated_code_reserves_later_explicit_codes( $type, $mode ): void {
		$code   = ADC_DB::generate_short_code( $type, 'Sample' );
		$csv    = "name,code,psilocybin\nSample,,500\nOther,$code,600";
		$result = $this->import_sheet( $type, $mode, $csv );
		$this->assertSame( 2, $result['imported'] );
		$this->assertSame( array(), $result['errors'] );
		$before = $this->catalog( $type );
		$codes  = array_column( $before, 'short_code', 'name' );
		$this->assertNotSame( $code, $codes['Sample'] );
		$this->assertSame( $code, $codes['Other'] );
		$again = $this->import_sheet( $type, $mode, $csv );
		$this->assertSame( 2, $again[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$this->assertSame( $codes, array_column( $this->catalog( $type ), 'short_code', 'name' ) );
	}

	/**
	 * A QR code in the other catalog cannot be reassigned, even with different case.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_explicit_code_cannot_shadow_other_catalog( $type, $mode ): void {
		$other  = 'strain' === $type ? 'edible' : 'strain';
		$header = "name,code,psilocybin\n";
		$seed   = $this->import_sheet( $other, $mode, $header . 'Original,TAKEN,500' );
		$this->assertSame( 1, $seed['imported'] );
		$before = $this->catalog( $other );
		$result = $this->import_sheet( $type, $mode, $header . 'Other,taken,600' );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 0, $result['imported'] );
		$this->assertStringStartsWith( 'Row 2:', $result['errors'][0] );
		$this->assertSame( array(), $this->catalog( $type ) );
		$this->assertSame( $before, $this->catalog( $other ) );
	}

	/**
	 * Code generation also needs to skip the other catalog's reservations.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_generated_code_skips_other_catalog( $type, $mode ): void {
		$other = 'strain' === $type ? 'edible' : 'strain';
		$code  = ADC_DB::generate_short_code( $type, 'Sample' );
		$seed  = $this->import_sheet( $other, $mode, "name,code,psilocybin\nOriginal,$code,500" );
		$this->assertSame( 1, $seed['imported'] );
		$before = $this->catalog( $other );
		$result = $this->import_sheet( $type, $mode, "name,psilocybin\nSample,600" );
		$this->assertSame( 1, $result['imported'] );
		$this->assertNotSame( $code, $this->catalog( $type )[0]['short_code'] );
		$this->assertSame( $before, $this->catalog( $other ) );
	}

	/**
	 * Reject both conflicting rows before either can claim a shared short code.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_repeated_explicit_code_rejects_both_rows_but_keeps_valid_rows( $type, $mode ): void {
		$result = $this->import_sheet( $type, $mode, "name,code,psilocybin\nFirst,SAME,500\nSecond,same,600\nValid,OK,700" );
		$this->assertSame( array( 'Valid' ), array_column( $this->catalog( $type ), 'name' ) );
		$this->assertSame( 1, $result['imported'] );
		$this->assertSame( 0, $result['updated'] );
		$this->assertSame( 0, $result['skipped'] );
		$this->assertCount( 2, $result['errors'] );
		$this->assertStringStartsWith( 'Row 2:', $result['errors'][0] );
		$this->assertStringStartsWith( 'Row 3:', $result['errors'][1] );
	}

	/**
	 * Matching by name cannot reactivate a product without an explicit status.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_omitted_status_preserves_inactive_product_until_explicit_update( $type, $mode ): void {
		$header = "name,code,status,psilocybin\n";
		$seed   = $this->import_sheet( $type, $mode, $header . 'Sample Product,STABLE,inactive,500' );
		$this->assertSame( 1, $seed['imported'] );
		$before = $this->catalog( $type );
		$this->assertSame( 0, (int) $before[0]['is_active'] );
		$result = $this->import_sheet( $type, $mode, "name,psilocybin\nSample  Product,600" );
		$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$after = $this->catalog( $type );
		$this->assertSame( 0, (int) $after[0]['is_active'] );
		$this->assertSame( 'update' === $mode ? 600 : 500, (int) $after[0]['psilocybin'] );
		$result = $this->import_sheet( $type, $mode, $header . 'Sample Product,STABLE,active,600' );
		$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$final = $this->catalog( $type );
		$this->assertSame( array_column( $before, 'short_code', 'id' ), array_column( $final, 'short_code', 'id' ) );
		$this->assertSame( 'update' === $mode ? 1 : 0, (int) $final[0]['is_active'] );
	}

	/**
	 * A distinct batch must survive later syncs under the same product name.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_distinct_batches_keep_independent_identities( $type, $mode ): void {
		$header = "name,batch,psilocybin\n";
		$first  = $this->import_sheet( $type, $mode, $header . "Sample Product,Lot A,500\nSample Product,Lot B,600" );
		$this->assertSame( 2, $first['imported'] );
		$before = $this->catalog( $type );
		$this->assertSame( array( 'Lot A', 'Lot B' ), array_column( $before, 'batch_number' ) );

		$result = $this->import_sheet( $type, $mode, $header . 'Sample  Product,Lot  B,700' );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$after = $this->catalog( $type );
		$this->assertSame( array_column( $before, 'short_code', 'id' ), array_column( $after, 'short_code', 'id' ) );
		$this->assertSame( $before[0], $after[0] );
		$this->assertSame( 'Lot B', $after[1]['batch_number'] );
		$this->assertSame( 'update' === $mode ? 700 : 600, (int) $after[1]['psilocybin'] );
	}

	/**
	 * A blank batch does not erase the only matching product's saved lot.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_blank_batch_preserves_unique_lot_and_code( $type, $mode ): void {
		$header = "name,batch,psilocybin\n";
		$first  = $this->import_sheet( $type, $mode, $header . 'Sample,Lot A,500' );
		$this->assertSame( 1, $first['imported'] );
		$before = $this->catalog( $type );
		$result = $this->import_sheet( $type, $mode, $header . 'Sample,,500' );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$after = $this->catalog( $type );
		$this->assertSame( array_column( $before, 'short_code', 'id' ), array_column( $after, 'short_code', 'id' ) );
		$this->assertSame( 'Lot A', $after[0]['batch_number'] );
	}

	/**
	 * Cover both ways a partial sheet may leave the batch unspecified.
	 *
	 * @return array Catalog model and sheet.
	 */
	public static function missing_batches(): array {
		$cases = array();
		foreach ( array( 'strain', 'edible' ) as $type ) {
			$cases[ "$type blank" ]   = array( $type, "name,batch,psilocybin\nSample,,600" );
			$cases[ "$type omitted" ] = array( $type, "name,psilocybin\nSample,600" );
		}
		return $cases;
	}

	/**
	 * Model-created fixtures default to empty strings. Legacy rows may have SQL NULL instead.
	 *
	 * @param string $type Catalog model.
	 * @return array Stored catalog after seeding.
	 */
	private function seed_legacy_product( $type ): array {
		global $wpdb;
		$seed = $this->import_sheet( $type, 'update', "name,code,psilocybin\nSample,STABLE,500" );
		$this->assertSame( 1, $seed['imported'] );
		$fields = array(
			'batch_number' => null,
			'notes'        => null,
		);
		$table  = ADC_DB::table( $type . 's' );
		$this->assertSame( 1, $wpdb->update( $table, $fields, array( 'short_code' => 'STABLE' ) ) );
		$before = $this->catalog( $type );
		$this->assertNull( $before[0]['batch_number'] );
		$this->assertNull( $before[0]['notes'] );
		return $before;
	}

	/**
	 * A partial Sheets update may omit both nullable text fields.
	 *
	 * @dataProvider missing_batches
	 * @param string $type Catalog model.
	 * @param string $csv  Partial sheet with no notes or batch value.
	 */
	public function test_update_preserves_null_batch_and_notes_until_supplied( $type, $csv ): void {
		$before = $this->seed_legacy_product( $type );
		$result = $this->import_sheet( $type, 'update', $csv );
		$this->assertSame( 1, $result['updated'] );
		$after = $this->catalog( $type );
		$this->assertSame( 600, (int) $after[0]['psilocybin'] );
		$this->assertNull( $after[0]['batch_number'] );
		$this->assertNull( $after[0]['notes'] );

		$result = $this->import_sheet( $type, 'update', "name,batch,notes,psilocybin\nSample,Lot A,New note,700" );
		$this->assertSame( 1, $result['updated'] );
		$final = $this->catalog( $type );
		$this->assertSame( array_column( $before, 'short_code', 'id' ), array_column( $final, 'short_code', 'id' ) );
		$this->assertSame( 'Lot A', $final[0]['batch_number'] );
		$this->assertSame( 'New note', $final[0]['notes'] );
	}

	/**
	 * Both admin callbacks pass JSON parameters directly to the model.
	 *
	 * @return array Supported catalogs.
	 */
	public static function admin_catalogs(): array {
		return array( array( 'strain' ), array( 'edible' ) );
	}

	/**
	 * A PATCH with no body supplies null instead of an array of changes.
	 *
	 * @dataProvider admin_catalogs
	 * @param string $type Catalog model.
	 */
	public function test_empty_admin_patch_preserves_legacy_nulls( $type ): void {
		$before  = $this->seed_legacy_product( $type );
		$id      = (int) $before[0]['id'];
		$request = new WP_REST_Request( 'PATCH', "/adc/v1/admin/{$type}s/$id" );
		$request->set_url_params( array( 'id' => $id ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$this->assertNull( $request->get_json_params() );

		$response = 'strain' === $type ? ADC_REST_API::admin_update_strain( $request ) : ADC_REST_API::admin_update_edible( $request );
		$this->assertNotWPError( $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertSame( $id, $response->get_data()[ $type ]['id'] );
		$after = $this->catalog( $type );
		$this->assertNull( $after[0]['batch_number'] );
		$this->assertNull( $after[0]['notes'] );
		$this->assertSame( 500, (int) $after[0]['psilocybin'] );
	}

	/**
	 * Adding or supplying a new code for an exact copy must identify the original.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_bug027_partial_import_reports_original_code_for_a_duplicate( $type, $mode ): void {
		$header = "name,code,psilocybin\n";
		$this->import_sheet( $type, $mode, $header . 'Sample Product,ORIGINAL,500' );
		$before = $this->catalog( $type );
		$result = $this->import_sheet( $type, $mode, $header . 'Sample  Product,DIFFERENT,500' );
		$this->assertSame( $before, $this->catalog( $type ) );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'ORIGINAL', $result['errors'][0] );
		if ( 'add_new' === $mode ) {
			$result = $this->import_sheet( $type, $mode, $header . 'Sample Product,,500' );
			$this->assertSame( 1, $result['skipped'] );
			$this->assertSame( $before, $this->catalog( $type ) );
			$this->assertStringContainsString( 'ORIGINAL', $result['duplicates'][0] );
		}
	}

	/**
	 * The exact match can be a different namesake from the supplied code.
	 */
	public function test_bug027_add_new_reports_matching_profile_instead_of_conflicting_code(): void {
		$profiles = array(
			'FIRST'  => 500,
			'SECOND' => 900,
		);
		foreach ( $profiles as $code => $amount ) {
			$this->assertIsInt(
				ADC_Strains::create(
					array(
						'name'       => 'Namesake',
						'short_code' => $code,
						'psilocybin' => $amount,
					)
				)
			);
		}
		$before = $this->catalog( 'strain' );
		$result = $this->import_sheet( 'strain', 'add_new', "name,code,psilocybin\nNamesake,FIRST,900" );
		$this->assertSame( $before, $this->catalog( 'strain' ) );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertStringContainsString( 'SECOND', $result['duplicates'][0] );
		$this->assertStringNotContainsString( 'FIRST', $result['duplicates'][0] );
	}

	/**
	 * A conflicting supplied code cannot silently fall back to a name match.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_conflicting_code_preserves_the_existing_record( $type, $mode ): void {
		$header = "name,code,psilocybin\n";
		$first  = $this->import_sheet( $type, $mode, $header . 'Sample Product,ORIGINAL,500' );
		$this->assertSame( 1, $first['imported'] );
		$before = $this->catalog( $type );
		$result = $this->import_sheet( $type, $mode, $header . 'Sample Product,DIFFERENT,600' );
		$this->assertSame( $before, $this->catalog( $type ) );
		$this->assertFalse( $result['success'] );
		$this->assertCount( 1, $result['errors'] );
		$this->assertStringStartsWith( 'Row 2:', $result['errors'][0] );
	}

	/**
	 * A code that points to a different existing product or batch cannot rename it.
	 */
	public function test_code_cannot_overwrite_a_different_product_or_batch(): void {
		$header = "name,code,batch,psilocybin\n";
		$first  = $this->import_sheet( 'strain', 'update', $header . "Sample,CODE-A,A,500\nOther,CODE-B,B,700" );
		$this->assertSame( 2, $first['imported'] );
		$before = $this->catalog( 'strain' );
		$result = $this->import_sheet( 'strain', 'update', $header . "Sample,CODE-B,,800\nSample,CODE-A,B,900" );
		$this->assertSame( $before, $this->catalog( 'strain' ) );
		$this->assertFalse( $result['success'] );
		$this->assertCount( 2, $result['errors'] );
	}

	/**
	 * Both historical duplicates and separate batches need a reliable identifier.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_ambiguous_names_preserve_every_row_and_codes_select_one_batch( $type, $mode ): void {
		global $wpdb;
		// Simulate historical duplicates that the model now refuses to create.
		foreach ( array( 'Sample Pair', 'Sample Pair', 'Other Pair', 'Other Pair' ) as $i => $name ) {
			$inserted = $wpdb->insert(
				ADC_DB::table( $type . 's' ),
				array(
					'name'         => $name,
					'short_code'   => "CODE-$i",
					'batch_number' => $i < 2 ? '' : "Lot $i",
					'psilocybin'   => 700,
				)
			);
			$this->assertSame( 1, $inserted );
		}
		$before = $this->catalog( $type );
		$result = $this->import_sheet( $type, $mode, "name,psilocybin\nSample  Pair,900\nOther Pair,900" );
		$this->assertSame( $before, $this->catalog( $type ) );
		$this->assertSame( 0, $result['imported'] );
		$this->assertSame( 0, $result['updated'] );
		$this->assertFalse( $result['success'] );
		$this->assertCount( 2, $result['errors'] );
		$this->assertStringStartsWith( 'Row 2:', $result['errors'][0] );
		$this->assertStringStartsWith( 'Row 3:', $result['errors'][1] );

		$result = $this->import_sheet( $type, $mode, "name,psilocybin,code\nOther Pair,900,CODE-3" );
		$this->assertTrue( $result['success'] );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$after = $this->catalog( $type );
		$this->assertSame( array_column( $before, 'short_code', 'id' ), array_column( $after, 'short_code', 'id' ) );
		$this->assertSame( array_slice( $before, 0, 3 ), array_slice( $after, 0, 3 ) );
		$this->assertSame( 'Lot 3', $after[3]['batch_number'] );
		$this->assertSame( 'update' === $mode ? 900 : 700, (int) $after[3]['psilocybin'] );

		$result = $this->import_sheet( $type, $mode, "name,psilocybin,code\nSample Pair,800,CODE-1" );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 1, $result[ 'update' === $mode ? 'updated' : 'skipped' ] );
		$final = $this->catalog( $type );
		$this->assertSame( $before[0], $final[0] );
		$this->assertSame( 'CODE-1', $final[1]['short_code'] );
		$this->assertSame( 'update' === $mode ? 800 : 700, (int) $final[1]['psilocybin'] );
	}

	/**
	 * Validation failures must reach the summary without inflating write counts.
	 *
	 * @dataProvider modes
	 * @param string $type Catalog model.
	 * @param string $mode Import mode.
	 */
	public function test_rejected_writes_report_row_numbers_and_preserve_valid_rows( $type, $mode ): void {
		$invalid = 'strain' === $type ? 100001 : 0;
		$this->import_sheet( $type, $mode, "name,psilocybin\nOriginal,500" );
		$result = $this->import_sheet( $type, $mode, "name,psilocybin\nInvalid,$invalid\nOriginal,$invalid\nValid,600" );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $result['imported'] );
		$this->assertSame( 0, $result['updated'] );
		$this->assertSame( 'update' === $mode ? 0 : 1, $result['skipped'] );
		$this->assertCount( 'update' === $mode ? 2 : 1, $result['errors'] );
		$this->assertStringStartsWith( 'Row 2:', $result['errors'][0] );
		if ( 'update' === $mode ) {
			$this->assertStringStartsWith( 'Row 3:', $result['errors'][1] );
		}
		$rows = $this->catalog( $type );
		$this->assertSame( array( 'Original', 'Valid' ), array_column( $rows, 'name' ) );
		$this->assertSame( 500, (int) $rows[0]['psilocybin'] );
	}
}
