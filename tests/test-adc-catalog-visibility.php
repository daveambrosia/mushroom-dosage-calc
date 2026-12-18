<?php
/**
 * BUG-028. Earlier REST tests used active products and never switched viewers.
 *
 * @package Ambrosia_Dosage_Calculator
 */

/** Exercise public reads, administrator reads and HTTP revalidation together. */
class Test_ADC_Catalog_Visibility extends WP_UnitTestCase {

	/** Install plugin tables before the test transactions. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ADC_DB::init();
		ADC_Activator::activate();
	}

	/** The test runner resets filters between requests using the same REST server. */
	public function set_up(): void {
		parent::set_up();
		ADC_HTTP_Cache::init();
	}

	/**
	 * Exercise both catalog models.
	 *
	 * @return array Catalog routes and classes.
	 */
	public static function catalogs(): array {
		return array(
			'strains' => array( 'strains', ADC_Strains::class ),
			'edibles' => array( 'edibles', ADC_Edibles::class ),
		);
	}

	/**
	 * Use distinct products and a numeric short code for the hidden row.
	 *
	 * @param string $model  Catalog class.
	 * @param bool   $active Whether to publish the product.
	 * @return int Product ID.
	 */
	private function seed( $model, $active ): int {
		$id = $model::create(
			array(
				'short_code' => $active ? 'PUBLIC-028' : '280028',
				'name'       => $active ? 'VisibilityProbe public' : 'VisibilityProbe hidden',
				'psilocybin' => 500,
				'is_active'  => (int) $active,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Include the HTTP filter, which rest_do_request alone does not run.
	 *
	 * @param string $route  Path after the plugin namespace.
	 * @param array  $query  Query parameters.
	 * @param string $etag   Optional validator.
	 * @param string $method Request method.
	 * @return WP_REST_Response Filtered response.
	 */
	private function request( $route, $query = array(), $etag = '', $method = 'GET' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/adc/v1/' . $route );
		$request->set_query_params( $query );
		if ( $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );
	}

	/**
	 * Try both kinds of unprivileged viewer on each route.
	 *
	 * @return array Route and viewer combinations.
	 */
	public static function public_reads(): array {
		$cases = array();
		foreach ( self::catalogs() as $kind => $catalog ) {
			foreach ( array( 'anonymous', 'editor' ) as $viewer ) {
				foreach ( array( 'list', 'search', 'detail', 'lookup' ) as $path ) {
					$cases[ "$kind $viewer $path" ] = array( ...$catalog, $viewer, $path );
				}
			}
		}
		return $cases;
	}

	/**
	 * Compare the entire public response, including grouped rows and counts.
	 *
	 * @dataProvider public_reads
	 * @param string $kind   Catalog route.
	 * @param string $model  Catalog class.
	 * @param string $viewer User role or anonymous.
	 * @param string $path   Read operation.
	 */
	public function test_bug028_public_reads_hide_inactive( $kind, $model, $viewer, $path ): void {
		$active = $this->seed( $model, true );
		$this->seed( $model, false );
		wp_set_current_user( 'anonymous' === $viewer ? 0 : self::factory()->user->create( array( 'role' => $viewer ) ) );
		$params = array( 'include_inactive' => 'editor' === $viewer ? '1' : 'true' );
		if ( 'list' === $path || 'search' === $path ) {
			$query   = 'search' === $path ? array( 'search' => 'VisibilityProbe' ) : array();
			$default = $this->request( $kind, $query )->get_data();
			$this->assertContains( $active, array_column( $default[ $kind ], 'id' ) );
			$this->assertStringNotContainsString( 'VisibilityProbe hidden', wp_json_encode( $default ) );
			$this->assertSame( $default, $this->request( $kind, $query + $params )->get_data() );
			return;
		}

		$route   = 'lookup' === $path ? 'lookup' : $kind;
		$visible = $this->request( "$route/PUBLIC-028" )->get_data();
		$this->assertSame( $active, ( $visible['data'] ?? $visible )['id'] );
		$missing = $this->request( "$route/MISSING-028", $params );
		$hidden  = $this->request( "$route/280028", $params );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 404, $hidden->get_status() );
		$this->assertSame( $missing->get_data(), $hidden->get_data() );
	}

	/**
	 * The administrator can opt in without changing the default public list.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog route.
	 * @param string $model Catalog class.
	 */
	public function test_bug028_admin_list_never_populates_public_cache( $kind, $model ): void {
		$hidden = $this->seed( $model, false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$params = array( 'include_inactive' => '1' );
		$all    = $this->request( $kind, $params )->get_data();
		$this->assertContains( $hidden, array_column( $all[ $kind ], 'id' ) );
		$public = $this->request( $kind )->get_data();
		$this->assertNotContains( $hidden, array_column( $public[ $kind ], 'id' ) );
		wp_set_current_user( 0 );
		$this->assertSame( $public, $this->request( $kind )->get_data() );
		$this->assertSame( $public, $this->request( $kind, $params )->get_data() );
	}

	/** A hidden strain cannot mask an active edible with the same short code. */
	public function test_bug028_lookup_uses_first_visible_match(): void {
		$this->seed( ADC_Strains::class, false );
		$id = $this->seed( ADC_Edibles::class, true );
		// Reproduce a historical collision that new writes no longer permit.
		global $wpdb;
		$this->assertSame( 1, $wpdb->update( ADC_DB::table( 'edibles' ), array( 'short_code' => '280028' ), array( 'id' => $id ) ) );
		wp_set_current_user( 0 );
		$match = $this->request( 'lookup/280028' )->get_data();
		$this->assertSame( 'edible', $match['type'] );
		$this->assertSame( $id, $match['data']['id'] );
	}

	/**
	 * Admin responses cannot satisfy a public conditional request or be stored.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog route.
	 * @param string $model Catalog class.
	 */
	public function test_bug028_admin_headers( $kind, $model ): void {
		$this->seed( $model, false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( "$kind/280028", 'lookup/280028', $kind ) as $route ) {
			$params = $route === $kind ? array( 'include_inactive' => 'true' ) : array();
			foreach ( array( 'GET', 'HEAD' ) as $method ) {
				$response = $this->request( $route, $params, '*', $method );
				$this->assertSame( 200, $response->get_status(), "$method $route" );
				$this->assertStringContainsString( 'VisibilityProbe hidden', wp_json_encode( $response->get_data() ) );
				$headers = $response->get_headers();
				$this->assertArrayHasKey( 'Cache-Control', $headers );
				$this->assertStringContainsString( 'private', $headers['Cache-Control'] );
				$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
				$this->assertArrayNotHasKey( 'ETag', $headers );
			}
		}
	}

	/**
	 * Browsers must revalidate the list and short links after deactivation.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog route.
	 * @param string $model Catalog class.
	 */
	public function test_bug028_deactivation_invalidates_public_responses( $kind, $model ): void {
		$id = $this->seed( $model, true );
		wp_set_current_user( 0 );
		$tags = array();
		foreach ( array( $kind, "$kind/PUBLIC-028", 'lookup/PUBLIC-028' ) as $route ) {
			$response = $this->request( $route );
			$this->assertSame( 200, $response->get_status() );
			$headers = $response->get_headers();
			$this->assertArrayHasKey( 'ETag', $headers );
			$this->assertArrayHasKey( 'Cache-Control', $headers );
			$tags[ $route ] = $headers['ETag'];
			$this->assertStringContainsString( 'max-age=0', $headers['Cache-Control'] );
			$this->assertStringContainsString( 'must-revalidate', $headers['Cache-Control'] );
			$cached = $this->request( $route, array(), $tags[ $route ] );
			$this->assertSame( 304, $cached->get_status() );
			$this->assertArrayHasKey( 'Cache-Control', $cached->get_headers() );
			$this->assertSame( $headers['Cache-Control'], $cached->get_headers()['Cache-Control'] );
		}

		$this->assertIsInt( $model::update( $id, array( 'is_active' => 0 ) ) );
		foreach ( $tags as $route => $tag ) {
			$response = $this->request( $route, array(), $tag );
			$this->assertSame( $kind === $route ? 200 : 404, $response->get_status() );
			$this->assertStringNotContainsString( 'VisibilityProbe public', wp_json_encode( $response->get_data() ) );
		}
	}

	/**
	 * A writer with stale options can reuse the warmed model key even after the REST sweep.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog route.
	 * @param string $model Catalog class.
	 */
	public function test_bug028_stale_version_during_deactivation( $kind, $model ): void {
		$id = $this->seed( $model, true );
		wp_set_current_user( 0 );
		$version = (int) get_option( $model::CACHE_VERSION_KEY, 1 );
		$this->assertContains( $id, array_map( 'intval', array_column( $model::get_all(), 'id' ) ) );
		$this->assertContains( $id, array_column( $this->request( $kind )->get_data()[ $kind ], 'id' ) );

		$hook  = 'pre_option_' . $model::CACHE_VERSION_KEY;
		$stale = static fn() => $version - 1;
		add_filter( $hook, $stale );
		try {
			$this->assertSame( $id, $model::update( $id, array( 'is_active' => 0 ) ) );
		} finally {
			remove_filter( $hook, $stale );
		}

		$this->assertSame( 0, (int) $model::get( $id )['is_active'] );
		$this->assertNotContains( $id, array_column( $this->request( $kind )->get_data()[ $kind ], 'id' ) );
		$this->assertNotContains( $id, array_map( 'intval', array_column( $model::get_all(), 'id' ) ) );
	}

	/**
	 * An in-flight read can finish writing its transient after a deactivation.
	 *
	 * @dataProvider catalogs
	 * @param string $kind  Catalog route.
	 * @param string $model Catalog class.
	 */
	public function test_bug028_late_cache_write_cannot_republish_hidden_product( $kind, $model ): void {
		$id = $this->seed( $model, true );
		wp_set_current_user( 0 );
		$key = null;
		add_action(
			version_compare( get_bloginfo( 'version' ), '6.8', '<' ) ? 'setted_transient' : 'set_transient',
			static function ( $name ) use ( &$key, $kind ) {
				if ( str_starts_with( $name, "adc_rest_{$kind}_" ) ) {
					$key = $name;
				}
			}
		);
		$before = $this->request( $kind )->get_data();
		$this->assertContains( $id, array_column( $before[ $kind ], 'id' ) );
		$this->assertIsString( $key );
		$this->assertIsInt( $model::update( $id, array( 'is_active' => 0 ) ) );
		set_transient( $key, $before, 5 * MINUTE_IN_SECONDS );
		$after = $this->request( $kind )->get_data();
		$this->assertNotContains( $id, array_column( $after[ $kind ], 'id' ) );
	}
}
