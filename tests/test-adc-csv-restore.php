<?php
/**
 * BUG-016. The export arithmetic tests never submitted CSV through the importer.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise real CSV headers, mapping, catalog writes and subsequent exports.
 */
class Test_ADC_CSV_Restore extends WP_UnitTestCase {

	/**
	 * Prepare isolated plugin tables and admin classes.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-csv-importer.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-tools.php';
	}

	/**
	 * Let the importer control its transaction.
	 */
	public function start_transaction(): void {}

	/**
	 * Remove seeded products before each export.
	 */
	private function reset_catalog(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}adc_strains" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}adc_edibles" );
		ADC_Strains::clear_cache();
		ADC_Edibles::clear_cache();
	}

	/**
	 * Start with empty catalogs.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_catalog();
	}

	/**
	 * Remove fixture rows even if an assertion failed.
	 */
	public function tear_down(): void {
		$this->reset_catalog();
		parent::tear_down();
	}

	/**
	 * Simulate the upload after the admin page has checked the nonce.
	 *
	 * @param string $type Catalog type.
	 * @param string $csv  Uploaded bytes, including the export BOM if present.
	 * @param string $mode Duplicate handling selection.
	 * @return array|WP_Error Import summary or error.
	 */
	private function upload( $type, $csv, $mode = 'restore' ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the test environment for exact restoration in finally.
		$post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the test environment for exact restoration in finally.
		$files = $_FILES;
		$file  = tmpfile();
		try {
			fwrite( $file, $csv );
			fflush( $file );
			$_FILES['csv_file'] = array(
				'name'     => 'catalog.csv',
				'tmp_name' => stream_get_meta_data( $file )['uri'],
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen( $csv ),
			);
			$_POST              = array(
				'import_type'      => $type,
				'skip_duplicates'  => $mode,
				'default_category' => 'uncategorized',
			);
			return ( new ReflectionMethod( ADC_CSV_Importer::class, 'handle_upload' ) )->invoke( null );
		} finally {
			fclose( $file );
			$_POST  = $post;
			$_FILES = $files;
		}
	}

	/**
	 * Cover new and existing rows in both catalogs.
	 *
	 * @return array Test cases.
	 */
	public static function catalogs(): array {
		return array(
			'new strains'      => array( 'strain', false ),
			'existing strains' => array( 'strain', true ),
			'new edibles'      => array( 'edible', false ),
			'existing edibles' => array( 'edible', true ),
		);
	}

	/**
	 * A blank CSV field cannot distinguish an empty string from an unset batch.
	 * Preserve the database representation of existing seed rows on restore.
	 */
	public function test_bug016_restore_preserves_an_unset_batch(): void {
		global $wpdb;
		foreach ( array( 'strain', 'edible' ) as $type ) {
			$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
			$code  = 'SEED-' . strtoupper( $type );
			$id    = $model::create(
				array(
					'name'       => 'Seed',
					'short_code' => $code,
					'psilocybin' => 1000,
				)
			);
			$this->assertIsInt( $id );
			$this->assertSame( 1, $wpdb->update( ADC_DB::table( $type . 's' ), array( 'batch_number' => null ), array( 'id' => $id ) ) );
			$this->assertNull( $model::get( $id )['batch_number'] );
			$header = 'edible' === $type ? ',pieces_per_package' : '';
			$value  = 'edible' === $type ? ',1' : '';
			$csv    = "name,short_code,batch_number,is_active,psilocybin$header\nSeed,$code,,1,1000$value\n";
			$this->assertNotWPError( $this->upload( $type, $csv ) );
			$this->assertNull( $model::get( $id )['batch_number'] );
		}
	}

	/**
	 * Restore two batches with the same display name from an actual CSV response.
	 *
	 * @dataProvider catalogs
	 * @param string $type      Catalog type.
	 * @param bool   $populated Whether the destination already has these codes.
	 */
	public function test_bug016_restore_preserves_identity_and_visibility( $type, $populated ): void {
		$model    = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$expected = array();
		$ids      = array();
		foreach ( array( 1, 10 ) as $index => $pieces ) {
			$code = 'CSV-' . $pieces;
			$row  = array(
				'name'          => 'Example, two batches',
				'short_code'    => $code,
				'batch_number'  => 'Lot ' . $pieces,
				'is_active'     => $index,
				'psilocybin'    => 1000 + $index,
				'psilocin'      => 21 + $index,
				'norpsilocin'   => 15 + $index,
				'baeocystin'    => 12 + $index,
				'norbaeocystin' => 9 + $index,
				'aeruginascin'  => 4 + $index,
				'notes'         => "First line\nSecond line",
				'sort_order'    => 20 + $index,
			);
			if ( 'edible' === $type ) {
				$row['pieces_per_package'] = $pieces;
			}
			$expected[ $code ] = $row;
			$ids[ $code ]      = $model::create( $row );
			$this->assertIsInt( $ids[ $code ] );
		}

		$request = new WP_REST_Request( 'GET', "/adc/v1/admin/{$type}s/export" );
		$request->set_param( 'format', 'csv' );
		$response = 'strain' === $type ? ADC_REST_API::admin_export_strains( $request ) : ADC_REST_API::admin_export_edibles( $request );
		$this->assertSame( 200, $response->get_status() );
		if ( $populated ) {
			foreach ( $ids as $code => $id ) {
				$this->assertNotWPError(
					$model::update(
						$id,
						array(
							'is_active'  => 1 - $expected[ $code ]['is_active'],
							'psilocybin' => 99,
						)
					)
				);
			}
		} else {
			$this->reset_catalog();
		}
		$result = $this->upload( $type, $response->get_data() );
		$this->assertNotWPError( $result );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 2, $result['imported'] );
		$stored = $model::get_all( array( 'active_only' => false ) );
		$this->assertCount( 2, $stored );
		$by_code = array_column( $stored, null, 'short_code' );
		foreach ( $expected as $code => $fields ) {
			$this->assertArrayHasKey( $code, $by_code );
			if ( $populated ) {
				$this->assertSame( $ids[ $code ], (int) $by_code[ $code ]['id'] );
			}
			foreach ( $fields as $field => $value ) {
				$this->assertSame( (string) $value, (string) $by_code[ $code ][ $field ], "$code $field" );
			}
		}
		$this->assertSame( array( 'CSV-10' ), array_column( $model::get_all(), 'short_code' ) );
	}

	/**
	 * Non-divisible package totals round once to whole units per piece.
	 */
	public function test_bug016_uneven_package_reexports_rounded_totals(): void {
		$csv    = "name,short_code,is_active,pieces_per_package,psilocybin,psilocin,norpsilocin,baeocystin,norbaeocystin,aeruginascin\nThirds,THREE,0,3,10000,20,16,11,7,2\n";
		$result = $this->upload( 'edible', $csv );
		$this->assertNotWPError( $result );
		$row = ADC_Edibles::get_by_code( 'THREE' );
		$this->assertIsArray( $row );
		$this->assertSame( 0, (int) $row['is_active'] );
		$formatter = new ReflectionMethod( ADC_Admin_Tools::class, 'format_edibles_for_export' );
		$export    = $formatter->invoke( null, array( $row ), true )[0];
		$expected  = array(
			'psilocybin'    => array( 3333, 9999 ),
			'psilocin'      => array( 7, 21 ),
			'norpsilocin'   => array( 5, 15 ),
			'baeocystin'    => array( 4, 12 ),
			'norbaeocystin' => array( 2, 6 ),
			'aeruginascin'  => array( 1, 3 ),
		);
		foreach ( $expected as $field => list( $piece, $package ) ) {
			$this->assertSame( $piece, (int) $row[ $field ], $field );
			$this->assertSame( $package, $export[ $field ], $field );
		}
	}

	/**
	 * Invalid identities and conflicting QR targets.
	 *
	 * @return array Invalid second rows.
	 */
	public static function conflicts(): array {
		return array(
			'missing code'       => array( 'Second,other,,0,700' ),
			'blank status'       => array( 'Second,other,SECOND,,700' ),
			'unknown status'     => array( 'Second,other,SECOND,maybe,700' ),
			'code with markup'   => array( 'Second,other,<b>SECOND</b>,0,700' ),
			'oversized code'     => array( 'Second,other,123456789012345678901,0,700' ),
			'duplicate in file'  => array( 'Second,other,first,1,700' ),
			'other name in DB'   => array( 'Second,other,TAKEN,1,700' ),
			'other catalog code' => array( 'Second,other,EDIBLE,0,700' ),
			'negative value'     => array( 'Second,other,SECOND,0,-700' ),
			'invalid model row'  => array( 'Second,other,SECOND,0,100001' ),
		);
	}

	/**
	 * Reject the whole upload before changing any QR target.
	 *
	 * @dataProvider conflicts
	 * @param string $bad_row Invalid row after an otherwise valid change.
	 */
	public function test_bug016_restore_rejects_conflicts_before_writing( $bad_row ): void {
		$this->assertIsInt(
			ADC_Strains::create(
				array(
					'name'       => 'Existing',
					'short_code' => 'TAKEN',
					'psilocybin' => 500,
				)
			)
		);
		$this->assertIsInt(
			ADC_Edibles::create(
				array(
					'name'       => 'Other',
					'short_code' => 'EDIBLE',
					'psilocybin' => 500,
				)
			)
		);
		$before = ADC_Strains::get_all( array( 'active_only' => false ) );
		$result = $this->upload( 'strain', "name,category,short_code,is_active,psilocybin\nFirst,other,FIRST,1,900\n$bad_row\n" );
		$this->assertWPError( $result );
		$this->assertSame( $before, ADC_Strains::get_all( array( 'active_only' => false ) ) );
	}

	/**
	 * A missing batch can be filled, but the same code must never be reassigned to another lot.
	 */
	public function test_bug016_distinct_batches_and_omitted_products(): void {
		$header = "name,short_code,batch_number,is_active,psilocybin\n";
		$first  = "Demo,ONE,A,1,700\n";
		$second = "Demo,TWO,B,0,900\n";
		$this->assertIsInt(
			ADC_Strains::create(
				array(
					'name'       => 'Demo',
					'short_code' => 'ONE',
					'psilocybin' => 500,
				)
			)
		);
		$this->assertNotWPError( $this->upload( 'strain', $header . $first . $second ) );
		$before = ADC_Strains::get_by_code( 'ONE' );
		$this->assertSame( 'A', $before['batch_number'] );
		$this->assertNotWPError( $this->upload( 'strain', $header . $second ) );
		$this->assertWPError( $this->upload( 'strain', $header . "Demo,ONE,B,0,900\n" ) );
		$this->assertSame( $before, ADC_Strains::get_by_code( 'ONE' ) );
	}

	/**
	 * An insert failure after a visibility change must roll back both data and public results.
	 */
	public function test_bug016_late_restore_failure_preserves_catalog(): void {
		$id = ADC_Edibles::create(
			array(
				'name'       => 'First',
				'short_code' => 'ONE',
				'psilocybin' => 500,
			)
		);
		$this->assertIsInt( $id );
		$before = ADC_Edibles::get_all();
		$table  = ADC_DB::table( 'edibles' );
		$writes = array();
		$fail   = static function ( $query ) use ( $table, &$writes ) {
			if ( str_contains( $query, $table ) && preg_match( '/^(UPDATE|INSERT) /i', $query, $match ) ) {
				$writes[] = $match[1];
				if ( 'INSERT' === $match[1] ) {
					return '';
				}
			}
			return $query;
		};
		add_filter( 'query', $fail );
		try {
			$result = $this->upload( 'edible', "name,short_code,is_active,pieces_per_package,psilocybin\nFirst,ONE,0,2,600\nSecond,TWO,1,3,700\n" );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( array( 'UPDATE', 'INSERT' ), $writes );
		$this->assertWPError( $result );
		$this->assertSame( $before[0], ADC_Edibles::get( $id ) );
		$this->assertNull( ADC_Edibles::get_by_code( 'TWO' ) );
		$this->assertSame( $before, ADC_Edibles::get_all() );
	}

	/**
	 * Malformed mode, duplicate headers, wrong catalog and invalid count must fail closed.
	 */
	public function test_bug016_only_explicit_valid_restore_can_change_visibility(): void {
		$csv = "name,short_code,is_active,pieces_per_package,psilocybin\nDemo,ONE,0,10,700\n";
		$this->assertWPError( $this->upload( 'edible', $csv, 're!store' ) );
		$this->assertWPError( $this->upload( 'strain', $csv ) );
		$this->assertWPError( $this->upload( 'edible', str_replace( ',10,', ',0,', $csv ) ) );
		$this->assertWPError( $this->upload( 'edible', str_replace( ',10,', ',1.5,', $csv ) ) );
		$this->assertWPError( $this->upload( 'edible', "name,short_code,is_active,is_active,pieces_per_package,psilocybin\nDemo,ONE,0,1,10,700\n" ) );
		$this->assertSame( array(), ADC_Edibles::get_all( array( 'active_only' => false ) ) );
		$this->assertSame( array(), ADC_Strains::get_all( array( 'active_only' => false ) ) );
	}

	/**
	 * Legacy files still support name matching. Only explicit restore can set visibility or codes.
	 */
	public function test_bug016_ordinary_import_preserves_legacy_matching(): void {
		$legacy = "name,category,psilocybin %\nLegacy,other,0.62\n";
		$this->assertSame( 1, $this->upload( 'strain', $legacy, 'skip' )['imported'] );
		$this->assertSame( 1, $this->upload( 'strain', $legacy, 'skip' )['skipped'] );
		$row = ADC_Strains::get_all()[0];
		$this->assertSame( 6200, (int) $row['psilocybin'] );
		$csv = "name,category,short_code,is_active,psilocybin\nLegacy,other,REPLACED,0,800\n";
		$this->assertSame( 1, $this->upload( 'strain', $csv, 'update' )['imported'] );
		$updated = ADC_Strains::get( $row['id'] );
		$this->assertSame( $row['short_code'], $updated['short_code'] );
		$this->assertSame( 1, (int) $updated['is_active'] );
		$this->assertSame( 800, (int) $updated['psilocybin'] );
		$this->assertWPError( $this->upload( 'strain', $legacy ) );
		$this->assertSame( 1, $this->upload( 'edible', "name,pieces,psilocybin\nLegacy,10,7000\n", 'import' )['imported'] );
		$this->assertSame( 700, (int) ADC_Edibles::get_all()[0]['psilocybin'] );
	}
}
