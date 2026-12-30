<?php
/**
 * Public product service contract.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise the service with synthetic products only. */
class Test_ADC_Product_Service extends WP_UnitTestCase {
	private const SAMPLE = array(
		'name'         => 'Summer Sample',
		'batch_number' => 'Example Batch',
		'psilocybin'   => 100,
		'psilocin'     => 1,
		'baeocystin'   => 90,
	);

	/** Install the schema before test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/**
	 * Create a real destination for tests that expect a usable plan.
	 *
	 * @param string $content Calculator shortcode and display settings.
	 * @return int
	 */
	private function page( $content = '[dosage_calculator]' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => $content,
			)
		);
	}

	/** The previous raw total missed fractional and single-blank equivalents. */
	public function test_decimal_equivalents_and_estimates(): void {
		$fixtures = json_decode( file_get_contents( __DIR__ . '/fixtures/equivalents.json' ), true );
		foreach ( $fixtures as list( $first, $second, $expected, $ceiling ) ) {
			$value = ADC_Product_Service::equivalent( $first, $second );
			$this->assertSame( $expected, $value );
			$this->assertSame( $ceiling, (int) ceil( (float) $value ) );
		}
		$this->assertSame( '0.0000000000000000014', ADC_Product_Service::equivalent( null, '0.000000000000000001' ) );
		$this->assertSame( '3', ADC_Product_Service::equivalent( '1.6000', '1' ) );
		$this->assertSame( '500', ADC_Product_Service::estimate( '100', '507', '101.4' ) );
		$this->assertSame( '0.333333333333333333333333', ADC_Product_Service::estimate( '1', '1', '3' ) );
		$this->assertWPError( ADC_Product_Service::estimate( 1, 1, '0.00' ) );
		$this->assertWPError( ADC_Product_Service::equivalent( '', null ) );
		foreach ( array( -1, '1e3', 'x', false, array(), '1.2.3', '1,000' ) as $invalid ) {
			$this->assertWPError( ADC_Product_Service::equivalent( 0, $invalid ) );
			$this->assertWPError( ADC_Product_Service::estimate( $invalid, '1', '1' ) );
		}
	}

	/** The same raw readings apply per gram or per piece, never per package. */
	public function test_plan_register_and_retry(): void {
		$this->page();
		foreach ( array( 'strain', 'edible' ) as $type ) {
			$data = self::SAMPLE + ( 'strain' === $type ? array( 'category' => 'sample' ) : array( 'pieces_per_package' => 3 ) );
			$plan = ADC_Product_Service::preflight( $type, $data );
			$this->assertSame(
				array(
					'action' => 'create',
					'code'   => '',
					'url'    => '',
				),
				$plan
			);
			$this->assertSame( $plan, ADC_Product_Service::preflight( $type, $data ) );
			$saved = ADC_Product_Service::register( $type, $data, $plan );
			$this->assertIsArray( $saved );
			$code = $saved['code'];
			$this->assertSame( 'reuse', $saved['action'] );
			$this->assertSame( ADC_QR_Handler::get_short_url( $code ), $saved['url'] );
			$this->assertSame( $saved, ADC_Product_Service::preflight( $type, array( 'name' => 'SUMMER   sample' ) + $data, strtolower( $code ) ) );
			$this->assertSame( $saved, ADC_Product_Service::register( $type, $data, $saved ) );
			$this->assertWPError( ADC_Product_Service::register( $type, $data, $plan ) );
			$this->assertWPError( ADC_Product_Service::preflight( $type, $data, 'UNKNOWN' ) );
			$this->assertSame( $plan, ADC_Product_Service::preflight( $type, array( 'batch_number' => 'Another' ) + $data ) );
			$this->assertSame( $plan, ADC_Product_Service::preflight( $type, array( 'baeocystin' => 1 ) + $data ) );
			$this->assertWPError( ADC_Product_Service::preflight( $type, array( 'baeocystin' => 1 ) + $data, $code ) );

			if ( 'strain' === $type ) {
				$this->assertSame( $plan, ADC_Product_Service::preflight( $type, array( 'category' => 'other' ) + $data ) );
				$api = ADC_Strains::format_for_api( ADC_Strains::get_by_code( $code ) );
				$this->assertSame( 101, $api['activeMcgPerG'] );
				$this->assertSame( 191, $api['totalMcgPerG'] );
				$this->assertSame( 101.4, $api['equivalentMcgPerG'] );
			} else {
				$this->assertSame( $plan, ADC_Product_Service::preflight( $type, array( 'pieces_per_package' => 4 ) + $data ) );
				$row = ADC_Edibles::get_by_code( $code );
				$this->assertSame( 191, (int) $row['total_mg'] );
				$this->assertSame( 101.4, ADC_Edibles::format_for_api( $row )['equivalentMcgPerPiece'] );
			}
		}
	}

	/** A plain percent passed older tests because only a following hex pair triggers URL stripping. */
	public function test_literal_product_names_round_trip(): void {
		$this->page();
		$name = "Orchard 🍄 👩🏽‍🍳 :.,?'\"\\*&%#@!() &copy; %20 %ab %~20";
		foreach ( array(
			'strain' => ADC_Strains::class,
			'edible' => ADC_Edibles::class,
		) as $type => $model ) {
			$data = array( 'name' => $name ) + self::SAMPLE;
			if ( 'edible' === $type ) {
				$data['pieces_per_package'] = 3;
			}
			$plan = ADC_Product_Service::preflight( $type, $data );
			$this->assertIsArray( $plan );
			$this->assertSame( 'create', $plan['action'] );
			$saved = ADC_Product_Service::register( $type, $data, $plan );
			$this->assertIsArray( $saved );
			$row = $model::get_by_code( $saved['code'] );
			$this->assertSame( $name, $row['name'] );
			$this->assertSame( $name, $model::format_for_api( $row )['name'] );
			$this->assertSame( $saved, ADC_Product_Service::preflight( $type, $data ) );
			$data['name'] = str_replace( array( '%20', '%ab' ), '', $name );
			$this->assertSame( $plan, ADC_Product_Service::preflight( $type, $data ) );
		}
	}

	/** A wrong type or silently clipped field must never reach a writer. */
	public function test_bad_input_is_rejected(): void {
		$this->page();
		foreach ( array(
			array( 'notes' => 'Private' ),
			array( 'is_active' => 0 ),
			array( 'short_code' => 'XYZ' ),
			array( 'psilocybin' => 1.5 ),
			array( 'psilocin' => '-1' ),
			array(
				'psilocybin' => 0,
				'psilocin'   => 0,
			),
			array( 'name' => str_repeat( 'a', 256 ) ),
			array( 'name' => '<b>%20</b>' ),
			array( 'name' => "A\x01B" ),
			array( 'category' => 'invalid category' ),
		) as $invalid ) {
			$this->assertWPError( ADC_Product_Service::preflight( 'strain', $invalid + self::SAMPLE ) );
		}
		$this->assertWPError( ADC_Product_Service::preflight( 'unknown', self::SAMPLE ) );
		$this->assertWPError( ADC_Product_Service::preflight( 'edible', self::SAMPLE ) );
		$this->assertWPError( ADC_Product_Service::preflight( 'edible', array( 'pieces_per_package' => 1.2 ) + self::SAMPLE ) );
		foreach ( array( ADC_Strains::class, ADC_Edibles::class ) as $model ) {
			$error = $model::prepare_for_save( array( 'short_code' => str_repeat( 'A', 21 ) ) + self::SAMPLE );
			$this->assertWPError( $error );
		}
	}

	/** A shared legacy code needs a typed public link for either catalog. */
	public function test_legacy_links_and_visibility(): void {
		global $wpdb;
		$page = $this->page();
		$data = array( 'pieces_per_package' => 2 ) + self::SAMPLE;
		$id   = ADC_Edibles::create( $data );
		$this->assertIsInt( ADC_Strains::create( array( 'short_code' => 'Named' ) + self::SAMPLE ) );
		$wpdb->update( ADC_DB::table( 'edibles' ), array( 'short_code' => 'Named' ), array( 'id' => $id ) );
		foreach ( array(
			'strain' => self::SAMPLE,
			'edible' => $data,
		) as $type => $fields ) {
			$plan = ADC_Product_Service::preflight( $type, $fields );
			$this->assertSame(
				add_query_arg(
					array(
						'code' => 'Named',
						'type' => $type,
					),
					get_permalink( $page )
				),
				$plan['url']
			);
		}
		$wpdb->update( ADC_DB::table( 'edibles' ), array( 'is_active' => 0 ), array( 'id' => $id ) );
		$this->assertWPError( ADC_Product_Service::preflight( 'edible', $data ) );
		$this->assertWPError( ADC_Product_Service::register( 'edible', $data, $plan ) );
		$this->assertSame( ADC_QR_Handler::get_short_url( 'Named' ), ADC_Product_Service::preflight( 'strain', self::SAMPLE )['url'] );
		$wpdb->insert( ADC_DB::table( 'strains' ), array( 'short_code' => 'Second' ) + self::SAMPLE );
		$this->assertWPError( ADC_Product_Service::preflight( 'strain', self::SAMPLE ) );
	}

	/** An unrelated page, a disabled panel or a competing payload cannot select the product. */
	public function test_broken_destinations(): void {
		$this->assertWPError( ADC_Product_Service::preflight( 'strain', self::SAMPLE ) );
		$this->page( '[dosage_calculator show_edibles="false"]' );
		$this->assertWPError( ADC_Product_Service::preflight( 'edible', array( 'pieces_per_package' => 1 ) + self::SAMPLE ) );
		foreach ( array( 'd', 'share', 'tab', '#edibles' ) as $suffix ) {
			$conflict = static function ( $url ) use ( $suffix ) {
				return str_starts_with( $suffix, '#' ) ? $url . $suffix : add_query_arg( $suffix, 'other', $url );
			};
			add_filter( 'page_link', $conflict );
			try {
				$this->assertWPError( ADC_Product_Service::preflight( 'strain', self::SAMPLE ), $suffix );
			} finally {
				remove_filter( 'page_link', $conflict );
			}
		}
		update_option( 'permalink_structure', '/%postname%/' );
		ADC_DB::update_settings( array( 'short_url_path' => '' ) );
		$this->assertWPError( ADC_Product_Service::preflight( 'strain', self::SAMPLE ) );
		ADC_DB::update_settings( array( 'short_url_path' => 'catalog' ) );
		$plan  = ADC_Product_Service::preflight( 'strain', self::SAMPLE );
		$saved = ADC_Product_Service::register( 'strain', self::SAMPLE, $plan );
		$this->assertSame( home_url( '/catalog/' . $saved['code'] ), $saved['url'] );
		ADC_DB::invalidate_cache();
	}

	/** Another connection holding the shared catalog lock must stop a create. */
	public function test_catalog_contention(): void {
		$this->page();
		$plan  = ADC_Product_Service::preflight( 'strain', self::SAMPLE );
		$key   = 'adc_catalog_' . md5( DB_NAME . ':' . ADC_DB::table( 'strains' ) );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) );
			$error = ADC_Product_Service::register( 'strain', self::SAMPLE, $plan );
			$this->assertWPError( $error );
			$this->assertSame( 'catalog_busy', $error->get_error_code() );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
			$other->close();
		}
		$this->assertSame( $plan, ADC_Product_Service::preflight( 'strain', self::SAMPLE ) );
	}

	/** Simulate queries canceled before wpdb clears its last result. */
	public function test_failed_lookups_and_retry_after_failed_readback(): void {
		$this->page();
		$plan = ADC_Product_Service::preflight( 'strain', self::SAMPLE );
		foreach ( array( 'COALESCE(psilocybin', 'MAX(CAST(SUBSTRING_INDEX', 'SELECT * FROM ' . ADC_DB::table( 'strains' ) . ' WHERE id =' ) as $pattern ) {
			$fail = static function ( $sql ) use ( $pattern ) {
				return str_contains( $sql, $pattern ) ? '' : $sql;
			};
			add_filter( 'query', $fail );
			try {
				$this->assertWPError( ADC_Product_Service::register( 'strain', self::SAMPLE, $plan ), $pattern );
			} finally {
				remove_filter( 'query', $fail );
			}
		}
		$retry = ADC_Product_Service::preflight( 'strain', self::SAMPLE );
		$this->assertSame( 'reuse', $retry['action'] );
		$this->assertSame( $retry, ADC_Product_Service::register( 'strain', self::SAMPLE, $retry ) );
		$this->assertFalse( get_option( 'adc_code_opens_strain_' . strtolower( $retry['code'] ) ) );
		$this->assertFalse( get_option( 'adc_qr_failure_log' ) );

		$fail = static function ( $sql ) {
			return str_contains( $sql, ADC_DB::table( 'edibles' ) . ' WHERE short_code =' ) ? '' : $sql;
		};
		add_filter( 'query', $fail );
		try {
			$this->assertWPError( ADC_Product_Service::preflight( 'strain', self::SAMPLE ) );
		} finally {
			remove_filter( 'query', $fail );
		}
	}
}
