<?php
/**
 * BUG-027. Earlier restore tests covered repeated codes, but different codes
 * could still point to identical products in the file or the saved catalog.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise the admin upload handlers with real product rows.
 */
class Test_ADC_Import_Duplicates extends WP_UnitTestCase {

	/**
	 * Install isolated tables and load the admin importers.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-csv-importer.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-json-importer.php';
	}

	/**
	 * Allow CSV Restore to control its own transaction.
	 */
	public function start_transaction(): void {}

	/**
	 * Remove fixtures even when a transaction committed unexpectedly.
	 */
	public function tear_down(): void {
		global $wpdb;
		foreach ( array( 'strains', 'edibles' ) as $catalog ) {
			$wpdb->delete( ADC_DB::table( $catalog ), array( 'name' => 'BUG027 import' ) );
		}
		ADC_Strains::clear_cache();
		ADC_Edibles::clear_cache();
		parent::tear_down();
	}

	/**
	 * Simulate an upload after nonce verification.
	 *
	 * @param string $format CSV or JSON.
	 * @param string $type   Catalog type.
	 * @param string $mode   Duplicate handling choice.
	 * @param string $body   File contents.
	 * @return array|WP_Error Import summary or failure.
	 */
	private function upload( $format, $type, $mode, $body ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- Restore the test environment in finally.
		$post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification -- Restore the test environment in finally.
		$files = $_FILES;
		$file  = tmpfile();
		try {
			fwrite( $file, $body );
			fflush( $file );
			$_FILES[ $format . '_file' ] = array(
				'name'     => "catalog.$format",
				'tmp_name' => stream_get_meta_data( $file )['uri'],
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen( $body ),
			);
			if ( 'csv' === $format ) {
				$_POST = array(
					'import_type'      => $type,
					'skip_duplicates'  => $mode,
					'default_category' => 'uncategorized',
				);
				return ( new ReflectionMethod( ADC_CSV_Importer::class, 'handle_upload' ) )->invoke( null );
			}
			$_POST = array(
				"import_{$type}s"    => 1,
				'duplicate_handling' => $mode,
			);
			return ( new ReflectionMethod( ADC_JSON_Importer::class, 'handle_upload' ) )->invoke( null );
		} finally {
			fclose( $file );
			$_POST  = $post;
			$_FILES = $files;
		}
	}

	/**
	 * Read uncached rows including hidden products to verify rollback.
	 *
	 * @param string $type Catalog type.
	 * @return array Saved fixtures.
	 */
	private function saved( $type ): array {
		global $wpdb;
		$table = ADC_DB::table( $type . 's' );
		return $wpdb->get_results( "SELECT * FROM $table WHERE name = 'BUG027 import' ORDER BY id", ARRAY_A );
	}

	/**
	 * Exercise the saved and staged duplicate checks independently.
	 *
	 * @return array Catalog and location of the first product.
	 */
	public static function restore_cases(): array {
		return array(
			'saved strain'  => array( 'strain', true ),
			'staged strain' => array( 'strain', false ),
			'saved edible'  => array( 'edible', true ),
			'staged edible' => array( 'edible', false ),
		);
	}

	/**
	 * CSV package totals of 2100 and 2101 both store 700 per piece.
	 *
	 * @dataProvider restore_cases
	 * @param string $type  Catalog type.
	 * @param bool   $saved Whether the matching code is already in the database.
	 */
	public function test_bug027_restore_rejects_duplicate_and_rolls_back( $type, $saved ): void {
		$edible = 'edible' === $type;
		$header = 'name,short_code,is_active,psilocybin' . ( $edible ? ',pieces_per_package' : '' ) . "\n";
		$first  = 'BUG027 import,OLD27,0,' . ( $edible ? '2100,3' : '700' ) . "\n";
		$second = 'BUG027 import,NEXT27,1,' . ( $edible ? '2101,3' : '700' ) . "\n";
		if ( $saved ) {
			// Update a second, previously distinct product to match the hidden one.
			$prior = 'BUG027 import,NEXT27,1,' . ( $edible ? '600,3' : '200' ) . "\n";
			$this->assertNotWPError( $this->upload( 'csv', $type, 'restore', $header . $first . $prior ) );
			$first = 'BUG027 import,OTHER27,1,' . ( $edible ? '300,3' : '100' ) . "\n";
		}
		$before = $this->saved( $type );
		$result = $this->upload( 'csv', $type, 'restore', $header . $first . $second );
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_product', $result->get_error_code() );
		$this->assertStringContainsString( 'OLD27', $result->get_error_message() );
		$this->assertSame( $before, $this->saved( $type ) );
	}

