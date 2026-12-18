<?php
/**
 * Legacy QR precision regression tests.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Server-side legacy scan handling happens before the JS scanner. */
class Test_ADC_QR_Precision extends WP_UnitTestCase {
	/**
	 * Initialize the plugin tables for this suite.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/**
	 * Cover unsupported legacy QR values.
	 *
	 * @return array Legacy query parameters that must fail validation.
	 */
	public static function invalid_scans() {
		return array(
			array( array( 'data' => 'name:Legacy,psilocybin:1.9' ) ),
			array(
				array(
					'strain'     => 'Legacy',
					'psilocybin' => '1',
					'psilocin'   => '0.9',
				),
			),
			array(
				array(
					'strain'     => 'Legacy',
					'psilocybin' => '-1',
				),
			),
			array(
				array(
					'type'               => 'edible',
					'pname'              => 'Legacy',
					'pieces'             => '2',
					'pieces_per_package' => '10',
					'total_mg'           => '10',
				),
			),
			array(
				array(
					'type'     => 'edible',
					'pname'    => 'Legacy',
					'pieces'   => '1.5',
					'total_mg' => '10',
				),
			),
			array(
				array(
					'type'     => 'edible',
					'pname'    => 'Legacy',
					'pieces'   => '0',
					'total_mg' => '10',
				),
			),
			array(
				array(
					'type'     => 'edible',
					'pname'    => 'Legacy',
					'pieces'   => '2',
					'total_mg' => '10.0009',
				),
			),
		);
	}

	/**
	 * Keep invalid legacy scans out of the moderation queue.
	 *
	 * @dataProvider invalid_scans
	 *
	 * @param array $params Legacy query parameters.
	 */
	public function test_bug004_rejected_legacy_urls_do_not_enqueue( $params ) {
		$before = ADC_Submissions::count_by_status();
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the test environment for exact restoration in finally.
		$original = $_GET;
		try {
			ADC_DB::update_settings( array( 'auto_submit_unknown_qr' => true ) );
			$_GET = $params;
			ADC_QR_Handler::process_legacy_request();
			$this->assertSame( $before, ADC_Submissions::count_by_status() );
		} finally {
			$_GET = $original;
			ADC_DB::invalidate_cache();
		}
	}

	/**
	 * Accept decimal milligrams that represent whole micrograms.
	 */
	public function test_bug004_decimal_milligrams_are_not_fractional_micrograms() {
		$product = ADC_QR_Handler::parse_legacy_url(
			array(
				'type'     => 'edible',
				'pname'    => 'Legacy',
				'pieces'   => '2',
				'total_mg' => '1.9',
			)
		);
		$this->assertSame( 950, $product['psilocybin'] );
	}
}
