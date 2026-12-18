<?php
/**
 * Frontend asset lookup regression tests.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Count the page lookup itself, independently of the option and catalog caches. */
class Test_ADC_Assets extends WP_UnitTestCase {
	/**
	 * Cover shortcode discovery and late asset requests.
	 *
	 * @return array Page content and maker rendering combinations.
	 */
	public static function pages() {
		return array(
			'ordinary' => array( '[dosage_calculator]', false ),
			'widget'   => array( 'Plain content', false ),
			'mixed'    => array( '[dosage_calculator] [dosage_calculator_qr_maker]', true ),
			'late'     => array( '[dosage_calculator]', true ),
		);
	}

	/**
	 * Reuse the calculator page lookup when assets are requested again.
	 *
	 * @dataProvider pages
	 *
	 * @param string $content Initial post content.
	 * @param bool   $maker   Whether to render the maker.
	 */
	public function test_imp004_one_page_lookup( $content, $maker ) {
		global $post, $wp_scripts;
		$old_post    = $post;
		$old_scripts = $wp_scripts;
		$wp_scripts  = new WP_Scripts();
		$post        = self::factory()->post->create_and_get( array( 'post_content' => $content ) );
		$page_id     = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '[dosage_calculator]',
			)
		);
		$queries     = 0;
		$count       = static function ( $sql ) use ( &$queries ) {
			if ( str_contains( $sql, 'post_content NOT LIKE' ) && str_contains( $sql, 'post_content LIKE' ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		try {
			adc()->enqueue_public_assets();
			do_shortcode( '[dosage_calculator]' );
			if ( $maker ) {
				do_shortcode( '[dosage_calculator_qr_maker]' );
			}
			$cold = $queries;
			adc()->enqueue_calculator_assets( $maker );
			$config = $wp_scripts->get_data( 'adc-maker-qr', 'data' );
			$this->assertSame( $maker, wp_script_is( 'adc-maker-qr-page', 'enqueued' ) );
			$this->assertStringContainsString( get_permalink( $page_id ), $config );
			$this->assertSame(
				array( 1, 0, 1, 1 ),
				array( $cold, $queries - $cold, substr_count( $config, 'var adcMakerQr =' ), substr_count( $wp_scripts->get_data( 'adc-calculator', 'data' ), 'var adcData =' ) ),
				'Cold lookups, additional warm lookups, maker declarations, calculator declarations'
			);
		} finally {
			remove_filter( 'query', $count );
			$wp_scripts = $old_scripts;
			$post       = $old_post;
		}
	}
}
