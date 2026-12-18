<?php
/**
 * BUG-015. Previous import tests stopped at parsing, before any option or cron writes.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise the JSON admin page, including its upload and confirmation requests.
 */
class Test_ADC_Settings_Restore extends WP_UnitTestCase {

	/**
	 * Settings available to the JSON exporter after activation.
	 *
	 * @var array
	 */
	private static $activated;

	/**
	 * Run activation before WordPress opens a transaction for each test.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		self::$activated = get_option( 'adc_settings' );
	}

	/**
	 * Start each test with known settings and no active Sheets job.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-google-sheets.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-sheets-importer.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-settings.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-json-importer.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			'adc_settings',
			array(
				'calculator_title' => 'Original title',
				'short_url_path'   => 'original',
				'allow_submit'     => false,
			)
		);
		ADC_DB::invalidate_cache();
		delete_option( 'adc_flush_rewrite_needed' );
		wp_clear_scheduled_hook( ADC_Sheets_Importer::CRON_HOOK );
		ADC_Sheets_Importer::save_settings( ADC_Sheets_Importer::get_defaults() );
	}

	/**
	 * The WordPress transaction rolls back options, but not the request cache.
	 */
	public function tear_down(): void {
		ADC_DB::invalidate_cache();
		parent::tear_down();
	}

