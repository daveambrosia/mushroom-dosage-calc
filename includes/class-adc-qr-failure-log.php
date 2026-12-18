<?php
/**
 * Site-local counters for failed QR scans.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;

/** Keep only bounded, administrator-readable failure diagnostics. */
final class ADC_QR_Failure_Log {

	private const OPTION = 'adc_qr_failure_log';

	/** Only lookup failures may include a short code. */
	private const REASONS = array(
		'inactive'        => true,
		'missing'         => true,
		'wrong_type'      => true,
		'malformed'       => false,
		'invalid_compact' => false,
		'invalid_legacy'  => false,
	);

	/**
	 * Count a failure without collecting any other request data.
	 *
	 * @param string $reason Internal failure category.
	 * @param mixed  $code   Original short code, before sanitization.
	 */
	public static function record( $reason, $code = '' ): void {
		if ( is_string( $reason ) && isset( self::REASONS[ $reason ] ) ) {
			self::refresh( $reason, self::safe_code( $reason, $code ) );
		}
	}

	/** Return the newest groups first, including failures in the same second. */
	public static function entries(): array {
		return current_user_can( 'manage_options' ) ? self::refresh() : array();
	}

	/** Expire old groups even if nobody visits the log. */
	public static function prune(): void {
		self::refresh();
	}

	/**
	 * Reject the whole input if any character falls outside the short code syntax.
	 *
	 * @param string $reason Allowed failure category.
	 * @param mixed  $code   Untrusted input.
	 */
	private static function safe_code( $reason, $code ): string {
		return self::REASONS[ $reason ] && is_string( $code ) && preg_match( '/\A[A-Za-z0-9-]{1,50}\z/', $code ) ? $code : '';
	}

	/**
	 * Drop expired or invalid rows. Move a repeated group to the front while
	 * preserving its original spelling. A blank reason means prune only.
	 *
	 * @param array  $stored Previously stored groups, newest first.
	 * @param string $reason Failure category.
	 * @param string $code   Validated code or empty string.
	 */
	private static function groups( $stored, $reason, $code ): array {
		$now    = time();
		$cutoff = $now - 90 * DAY_IN_SECONDS;
		$fields = array_flip( array( 'reason', 'code', 'count', 'last_seen' ) );
		$rows   = array();
		$count  = 1;
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['reason'] ?? null ) || ! isset( self::REASONS[ $row['reason'] ] )
				|| ! is_int( $row['last_seen'] ?? null ) || $row['last_seen'] <= $cutoff
				|| ! is_int( $row['count'] ?? null ) || $row['count'] < 1
				|| ! isset( $row['code'] ) || self::safe_code( $row['reason'], $row['code'] ) !== $row['code'] ) {
				continue;
			}
			if ( $reason === $row['reason'] && 0 === strcasecmp( $code, $row['code'] ) ) {
				$count += $row['count'];
				$code   = $row['code'];
				continue;
			}
			$rows[] = array_intersect_key( $row, $fields );
		}
		if ( '' !== $reason ) {
			$last_seen = $now;
			array_unshift( $rows, compact( 'reason', 'code', 'count', 'last_seen' ) );
		}
		return array_slice( $rows, 0, 500 );
	}

	/**
	 * Compare and swap the serialized option against the actual site row.
	 * A concurrent write changes the snapshot, so retry from the fresh counts.
	 * Keep retries bounded so logging failures cannot block a redirect.
	 *
	 * @param string $reason Failure category or empty for maintenance.
	 * @param string $code   Validated code or empty string.
	 */
	private static function refresh( $reason = '', $code = '' ): array {
		global $wpdb;
		for ( $attempt = 0; $attempt < 8; ++$attempt ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", self::OPTION ) );
			if ( $wpdb->last_error ) {
				break;
			}
			$stored = null === $raw ? array() : maybe_unserialize( $raw );
			$rows   = self::groups( is_array( $stored ) ? $stored : array(), $reason, $code );
			if ( $rows === $stored ) {
				return $rows;
			}
			if ( null === $raw ) {
				$written = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
						self::OPTION,
						maybe_serialize( $rows )
					)
				);
			} else {
				$written = $wpdb->query(
					$wpdb->prepare(
						"UPDATE $wpdb->options SET option_value = %s, autoload = 'no' WHERE option_name = %s AND CAST(option_value AS BINARY) = %s",
						maybe_serialize( $rows ),
						self::OPTION,
						$raw
					)
				);
			}
			if ( false === $written ) {
				break;
			}
			if ( 1 === $written ) {
				wp_cache_delete( self::OPTION, 'options' );
				if ( null === $raw ) {
					wp_cache_delete( 'notoptions', 'options' );
				}
				return $rows;
			}
		}
		return array();
	}
}
