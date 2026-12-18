<?php
/**
 * BUG-027. Short code uniqueness alone allowed identical products under new codes.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Verify duplicate detection across both catalog models and admin REST routes. */
class Test_ADC_Catalog_Duplicates extends WP_UnitTestCase {

	/** The original sorts after the historical copies by short code. */
	private const ORIGINAL = 'Z-ORIGINAL';

	/** Shared synthetic catalog data. */
	private const PRODUCT = array(
		'name'         => 'Sample Product',
		'batch_number' => 'Lot A',
		'psilocybin'   => 500,
	);

	/** Install plugin tables before the test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** Start each test without activation fixtures. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'strains', 'edibles' ) as $kind ) {
			$table = ADC_DB::table( $kind );
			$wpdb->query( "DELETE FROM $table" );
		}
	}

	/**
	 * Exercise the same contract for both models.
	 *
	 * @return array Catalog names and model classes.
	 */
	public static function catalogs(): array {
		return array(
			'strains' => array( 'strains', ADC_Strains::class ),
			'edibles' => array( 'edibles', ADC_Edibles::class ),
		);
	}

	/**
	 * Read all stored fields, including inactive products.
	 *
	 * @param string $kind Catalog name.
	 * @return array Catalog rows by insertion order.
	 */
	private function snapshot( $kind ): array {
		global $wpdb;
		$table = ADC_DB::table( $kind );
		return $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A );
	}

	/**
	 * Seed an original with a known short code.
	 *
	 * @param string $model  Catalog class.
	 * @param array  $fields Optional overrides.
	 * @return int Original ID.
	 */
	private function seed( $model, $fields = array() ): int {
		$id = $model::create( $fields + array( 'short_code' => self::ORIGINAL ) + self::PRODUCT );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Both human-readable and structured feedback must identify the original.
	 *
	 * @param int|WP_Error $result Model write result.
	 */
	private function assert_duplicate( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_product', $result->get_error_code() );
		$this->assertStringContainsString( self::ORIGINAL, $result->get_error_message() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( self::ORIGINAL, $result->get_error_data()['short_code'] );
	}

	/**
	 * Check generated, new and already assigned codes separately.
	 *
	 * @return array Catalog, model and candidate changes.
	 */
	public static function duplicate_creates(): array {
		$cases = array();
		foreach ( self::catalogs() as $kind => $catalog ) {
			$cases[ "$kind generated" ] = array( ...$catalog, array() );
			$cases[ "$kind same code" ] = array( ...$catalog, array( 'short_code' => self::ORIGINAL ) );
			$cases[ "$kind new code" ]  = array(
				...$catalog,
				array(
					'short_code' => 'NEW',
					'is_active'  => 0,
					'sort_order' => 9,
				),
			);
			$cases[ "$kind spacing" ]   = array(
				...$catalog,
				array(
					'id'         => 123456,
					'short_code' => 'ANOTHER',
					'name'       => "  SAMPLE\u{00A0}  product  ",
					'is_active'  => 1,
					'sort_order' => 5,
				),
			);
			$cases[ "$kind notes" ]     = array( ...$catalog, array( 'notes' => 'A separate internal note.' ) );
		}
		$cases['edibles image'] = array( 'edibles', ADC_Edibles::class, array( 'image_id' => 321 ) );
		return $cases;
	}

	/**
	 * Even an inactive original blocks a duplicate regardless of display fields.
	 *
	 * @dataProvider duplicate_creates
	 * @param string $kind    Catalog name.
	 * @param string $model   Catalog class.
	 * @param array  $changes Candidate overrides.
	 */
	public function test_create_denies_duplicate_and_returns_original_code( $kind, $model, $changes ): void {
		$this->seed(
			$model,
			array(
				'is_active'  => 0,
				'sort_order' => 9,
			)
		);
		$before = $this->snapshot( $kind );
		$this->assert_duplicate( $model::create( $changes + self::PRODUCT ) );
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * A partial edit must compare the resulting product against other records.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_edit_cannot_turn_a_distinct_batch_into_a_duplicate( $kind, $model ): void {
		$this->seed( $model );
		$second = $model::create( array( 'batch_number' => 'Lot B' ) + self::PRODUCT );
		$this->assertIsInt( $second );
		$before = $this->snapshot( $kind );
		$this->assert_duplicate( $model::update( $second, array( 'batch_number' => 'Lot A' ) ) );
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * Saving an unchanged row must never conflict with itself.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_identical_update_of_same_row_is_allowed( $kind, $model ): void {
		$id = $this->seed( $model );
		$this->assertSame( $id, $model::update( $id, self::PRODUCT ) );
		$this->assertSame( array( $id => self::ORIGINAL ), array_column( $this->snapshot( $kind ), 'short_code', 'id' ) );
	}

	/**
	 * Old duplicates predate the guard, so insert the copies directly.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_original_code_is_the_oldest_of_several_legacy_copies( $kind, $model ): void {
		global $wpdb;
		$id   = $this->seed( $model, array( 'is_active' => 0 ) );
		$copy = $model::get( $id );
		unset( $copy['id'] );
		$copy['is_active'] = 1;
		foreach ( array( 'A-COPY', 'B-COPY' ) as $code ) {
			$copy['short_code'] = $code;
			$this->assertSame( 1, $wpdb->insert( ADC_DB::table( $kind ), $copy ) );
		}
		$before = $this->snapshot( $kind );
		$this->assertCount( 3, $before );
		$this->assert_duplicate( $model::create( self::PRODUCT ) );
		$this->assert_duplicate( $model::create( array( 'short_code' => 'B-COPY' ) + self::PRODUCT ) );
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * Compound maps are equivalent in any key order but distinct when a value changes.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_extra_compound_values_matter_but_object_key_order_does_not( $kind, $model ): void {
		$original = array(
			'example_a' => 10,
			'example_b' => 20,
		);
		$this->seed( $model, array( 'extra_compounds' => $original ) );
		$reordered = array_reverse( $original, true );
		$before    = $this->snapshot( $kind );
		$this->assert_duplicate( $model::create( array( 'extra_compounds' => $reordered ) + self::PRODUCT ) );
		$this->assertSame( $before, $this->snapshot( $kind ) );

		$reordered['example_a'] = 11;
		$this->assertIsInt( $model::create( array( 'extra_compounds' => $reordered ) + self::PRODUCT ) );
		$this->assertCount( 2, $this->snapshot( $kind ) );
	}

	/**
	 * Vary only one stored detail per case.
	 *
	 * @return array Catalog, model and changed product details.
	 */
	public static function distinct_products(): array {
		$cases = array();
		foreach ( self::catalogs() as $kind => $catalog ) {
			$cases[ "$kind batch" ]      = array( ...$catalog, array( 'batch_number' => 'Lot B' ) );
			$cases[ "$kind same total" ] = array(
				...$catalog,
				array(
					'psilocybin' => 499,
					'psilocin'   => 1,
				),
			);
			foreach ( ADC_Constants::COMPOUNDS as $field ) {
				$cases[ "$kind $field" ] = array( ...$catalog, array( $field => 501 ) );
			}
		}
		$cases['edibles pieces']   = array( 'edibles', ADC_Edibles::class, array( 'pieces_per_package' => 2 ) );
		$cases['edibles brand']    = array( 'edibles', ADC_Edibles::class, array( 'brand' => 'Example brand' ) );
		$cases['edibles type']     = array( 'edibles', ADC_Edibles::class, array( 'product_type' => 'capsule' ) );
		$cases['strains category'] = array( 'strains', ADC_Strains::class, array( 'category' => 'sample-category' ) );
		return $cases;
	}

	/**
	 * Matching names alone are insufficient to reject distinct products.
	 *
	 * @dataProvider distinct_products
	 * @param string $kind    Catalog name.
	 * @param string $model   Catalog class.
	 * @param array  $changes Changed fields.
	 */
	public function test_same_name_with_different_details_is_allowed( $kind, $model, $changes ): void {
		$id    = $this->seed( $model );
		$other = $model::create( $changes + self::PRODUCT );
		$this->assertIsInt( $other );
		$this->assertNotSame( $id, $other );
		$this->assertCount( 2, $this->snapshot( $kind ) );
	}

	/**
	 * Verify the real REST error envelope, including its HTTP status.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_admin_create_returns_conflict_with_original_code( $kind, $model ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->seed( $model );
		$before  = $this->snapshot( $kind );
		$request = new WP_REST_Request( 'POST', "/adc/v1/admin/$kind" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( self::PRODUCT ) );
		$response = rest_do_request( $request );
		$this->assertSame( 409, $response->get_status() );
		$body = $response->get_data();
		$this->assertSame( 'duplicate_product', $body['code'] );
		$this->assertStringContainsString( self::ORIGINAL, $body['message'] );
		$this->assertSame( self::ORIGINAL, $body['data']['short_code'] );
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * A code supplied with a duplicate rejection must identify one product globally.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_bug027_code_cannot_point_to_both_catalogs( $kind, $model ): void {
		$other = 'strains' === $kind ? ADC_Edibles::class : ADC_Strains::class;
		$this->seed( $other );
		$data = array( 'short_code' => strtolower( self::ORIGINAL ) ) + self::PRODUCT;
		$this->assertWPError( $model::create( $data ) );
		$this->assertSame( array(), $this->snapshot( $kind ) );
		$id = $model::create( self::PRODUCT );
		$this->assertIsInt( $id );
		$before = $this->snapshot( $kind );
		$this->assertWPError( $model::update( $id, $data ) );
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * Auto-assigned codes must skip an explicit reservation in the other catalog.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_bug027_generation_respects_other_catalog( $kind, $model ): void {
		$other = 'strains' === $kind ? ADC_Edibles::class : ADC_Strains::class;
		$code  = ADC_DB::generate_short_code( 'strains' === $kind ? 'strain' : 'edible', self::PRODUCT['name'] );
		$this->seed( $other, array( 'short_code' => $code ) );
		$id = $model::create( self::PRODUCT );
		$this->assertIsInt( $id );
		$this->assertNotSame( $code, $model::get( $id )['short_code'] );
	}

	/**
	 * A non-strict SQL server can clip an oversized amount to an existing value.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_bug027_oversized_value_cannot_be_clipped_into_a_duplicate( $kind, $model ): void {
		$fields = array(
			'psilocybin'  => 0,
			'norpsilocin' => 4294967295,
		);
		$this->seed( $model, $fields );
		$before                = $this->snapshot( $kind );
		$fields['norpsilocin'] = 4294967296;
		$result                = $model::create( $fields + self::PRODUCT );
		$this->assertWPError( $result );
		$this->assertSame( 'validation_error', $result->get_error_code() );
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/** An admin must still be able to hide a conflicting historical product. */
	public function test_bug027_legacy_code_cannot_recommend_an_unrelated_product(): void {
		global $wpdb;
		$this->seed( ADC_Strains::class );
		$id = $this->seed( ADC_Edibles::class, array( 'short_code' => 'OTHER' ) );
		// Bypass the current writer to simulate an old conflicting code.
		$this->assertSame(
			1,
			$wpdb->update( ADC_DB::table( 'edibles' ), array( 'short_code' => self::ORIGINAL ), array( 'id' => $id ) )
		);
		$rejection = ADC_Catalog_Guard::check( 'edible', self::PRODUCT, null, true );
		$this->assertWPError( $rejection );
		$this->assertArrayNotHasKey( 'short_code', $rejection->get_error_data() );
		$this->assertStringNotContainsString( 'Use short code', $rejection->get_error_message() );
		$this->assertStringContainsString( self::ORIGINAL, $rejection->get_error_message() );
		$this->assertStringContainsString( 'short link opens a strain', $rejection->get_error_message() );
		$this->assertSame( $id, ADC_Edibles::update( $id, array( 'is_active' => 0 ) ) );
		$this->assertSame( 0, (int) ADC_Edibles::get( $id )['is_active'] );
	}

	/**
	 * A false optional field cannot create a second row with no extra compounds.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_bug027_empty_extra_compounds_match_absent_values( $kind, $model ): void {
		$this->seed( $model );
		$before = $this->snapshot( $kind );
		foreach ( array( false, '', 'null', '{}', '[]', array() ) as $extra ) {
			$this->assert_duplicate( $model::create( array( 'extra_compounds' => $extra ) + self::PRODUCT ) );
		}
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * The database stores scalar extras in a text column before JSON decoding.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_bug027_scalar_extras_compare_as_stored( $kind, $model ): void {
		$this->seed( $model, array( 'extra_compounds' => true ) );
		$before = $this->snapshot( $kind );
		foreach ( array( true, 1.0, 1, '1' ) as $extra ) {
			$this->assert_duplicate( $model::create( array( 'extra_compounds' => $extra ) + self::PRODUCT ) );
		}
		$this->assertSame( $before, $this->snapshot( $kind ) );
	}

	/**
	 * A competing writer cannot proceed while another connection owns the guard.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog name.
	 * @param string $model Catalog class.
	 */
	public function test_guard_contention_prevents_create( $kind, $model ): void {
		$attempted = false;
		$busy      = static function ( $query ) use ( &$attempted ) {
			if ( str_contains( $query, 'GET_LOCK(' ) ) {
				$attempted = true;
				return 'SELECT 0 AS acquired';
			}
			return $query;
		};
		add_filter( 'query', $busy );
		try {
			$result = $model::create( self::PRODUCT );
		} finally {
			remove_filter( 'query', $busy );
		}
		$this->assertTrue( $attempted );
		$this->assertWPError( $result );
		$this->assertNotSame( 'duplicate_product', $result->get_error_code() );
		$this->assertSame( array(), $this->snapshot( $kind ) );
	}

	/**
	 * Fail each catalog check independently.
	 *
	 * @return array Catalog, model and SQL to fail.
	 */
	public static function failed_lookups(): array {
		$cases = array();
		foreach ( self::catalogs() as $kind => $catalog ) {
			$cases[ "$kind product" ] = array( ...$catalog, '/^\s*SELECT\b.*(?:\bname\b|\*)/is' );
			$cases[ "$kind code" ]    = array( ...$catalog, '/^\s*SELECT\s+id\s+FROM\b.*\bshort_code\s*=/is' );
		}
		return $cases;
	}

	/**
	 * A failed duplicate or short-code check must never authorize a write.
	 *
	 * @dataProvider failed_lookups
	 * @param string $kind    Catalog name.
	 * @param string $model   Catalog class.
	 * @param string $pattern Lookup query to fail.
	 */
	public function test_duplicate_lookup_failure_blocks_create( $kind, $model, $pattern ): void {
		$table  = ADC_DB::table( $kind );
		$failed = false;
		$fail   = static function ( $query ) use ( $table, $pattern, &$failed ) {
			if ( str_contains( $query, $table ) && preg_match( $pattern, $query ) ) {
				$failed = true;
				return '';
			}
			return $query;
		};
		add_filter( 'query', $fail );
		try {
			$result = $model::create( array( 'short_code' => self::ORIGINAL ) + self::PRODUCT );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertTrue( $failed );
		$this->assertWPError( $result );
		$this->assertNotSame( 'duplicate_product', $result->get_error_code() );
		$this->assertSame( array(), $this->snapshot( $kind ) );
	}
}
