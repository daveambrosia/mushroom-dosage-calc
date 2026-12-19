<?php
/**
 * JSON Importer for backup restoration
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_JSON_Importer class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_JSON_Importer {

	/**
	 * Render the import page
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}
		$result  = null;
		$preview = null;

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['adc_json_import_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adc_json_import_nonce'] ) ), 'adc_json_import' ) ) {
				wp_die( 'Security check failed' );
			}
			if ( isset( $_POST['adc_restore_token'] ) ) {
				$result = self::confirm_restore(
					sanitize_text_field( wp_unslash( $_POST['adc_restore_token'] ) ),
					'1' === sanitize_text_field( wp_unslash( $_POST['confirm_settings'] ?? '' ) ),
					'1' === sanitize_text_field( wp_unslash( $_POST['confirm_sync'] ?? '' ) )
				);
			} else {
				$result = self::handle_upload();
				if ( is_array( $result ) && isset( $result['preview'] ) ) {
					$preview = $result['preview'];
					unset( $result['preview'] );
				}
			}
		}

		?>
		<div class="wrap adc-admin">
			<h1>Import JSON Backup</h1>
			<p>Import data from a JSON file exported from this plugin.</p>
			
			<?php if ( $result ) : ?>
				<?php if ( is_wp_error( $result ) ) : ?>
					<div class="notice notice-error"><p><?php echo esc_html( $result->get_error_message() ); ?></p></div>
				<?php else : ?>
					<?php
					// Check if there were any errors during import
					$has_errors   = ! empty( $result['strain_errors'] ) || ! empty( $result['edible_errors'] );
					$notice_class = $has_errors ? 'notice-warning' : 'notice-success';
					?>
					<div class="notice <?php echo esc_attr( $notice_class ); ?>">
						<p><strong>Import <?php echo $has_errors ? 'completed with errors' : 'complete'; ?>!</strong></p>
						<ul>
							<?php if ( isset( $result['strains'] ) ) : ?>
								<li>Strains: <?php echo intval( $result['strains'] ); ?> imported
								<?php
								if ( ! empty( $result['strains_skipped'] ) ) :
									?>
										, <?php echo intval( $result['strains_skipped'] ); ?> skipped
										<?php
									endif;
								?>
								</li>
							<?php endif; ?>
							<?php if ( isset( $result['edibles'] ) ) : ?>
								<li>Edibles: <?php echo intval( $result['edibles'] ); ?> imported
								<?php
								if ( ! empty( $result['edibles_skipped'] ) ) :
									?>
										, <?php echo intval( $result['edibles_skipped'] ); ?> skipped
										<?php
									endif;
								?>
								</li>
							<?php endif; ?>
							<?php if ( ! empty( $result['settings'] ) ) : ?>
								<li>Calculator settings updated</li>
							<?php endif; ?>
							<?php if ( ! empty( $result['sync'] ) ) : ?>
								<li>Google Sheets settings and schedule updated</li>
							<?php endif; ?>
						</ul>
						
						<?php if ( ! empty( $result['strain_errors'] ) ) : ?>
							<p><strong>Strain Errors:</strong></p>
							<ul style="color: #b32d2e;">
								<?php foreach ( $result['strain_errors'] as $error ) : ?>
									<li><?php echo esc_html( $error ); ?></li>
								<?php endforeach; ?>
								<?php if ( count( $result['strain_errors'] ) >= 10 ) : ?>
									<li><em>...and possibly more errors (showing first 10)</em></li>
								<?php endif; ?>
							</ul>
						<?php endif; ?>
						
						<?php if ( ! empty( $result['edible_errors'] ) ) : ?>
							<p><strong>Edible Errors:</strong></p>
							<ul style="color: #b32d2e;">
								<?php foreach ( $result['edible_errors'] as $error ) : ?>
									<li><?php echo esc_html( $error ); ?></li>
								<?php endforeach; ?>
								<?php if ( count( $result['edible_errors'] ) >= 10 ) : ?>
									<li><em>...and possibly more errors (showing first 10)</em></li>
								<?php endif; ?>
							</ul>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
			
			<?php
			if ( $preview ) {
				self::render_preview( $preview );
			}
			?>
			<div class="adc-card adc-card-narrow">
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( 'adc_json_import', 'adc_json_import_nonce' ); ?>
					
					<table class="form-table">
						<tr>
							<th><label for="json_file">JSON File</label></th>
							<td>
								<input type="file" name="json_file" id="json_file" accept=".json" required>
								<p class="description">Upload a JSON file exported from the Export page.</p>
							</td>
						</tr>
						<tr>
							<th>Import Options</th>
							<td>
								<label><input type="checkbox" name="import_strains" value="1" checked> Import Strains</label><br>
								<label><input type="checkbox" name="import_edibles" value="1" checked> Import Edibles</label><br>
								<label><input type="checkbox" name="import_settings" value="1"> Preview calculator and Google Sheets settings</label>
								<p class="description">Selected strains and edibles import immediately. You can review and approve settings separately after upload.</p>
							</td>
						</tr>
						<tr>
							<th>Duplicate Handling</th>
							<td>
								<select name="duplicate_handling">
									<option value="skip">Skip duplicates (by short code)</option>
									<option value="update">Update existing entries</option>
									<option value="import">Add new products only</option>
								</select>
								<p class="description">Identical products cannot be added under different short codes, even when hidden.</p>
							</td>
						</tr>
					</table>
					
					<?php submit_button( 'Import JSON' ); ?>
				</form>
			</div>
			
			<div class="adc-card adc-card-narrow adc-mt-20">
				<h2>Supported Formats</h2>
				<p>This importer accepts JSON files in the following formats:</p>
				<ul>
					<li><strong>Full backup</strong> - Contains strains, edibles, and settings</li>
					<li><strong>Strains export</strong> - Array of strain objects</li>
					<li><strong>Edibles export</strong> - Array of edible objects</li>
					<li><strong>Settings export</strong> - Settings object</li>
				</ul>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle the JSON file upload
	 */
	private static function handle_upload() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- nonce verified in render_page; file validation below.
		if ( ! isset( $_FILES['json_file'] ) || ! isset( $_FILES['json_file']['error'] ) || UPLOAD_ERR_OK !== $_FILES['json_file']['error'] ) {
			$upload_errors = array(
				UPLOAD_ERR_INI_SIZE   => 'File exceeds upload_max_filesize directive',
				UPLOAD_ERR_FORM_SIZE  => 'File exceeds MAX_FILE_SIZE directive',
				UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded',
				UPLOAD_ERR_NO_FILE    => 'No file was uploaded',
				UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
				UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
				UPLOAD_ERR_EXTENSION  => 'File upload stopped by extension',
			);
			$error_code    = isset( $_FILES['json_file']['error'] ) ? intval( $_FILES['json_file']['error'] ) : UPLOAD_ERR_NO_FILE;
			$error_msg     = $upload_errors[ $error_code ] ?? 'Unknown upload error';
			return new WP_Error( 'upload_error', 'File upload failed: ' . $error_msg );
		}

		// Security: Validate file extension
		if ( ! isset( $_FILES['json_file']['name'] ) ) {
			return new WP_Error( 'upload_error', 'File name missing.' );
		}
		$filename = sanitize_file_name( wp_unslash( $_FILES['json_file']['name'] ) );
		$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( 'json' !== $ext ) {
			return new WP_Error( 'invalid_file', 'Only JSON files are allowed.' );
		}

		// Security: Check file size (max 5MB)
		if ( ! isset( $_FILES['json_file']['size'] ) || $_FILES['json_file']['size'] > 5 * 1024 * 1024 ) {
			return new WP_Error( 'file_too_large', 'File size exceeds 5MB limit.' );
		}

		if ( ! isset( $_FILES['json_file']['tmp_name'] ) ) {
			return new WP_Error( 'upload_error', 'Temporary file missing.' );
		}
		$content = file_get_contents( sanitize_text_field( wp_unslash( $_FILES['json_file']['tmp_name'] ) ) );
		if ( false === $content ) {
			return new WP_Error( 'read_error', 'Could not read uploaded file.' );
		}

		$data = json_decode( $content, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'json_error', 'Invalid JSON file: ' . json_last_error_msg() );
		}

		if ( empty( $data ) || ! is_array( $data ) ) {
			return new WP_Error( 'empty_data', 'JSON file contains no importable data.' );
		}

		$result             = array();
		$duplicate_handling = isset( $_POST['duplicate_handling'] ) ? sanitize_text_field( wp_unslash( $_POST['duplicate_handling'] ) ) : 'skip';

		// Detect format
		$strains_data = isset( $data['strains'] ) ? $data['strains'] : null;
		$edibles_data = isset( $data['edibles'] ) ? $data['edibles'] : null;
		if ( isset( $_POST['import_settings'] ) ) {
			$preview = self::prepare_preview( $data );
			if ( is_wp_error( $preview ) ) {
				return $preview;
			}
			$result['preview'] = $preview;
		}

		// Check if it's a direct array export
		if ( ! $strains_data && ! $edibles_data && isset( $data[0] ) ) {
			if ( isset( $data[0]['category'] ) ) {
				$strains_data = $data;
			} elseif ( isset( $data[0]['pieces_per_package'] ) || isset( $data[0]['piecesPerPackage'] ) ) {
				$edibles_data = $data;
			}
		}

		// Import strains
		if ( isset( $_POST['import_strains'] ) && ! empty( $strains_data ) ) {
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing
			$imported = 0;
			$skipped  = 0;
			$errors   = array();

			foreach ( $strains_data as $index => $strain ) {
				if ( empty( $strain['name'] ) ) {
					++$skipped;
					continue;
				}

				$strain_data = array(
					'name'          => sanitize_text_field( $strain['name'] ),
					'category'      => sanitize_text_field( $strain['category'] ?? 'standard-potency' ),
					'psilocybin'    => intval( $strain['psilocybin'] ?? 0 ),
					'psilocin'      => intval( $strain['psilocin'] ?? 0 ),
					'norpsilocin'   => intval( $strain['norpsilocin'] ?? 0 ),
					'baeocystin'    => intval( $strain['baeocystin'] ?? 0 ),
					'norbaeocystin' => intval( $strain['norbaeocystin'] ?? 0 ),
					'aeruginascin'  => intval( $strain['aeruginascin'] ?? 0 ),
					'is_active'     => isset( $strain['is_active'] ) ? intval( $strain['is_active'] ) : 1,
				);

				$op_result = self::save_product( 'strain', $duplicate_handling, $strain_data, $strain );
				if ( is_wp_error( $op_result ) ) {
					$errors[] = "Strain '" . $strain_data['name'] . "': " . $op_result->get_error_message();
					++$skipped;
				} elseif ( false === $op_result ) {
					++$skipped;
				} else {
					++$imported;
				}
			}
			$result['strains']         = $imported;
			$result['strains_skipped'] = $skipped;
			if ( ! empty( $errors ) ) {
				$result['strain_errors'] = array_slice( $errors, 0, 10 );
			}
		}

		// Import edibles
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in render_page.
		if ( isset( $_POST['import_edibles'] ) && ! empty( $edibles_data ) ) {
			$imported = 0;
			$skipped  = 0;
			$errors   = array();

			foreach ( $edibles_data as $index => $edible ) {
				if ( empty( $edible['name'] ) ) {
					++$skipped;
					continue;
				}

				// Unit contract: JSON is the plugin's own backup format and carries
				// compound values as mcg per PIECE, matching the DB verbatim — no
				// division here, unlike the CSV/Sheets importers whose input is
				// per PACKAGE. Do not "fix" one to match the other.
				$edible_data = array(
					'name'               => sanitize_text_field( $edible['name'] ),
					'brand'              => sanitize_text_field( $edible['brand'] ?? '' ),
					'product_type'       => sanitize_text_field( $edible['product_type'] ?? $edible['productType'] ?? 'other' ),
					'pieces_per_package' => intval( $edible['pieces_per_package'] ?? $edible['piecesPerPackage'] ?? 1 ),
					'psilocybin'         => intval( $edible['psilocybin'] ?? 0 ),
					'psilocin'           => intval( $edible['psilocin'] ?? 0 ),
					'norpsilocin'        => intval( $edible['norpsilocin'] ?? 0 ),
					'baeocystin'         => intval( $edible['baeocystin'] ?? 0 ),
					'norbaeocystin'      => intval( $edible['norbaeocystin'] ?? 0 ),
					'aeruginascin'       => intval( $edible['aeruginascin'] ?? 0 ),
					'is_active'          => isset( $edible['is_active'] ) ? intval( $edible['is_active'] ) : 1,
				);

				$op_result = self::save_product( 'edible', $duplicate_handling, $edible_data, $edible );
				if ( is_wp_error( $op_result ) ) {
					$errors[] = "Edible '" . $edible_data['name'] . "': " . $op_result->get_error_message();
					++$skipped;
				} elseif ( false === $op_result ) {
					++$skipped;
				} else {
					++$imported;
				}
			}
			$result['edibles']         = $imported;
			$result['edibles_skipped'] = $skipped;
			if ( ! empty( $errors ) ) {
				$result['edible_errors'] = array_slice( $errors, 0, 10 );
			}
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $result;
	}

	/**
	 * Accept the existing flat settings export and wrapped backups with or
	 * without an exporter version. Unknown formats must leave both options alone.
	 *
	 * @param array $data Decoded backup.
	 * @return array|WP_Error
	 */
	private static function read_settings( array $data ) {
		if ( array_key_exists( 'version', $data ) ) {
			$version = $data['version'];
			if ( ! is_string( $version ) || ! preg_match( '/^\d+\.\d+\.\d+$/D', $version ) ||
				version_compare( $version, '2.0.0', '<' ) || version_compare( $version, ADC_VERSION, '>' ) ) {
				return new WP_Error( 'backup_version', 'Unsupported backup version.' );
			}
			unset( $data['version'] );
		}
		if ( array_key_exists( 'settings', $data ) ) {
			$allowed = array( 'settings', 'strains', 'edibles', 'exported_at' );
			if ( array_diff( array_keys( $data ), $allowed ) || ! is_array( $data['settings'] ) ||
				! is_array( $data['strains'] ?? array() ) || ! is_array( $data['edibles'] ?? array() ) ||
				! is_string( $data['exported_at'] ?? '' ) ) {
				return new WP_Error( 'backup_format', 'Unsupported settings backup format.' );
			}
			$data = $data['settings'];
		}

		$sync = array();
		if ( array_key_exists( 'gsheets', $data ) ) {
			if ( ! is_array( $data['gsheets'] ) ) {
				return new WP_Error( 'backup_sync', 'Invalid Google Sheets backup.' );
			}
			$sync = $data['gsheets'];
			unset( $data['gsheets'] );
		}
		// Export writes an empty array if Sheets has never been configured.
		if ( ! $data && ! $sync ) {
			return new WP_Error( 'empty_settings', 'The backup contains no settings.' );
		}

		$settings = ADC_Admin_Settings::sanitize_settings( $data, true );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		if ( $sync ) {
			$sync = ADC_Sheets_Importer::prepare_restore( $sync );
			if ( is_wp_error( $sync ) ) {
				return $sync;
			}
		}
		return array(
			'settings' => $settings,
			'sync'     => $sync,
		);
	}

	/**
	 * Include the actual schedule so that stale or missing jobs can be repaired
	 * with approval even when the backed-up option matches the stored option.
	 *
	 * @return array
	 */
	private static function current_settings(): array {
		$sync                  = ADC_Sheets_Importer::get_settings( false );
		$sync['cron_schedule'] = wp_get_schedule( ADC_Sheets_Importer::CRON_HOOK );
		return array(
			'settings' => ADC_DB::get_settings(),
			'sync'     => $sync,
		);
	}

	/**
	 * Store only the validated changes, never the complete upload. One pending
	 * preview per admin and site expires after ten minutes.
	 *
	 * @param array $data Decoded upload.
	 * @return array|WP_Error
	 */
	private static function prepare_preview( array $data ) {
		$proposed = self::read_settings( $data );
		if ( is_wp_error( $proposed ) ) {
			return $proposed;
		}
		if ( $proposed['sync'] ) {
			$proposed['sync']['cron_schedule'] = ADC_Sheets_Importer::expected_schedule( $proposed['sync'] );
		}

		$current = self::current_settings();
		$changes = array();
		foreach ( $proposed as $group => $values ) {
			foreach ( $values as $field => $value ) {
				$old = $current[ $group ][ $field ] ?? null;
				if ( $old !== $value ) {
					$changes[ $group ][ $field ] = array( $old, $value );
				}
			}
		}
		if ( ! $changes ) {
			return array( 'changes' => array() );
		}

		$pending = array(
			'token'    => wp_generate_password( 32, false ),
			'before'   => hash( 'sha256', wp_json_encode( $current ) ),
			'proposed' => array_intersect_key( $proposed, $changes ),
		);
		unset( $pending['proposed']['sync']['cron_schedule'] );
		if ( ! set_transient( 'adc_restore_' . get_current_user_id(), $pending, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'preview_failed', 'Could not save the settings preview. Please try again.' );
		}
		return array(
			'token'   => $pending['token'],
			'changes' => $changes,
		);
	}

	/**
	 * Display exactly what would change, with an unchecked approval per section.
	 *
	 * @param array $preview Pending changes.
	 */
	private static function render_preview( array $preview ) {
		if ( ! $preview['changes'] ) {
			echo '<div class="notice notice-info"><p>The backed-up settings already match this site.</p></div>';
			return;
		}
		?>
		<div class="adc-card">
			<h2>Review settings changes</h2>
			<p>Only the sections you check will be saved. This preview expires in ten minutes.</p>
			<form method="post">
				<input type="hidden" name="adc_json_import_nonce" value="<?php echo esc_attr( wp_create_nonce( 'adc_json_import' ) ); ?>">
				<input type="hidden" name="adc_restore_token" value="<?php echo esc_attr( $preview['token'] ); ?>">
				<?php foreach ( $preview['changes'] as $group => $changes ) : ?>
					<h3><?php echo 'sync' === $group ? 'Google Sheets' : 'Calculator'; ?></h3>
					<table class="widefat striped">
						<thead><tr><th>Setting</th><th>Current value</th><th>Backup value</th></tr></thead>
						<tbody>
						<?php foreach ( $changes as $field => $values ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( ucfirst( str_replace( '_', ' ', $field ) ) ); ?></th>
								<?php foreach ( $values as $value ) : ?>
									<td style="overflow-wrap:anywhere;white-space:pre-wrap"><?php echo esc_html( is_string( $value ) ? $value : wp_json_encode( $value ) ); ?></td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php if ( 'sync' === $group ) : ?>
						<p>Blank sheet URLs and tab IDs use the plugin defaults when syncing.</p>
						<p><label><input type="checkbox" name="confirm_sync" value="1"> Apply these Google Sheets settings and sync schedule</label></p>
					<?php else : ?>
						<p><label><input type="checkbox" name="confirm_settings" value="1"> Replace the calculator settings shown above</label></p>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php submit_button( 'Apply approved changes', 'primary', 'adc_apply_restore' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Apply only approved sections of this admin's current preview.
	 *
	 * @param string $token    Random preview token.
	 * @param bool   $settings Calculator approval.
	 * @param bool   $sync     Sheets approval.
	 * @return array|WP_Error
	 */
	private static function confirm_restore( string $token, bool $settings, bool $sync ) {
		$key     = 'adc_restore_' . get_current_user_id();
		$pending = get_transient( $key );
		if ( ! $pending || ! hash_equals( $pending['token'], $token ) ||
			! hash_equals( $pending['before'], hash( 'sha256', wp_json_encode( self::current_settings() ) ) ) ) {
			return new WP_Error( 'stale_preview', 'The preview has expired or settings have changed. Upload the file again to review the changes.' );
		}

		$proposed = $pending['proposed'];
		$settings = $settings && isset( $proposed['settings'] );
		$sync     = $sync && isset( $proposed['sync'] );
		if ( ! $settings && ! $sync ) {
			return new WP_Error( 'missing_confirmation', 'No changes were approved. Settings are unchanged.' );
		}

		delete_transient( $key );
		if ( $settings && ! ADC_Admin_Settings::save_settings( $proposed['settings'] ) ) {
			return new WP_Error( 'save_settings', 'Could not save calculator settings. Google Sheets is unchanged.' );
		}
		if ( $sync ) {
			$saved = ADC_Sheets_Importer::save_settings( $proposed['sync'] );
			if ( is_wp_error( $saved ) ) {
				$message = $settings ? 'Calculator settings saved. ' : '';
				return new WP_Error( 'save_sync', $message . $saved->get_error_message() );
			}
		}
		return array(
			'settings' => $settings,
			'sync'     => $sync,
		);
	}

	/**
	 * Preserve omitted batches in older backups and match each row by short code.
	 *
	 * @param string $type Catalog type.
	 * @param string $mode Duplicate handling choice.
	 * @param array  $data Mapped fields in stored units.
	 * @param array  $row  Original JSON record.
	 * @return int|false|WP_Error Saved ID, skipped code or failure.
	 */
	private static function save_product( $type, $mode, $data, $row ) {
		$model              = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$code               = $row['short_code'] ?? $row['shortCode'] ?? '';
		$data['short_code'] = sanitize_text_field( $code );
		if ( array_key_exists( 'batch_number', $row ) || array_key_exists( 'batchNumber', $row ) ) {
			$data['batch_number'] = sanitize_text_field( $row['batch_number'] ?? $row['batchNumber'] ?? '' );
		}
		if ( isset( $row['notes'] ) ) {
			$data['notes'] = sanitize_textarea_field( $row['notes'] );
		}
		if ( isset( $row['sort_order'] ) ) {
			$data['sort_order'] = intval( $row['sort_order'] );
		}
		if ( empty( $code ) || ! in_array( $mode, array( 'skip', 'update' ), true ) ) {
			return $model::create( $data );
		}

		// Stripping markup must never turn an unknown code into another product's update target.
		return ADC_Catalog_Guard::with_lock(
			static function () use ( $model, $type, $mode, $data, $code ) {
				global $wpdb;
				$table   = ADC_DB::table( $type . 's' );
				$matches = $wpdb->query( $wpdb->prepare( "SELECT id FROM $table WHERE short_code = %s", $code ) );
				if ( false === $matches ) {
					return new WP_Error( 'catalog_lookup_failed', 'Could not verify the short code. Please try again.' );
				}
				if ( ! $matches ) {
					return $model::create( $data );
				}
				if ( 'update' === $mode ) {
					return $model::update( $wpdb->last_result[0]->id, $data );
				}
				$check = ADC_Catalog_Guard::check( $type, $data );
				return is_wp_error( $check ) ? $check : false;
			}
		);
	}
}
