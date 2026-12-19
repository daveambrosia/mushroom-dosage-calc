<?php
/**
 * Bounded remote downloads.
 *
 * @package Ambrosia_Dosage_Calculator
 */

defined( 'ABSPATH' ) || exit;

/** Validate each hop independently of the initial service URL. */
final class ADC_Remote {
	public const SHEET   = 1048576;
	public const RELEASE = 131072;
	public const PACKAGE = 8388608;

	/**
	 * Fetch an identity-encoded response with one byte of overflow detection.
	 *
	 * @param string $url Canonical URL constructed by the caller.
	 * @param int    $limit Maximum body bytes.
	 * @return string|WP_Error
	 */
	public static function read( string $url, int $limit ) {
		$error = new WP_Error( 'fetch_failed', 'Download failed or incomplete. Check the source and try again.' );
		for ( $hop = 0; $hop <= 3; ++$hop ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( ! is_string( $host ) || ! str_starts_with( $url, 'https://' . $host . '/' ) || preg_match( '/[\x00-\x20\\\\#]/', $url ) ) {
				return $error;
			}
			if ( self::SHEET === $limit ) {
				if ( 'docs.google.com' !== $host && ! preg_match( '/^doc-[a-z0-9-]+-sheets\.googleusercontent\.com$/D', $host ) ) {
					return $error;
				}
			} elseif ( self::RELEASE === $limit ) {
				if ( 'api.github.com' !== $host ) {
					return $error;
				}
			} elseif ( ! in_array( $host, array( 'github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com' ), true ) ) {
				return $error;
			}
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => self::RELEASE === $limit ? 10 : 30,
					'redirection'         => 0,
					'limit_response_size' => $limit + 1,
					'decompress'          => false,
					'headers'             => array( 'Accept-Encoding' => 'identity' ),
					'user-agent'          => 'Ambrosia-Dosage-Calculator/' . ADC_VERSION,
				)
			);
			if ( is_wp_error( $response ) ) {
				return $error;
			}
			$status = wp_remote_retrieve_response_code( $response );
			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				$url = wp_remote_retrieve_header( $response, 'location' );
				if ( ! is_string( $url ) ) {
					return $error;
				}
				continue;
			}
			$body     = wp_remote_retrieve_body( $response );
			$length   = wp_remote_retrieve_header( $response, 'content-length' );
			$encoding = wp_remote_retrieve_header( $response, 'content-encoding' );
			if ( ! is_scalar( $length ) || 200 !== $status || ! is_string( $body ) || '' === $body || strlen( $body ) > $limit ||
				( '' !== $length && (string) strlen( $body ) !== (string) $length ) ||
				! in_array( $encoding, array( '', 'identity' ), true ) || wp_remote_retrieve_header( $response, 'content-range' ) ) {
				return $error;
			}
			return $body;
		}
		return $error;
	}
}
