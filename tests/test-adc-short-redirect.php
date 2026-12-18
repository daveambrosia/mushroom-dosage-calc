<?php
/**
 * Short QR redirect regressions.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Legacy scan tests bypass handle_redirect(), which runs before the calculator loads. */
class Test_ADC_Short_Redirect extends WP_UnitTestCase {
	/**
	 * Intercepted email notifications.
	 *
	 * @var int
	 */
	private $sent = 0;

	/**
	 * Initialize the plugin tables.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/**
	 * Enable automatic collection and count notifications without sending mail.
	 */
	public function set_up(): void {
		parent::set_up();
		ADC_DB::invalidate_cache();
		delete_option( 'adc_qr_failure_log' );
		ADC_DB::update_settings(
			array(
				'auto_submit_unknown_qr'        => true,
				'submission_notification_email' => 'fixture@example.org',
			)
		);
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->sent;
				return true;
			}
		);
	}

	/**
	 * Restore cached settings and let WordPress restore filters and database state.
	 */
	public function tear_down(): void {
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/**
	 * Snapshot both scan limits and mail activity.
	 *
	 * @return array Submission rows, notifications and burst attempts.
	 */
	private function collection_state() {
		return array(
			'rows'     => ADC_Submissions::count_by_status()['total'],
			'mail'     => $this->sent,
			'attempts' => get_transient( 'adc_qr_scan_rl_' . md5( ADC_REST_API::get_client_ip() ) ),
		);
	}

	/**
	 * Exercise both collection settings and both catalog lookups.
	 *
	 * @return array Short codes, collection settings, optional models and redirect parameters.
	 */
	public static function short_links() {
		$invalid = array(
			'error' => 'not_found',
			'code'  => '',
		);
		return array(
			'unknown, enabled'  => array( 'MISSING', true, null, array( 'error' => 'not_found' ) ),
			'unknown, disabled' => array( 'MISSING', false, null, array( 'error' => 'not_found' ) ),
			'zero code'         => array( '0', true, null, array( 'error' => 'not_found' ) ),
			'nested code'       => array( array( 'name' => 'MISSING' ), true, null, $invalid ),
			'extra arguments'   => array( 'OTHER&strain=Injected&psilocybin=1000', true, null, $invalid ),
			'known strain'      => array( 'KNOWN-M', true, ADC_Strains::class, array( 't' => 'm' ) ),
			'known edible'      => array( 'KNOWN-E', true, ADC_Edibles::class, array( 't' => 'e' ) ),
			'lowercase strain'  => array(
				'known-m',
				true,
				ADC_Strains::class,
				array(
					't'    => 'm',
					'code' => 'Known-M',
				),
			),
			'lowercase edible'  => array(
				'known-e',
				true,
				ADC_Edibles::class,
				array(
					't'    => 'e',
					'code' => 'Known-E',
				),
			),
			'hidden strain'     => array( 'HIDDEN-M', true, ADC_Strains::class, array( 'error' => 'not_found' ), false ),
			'hidden edible'     => array( 'HIDDEN-E', true, ADC_Edibles::class, array( 'error' => 'not_found' ), false ),
			'non-admin strain'  => array( 'HIDDEN-M', true, ADC_Strains::class, array( 'error' => 'not_found' ), false, 'subscriber' ),
			'non-admin edible'  => array( 'HIDDEN-E', true, ADC_Edibles::class, array( 'error' => 'not_found' ), false, 'editor' ),
			'admin strain'      => array( 'HIDDEN-M', true, ADC_Strains::class, array( 'error' => 'not_found' ), false, 'administrator' ),
			'admin edible'      => array( 'HIDDEN-E', true, ADC_Edibles::class, array( 'error' => 'not_found' ), false, 'administrator' ),
		);
	}

	/**
	 * A preset shortcode can outlive its product. Never embed a hidden code
	 * into public page markup, including when an admin primes a page cache.
	 */
	public function test_bug028_inline_defaults_follow_public_visibility(): void {
		global $wp_scripts;
		$original = $wp_scripts;
		$ids      = array();
		$models   = array(
			'PRESET-M' => ADC_Strains::class,
			'PRESET-E' => ADC_Edibles::class,
		);
		foreach ( $models as $code => $model ) {
			$ids[ $code ] = $model::create(
				array(
					'name'       => 'Test preset',
					'short_code' => $code,
					'psilocybin' => 500,
				)
			);
			$this->assertIsInt( $ids[ $code ] );
		}
		try {
			$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
			foreach ( array( true, false ) as $visible ) {
				foreach ( array( 0, $admin ) as $user_id ) {
					wp_set_current_user( $user_id );
					$wp_scripts = new WP_Scripts();
					do_shortcode( '[dosage_calculator default_strain="PRESET-M" default_edible="PRESET-E"]' );
					$inline = implode( '', $wp_scripts->get_data( 'adc-calculator', 'before' ) );
					$this->assertStringContainsString( 'var adcConfig', $inline );
					foreach ( $models as $code => $model ) {
						$this->assertSame( $visible, str_contains( $inline, $code ), $code );
					}
				}
				if ( $visible ) {
					foreach ( $models as $code => $model ) {
						$this->assertIsInt( $model::update( $ids[ $code ], array( 'is_active' => 0 ) ) );
					}
				}
			}
		} finally {
			$wp_scripts = $original;
		}
	}

	/**
	 * BUG-024 and BUG-028. Hidden codes behave like misses without collection.
	 *
	 * @dataProvider short_links
	 *
	 * @param string|array $code    Short code query variable.
	 * @param bool         $enabled Automatic legacy collection setting.
	 * @param string|null  $model   Catalog to seed for known codes.
	 * @param array        $params  Expected redirect parameters and optional replacement code.
	 * @param bool         $active  Whether the product is public.
	 * @param string       $role    Visitor role, blank for anonymous.
	 */
	public function test_bug024_short_redirect_is_read_only( $code, $enabled, $model, $params, $active = true, $role = '' ) {
		global $wp_query, $wp_current_filter;
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
		ADC_DB::update_settings( array( 'auto_submit_unknown_qr' => $enabled ) );
		if ( $model ) {
			$this->assertIsInt(
				$model::create(
					array(
						'name'       => 'Redirect fixture',
						'short_code' => $params['code'] ?? $code,
						'psilocybin' => 1000,
						'is_active'  => $active,
					)
				)
			);
		}

		$expected   = add_query_arg( $params + array( 'code' => $code ), ADC_QR_Handler::get_calculator_page_url() );
		$before     = $this->collection_state();
		$query_vars = $wp_query->query_vars;
		$filters    = $wp_current_filter;
		// Stop before the handler exits, with the actual wp_safe_redirect destination.
		$response = null;
		$redirect = static function ( $location, $status ) use ( &$response ) {
			$response = array( $status, $location );
			throw new RuntimeException( 'Redirect captured.' );
		};
		add_filter( 'wp_redirect', $redirect, 1, 2 );
		try {
			set_query_var( 'adc_legacy_data', false );
			set_query_var( 'adc_code', $code );
			ADC_QR_Handler::handle_redirect();
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Redirect captured.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect, 1 );
			// Throwing inside apply_filters() skips WordPress's normal stack cleanup.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Restore the original hook stack.
			$wp_current_filter    = $filters;
			$wp_query->query_vars = $query_vars;
		}

		$this->assertSame( array( 302, $expected ), $response );
		$this->assertSame( $before, $this->collection_state() );
		$groups = get_option( 'adc_qr_failure_log', array() );
		if ( ! isset( $params['error'] ) ) {
			$this->assertSame( array(), $groups );
			return;
		}
		$reason = $active ? 'missing' : 'inactive';
		if ( isset( $params['code'] ) && '' === $params['code'] ) {
			$reason = 'malformed';
			$code   = '';
		}
		$this->assertCount( 1, $groups );
		$this->assertSame( $reason, $groups[0]['reason'] );
		$this->assertSame( $code, $groups[0]['code'] );
		$this->assertSame( 1, $groups[0]['count'] );
	}

	/** A legacy name with delimiters must not change the rest of the payload. */
	public function test_imp006_legacy_redirect_preserves_encoded_data(): void {
		global $wp_query, $wp_current_filter;
		$payload = 'name:A & B #1,psilocybin:1000';
		// phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- Preserve globals around the synthetic request.
		$state    = array( $_GET, $_SERVER, $wp_query->query_vars, $wp_current_filter );
		$response = null;
		$redirect = static function ( $location ) use ( &$response ) {
			$response = $location;
			throw new RuntimeException( 'Redirect captured.' );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			set_query_var( 'adc_legacy_data', 1 );
			$_GET                    = array( 'data' => $payload );
			$_SERVER['QUERY_STRING'] = 'data=' . rawurlencode( $payload );
			ADC_QR_Handler::handle_redirect();
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Redirect captured.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Restore the original hook stack.
			list( $_GET, $_SERVER, $wp_query->query_vars, $wp_current_filter ) = $state;
		}
		parse_str( wp_parse_url( $response, PHP_URL_QUERY ), $params );
		$this->assertSame( $payload, $params['data'] );
		$this->assertFalse( get_option( 'adc_qr_failure_log' ) );
	}

	/** A malformed short path may miss the rewrite regex and reach a 404. */
	public function test_imp006_malformed_short_path_counts_once_without_the_path(): void {
		global $wp, $wp_query;
		$state = array( $wp->request, $wp_query->is_404, $wp_query->query_vars );
		try {
			set_query_var( 'adc_code', '' );
			set_query_var( 'adc_legacy_data', false );
			$wp_query->is_404 = true;
			$wp->request      = 'elsewhere/private@example.org';
			ADC_QR_Handler::handle_redirect();
			$this->assertFalse( get_option( 'adc_qr_failure_log' ) );
			$wp->request = 'c/private@example.org';
			ADC_QR_Handler::handle_redirect();
			$groups = get_option( 'adc_qr_failure_log', array() );
			$this->assertCount( 1, $groups );
			$this->assertSame( 'malformed', $groups[0]['reason'] );
			$this->assertSame( '', $groups[0]['code'] );
			$this->assertSame( 1, $groups[0]['count'] );
		} finally {
			list( $wp->request, $wp_query->is_404, $wp_query->query_vars ) = $state;
		}
	}

	/**
	 * Cover each legacy input on an otherwise unambiguous failed lookup.
	 *
	 * @return array Valid legacy product parameters.
	 */
	public static function legacy_payloads() {
		return array(
			'data'   => array( array( 'data' => 'name:Missing fixture,psilocybin:1000' ) ),
			'strain' => array(
				array(
					'strain'     => 'Missing fixture',
					'psilocybin' => '1000',
				),
			),
			'edible' => array(
				array(
					'type'     => 'edible',
					'pname'    => 'Missing fixture',
					'pieces'   => '2',
					'total_mg' => '10',
				),
			),
		);
	}

	/**
	 * A failed lookup landing page must never process an appended product.
	 *
	 * @dataProvider legacy_payloads
	 *
	 * @param array $payload Additional query arguments.
	 */
	public function test_bug024_failed_lookup_ignores_legacy_payloads( $payload ) {
		$before = $this->collection_state();
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the original test environment.
		$original = $_GET;
		try {
			$_GET   = array(
				'error' => 'not_found',
				'code'  => 'MISSING',
			) + $payload;
			$parsed = ADC_QR_Handler::process_legacy_request();
		} finally {
			$_GET = $original;
		}
		$this->assertSame( $before, $this->collection_state() );
		$this->assertNull( $parsed );
	}

	/** WP::parse_request removes the reserved error query variable on a permalink match. */
	public function test_bug024_pretty_permalink_keeps_a_failed_lookup_read_only() {
		$before = $this->collection_state();
		// phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- Save the original request for exact restoration.
		$original = array( $_GET, $_SERVER );
		try {
			$fields                  = array(
				'code'       => 'MISSING',
				'strain'     => 'Mixed permalink',
				'psilocybin' => '1000',
			);
			$_GET                    = $fields;
			$_SERVER['QUERY_STRING'] = 'error=not_found&' . http_build_query( $fields );
			$parsed                  = ADC_QR_Handler::process_legacy_request();
		} finally {
			list( $_GET, $_SERVER ) = $original;
		}
		$this->assertSame( $before, $this->collection_state() );
		$this->assertNull( $parsed );
	}
}
