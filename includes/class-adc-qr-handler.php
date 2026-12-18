<?php
/**
 * QR Code URL Handler - Version 2.0
 *
 * Handles short URL redirects and legacy URL parsing
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_QR_Handler class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_QR_Handler {

	/**
	 * Handle redirect for short URLs
	 */
	public static function handle_redirect() {
		// Handle legacy ?data= URLs on the short URL path (e.g. /c/?data=name:X,psilocybin:Y)
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only QR redirect.
		if ( get_query_var( 'adc_legacy_data' ) && isset( $_GET['data'] ) ) {
			$redirect_url = self::get_calculator_url(
				array(
					'data' => sanitize_text_field( wp_unslash( $_GET['data'] ) ),
				)
			);
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( $redirect_url, 302 );
			exit;
		}

		$code = get_query_var( 'adc_code' );

		if ( '' === $code ) {
			return;
		}

		// A short code alone provides no product data for review.
		$params = array( 'error' => 'not_found' );
		if ( ! is_string( $code ) || ! preg_match( '/^[a-zA-Z0-9-]+$/D', $code ) ) {
			// Direct query arguments can bypass the rewrite rule. Keep the miss marker only.
			$code = '';
		} elseif ( ADC_Strains::get_by_code( $code ) ) {
			$params = array( 't' => 'm' );
		} elseif ( ADC_Edibles::get_by_code( $code ) ) {
			$params = array( 't' => 'e' );
		}
		$params['code'] = $code;
		wp_safe_redirect( self::get_calculator_url( $params ), 302 );
		exit;
	}

	/**
	 * Parse legacy URL format.
	 *
	 * Supports both:
	 * - ?data=name:X,psilocybin:Y,psilocin:Z,...
	 * - ?strain=X&psilocybin=Y&psilocin=Z&...
	 *
	 * @param string|array $url_or_params URL string or array of query parameters.
	 * @return array|null Parsed compound data, or null for invalid quantities.
	 */
	public static function parse_legacy_url( $url_or_params ) {
		$params = array();

		if ( is_string( $url_or_params ) ) {
			parse_str( wp_parse_url( $url_or_params, PHP_URL_QUERY ), $params );
		} else {
			$params = $url_or_params;
		}

		$result = array(
			't'             => 'm',
			// Only the edible branch overrides 'type'; without this default,
			// every legacy strain scan read an undefined key downstream
			// (three PHP 8 warnings per scan, null type on submissions).
			'type'          => 'strain',
			'name'          => '',
			'psilocybin'    => 0,
			'psilocin'      => 0,
			'norpsilocin'   => 0,
			'baeocystin'    => 0,
			'norbaeocystin' => 0,
			'aeruginascin'  => 0,
			'batch_number'  => '',
		);

		// Parse original quantities before sanitizing text. absint() would
		// truncate decimals and turn negative values into positive records.
		if ( isset( $params['data'] ) ) {
			if ( ! is_string( $params['data'] ) ) {
				return null;
			}
			$pairs  = explode( ',', $params['data'] );
			$params = array();
			foreach ( $pairs as $pair ) {
				$parts = explode( ':', $pair, 2 );
				if ( count( $parts ) === 2 ) {
					$key = strtolower( trim( $parts[0] ) );
					if ( 'name' === $key || in_array( $key, ADC_Constants::COMPOUNDS, true ) ) {
						if ( isset( $params[ $key ] ) ) {
							return null;
						}
						$params[ $key ] = trim( $parts[1] );
					}
				}
			}
		}

		// Check for edible type.
		// Edible product name is read from 'pname' first; fall back to 'name'
		// for back-compat with any pre-2.26.0 codes still in circulation.
		// 'name' alone collides with WP's post-slug query var and 404s.
		if ( ! empty( $params['type'] ) && 'edible' === $params['type'] ) {
			$result['type']         = 'edible';
			$result['name']         = sanitize_text_field( $params['pname'] ?? $params['name'] ?? '' );
			$result['brand']        = sanitize_text_field( $params['brand'] ?? '' );
			$result['product_type'] = sanitize_key( $params['product_type'] ?? 'other' );
			$pieces                 = $params['pieces'] ?? $params['pieces_per_package'] ?? '';
			$total                  = $params['total_mg'] ?? '';
			if ( isset( $params['pieces'], $params['pieces_per_package'] ) &&
				( ! self::valid_quantity( $params['pieces_per_package'], 500 ) || (int) $params['pieces_per_package'] !== (int) $pieces ) ) {
				return null;
			}
			if ( ! self::valid_quantity( $pieces, 500 ) || (int) $pieces < 1 ||
				! is_numeric( $total ) || ! preg_match( '/^[0-9]+(?:\.[0-9]{1,3}0*)?$/D', (string) $total ) ) {
				return null;
			}
			// Decimal milligrams can represent whole micrograms. Convert the
			// package first, then apply the existing per-piece rounding once.
			$per_piece = round( round( (float) $total * 1000 ) / (int) $pieces );
			if ( $per_piece < 1 || $per_piece > 500000 ) {
				return null;
			}
			$result['pieces_per_package'] = (int) $pieces;
			$result['total_mg']           = $total + 0;
			$result['batch_number']       = sanitize_text_field( $params['batch'] ?? '' );
			$result['psilocybin']         = (int) $per_piece;
			return $result;
		}

		$result['name'] = sanitize_text_field( $params['strain'] ?? $params['name'] ?? '' );
		foreach ( ADC_Constants::COMPOUNDS as $key ) {
			$value = $params[ $key ] ?? 0;
			if ( ! self::valid_quantity( $value, 50000 ) ) {
				return null;
			}
			$result[ $key ] = (int) $value;
		}
		$result['batch_number'] = sanitize_text_field( $params['batch'] ?? '' );

		return $result;
	}

	/**
	 * Check a whole microgram amount or piece count against the scanner range.
	 *
	 * @param mixed $value Raw URL value.
	 * @param int   $max   Existing inclusive upper limit.
	 * @return bool
	 */
	private static function valid_quantity( $value, $max ) {
		return is_numeric( $value ) && preg_match( '/^[0-9]+(?:\.0+)?$/D', (string) $value ) && $value <= $max;
	}

	/**
	 * Check if current request has legacy URL params
	 */
	public static function has_legacy_params() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only checks of QR query parameters.
		$legacy = isset( $_GET['data'] ) || isset( $_GET['strain'] ) || ( isset( $_GET['type'] ) && 'edible' === $_GET['type'] );
		if ( ! $legacy || isset( $_GET['d'] ) ) {
			return false;
		}
		if ( isset( $_GET['code'] ) ) {
			// WP::parse_request unsets the reserved error variable when a permalink
			// matches. Check the original URL too, before charging a scan or queuing it.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare only the parsed error value to a fixed string.
			wp_parse_str( wp_unslash( $_SERVER['QUERY_STRING'] ?? '' ), $query );
			if ( ( isset( $_GET['error'] ) && 'not_found' === $_GET['error'] ) || 'not_found' === ( $query['error'] ?? '' ) ) {
				return false;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return true;
	}

	/**
	 * Process legacy URL and return data for calculator
	 */
	public static function process_legacy_request() {
		if ( ! self::has_legacy_params() ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- legacy QR redirect; sanitization in parse_legacy_url().
		$parsed = self::parse_legacy_url( wp_unslash( $_GET ) );

		if ( null === $parsed ) {
			return null;
		}

		// Auto-submit to review queue if enabled.
		if ( ADC_DB::get_setting( 'auto_submit_unknown_qr', true ) ) {
			// Check if this exact data already exists
			$existing = null;

			if ( ! empty( $parsed['name'] ) ) {
				if ( 'edible' === $parsed['type'] ) {
					// Check edibles by name
					global $wpdb;
					$table    = ADC_DB::table( 'edibles' );
					$existing = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT id FROM $table WHERE name = %s",
							$parsed['name']
						)
					);
				} else {
					// Check strains by name
					global $wpdb;
					$table    = ADC_DB::table( 'strains' );
					$existing = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT id FROM $table WHERE name = %s",
							$parsed['name']
						)
					);
				}
			}

			// Only submit if not already in database — and rate-limit only at
			// the point a row would actually be written. Consulting the limiter
			// on every scan (including scans of KNOWN products) burned the
			// budget on legitimate traffic; and it must use its own counter,
			// not the REST submit endpoint's, or members scanning codes behind
			// the church's shared IP would 429 each other's submissions.
			if ( ! $existing && ! empty( $parsed['name'] ) && ( $parsed['psilocybin'] > 0 || $parsed['psilocin'] > 0 || ( 'edible' === $parsed['type'] && $parsed['total_mg'] > 0 ) ) && self::scan_rate_limit_passes() ) {
				ADC_Submissions::create(
					array(
						'type'       => $parsed['type'],
						'source'     => 'qr_scan',
						'data'       => $parsed,
						'ip_address' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
						// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- user agent sanitized via sanitize_text_field() after substr().
						'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( substr( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ), 0, 500 ) ) : '',
					)
				);
			}
		}

		return $parsed;
	}

	/**
	 * Rate-limit auto-submissions created by legacy QR scans.
	 *
	 * Uses a DEDICATED burst transient (not the REST submit endpoint's), so a
	 * flurry of scans behind one shared IP — a venue's NAT — cannot exhaust
	 * members' /adc/v1/submit budget. Each hourly limit excludes only the
	 * other known source. Unknown historical rows count against both. Only
	 * called when a submission is actually about to be written, so the burst
	 * counter never advances on scans of already-known products.
	 *
	 * @since 2.26.1
	 * @return bool True when the scan may create a submission.
	 */
	private static function scan_rate_limit_passes() {
		$ip            = ADC_REST_API::get_client_ip();
		$transient_key = 'adc_qr_scan_rl_' . md5( $ip );
		$attempts      = (int) get_transient( $transient_key );

		// Burst limit: 10 auto-submissions per 15 minutes per IP.
		if ( $attempts >= 10 ) {
			return false;
		}

		global $wpdb;
		$table  = ADC_DB::table( 'submissions' );
		$recent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table WHERE ip_address = %s AND (source IS NULL OR source <> 'user_submit') AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)",
				$ip
			)
		);
		if ( $recent >= 5 ) {
			return false;
		}

		set_transient( $transient_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Generate short URL for an item.
	 *
	 * @param string $short_code Item short code.
	 * @return string Full short URL.
	 */
	public static function get_short_url( $short_code ) {
		$path = ADC_DB::get_setting( 'short_url_path', 'c' );
		return home_url( '/' . $path . '/' . $short_code );
	}

	/**
	 * Generate legacy URL for an item (for external producers).
	 *
	 * @param array  $data Compound/product data array.
	 * @param string $type Item type ('strain' or 'edible').
	 * @return string Full legacy URL with query parameters.
	 */
	public static function get_legacy_url( $data, $type = 'strain' ) {
		$calculator_url = self::get_calculator_page_url();

		if ( 'edible' === $type ) {
			$params = array(
				't'        => 'e',
				'name'     => $data['name'] ?? '',
				'total_mg' => $data['total_mg'] ?? 0,
				'pieces'   => $data['pieces_per_package'] ?? 1,
			);
			if ( ! empty( $data['brand'] ) ) {
				$params['brand'] = $data['brand'];
			}
			if ( ! empty( $data['batch_number'] ) ) {
				$params['batch'] = $data['batch_number'];
			}
		} else {
			// Use compact data format for strains
			$parts   = array();
			$parts[] = 'name:' . ( $data['name'] ?? 'Unknown' );
			if ( ! empty( $data['psilocybin'] ) ) {
				$parts[] = 'psilocybin:' . $data['psilocybin'];
			}
			if ( ! empty( $data['psilocin'] ) ) {
				$parts[] = 'psilocin:' . $data['psilocin'];
			}
			if ( ! empty( $data['norpsilocin'] ) ) {
				$parts[] = 'norpsilocin:' . $data['norpsilocin'];
			}
			if ( ! empty( $data['baeocystin'] ) ) {
				$parts[] = 'baeocystin:' . $data['baeocystin'];
			}
			if ( ! empty( $data['norbaeocystin'] ) ) {
				$parts[] = 'norbaeocystin:' . $data['norbaeocystin'];
			}
			if ( ! empty( $data['aeruginascin'] ) ) {
				$parts[] = 'aeruginascin:' . $data['aeruginascin'];
			}

			$params = array( 'data' => implode( ',', $parts ) );
		}

		return add_query_arg( $params, $calculator_url );
	}

	/**
	 * Get the URL of the calculator page
	 */
	public static function get_calculator_page_url() {
		// Try to find page with the calculator shortcode. Matches
		// [dosage_calculator] and [dosage_calculator_qr_maker] via the shared
		// prefix; excludes the maker page below so QR destinations resolve to
		// an actual calculator, not the generator.
		global $wpdb;
		$like_dosage = '%' . $wpdb->esc_like( '[dosage_calculator' ) . '%';
		$like_maker  = '%' . $wpdb->esc_like( '[dosage_calculator_qr_maker' ) . '%';
		$page_id     = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'page'
             AND post_status = 'publish'
             AND post_content LIKE %s
             AND post_content NOT LIKE %s
             LIMIT 1",
				$like_dosage,
				$like_maker
			)
		);

		if ( $page_id ) {
			return get_permalink( $page_id );
		}

		// Fall back to home URL
		return home_url( '/calculator/' );
	}

	/**
	 * Get calculator URL with params.
	 *
	 * @param array $params Query parameters to append.
	 * @return string Calculator URL with query string.
	 */
	private static function get_calculator_url( $params = array() ) {
		$base = self::get_calculator_page_url();
		return add_query_arg( $params, $base );
	}
}
