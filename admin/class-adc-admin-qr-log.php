<?php
/**
 * Read-only QR failure log.
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Display grouped failures without exposing the original requests. */
final class ADC_Admin_QR_Log {
	private const PER_PAGE = 20;

	/** Keep the log out of shared caches and browser storage. */
	public static function send_private_headers(): void {
		header( 'Cache-Control: private, no-store' );
	}

	/** Render the most recently seen groups first. */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view QR failures.', 'ambrosia-dosage-calc' ), '', 403 );
		}

		$entries = ADC_QR_Failure_Log::entries();
		$pages   = (int) ceil( count( $entries ) / self::PER_PAGE );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page selection.
		$page    = max( 1, min( $pages, absint( $_GET['paged'] ?? 1 ) ) );
		$rows    = array_slice( $entries, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$reasons = array(
			'inactive'        => __( 'Inactive product', 'ambrosia-dosage-calc' ),
			'missing'         => __( 'Code not found', 'ambrosia-dosage-calc' ),
			'wrong_type'      => __( 'Wrong product type', 'ambrosia-dosage-calc' ),
			'malformed'       => __( 'Malformed link', 'ambrosia-dosage-calc' ),
			'invalid_compact' => __( 'Invalid compact link', 'ambrosia-dosage-calc' ),
			'invalid_legacy'  => __( 'Invalid legacy link', 'ambrosia-dosage-calc' ),
		);
		$columns = array(
			'code'      => __( 'Short code', 'ambrosia-dosage-calc' ),
			'reason'    => __( 'Reason', 'ambrosia-dosage-calc' ),
			'count'     => __( 'Count', 'ambrosia-dosage-calc' ),
			'last_seen' => __( 'Last seen (site time)', 'ambrosia-dosage-calc' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'QR failures', 'ambrosia-dosage-calc' ); ?></h1>
			<p><?php esc_html_e( 'Counts include link opens and reloads. They do not measure unique people.', 'ambrosia-dosage-calc' ); ?></p>
			<p><?php esc_html_e( 'The log keeps up to 500 groups by short code and reason. Each group expires 90 days after its last failure.', 'ambrosia-dosage-calc' ); ?></p>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'No QR failures recorded.', 'ambrosia-dosage-calc' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<caption class="screen-reader-text"><?php esc_html_e( 'QR failures by short code and reason, most recent first', 'ambrosia-dosage-calc' ); ?></caption>
					<thead>
						<tr>
							<?php foreach ( $columns as $key => $label ) : ?>
								<th scope="col" class="<?php echo 'code' === $key ? 'column-primary' : ''; ?>"><?php echo esc_html( $label ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr class="is-expanded">
								<td class="column-primary">
									<?php if ( '' === $row['code'] ) : ?>
										<?php esc_html_e( 'No short code', 'ambrosia-dosage-calc' ); ?>
									<?php else : ?>
										<code><?php echo esc_html( $row['code'] ); ?></code>
									<?php endif; ?>
								</td>
								<td data-colname="<?php echo esc_attr( $columns['reason'] ); ?>"><?php echo esc_html( $reasons[ $row['reason'] ] ?? __( 'Unknown reason', 'ambrosia-dosage-calc' ) ); ?></td>
								<td data-colname="<?php echo esc_attr( $columns['count'] ); ?>"><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?></td>
								<td data-colname="<?php echo esc_attr( $columns['last_seen'] ); ?>"><?php echo esc_html( wp_date( $format, $row['last_seen'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $pages > 1 ) : ?>
					<?php $url = admin_url( 'admin.php?page=dosage-calculator-qr-log' ); ?>
					<nav class="tablenav bottom" aria-label="<?php esc_attr_e( 'QR failure pages', 'ambrosia-dosage-calc' ); ?>">
						<div class="tablenav-pages">
							<?php if ( $page > 1 ) : ?>
								<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $url ) ); ?>"><?php esc_html_e( 'Previous', 'ambrosia-dosage-calc' ); ?></a>
							<?php endif; ?>
							<?php
							/* translators: 1: current page, 2: number of pages. */
							echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'ambrosia-dosage-calc' ), $page, $pages ) );
							?>
							<?php if ( $page < $pages ) : ?>
								<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $url ) ); ?>"><?php esc_html_e( 'Next', 'ambrosia-dosage-calc' ); ?></a>
							<?php endif; ?>
						</div>
					</nav>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
