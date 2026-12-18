<?php
/**
 * Recognize calculator QR opens without collecting the request or the visitor.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;

/** Resolve printed codes and classify rejected maker links on the server. */
final class ADC_QR_Scan {

	/** Exclude requests that cannot be a public calculator visit. */
	private static function is_frontend_get(): bool {
		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
		return 'GET' === $method && ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! is_preview() && ! is_feed() && ! get_query_var( 'adc_preview' );
	}

	/**
	 * Count only front-end link opens. A diagnostic must not affect quotas,
	 * submissions, redirects or the visibility of an inactive product.
	 *
	 * @param string $reason Failure category.
	 * @param string $code   Short code if the link contained one.
	 */
	public static function failed( $reason, $code = '' ): void {
		if ( self::is_frontend_get() ) {
			ADC_QR_Failure_Log::record( $reason, $code );
		}
	}

	/**
	 * Count the final calculator render only. The intermediate 302 and
	 * ordinary catalog lookups must never increment the same counter.
	 *
	 * @param array $product Active selection resolved by calculator_request().
	 */
	public static function opened( array $product ): void {
		if ( ! self::is_frontend_get() || is_404() || is_customize_preview() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$purpose = sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_PURPOSE'] ?? '' ) ) . ' '
			. sanitize_text_field( wp_unslash( $_SERVER['HTTP_PURPOSE'] ?? '' ) ) . ' '
			. sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_MOZ'] ?? '' ) );
		if ( ! preg_match( '/\b(prefetch|prerender)\b/i', $purpose ) ) {
			ADC_Short_Code_Usage::record( $product['type'], $product['code'] );
		}
	}

	/** Identify typed links before the theme sends output, without a second database lookup. */
	public static function is_code_link(): bool {
		$params = self::query();
		return isset( $params['code'] ) && ( isset( $params['type'] ) || isset( $params['t'] ) )
			&& ! isset( $params['d'] ) && ! isset( $params['data'] );
	}

	/**
	 * Prefer active strains on short links. A typed calculator link must select
	 * exactly its own product type. Every failure looks identical to the visitor.
	 *
	 * @param mixed  $code      Untrusted code.
	 * @param string $requested Explicit catalog, if supplied.
	 * @return array|null Public type and exact stored code or null on a miss.
	 */
	public static function lookup( $code, $requested = '' ) {
		if ( ! is_string( $code ) || ! preg_match( '/^[A-Za-z0-9-]{1,50}$/D', $code ) ) {
			self::failed( 'malformed' );
			return null;
		}

		global $wpdb;
		$reason   = 'missing';
		$catalogs = array(
			'strain' => ADC_Strains::class,
			'edible' => ADC_Edibles::class,
		);
		foreach ( $catalogs as $type => $model ) {
			$row = $model::get_by_code( $code );
			if ( $wpdb->last_error ) {
				// A lookup outage is not evidence of a broken printed code.
				return null;
			}
			if ( ! $row ) {
				continue;
			}
			if ( $requested && $type !== $requested ) {
				if ( 1 === (int) $row['is_active'] && 'missing' === $reason ) {
					$reason = 'wrong_type';
				}
				continue;
			}
			if ( 1 === (int) $row['is_active'] ) {
				return array(
					'type' => $type,
					'code' => $row['short_code'],
				);
			}
			$reason = 'inactive';
		}
		self::failed( $reason, $code );
		return null;
	}

	/**
	 * Read query values once like URLSearchParams.get(). PHP normally keeps the
	 * last duplicate and WordPress can remove the reserved error parameter.
	 *
	 * @return array First values only, used for this request and never persisted.
	 */
	private static function query(): array {
		$params = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decode individual QR fields before validating their original syntax.
		$query = wp_unslash( $_SERVER['QUERY_STRING'] ?? '' );
		foreach ( explode( '&', $query ) as $part ) {
			$pair = explode( '=', $part, 2 );
			$key  = urldecode( $pair[0] );
			if ( ! isset( $params[ $key ] ) ) {
				$params[ $key ] = urldecode( $pair[1] ?? '' );
			}
		}
		// Older admin-generated plain links used a second ? after the page ID.
		if ( ! isset( $params['code'] ) && preg_match( '/^\d+\?code=(.*)$/D', $params['page_id'] ?? '', $match ) ) {
			$params['code'] = $match[1];
		}
		return $params;
	}

	/**
	 * Inspect just the payload selected by parseUrlParams() in adc-modals.js.
	 * The shortcode only calls this once per rendered calculator page.
	 *
	 * @return array Pair of optional catalog selection and verified legacy
	 *               payload. An invalid selection has an empty public code.
	 */
	public static function calculator_request(): array {
		$params = self::query();
		if ( isset( $params['code'] ) && 'not_found' === ( $params['error'] ?? '' ) ) {
			// The redirect already counted the miss, including on a reload.
			return array( null, null );
		}
		if ( isset( $params['d'] ) ) {
			if ( ! self::valid_compact( $params['d'] ) ) {
				self::failed( 'invalid_compact' );
			}
			return array( null, null );
		}
		$kind = '' !== ( $params['type'] ?? '' ) ? $params['type'] : ( $params['t'] ?? '' );
		if ( isset( $params['data'] ) ) {
			$params = array( 'data' => $params['data'] );
		} elseif ( isset( $params['code'] ) && '' !== $kind ) {
			// 'trains' was printed by an older generator which removed the
			// first s in "strains" instead of the plural suffix.
			$types = array(
				'm'      => 'strain',
				'strain' => 'strain',
				'trains' => 'strain',
				'e'      => 'edible',
				'edible' => 'edible',
			);
			$type  = $types[ $kind ] ?? '';
			if ( ! $type ) {
				self::failed( 'malformed' );
			} else {
				$product = self::lookup( $params['code'], $type );
				if ( $product ) {
					return array( $product, null );
				}
			}
			$missing = array(
				'type' => $type,
				'code' => '',
			);
			return array( $missing, null );
		} elseif ( isset( $params['code'] ) ) {
			// Other integrations can use code without a QR product type.
			return array( null, null );
		} elseif ( 'edible' === $kind && ( isset( $params['total_mg'] ) || isset( $params['pieces'] )
			|| isset( $params['pieces_per_package'] ) || isset( $params['pname'] ) ) ) {
			$params['type']  = 'edible';
			$params['pname'] = '' !== ( $params['pname'] ?? '' ) ? $params['pname'] : ( $params['name'] ?? '' );
		} elseif ( ! isset( $params['strain'] ) || 'edible' === $kind ) {
			// URLSearchParams ignores bracketed keys. Count one malformed
			// marker only when there was no recognized scalar QR payload.
			foreach ( array_keys( $params ) as $key ) {
				if ( ! preg_match( '/^(d|data|strain|code)\[/', (string) $key, $match ) ) {
					continue;
				}
				if ( 'code' === $match[1] ) {
					if ( '' === $kind ) {
						continue;
					}
					self::failed( 'malformed' );
				} else {
					self::failed( 'd' === $match[1] ? 'invalid_compact' : 'invalid_legacy' );
				}
				break;
			}
			return array( null, null );
		}

		$product = ADC_QR_Handler::parse_legacy_url( $params );
		if ( ! $product || ( ! $product['psilocybin'] && ! $product['psilocin'] )
			|| ( 'strain' === $product['type'] && isset( $params['strain'] ) && '' === $params['strain'] )
			|| ( 'edible' === $product['type'] && '' === trim( $params['pname'] ) ) ) {
			self::failed( 'invalid_legacy' );
			return array( null, null );
		}
		// Never re-parse $_GET for collection. A duplicate query key may
		// otherwise queue a product that the browser rejected or never saw.
		return array( null, ADC_QR_Handler::process_legacy_request( $product ) );
	}

	/**
	 * Match the browser scanner's accepted quantities, token duplication and
	 * required fields. Shared fixtures cover both implementations. No new
	 * endpoint or client request is needed, and no payload enters the log.
	 *
	 * @param string $payload Decoded compact QR query value.
	 */
	private static function valid_compact( $payload ): bool {
		$compounds = array( 'pb', 'pc', 'npc', 'b', 'nb', 'a' );
		$keys      = array_merge( $compounds, array( 't', 'n', 'tm', 'pp', 'br', 'bn', 'lb' ) );
		$fields    = array();
		foreach ( explode( '~', $payload ) as $token ) {
			$pair = explode( '_', $token, 2 );
			$key  = $pair[0];
			if ( ! isset( $pair[1] ) || ! in_array( $key, $keys, true ) ) {
				continue;
			}
			if ( isset( $fields[ $key ] ) ) {
				return false;
			}
			$fields[ $key ] = $pair[1];
		}

		$type = $fields['t'] ?? '';
		if ( 'e' === $type ) {
			if ( '' === ( $fields['n'] ?? '' ) || ! ADC_QR_Handler::valid_quantity( $fields['pp'] ?? '', 500 ) || (int) $fields['pp'] < 1 ) {
				return false;
			}
		} elseif ( 's' !== $type ) {
			return false;
		}
		foreach ( $compounds as $field ) {
			if ( ! ADC_QR_Handler::valid_quantity( $fields[ $field ] ?? 0, 'e' === $type ? 500000 : 50000 ) ) {
				return false;
			}
		}
		return (int) ( $fields['pb'] ?? 0 ) > 0 || (int) ( $fields['pc'] ?? 0 ) > 0;
	}
}
