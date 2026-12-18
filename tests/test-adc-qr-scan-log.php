<?php
/**
 * IMP-006. Scan diagnostics are private and independent of submissions.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise the actual calculator render boundary and the two QR generators. */
class Test_ADC_QR_Scan_Log extends WP_UnitTestCase {

	/** Install catalog fixtures before the test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** Each case starts without a log or privileged visitor. */
	public function set_up(): void {
		parent::set_up();
		delete_option( 'adc_qr_failure_log' );
		wp_set_current_user( 0 );
		ADC_DB::invalidate_cache();
		ADC_DB::update_settings( array( 'auto_submit_unknown_qr' => false ) );
	}

	/**
	 * Simulate the public landing page. WordPress may consume error during routing.
	 *
	 * @param string $query URL query before WordPress parsing.
	 * @param string $method Request method.
	 * @return string Inline calculator data seen by visitors.
	 */
	private function open_link( $query, $method = 'GET' ): string {
		global $wp_scripts;
		// phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- Save test globals for exact restoration.
		$state  = array( $_GET, $_SERVER, $wp_scripts );
		$before = ADC_Submissions::count_by_status();
		try {
			parse_str( $query, $params );
			unset( $params['error'] );
			$_GET                      = wp_slash( $params );
			$_SERVER['QUERY_STRING']   = wp_slash( $query );
			$_SERVER['REQUEST_METHOD'] = $method;
			$wp_scripts                = new WP_Scripts();
			do_shortcode( '[dosage_calculator][dosage_calculator]' );
			$inline = implode( '', $wp_scripts->get_data( 'adc-calculator', 'before' ) );
			$this->assertStringContainsString( 'var adcConfig', $inline );
			$this->assertSame( $before, ADC_Submissions::count_by_status() );
			return $inline;
		} finally {
			list( $_GET, $_SERVER, $wp_scripts ) = $state;
		}
	}

	/** Use the same acceptance data as the browser scanner. */
	public static function payloads(): array {
		return json_decode( file_get_contents( __DIR__ . '/fixtures/qr-scans.json' ), true );
	}

	/**
	 * A diagnostic is a single anonymous reason, never the failed data.
	 *
	 * @dataProvider payloads
	 * @param string      $query URL query.
	 * @param string|null $failure Expected reason, if invalid.
	 */
	public function test_imp006_scanner_parity( $query, $failure ): void {
		$this->open_link( $query );
		$rows = get_option( 'adc_qr_failure_log', array() );
		if ( null === $failure ) {
			$this->assertSame( array(), $rows );
			return;
		}
		$this->assertCount( 1, $rows );
		$this->assertSame( $failure, $rows[0]['reason'] );
		$this->assertSame( '', $rows[0]['code'] );
		$this->assertSame( 1, $rows[0]['count'] );
		$this->assertStringNotContainsString( 'Private', wp_json_encode( $rows ) );
	}

	/** Catalog lookups are active-only, with one private diagnosis per failure. */
	public function test_imp006_direct_links(): void {
		foreach ( array(
			'Live'    => 1,
			'Offline' => 0,
		) as $code => $active ) {
			$this->assertIsInt(
				ADC_Strains::create(
					array(
						'name'       => 'Test ' . $code,
						'short_code' => 'QR-' . $code,
						'psilocybin' => 1000,
						'is_active'  => $active,
					)
				)
			);
		}
		foreach ( array( 'type=strain&code=qr-live', 'page_id=4?code=qr-live&type=trains' ) as $query ) {
			$this->assertStringContainsString( 'QR-Live', $this->open_link( $query ) );
		}
		$this->assertFalse( get_option( 'adc_qr_failure_log' ) );
		$this->assertStringNotContainsString( 'QR-Offline', $this->open_link( 'type=strain&code=QR-Offline' ) );
		$this->open_link( 't=m&code=QR-Offline' );
		$this->open_link( 'type=edible&code=QR-Live' );
		$this->open_link( 't=e&code=QR-Gone' );
		$this->open_link( 'code=user%40example.org&type=strain' );
		$rows = get_option( 'adc_qr_failure_log' );
		$this->assertSame( array( 'malformed', 'missing', 'wrong_type', 'inactive' ), array_column( $rows, 'reason' ) );
		$this->assertSame( array( '', 'QR-Gone', 'QR-Live', 'QR-Offline' ), array_column( $rows, 'code' ) );
		$this->assertSame( array( 1, 1, 1, 2 ), array_column( $rows, 'count' ) );
	}

