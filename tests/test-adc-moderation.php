<?php
/**
 * BUG-023. Prior approval tests stopped at successful writes and invalid data.
 * Force the review write to fail after a real product insert.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Check moderation against both real catalog tables and warmed REST lists. */
class Test_ADC_Moderation extends WP_UnitTestCase {

	/**
	 * Unique product name for cleanup after real commits.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Submission fixtures created by this test.
	 *
	 * @var int[]
	 */
	private $ids = array();

	/**
	 * Session setting before exercising standalone transactions.
	 *
	 * @var string
	 */
	private $autocommit;

	/** Initialize the plugin tables before exercising transaction boundaries. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** Let approval own its transaction except in the explicit nesting test. */
	public function start_transaction(): void {}

	/** Start in normal WordPress autocommit mode and suppress outbound mail. */
	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$this->name       = 'BUG023 ' . wp_generate_uuid4();
		$this->autocommit = $wpdb->get_var( 'SELECT @@autocommit' );
		$wpdb->query( 'SET autocommit = 1' );
		add_filter( 'pre_wp_mail', '__return_true' );
		wp_set_current_user( 1 );
	}

	/** Remove only this test's records, even after a failed assertion. */
	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET autocommit = 1' );
		foreach ( $this->ids as $id ) {
			ADC_Submissions::delete( $id );
		}
		foreach ( array( 'strains', 'edibles' ) as $key ) {
			$wpdb->delete( ADC_DB::table( $key ), array( 'name' => $this->name ) );
		}
		ADC_Strains::clear_cache();
		ADC_Edibles::clear_cache();
		if ( '0' === $this->autocommit ) {
			$wpdb->query( 'SET autocommit = 0' );
		}
		parent::tear_down();
	}

	/**
	 * Queue a valid product without using the public submission quota.
	 *
	 * @param string $type   Catalog type.
	 * @param array  $fields Product field overrides.
	 * @return int Submission ID.
	 */
	private function queue( $type, $fields = array() ): int {
		$id = ADC_Submissions::create(
			array(
				'type' => $type,
				'data' => $fields + array(
					'name'             => $this->name,
					'psilocybin'       => 1000,
					'piecesPerPackage' => 10,
				),
			)
		);
		$this->assertIsInt( $id );
		$this->ids[] = $id;
		return $id;
	}

	/**
	 * Check persisted IDs independently of potentially stale caches.
	 *
	 * @param string $type Catalog type.
	 * @return int[] Matching IDs.
	 */
	private function products( $type ): array {
		global $wpdb;
		$table = ADC_DB::table( $type . 's' );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE name = %s", $this->name ) ) );
	}

	/**
	 * Fail one statement. An empty query makes wpdb return false, while an
	 * extra false condition exercises a successful UPDATE affecting zero rows.
	 *
	 * @param string   $fragment SQL fragment, ignoring identifier quotes.
	 * @param callable $action   Moderation call.
	 * @param string   $mode     Failure to inject.
	 * @return mixed Moderation result.
	 */
	private function fail_query( $fragment, $action, $mode = 'error' ) {
		$hit    = false;
		$filter = static function ( $sql ) use ( $fragment, $mode, &$hit ) {
			if ( $hit || ! str_contains( str_replace( '`', '', $sql ), $fragment ) ) {
				return $sql;
			}
			$hit = true;
			if ( 'zero' === $mode ) {
				return $sql . ' AND 1 = 0';
			}
			if ( 'engine' === $mode ) {
				return "SELECT 'MyISAM' AS ENGINE";
			}
			if ( 'reconnect' === $mode ) {
				return str_replace( 'CONNECTION_ID()', '0', $sql );
			}
			return '';
		};
		add_filter( 'query', $filter );
		try {
			$result = $action();
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertTrue( $hit, "Expected to intercept $fragment" );
		return $result;
	}

	/**
	 * Exercise both failure signals on both catalog models.
	 *
	 * @return array Test parameters.
	 */
	public static function review_failures(): array {
		return array(
			'strain error' => array( 'strain', 'error' ),
			'strain zero'  => array( 'strain', 'zero' ),
			'edible error' => array( 'edible', 'error' ),
			'edible zero'  => array( 'edible', 'zero' ),
		);
	}

	/**
	 * An unsuccessful review must leave no orphan, audit change or cache bump.
	 *
	 * @dataProvider review_failures
	 * @param string $type Catalog type.
	 * @param string $mode Failure type.
	 */
	public function test_bug023_failed_status_rolls_back_and_retries_once( $type, $mode ): void {
		$id      = $this->queue( $type );
		$before  = ADC_Submissions::get( $id );
		$model   = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$version = (int) get_option( $model::CACHE_VERSION_KEY, 1 );
		$key     = $type . 's';
		$public  = rest_do_request( "/adc/v1/$key" )->get_data();
		$result  = $this->fail_query(
			'UPDATE ' . ADC_DB::table( 'submissions' ),
			static fn() => ADC_Submissions::approve( $id, 'Failed' ),
			$mode
		);
		$this->assertSame( $before, ADC_Submissions::get( $id ) );
		$this->assertSame( array(), $this->products( $type ) );
		$this->assertWPError( $result );
		$this->assertSame( $version, (int) get_option( $model::CACHE_VERSION_KEY, 1 ) );
		$this->assertSame( $public, get_transient( "adc_rest_{$key}_all_" . ADC_VERSION . "_{$version}" ) );

		$product = ADC_Submissions::approve( $id, '<b>Approved</b>' );
		$this->assertIsInt( $product );
		$after = ADC_Submissions::get( $id );
		$this->assertSame( 'approved', $after['status'] );
		$this->assertSame( 'Approved', $after['admin_notes'] );
		$this->assertSame( get_current_user_id(), (int) $after['reviewed_by'] );
		$this->assertNotEmpty( $after['reviewed_at'] );
		$this->assertSame( $before['data'], $after['data'] );
		$this->assertSame( $version + 1, (int) get_option( $model::CACHE_VERSION_KEY, 1 ) );
		$this->assertContains( $product, array_column( rest_do_request( "/adc/v1/$key" )->get_data()[ $key ], 'id' ) );
		$this->assertWPError( ADC_Submissions::approve( $id, 'Repeated' ) );
		$this->assertWPError( ADC_Submissions::reject( $id, 'Too late' ) );
		$this->assertSame( $after, ADC_Submissions::get( $id ) );
		$this->assertSame( array( $product ), $this->products( $type ) );
	}

	/** A rejection is final, including when a second reviewer sends new notes. */
	public function test_bug023_rejection_prevents_late_decisions(): void {
		$id = $this->queue( 'strain' );
		$this->assertTrue( ADC_Submissions::reject( $id, 'Original' ) );
		$before = ADC_Submissions::get( $id );
		$this->assertWPError( ADC_Submissions::approve( $id ) );
		$this->assertWPError( ADC_Submissions::reject( $id, 'Repeated' ) );
		$this->assertSame( $before, ADC_Submissions::get( $id ) );
		$this->assertSame( array(), $this->products( 'strain' ) );
	}

	/**
	 * Values that would silently truncate with WordPress SQL modes.
	 *
	 * @return array Product types and overflowing fields.
	 */
	public static function overlong_fields(): array {
		return array(
			array( 'strain', 'name' ),
			array( 'edible', 'short_code' ),
			array( 'edible', 'admin_notes' ),
		);
	}

	/**
	 * Preserve the normal wpdb insert and update column-length checks.
	 *
	 * @dataProvider overlong_fields
	 * @param string $type  Catalog type.
	 * @param string $field Field to overflow.
	 */
	public function test_bug023_overlong_fields_cannot_be_approved( $type, $field ): void {
		$fields = array();
		$notes  = '';
		if ( 'name' === $field ) {
			$this->name     = str_pad( $this->name, 255, 'a' );
			$fields['name'] = $this->name . 'x';
		} elseif ( 'short_code' === $field ) {
			$fields['short_code'] = substr( wp_generate_uuid4(), 0, 21 );
		} else {
			$notes = str_repeat( 'x', 65536 );
		}
		$id     = $this->queue( $type, $fields );
		$before = ADC_Submissions::get( $id );
		$this->assertWPError( ADC_Submissions::approve( $id, $notes ) );
		$this->assertSame( $before, ADC_Submissions::get( $id ) );
		$this->assertSame( array(), $this->products( $type ) );
	}

	/** Count each real transition once, including mixed failures and stale IDs. */
	public function test_bug023_bulk_counts_only_committed_decisions(): void {
		$first  = $this->queue( 'strain' );
		$second = $this->queue( 'edible' );
		$bulk   = $this->fail_query(
			'UPDATE ' . ADC_DB::table( 'submissions' ),
			static fn() => ADC_Submissions::bulk_approve( array( $first, $second, $second, 0 ) )
		);
		$this->assertSame( 1, $bulk['success'] );
		$this->assertSame( 3, $bulk['failed'] );
		$this->assertSame( 'pending', ADC_Submissions::get( $first )['status'] );
		$this->assertSame( array(), $this->products( 'strain' ) );
		$this->assertCount( 1, $this->products( 'edible' ) );
		$rejected = ADC_Submissions::bulk_reject( array( $second, 0, $first, $first ) );
		$this->assertSame( 1, $rejected['success'] );
		$this->assertSame( 3, $rejected['failed'] );
		$this->assertSame( 'approved', ADC_Submissions::get( $second )['status'] );
		$this->assertSame( 'rejected', ADC_Submissions::get( $first )['status'] );
	}

	/** A failed rollback leaves an unsafe connection. Stop processing that batch. */
	public function test_bug023_unconfirmed_rollback_stops_bulk_approval(): void {
		global $wpdb;
		$first  = $this->queue( 'strain' );
		$second = $this->queue( 'edible' );
		try {
			$result = $this->fail_query(
				'ROLLBACK',
				fn() => $this->fail_query(
					'UPDATE ' . ADC_DB::table( 'submissions' ),
					static fn() => ADC_Submissions::bulk_approve( array( $first, $second ) )
				)
			);
		} finally {
			$wpdb->query( 'ROLLBACK' );
		}
		$this->assertSame( 0, $result['success'] );
		$this->assertSame( 2, $result['failed'] );
		$this->assertSame( 'pending', ADC_Submissions::get( $first )['status'] );
		$this->assertSame( 'pending', ADC_Submissions::get( $second )['status'] );
		$this->assertSame( array(), $this->products( 'strain' ) );
		$this->assertSame( array(), $this->products( 'edible' ) );
	}

	/** Require real outcomes on the administrator routes, including reject errors. */
	public function test_bug023_rest_moderation_reports_errors(): void {
		$id    = $this->queue( 'edible' );
		$route = "/adc/v1/admin/submissions/$id/";
		$post  = static fn( $action ) => rest_do_request( new WP_REST_Request( 'POST', $route . $action ) )->get_status();
		foreach ( array( 'approve', 'reject' ) as $action ) {
			$status = $this->fail_query(
				'UPDATE ' . ADC_DB::table( 'submissions' ),
				static fn() => $post( $action )
			);
			$this->assertSame( 500, $status );
		}
		$this->assertSame( 'pending', ADC_Submissions::get( $id )['status'] );
		$this->assertSame( 200, $post( 'approve' ) );
		$this->assertSame( 409, $post( 'approve' ) );
		$this->assertSame( 409, $post( 'reject' ) );
		$this->assertSame( 'approved', ADC_Submissions::get( $id )['status'] );
		$this->assertCount( 1, $this->products( 'edible' ) );
	}

	/**
	 * Cover each source WordPress can prioritize over the route parameter.
	 *
	 * @return array Moderation actions and conflicting ID sources.
	 */
	public static function conflicting_ids(): array {
		$cases = array();
		foreach ( array( 'approve', 'reject' ) as $action ) {
			foreach ( array( 'json', 'query', 'form' ) as $source ) {
				$cases[ "$action $source" ] = array( $action, $source );
			}
		}
		return $cases;
	}

	/**
	 * BUG-025. Earlier REST checks supplied only the route ID. A conflicting
	 * parameter must never redirect a decision or a stale retry to another row.
	 *
	 * @dataProvider conflicting_ids
	 * @param string $action Moderation action.
	 * @param string $source Conflicting ID source.
	 */
	public function test_bug025_only_the_url_submission_can_be_moderated( $action, $source ): void {
		$target  = $this->queue( 'strain' );
		$other   = $this->queue( 'edible' );
		$before  = ADC_Submissions::get( $other );
		$request = new WP_REST_Request( 'POST', "/adc/v1/admin/submissions/$target/$action" );
		if ( 'json' === $source ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'id' => $other ) ) );
		} elseif ( 'query' === $source ) {
			$request->set_query_params( array( 'id' => $other ) );
		} else {
			$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
			$request->set_body_params( array( 'id' => $other ) );
		}

		$response = rest_do_request( clone $request );
		$this->assertSame( 200, $response->get_status() );
		$decision = ADC_Submissions::get( $target );
		$this->assertSame( 'approve' === $action ? 'approved' : 'rejected', $decision['status'] );
		$this->assertSame( $before, ADC_Submissions::get( $other ) );
		$this->assertSame( 409, rest_do_request( $request )->get_status() );
		$this->assertSame( $decision, ADC_Submissions::get( $target ) );
		$this->assertSame( $before, ADC_Submissions::get( $other ) );
		$expected = 'approve' === $action ? array( $response->get_data()['created_id'] ) : array();
		$this->assertSame( $expected, $this->products( 'strain' ) );
		$this->assertSame( array(), $this->products( 'edible' ) );
	}

	/**
	 * Cover transaction boundaries as well as the two tables that must roll back.
	 *
	 * @return array SQL fragments, without depending on the test site prefix.
	 */
	public static function transaction_failures(): array {
		return array(
			'ownership'      => array( 'SET TRANSACTION READ WRITE' ),
			'start'          => array( 'START TRANSACTION' ),
			'lock'           => array( 'FOR UPDATE' ),
			'queue engine'   => array( 'submissions', 'engine' ),
			'catalog engine' => array( 'edibles', 'engine' ),
			'missing engine' => array( 'edibles', 'missing' ),
			'insert'         => array( 'INSERT INTO' ),
			'replay insert'  => array( 'INSERT INTO', 'reconnect' ),
			'replay review'  => array( 'UPDATE ', 'reconnect' ),
			'commit'         => array( 'COMMIT' ),
		);
	}

	/**
	 * Even commit failure must leave both rows and public cache state intact.
	 *
	 * @dataProvider transaction_failures
	 * @param string $fragment SQL fragment or table key.
	 * @param string $mode     Failure type.
	 */
	public function test_bug023_transaction_failure_preserves_pending_row( $fragment, $mode = 'error' ): void {
		$id     = $this->queue( 'edible' );
		$before = ADC_Submissions::get( $id );
		$bumps  = 0;
		add_filter(
			'pre_update_option_' . ADC_Edibles::CACHE_VERSION_KEY,
			static function ( $version ) use ( &$bumps ) {
				++$bumps;
				return $version;
			}
		);
		if ( 'engine' === $mode || 'missing' === $mode ) {
			$fragment = "TABLE_NAME = '" . ADC_DB::table( $fragment ) . "'";
		} elseif ( 'INSERT INTO' === $fragment ) {
			$fragment .= ' ' . ADC_DB::table( 'edibles' );
		} elseif ( 'UPDATE ' === $fragment ) {
			$fragment .= ADC_DB::table( 'submissions' );
		}
		$result = $this->fail_query( $fragment, static fn() => ADC_Submissions::approve( $id ), $mode );
		$this->assertWPError( $result );
		$this->assertSame( $before, ADC_Submissions::get( $id ) );
		$this->assertSame( array(), $this->products( 'edible' ) );
		$this->assertSame( 0, $bumps );
	}

	/**
	 * Explicit transactions may leave the session's autocommit setting enabled.
	 *
	 * @return array Session modes.
	 */
	public static function outer_transactions(): array {
		return array( array( 0 ), array( 1 ) );
	}

	/**
	 * Approval must never commit or roll back unrelated caller work.
	 *
	 * @dataProvider outer_transactions
	 * @param int $autocommit Session mode.
	 */
	public function test_bug023_nested_approval_respects_caller_transaction( $autocommit ): void {
		global $wpdb;
		$version = (int) get_option( ADC_Strains::CACHE_VERSION_KEY, 1 );
		$wpdb->query( $wpdb->prepare( 'SET autocommit = %d', $autocommit ) );
		$wpdb->query( 'START TRANSACTION' );
		$id     = $this->queue( 'strain' );
		$failed = $this->fail_query(
			'UPDATE ' . ADC_DB::table( 'submissions' ),
			static fn() => ADC_Submissions::approve( $id )
		);
		$this->assertWPError( $failed );
		$this->assertSame( 'pending', ADC_Submissions::get( $id )['status'] );
		$this->assertSame( array(), $this->products( 'strain' ) );
		$this->assertIsInt( ADC_Submissions::approve( $id ) );
		$this->assertCount( 1, $this->products( 'strain' ) );
		$this->assertSame( $version, (int) get_option( ADC_Strains::CACHE_VERSION_KEY, 1 ) );
		$wpdb->query( 'ROLLBACK' );
		$this->assertNull( ADC_Submissions::get( $id ) );
		$this->assertSame( array(), $this->products( 'strain' ) );
	}
}
