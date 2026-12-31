<?php
/**
 * Serialize catalog writes and reject duplicate products across entry points.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;

/** Compare the product as stored, after unit conversion and sanitization. */
final class ADC_Catalog_Guard {

	/**
	 * Locks held by outer operations, keyed by site.
	 *
	 * @var array<string,bool>
	 */
	private static $held = array();

	/**
	 * The public calculator only loads active products, even for an admin.
	 *
	 * @param string $type Catalog model.
	 * @param string $code Default or short-link code.
	 * @return string Stored code, or an empty string if unavailable.
	 */
	public static function active_code( $type, $code ) {
		if ( ! is_string( $code ) || '' === $code ) {
			return '';
		}
		$product = 'edible' === $type ? ADC_Edibles::get_by_code( $code ) : ADC_Strains::get_by_code( $code );
		return 1 === (int) ( $product['is_active'] ?? 0 ) ? $product['short_code'] : '';
	}

	/**
	 * Administrators may read inactive products through the authenticated API.
	 *
	 * @param array|null $product Catalog record found by short code.
	 * @return bool
	 */
	public static function can_view( $product ) {
		return $product && ( 1 === (int) ( $product['is_active'] ?? 0 ) || current_user_can( 'manage_options' ) );
	}

	/**
	 * Hold one named lock across a read, validation and write or transaction.
	 * Sheets invokes the individual model writers inside this same guard.
	 *
	 * @param callable $write Operation to run while the current connection owns the lock.
	 * @param bool     $wait  Allow one second for a simultaneous queue write to finish.
	 * @return mixed The operation result or a WP_Error if the lock is unavailable.
	 */
	public static function with_lock( callable $write, bool $wait = false ) {
		global $wpdb;
		if ( ! defined( 'DB_NAME' ) ) {
			return new WP_Error( 'catalog_lock_failed', 'Could not identify the site for the catalog lock.' );
		}
		$key = 'adc_catalog_' . md5( DB_NAME . ':' . ADC_DB::table( 'strains' ) );
		if ( isset( self::$held[ $key ] ) ) {
			// A reconnect loses named locks. Never rely solely on the PHP flag.
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $key ) ) ) {
				return new WP_Error( 'catalog_lock_failed', 'The catalog lock was lost. Check the catalog before retrying.' );
			}
			return $write();
		}

		$read     = $wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d) AS acquired', $key, (int) $wait ) );
		$acquired = 1 === $read ? ( $wpdb->last_result[0]->acquired ?? null ) : null;
		if ( '1' !== (string) $acquired ) {
			if ( '0' === (string) $acquired ) {
				return new WP_Error( 'catalog_busy', 'Another catalog change is in progress. Please try again.', array( 'status' => 409 ) );
			}
			return new WP_Error( 'catalog_lock_failed', 'Could not lock the catalog. Please try again.' );
		}

		self::$held[ $key ] = true;
		try {
			return $write();
		} finally {
			unset( self::$held[ $key ] );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}

	/**
	 * Sanitize a plain product name without interpreting literal percent escapes.
	 *
	 * @param mixed $value Unslashed name.
	 * @return string
	 */
	public static function sanitize_product_name( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		// Protect every percent (including an existing %~) from URL stripping.
		$text = sanitize_text_field( str_replace( '%', '%~', (string) $value ) );
		return str_replace( '%~', '%', (string) preg_replace( '/\p{Cc}/u', '', $text ) );
	}

	/**
	 * Normalize spacing and case without changing the stored label.
	 *
	 * @param mixed $value Label supplied by a form or read from the database.
	 * @return string
	 */
	public static function label( $value ) {
		$text = trim( (string) preg_replace( '/[\p{Z}\s]+/u', ' ', self::sanitize_product_name( $value ) ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Build a stable identity independent of short code, visibility and metadata.
	 *
	 * @param string $type     Catalog model.
	 * @param array  $row      Product data, in stored units.
	 * @param bool   $classify Compare the administrative category or product type.
	 * @return array
	 */
	public static function identity( $type, $row, $classify = true ) {
		$name = self::label( $row['name'] ?? '' );
		if ( 'strain' === $type ) {
			// Older labels omit the unit from the final parenthesized quantity.
			$name = preg_replace( '/ \((\d+(?:,\d{3})*) mcg\)$/D', ' ($1)', $name );
		}
		$identity = array(
			'name'         => $name,
			'batch_number' => self::label( $row['batch_number'] ?? '' ),
		);
		if ( 'edible' === $type ) {
			$identity['brand']              = self::label( $row['brand'] ?? '' );
			$identity['pieces_per_package'] = (int) ( $row['pieces_per_package'] ?? 1 );
			if ( $classify ) {
				$identity['product_type'] = sanitize_title( $row['product_type'] ?? 'other' );
			}
		} elseif ( $classify ) {
			$identity['category'] = sanitize_key( $row['category'] ?? 'uncategorized' );
		}
		foreach ( ADC_Constants::COMPOUNDS as $field ) {
			$identity[ $field ] = (int) ( $row[ $field ] ?? 0 );
		}

		$extra = $row['extra_compounds'] ?? array();
		if ( is_scalar( $extra ) ) {
			// wpdb sends scalars to the text column as strings. Compare the
			// same JSON value before and after that conversion.
			$extra   = (string) $extra;
			$decoded = json_decode( $extra, true );
			if ( JSON_ERROR_NONE === json_last_error() || '' === $extra ) {
				$extra = $decoded ?? array();
			}
		}
		if ( is_array( $extra ) ) {
			ksort( $extra );
		}
		$identity['extra_compounds'] = $extra;
		return $identity;
	}

	/**
	 * Compare pending products just like a visitor's catalog lookup.
	 *
	 * @param string $type Product type from the submission row.
	 * @param array  $data Normalized product in stored units.
	 * @return array
	 */
	public static function submission_identity( $type, $data ) {
		return self::identity( $type, $data, false );
	}

	/**
	 * Report the oldest matching code. Never expose a hidden code to a visitor.
	 *
	 * @param string $code  First usable short code, or empty for a hidden match.
	 * @param int    $count Number of matches visible to the caller.
	 * @return WP_Error
	 */
	private static function duplicate( $code, $count ) {
		$data    = array( 'status' => 409 );
		$message = 'This product cannot be submitted. Check its details or contact the catalog administrator.';
		if ( '' !== $code ) {
			$data['short_code'] = $code;
			$message            = sprintf( 'This product is already in the catalog. Use short code %s.', $code );
			if ( $count > 1 ) {
				$message .= sprintf( ' This is the oldest of %d matching records.', $count );
			}
		}
		return new WP_Error( 'duplicate_product', $message, $data );
	}

	/**
	 * Check comparable products including inactive rows and uncommitted writes.
	 * Locking reads also see current rows inside an outer repeatable-read transaction.
	 *
	 * @param string   $type       Catalog model.
	 * @param array    $data       Product in stored units.
	 * @param int|null $exclude_id Existing product being edited.
	 * @param bool     $visitor     Check a visitor's submission before queueing.
	 * @return true|WP_Error
	 */
	public static function check( $type, $data, $exclude_id = null, $visitor = false ) {
		// MySQL without strict mode silently clips an oversized INT UNSIGNED.
		// That would let a distinct input become a duplicate after comparison.
		$fields = ADC_Constants::COMPOUNDS;
		if ( 'edible' === $type ) {
			$fields[] = 'pieces_per_package';
			$fields[] = 'total_mg';
		}
		foreach ( $fields as $key ) {
			if ( ( $data[ $key ] ?? 0 ) > 4294967295 ) {
				return new WP_Error( 'validation_error', 'This quantity exceeds the catalog storage limit.' );
			}
		}

		// Visitors cannot choose an admin classification. Approval also rechecks
		// a queued product before adding its category or filling model defaults.
		$field    = 'edible' === $type ? 'product_type' : 'category';
		$classify = ! $visitor && is_string( $data[ $field ] ?? null );
		$identity = self::identity( $type, $data, $classify );
		$products = ADC_DB::product_candidates( $type, $identity );
		if ( is_wp_error( $products ) ) {
			return $products;
		}

		$matches = array();
		$hidden  = false;
		foreach ( $products as $product ) {
			$saved = self::identity( $type, (array) $product, $classify );
			if ( $identity !== $saved ) {
				continue;
			}
			if ( (int) $product->id === (int) $exclude_id ) {
				// An unchanged legacy row can still be saved or deactivated. Check
				// for a collision before making a hidden copy visible again.
				if ( 1 === (int) $product->is_active || empty( $data['is_active'] ) ) {
					return true;
				}
				continue;
			}
			if ( $visitor && 1 !== (int) $product->is_active ) {
				$hidden = true;
				continue;
			}
			$matches[] = $product->short_code;
		}
		if ( $visitor && $matches ) {
			// Keep unambiguous identifiers available to API clients, never in visitor messages.
			$details = array( 'status' => 409 );
			if ( 'edible' === $type ) {
				// An untyped link for a shared legacy code would open the strain.
				global $wpdb;
				$strain = self::active_code( 'strain', $matches[0] );
				if ( $wpdb->last_error ) {
					return self::duplicate( '', 0 );
				}
				if ( '' === $strain ) {
					$details['short_code'] = $matches[0];
				}
				$message = 'This product is already in the catalog. Search for it by name or brand under Edibles.';
			} else {
				$details['short_code'] = $matches[0];
				$message               = 'This product is already in the catalog. Search for it by name under Mushroom Strain.';
			}
			return new WP_Error( 'duplicate_product', $message, $details );
		}
		return $matches || $hidden ? self::duplicate( $matches[0] ?? '', count( $matches ) ) : true;
	}

	/**
	 * A staged bulk import must also compare rows that have not yet been written.
	 *
	 * @param string $type Catalog model.
	 * @param array  $data Validated and prepared product.
	 * @param array  $seen First code for each product in this file.
	 * @return true|WP_Error
	 */
	public static function reserve( $type, $data, &$seen ) {
		$key = wp_json_encode( self::identity( $type, $data ) );
		if ( false === $key ) {
			return new WP_Error( 'invalid_product', 'Could not compare this product.' );
		}
		if ( isset( $seen[ $key ] ) ) {
			return new WP_Error( 'duplicate_product', sprintf( 'This product already appears in this file under short code %s.', $seen[ $key ] ) );
		}
		$seen[ $key ] = $data['short_code'];
		return true;
	}
}