	/** A bad first value must not be followed by a collection using PHP's last value. */
	public function test_imp006_rejected_payload_with_repeated_fields_cannot_collect(): void {
		ADC_DB::update_settings( array( 'auto_submit_unknown_qr' => true ) );
		$key    = 'adc_qr_scan_rl_' . md5( ADC_REST_API::get_client_ip() );
		$before = get_transient( $key );
		$this->open_link( 'strain=Private&psilocybin=-1&psilocybin=123' );
		$this->open_link( 'data=bad&data=name%3APrivate%2Cpsilocybin%3A123' );
		$this->open_link( 'type=edible&pname=Private&total_mg=0&total_mg=12&pieces=10' );
		$this->open_link( 'd=t_s~pb_1&strain=Private&psilocybin=123' );
		$this->assertSame( $before, get_transient( $key ) );
		$rows = get_option( 'adc_qr_failure_log' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'invalid_legacy', $rows[0]['reason'] );
		$this->assertSame( 3, $rows[0]['count'] );
	}

	/** Replays of a miss, other WordPress traffic and shared doses are excluded. */
	public function test_imp006_do_not_count_unrelated_requests_or_redirect_landing(): void {
		foreach ( array( '', 't=e', 'type=edible', 'code=AUTH-TOKEN', 'share=Private', 'error=not_found&code=LOST&t=e&d=bad', 'error=not_found&code=&data=bad' ) as $query ) {
			$this->open_link( $query );
		}
		foreach ( array( 'HEAD', 'POST' ) as $method ) {
			$this->open_link( 't=m&code=MISSING', $method );
		}
		$this->assertFalse( get_option( 'adc_qr_failure_log' ) );
		$this->assertNotFalse( has_action( 'wp_scheduled_delete', array( ADC_QR_Failure_Log::class, 'prune' ) ) );
	}

	/** Missing package totals and non-scalar query markers never reach the JS parser. */
	public function test_imp006_incomplete_scan_markers_have_no_saved_details(): void {
		$this->open_link( 'code%5B%5D=Private' );
		$this->open_link( 'd%5B%5D=Private&strain=Valid&psilocybin=123' );
		$this->assertFalse( get_option( 'adc_qr_failure_log' ) );
		$this->open_link( 'type=edible&pname=Private&pieces=2' );
		$this->open_link( 't=edible&pieces_per_package=2' );
		$this->open_link( 'd%5B0%5D=Private' );
		$this->open_link( 'type=strain&code%5B%5D=Private' );
		$groups = get_option( 'adc_qr_failure_log', array() );
		$this->assertSame( array( 'malformed', 'invalid_compact', 'invalid_legacy' ), array_column( $groups, 'reason' ) );
		$this->assertSame( array( 1, 1, 2 ), array_column( $groups, 'count' ) );
		$this->assertStringNotContainsString( 'Private', wp_json_encode( $groups ) );
	}

	/** A second question mark and "trains" broke the generator's direct links. */
	public function test_imp006_admin_catalog_links_preserve_the_calculator_address(): void {
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-qr-generator.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'permalink_structure', '' );
		$page     = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '[dosage_calculator]',
			)
		);
		$products = array(
			'strain' => ADC_Strains::class,
			'edible' => ADC_Edibles::class,
		);
		foreach ( $products as $type => $model ) {
			$this->assertIsInt(
				$model::create(
					array(
						'name'       => 'Generator test',
						'short_code' => 'PRINT-' . $type,
						'psilocybin' => 100,
					)
				)
			);
		}
		ob_start();
		ADC_QR_Generator::render_page();
		$html = html_entity_decode( ob_get_clean() );
		foreach ( array_keys( $products ) as $type ) {
			$this->assertStringContainsString( get_permalink( $page ) . "&code=PRINT-$type&type=$type", $html );
		}
	}

	/** Plain sites cannot depend on pretty rewrite rules for printed codes. */
	public function test_imp006_generated_short_url_uses_the_sites_permalinks(): void {
		update_option( 'permalink_structure', '' );
		$this->assertSame( home_url( '/?adc_code=QR-1' ), ADC_QR_Handler::get_short_url( 'QR-1' ) );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->assertSame( home_url( '/c/QR-1' ), ADC_QR_Handler::get_short_url( 'QR-1' ) );
	}

	/** Both halves of a historical collision need the product type even in short mode. */
	public function test_bug030_generator_disambiguates_historical_codes(): void {
		global $wpdb;
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-qr-generator.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'strain', 'edible' ) as $type ) {
			// Simulate two legacy rows which predate global code checks.
			$row = array(
				'name'       => 'Legacy ' . $type,
				'short_code' => 'strain' === $type ? 'SAME' : 'same',
				'psilocybin' => 10,
			);
			$this->assertSame( 1, $wpdb->insert( ADC_DB::table( $type . 's' ), $row ) );
		}
		ADC_Strains::clear_cache();
		ADC_Edibles::clear_cache();
		ob_start();
		ADC_QR_Generator::render_page();
		$html = html_entity_decode( ob_get_clean() );
		$this->assertMatchesRegularExpression( '/data-short-url="[^"]*[?&]code=SAME&type=strain"/', $html );
		$this->assertMatchesRegularExpression( '/data-short-url="[^"]*[?&]code=same&type=edible"/', $html );
	}
}
