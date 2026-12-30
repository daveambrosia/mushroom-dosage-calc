<?php
/**
 * Exact product conversions and catalog registration for trusted PHP callers.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;

/** Callers must authorize the operation and bind approval to the input data. */
final class ADC_Product_Service {

	/**
	 * Check a nonnegative decimal without passing through a float.
	 *
	 * @param mixed $value Scalar input.
	 * @return bool
	 */
	private static function decimal( $value ) {
		return ( is_int( $value ) || is_string( $value ) ) && strlen( (string) $value ) <= 128
			&& preg_match( '/^[0-9]+(?:\.[0-9]+)?$/D', (string) $value );
	}

	/**
	 * Normalize a BCMath decimal string.
	 *
	 * @param string $value Number with fractional places.
	 * @return string
	 */
	private static function normalize( $value ) {
		return rtrim( rtrim( $value, '0' ), '.' );
	}

	/**
	 * Whole catalog inputs need only integer arithmetic, including without BCMath.
	 *
	 * @param array $row Stored compounds, per gram or per piece.
	 * @return int|float
	 */
	public static function stored_equivalent( $row ) {
		return ( (int) $row['psilocybin'] * 10 + (int) $row['psilocin'] * 14 ) / 10;
	}

	/**
	 * Compute psilocybin plus 1.4 times psilocin on one common basis.
	 *
	 * @param int|string|null $psilocybin First reading.
	 * @param int|string|null $psilocin   Second reading.
	 * @return string|WP_Error Plain decimal.
	 */
	public static function equivalent( $psilocybin, $psilocin ) {
		$first  = null === $psilocybin || '' === $psilocybin;
		$second = null === $psilocin || '' === $psilocin;
		if ( $first && $second ) {
			return new WP_Error( 'missing_readings', 'Supply at least one primary reading.' );
		}
		$psilocybin = $first ? 0 : $psilocybin;
		$psilocin   = $second ? 0 : $psilocin;
		if ( ! self::decimal( $psilocybin ) || ! self::decimal( $psilocin ) ) {
			return new WP_Error( 'invalid_reading', 'Enter nonnegative decimal readings.' );
		}
		if ( ! function_exists( 'bcadd' ) || ! function_exists( 'bcmul' ) ) {
			return new WP_Error( 'decimal_unavailable', 'Exact decimal calculations require BCMath.' );
		}
		$scale = max( strlen( (string) $psilocybin ), strlen( (string) $psilocin ) ) + 1;
		return self::normalize( bcadd( (string) $psilocybin, bcmul( (string) $psilocin, '1.4', $scale ), $scale ) );
	}

	/**
	 * Scale a measured amount by a target, dividing only at the end.
	 *
	 * @param int|string $reading    Measured amount.
	 * @param int|string $target     Target equivalent.
	 * @param int|string $equivalent Equivalent on the reading's basis.
	 * @return string|WP_Error Plain decimal with up to 24 fractional places.
	 */
	public static function estimate( $reading, $target, $equivalent ) {
		if ( ! self::decimal( $reading ) || ! self::decimal( $target ) || ! self::decimal( $equivalent ) || '' === trim( (string) $equivalent, '0.' ) ) {
			return new WP_Error( 'invalid_estimate', 'Use nonnegative amounts and a positive equivalent.' );
		}
		if ( ! function_exists( 'bcmul' ) || ! function_exists( 'bcdiv' ) ) {
			return new WP_Error( 'decimal_unavailable', 'Exact decimal calculations require BCMath.' );
		}
		$scale   = strlen( (string) $reading ) + strlen( (string) $target );
		$product = bcmul( (string) $reading, (string) $target, $scale );
		return self::normalize( bcdiv( $product, (string) $equivalent, 24 ) );
	}

