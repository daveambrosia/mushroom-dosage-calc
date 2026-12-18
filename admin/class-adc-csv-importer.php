<?php
/**
 * CSV Importer with smart header detection - Version 2.0
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_CSV_Importer class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_CSV_Importer {

	private const COMPOUNDS = array( 'psilocybin', 'psilocin', 'norpsilocin', 'baeocystin', 'norbaeocystin', 'aeruginascin' );

	/**
	 * Header mappings for fuzzy matching
	 *
	 * @var array<string,string[]>
	 */
	private static $header_mappings = array(
		'name'               => array( 'name', 'strain', 'strain name', 'product', 'product name', 'title' ),
		'batch_number'       => array( 'batch', 'batch number', 'batch_number', 'batch #', 'lot', 'lot number' ),
		'category'           => array( 'category', 'cat', 'type', 'strain type', 'species' ),
		'psilocybin'         => array( 'psilocybin', 'psilocybin %', 'psilocybin_mcg', 'psilocybin mcg/g', "psilocybin \u{00B5}g/g", "psilocybin \u{03BC}g/g", 'psilo' ),
		'psilocin'           => array( 'psilocin', 'psilocin %', 'psilocin_mcg', 'psilocin mcg/g', "psilocin \u{00B5}g/g", "psilocin \u{03BC}g/g" ),
		'norpsilocin'        => array( 'norpsilocin', 'norpsilocin %', 'norpsilocin_mcg', 'norpsilo' ),
		'baeocystin'         => array( 'baeocystin', 'baeocystin %', 'baeocystin_mcg', 'baeo' ),
		'norbaeocystin'      => array( 'norbaeocystin', 'norbaeocystin %', 'norbaeocystin_mcg', 'norbaeo' ),
		'aeruginascin'       => array( 'aeruginascin', 'aeruginascin %', 'aeruginascin_mcg', 'aerug' ),
		'brand'              => array( 'brand', 'manufacturer', 'maker', 'company' ),
		'product_type'       => array( 'product type', 'product_type', 'type', 'edible type' ),
		'pieces_per_package' => array( 'pieces', 'pieces per package', 'pieces_per_package', 'count', 'units' ),
		'total_mg'           => array( 'total mg', 'total_mg', 'mg total', 'total psilocybin mg', 'mg' ),
		'notes'              => array( 'notes', 'note', 'comments', 'description' ),
	);

	/**
	 * Render the import page
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized' );
		}
		// Handle file upload
		$result = null;
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['adc_import_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['adc_import_nonce'] ) ), 'adc_csv_import' ) ) {
				wp_die( 'Security check failed' );
			}
			$result = self::handle_upload();
		}

		?>
		<div class="wrap adc-admin">
			<h1>Import CSV</h1>
			
			<?php if ( $result ) : ?>
				<?php if ( is_wp_error( $result ) ) : ?>
					<div class="notice notice-error"><p><?php echo esc_html( $result->get_error_message() ); ?></p></div>
				<?php else : ?>
					<div class="notice <?php echo empty( $result['errors'] ) ? 'notice-success' : 'notice-warning'; ?>">
						<p><?php echo intval( $result['imported'] ); ?> items imported, <?php echo intval( $result['skipped'] ); ?> skipped.</p>
						<?php if ( ! empty( $result['errors'] ) ) : ?>
							<p>Errors:</p>
							<ul>
								<?php foreach ( $result['errors'] as $error ) : ?>
									<li><?php echo esc_html( $error ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
			
			<div class="adc-import-section">
				<h2>Upload CSV File</h2>
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( 'adc_csv_import', 'adc_import_nonce' ); ?>
					
					<table class="form-table">
						<tr>
							<th><label for="import_type">Import Type</label></th>
							<td>
								<select name="import_type" id="import_type">
									<option value="strain">Strains</option>
									<option value="edible">Edibles</option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="csv_file">CSV File</label></th>
							<td>
								<input type="file" name="csv_file" id="csv_file" accept=".csv,.txt" required>
								<p class="description">Upload a CSV file with strain or edible data.</p>
							</td>
						</tr>
						<tr>
							<th><label for="default_category">Default Category</label></th>
							<td>
								<select name="default_category" id="default_category">
									<?php
									global $wpdb;
									$categories = $wpdb->get_results(
										'SELECT * FROM ' . ADC_DB::table( 'categories' ) . ' WHERE is_active = 1 ORDER BY sort_order',
										ARRAY_A
									);
									foreach ( $categories as $cat ) :
										?>
										<option value="<?php echo esc_attr( $cat['slug'] ); ?>"><?php echo esc_html( $cat['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description">Used when category is not in the CSV.</p>
							</td>
						</tr>
						<tr>
							<th><label for="skip_duplicates">Duplicate Handling</label></th>
							<td>
								<select name="skip_duplicates" id="skip_duplicates">
									<option value="skip">Skip duplicates (by name)</option>
									<option value="update">Update existing (by name)</option>
									<option value="import">Add new products (allow matching names)</option>
									<option value="restore">Restore exported rows by short code (includes visibility)</option>
								</select>
								<p class="description">Identical products cannot be added under different short codes, even when hidden.</p>
								<p class="description">If more than one product has the same name, use Restore to update by short code.</p>
								<p class="description">Only Restore uses the exported short codes and visibility. It adds missing codes and updates matching products immediately. Products outside the file stay unchanged.</p>
								<p class="description">Use a calculator CSV export with <code>name</code>, <code>short_code</code>, <code>is_active</code> (1 or 0), <code>psilocybin</code> and, for edibles, <code>pieces_per_package</code>. Keep the original headers. Each code must identify one product and batch.</p>
							</td>
						</tr>
					</table>
					
					<?php submit_button( 'Upload and Import' ); ?>
				</form>
			</div>
			
			<div class="adc-import-help">
				<h2>CSV Format Help</h2>
				<p>The importer will automatically detect column headers. Supported columns:</p>
				
				<h3>For Strains:</h3>
				<table class="widefat">
					<thead>
						<tr>
							<th>Field</th>
							<th>Accepted Headers</th>
							<th>Required</th>
						</tr>
					</thead>
					<tbody>
						<tr><td>Name</td><td>name, strain, strain name, product, title</td><td>Yes</td></tr>
						<tr><td>Psilocybin (mcg/g)</td><td>psilocybin, psilocybin %, psilocybin_mcg</td><td>Yes</td></tr>
						<tr><td>Psilocin (mcg/g)</td><td>psilocin, psilocin %, psilocin_mcg</td><td>No</td></tr>
						<tr><td>Batch Number</td><td>batch, batch number, lot</td><td>No</td></tr>
						<tr><td>Category</td><td>category, type, species</td><td>No</td></tr>
					</tbody>
				</table>
				
				<h3>For Edibles:</h3>
				<table class="widefat" style="margin-top: 1rem;">
					<thead>
						<tr>
							<th>Field</th>
							<th>Accepted Headers</th>
							<th>Required</th>
						</tr>
					</thead>
					<tbody>
						<tr><td>Name</td><td>name, product, product name, title</td><td>Yes</td></tr>
						<tr><td>Psilocybin (mcg/package &mdash; total for the whole package; divided by Pieces on import)</td><td>psilocybin, psilocybin_mcg, psilo</td><td>Yes</td></tr>
						<tr><td>Total mg</td><td>total mg, total_mg, mg total</td><td>No (auto-calculated)</td></tr>
						<tr><td>Pieces</td><td>pieces, pieces per package, count, units</td><td>Yes</td></tr>
						<tr><td>Brand</td><td>brand, manufacturer, maker</td><td>No</td></tr>
						<tr><td>Product Type</td><td>product type, type, edible type</td><td>No</td></tr>
					</tbody>
				</table>
				
				<h3>Example CSV (Strains):</h3>
				<pre style="background: #f0f0f0; padding: 1rem; overflow-x: auto;">name,psilocybin,psilocin,baeocystin,batch,category
Golden Teacher,6200,800,350,GT-2024-001,standard-potency
Penis Envy,12000,3000,600,PE-2024-001,high-potency</pre>
			</div>
		</div>
		<?php
	}

	/**
	 * Handle file upload
	 */
	private static function handle_upload() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- nonce verified in render_page before calling this method; file validation handled below.
		if ( ! isset( $_FILES['csv_file'] ) || ! isset( $_FILES['csv_file']['error'] ) || UPLOAD_ERR_OK !== $_FILES['csv_file']['error'] ) {
			return new WP_Error( 'upload_error', 'File upload failed.' );
		}

		// Security: Validate file extension
		if ( ! isset( $_FILES['csv_file']['name'] ) ) {
			return new WP_Error( 'upload_error', 'File name missing.' );
		}
		$filename = sanitize_file_name( wp_unslash( $_FILES['csv_file']['name'] ) );
		$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( 'csv' !== $ext ) {
			return new WP_Error( 'invalid_file', 'Only CSV files are allowed.' );
		}

		// Security: Check file size (max 5MB)
		if ( ! isset( $_FILES['csv_file']['size'] ) || $_FILES['csv_file']['size'] > 5 * 1024 * 1024 ) {
			return new WP_Error( 'file_too_large', 'File size exceeds 5MB limit.' );
		}

		if ( ! isset( $_FILES['csv_file']['tmp_name'] ) ) {
			return new WP_Error( 'upload_error', 'Temporary file missing.' );
		}
		$file               = sanitize_text_field( wp_unslash( $_FILES['csv_file']['tmp_name'] ) );
		$type               = isset( $_POST['import_type'] ) ? wp_unslash( $_POST['import_type'] ) : '';
		$default_category   = isset( $_POST['default_category'] ) ? sanitize_key( wp_unslash( $_POST['default_category'] ) ) : '';
		$duplicate_handling = isset( $_POST['skip_duplicates'] ) ? wp_unslash( $_POST['skip_duplicates'] ) : 'skip';
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing

		// Match the submitted choice exactly. Sanitizing an unknown value into "restore" would opt the user in.
		if ( ! in_array( $type, array( 'strain', 'edible' ), true ) || ! in_array( $duplicate_handling, array( 'skip', 'update', 'import', 'restore' ), true ) ) {
			return new WP_Error( 'invalid_import', 'Choose a valid import type and duplicate handling option.' );
		}

		// Read CSV
		$handle = fopen( $file, 'r' );
		if ( ! $handle ) {
			return new WP_Error( 'read_error', 'Could not read file.' );
		}

		// Get headers
		$headers = fgetcsv( $handle, null, ',', '"', '\\' );
		if ( ! $headers ) {
			fclose( $handle );
			return new WP_Error( 'parse_error', 'Could not parse CSV headers.' );
		}

		if ( 'restore' === $duplicate_handling ) {
			try {
				return self::restore( $handle, $headers, $type, $default_category );
			} finally {
				fclose( $handle );
			}
		}

		// Map headers
		$column_map = self::map_headers( $headers );

		// Validate required fields
		if ( ! isset( $column_map['name'] ) ) {
			fclose( $handle );
			return new WP_Error( 'missing_field', 'CSV must contain a "name" column.' );
		}

		if ( 'strain' === $type && ! isset( $column_map['psilocybin'] ) ) {
			fclose( $handle );
			return new WP_Error( 'missing_field', 'Strain CSV must contain a "psilocybin" column.' );
		}

		if ( 'edible' === $type && ! isset( $column_map['pieces_per_package'] ) ) {
			fclose( $handle );
			return new WP_Error( 'missing_field', 'Edible CSV must contain "pieces" or "pieces_per_package" column.' );
		}

		// Process rows
		$imported = 0;
		$skipped  = 0;
		$errors   = array();
		$row_num  = 1;

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
		while ( ( $row = fgetcsv( $handle, null, ',', '"', '\\' ) ) !== false ) {
			++$row_num;

			// Skip empty rows
			if ( empty( array_filter( $row ) ) ) {
				continue;
			}

			// Map row data
			$data = self::map_row( $row, $column_map, $headers );
			if ( 'strain' === $type && empty( $data['category'] ) ) {
				$data['category'] = $default_category;
			}

			// CSV (like the Google Sheet) stores compound values as mcg per PACKAGE (total).
			// The DB and calculator JS expect mcg per PIECE. Divide by pieces_per_package here.
			if ( 'edible' === $type ) {
				$data = self::per_piece( $data );
			}

			// Calculate total_mg from psilocybin + psilocin if not provided (for edibles)
			if ( 'edible' === $type && empty( $data['total_mg'] ) ) {
				$data['total_mg'] = ( isset( $data['psilocybin'] ) ? intval( $data['psilocybin'] ) : 0 )
									+ ( isset( $data['psilocin'] ) ? intval( $data['psilocin'] ) : 0 );
			}

			// Skip if name is empty
			if ( empty( $data['name'] ) ) {
				$errors[] = "Row $row_num: Missing name, skipped.";
				++$skipped;
				continue;
			}

			$result = ADC_Catalog_Guard::with_lock(
				static function () use ( $type, $duplicate_handling, $data ) {
					return self::save_row( $type, $duplicate_handling, $data );
				}
			);
			if ( is_wp_error( $result ) ) {
				$errors[] = "Row $row_num: " . $result->get_error_message();
				++$skipped;
			} elseif ( false === $result ) {
				++$skipped;
			} else {
				++$imported;
			}
		}

		fclose( $handle );

		return array(
			'imported' => $imported,
			'skipped'  => $skipped,
			'errors'   => array_slice( $errors, 0, 10 ), // Limit errors shown
		);
	}

	/**
	 * Convert the six CSV package totals to whole units per piece exactly once.
	 *
	 * @param array $data Edible CSV fields.
	 * @return array Model input.
	 */
	private static function per_piece( $data ) {
		$pieces = max( 1, intval( $data['pieces_per_package'] ?? 1 ) );
		foreach ( self::COMPOUNDS as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = intval( round( $data[ $field ] / $pieces ) );
			}
		}
		return $data;
	}

	/**
	 * Only an explicit restore accepts identity and visibility. No fuzzy mapping.
	 *
	 * @param resource $handle           Uploaded CSV after its header.
	 * @param array    $headers          Original header cells.
	 * @param string   $type             Catalog type.
	 * @param string   $default_category Category for new strains.
	 * @return array|WP_Error Import summary or error.
	 */
	private static function restore( $handle, $headers, $type, $default_category ) {
		$headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $headers[0] );
		$required   = array( 'name', 'short_code', 'is_active', 'psilocybin' );
		if ( 'edible' === $type ) {
			$required[] = 'pieces_per_package';
		}
		$allowed = array_merge(
			$required,
			self::COMPOUNDS,
			array( 'batch_number', 'notes', 'sort_order' ),
			'strain' === $type ? array( 'category' ) : array( 'brand', 'product_type' )
		);
		if ( array_diff( $required, $headers ) || array_diff( $headers, $allowed ) || count( $headers ) !== count( array_unique( $headers ) ) ) {
			return new WP_Error( 'invalid_headers', 'Restore requires the original CSV export headers for the selected catalog. Use a regular import for older files.' );
		}

		return ADC_Catalog_Guard::with_lock(
			static function () use ( $handle, $headers, $type, $default_category ) {
				return self::restore_locked( $handle, $headers, $type, $default_category );
			}
		);
	}

	/**
	 * Keep the catalog locked from the first lookup through commit or rollback.
	 *
	 * @param resource $handle           Uploaded CSV after its header.
	 * @param array    $headers          Validated field names.
	 * @param string   $type             Catalog type.
	 * @param string   $default_category Category for new strains.
	 * @return array|WP_Error Import summary or error.
	 */
	private static function restore_locked( $handle, $headers, $type, $default_category ) {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'restore_failed', 'Could not start the CSV restore transaction.' );
		}
		try {
			$count = self::restore_rows( $handle, $headers, $type, $default_category );
			if ( ! is_wp_error( $count ) && false === $wpdb->query( 'COMMIT' ) ) {
				$count = new WP_Error( 'restore_failed', 'Could not commit the CSV restore.' );
			}
		} catch ( Throwable $exception ) {
			$count = new WP_Error( 'restore_failed', 'Unexpected error during CSV restore.' );
		}
		if ( is_wp_error( $count ) ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				return new WP_Error( 'rollback_failed', 'Could not confirm the rollback. Verify the catalog before retrying.' );
			}
			return $count;
		}

		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$model::clear_cache();
		return array(
			'imported' => $count,
			'skipped'  => 0,
			'errors'   => array(),
		);
	}

	/**
	 * Validate exported integer values before absint or rounding can change them.
	 *
	 * @param array $data    Fields from one CSV record.
	 * @param int   $row_num CSV record number for errors.
	 * @return array|WP_Error Parsed model fields or an error.
	 */
	private static function restore_numbers( $data, $row_num ) {
		if ( isset( $data['sort_order'] ) ) {
			$order = filter_var( $data['sort_order'], FILTER_VALIDATE_INT );
			if ( false === $order || $order < -2147483648 || $order > 2147483647 ) {
				return new WP_Error( 'invalid_number', "Row $row_num: Invalid sort order." );
			}
			$data['sort_order'] = $order;
		}
		$pieces = filter_var( $data['pieces_per_package'] ?? 1, FILTER_VALIDATE_INT );
		if ( false === $pieces || $pieces < 1 || $pieces > 4294967295 ) {
			return new WP_Error( 'invalid_count', "Row $row_num: Invalid piece count." );
		}
		foreach ( self::COMPOUNDS as $field ) {
			if ( ! isset( $data[ $field ] ) ) {
				continue;
			}
			$value = filter_var( $data[ $field ], FILTER_VALIDATE_INT );
			if ( false === $value || $value < 0 || $value > 4294967295 * $pieces ) {
				return new WP_Error( 'invalid_number', "Row $row_num: Invalid integer in $field." );
			}
			$data[ $field ] = $value;
		}
		return isset( $data['pieces_per_package'] ) ? self::per_piece( $data ) : $data;
	}

	/**
	 * Lock each short code in both catalogs, stage the complete upload, then save.
	 * QR redirects check strains before edibles, so a code may only have one owner.
	 *
	 * @param resource $handle           Uploaded CSV after its header.
	 * @param array    $headers          Validated field names.
	 * @param string   $type             Catalog type.
	 * @param string   $default_category Category for new strains.
	 * @return int|WP_Error Pending row count or an error requiring rollback.
	 */
	private static function restore_rows( $handle, $headers, $type, $default_category ) {
		global $wpdb;
		$model   = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$staged  = array();
		$seen    = array();
		$row_num = 1;
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
		while ( ( $row = fgetcsv( $handle, null, ',', '"', '\\' ) ) !== false ) {
			++$row_num;
			if ( array( null ) === $row ) {
				continue;
			}
			if ( count( $headers ) !== count( $row ) ) {
				return new WP_Error( 'invalid_row', "Row $row_num: Wrong number of CSV fields." );
			}
			$data = array_combine( $headers, $row );
			$code = strtoupper( $data['short_code'] );
			if ( '0' === $code || ! preg_match( '/^[A-Z0-9-]{1,20}$/D', $code ) || isset( $staged[ $code ] ) ) {
				return new WP_Error( 'invalid_code', "Row $row_num: Invalid or duplicate short code." );
			}
			if ( ! in_array( $data['is_active'], array( '0', '1' ), true ) ) {
				return new WP_Error( 'invalid_status', "Row $row_num: is_active must be 0 or 1." );
			}
			$data = self::restore_numbers( $data, $row_num );
			if ( is_wp_error( $data ) ) {
				return $data;
			}

			$existing = null;
			foreach ( array( 'strain', 'edible' ) as $catalog ) {
				$table = ADC_DB::table( $catalog . 's' );
				if ( false === $wpdb->query( $wpdb->prepare( "SELECT * FROM $table WHERE short_code = %s FOR UPDATE", $data['short_code'] ) ) ) {
					return new WP_Error( 'restore_failed', "Row $row_num: Could not verify the short code." );
				}
				if ( ! $wpdb->last_result ) {
					continue;
				}
				$existing = (array) $wpdb->last_result[0];
				if ( $catalog !== $type || $data['short_code'] !== $existing['short_code'] || $data['name'] !== $existing['name'] ) {
					return new WP_Error( 'code_conflict', "Row $row_num: Short code belongs to another product." );
				}
				if ( isset( $data['batch_number'] ) && '' !== (string) $existing['batch_number'] && $data['batch_number'] !== $existing['batch_number'] ) {
					return new WP_Error( 'batch_conflict', "Row $row_num: Short code belongs to another batch." );
				}
			}
			if ( 'strain' === $type && ! $existing && ! isset( $data['category'] ) && '' !== $default_category ) {
				$data['category'] = $default_category;
			}
			$prepared = $model::prepare_for_save( $data, $existing );
			if ( is_wp_error( $prepared ) ) {
				$error = 'duplicate_product' === $prepared->get_error_code() ? 'duplicate_product' : 'invalid_row';
				return new WP_Error( $error, "Row $row_num: " . $prepared->get_error_message(), $prepared->get_error_data() );
			}
			if ( $wpdb->last_error ) {
				return new WP_Error( 'restore_failed', "Row $row_num: Could not validate this product." );
			}
			// A CSV export represents both NULL and an empty batch as a blank.
			// Preserve that distinction when restoring to the original row.
			if ( $existing && null === $existing['batch_number'] && '' === $prepared['batch_number'] ) {
				unset( $prepared['batch_number'] );
			}
			$unique = ADC_Catalog_Guard::reserve( $type, $prepared, $seen );
			if ( is_wp_error( $unique ) ) {
				return new WP_Error( $unique->get_error_code(), "Row $row_num: " . $unique->get_error_message() );
			}
			// WordPress can disable strict SQL mode. Guard unsigned columns and the derived total.
			foreach ( $prepared as $field => $value ) {
				if ( is_int( $value ) && $value > 4294967295 ) {
					return new WP_Error( 'invalid_number', "Row $row_num: $field exceeds the database limit." );
				}
			}
			$staged[ $code ] = array( $row_num, $existing['id'] ?? null, $prepared );
		}
		if ( ! $staged || ! feof( $handle ) ) {
			return new WP_Error( 'invalid_csv', 'CSV restore requires a readable file with at least one product.' );
		}

		$engines = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s) AND ENGINE = 'InnoDB'",
				ADC_DB::table( 'strains' ),
				ADC_DB::table( 'edibles' )
			)
		);
		if ( 2 !== (int) $engines ) {
			return new WP_Error( 'unsupported_engine', 'CSV restore requires both catalog tables to use InnoDB.' );
		}
		$table = ADC_DB::table( $type . 's' );
		foreach ( $staged as list( $row_num, $id, $data ) ) {
			$ok = null === $id ? 1 === $wpdb->insert( $table, $data ) : false !== $wpdb->update( $table, $data, array( 'id' => $id ) );
			if ( ! $ok ) {
				return new WP_Error( 'write_failed', "Row $row_num: Could not save the product." );
			}
		}
		return count( $staged );
	}

	/**
	 * Map CSV headers to field names using fuzzy matching
	 *
	 * @param array $headers CSV header row.
	 */
	private static function map_headers( $headers ) {
		$map = array();

		// First pass: exact matches only
		foreach ( $headers as $index => $header ) {
			$header_lower = strtolower( trim( $header ) );

			foreach ( self::$header_mappings as $field => $variants ) {
				if ( isset( $map[ $field ] ) ) {
					continue; // Don't overwrite existing mappings
				}

				foreach ( $variants as $variant ) {
					if ( $header_lower === $variant ) {
						$map[ $field ] = $index;
						break 2;
					}
				}
			}
		}

		// Second pass: fuzzy matches for unmapped headers
		foreach ( $headers as $index => $header ) {
			// Skip if this column is already mapped
			if ( in_array( $index, $map, true ) ) {
				continue;
			}

			$header_lower = strtolower( trim( $header ) );

			foreach ( self::$header_mappings as $field => $variants ) {
				if ( isset( $map[ $field ] ) ) {
					continue; // Don't overwrite existing mappings
				}

				foreach ( $variants as $variant ) {
					// Fuzzy match: header contains variant OR similar text
					if ( strpos( $header_lower, $variant ) === 0 || // Must START with variant
						similar_text( $header_lower, $variant ) > strlen( $variant ) * 0.8 ) {
						$map[ $field ] = $index;
						break 2;
					}
				}
			}
		}

		return $map;
	}

	/**
	 * Map a row of data using the column map
	 *
	 * @param array $row        Single CSV data row.
	 * @param array $column_map Header-to-index mapping.
	 * @param array $headers    Original CSV header row.
	 */
	private static function map_row( $row, $column_map, $headers ) {
		$data = array();

		$fields = array(
			'name',
			'batch_number',
			'category',
			'psilocybin',
			'psilocin',
			'norpsilocin',
			'baeocystin',
			'norbaeocystin',
			'aeruginascin',
			'brand',
			'product_type',
			'pieces_per_package',
			'total_mg',
			'notes',
		);

		foreach ( $fields as $field ) {
			if ( isset( $column_map[ $field ] ) && isset( $row[ $column_map[ $field ] ] ) ) {
				$value = trim( $row[ $column_map[ $field ] ] );

				// Convert numeric fields
				if ( in_array( $field, array( 'psilocybin', 'psilocin', 'norpsilocin', 'baeocystin', 'norbaeocystin', 'aeruginascin', 'pieces_per_package', 'total_mg' ), true ) ) {
					// Handle percentage format (e.g., "0.8%" -> 8000 mcg/g).
					// A column headed e.g. "psilocybin %" holds percentages
					// even when individual cells omit the % sign.
					$percent_header = isset( $headers[ $column_map[ $field ] ] ) && false !== strpos( $headers[ $column_map[ $field ] ], '%' );
					if ( $percent_header || strpos( $value, '%' ) !== false ) {
						$value = floatval( str_replace( array( '%', ',' ), '', $value ) ) * 10000;
					} else {
						// Strip thousands separators and any other stray
						// formatting before parsing: intval("6,200") is 6,
						// which once turned a 6200 mcg/g strain into 6 and
						// produced a 1000x dose error downstream.
						$value = preg_replace( '/[^0-9.]/', '', $value );
					}
					$data[ $field ] = max( 0, intval( round( floatval( $value ) ) ) );
				} else {
					$data[ $field ] = sanitize_text_field( $value );
				}
			}
		}

		return $data;
	}

	/**
	 * Match and write one ordinary CSV row while holding the catalog lock.
	 *
	 * @param string $type Catalog type.
	 * @param string $mode Duplicate handling choice.
	 * @param array  $data Mapped fields in stored units.
	 * @return int|false|WP_Error Saved ID, skipped namesake or failure.
	 */
	private static function save_row( $type, $mode, $data ) {
		global $wpdb;
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		if ( 'import' === $mode ) {
			return $model::create( $data );
		}

		$table   = ADC_DB::table( $type . 's' );
		$matches = $wpdb->query( $wpdb->prepare( "SELECT id FROM $table WHERE name = %s LIMIT 2", $data['name'] ) );
		if ( false === $matches ) {
			return new WP_Error( 'catalog_lookup_failed', 'Could not check for existing products. Please try again.' );
		}
		if ( ! $matches ) {
			return $model::create( $data );
		}
		if ( 'update' === $mode && 1 === $matches ) {
			return $model::update( $wpdb->last_result[0]->id, $data );
		}

		// Only report a short code for a product that matches all the supplied details.
		$check = ADC_Catalog_Guard::check( $type, $data );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( 'update' === $mode ) {
			return new WP_Error( 'ambiguous_name', 'Multiple products have this name. Use Restore with the correct short code.' );
		}
		return false;
	}
}
