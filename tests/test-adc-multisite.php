<?php
/**
 * BUG-014. Single-site fixtures never changed the active blog after warming ADC_DB.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/**
 * Exercise nested switches and restoration with distinct options and product rows.
 *
 * @group ms-required
 */
class Test_ADC_Multisite extends WP_UnitTestCase {

	/**
	 * The blog factory is only available in the multisite test environment.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->skipWithoutMultisite();
	}

	/**
	 * Check a partial settings update never copies fields from the previous site.
	 */
	public function test_settings_follow_nested_switches_and_restores(): void {
		$site_a = get_current_blog_id();
		$site_b = self::factory()->blog->create();
		$first  = array(
			'calculator_title' => 'Site A',
			'allow_submit'     => false,
		);
		$second = array(
			'calculator_title' => 'Site B',
			'allow_submit'     => true,
		);
		update_option( 'adc_settings', $first );
		update_blog_option( $site_b, 'adc_settings', $second );
		ADC_DB::invalidate_cache();
		$this->assertSame( $first, ADC_DB::get_settings() );

		switch_to_blog( $site_b );
		try {
			$this->assertSame( $second, ADC_DB::get_settings() );
			ADC_DB::update_settings( array( 'calculator_title' => 'Updated B' ) );
			$second['calculator_title'] = 'Updated B';
			$this->assertSame( $second, get_option( 'adc_settings' ) );
			switch_to_blog( $site_a );
			try {
				$this->assertSame( $first, ADC_DB::get_settings() );
			} finally {
				restore_current_blog();
			}
			$this->assertSame( $second, ADC_DB::get_settings() );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( $first, ADC_DB::get_settings() );
		$this->assertSame( $first, get_option( 'adc_settings' ) );
	}

	/**
	 * The same short code on two sites must address two independent records.
	 */
	public function test_model_reads_and_writes_follow_nested_switches_and_restores(): void {
		global $wpdb;
		$site_a  = get_current_blog_id();
		$site_b  = self::factory()->blog->create();
		$table_a = $wpdb->prefix . 'adc_strains';
		$table_b = $wpdb->get_blog_prefix( $site_b ) . 'adc_strains';

		// Only the primary site has the plugin tables from bootstrap.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Temporary site fixture.
		$wpdb->query( "CREATE TEMPORARY TABLE `$table_b` LIKE `$table_a`" );
		$record = array(
			'short_code' => 'MS-TEST',
			'name'       => 'Site A',
		);
		$wpdb->insert( $table_a, $record );
		$record['name'] = 'Site B';
		$wpdb->insert( $table_b, $record );
		$this->assertSame( 'Site A', ADC_Strains::get_by_code( 'MS-TEST' )['name'] );
		switch_to_blog( $site_b );
		try {
			$this->assertSame( $table_b, ADC_DB::table( 'strains' ) );
			$row = ADC_Strains::get_by_code( 'MS-TEST' );
			$this->assertSame( 'Site B', $row['name'] );
			$this->assertNotWPError( ADC_Strains::update( $row['id'], array( 'name' => 'Updated B' ) ) );
			switch_to_blog( $site_a );
			try {
				$this->assertSame( 'Site A', ADC_Strains::get_by_code( 'MS-TEST' )['name'] );
			} finally {
				restore_current_blog();
			}
			$this->assertSame( 'Updated B', ADC_Strains::get_by_code( 'MS-TEST' )['name'] );
		} finally {
			restore_current_blog();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drop only the temporary table.
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS `$table_b`" );
		}
		$this->assertSame( $table_a, ADC_DB::table( 'strains' ) );
		$this->assertSame( 'Site A', ADC_Strains::get_by_code( 'MS-TEST' )['name'] );
	}
}
