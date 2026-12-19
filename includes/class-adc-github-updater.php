<?php
/**
 * GitHub Updater for Ambrosia Dosage Calculator.
 *
 * Hooks into WordPress's plugin update system to check GitHub Releases
 * for new versions. Requires the GitHub repo to be public and releases
 * to be tagged (e.g. v2.25.0) with a zip asset named
 * ambrosia-dosage-calculator-v{version}.zip.
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ADC_GitHub_Updater
 *
 * Checks the GitHub Releases API and injects update data into the
 * WordPress plugin update transient when a newer version is available.
 */
class ADC_GitHub_Updater {

	/**
	 * GitHub username / org.
	 *
	 * @var string
	 */
	private string $github_user = 'daveambrosia';

	/**
	 * GitHub repository slug.
	 *
	 * @var string
	 */
	private string $github_repo = 'mushroom-dosage-calc';

	/**
	 * WordPress plugin basename (folder/file.php).
	 *
	 * @var string
	 */
	private string $plugin_basename;

	/**
	 * Current installed version.
	 *
	 * @var string
	 */
	private string $current_version;

	/**
	 * Transient key for caching the remote release data.
	 *
	 * @var string
	 */
	private string $transient_key = 'adc_github_release_cache';

	/**
	 * How long to cache the API response (seconds).
	 *
	 * @var int
	 */
	private int $cache_ttl = 43200; // 12 hours

	/**
	 * Constructor.
	 *
	 * @param string $plugin_basename Plugin basename (e.g. ambrosia-dosage-calculator/ambrosia-dosage-calculator.php).
	 * @param string $current_version Currently installed version string.
	 * @param array  $keys Trusted verification keys.
	 */
	public function __construct( string $plugin_basename, string $current_version, array $keys = self::TRUSTED_KEYS ) {
		$this->keys            = $keys;
		$this->plugin_basename = $plugin_basename;
		$this->current_version = $current_version;
	}

