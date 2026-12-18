<?php
/**
 * Disable external integrations in the disposable browser fixture.
 *
 * Copy to the fixture's mu-plugins directory before installation.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;
add_filter( 'pre_wp_mail', '__return_true' );
add_filter(
	'pre_http_request',
	static function () {
		return new WP_Error( 'offline', 'Browser fixture has no external HTTP.' );
	}
);
// Exercise the global switch without mutating site settings between requests.
add_filter(
	'option_adc_settings',
	static function ( $settings ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only fixture page selection.
		if ( 'disabled' === sanitize_key( wp_unslash( $_GET['pagename'] ?? '' ) ) ) {
			$settings['allow_submit'] = false;
		}
		return $settings;
	}
);