	/**
	 * Submit a normal nonce-protected POST, optionally with a temporary JSON file.
	 *
	 * @param array      $fields Form values.
	 * @param array|null $backup Decoded JSON.
	 * @return string Rendered admin page.
	 */
	private function submit( array $fields, ?array $backup = null ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- Preserve the test environment for exact restoration in finally.
		$previous = array( $_POST, $_FILES, $_SERVER );
		$file     = null;
		ob_start();
		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = $fields + array( 'adc_json_import_nonce' => wp_create_nonce( 'adc_json_import' ) );
			$_FILES                    = array();
			if ( null !== $backup ) {
				$file = wp_tempnam( 'settings.json' );
				$json = wp_json_encode( $backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local upload fixture.
				file_put_contents( $file, $json );
				$_FILES['json_file'] = array(
					'name'     => 'settings.json',
					'tmp_name' => $file,
					'size'     => strlen( $json ),
					'error'    => UPLOAD_ERR_OK,
				);
			}
			ADC_JSON_Importer::render_page();
			return ob_get_contents();
		} finally {
			ob_end_clean();
			list( $_POST, $_FILES, $_SERVER ) = $previous;
			if ( null !== $file ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Read the preview token from the visible form, just as a second request would.
	 *
	 * @param string $html Preview response.
	 * @return string Restore token.
	 */
	private function token( string $html ): string {
		$this->assertSame( 1, preg_match( '/name="adc_restore_token" value="([^"]+)"/', $html, $matches ), 'Expected a pending settings preview.' );
		return $matches[1];
	}

	/**
	 * Build the same payload as the AJAX exporter from real activation and
	 * settings form values. An added field must survive a backup round trip.
	 */
	public function test_all_activation_and_form_fields_round_trip(): void {
		$form                                  = self::$activated;
		$form['default_tab']                   = 'edibles';
		$form['short_code_prefix']             = 'demo';
		$form['custom_css']                    = '.example { color: green; }';
		$form['submission_notification_email'] = 'restore@example.test';
		unset( $form['allow_submit'], $form['auto_submit_unknown_qr'] );
		$saved = ADC_Admin_Settings::sanitize_settings( $form );
		$this->assertNotWPError( $saved );
		$this->assertFalse( $saved['allow_submit'] );
		$this->assertFalse( $saved['auto_submit_unknown_qr'] );
		$this->assertSame( 'DEMO', $saved['short_code_prefix'] );

		foreach ( array( self::$activated, $saved ) as $source ) {
			$this->assertTrue( ADC_Admin_Settings::save_settings( $source ) );
			$backup            = get_option( 'adc_settings' );
			$backup['gsheets'] = get_option( 'adc_gsheets_settings', array() );
			update_option( 'adc_settings', array() );
			$html = $this->submit( array( 'import_settings' => '1' ), $backup );
			$this->submit(
				array(
					'adc_restore_token' => $this->token( $html ),
					'confirm_settings'  => '1',
				)
			);
			$restored = get_option( 'adc_settings' );
			$this->assertCount( count( $source ), $restored );
			foreach ( $source as $field => $value ) {
				$this->assertSame( $value, $restored[ $field ], $field );
			}
		}
	}

	/**
	 * Mirror the flat Export Settings payload, including an unconfigured Sheets option.
	 */
	public function test_flat_settings_restore_preserves_text_privacy_and_rewrite_side_effects(): void {
		$backup = array(
			'calculator_title'    => 'Restored title',
			'calculator_subtitle' => '<em>Subtitle</em>',
			'safety_items'        => '<ul><li>First</li><li>Second</li></ul>',
			'disclaimer_text'     => '<strong>Notice</strong>',
			'short_url_path'      => 'restored',
			'gsheets'             => array(),
		);
		$before = ADC_DB::get_settings();
		$html   = $this->submit( array( 'import_settings' => '1' ), $backup );
		$this->assertSame( $before, get_option( 'adc_settings' ) );
		$this->assertFalse( get_option( 'adc_flush_rewrite_needed' ) );
		$this->assertStringContainsString( 'Original title', $html );
		$this->assertStringContainsString( 'Restored title', $html );
		$this->assertStringContainsString( 'name="confirm_settings"', $html );
		$this->assertStringNotContainsString( 'name="confirm_sync"', $html );
		$this->submit(
			array(
				'adc_restore_token' => $this->token( $html ),
				'confirm_settings'  => '1',
			)
		);
		unset( $backup['gsheets'] );
		$this->assertEquals( array_merge( $before, $backup ), ADC_DB::get_settings() );
		$this->assertFalse( ADC_DB::get_setting( 'allow_submit' ) );
		$this->assertSame( 1, (int) get_option( 'adc_flush_rewrite_needed' ) );
	}

	/**
	 * A versioned Export Everything payload must not change either option on preview.
	 */
	public function test_full_backup_needs_separate_approval_for_sheets(): void {
		$before  = ADC_DB::get_settings();
		$sheets  = ADC_Sheets_Importer::get_settings();
		$changed = array_merge(
			$sheets,
			array(
				'import_mode'    => 'add_new',
				'auto_sync'      => true,
				'sync_frequency' => 'hourly',
			)
		);
		$backup  = array(
			'strains'     => array(),
			'edibles'     => array(),
			'version'     => ADC_VERSION,
			'exported_at' => current_time( 'mysql' ),
			'settings'    => array(
				'calculator_title' => 'Full backup',
				'allow_submit'     => true,
				'gsheets'          => $changed,
			),
		);
		$html    = $this->submit( array( 'import_settings' => '1' ), $backup );
		$this->assertSame( $before, get_option( 'adc_settings' ) );
		$this->assertSame( $sheets, get_option( 'adc_gsheets_settings' ) );
		$this->assertStringContainsString( 'add_new', $html );
		$this->assertStringContainsString( 'name="confirm_sync"', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]+name="confirm_(settings|sync)"[^>]+checked/', $html );
		$this->submit(
			array(
				'adc_restore_token' => $this->token( $html ),
				'confirm_settings'  => '1',
			)
		);
		$this->assertSame( 'Full backup', ADC_DB::get_setting( 'calculator_title' ) );
		$this->assertTrue( ADC_DB::get_setting( 'allow_submit' ) );
		$this->assertFalse( get_option( 'adc_flush_rewrite_needed' ) );
		$this->assertSame( $sheets, get_option( 'adc_gsheets_settings' ) );
		$this->assertFalse( wp_next_scheduled( ADC_Sheets_Importer::CRON_HOOK ) );

		$html = $this->submit( array( 'import_settings' => '1' ), $backup );
		$this->submit(
			array(
				'adc_restore_token' => $this->token( $html ),
				'confirm_sync'      => '1',
			)
		);
		$this->assertSame( $changed, get_option( 'adc_gsheets_settings' ) );
		$this->assertSame( 'hourly', wp_get_schedule( ADC_Sheets_Importer::CRON_HOOK ) );
	}

	/**
	 * Unversioned wrapped settings also restore through the normal Sheets scheduler.
	 */
	public function test_sync_only_confirmation_clears_prior_job_without_changing_calculator(): void {
		$before              = ADC_DB::get_settings();
		$sheets              = ADC_Sheets_Importer::get_settings();
		$sheets['auto_sync'] = true;
		ADC_Sheets_Importer::save_settings( $sheets );
		$this->assertSame( 'daily', wp_get_schedule( ADC_Sheets_Importer::CRON_HOOK ) );
		$sheets['auto_sync'] = false;
		$backup              = array(
			'settings' => array(
				'allow_submit' => true,
				'gsheets'      => $sheets,
			),
		);
		$html                = $this->submit( array( 'import_settings' => '1' ), $backup );
		$this->assertTrue( get_option( 'adc_gsheets_settings' )['auto_sync'] );
		$this->submit(
			array(
				'adc_restore_token' => $this->token( $html ),
				'confirm_sync'      => '1',
			)
		);
		$this->assertSame( $before, get_option( 'adc_settings' ) );
		$this->assertFalse( get_option( 'adc_gsheets_settings' )['auto_sync'] );
		$this->assertFalse( wp_next_scheduled( ADC_Sheets_Importer::CRON_HOOK ) );
	}

	/**
	 * Prior imports could leave a job active even when the saved flag was off.
	 */
	public function test_existing_stale_job_requires_approval_even_with_unchanged_settings(): void {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', ADC_Sheets_Importer::CRON_HOOK );
		$backup            = get_option( 'adc_settings' );
		$backup['gsheets'] = get_option( 'adc_gsheets_settings' );
		$html              = $this->submit( array( 'import_settings' => '1' ), $backup );
		$this->assertStringContainsString( 'name="confirm_sync"', $html );
		$this->assertStringNotContainsString( 'name="confirm_settings"', $html );
		$form = array( 'adc_restore_token' => $this->token( $html ) );
		$this->assertStringContainsString( 'notice-error', $this->submit( $form ) );
		$this->assertSame( 'daily', wp_get_schedule( ADC_Sheets_Importer::CRON_HOOK ) );
		$this->submit( $form + array( 'confirm_sync' => '1' ) );
		$this->assertFalse( wp_next_scheduled( ADC_Sheets_Importer::CRON_HOOK ) );
		$this->assertSame( $backup['gsheets'], get_option( 'adc_gsheets_settings' ) );
	}

	/**
	 * Unsupported or malformed settings must never be presented as restorable.
	 */
	public function test_unrecognized_or_invalid_settings_leave_both_options_intact(): void {
		$before = ADC_DB::get_settings();
		$sheets = ADC_Sheets_Importer::get_settings();
		$cases  = array(
			array( 'settings' => array( 'mystery' => 'unknown' ) ),
			array(
				'calculator_title' => 'Mixed',
				'unexpected'       => true,
			),
			array(
				'version'  => '999.0.0',
				'settings' => array( 'allow_submit' => true ),
			),
			array( 'settings' => array( 'allow_submit' => 'false' ) ),
			array( 'settings' => array( 'calculator_title' => array( 'invalid' ) ) ),
			array( 'settings' => array( 'gsheets' => array( 'import_mode' => 'invalid' ) ) ),
		);
		foreach ( $cases as $backup ) {
			$html = $this->submit( array( 'import_settings' => '1' ), $backup );
			$this->assertSame( $before, get_option( 'adc_settings' ) );
			$this->assertSame( $sheets, get_option( 'adc_gsheets_settings' ) );
			$this->assertStringContainsString( 'notice-error', $html );
			$this->assertStringNotContainsString( 'name="adc_restore_token"', $html );
		}
	}

	/**
	 * A second admin edit invalidates the previous preview.
	 */
	public function test_stale_confirmation_cannot_overwrite_new_settings(): void {
		$html = $this->submit( array( 'import_settings' => '1' ), array( 'calculator_title' => 'Backup' ) );
		ADC_DB::update_settings( array( 'calculator_title' => 'Edited after preview' ) );
		$result = $this->submit(
			array(
				'adc_restore_token' => $this->token( $html ),
				'confirm_settings'  => '1',
			)
		);
		$this->assertSame( 'Edited after preview', ADC_DB::get_setting( 'calculator_title' ) );
		$this->assertStringContainsString( 'notice-error', $result );
	}
}
