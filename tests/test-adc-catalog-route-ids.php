<?php
/**
 * BUG-029. Earlier catalog tests never dispatched edits with conflicting IDs.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Verify the URL identifies the product for admin writes and duplicate checks. */
class Test_ADC_Catalog_Route_IDs extends WP_UnitTestCase {

	/** Install plugin tables before the test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** Dispatch authorized requests through the registered REST routes. */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Seed two distinct products and return the original stored fields.
	 *
	 * @param string $model Catalog class.
	 * @return array Original and target rows.
	 */
	private function products( $model ): array {
		$rows = array();
		foreach ( array( 'A', 'B' ) as $batch ) {
			$id = $model::create(
				array(
					'name'         => 'Route fixture',
					'short_code'   => "ROUTE-029-$batch",
					'batch_number' => $batch,
					'psilocybin'   => 500,
				)
			);
			$this->assertIsInt( $id );
			$rows[] = $model::get( $id );
		}
		return $rows;
	}

	/**
	 * Cover both update methods and catalogs.
	 *
	 * @return array Route, model and HTTP method.
	 */
	public static function updates(): array {
		$cases = array();
		foreach ( array(
			'strains' => ADC_Strains::class,
			'edibles' => ADC_Edibles::class,
		) as $kind => $model ) {
			foreach ( array( 'PATCH', 'PUT' ) as $method ) {
				$cases[ "$kind $method" ] = array( $kind, $model, $method );
			}
		}
		return $cases;
	}

	/**
	 * Copying A onto B must compare against A, even when its ID is in the payload.
	 *
	 * @dataProvider updates
	 * @param string $kind   Catalog route.
	 * @param string $model  Catalog class.
	 * @param string $method HTTP method.
	 */
	public function test_bug029_copy_with_original_id_is_a_duplicate( $kind, $model, $method ): void {
		list( $original, $target ) = $this->products( $model );
		$request                   = new WP_REST_Request( $method, "/adc/v1/admin/$kind/{$target['id']}" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $original ) );
		$response = rest_do_request( $request );
		$this->assertSame( 409, $response->get_status() );
		$body = $response->get_data();
		$this->assertSame( 'duplicate_product', $body['code'] );
		$this->assertSame( $original['short_code'], $body['data']['short_code'] );
		$this->assertStringContainsString( $original['short_code'], $body['message'] );
		$this->assertSame( $original, $model::get( $original['id'] ) );
		$this->assertSame( $target, $model::get( $target['id'] ) );
	}

	/**
	 * Exercise the JSON and query parameters that can override the URL ID.
	 *
	 * @return array Catalog, model, method and conflicting ID source.
	 */
	public static function writes(): array {
		$methods                   = self::updates();
		$methods['strains DELETE'] = array( 'strains', ADC_Strains::class, 'DELETE' );
		$methods['edibles DELETE'] = array( 'edibles', ADC_Edibles::class, 'DELETE' );
		$cases                     = array();
		foreach ( $methods as $label => $params ) {
			foreach ( array( 'json', 'query' ) as $source ) {
				$cases[ "$label $source" ] = array( ...$params, $source );
			}
		}
		return $cases;
	}

	/**
	 * Successful edits and deletes affect only the URL product.
	 *
	 * @dataProvider writes
	 * @param string $kind   Catalog route.
	 * @param string $model  Catalog class.
	 * @param string $method HTTP method.
	 * @param string $source Conflicting ID source.
	 */
	public function test_bug029_only_the_url_product_changes( $kind, $model, $method, $source ): void {
		list( $original, $target ) = $this->products( $model );
		$request                   = new WP_REST_Request( $method, "/adc/v1/admin/$kind/{$target['id']}" );
		$data                      = 'DELETE' === $method ? array() : array( 'name' => 'Edited target' );
		if ( 'query' === $source ) {
			$request->set_query_params( array( 'id' => $original['id'] ) );
		} else {
			$data['id'] = $original['id'];
		}
		if ( $data ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $data ) );
		}

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertSame( $original, $model::get( $original['id'] ) );
		if ( 'DELETE' === $method ) {
			$this->assertNull( $model::get( $target['id'] ) );
			return;
		}
		$type = 'strains' === $kind ? 'strain' : 'edible';
		$this->assertSame( (int) $target['id'], $response->get_data()[ $type ]['id'] );
		$this->assertSame( 'Edited target', $model::get( $target['id'] )['name'] );
	}
}