	/**
	 * Accept only public fields in model units. Validate before model sanitization.
	 *
	 * @param string $type Catalog type.
	 * @param array  $data Proposed public fields.
	 * @return true|WP_Error
	 */
	private static function validate( $type, $data ) {
		$error = new WP_Error( 'invalid_product', 'Check the product fields and whole compound amounts.' );
		if ( ! in_array( $type, array( 'strain', 'edible' ), true ) || ! is_array( $data ) || empty( $data['name'] ) ) {
			return $error;
		}
		$labels  = array(
			'name'         => 255,
			'batch_number' => 100,
		);
		$amounts = ADC_Constants::COMPOUNDS;
		if ( 'edible' === $type ) {
			$labels['brand']        = 255;
			$labels['product_type'] = 50;
			$amounts[]              = 'pieces_per_package';
			if ( empty( $data['pieces_per_package'] ) ) {
				return $error;
			}
		} else {
			$labels['category'] = 100;
		}
		if ( array_diff_key( $data, $labels, array_flip( $amounts ) ) ) {
			return $error;
		}
		foreach ( array_intersect_key( $data, $labels ) as $field => $value ) {
			if ( ! is_string( $value ) || mb_strlen( $value ) > $labels[ $field ] || preg_match( '~https?://~i', $value ) ) {
				return $error;
			}
			if ( 'category' === $field || 'product_type' === $field ) {
				if ( ! preg_match( '/^[a-z0-9_-]+$/D', $value ) ) {
					return $error;
				}
			} else {
				$clean = 'name' === $field ? ADC_Catalog_Guard::sanitize_product_name( $value ) : sanitize_text_field( $value );
				if ( trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $value ) ) !== $clean ) {
					return $error;
				}
			}
		}
		foreach ( array_intersect_key( $data, array_flip( $amounts ) ) as $value ) {
			if ( ! self::decimal( $value ) || (string) (int) $value !== (string) $value || $value > 4294967295 ) {
				return $error;
			}
		}
		if ( '' === ADC_Catalog_Guard::label( $data['name'] ) || ( empty( $data['psilocybin'] ) && empty( $data['psilocin'] ) ) ) {
			return $error;
		}
		return true;
	}

	/**
	 * Reject malformed and off-site destinations without an HTTP request.
	 *
	 * @param string $url Proposed destination.
	 * @return bool
	 */
	private static function local_url( $url ) {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		return ! empty( $parts['host'] ) && $parts['host'] === $home['host']
			&& in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true )
			&& ( $parts['port'] ?? null ) === ( $home['port'] ?? null )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['fragment'] );
	}

	/**
	 * Verify both the plain permalink fallback and the configured rewrite path.
	 *
	 * @param string $code Proposed or stored short code.
	 * @return string Empty when the route cannot identify this code.
	 */
	private static function short_destination( $code ) {
		$url = ADC_QR_Handler::get_short_url( $code );
		if ( ! self::local_url( $url ) ) {
			return '';
		}
		$home = trailingslashit( home_url() );
		if ( ! get_option( 'permalink_structure' ) ) {
			return $home . '?adc_code=' . $code === $url ? $url : '';
		}
		$path = ADC_DB::get_setting( 'short_url_path', 'c' );
		return is_string( $path ) && preg_match( '/^[a-zA-Z0-9_-]+$/D', $path ) && $home . $path . '/' . $code === $url ? $url : '';
	}

	/**
	 * Plan a create or reuse without changing the catalog or opening a link.
	 *
	 * @param string $type Strain or edible.
	 * @param array  $data Public model fields in whole mcg per gram or per piece.
	 * @param string $code Optional existing code to verify, never to assign.
	 * @return array{action:string,code:string,url:string}|WP_Error
	 */
	public static function preflight( $type, $data, $code = '' ) {
		$valid = self::validate( $type, $data );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( ! is_string( $code ) || ( '' !== $code && ! preg_match( '/^[a-zA-Z0-9-]{1,20}$/D', $code ) ) ) {
			return new WP_Error( 'invalid_code', 'Check the existing short code.' );
		}
		$page   = ADC_QR_Handler::get_calculator_page_url( $type );
		$params = array();
		wp_parse_str( (string) wp_parse_url( $page, PHP_URL_QUERY ), $params );
		$conflicts = array( 'd', 'data', 'type', 't', 'tab', 'share', 'strain', 'code', 'error', 'adc_code', 'adc_preview' );
		if ( ! self::local_url( $page ) || array_intersect( $conflicts, array_keys( $params ) ) ) {
			return new WP_Error( 'calculator_unavailable', 'A public calculator page with the requested panel is required.' );
		}

		$identity = ADC_Catalog_Guard::identity( $type, $data );
		$rows     = ADC_DB::product_candidates( $type, $identity );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$active   = array();
		$inactive = false;
		foreach ( $rows as $row ) {
			if ( ADC_Catalog_Guard::identity( $type, (array) $row ) !== $identity ) {
				continue;
			}
			if ( 1 === (int) $row->is_active ) {
				$active[] = $row->short_code;
			} else {
				$inactive = true;
			}
		}
		if ( count( $active ) > 1 ) {
			return new WP_Error( 'ambiguous_product', 'Several active products match these details.' );
		}
		if ( ! $active && $inactive ) {
			return new WP_Error( 'inactive_product', 'Only inactive products match these details.' );
		}
		if ( '' !== $code && ( ! $active || 0 !== strcasecmp( $active[0], $code ) ) ) {
			return new WP_Error( 'product_mismatch', 'The existing code does not match an active product.' );
		}
		if ( ! $active ) {
			$model    = 'edible' === $type ? ADC_Edibles::class : ADC_Strains::class;
			$prepared = $model::prepare_for_save( $data );
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
			if ( '' === self::short_destination( $prepared['short_code'] ) ) {
				return new WP_Error( 'invalid_destination', 'Check the configured short URL path.' );
			}
			return array(
				'action' => 'create',
				'code'   => '',
				'url'    => '',
			);
		}
		$code = $active[0];
		if ( ! preg_match( '/^[a-zA-Z0-9-]{1,20}$/D', $code ) ) {
			return new WP_Error( 'invalid_code', 'The stored code cannot be linked.' );
		}
		$shared = ADC_DB::shared_active_code( $type, $code );
		if ( is_wp_error( $shared ) ) {
			return $shared;
		}
		$url = $shared
			? add_query_arg(
				array(
					'code' => $code,
					'type' => $type,
				),
				$page
			)
			: self::short_destination( $code );
		if ( '' === $url ) {
			return new WP_Error( 'invalid_destination', 'The public product link cannot be verified.' );
		}
		return array(
			'action' => 'reuse',
			'code'   => $code,
			'url'    => $url,
		);
	}

	/**
	 * Recheck the approved plan, create if necessary and verify after unlocking.
	 *
	 * @param string $type     Strain or edible.
	 * @param array  $data     Same public fields used for preflight.
	 * @param array  $expected Exact approved plan.
	 * @return array{action:string,code:string,url:string}|WP_Error
	 */
	public static function register( $type, $data, $expected ) {
		$result = ADC_Catalog_Guard::with_lock(
			static function () use ( $type, $data, $expected ) {
				$current = self::preflight( $type, $data );
				if ( is_wp_error( $current ) ) {
					return $current;
				}
				if ( $current !== $expected ) {
					return new WP_Error( 'catalog_changed', 'The catalog has changed. Review the product again.' );
				}
				if ( 'reuse' === $current['action'] ) {
					return $current;
				}
				return 'edible' === $type ? ADC_Edibles::create( $data ) : ADC_Strains::create( $data );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$failure = new WP_Error( 'product_unverified', 'The product may exist. Verify it before retrying.' );
		if ( is_array( $result ) ) {
			$code = $result['code'];
		} else {
			$row = 'edible' === $type ? ADC_Edibles::get( $result ) : ADC_Strains::get( $result );
			if ( empty( $row['short_code'] ) || 1 !== (int) $row['is_active'] ) {
				return $failure;
			}
			$code = $row['short_code'];
		}
		$verified = self::preflight( $type, $data, $code );
		if ( is_wp_error( $verified ) || $code !== $verified['code'] || ( is_array( $result ) && $result !== $verified ) ) {
			return $failure;
		}
		return $verified;
	}
}
