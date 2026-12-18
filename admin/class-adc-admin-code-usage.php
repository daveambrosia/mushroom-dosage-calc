<?php
/**
 * Short code opens on the admin catalog lists.
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shared read-only usage display for strains and edibles. */
final class ADC_Admin_Code_Usage {
	/** Accept only the optional most-opened sort. */
	private static function by_opens(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list ordering.
		return isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) && 'opens' === sanitize_key( wp_unslash( $_GET['orderby'] ) );
	}

	/**
	 * Attach counts to this page's rows without modifying the cached catalog.
	 *
	 * @param string $type Product type, strain or edible.
	 * @return array Admin rows, including inactive products.
	 */
	public static function products( string $type ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view product usage.', 'ambrosia-dosage-calc' ), '', 403 );
		}

		$args   = array(
			'active_only' => false,
			'orderby'     => 'name',
		);
		$rows   = 'strain' === $type ? ADC_Strains::get_all( $args ) : ADC_Edibles::get_all( $args );
		$counts = ADC_Short_Code_Usage::counts( $type, array_column( $rows, 'short_code' ) );
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['opens'] = $counts[ $row['short_code'] ] ?? 0;
		}
		if ( self::by_opens() ) {
			// PHP 8's stable sort preserves the model's name order for ties.
			usort( $rows, static fn( $a, $b ) => $b['opens'] <=> $a['opens'] );
		}
		return $rows;
	}

	/**
	 * Keep the sort link above the table so it remains available on mobile.
	 *
	 * @param string $page Catalog admin page slug.
	 */
	public static function render_controls( string $page ): void {
		$url = admin_url( 'admin.php?page=' . $page );
		?>
		<p>
			<?php esc_html_e( 'Opens include repeat visits and reloads of valid short code links.', 'ambrosia-dosage-calc' ); ?>
			<?php if ( self::by_opens() ) : ?>
				<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Sort by name', 'ambrosia-dosage-calc' ); ?></a>
			<?php else : ?>
				<a href="<?php echo esc_url( add_query_arg( 'orderby', 'opens', $url ) ); ?>"><?php esc_html_e( 'Sort by most opens', 'ambrosia-dosage-calc' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Render the code and count together in the same responsive cell.
	 *
	 * @param array $row Admin product row.
	 */
	public static function render_cell( array $row ): void {
		$count = $row['opens'];
		/* translators: %s: localized number of successful short code link opens. */
		$label = sprintf( _n( '%s open', '%s opens', $count, 'ambrosia-dosage-calc' ), number_format_i18n( $count ) );
		?>
		<td data-label="<?php esc_attr_e( 'Code', 'ambrosia-dosage-calc' ); ?>" class="adc-code-column">
			<span class="adc-mobile-label"><?php esc_html_e( 'Code', 'ambrosia-dosage-calc' ); ?> </span>
			<code><?php echo esc_html( $row['short_code'] ); ?></code>
			<span class="adc-code-opens"><?php echo esc_html( $label ); ?></span>
		</td>
		<?php
	}
}
