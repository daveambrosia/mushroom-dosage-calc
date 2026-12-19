<?php
/**
 * Create synthetic pages and products with wp eval-file on a disposable site.
 *
 * @package Ambrosia_Dosage_Calculator
 */

( defined( 'WP_CLI' ) && WP_CLI ) || exit;
$fixture_pages = array(
	'calculator'        => '[dosage_calculator]',
	'maker'             => '[dosage_calculator_qr_maker]',
	'legacy-maker'      => '[adc_maker_qr]',
	'edibles-default'   => '[dosage_calculator default_tab="edibles"]',
	'only-edibles'      => '[dosage_calculator show_mushrooms="false" default_tab="mushrooms"]',
	'only-mushrooms'    => '[dosage_calculator show_edibles="false" default_tab="edibles"]',
	'duplicates'        => '[dosage_calculator] [dosage_calculator show_edibles="false"] [dosage_calculator_qr_maker] [adc_maker_qr]',
	'brutal'            => '[dosage_calculator template="brutal"]',
	'neon'              => '[dosage_calculator template="neon"]',
	'local-only'        => '[dosage_calculator allow_submit="false"] [dosage_calculator_qr_maker allow_submit="false"]',
	'disabled'          => '[dosage_calculator allow_submit="true"] [dosage_calculator_qr_maker allow_submit="true"]',
	'reserved-defaults' => '[dosage_calculator default_strain="custom" default_edible="user-456"]',
);
foreach ( $fixture_pages as $slug => $content ) {
	$page_id = wp_insert_post(
		array(
			'post_title'   => ucfirst( $slug ),
			'post_name'    => $slug,
			'post_content' => $content,
			'post_type'    => 'page',
			'post_status'  => 'publish',
		),
		true
	);
	if ( is_wp_error( $page_id ) ) {
		WP_CLI::error( $page_id );
	}
	if ( 'calculator' === $slug ) {
		echo (int) $page_id;
	}
}
foreach ( array(
	'strain' => 'ADC_Strains',
	'edible' => 'ADC_Edibles',
) as $kind => $model ) {
	$created = $model::create(
		array(
			'name'       => 'Fixture ' . $kind,
			'short_code' => 'QA-' . strtoupper( $kind ),
			'psilocybin' => 4000,
			'psilocin'   => 500,
		)
	);
	if ( is_wp_error( $created ) ) {
		WP_CLI::error( $created );
	}
	// Printed codes can overlap with a key used by a visitor's browser.
	$codes = 'strain' === $kind ? array( 'scan-123', 'custom' ) : array( 'user-456' );
	foreach ( $codes as $code ) {
		$created = $model::create(
			array(
				'name'       => "Reserved $kind $code",
				'short_code' => $code,
				'psilocybin' => 7890,
			)
		);
		if ( is_wp_error( $created ) ) {
			WP_CLI::error( $created );
		}
	}
}

// Exercise scrolling in the server-rendered batch picker and exclude a retired code.
for ( $i = 0; $i <= 10; $i++ ) {
	$created = ADC_Edibles::create(
		array(
			'name'       => 'Sample bar ' . $i,
			'brand'      => 'North Farm',
			'short_code' => 'SAMPLE-' . $i,
			'psilocybin' => 1000 + $i,
			'is_active'  => 0 !== $i,
		)
	);
	if ( is_wp_error( $created ) ) {
		WP_CLI::error( $created );
	}
}
