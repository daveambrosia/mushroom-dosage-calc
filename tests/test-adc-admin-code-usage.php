<?php
/**
 * IMP-008. QR failures and pending scans never exercised successful catalog links.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Check the shared desktop and mobile code cells on both admin lists. */
class Test_ADC_Admin_Code_Usage extends WP_UnitTestCase {
	/** Install catalog tables and load the admin callbacks on the public test bootstrap. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-code-usage.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-strains.php';
		require_once ADC_PLUGIN_DIR . 'admin/class-adc-admin-edibles.php';
	}

	/** Both lists use the same controls and access rules. */
	public static function catalogs(): array {
		return array( array( 'strain' ), array( 'edible' ) );
	}

	/**
	 * Capture a direct callback with unrelated request data.
	 *
	 * @param string $type Catalog type.
	 * @param array  $args Optional sorting arguments.
	 */
	private function render( string $type, array $args = array() ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Save the request globals for restoration.
		$original = array( $_GET, $_SERVER );
		ob_start();
		try {
			$_GET                   = $args + array( 'data' => 'PRIVATE' );
			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?data=PRIVATE';
			if ( 'strain' === $type ) {
				ADC_Admin_Strains::get_instance()->render_strains();
			} else {
				ADC_Admin_Edibles::get_instance()->render_edibles();
			}
			return html_entity_decode( ob_get_contents(), ENT_QUOTES, 'UTF-8' );
		} finally {
			ob_end_clean();
			list( $_GET, $_SERVER ) = $original;
		}
	}

	/**
	 * Extract only the fixture codes and their labels in display order.
	 *
	 * @param string $html Rendered catalog.
	 */
	private function code_cells( string $html ): array {
		preg_match_all( '~<td data-label="Code"[^>]*>(?:(?!</td>).)*?<code>IMP008-([A-Z])</code>(.*?)</td>~s', $html, $matches );
		return array_combine( $matches[1], array_map( 'wp_strip_all_tags', $matches[2] ) );
	}

	/**
	 * Show zeros and inactive history, keeping name order when counts tie.
	 *
	 * @dataProvider catalogs
	 * @param string $type Catalog type.
	 */
	public function test_imp008_opens_and_sorting( string $type ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$model = 'strain' === $type ? ADC_Strains::class : ADC_Edibles::class;
		$ids   = array();
		foreach ( array( 'D', 'C', 'B', 'A' ) as $letter ) {
			$ids[ $letter ] = $model::create(
				array(
					'name'       => 'Usage sample ' . $letter,
					'short_code' => 'IMP008-' . $letter,
					'psilocybin' => 500,
				)
			);
			$this->assertIsInt( $ids[ $letter ] );
		}

		$initial = $this->render( $type );
		$this->assertSame( array_fill_keys( array( 'A', 'B', 'C', 'D' ), '0 opens' ), $this->code_cells( $initial ) );
		$this->assertStringContainsString( 'reloads', $initial );
		$this->assertStringContainsString( 'page=dosage-calculator-' . $type . 's&orderby=opens', $initial );

		foreach ( array( 'D', 'C', 'B', 'D' ) as $letter ) {
			ADC_Short_Code_Usage::record( $type, 'IMP008-' . $letter );
		}
		$this->assertNotWPError( $model::update( $ids['B'], array( 'is_active' => 0 ) ) );
		$named  = $this->render( $type );
		$sorted = $this->render( $type, array( 'orderby' => 'opens' ) );
		$this->assertSame( array( 'A', 'B', 'C', 'D' ), array_keys( $this->code_cells( $named ) ) );
		$this->assertSame(
			array(
				'D' => '2 opens',
				'B' => '1 open',
				'C' => '1 open',
				'A' => '0 opens',
			),
			$this->code_cells( $sorted )
		);
		$this->assertStringContainsString( 'page=dosage-calculator-' . $type . 's"', $sorted );
		$this->assertStringNotContainsString( 'PRIVATE', $named . $sorted );
	}

	/**
	 * A direct callback must enforce the menu's capability.
	 *
	 * @dataProvider catalogs
	 * @param string $type Catalog type.
	 */
	public function test_imp008_subscriber_denied( string $type ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( WPDieException::class );
		$this->render( $type, array( 'orderby' => 'opens' ) );
	}
}
