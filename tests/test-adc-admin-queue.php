<?php
/**
 * IMP-007. Approval tests covered decisions but never reviewed mixed sources.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise the actual admin list, including links and both responsive layouts. */
class Test_ADC_Admin_Queue extends WP_UnitTestCase {
	/** Load the admin renderer on the public test bootstrap. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-submissions.php';
	}

	/** Start each review as an administrator. */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Seed stored rows directly so even historical and malformed data can be reviewed.
	 *
	 * @param string $name   Product name.
	 * @param string $source Stored source.
	 * @param string $status Review status.
	 * @param int    $scans  Optional recorded scans.
	 * @param array  $extra  Other product fields.
	 */
	private function seed( $name, $source, $status = 'pending', $scans = 0, $extra = array() ): void {
		global $wpdb;
		$data = array(
			'name'       => $name,
			'psilocybin' => 3000,
		) + $extra;
		if ( $scans ) {
			$data['_adc_qr_scans'] = $scans;
		}
		$this->assertSame(
			1,
			$wpdb->insert(
				ADC_DB::table( 'submissions' ),
				array(
					'type'   => isset( $data['pieces_per_package'] ) ? 'edible' : 'strain',
					'data'   => wp_json_encode( $data ),
					'source' => $source,
					'status' => $status,
				)
			)
		);
	}

	/**
	 * Capture the admin page, optionally retaining entities to test HTML escaping.
	 *
	 * @param array $query Display filters.
	 * @param bool  $raw   Keep HTML entities intact.
	 * @return string
	 */
	private function review( $query = array(), $raw = false ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- Save request globals for restoration.
		$previous = array( $_GET, $_POST );
		ob_start();
		try {
			$_GET  = $query;
			$_POST = array();
			ADC_Admin_Submissions::get_instance()->render_submissions();
			return $raw ? ob_get_contents() : html_entity_decode( ob_get_contents(), ENT_QUOTES, 'UTF-8' );
		} finally {
			ob_end_clean();
			list( $_GET, $_POST ) = $previous;
		}
	}

	/** Names and potency alone cannot distinguish otherwise identical products. */
	public function test_imp007_batch_and_brand_visible_in_both_layouts(): void {
		foreach ( array( 'Lot <A>', 'Lot & B', ' ', array( 'bad' ) ) as $batch ) {
			$this->seed( 'Same strain', 'qr_scan', 'pending', 2, array( 'batch_number' => $batch ) );
		}
		foreach ( array( 'Maker <A>', 'Maker & B', ' ', array( 'bad' ) ) as $brand ) {
			$this->seed(
				'Same bar',
				'user_submit',
				'pending',
				0,
				array(
					'brand'              => $brand,
					'pieces_per_package' => 4,
				)
			);
		}
		$layouts = explode( '<div class="adc-mobile-cards">', $this->review( array(), true ) );
		$this->assertCount( 2, $layouts );
		foreach ( $layouts as $layout ) {
			$text = preg_replace( '/\s+/', ' ', wp_strip_all_tags( $layout ) );
			$this->assertStringContainsString( 'Batch: Lot &lt;A&gt;', $text );
			$this->assertStringContainsString( 'Batch: Lot &amp; B', $text );
			$this->assertStringContainsString( 'Brand: Maker &lt;A&gt;', $text );
			$this->assertStringContainsString( 'Brand: Maker &amp; B', $text );
			$this->assertSame( 2, substr_count( $text, 'Batch:' ) );
			$this->assertSame( 2, substr_count( $text, 'Brand:' ) );
			$this->assertSame( 4, substr_count( $text, 'QR scans: 2' ) );
			$this->assertSame( 4, substr_count( $text, '3,000 mcg/g' ) );
			$this->assertSame( 4, substr_count( $text, '3,000 mcg/piece (12,000 mcg/pkg calculated)' ) );
		}
	}

