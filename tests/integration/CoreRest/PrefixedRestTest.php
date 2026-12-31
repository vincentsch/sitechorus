<?php
/**
 * Core REST requests under an edition prefix.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\CoreRest;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;
use WP_REST_Response;

final class PrefixedRestTest extends RequestsTestCase {

	private int $en_post;
	private int $en_category;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();

		$this->en_post = $this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->post_in( 'de', array( 'post_title' => 'Roggenbrot' ) );
		$this->en_category = $this->term_in( 'en', 'category', array( 'name' => 'Baking' ) );
		$this->term_in( 'de', 'category', array( 'name' => 'Backen' ) );
	}

	/**
	 * Dispatch a core REST request as if it arrived at an address.
	 *
	 * @param string              $address Request address (path and query).
	 * @param string              $method  Method.
	 * @param string              $route   Route.
	 * @param array<string,mixed> $params  Parameters.
	 */
	private function rest( string $address, string $method, string $route, array $params = array() ): WP_REST_Response {
		CurrentRequest::detect( 'example.org', $address );

		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Sorted values of a field in a REST list.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param string           $field    `title` or `name`.
	 * @return list<string>
	 */
	private function values( WP_REST_Response $response, string $field ): array {
		$this->assertSame( 200, $response->get_status() );

		$values = array();
		foreach ( $response->get_data() as $item ) {
			$value    = $item[ $field ];
			$values[] = is_array( $value ) ? $value['rendered'] : $value;
		}

		$values = array_values( array_diff( $values, array( 'Uncategorized' ) ) );
		sort( $values );

		return $values;
	}

	public function test_prefixed_lists_contain_only_the_edition(): void {
		$this->assertSame( array( 'Roggenbrot' ), $this->values( $this->rest( '/de/wp-json/wp/v2/posts', 'GET', '/wp/v2/posts' ), 'title' ) );
		$this->assertSame( array( 'Backen' ), $this->values( $this->rest( '/de/wp-json/wp/v2/categories', 'GET', '/wp/v2/categories', array( 'hide_empty' => false ) ), 'name' ) );
	}

	public function test_prefixed_rest_route_requests_behave_the_same(): void {
		$this->assertSame( array( 'Roggenbrot' ), $this->values( $this->rest( '/de/?rest_route=/wp/v2/posts', 'GET', '/wp/v2/posts' ), 'title' ) );
		$this->assertSame( array( 'Backen' ), $this->values( $this->rest( '/de/?rest_route=/wp/v2/categories', 'GET', '/wp/v2/categories', array( 'hide_empty' => false ) ), 'name' ) );
	}

	public function test_prefixed_lists_stay_in_the_edition_with_selectors(): void {
		foreach ( array( '/de/wp-json/wp/v2/categories', '/de/?rest_route=/wp/v2/categories' ) as $address ) {
			$this->assertSame(
				array(),
				$this->values(
					$this->rest(
						$address,
						'GET',
						'/wp/v2/categories',
						array(
							'include'    => array( $this->en_category ),
							'hide_empty' => false,
						)
					),
					'name'
				),
				$address
			);
			$this->assertSame(
				array(),
				$this->values(
					$this->rest(
						$address,
						'GET',
						'/wp/v2/categories',
						array(
							'slug'       => array( 'baking' ),
							'hide_empty' => false,
						)
					),
					'name'
				),
				$address
			);
		}

		$this->assertSame( array(), $this->values( $this->rest( '/de/wp-json/wp/v2/posts', 'GET', '/wp/v2/posts', array( 'include' => array( $this->en_post ) ) ), 'title' ) );
		$this->assertSame(
			array( 'Baking' ),
			$this->values(
				$this->rest(
					'/wp-json/wp/v2/categories',
					'GET',
					'/wp/v2/categories',
					array(
						'include'    => array( $this->en_category ),
						'hide_empty' => false,
					)
				),
				'name'
			)
		);
	}

	public function test_unprefixed_lists_stay_unfiltered(): void {
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $this->values( $this->rest( '/wp-json/wp/v2/posts', 'GET', '/wp/v2/posts' ), 'title' ) );
		$this->assertSame( array( 'Backen', 'Baking' ), $this->values( $this->rest( '/wp-json/wp/v2/categories', 'GET', '/wp/v2/categories', array( 'hide_empty' => false ) ), 'name' ) );
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $this->values( $this->rest( '/wp-json/wp/v2/posts?edition=de', 'GET', '/wp/v2/posts' ), 'title' ) );
	}

	public function test_prefixed_creates_assign_the_edition(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$post  = $this->rest(
			'/de/wp-json/wp/v2/posts',
			'POST',
			'/wp/v2/posts',
			array(
				'title'  => 'Apfelkuchen',
				'status' => 'publish',
			)
		);
		$term  = $this->rest( '/de/wp-json/wp/v2/categories', 'POST', '/wp/v2/categories', array( 'name' => 'Kuchen' ) );
		$mixed = $this->rest(
			'/de/wp-json/wp/v2/posts',
			'POST',
			'/wp/v2/posts',
			array(
				'title'      => 'Brezel',
				'status'     => 'publish',
				'categories' => array( $this->en_category ),
			)
		);
		$this->assertSame( array( $this->en_category ), wp_get_post_categories( (int) $mixed->get_data()['id'] ), 'Assigning a category of another language is a lookup, not a listing.' );

		$this->assertSame( 201, $post->get_status() );
		$this->assertSame( 201, $term->get_status() );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( (int) $post->get_data()['id'] ) ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( (int) $term->get_data()['id'] ) ) );
		$this->assertSame( 'de', $this->index_row( ObjectRef::post( (int) $post->get_data()['id'] ) )['edition'] ?? null );

		$plain = $this->rest(
			'/wp-json/wp/v2/posts',
			'POST',
			'/wp/v2/posts',
			array(
				'title'  => 'Apple cake',
				'status' => 'publish',
			)
		);
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( (int) $plain->get_data()['id'] ) ) );
	}
}
