<?php
/**
 * Offline release identity and pre-install checks.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise both update surfaces with the same fixture. */
class Test_ADC_Update_Security extends WP_UnitTestCase {
	private const PLUGIN = 'ambrosia-dosage-calculator/ambrosia-dosage-calculator.php';
	private const FILE   = 'ambrosia-dosage-calculator-v9.0.0.zip';
	private const REPO   = 'daveambrosia/mushroom-dosage-calc';
	private const URL    = 'https://github.com/' . self::REPO . '/releases/download/v9.0.0/' . self::FILE;

	/** Synthetic release. */
	private function release(): array {
		return array(
			'tag_name'   => 'v9.0.0',
			'draft'      => false,
			'prerelease' => false,
			'assets'     => array(
				array(
					'name'                 => self::FILE,
					'browser_download_url' => self::URL,
					'digest'               => 'sha256:' . hash( 'sha256', 'fixture' ),
				),
			),
		);
	}

	/** Old cached metadata escaped the exact release identity check. */
	public function test_reject_mismatched_identity(): void {
		$release                                      = $this->release();
		$release['assets'][0]['browser_download_url'] = str_replace( '/v9.', '/v8.', self::URL );
		set_transient( 'adc_github_release_cache', $release );
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $release ),
			)
		);
		$updater = new ADC_GitHub_Updater( self::PLUGIN, '1.0.0' );
		$state   = $updater->check_for_update( (object) array( 'checked' => array( self::PLUGIN => '1.0.0' ) ) );
		$this->assertFalse( isset( $state->response[ self::PLUGIN ] ) );
		$this->assertFalse( $updater->plugin_info( false, 'plugin_information', (object) array( 'slug' => dirname( self::PLUGIN ) ) ) );
	}

	/** The ZIP alone is sufficient. Installation always rechecks the fresh digest. */
	public function test_verify_release_download(): void {
		$updater = new ADC_GitHub_Updater( self::PLUGIN, '1.0.0' );
		$updater->clear_cache();
		$path    = wp_tempnam();
		$archive = new ZipArchive();
		$archive->open( $path, ZipArchive::OVERWRITE );
		$archive->addFromString( self::PLUGIN, "<?php\n/*\nPlugin Name: Fixture\nVersion: 9.0.0\n*/" );
		$archive->close();
		$bytes = file_get_contents( $path );
		wp_delete_file( $path );
		$release                        = $this->release();
		$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $bytes );
		add_filter(
			'pre_http_request',
			static function ( $result, $args, $url ) use ( &$bytes, &$release ) {
				$body = match ( $url ) {
					self::URL => $bytes,
					'https://api.github.com/repos/' . self::REPO . '/releases/latest' => wp_json_encode( $release ),
				};
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $body,
				);
			},
			10,
			3
		);
		$offer = $updater->check_for_update( (object) array( 'checked' => array( self::PLUGIN => '1.0.0' ) ) );
		$this->assertSame( self::URL, $offer->response[ self::PLUGIN ]->package );
		$extra = array( 'plugin' => self::PLUGIN );
		$this->assertFalse( $updater->download( false, 'another', null, array( 'plugin' => 'other' ) ) );
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$updater->init();
		$installer = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$verified  = $installer->download_package( self::URL, false, $extra );
		$this->assertIsString( $verified );
		$this->assertSame( $bytes, file_get_contents( $verified ) );
		wp_delete_file( $verified );
		$this->assertWPError( $updater->download( false, self::URL . '?unexpected', null, $extra ) );
		$stale = new ADC_GitHub_Updater( self::PLUGIN, '9.0.0' );
		$this->assertWPError( $stale->download( false, self::URL, null, $extra ) );
		$release['draft'] = true;
		$this->assertWPError( $updater->download( false, self::URL, null, $extra ) );
		$release['draft']      = false;
		$release['prerelease'] = true;
		$this->assertWPError( $updater->download( false, self::URL, null, $extra ) );
		$release['prerelease'] = false;
		$bytes                .= 'changed';
		$this->assertWPError( $updater->download( false, self::URL, null, $extra ) );
		$bytes                          = substr( $bytes, 0, -7 );
		$release['assets'][0]['digest'] = 'sha256:' . str_repeat( '0', 64 );
		$this->assertWPError( $updater->download( false, self::URL, null, $extra ) );
		unset( $release['assets'][0]['digest'] );
		$this->assertWPError( $updater->download( false, self::URL, null, $extra ) );
		$bytes                          = 'invalid archive';
		$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $bytes );
		$this->assertWPError( $updater->download( false, self::URL, null, $extra ) );
	}

	/** Expired cache entries, invalid digests and asset aliases never authorize an offer. */
	public function test_security_release_cache(): void {
		$updater = new ADC_GitHub_Updater( self::PLUGIN, '1.0.0' );
		$release = $this->release();
		$args    = (object) array( 'slug' => dirname( self::PLUGIN ) );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline' ) );
		$cache = array(
			'time'    => time() - DAY_IN_SECONDS,
			'release' => $release,
		);
		set_transient( 'adc_github_release_cache', $cache );
		$this->assertFalse( $updater->plugin_info( false, 'plugin_information', $args ) );
		$cache['time'] = time();
		array_unshift( $cache['release']['assets'], array( 'name' => 'notes.txt' ) );
		set_transient( 'adc_github_release_cache', $cache );
		$this->assertSame( self::URL, $updater->plugin_info( false, 'plugin_information', $args )->download_link );
		$cache['release'] = $release;
		foreach ( array( null, array(), 'sha1:invalid', 'sha256:' . str_repeat( 'a', 63 ), 'sha256:' . str_repeat( 'z', 64 ) ) as $digest ) {
			$cache['release']['assets'][0]['digest'] = $digest;
			set_transient( 'adc_github_release_cache', $cache );
			$this->assertFalse( $updater->plugin_info( false, 'plugin_information', $args ) );
		}
		$cache['release']             = $release;
		$cache['release']['assets'][] = $release['assets'][0];
		set_transient( 'adc_github_release_cache', $cache );
		$this->assertFalse( $updater->plugin_info( false, 'plugin_information', $args ) );
		$cache['release'] = $release;
		foreach ( array( 'v1.0.1', 'vv9.0.0', 'v9.0.0-beta', '9.0.0', array() ) as $tag ) {
			$cache['release']['tag_name'] = $tag;
			set_transient( 'adc_github_release_cache', $cache );
			$this->assertFalse( $updater->plugin_info( false, 'plugin_information', $args ) );
		}
		$cache['release'] = $release;
		foreach ( array( self::URL . '?query', str_replace( self::REPO, 'other/project', self::URL ), 'https://objects.githubusercontent.com/fixture.zip' ) as $url ) {
			$cache['release']['assets'][0]['browser_download_url'] = $url;
			set_transient( 'adc_github_release_cache', $cache );
			$this->assertFalse( $updater->plugin_info( false, 'plugin_information', $args ) );
		}
		$updater->clear_cache();
	}
}