	/** Labels and totals must be visible outside the details button's JSON. */
	public function test_imp007_all_sources_show_scan_totals_in_table_and_cards(): void {
		$this->seed( 'Hand entered', 'user_submit', 'pending', 99 );
		$this->seed( 'Repeated', 'qr_scan', 'pending', 12 );
		$this->seed( 'Old code', 'qr_scan' );
		$this->seed( 'Historical', 'unknown' );
		$layouts = explode( '<div class="adc-mobile-cards">', $this->review() );
		$this->assertCount( 2, $layouts );
		foreach ( $layouts as $layout ) {
			$text = preg_replace( '/\s+/', ' ', wp_strip_all_tags( $layout ) );
			$this->assertStringContainsString( 'Source: Manual submission', $text );
			$this->assertStringContainsString( 'Source: QR scan', $text );
			$this->assertStringContainsString( 'QR scans: 12', $text );
			$this->assertStringContainsString( 'QR scans: 1 ', $text );
			$this->assertStringNotContainsString( 'QR scans: 99', $text );
			$this->assertStringContainsString( 'Source: Unknown', $text );
		}
	}

	/** Both filters, counts and moderation links must describe the same queue. */
	public function test_imp007_source_and_status_filters_combine(): void {
		$this->seed( 'Hand entered', 'user_submit' );
		$this->seed( 'Historical', 'unknown' );
		$this->seed( 'Repeated', 'qr_scan', 'pending', 12 );
		$this->seed( 'Declined', 'qr_scan', 'rejected' );
		$html = $this->review( array( 'source' => 'qr_scan' ) );
		$this->assertStringNotContainsString( 'Hand entered', $html );
		$this->assertStringNotContainsString( 'Historical', $html );
		$this->assertStringNotContainsString( 'Declined', $html );
		$this->assertStringContainsString( 'Repeated', $html );
		$text = wp_strip_all_tags( $html );
		foreach ( array( 'All sources (3)', 'Manual submissions (1)', 'QR scans (1)', 'Pending (1)', 'Rejected (1)' ) as $label ) {
			$this->assertStringContainsString( $label, $text );
		}
		$this->assertStringContainsString( 'status=rejected&source=qr_scan', $html );
		$this->assertStringContainsString( 'status=pending&source=user_submit', $html );
		foreach ( array( 'approve', 'reject', 'block', 'delete' ) as $action ) {
			$this->assertMatchesRegularExpression( '/href="[^"]*status=pending&source=qr_scan[^"]*&action=' . $action . '&[^"]*_wpnonce=/', $html );
		}
		$manual = $this->review( array( 'source' => 'user_submit' ) );
		$this->assertStringContainsString( 'Hand entered', $manual );
		$this->assertStringNotContainsString( 'Repeated', $manual );
		$this->assertStringContainsString( 'Historical', $this->review( array( 'source' => 'invalid' ) ) );

		$rejected = $this->review(
			array(
				'status' => 'rejected',
				'source' => 'qr_scan',
			)
		);
		$this->assertStringContainsString( 'Declined', $rejected );
		$this->assertStringNotContainsString( 'Repeated', $rejected );
		$this->assertStringContainsString( 'status=rejected&source=all', $rejected );
	}

	/** Older items must remain reachable past the model's 100-row default. */
	public function test_imp007_paging_counts_rows_in_selected_queue(): void {
		$this->seed( 'Unrelated', 'user_submit' );
		for ( $i = 1; $i <= 101; ++$i ) {
			$this->seed( "Scan #$i.", 'qr_scan' );
		}
		$query = array( 'source' => 'qr_scan' );
		$first = $this->review( $query );
		$this->assertStringContainsString( 'status=pending&source=qr_scan&paged=2', $first );
		$this->assertStringContainsString( 'QR scans (101)', wp_strip_all_tags( $first ) );
		$this->assertStringNotContainsString( 'Scan #1.', $first );
		$second = $this->review( $query + array( 'paged' => '2' ) );
		$this->assertStringContainsString( 'Scan #1.', $second );
		$this->assertStringNotContainsString( 'Scan #101.', $second );
		$this->assertStringNotContainsString( 'Unrelated', $second );
	}
}