	/**
	 * Register WordPress hooks.
	 */
	public function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download' ), PHP_INT_MAX, 4 );
	}

	/** Only independently authenticated public keys belong here. */
	private const TRUSTED_KEYS = array();
	private const REPOSITORY   = 'daveambrosia/mushroom-dosage-calc';

	/**
	 * Base64 Ed25519 verification keys.
	 *
	 * @var string[]
	 */
	private array $keys;

	/**
	 * Check canonical asset identities before using either cached or fresh data.
	 *
	 * @param mixed $release GitHub API response.
	 */
	private function valid_release( $release ): bool {
		if ( ! is_array( $release ) || ! is_string( $release['tag_name'] ?? null ) ||
			! preg_match( '/^v(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}$/D', $release['tag_name'] ) ||
			false !== ( $release['draft'] ?? null ) || false !== ( $release['prerelease'] ?? null ) ||
			! is_array( $release['assets'] ?? null ) || ( isset( $release['body'] ) && ! is_string( $release['body'] ) ) ) {
			return false;
		}
		$url = self::package_url( $release['tag_name'] );
		foreach ( array( $url, $url . '.sig' ) as $expected ) {
			$found = false;
			foreach ( $release['assets'] as $asset ) {
				if ( ( $asset['name'] ?? null ) === basename( $expected ) ) {
					if ( $found || ( $asset['browser_download_url'] ?? null ) !== $expected ) {
						return false;
					}
					$found = true;
				}
			}
			if ( ! $found ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Construct the only accepted package location.
	 *
	 * @param string $tag Validated tag.
	 */
	private static function package_url( string $tag ): string {
		return 'https://github.com/' . self::REPOSITORY . "/releases/download/$tag/ambrosia-dosage-calculator-$tag.zip";
	}

	/**
	 * Never rely on cached metadata for installation.
	 *
	 * @param bool $fresh Require a fresh latest-release response.
	 * @return array|null
	 */
	private function get_latest_release( bool $fresh = false ): ?array {
		if ( ! $this->keys || ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! class_exists( 'ZipArchive' ) ) {
			return null;
		}
		if ( ! $fresh ) {
			$cache = get_transient( $this->transient_key );
			if ( is_array( $cache ) && is_int( $cache['time'] ?? null ) && $cache['time'] <= time() &&
				$cache['time'] > time() - $this->cache_ttl && $this->valid_release( $cache['release'] ?? null ) ) {
				return $cache['release'];
			}
		}
		$body = ADC_Remote::read( 'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest', ADC_Remote::RELEASE );
		if ( is_wp_error( $body ) ) {
			return null;
		}
		$data = json_decode( $body, true, 32 );
		if ( ! $this->valid_release( $data ) ) {
			return null;
		}
		if ( ! $fresh ) {
			set_transient(
				$this->transient_key,
				array(
					'time'    => time(),
					'release' => $data,
				),
				$this->cache_ttl
			);
		}
		return $data;
	}

	/**
	 * Verify the signed release identity before handing any path to WordPress.
	 *
	 * @param mixed  $reply Previous result.
	 * @param string $package Requested package.
	 * @param mixed  $upgrader WordPress upgrader.
	 * @param array  $extra Upgrade context.
	 * @return mixed
	 */
	public function download( $reply, $package, $upgrader, $extra ) {
		if ( ( $extra['plugin'] ?? '' ) !== $this->plugin_basename ) {
			return $reply;
		}
		$error   = new WP_Error( 'adc_unverified', 'Calculator update could not be verified. Check the release and trusted keys.' );
		$release = $this->get_latest_release( true );
		if ( ! $release || self::package_url( $release['tag_name'] ) !== $package ) {
			return $error;
		}
		$version = substr( $release['tag_name'], 1 );
		if ( ! version_compare( $version, $this->current_version, '>' ) ) {
			return $error;
		}
		$signature = ADC_Remote::read( $package . '.sig', 64 );
		if ( ! is_string( $signature ) || 64 !== strlen( $signature ) ) {
			return $error;
		}
		$bytes = ADC_Remote::read( $package, ADC_Remote::PACKAGE );
		if ( ! is_string( $bytes ) ) {
			return $error;
		}
		$digest  = hash( 'sha256', $bytes );
		$message = implode( "\n", array( self::REPOSITORY, $release['tag_name'], basename( $package ), $digest, '' ) );
		foreach ( $this->keys as $encoded ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the pinned raw public key.
			$key = base64_decode( $encoded, true );
			if ( is_string( $key ) && 32 === strlen( $key ) && sodium_crypto_sign_verify_detached( $signature, $message, $key ) ) {
				$file = wp_tempnam( basename( $package ) );
				if ( ! $file ) {
					return $error;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local wp_tempnam file, even with remote WP_Filesystem.
				if ( strlen( $bytes ) === file_put_contents( $file, $bytes ) && hash_file( 'sha256', $file ) === $digest && $this->valid_archive( $file, $version ) ) {
					return $file;
				}
				wp_delete_file( $file );
				return $error;
			}
		}
		return $error;
	}

	/**
	 * Independently check the archive root, paths, file types and plugin version.
	 *
	 * @param string $file Temporary archive path.
	 * @param string $version Signed version.
	 */
	private function valid_archive( string $file, string $version ): bool {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file, ZipArchive::CHECKCONS ) ) {
			return false;
		}
		try {
			$seen    = array();
			$size    = 0;
			$entries = count( $zip );
			for ( $i = 0; $i < $entries; ++$i ) {
				$entry = $zip->statIndex( $i );
				$name  = $entry['name'] ?? '';
				$size += $entry['size'] ?? 0;
				if ( $size > 32 * MB_IN_BYTES || isset( $seen[ $name ] ) ||
					! preg_match( '#^ambrosia-dosage-calculator/(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$#D', $name ) ||
					! $zip->getExternalAttributesIndex( $i, $system, $attributes ) || 0100000 !== ( ( $attributes >> 16 ) & 0170000 ) ) {
					return false;
				}
				$seen[ $name ] = true;
			}
			$main = $zip->getFromName( $this->plugin_basename, 8192 );
			return is_string( $main ) && preg_match( '/^[ \t*]*Version:\s*([^\s]+)/mi', $main, $matches ) && $version === $matches[1];
		} finally {
			$zip->close();
		}
	}

	/**
	 * Hook: pre_set_site_transient_update_plugins
	 *
	 * Injects update info into the WP plugin updates transient when a
	 * newer version is available on GitHub.
	 *
	 * @param mixed $transient The current update_plugins transient. Not
	 *                         type-hinted: maintenance snippets and host
	 *                         tooling routinely set this transient to null,
	 *                         false, or an array, and a hard \stdClass type
	 *                         here threw an uncatchable TypeError that
	 *                         white-screened every admin update check.
	 * @return mixed Modified transient (or the original value untouched).
	 */
	public function check_for_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		unset( $transient->response[ $this->plugin_basename ] );
		$release = $this->get_latest_release();
		if ( null === $release ) {
			return $transient;
		}

		$remote_version = substr( $release['tag_name'], 1 );

		if ( version_compare( $remote_version, $this->current_version, '>' ) ) {
			$zip_url = self::package_url( $release['tag_name'] );

			if ( ! empty( $zip_url ) ) {
				$update_obj                = new \stdClass();
				$update_obj->id            = $this->plugin_basename;
				$update_obj->slug          = dirname( $this->plugin_basename );
				$update_obj->plugin        = $this->plugin_basename;
				$update_obj->new_version   = $remote_version;
				$update_obj->url           = sprintf(
					'https://github.com/%s/%s',
					$this->github_user,
					$this->github_repo
				);
				$update_obj->package       = $zip_url;
				$update_obj->tested        = get_bloginfo( 'version' );
				$update_obj->requires_php  = '8.0';
				$update_obj->compatibility = new \stdClass();

				$transient->response[ $this->plugin_basename ] = $update_obj;
			}
		} else {
			// Tell WordPress the plugin is current. Without this entry in no_update,
			// WP treats the plugin as unchecked and the update screen shows nothing.
			$no_update_obj                = new \stdClass();
			$no_update_obj->id            = $this->plugin_basename;
			$no_update_obj->slug          = dirname( $this->plugin_basename );
			$no_update_obj->plugin        = $this->plugin_basename;
			$no_update_obj->new_version   = $this->current_version;
			$no_update_obj->url           = sprintf(
				'https://github.com/%s/%s',
				$this->github_user,
				$this->github_repo
			);
			$no_update_obj->package       = '';
			$no_update_obj->tested        = get_bloginfo( 'version' );
			$no_update_obj->requires_php  = '8.0';
			$no_update_obj->compatibility = new \stdClass();

			$transient->no_update[ $this->plugin_basename ] = $no_update_obj;
		}

		return $transient;
	}

	/**
	 * Hook: plugins_api
	 *
	 * Provides plugin info for the "View details" popup in WordPress
	 * when the user clicks on our plugin in the updates screen.
	 *
	 * @param false|\stdClass|\WP_Error $result  Existing result.
	 * @param string                    $action  API action requested.
	 * @param \stdClass                 $args    Request arguments.
	 * @return false|\stdClass Modified result.
	 */
	public function plugin_info( $result, string $action, \stdClass $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( ! isset( $args->slug ) || dirname( $this->plugin_basename ) !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( null === $release || version_compare( substr( $release['tag_name'], 1 ), $this->current_version, '<' ) ) {
			return $result;
		}

		$remote_version = substr( $release['tag_name'], 1 );
		$zip_url        = self::package_url( $release['tag_name'] );
		$changelog      = isset( $release['body'] ) ? wp_kses_post( $release['body'] ) : '';

		$info                = new \stdClass();
		$info->name          = 'Ambrosia Dosage Calculator';
		$info->slug          = dirname( $this->plugin_basename );
		$info->version       = $remote_version;
		$info->author        = '<a href="https://ambrosia.church">Church of Ambrosia</a>';
		$info->homepage      = sprintf( 'https://github.com/%s/%s', $this->github_user, $this->github_repo );
		$info->requires      = '6.0';
		$info->tested        = get_bloginfo( 'version' );
		$info->requires_php  = '8.0';
		$info->download_link = $zip_url;
		$info->sections      = array(
			'description' => 'Psilocybin dosage calculator with strain &amp; edible management, QR codes, and customizable templates.',
			'changelog'   => ! empty( $changelog ) ? nl2br( $changelog ) : 'See GitHub releases for details.',
		);

		return $info;
	}

	/**
	 * Clear the cached release data.
	 *
	 * Call this after pushing a new release if you want the update to
	 * appear immediately without waiting for the cache to expire.
	 */
	public function clear_cache(): void {
		delete_transient( $this->transient_key );
	}
}
