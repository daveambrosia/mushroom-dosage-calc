<?php
/**
 * IMP-006. Redirect tests do not exercise access to the admin log or its output.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Check the read-only QR failure log in the WordPress admin. */
class Test_ADC_Admin_QR_Log extends WP_UnitTestCase {
	/** The test bootstrap normally loads the public side of the plugin. */
	public function set_up(): void {
		parent::set_up();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-qr-log.php';
		delete_option( 'adc_qr_failure_log' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Capture even a direct call that bypasses the admin menu. */
	private function render(): string {
		ob_start();
		try {
			ADC_Admin_QR_Log::render_page();
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** A subscriber must be denied even if the callback is invoked directly. */
	public function test_subscriber_cannot_read_the_log(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( WPDieException::class );
		$this->render();
	}

	/** An empty installation should have an explicit empty state. */
	public function test_empty_log(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'No QR failures recorded', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	/** Render aggregates in site time, with no links or raw scan details. */
	public function test_admin_sees_readable_groups_and_site_time(): void {
		update_option( 'timezone_string', 'Asia/Kathmandu' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i:s' );
		ADC_QR_Failure_Log::record( 'inactive', 'OFF-1' );
		ADC_QR_Failure_Log::record( 'inactive', 'OFF-1' );
		ADC_QR_Failure_Log::record( 'missing', '0' );
		ADC_QR_Failure_Log::record( 'wrong_type', 'OTHER' );
		ADC_QR_Failure_Log::record( 'malformed', 'https://example.org/?data=PRIVATE' );
		ADC_QR_Failure_Log::record( 'invalid_compact' );
		ADC_QR_Failure_Log::record( 'invalid_legacy' );
		$entries = ADC_QR_Failure_Log::entries();
		$html    = $this->render();
		$this->assertStringContainsString( wp_date( 'Y-m-d H:i:s', $entries[0]['last_seen'] ), $html );
		$this->assertSame( 1, substr_count( $html, 'OFF-1' ) );
		$this->assertStringContainsString( '>0<', $html );
		$this->assertStringContainsString( '>2<', $html );
		foreach ( array( 'Inactive product', 'Code not found', 'Wrong product type', 'Malformed link', 'Invalid compact link', 'Invalid legacy link', 'reloads', 'unique people' ) as $label ) {
			$this->assertStringContainsString( $label, $html );
		}
		$this->assertStringNotContainsString( 'PRIVATE', $html );
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertSame( $entries, ADC_QR_Failure_Log::entries() );
	}

	/** Pager links must not propagate unrelated query arguments from the request. */
	public function test_paging_uses_only_the_admin_page_and_page_number(): void {
		for ( $i = 1; $i <= 21; ++$i ) {
			ADC_QR_Failure_Log::record( 'missing', 'QR-' . $i );
		}
		$entries = ADC_QR_Failure_Log::entries();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Save the original request for restoration after read-only paging.
		$original = array( $_GET, $_SERVER );
		try {
			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=dosage-calculator-qr-log&data=PRIVATE';
			$_GET                   = array( 'data' => 'PRIVATE' );
			$first                  = $this->render();
			$_GET['paged']          = '2';
			$second                 = $this->render();
		} finally {
			list( $_GET, $_SERVER ) = $original;
		}
		$this->assertStringContainsString( 'paged=2', $first );
		$this->assertStringContainsString( 'page=dosage-calculator-qr-log', $second );
		$this->assertStringNotContainsString( 'PRIVATE', $first . $second );
		$this->assertStringContainsString( '>' . $entries[0]['code'] . '<', $first );
		$this->assertStringNotContainsString( '>' . $entries[20]['code'] . '<', $first );
		$this->assertStringContainsString( '>' . $entries[20]['code'] . '<', $second );
		$this->assertStringNotContainsString( '>' . $entries[0]['code'] . '<', $second );
	}
}
