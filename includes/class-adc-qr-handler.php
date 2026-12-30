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
					'data' => rawurlencode( sanitize_text_field( wp_unslash( $_GET['data'] ) ) ),
				)
			);
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( $redirect_url, 302 );
			exit;
		}

		$code = get_query_var( 'adc_code' );

		if ( '' === $code ) {
			// A bare QR route with no data or an explicitly empty code
			// cannot identify a product. Ignore ordinary page requests.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- QR query variable presence only.
			if ( ! get_query_var( 'adc_legacy_data' ) && ! isset( $_GET['adc_code'] ) ) {
				// A malformed path can miss the rewrite regex, and old printed
				// links can still reach WordPress after switching to plain URLs.
				global $wp;
				$path = trim( ADC_DB::get_setting( 'short_url_path', 'c' ), '/' );
				if ( ! is_404() || '' === $path || ! preg_match( '#^' . preg_quote( $path, '#' ) . '/([^/]+)/?$#D', $wp->request, $match ) ) {
					return;
				}
				$code = rawurldecode( $match[1] );
				if ( ! preg_match( '/^[A-Za-z0-9-]{1,50}$/D', $code ) ) {
					ADC_QR_Scan::failed( 'malformed' );
					return;
				}
			}
		}

		// A short code alone provides no product data for review.
		$product = ADC_QR_Scan::lookup( $code );
		if ( $product ) {
			$params = array(
				't'    => 'edible' === $product['type'] ? 'e' : 'm',
				'code' => $product['code'],
			);
		} else {
			$params = array(
				'error' => 'not_found',
				'code'  => is_string( $code ) && preg_match( '/^[a-zA-Z0-9-]{1,50}$/D', $code ) ? $code : '',
			);
		}
		// The same link can resolve differently after deactivation.
		nocache_headers();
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
	public static function valid_quantity( $value, $max ) {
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
	 * Process a legacy URL and return its data for the calculator.
	 *
	 * @param array|null $parsed Already verified browser payload, if available.
	 * @return array|null Legacy product if this request qualifies.
	 */
	public static function process_legacy_request( $parsed = null ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Measure only the raw byte count.
		if ( strlen( $_SERVER['QUERY_STRING'] ?? '' ) > 65536 || ! self::has_legacy_params() ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- legacy QR redirect; sanitization in parse_legacy_url().
		$parsed = $parsed ?? self::parse_legacy_url( wp_unslash( $_GET ) );

		if ( null === $parsed ) {
			return null;
		}

		if ( ! ADC_DB::get_setting( 'auto_submit_unknown_qr', true ) || empty( $parsed['name'] )
			|| ( empty( $parsed['psilocybin'] ) && empty( $parsed['psilocin'] ) ) ) {
			return $parsed;
		}

		// The name check and quota must see the catalog that exists when
		// this scan acquires the lock, including any just-finished import.
		ADC_Submissions::create(
			array(
				'type'       => $parsed['type'],
				'source'     => 'qr_scan',
				'data'       => $parsed,
				'ip_address' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitize the bounded user agent below.
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( substr( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ), 0, 500 ) ) : '',
			),
			static function () use ( $parsed ) {
				global $wpdb;
				// Preserve the collection policy for known names, including a
				// different batch. A failed lookup must never authorize a write.
				$table = ADC_DB::table( 'edible' === $parsed['type'] ? 'edibles' : 'strains' );
				$known = $wpdb->query( $wpdb->prepare( "SELECT id FROM $table WHERE name = %s LIMIT 1 FOR UPDATE", $parsed['name'] ) );
				return 0 === $known && self::scan_rate_limit_passes();
			}
		);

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
		if ( null === $recent || $recent >= 5 ) {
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
		if ( ! get_option( 'permalink_structure' ) ) {
			return home_url( '/?adc_code=' . $short_code );
		}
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
	 * Get the URL of the calculator page.
	 *
	 * @param string $required_type Require a public, enabled panel for new links.
	 * @return string Empty if a required panel is unavailable.
	 */
	public static function get_calculator_page_url( $required_type = '' ) {
		// Try to find page with the calculator shortcode. Matches
		// [dosage_calculator] and [dosage_calculator_qr_maker] via the shared
		// prefix; excludes the maker page below so QR destinations resolve to
		// an actual calculator, not the generator.
		global $wpdb;
		$like_dosage = '%' . $wpdb->esc_like( '[dosage_calculator' ) . '%';
		$like_maker  = '%' . $wpdb->esc_like( '[dosage_calculator_qr_maker' ) . '%';
		$count       = $wpdb->query(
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

		$page_id = 1 === $count ? $wpdb->last_result[0]->ID : null;
		// The old redirect fallback remains available for existing codes.
		// A caller preparing a new link can insist on a real calculator.
		if ( '' !== $required_type ) {
			$page = $page_id ? get_post( $page_id ) : null;
			if ( ! $page || '' !== $page->post_password || ! preg_match( '/' . get_shortcode_regex( array( 'dosage_calculator' ) ) . '/s', $page->post_content, $match ) || ( '[' === $match[1] && ']' === $match[6] ) ) {
				return '';
			}
			$atts = shortcode_parse_atts( $match[3] );
			$key  = 'edible' === $required_type ? 'show_edibles' : 'show_mushrooms';
			if ( ! filter_var( $atts[ $key ] ?? ADC_DB::get_setting( $key, true ), FILTER_VALIDATE_BOOLEAN ) ) {
				return '';
			}
		}
		if ( $page_id ) {
			return (string) get_permalink( $page_id );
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
