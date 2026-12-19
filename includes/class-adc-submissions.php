<?php
/**
 * Submissions management - Version 2.3 (with blacklist support)
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_Submissions class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_Submissions {

	/**
	 * Get all submissions
	 *
	 * @param array $args Optional. Query arguments including status, type, source, orderby, order, limit, offset.
	 * @return array Array of submission rows.
	 */
	public static function get_all( $args = array() ) {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );

		$defaults = array(
			'status'  => null,
			'type'    => null,
			'source'  => null,
			'orderby' => 'created_at',
			'order'   => 'DESC',
			'limit'   => 100,
			'offset'  => 0,
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( '1=1' );
		$values = array();

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( $args['type'] ) {
			$where[]  = 'type = %s';
			$values[] = $args['type'];
		}

		if ( $args['source'] ) {
			$where[]  = 'source = %s';
			$values[] = $args['source'];
		}

		$where_sql = implode( ' AND ', $where );

		// Whitelist ORDER BY columns and direction; esc_sql() is for values, not identifiers (BUG-006).
		$allowed_orderby = array( 'created_at', 'updated_at', 'id', 'type', 'source', 'status', 'submitter_name', 'ip_address' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$order_sql       = $orderby . ' ' . $order;

		$sql = "SELECT * FROM $table WHERE $where_sql ORDER BY $order_sql";

		if ( $args['limit'] > 0 ) {
			$sql .= sprintf( ' LIMIT %d OFFSET %d', intval( $args['limit'] ), intval( $args['offset'] ) );
		}

		if ( ! empty( $values ) ) {
			$sql = $wpdb->prepare( $sql, $values );
		}

		return $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Get submission by ID
	 *
	 * @param int $id Submission ID.
	 * @return array|null Submission row or null if not found.
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE id = %d",
				$id
			),
			ARRAY_A
		);
	}

	/**
	 * Count submissions by status
	 *
	 * @return array Associative array with keys pending, approved, rejected, and total.
	 */
	public static function count_by_status() {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );

		$results = $wpdb->get_results(
			"SELECT status, COUNT(*) as count FROM $table GROUP BY status",
			ARRAY_A
		);

		$counts = array(
			'pending'  => 0,
			'approved' => 0,
			'rejected' => 0,
			'total'    => 0,
		);

		foreach ( $results as $row ) {
			$counts[ $row['status'] ] = intval( $row['count'] );
			$counts['total']         += intval( $row['count'] );
		}

		return $counts;
	}

	/**
	 * Create a new submission
	 *
	 * @param array         $data       Submission data including type, source, data, submitter_name, submitter_email, etc.
	 * @param callable|null $allow_scan Optional check of legacy name and quota under the catalog lock.
	 * @return int|WP_Error New submission ID, original ID for a counted repeat QR, or failure.
	 */
	public static function create( $data, ?callable $allow_scan = null ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		try {
			return self::enqueue( $data, $allow_scan );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Report only a reference shared by the response and the event log.
	 *
	 * @param string $code Stable storage error code.
	 */
	public static function storage_failure( string $code = 'db_error' ): WP_Error {
		$reference = wp_generate_uuid4();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- No query, request or database diagnostic.
		error_log( '[ADC] Submission storage failure ' . $reference );
		return new WP_Error(
			$code,
			'Could not save the submission. Please try again.',
			array(
				'status'    => 500,
				'reference' => $reference,
			)
		);
	}

	/**
	 * Store a submission without exposing wpdb diagnostics.
	 *
	 * @param array         $data Submission.
	 * @param callable|null $allow_scan QR quota check.
	 * @return mixed
	 */
	private static function enqueue( $data, ?callable $allow_scan ) {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );

		$defaults = array(
			'type'            => 'strain',
			'source'          => 'user_submit',
			'data'            => array(),
			'submitter_name'  => '',
			'submitter_email' => '',
			'submitter_notes' => '',
			'testing_lab'     => '',
			'status'          => 'pending',
			'ip_address'      => '',
			'user_agent'      => '',
		);

		$data = wp_parse_args( $data, $defaults );

		// Check blacklist
		if ( ! empty( $data['ip_address'] ) ) {
			$blocked = self::is_blacklisted( 'ip', $data['ip_address'] );
			if ( $wpdb->last_error ) {
				return self::storage_failure();
			}
			if ( $blocked ) {
				return new WP_Error( 'blacklisted', 'Submissions from this IP address are not allowed.' );
			}
		}

		if ( ! empty( $data['submitter_email'] ) ) {
			$blocked = self::is_blacklisted( 'email', $data['submitter_email'] );
			if ( $wpdb->last_error ) {
				return self::storage_failure();
			}
			if ( $blocked ) {
				return new WP_Error( 'blacklisted', 'Submissions from this email address are not allowed.' );
			}
		}

		// Sanitize
		$insert_data = array(
			'type'            => in_array( $data['type'], array( 'strain', 'edible' ), true ) ? $data['type'] : 'strain',
			'source'          => in_array( $data['source'], array( 'user_submit', 'qr_scan', 'unknown' ), true ) ? $data['source'] : 'user_submit',
			'data'            => is_array( $data['data'] ) ? wp_json_encode( $data['data'] ) : $data['data'],
			'submitter_name'  => sanitize_text_field( $data['submitter_name'] ),
			'submitter_email' => sanitize_email( $data['submitter_email'] ),
			'submitter_notes' => sanitize_textarea_field( $data['submitter_notes'] ),
			'testing_lab'     => sanitize_text_field( $data['testing_lab'] ),
			'status'          => 'pending',
			'ip_address'      => sanitize_text_field( $data['ip_address'] ),
			'user_agent'      => sanitize_text_field( substr( $data['user_agent'] ?? '', 0, 500 ) ),
		);

		// Only the server supplies scan counts, including when data arrived as JSON.
		$payload = json_decode( (string) $insert_data['data'], true );
		if ( is_array( $payload ) && ( 'qr_scan' === $insert_data['source'] || array_key_exists( '_adc_qr_scans', $payload ) ) ) {
			unset( $payload['_adc_qr_scans'] );
			if ( 'qr_scan' === $insert_data['source'] ) {
				$payload['_adc_qr_scans'] = 1;
			}
			$insert_data['data'] = wp_json_encode( $payload );
		}
		if ( false === $insert_data['data'] ) {
			return new WP_Error( 'invalid_data', 'Could not encode submission data.', array( 'status' => 400 ) );
		}

		// Compare the same per-piece values as approval, preserving the original
		// payload. Legacy records without enough data still require manual review.
		$product = self::normalize_manual_data( $insert_data['type'], $payload );
		if ( $allow_scan && is_wp_error( $product ) ) {
			return $product;
		}
		$inserted = false;
		$id       = ADC_Catalog_Guard::with_lock(
			static function () use ( $table, $insert_data, $product, $allow_scan, &$inserted ) {
				global $wpdb;
				if ( ! is_wp_error( $product ) ) {
					$check = ADC_Catalog_Guard::check( $insert_data['type'], $product, null, true );
					if ( is_wp_error( $check ) ) {
						return $check;
					}
					if ( $allow_scan && ! $allow_scan() ) {
						return new WP_Error( 'scan_not_queued', 'This scan does not qualify for automatic submission.' );
					}
					$pending = self::find_pending( $insert_data['type'], $product, $insert_data['source'] );
					if ( is_wp_error( $pending ) ) {
						return $pending;
					}
					if ( $pending ) {
						if ( 'qr_scan' === $insert_data['source'] && 'qr_scan' === $pending['source'] ) {
							return self::count_repeat_scan( $pending );
						}
						return new WP_Error( 'duplicate_pending', 'This product is already awaiting review.', array( 'status' => 409 ) );
					}
				}
				$result = $wpdb->insert( $table, $insert_data );
				if ( false === $result ) {
					return new WP_Error( 'db_error' );
				}
				$inserted = true;
				return $wpdb->insert_id;
			},
			// Passive QR opens have no retry button. Serialize brief bursts.
			'qr_scan' === $insert_data['source']
		);

		if ( is_wp_error( $id ) && in_array( $id->get_error_code(), array( 'db_error', 'pending_lookup_failed', 'catalog_lookup_failed', 'catalog_lock_failed' ), true ) ) {
			return self::storage_failure( $id->get_error_code() );
		}

		// Release the catalog lock before invoking mail hooks.
		if ( $inserted ) {
			self::maybe_send_notification();
		}

		return $id;
	}

	/**
	 * Find a pending match under the catalog lock. Read in batches
	 * because the comparable fields live inside potentially large JSON payloads.
	 *
	 * @param string $type    Product type from the submission row.
	 * @param array  $product Normalized incoming product.
	 * @param string $source  Incoming submission source.
	 * @return array|WP_Error|null Matching row, failed lookup or no match.
	 */
	private static function find_pending( $type, $product, $source ) {
		global $wpdb;
		$table    = ADC_DB::table( 'submissions' );
		$identity = ADC_Catalog_Guard::submission_identity( $type, $product );
		$fallback = null;
		$cursor   = 0;
		$limit    = 100;
		do {
			$count = $wpdb->query(
				$wpdb->prepare(
					"SELECT id, source, data FROM $table WHERE status = 'pending' AND type = %s AND id > %d
					ORDER BY id LIMIT %d FOR UPDATE",
					$type,
					$cursor,
					$limit
				)
			);
			if ( false === $count || count( $wpdb->last_result ) !== $count ) {
				return new WP_Error( 'pending_lookup_failed', 'Could not check pending submissions. Please try again.' );
			}
			foreach ( $wpdb->last_result as $row ) {
				// A query filter can repeat a page. Never loop or insert on a partial read.
				if ( ! isset( $row->id, $row->data ) || (int) $row->id <= $cursor ) {
					return new WP_Error( 'pending_lookup_failed', 'Could not check pending submissions. Please try again.' );
				}
				$cursor = (int) $row->id;
				$saved  = self::normalize_manual_data( $type, json_decode( $row->data, true ) );
				if ( is_wp_error( $saved ) || ADC_Catalog_Guard::submission_identity( $type, $saved ) !== $identity ) {
					continue;
				}
				// Historical duplicates can predate this guard. Count a scan on
				// the oldest QR copy, even if a manual match came in first.
				if ( 'qr_scan' !== $source || 'qr_scan' === $row->source ) {
					return (array) $row;
				}
				$fallback ??= (array) $row;
			}
		} while ( $limit === $count );
		return $fallback;
	}

	/**
	 * Older QR submissions represent one scan even without a counter.
	 *
	 * @param array $submission Submission row with JSON data.
	 * @return int Number of scans, or zero for other sources.
	 */
	public static function qr_scan_count( array $submission ): int {
		if ( 'qr_scan' !== ( $submission['source'] ?? null ) ) {
			return 0;
		}
		$count = json_decode( $submission['data'] ?? '', true )['_adc_qr_scans'] ?? null;
		return is_int( $count ) && $count > 0 ? $count : 1;
	}

	/**
	 * Record a repeat without storing anything from the new visitor.
	 *
	 * @param array $pending Matching pending QR row under the catalog lock.
	 * @return int|WP_Error Original submission ID or storage failure.
	 */
	private static function count_repeat_scan( $pending ) {
		global $wpdb;
		$payload = json_decode( $pending['data'] );
		$count   = self::qr_scan_count( $pending );
		if ( ! is_object( $payload ) || PHP_INT_MAX === $count ) {
			return new WP_Error( 'db_error', 'Could not update the stored scan count.' );
		}
		$payload->_adc_qr_scans = $count + 1;
		$json                   = wp_json_encode( $payload );
		// A moderator can still reject or delete the row between statements.
		if ( false === $json || 1 !== $wpdb->update(
			ADC_DB::table( 'submissions' ),
			array( 'data' => $json ),
			array(
				'id'     => $pending['id'],
				'status' => 'pending',
				'source' => 'qr_scan',
				'data'   => $pending['data'],
			)
		) ) {
			return new WP_Error( 'db_error', 'Could not update the scan count. Please try again.' );
		}
		return (int) $pending['id'];
	}

	/**
	 * Check the unsigned integer storage contract before model sanitization.
	 * Integer-valued JSON numbers and decimal strings with zero fractional
	 * parts are equivalent. Never truncate a fraction or flip a negative.
	 *
	 * @param mixed $value Submitted number.
	 * @return bool
	 */
	private static function is_whole_number( $value ) {
		if ( is_string( $value ) && ! preg_match( '/^[0-9]+(?:\.0+)?$/D', trim( $value ) ) ) {
			return false;
		}
		return is_numeric( $value ) && $value >= 0 && $value <= min( PHP_INT_MAX, 4294967295 )
			&& floor( (float) $value ) === (float) $value;
	}

	/**
	 * Validate incoming manual submissions and recheck queued data on read.
	 *
	 * Both producers already send whole mcg per piece for edibles. Only the
	 * package count key differs. Neither total_mg nor a missing count tells
	 * us how many pieces were in a package.
	 *
	 * @param string $type Product type.
	 * @param mixed  $data Decoded product data.
	 * @return array|WP_Error Normalized copy, leaving stored submissions intact.
	 */
	public static function normalize_manual_data( $type, $data ) {
		$status = array( 'status' => 400 );
		if ( ! is_array( $data ) || ! is_string( $data['name'] ?? null ) || '' === trim( $data['name'] ) ) {
			return new WP_Error( 'validation_error', 'A product name is required.', $status );
		}

		$total = 0;
		foreach ( ADC_Constants::COMPOUND_LABELS as $key => $label ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( ! self::is_whole_number( $data[ $key ] ) ) {
				return new WP_Error( 'validation_error', $label . ' must be a nonnegative whole number of mcg.', $status );
			}
			$data[ $key ] = (int) $data[ $key ];
			$total       += $data[ $key ];
		}
		if ( empty( $data['psilocybin'] ) && empty( $data['psilocin'] ) ) {
			return new WP_Error( 'validation_error', 'A positive psilocybin or psilocin value is required.', $status );
		}
		if ( 'edible' !== $type ) {
			return $data;
		}

		$pieces = null;
		foreach ( array( 'pieces_per_package', 'piecesPerPackage' ) as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( ! self::is_whole_number( $data[ $key ] ) || $data[ $key ] < 1 ) {
				return new WP_Error( 'validation_error', 'Pieces per package must be a positive whole number.', $status );
			}
			if ( null !== $pieces && (int) $data[ $key ] !== $pieces ) {
				return new WP_Error( 'validation_error', 'Conflicting piece counts. Verify the package size before approval.', $status );
			}
			$pieces = (int) $data[ $key ];
		}
		if ( null === $pieces ) {
			return new WP_Error( 'validation_error', 'Pieces per package is required.', $status );
		}
		// The model stores the sum of all per-piece compounds in an unsigned INT.
		if ( ! self::is_whole_number( $total ) ) {
			return new WP_Error( 'validation_error', 'Combined compound values exceed the storage limit.', $status );
		}
		unset( $data['piecesPerPackage'] );
		$data['pieces_per_package'] = $pieces;
		return $data;
	}

	/**
	 * Detect caller-owned work before START TRANSACTION can implicitly commit it.
	 * MySQL has no portable @@in_transaction variable. SET TRANSACTION applies to
	 * just the next transaction and fails with 1568 inside an explicit one.
	 *
	 * @return bool|WP_Error True for a caller transaction, false for standalone.
	 */
	private static function has_outer_transaction() {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SHOW SESSION VARIABLES WHERE Variable_name IN ('autocommit', 'transaction_read_only', 'tx_read_only')",
			ARRAY_A
		);
		$mode = array_column( $rows, 'Value', 'Variable_name' );
		if ( 'OFF' === ( $mode['autocommit'] ?? null ) ) {
			return true;
		}
		// Do not override a read-only session. The variable name changed in MySQL 5.7.
		if ( 'ON' !== ( $mode['autocommit'] ?? null ) || 'OFF' !== ( $mode['transaction_read_only'] ?? $mode['tx_read_only'] ?? null ) ) {
			return new WP_Error( 'transaction_failed', 'Could not confirm writable transaction settings.' );
		}

		$suppressed = $wpdb->suppress_errors();
		try {
			if ( false !== $wpdb->query( 'SET TRANSACTION READ WRITE' ) ) {
				return false;
			}
			$connection = $wpdb->dbh;
			if ( $connection instanceof mysqli && 1568 === $connection->errno ) {
				return true;
			}
			return new WP_Error( 'transaction_failed', 'Could not determine the current transaction state.' );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Approve a pending submission. If called inside another transaction, its
	 * owner must clear the model cache after committing that transaction.
	 *
	 * @param int    $id          Submission ID.
	 * @param string $admin_notes Optional. Admin notes for the review.
	 * @return int|WP_Error New strain/edible ID on success, WP_Error on failure.
	 */
	public static function approve( $id, $admin_notes = '' ) {
		return ADC_Catalog_Guard::with_lock( static fn() => self::approve_transaction( $id, $admin_notes ) );
	}

	/**
	 * Keep the catalog lock until the approval has committed or rolled back.
	 *
	 * @param int    $id          Submission ID.
	 * @param string $admin_notes Review notes.
	 * @return int|WP_Error Product ID or approval failure.
	 */
	private static function approve_transaction( $id, $admin_notes ) {
		global $wpdb;
		$connection = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		$nested     = self::has_outer_transaction();
		if ( is_wp_error( $nested ) ) {
			return $nested;
		}
		$point = wp_unique_id( 'adc_approval_' );
		if ( ! $connection || false === $wpdb->query( $nested ? "SAVEPOINT $point" : 'START TRANSACTION' ) ) {
			return new WP_Error( 'transaction_failed', 'Could not start the approval transaction.' );
		}

		try {
			$result = self::write_approval( $id, $admin_notes, $connection );
			if ( ! is_wp_error( $result ) && false === $wpdb->query( $nested ? "RELEASE SAVEPOINT $point" : 'COMMIT' ) ) {
				$result = new WP_Error( 'commit_failed', 'Could not confirm approval. Verify the submission and catalog before retrying.' );
			}
		} catch ( Throwable $exception ) {
			$result = new WP_Error( 'approval_failed', 'Unexpected error during approval.' );
		}
		if ( is_wp_error( $result ) ) {
			if ( false === $wpdb->query( $nested ? "ROLLBACK TO SAVEPOINT $point" : 'ROLLBACK' ) ) {
				return new WP_Error( 'rollback_failed', 'Could not confirm rollback. Verify the submission and catalog before retrying.' );
			}
			if ( $nested ) {
				$wpdb->query( "RELEASE SAVEPOINT $point" );
			}
			return $result;
		}

		// wpdb can replay COMMIT on a fresh connection after losing the first.
		if ( $connection !== (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) ) {
			return new WP_Error( 'commit_failed', 'Connection changed. Verify the submission and catalog before retrying.' );
		}
		if ( ! $nested ) {
			$result['model']::clear_cache();
		}
		return $result['id'];
	}

	/**
	 * Revalidate the locked row, then write both sides without publishing caches.
	 *
	 * @param int    $id          Submission ID.
	 * @param string $admin_notes Review notes.
	 * @param int    $connection  Connection owning the transaction.
	 * @return array|WP_Error Product ID and model, or failure.
	 */
	private static function write_approval( $id, $admin_notes, $connection ) {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );
		$count = $wpdb->query( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d FOR UPDATE", $id ) );
		if ( false === $count ) {
			return new WP_Error( 'lock_failed', 'Could not lock the submission.' );
		}
		if ( ! $count ) {
			return new WP_Error( 'not_found', 'Submission not found', array( 'status' => 404 ) );
		}
		$submission = (array) $wpdb->last_result[0];
		if ( 'pending' !== $submission['status'] ) {
			return new WP_Error( 'invalid_status', 'Submission is not pending', array( 'status' => 409 ) );
		}
		if ( ! in_array( $submission['type'], array( 'strain', 'edible' ), true ) ) {
			return new WP_Error( 'validation_error', 'Unknown submission type.', array( 'status' => 400 ) );
		}
		$data = self::normalize_manual_data( $submission['type'], json_decode( $submission['data'], true ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		// Match public intake even when a legacy payload includes a classification.
		// Keep the original data for saving and show reviewers inactive codes too.
		$comparison = $data;
		unset( $comparison['category'], $comparison['product_type'] );
		$check = ADC_Catalog_Guard::check( $submission['type'], $comparison );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$data['category'] = 'community';
		$data['notes']    = '';

		$model   = 'strain' === $submission['type'] ? ADC_Strains::class : ADC_Edibles::class;
		$catalog = ADC_DB::table( $submission['type'] . 's' );
		$fields  = $model::prepare_for_save( $data );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		// The locking read and model's short-code check have opened both tables.
		foreach ( array( $table, $catalog ) as $name ) {
			$found = $wpdb->query(
				$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name )
			);
			if ( 1 !== $found || 'InnoDB' !== ( $wpdb->last_result[0]->ENGINE ?? null ) ) {
				return new WP_Error( 'unsupported_engine', 'Approval requires both the queue and the catalog to use InnoDB.' );
			}
		}

		// Preserve wpdb::insert() and update() text checks in the guarded SQL.
		$admin_notes = sanitize_textarea_field( $admin_notes );
		if ( $admin_notes !== $wpdb->strip_invalid_text_for_column( $table, 'admin_notes', $admin_notes ) ) {
			return new WP_Error( 'validation_error', 'Review notes do not fit the submission record.', array( 'status' => 400 ) );
		}

		// wpdb can retry a statement on a new connection outside our transaction.
		// Guard both writes in SQL. Only the model supplies the column names.
		$columns = implode( ', ', array_keys( $fields ) );
		$select  = array();
		$values  = array();
		foreach ( $fields as $column => $value ) {
			if ( is_string( $value ) && $value !== $wpdb->strip_invalid_text_for_column( $catalog, $column, $value ) ) {
				return new WP_Error( 'validation_error', 'Product text does not fit the catalog record.', array( 'status' => 400 ) );
			}
			if ( null === $value ) {
				$select[] = 'NULL';
			} else {
				$select[] = is_int( $value ) ? '%d' : '%s';
				$values[] = $value;
			}
		}
		$select   = implode( ', ', $select );
		$values[] = $connection;
		$insert   = $wpdb->prepare( "INSERT INTO $catalog ($columns) SELECT $select FROM DUAL WHERE CONNECTION_ID() = %d", $values );
		if ( 1 !== $wpdb->query( $insert ) || ! $wpdb->insert_id ) {
			return new WP_Error( 'db_error', 'Could not save the catalog product.' );
		}
		$product_id = (int) $wpdb->insert_id;
		$reviewed   = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET status = 'approved', admin_notes = %s, reviewed_by = %d, reviewed_at = %s
				 WHERE id = %d AND status = 'pending' AND CONNECTION_ID() = %d",
				$admin_notes,
				get_current_user_id(),
				current_time( 'mysql' ),
				$id,
				$connection
			)
		);
		if ( 1 !== $reviewed ) {
			return new WP_Error( 'db_error', 'Could not record the approval.' );
		}
		return array(
			'id'    => $product_id,
			'model' => $model,
		);
	}

	/**
	 * Reject only a pending submission, even if another reviewer just acted.
	 *
	 * @param int    $id          Submission ID.
	 * @param string $admin_notes Optional. Admin notes for the rejection.
	 * @return bool|WP_Error True on success, false on DB failure, WP_Error if missing or already decided.
	 */
	public static function reject( $id, $admin_notes = '' ) {
		global $wpdb;
		$result = $wpdb->update(
			ADC_DB::table( 'submissions' ),
			array(
				'status'      => 'rejected',
				'admin_notes' => sanitize_textarea_field( $admin_notes ),
				'reviewed_by' => get_current_user_id(),
				'reviewed_at' => current_time( 'mysql' ),
			),
			array(
				'id'     => $id,
				'status' => 'pending',
			)
		);

		if ( 0 === $result ) {
			if ( ! self::get( $id ) ) {
				return new WP_Error( 'not_found', 'Submission not found', array( 'status' => 404 ) );
			}
			return new WP_Error( 'invalid_status', 'Submission is not pending', array( 'status' => 409 ) );
		}
		return 1 === $result;
	}

	/**
	 * Delete a submission
	 *
	 * @param int $id Submission ID.
	 * @return bool True on success, false on failure.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$table = ADC_DB::table( 'submissions' );

		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		return false !== $result;
	}

	/**
	 * Bulk approve submissions
	 *
	 * @param array $ids Array of submission IDs to approve.
	 * @return array Success and failure counts, plus duplicate messages keyed by submission ID when present.
	 */
	public static function bulk_approve( $ids ) {
		$results = array(
			'success' => 0,
			'failed'  => 0,
		);

		foreach ( $ids as $id ) {
			$id     = intval( $id );
			$result = self::approve( $id );
			if ( is_wp_error( $result ) ) {
				if ( 'rollback_failed' === $result->get_error_code() ) {
					// The connection may still hold uncommitted changes.
					$results['failed'] = count( $ids ) - $results['success'];
					break;
				}
				if ( 'duplicate_product' === $result->get_error_code() ) {
					$results['duplicates'][ $id ] = $result->get_error_message();
				}
				++$results['failed'];
			} else {
				++$results['success'];
			}
		}

		return $results;
	}

	/**
	 * Bulk reject submissions
	 *
	 * @param array $ids Array of submission IDs to reject.
	 * @return array Associative array with success and failed counts.
	 */
	public static function bulk_reject( $ids ) {
		$results = array(
			'success' => 0,
			'failed'  => 0,
		);

		foreach ( $ids as $id ) {
			$result = self::reject( intval( $id ) );
			if ( true === $result ) {
				++$results['success'];
			} else {
				++$results['failed'];
			}
		}

		return $results;
	}

	/**
	 * Bulk delete submissions
	 *
	 * @param array $ids Array of submission IDs to delete.
	 * @return array Associative array with success and failed counts.
	 */
	public static function bulk_delete( $ids ) {
		$results = array(
			'success' => 0,
			'failed'  => 0,
		);

		foreach ( $ids as $id ) {
			$result = self::delete( intval( $id ) );
			if ( $result ) {
				++$results['success'];
			} else {
				++$results['failed'];
			}
		}

		return $results;
	}

	// =========================================================================
	// BLACKLIST METHODS
	// =========================================================================

	/**
	 * Check if IP or email is blacklisted
	 *
	 * @param string $type  Blacklist type, e.g. 'ip' or 'email'.
	 * @param string $value The IP address or email to check.
	 * @return bool True if blacklisted, false otherwise.
	 */
	public static function is_blacklisted( $type, $value ) {
		global $wpdb;
		$table = ADC_DB::table( 'blacklist' );

		// Check if table exists
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}

		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table WHERE type = %s AND value = %s AND is_active = 1",
				$type,
				strtolower( trim( $value ) )
			)
		);

		return intval( $count ) > 0;
	}

	/**
	 * Add to blacklist
	 *
	 * @param string $type   Blacklist type, e.g. 'ip' or 'email'.
	 * @param string $value  The IP address or email to blacklist.
	 * @param string $reason Optional. Reason for blacklisting.
	 * @return int|false Inserted row ID on success, false on failure.
	 */
	public static function add_to_blacklist( $type, $value, $reason = '' ) {
		global $wpdb;
		$table = ADC_DB::table( 'blacklist' );

		$result = $wpdb->insert(
			$table,
			array(
				'type'       => $type,
				'value'      => strtolower( trim( $value ) ),
				'reason'     => sanitize_textarea_field( $reason ),
				'created_by' => get_current_user_id(),
				'is_active'  => 1,
			)
		);

		return false !== $result ? $wpdb->insert_id : false;
	}

	/**
	 * Remove from blacklist
	 *
	 * @param int $id Blacklist entry ID.
	 * @return bool True on success, false on failure.
	 */
	public static function remove_from_blacklist( $id ) {
		global $wpdb;
		$table = ADC_DB::table( 'blacklist' );

		$result = $wpdb->delete( $table, array( 'id' => intval( $id ) ) );

		return false !== $result;
	}

	/**
	 * Get all blacklist entries
	 *
	 * @param string|null $type Optional. Filter by blacklist type, e.g. 'ip' or 'email'.
	 * @return array Array of blacklist entry rows.
	 */
	public static function get_blacklist( $type = null ) {
		global $wpdb;
		$table = ADC_DB::table( 'blacklist' );

		// Check if table exists
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array();
		}

		if ( $type ) {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM $table WHERE type = %s ORDER BY created_at DESC",
					$type
				),
				ARRAY_A
			);
		} else {
			$results = $wpdb->get_results(
				"SELECT * FROM $table ORDER BY type, created_at DESC",
				ARRAY_A
			);
		}

		return $results ?: array();
	}

	/**
	 * Block submitter (add IP and/or email to blacklist)
	 *
	 * @param int    $submission_id Submission ID to look up the submitter.
	 * @param bool   $block_ip      Optional. Whether to block the submitter's IP address.
	 * @param bool   $block_email   Optional. Whether to block the submitter's email address.
	 * @param string $reason        Optional. Reason for blocking.
	 * @return array|false Array of blocked types on success, false if submission not found.
	 */
	public static function block_submitter( $submission_id, $block_ip = true, $block_email = true, $reason = '' ) {
		$submission = self::get( $submission_id );
		if ( ! $submission ) {
			return false;
		}

		$blocked = array();

		if ( $block_ip && ! empty( $submission['ip_address'] ) ) {
			$result = self::add_to_blacklist( 'ip', $submission['ip_address'], $reason );
			if ( $result ) {
				$blocked[] = 'ip';
			}
		}

		if ( $block_email && ! empty( $submission['submitter_email'] ) ) {
			$result = self::add_to_blacklist( 'email', $submission['submitter_email'], $reason );
			if ( $result ) {
				$blocked[] = 'email';
			}
		}

		return $blocked;
	}

	/**
	 * Send notification email for new submission
	 *
	 * @return void
	 */
	private static function maybe_send_notification() {
		$email = ADC_DB::get_setting( 'submission_notification_email', '' );

		if ( empty( $email ) || ! is_email( $email ) ) {
			return;
		}

		wp_mail( $email, '[Dosage Calculator] New submission', 'Review the pending queue: ' . admin_url( 'admin.php?page=dosage-calculator-submissions' ) );
	}

	/**
	 * Format submission for API response
	 *
	 * @param array $submission Submission row from the database.
	 * @return array Formatted submission data for API output.
	 */
	public static function format_for_api( $submission ) {
		return array(
			'id'             => intval( $submission['id'] ),
			'type'           => $submission['type'],
			'source'         => $submission['source'],
			'data'           => json_decode( $submission['data'], true ),
			'submitterName'  => $submission['submitter_name'] ?? '',
			'submitterEmail' => $submission['submitter_email'],
			'submitterNotes' => $submission['submitter_notes'] ?? '',
			'testingLab'     => $submission['testing_lab'],
			'status'         => $submission['status'],
			'adminNotes'     => $submission['admin_notes'],
			'createdAt'      => $submission['created_at'],
			'reviewedAt'     => $submission['reviewed_at'],
			'ipAddress'      => $submission['ip_address'],
		);
	}
}
