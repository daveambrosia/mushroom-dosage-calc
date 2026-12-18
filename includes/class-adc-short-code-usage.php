<?php
/**
 * Site-local totals for successful product link opens.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;

/** Keep counts separate from public catalog data, imports and the failure log. */
final class ADC_Short_Code_Usage {
	/**
	 * A printed code can outlive a catalog edit. Historical codes may also
	 * identify different products in the strain and edible catalogs.
	 *
	 * @param string $type Catalog type.
	 * @param string $code Canonical short code.
	 */
	private static function key( string $type, string $code ): string {
		return 'adc_code_opens_' . $type . '_' . strtolower( $code );
	}

	/**
	 * Increment an already resolved active code. Store only a number, never
	 * the visitor or the request. One upsert handles concurrent first opens.
	 *
	 * @param string $type Catalog type.
	 * @param string $code Canonical short code.
	 */
	public static function record( string $type, string $code ): void {
		if ( ! in_array( $type, array( 'strain', 'edible' ), true ) || ! preg_match( '/^[a-zA-Z0-9-]{1,50}$/D', $code ) ) {
			return;
		}

		global $wpdb;
		$key     = self::key( $type, $code );
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, '1', 'no')
				ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
				$key
			)
		);
		if ( $written ) {
			wp_cache_delete( $key, 'options' );
			if ( 1 === $written ) {
				wp_cache_delete( 'notoptions', 'options' );
			}
		}
	}

	/**
	 * Load only the displayed catalog codes, in one query, retaining their spelling.
	 *
	 * @param string   $type  Catalog type.
	 * @param string[] $codes Stored codes from the admin list.
	 * @return int[] Totals keyed by supplied code, including zeros.
	 */
	public static function counts( string $type, array $codes ): array {
		if ( ! $codes || ! current_user_can( 'manage_options' ) || ! in_array( $type, array( 'strain', 'edible' ), true ) ) {
			return array();
		}

		global $wpdb;
		$keys   = array_map( static fn( $code ) => self::key( $type, $code ), $codes );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM $wpdb->options WHERE option_name IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')',
				$keys
			),
			OBJECT_K
		);
		$counts = array();
		foreach ( $codes as $index => $code ) {
			$counts[ $code ] = (int) ( $rows[ $keys[ $index ] ]->option_value ?? 0 );
		}
		return $counts;
	}
}