	/**
	 * Name matching cannot pick which of two distinct products should change.
	 */
	public function test_bug027_ambiguous_csv_update_leaves_both_products_unchanged(): void {
		$csv = "name,short_code,is_active,psilocybin\nBUG027 import,OLD27,0,700\nBUG027 import,NEXT27,1,900\n";
		$this->assertNotWPError( $this->upload( 'csv', 'strain', 'restore', $csv ) );
		$before = $this->saved( 'strain' );
		$result = $this->upload( 'csv', 'strain', 'update', "name,psilocybin\nBUG027 import,800\n" );
		$this->assertSame( 0, $result['imported'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertStringContainsString( 'Restore', $result['errors'][0] );
		$this->assertSame( $before, $this->saved( 'strain' ) );
	}

	/**
	 * A skipped namesake must report the matching code, even when it comes second.
	 */
	public function test_bug027_csv_skip_reports_only_the_matching_code(): void {
		$csv = "name,short_code,is_active,psilocybin\nBUG027 import,OLD27,0,700\nBUG027 import,NEXT27,1,900\n";
		$this->assertNotWPError( $this->upload( 'csv', 'strain', 'restore', $csv ) );
		$result = $this->upload( 'csv', 'strain', 'skip', "name,psilocybin\nBUG027 import,900\n" );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertCount( 1, $result['errors'] );
		$this->assertStringContainsString( 'NEXT27', $result['errors'][0] );
		$this->assertStringNotContainsString( 'OLD27', $result['errors'][0] );
	}

	/**
	 * Ordinary CSV import generates a fresh code even when a name matches.
	 */
	public function test_bug027_csv_import_all_reports_the_existing_code(): void {
		$csv = "name,short_code,is_active,psilocybin,pieces_per_package\nBUG027 import,OLD27,0,2100,3\n";
		$this->assertNotWPError( $this->upload( 'csv', 'edible', 'restore', $csv ) );
		$result = $this->upload( 'csv', 'edible', 'import', "name,psilocybin,pieces\nBUG027 import,2101,3\n" );
		$this->assertSame( 0, $result['imported'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertStringContainsString( 'OLD27', $result['errors'][0] );
		$this->assertCount( 1, $this->saved( 'edible' ) );
	}

	/**
	 * Exercise every JSON mode with a different short code.
	 *
	 * @return array JSON duplicate handling choices.
	 */
	public static function json_cases(): array {
		return array(
			'import all' => array( 'import' ),
			'new code'   => array( 'skip' ),
			'edit'       => array( 'update' ),
		);
	}

	/**
	 * Legacy JSON omitting a batch must preserve the batch on an explicit update.
	 */
	public function test_bug027_json_skip_and_update_by_existing_code(): void {
		$row = array(
			'name'       => 'BUG027 import',
			'short_code' => 'OLD27',
			'category'   => 'uncategorized',
			'psilocybin' => 700,
		);
		$id  = ADC_Strains::create( array( 'batch_number' => 'Lot 7' ) + $row );
		$this->assertIsInt( $id );
		$updated = $this->upload( 'json', 'strain', 'update', wp_json_encode( array( $row ) ) );
		$this->assertSame( 1, $updated['strains'] );
		$this->assertSame( 'Lot 7', ADC_Strains::get( $id )['batch_number'] );

		$row['batch_number'] = 'Lot 7';
		$skipped             = $this->upload( 'json', 'strain', 'skip', wp_json_encode( array( $row ) ) );
		$this->assertSame( 1, $skipped['strains_skipped'] );
		$this->assertStringContainsString( 'OLD27', $skipped['strain_errors'][0] );
	}

	/**
	 * JSON carries the edible batch and the stored amount per piece.
	 *
	 * @dataProvider json_cases
	 * @param string $mode JSON duplicate handling choice.
	 */
	public function test_bug027_json_rejects_matching_product_under_another_code( $mode ): void {
		$row = array(
			'name'               => 'BUG027 import',
			'batch_number'       => 'Lot 7',
			'pieces_per_package' => 3,
			'psilocybin'         => 700,
		);
		$this->assertIsInt( ADC_Edibles::create( array( 'short_code' => 'OLD27' ) + $row ) );
		$row['short_code'] = 'NEXT27';
		if ( 'update' === $mode ) {
			$this->assertIsInt( ADC_Edibles::create( array( 'psilocybin' => 200 ) + $row ) );
		}
		$before = $this->saved( 'edible' );
		$result = $this->upload( 'json', 'edible', $mode, wp_json_encode( array( $row ) ) );
		$this->assertSame( 0, $result['edibles'] );
		$this->assertSame( 1, $result['edibles_skipped'] );
		$this->assertStringContainsString( 'OLD27', $result['edible_errors'][0] );
		$this->assertSame( $before, $this->saved( 'edible' ) );
	}

	/** The old JSON tests checked batch and potency only. */
	public function test_exchange_backup_fields(): void {
		$row = array(
			'short_code' => 'REST42',
			'category'   => 'community',
			'name'       => 'BUG027 import',
			'psilocybin' => 70,
			'notes'      => "α, \"quote\"\nline",
			'sort_order' => 42,
		);
		$this->upload( 'json', 'strain', 'skip', wp_json_encode( array( $row ) ) );
		$saved = ADC_Strains::get_by_code( 'REST42' );
		$this->assertSame( $row['notes'], $saved['notes'] );
		$this->assertSame( 42, (int) $saved['sort_order'] );
	}
}
