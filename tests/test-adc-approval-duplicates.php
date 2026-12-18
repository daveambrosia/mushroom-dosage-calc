<?php
/**
 * BUG-027. Earlier moderation tests retried one submission ID. Two pending
 * IDs can describe the same product, and approval writes its own catalog SQL.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise duplicate detection at the point of approval. */
class Test_ADC_Approval_Duplicates extends WP_UnitTestCase {

	/** Install the catalog and queue before the test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-submissions.php';
	}

	/** Keep submission notifications local. */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * Count all matching rows directly, including inactive products.
	 *
	 * @param string $type Product type.
	 * @param string $name Product name.
	 * @return int
	 */
	private function product_count( $type, $name ): int {
		global $wpdb;
		$table = ADC_DB::table( $type . 's' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE name = %s", $name ) );
	}

	/**
	 * A duplicate must identify the original and leave both records intact.
	 *
	 * @param int   $id       Pending submission ID.
	 * @param array $original Catalog row.
	 */
	private function assert_duplicate_approval( $id, $original ): void {
		$before = ADC_Submissions::get( $id );
		$this->assertSame( 'pending', $before['status'] );
		$result = ADC_Submissions::approve( $id, 'Attempted approval' );
		$this->assertWPError( $result );
		$this->assertSame( 'duplicate_product', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $original['short_code'], $result->get_error_data()['short_code'] );
		$this->assertStringContainsString( $original['short_code'], $result->get_error_message() );
		$this->assertSame( $before, ADC_Submissions::get( $id ) );
		$this->assertSame( 1, $this->product_count( $before['type'], $original['name'] ) );
		$model = 'strain' === $before['type'] ? ADC_Strains::class : ADC_Edibles::class;
		$this->assertSame( $original, $model::get( $original['id'] ) );
	}

	/**
	 * Compare matching products and one-field differences in both catalogs.
	 *
	 * @return array
	 */
	public static function products(): array {
		return array(
			'same strain'           => array( 'strain', array() ),
			'same edible'           => array( 'edible', array() ),
			'no submitted category' => array( 'strain', array(), array( 'category' => 'lab' ) ),
			'no submitted type'     => array( 'edible', array(), array( 'product_type' => 'chocolate' ) ),
			'different batch'       => array( 'strain', array( 'batch_number' => 'B' ) ),
			'different potency'     => array( 'edible', array( 'psilocin' => 1 ) ),
		);
	}

	/**
	 * A catalog row may arrive while a submission awaits review.
	 *
	 * @dataProvider products
	 * @param string $type           Product type.
	 * @param array  $changes        Fields that distinguish the submitted product.
	 * @param array  $classification Catalog classification absent from the submission.
	 */
	public function test_bug027_approval_checks_current_catalog( $type, $changes, $classification = array() ): void {
		$product = array(
			'name'         => 'BUG027 ' . wp_generate_uuid4(),
			'batch_number' => 'A',
			'psilocybin'   => 1000,
		);
		if ( 'edible' === $type ) {
			$product['pieces_per_package'] = 10;
		} elseif ( ! $classification ) {
			$product['category'] = 'community';
		}
		$data = $changes + $product;
		if ( 'edible' === $type ) {
			unset( $data['pieces_per_package'] );
			$data['piecesPerPackage'] = '10';
		}
		$id = ADC_Submissions::create( compact( 'type', 'data' ) );
		$this->assertIsInt( $id );
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$first = $model::create( $classification + $product );
		$this->assertIsInt( $first );
		if ( ! $changes ) {
			$this->assert_duplicate_approval( $id, $model::get( $first ) );
			return;
		}

		$second = ADC_Submissions::approve( $id );
		$this->assertIsInt( $second );
		$this->assertNotSame( $first, $second );
		$this->assertSame( 'approved', ADC_Submissions::get( $id )['status'] );
		$this->assertSame( 2, $this->product_count( $type, $product['name'] ) );
	}

	/** A submitted label, including the default on legacy QR links, cannot bypass the public match at approval. */
	public function test_bug031_approval_uses_the_same_identity_as_intake(): void {
		foreach ( array( 'edible', 'strain' ) as $type ) {
			$data = array(
				'name'       => 'BUG031 ' . wp_generate_uuid4(),
				'psilocybin' => 1800,
			);
			if ( 'edible' === $type ) {
				$data['pieces_per_package'] = 12;
				$data['product_type']       = 'other';
				$classification             = array( 'product_type' => 'chocolate' );
				$model                      = ADC_Edibles::class;
			} else {
				$data['category'] = 'community';
				$classification   = array( 'category' => 'lab' );
				$model            = ADC_Strains::class;
			}
			$source  = 'qr_scan';
			$pending = ADC_Submissions::create( compact( 'type', 'source', 'data' ) );
			$this->assertIsInt( $pending );
			$catalog = $model::create( $classification + $data );
			$this->assertIsInt( $catalog );
			$this->assert_duplicate_approval( $pending, $model::get( $catalog ) );
		}
	}

	/** The caller must still be able to roll back the first approval. */
	public function test_bug027_second_pending_approval_preserves_outer_transaction(): void {
		global $wpdb;
		$data  = array(
			'name'       => 'BUG027 ' . wp_generate_uuid4(),
			'psilocybin' => 1000,
		);
		$first = ADC_Submissions::create( compact( 'data' ) );
		$this->assertIsInt( $first );
		// Seed a duplicate from before BUG-031. New submissions now stop at intake.
		$historical = ADC_Submissions::get( $first );
		unset( $historical['id'] );
		$this->assertSame( 1, $wpdb->insert( ADC_DB::table( 'submissions' ), $historical ) );
		$second = $wpdb->insert_id;
		$this->assertIsInt( $second );
		$this->assertNotSame( $first, $second );
		$this->assertNotFalse( $wpdb->query( 'SAVEPOINT bug027_caller' ) );
		$product = ADC_Submissions::approve( $first );
		$this->assertIsInt( $product );
		$this->assert_duplicate_approval( $second, ADC_Strains::get( $product ) );
		$this->assertSame( 'approved', ADC_Submissions::get( $first )['status'] );
		$this->assertNotFalse( $wpdb->query( 'ROLLBACK TO SAVEPOINT bug027_caller' ) );
		$this->assertSame( 'pending', ADC_Submissions::get( $first )['status'] );
		$this->assertSame( 0, $this->product_count( 'strain', $data['name'] ) );
	}

	/**
	 * Queue three batches before two of them arrive in the catalog.
	 *
	 * @return array Submission IDs, with the original codes for duplicate batches.
	 */
	private function mixed_batches(): array {
		$data = array(
			'name'       => 'BUG027 ' . wp_generate_uuid4(),
			'psilocybin' => 1000,
		);
		$ids  = array();
		foreach ( array( 'A', 'B', 'C' ) as $batch ) {
			$data['batch_number'] = $batch;
			$id                   = ADC_Submissions::create( compact( 'data' ) );
			$this->assertIsInt( $id );
			$ids[ $batch ] = $id;
		}
		$duplicates = array();
		foreach ( array( 'A', 'C' ) as $batch ) {
			$data['batch_number'] = $batch;
			$product              = ADC_Strains::create( $data );
			$this->assertIsInt( $product );
			$duplicates[ $ids[ $batch ] ] = ADC_Strains::get( $product )['short_code'];
		}
		return array( $ids, $duplicates );
	}

	/** Counts alone lose the association between failed IDs and existing codes. */
	public function test_bug027_bulk_approval_preserves_duplicate_messages(): void {
		list( $ids, $duplicates ) = $this->mixed_batches();
		$result                   = ADC_Submissions::bulk_approve( array_values( $ids ) );
		$this->assertSame( 1, $result['success'] );
		$this->assertSame( 2, $result['failed'] );
		$this->assertSame( 'approved', ADC_Submissions::get( $ids['B'] )['status'] );
		$this->assertArrayHasKey( 'duplicates', $result );
		$this->assertSame( array_keys( $duplicates ), array_keys( $result['duplicates'] ) );
		foreach ( $duplicates as $id => $code ) {
			$this->assertSame( 'pending', ADC_Submissions::get( $id )['status'] );
			$this->assertStringContainsString( $code, $result['duplicates'][ $id ] );
		}
	}

	/** Reviewers must see which existing code corresponds to each pending row. */
	public function test_bug027_bulk_approval_notice_identifies_each_duplicate(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( $ids, $duplicates ) = $this->mixed_batches();
		// phpcs:ignore WordPress.Security.NonceVerification -- Restore the original form after rendering.
		$previous = $_POST;
		ob_start();
		try {
			$_POST = array(
				'adc_bulk_action' => '1',
				'adc_bulk_nonce'  => wp_create_nonce( 'adc_bulk_submissions' ),
				'bulk_action'     => 'approve',
				'submission_ids'  => array_values( $ids ),
			);
			ADC_Admin_Submissions::get_instance()->render_submissions();
			list( $notice, $rows ) = explode( '</div>', ob_get_contents(), 2 );
		} finally {
			ob_end_clean();
			$_POST = $previous;
		}
		$this->assertStringContainsString( 'notice-warning', $notice );
		$this->assertStringContainsString( 'Approved 1 submission. 2 failed.', $notice );
		$this->assertSame( 'approved', ADC_Submissions::get( $ids['B'] )['status'] );
		foreach ( $duplicates as $id => $code ) {
			$this->assertSame( 'pending', ADC_Submissions::get( $id )['status'] );
			$this->assertMatchesRegularExpression( "/Submission #$id\\b[^<]*" . preg_quote( $code, '/' ) . '/', $notice );
			$this->assertSame( 2, substr_count( wp_strip_all_tags( $rows ), $code ), 'Show the code on desktop and mobile.' );
			$this->assertStringNotContainsString( "action=approve&#038;id=$id&", $rows );
			$this->assertStringContainsString( "action=reject&#038;id=$id&", $rows );
		}
	}
}
