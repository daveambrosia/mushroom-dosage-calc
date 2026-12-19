<?php
/**
 * IMP-006. Redirect tests checked public output and submission side effects,
 * leaving the privacy and retention of failure diagnostics uncovered.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise the log with synthetic events only. */
class Test_ADC_QR_Failure_Log extends WP_UnitTestCase {

	private const OPTION = 'adc_qr_failure_log';

	/** Start with an empty log and no privileges. */
	public function set_up(): void {
		parent::set_up();
		delete_option( self::OPTION );
		wp_set_current_user( 0 );
	}

	/** Visitors can increment counters but only site administrators can read them. */
	public function test_imp006_private_grouping(): void {
		$start = time();
		ADC_QR_Failure_Log::record( 'missing', 'Test-1' );
		ADC_QR_Failure_Log::record( 'inactive', 'Test-1' );
		ADC_QR_Failure_Log::record( 'missing', 'test-1' );
		$this->assertSame( array(), ADC_QR_Failure_Log::entries() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array(), ADC_QR_Failure_Log::entries() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$rows = ADC_QR_Failure_Log::entries();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'missing', 'inactive' ), array_column( $rows, 'reason' ) );
		$this->assertSame( array( 'Test-1', 'Test-1' ), array_column( $rows, 'code' ) );
		$this->assertSame( array( 2, 1 ), array_column( $rows, 'count' ) );
		$this->assertGreaterThanOrEqual( $start, $rows[0]['last_seen'] );
		$this->assertLessThanOrEqual( time(), $rows[0]['last_seen'] );
		$this->assertSame( $rows, get_option( self::OPTION ) );
		$this->assertArrayNotHasKey( self::OPTION, wp_load_alloptions() );
	}

	/** Validate before any sanitization that might turn invalid input into a valid code. */
	public function test_imp006_no_raw_payloads(): void {
		ADC_QR_Failure_Log::record( 'unrecognized', 'Other' );
		ADC_QR_Failure_Log::record( 'invalid_legacy', 'Secret' );
		ADC_QR_Failure_Log::record( 'invalid_compact', 'Secret' );
		ADC_QR_Failure_Log::record( 'malformed', 'Secret' );
		foreach ( array( "Secret\n", 'https://example.org', 'a@example.org', '192.0.2.1', 'Full Name', array( 'Secret' ), str_repeat( 'a', 51 ) ) as $code ) {
			ADC_QR_Failure_Log::record( 'missing', $code );
		}
		ADC_QR_Failure_Log::record( 'wrong_type', '0' );
		$rows = get_option( self::OPTION );
		$this->assertSame( array( 'wrong_type', 'missing', 'malformed', 'invalid_compact', 'invalid_legacy' ), array_column( $rows, 'reason' ) );
		$this->assertSame( array( '0', '', '', '', '' ), array_column( $rows, 'code' ) );
		$this->assertSame( array( 1, 7, 1, 1, 1 ), array_column( $rows, 'count' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( array( 'reason', 'code', 'count', 'last_seen' ), array_keys( $row ) );
		}
	}

	/** A second request may have already cached the old value before a write finishes. */
	public function test_imp006_stale_object_cache_does_not_lose_counts(): void {
		ADC_QR_Failure_Log::record( 'missing', 'ABC' );
		$stale = get_option( self::OPTION );
		ADC_QR_Failure_Log::record( 'missing', 'ABC' );
		wp_cache_set( self::OPTION, $stale, 'options' );
		ADC_QR_Failure_Log::record( 'missing', 'ABC' );
		$this->assertSame( 3, get_option( self::OPTION )[0]['count'] );
	}

	/** Interleave a competing scan between reading the group and updating it. */
	public function test_imp006_concurrent_increment(): void {
		ADC_QR_Failure_Log::record( 'missing', 'ABC' );
		$interleaved = false;
		$compete     = static function ( $query ) use ( &$interleaved ) {
			if ( ! $interleaved && str_starts_with( $query, 'UPDATE ' ) && str_contains( $query, self::OPTION ) ) {
				$interleaved = true;
				ADC_QR_Failure_Log::record( 'missing', 'ABC' );
			}
			return $query;
		};
		add_filter( 'query', $compete );
		try {
			ADC_QR_Failure_Log::record( 'missing', 'ABC' );
		} finally {
			remove_filter( 'query', $compete );
		}
		$this->assertTrue( $interleaved );
		$this->assertSame( 3, get_option( self::OPTION )[0]['count'] );
	}

	/** Refresh an older group at capacity, then evict only the least recently seen. */
	public function test_imp006_capacity(): void {
		$rows = array();
		for ( $i = 0; $i < 500; ++$i ) {
			$rows[] = array(
				'reason'    => 'missing',
				'code'      => 'TEST-' . $i,
				'count'     => 1,
				'last_seen' => time() - 600 - $i,
			);
		}
		add_option( self::OPTION, $rows, '', false );
		ADC_QR_Failure_Log::record( 'missing', 'TEST-499' );
		ADC_QR_Failure_Log::record( 'missing', 'NEW' );
		$rows = get_option( self::OPTION );
		$this->assertCount( 500, $rows );
		$this->assertSame( 'NEW', $rows[0]['code'] );
		$this->assertSame( 'TEST-499', $rows[1]['code'] );
		$this->assertSame( 2, $rows[1]['count'] );
		$this->assertSame( 'TEST-497', $rows[499]['code'] );
	}

	/** Expired counters must also disappear on sites with no new failures. */
	public function test_imp006_retention(): void {
		ADC_QR_Failure_Log::record( 'missing', 'OLD' );
		$expired                 = get_option( self::OPTION );
		$expired[0]['last_seen'] = time() - 91 * DAY_IN_SECONDS;
		update_option( self::OPTION, $expired );
		ADC_QR_Failure_Log::record( 'missing', 'OLD' );
		$this->assertSame( 1, get_option( self::OPTION )[0]['count'] );
		update_option( self::OPTION, $expired );
		ADC_QR_Failure_Log::prune();
		$this->assertEmpty( get_option( self::OPTION ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( self::OPTION, $expired, false );
		$this->assertSame( array(), ADC_QR_Failure_Log::entries() );
		$this->assertEmpty( get_option( self::OPTION ) );
	}

	/** The cutoff itself expires. Recent counters survive the same prune. */
	public function test_security_retention_boundary(): void {
		$cutoff = time() - 90 * DAY_IN_SECONDS;
		$base   = array(
			'reason' => 'missing',
			'count'  => 1,
		);
		update_option(
			self::OPTION,
			array(
				array(
					'last_seen' => $cutoff,
					'code'      => 'OLD',
				) + $base,
				array(
					'last_seen' => $cutoff + 60,
					'code'      => 'NEW',
				) + $base,
			),
			false
		);
		ADC_QR_Failure_Log::prune();
		$this->assertSame( array( 'NEW' ), array_column( get_option( self::OPTION ), 'code' ) );
	}
}
