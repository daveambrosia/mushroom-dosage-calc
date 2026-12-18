<?php
/**
 * BUG-006: previous approval tests covered strains, and CSV tests started
 * with a correct database row. Exercise both edible producers before export.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Verify that moderation preserves submitted product values. */
class Test_ADC_Approval extends WP_UnitTestCase {

	/**
	 * Initialize the plugin tables for this suite.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-submissions.php';
	}

	/**
	 * Enable submissions and suppress outbound mail.
	 */
	public function set_up(): void {
		parent::set_up();
		ADC_DB::invalidate_cache();
		ADC_DB::update_settings( array( 'allow_submit' => true ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * Invalidate the catalog cache after moderation.
	 */
	public function tear_down(): void {
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/**
	 * Submit a product through the public REST route.
	 *
	 * @param array  $data Product fields.
	 * @param string $type Submission type.
	 *
	 * @return WP_REST_Response Submission response.
	 */
	private function submit( $data, $type = 'edible' ) {
		$request = new WP_REST_Request( 'POST', '/adc/v1/submit' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( compact( 'type', 'data' ) ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restore the original test environment without transforming it.
		$ip = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.106';
			return rest_do_request( $request );
		} finally {
			$_SERVER['REMOTE_ADDR'] = $ip;
		}
	}

	/**
	 * Render the moderation screen as an administrator.
	 *
	 * @param array $link Single action in the page URL.
	 * @param array $bulk Bulk form fields.
	 * @return string Captured review markup.
	 */
	private function review( $link = array(), $bulk = array() ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification -- Save request globals for restoration.
		$previous = array( $_GET, $_POST );
		ob_start();
		try {
			$_GET  = $link ? $link + array( '_wpnonce' => wp_create_nonce( 'adc_submission_action' ) ) : array();
			$_POST = $bulk ? $bulk + array(
				'adc_bulk_action' => '1',
				'adc_bulk_nonce'  => wp_create_nonce( 'adc_bulk_submissions' ),
			) : array();
			ADC_Admin_Submissions::get_instance()->render_submissions();
			return ob_get_contents();
		} finally {
			ob_end_clean();
			list( $_GET, $_POST ) = $previous;
		}
	}

	/** The admin screen used to report success even when reject returned an error. */
	public function test_bug023_failed_rejection_is_reported(): void {
		$html = $this->review(
			array(
				'action' => 'reject',
				'id'     => 0,
			)
		);
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( 'Submission rejected.', $html );
	}

	/** An old action URL can still be present when a moderator submits the bulk form. */
	public function test_bug023_mixed_bulk_result_does_not_repeat_the_link_action(): void {
		$id    = ADC_Submissions::create( array() );
		$other = ADC_Submissions::create( array() );
		$html  = $this->review(
			array(
				'action' => 'reject',
				'id'     => $other,
			),
			array(
				'bulk_action'    => 'reject',
				'submission_ids' => array( $id, 0 ),
			)
		);
		$this->assertSame( 'rejected', ADC_Submissions::get( $id )['status'] );
		$this->assertSame( 'pending', ADC_Submissions::get( $other )['status'] );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Rejected 1', $html );
		$this->assertStringContainsString( '1 failed', $html );
	}

	/** Blocking contact details must not overwrite a decision another reviewer just made. */
	public function test_bug023_block_keeps_a_completed_decision(): void {
		$id = ADC_Submissions::create(
			array(
				'submitter_email' => 'block-test@example.org',
				'data'            => array(
					'name'       => 'Moderated product',
					'psilocybin' => 3000,
				),
			)
		);
		$this->assertIsInt( ADC_Submissions::approve( $id, 'First decision' ) );
		$before = ADC_Submissions::get( $id );
		$html   = $this->review(
			array(
				'action' => 'block',
				'id'     => $id,
			)
		);
		$this->assertSame( $before, ADC_Submissions::get( $id ) );
		$this->assertTrue( ADC_Submissions::is_blacklisted( 'email', 'block-test@example.org' ) );
		$this->assertStringContainsString( 'Submitter blocked', $html );
		$this->assertStringNotContainsString( 'and submission rejected', $html );
	}

	/**
	 * Cover calculator and maker package formats.
	 *
	 * @return array Package fields, piece counts and expected compound amounts.
	 */
	public static function products() {
		return array(
			'calculator'      => array( array( 'piecesPerPackage' => 10 ), 10, 1000, 10000 ),
			'maker'           => array(
				array(
					'pieces_per_package' => 10,
					'total_mg'           => 10,
				),
				10,
				1000,
				10000,
			),
			'one piece'       => array( array( 'piecesPerPackage' => 1 ), 1, 1000, 1000 ),
			// The calculator rounds 10000 / 3 once before posting.
			'rounded thirds'  => array( array( 'piecesPerPackage' => 3 ), 3, 3333, 9999 ),
			'matching counts' => array(
				array(
					'piecesPerPackage'   => '10',
					'pieces_per_package' => 10,
				),
				10,
				1000,
				10000,
			),
		);
	}

	/**
	 * Preserve per-piece amounts through approval and derive the exported package amount.
	 *
	 * @dataProvider products
	 *
	 * @param array $fields    Submitted package metadata.
	 * @param int   $pieces    Expected piece count.
	 * @param int   $per_piece Psilocybin in mcg/piece.
	 * @param int   $package   Expected package psilocybin in mcg.
	 */
	public function test_bug006_approval_preserves_per_piece_and_exports_package( $fields, $pieces, $per_piece, $package ) {
		$posted = $this->submit(
			$fields + array(
				'name'       => 'Approval Gummies',
				'psilocybin' => $per_piece,
				'psilocin'   => 7,
			)
		);
		$this->assertSame( 200, $posted->get_status() );
		$id     = $posted->get_data()['id'];
		$review = wp_strip_all_tags( $this->review() );
		$result = rest_do_request( new WP_REST_Request( 'POST', "/adc/v1/admin/submissions/$id/approve" ) );
		$this->assertSame( 200, $result->get_status() );
		$row = ADC_Edibles::get( $result->get_data()['created_id'] );
		$this->assertSame( $pieces, (int) $row['pieces_per_package'] );
		$this->assertSame( $per_piece, (int) $row['psilocybin'] );
		$this->assertSame( $per_piece + 7, (int) $row['total_mg'] );
		$this->assertSame( 'approved', ADC_Submissions::get( $id )['status'] );

		$public = rest_do_request( '/adc/v1/edibles/' . $row['short_code'] )->get_data();
		$this->assertSame( $pieces, $public['piecesPerPackage'] );
		$this->assertSame( $per_piece, $public['psilocybin'] );
		$this->assertSame( 7, $public['psilocin'] );

		$request = new WP_REST_Request( 'GET', '/adc/v1/admin/edibles/export' );
		$request->set_param( 'format', 'csv' );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		// Approval adds multiline notes, so parse records with a CSV reader.
		$stream = fopen( 'php://memory', 'r+' );
		fwrite( $stream, preg_replace( '/^\xEF\xBB\xBF/', '', $response->get_data() ) );
		rewind( $stream );
		$headers = fgetcsv( $stream, 0, ',', '"', '\\' );
		$export  = array();
		while ( ! feof( $stream ) ) {
			$record = fgetcsv( $stream, 0, ',', '"', '\\' );
			if ( false === $record ) {
				break;
			}
			$item = array_combine( $headers, $record );
			if ( $row['short_code'] === $item['short_code'] ) {
				$export = $item;
				break;
			}
		}
		fclose( $stream );
		$this->assertNotEmpty( $export );
		$this->assertSame( (string) $pieces, $export['pieces_per_package'] );
		$this->assertSame( (string) $package, $export['psilocybin'] );
		$this->assertSame( (string) ( 7 * $pieces ), $export['psilocin'] );

		// Desktop table and mobile card must agree.
		$this->assertSame( 2, substr_count( $review, number_format( $per_piece ) . ' mcg/piece' ) );
		$this->assertSame( 2, substr_count( $review, number_format( $package ) . ' mcg/pkg' ) );
	}

	/**
	 * Cover malformed manual submissions.
	 *
	 * @return array Product payloads with invalid amounts or package counts.
	 */
	public static function invalid_products() {
		return array(
			'conflict'           => array(
				'edible',
				array(
					'piecesPerPackage'   => 10,
					'pieces_per_package' => 2,
					'psilocybin'         => 1000,
				),
			),
			'missing count'      => array( 'edible', array( 'psilocybin' => 1000 ) ),
			'fractional pieces'  => array(
				'edible',
				array(
					'piecesPerPackage' => 1.5,
					'psilocybin'       => 10,
				),
			),
			'negative count'     => array(
				'edible',
				array(
					'pieces_per_package' => -2,
					'psilocybin'         => 10,
				),
			),
			'null count'         => array(
				'edible',
				array(
					'pieces_per_package' => null,
					'piecesPerPackage'   => 1,
					'psilocybin'         => 10,
				),
			),
			'no active'          => array(
				'edible',
				array(
					'piecesPerPackage' => 2,
					'baeocystin'       => 100,
				),
			),
			'fractional edible'  => array(
				'edible',
				array(
					'pieces_per_package' => 1,
					'psilocybin'         => 1.9,
				),
			),
			'fractional strain'  => array( 'strain', array( 'psilocybin' => 0.9 ) ),
			'inactive strain'    => array(
				'strain',
				array(
					'psilocybin' => 0,
					'baeocystin' => 1,
				),
			),
			'negative compound'  => array(
				'strain',
				array(
					'psilocybin' => 1,
					'psilocin'   => -2,
				),
			),
			'malformed compound' => array( 'strain', array( 'psilocybin' => array( 5 ) ) ),
		);
	}

	/**
	 * Reject malformed products before inserting a pending row.
	 *
	 * @dataProvider invalid_products
	 *
	 * @param string $type Product type.
	 * @param array  $data Invalid product fields.
	 */
	public function test_bug003_004_006_invalid_manual_submission_is_not_queued( $type, $data ) {
		$before = ADC_Submissions::count_by_status();
		$this->assertSame( 400, $this->submit( $data + array( 'name' => 'Invalid' ), $type )->get_status() );
		$this->assertSame( $before, ADC_Submissions::count_by_status() );
	}

	/**
	 * Keep the original calculator payload intact during approval.
	 */
	public function test_bug006_existing_calculator_submission_preserves_original_json() {
		$data = array(
			'name'             => 'Earlier submission',
			'piecesPerPackage' => 10,
			'psilocin'         => 1000,
		);
		$id   = ADC_Submissions::create(
			array(
				'type' => 'edible',
				'data' => $data,
			)
		);
		$row  = ADC_Edibles::get( ADC_Submissions::approve( $id ) );
		$this->assertSame( 10, (int) $row['pieces_per_package'] );
		$this->assertSame( 1000, (int) $row['psilocin'] );
		$this->assertSame( $data, json_decode( ADC_Submissions::get( $id )['data'], true ) );
	}

	/**
	 * Block approval when pending package data is ambiguous.
	 */
	public function test_bug006_ambiguous_pending_rows_cannot_be_approved() {
		$before = ADC_Edibles::get_all();
		$data   = array(
			'name'               => 'Conflict',
			'piecesPerPackage'   => 10,
			'pieces_per_package' => 2,
			'psilocybin'         => 1000,
		);
		$id     = ADC_Submissions::create(
			array(
				'type' => 'edible',
				'data' => $data,
			)
		);
		$legacy = array(
			'name'               => 'Old QR',
			'pieces_per_package' => 10,
			'total_mg'           => 10,
		);
		$qr_id  = ADC_Submissions::create(
			array(
				'type'   => 'edible',
				'source' => 'qr_scan',
				'data'   => $legacy,
			)
		);
		$html   = $this->review();
		$this->assertWPError( ADC_Submissions::approve( $id ) );
		$this->assertSame(
			array(
				'success' => 0,
				'failed'  => 2,
			),
			ADC_Submissions::bulk_approve( array( $id, $qr_id ) )
		);
		$this->assertSame( $before, ADC_Edibles::get_all() );
		$this->assertSame( 'pending', ADC_Submissions::get( $id )['status'] );
		$this->assertSame( 'pending', ADC_Submissions::get( $qr_id )['status'] );
		$this->assertSame( $data, json_decode( ADC_Submissions::get( $id )['data'], true ) );
		$this->assertStringContainsString( 'Conflicting', $html );
		$this->assertStringNotContainsString( "action=approve&#038;id=$id&", $html );
	}
}
