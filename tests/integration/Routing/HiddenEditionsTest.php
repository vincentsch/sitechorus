<?php
/**
 * Hidden editions are invisible to visitors without access.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Query;
use WP_REST_Request;

final class HiddenEditionsTest extends RequestsTestCase {

	private int $fr_post;
	private int $fr_category;
	private int $de_post;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		$this->add_hidden_french();

		$this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->de_post     = $this->post_in( 'de', array( 'post_title' => 'Roggenbrot' ) );
		$this->fr_post     = $this->post_in(
			'fr',
			array(
				'post_title' => 'Pain de seigle',
				'post_name'  => 'pain-de-seigle',
			)
		);
		$this->fr_category = $this->term_in( 'fr', 'category', array( 'name' => 'Boulangerie' ) );
	}

	/**
	 * Roles without access, and the empty role for a logged-out visitor.
	 *
	 * @return array<string,array{string}>
	 */
	public static function visitors(): array {
		return array(
			'logged out' => array( '' ),
			'subscriber' => array( 'subscriber' ),
		);
	}

	/**
	 * @dataProvider visitors
	 */
	public function test_its_prefix_is_a_404( string $role ): void {
		$this->as_role(
			$role,
			function (): void {
				$this->assertNull( $this->request( 'http://example.org/fr/' ) );
				$this->assertTrue( is_404() );
				$this->assertSame( 'en', CurrentRequest::edition()->id );
				$this->assertSame( 'http://example.org/', home_url( '/' ) );

				$this->assertNull( $this->request( 'http://example.org/fr/pain-de-seigle/' ) );
				$this->assertTrue( is_404() );

				$this->assertNull( $this->request( 'http://example.org/fr/wp-json/wp/v2/posts' ) );
				$this->assertTrue( is_404() );
			}
		);
	}

	/**
	 * @dataProvider visitors
	 */
	public function test_its_objects_are_a_404_by_id_and_by_slug( string $role ): void {
		$this->as_role(
			$role,
			function (): void {
				$this->assertNull( $this->request( 'http://example.org/?p=' . $this->fr_post ) );
				$this->assertTrue( is_404() );

				$this->assertNull( $this->request( 'http://example.org/pain-de-seigle/' ) );
				$this->assertTrue( is_404() );

				$this->assertNull( $this->request( 'http://example.org/pain-de-seig/' ) );
				$this->assertTrue( is_404() );

				$this->assertNull( $this->request( 'http://example.org/?cat=' . $this->fr_category ) );
				$this->assertTrue( is_404() );
			}
		);
	}

	/**
	 * @dataProvider visitors
	 */
	public function test_its_objects_stay_out_of_queries_that_ask_for_them( string $role ): void {
		$this->as_role(
			$role,
			function (): void {
				$this->visit( 'http://example.org/' );

				$this->assertNotContains( 'Pain de seigle', wp_list_pluck( ( new WP_Query( array( 'edition' => 'all' ) ) )->posts, 'post_title' ) );
				$this->assertSame( array(), ( new WP_Query( array( 'edition' => 'fr' ) ) )->posts );
				$this->assertNotContains(
					'Boulangerie',
					get_terms(
						array(
							'taxonomy'   => 'category',
							'hide_empty' => false,
							'edition'    => 'all',
							'fields'     => 'names',
						)
					)
				);
			}
		);
	}

	/**
	 * @dataProvider visitors
	 */
	public function test_core_rest_leaves_it_out( string $role ): void {
		$this->as_role(
			$role,
			function (): void {
				foreach ( array( '/wp-json/', '/de/wp-json/' ) as $prefix ) {
					CurrentRequest::detect( 'example.org', $prefix . 'wp/v2/posts' );

					$single = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->fr_post ) );
					$this->assertSame( 404, $single->get_status(), $prefix );
					$this->assertSame( 'rest_post_invalid_id', $single->get_data()['code'] ?? null );

					$term = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/categories/' . $this->fr_category ) );
					$this->assertSame( 404, $term->get_status(), $prefix );

					$titles = wp_list_pluck( wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_data(), 'title' ), 'rendered' );
					$this->assertNotContains( 'Pain de seigle', $titles, $prefix );

					$request = new WP_REST_Request( 'GET', '/wp/v2/categories' );
					$request->set_param( 'hide_empty', false );
					$this->assertNotContains( 'Boulangerie', wp_list_pluck( rest_do_request( $request )->get_data(), 'name' ), $prefix );
				}
			}
		);
	}

	/**
	 * @dataProvider visitors
	 */
	public function test_core_rest_selectors_do_not_reach_it( string $role ): void {
		$this->as_role(
			$role,
			function (): void {
				$category_slug = get_term( $this->fr_category )->slug;

				foreach ( array( '/wp-json/', '/de/wp-json/', '/?rest_route=' ) as $prefix ) {
					CurrentRequest::detect( 'example.org', $prefix . 'wp/v2/categories' );

					foreach ( array(
						'include' => array( $this->fr_category ),
						'slug'    => array( $category_slug ),
					) as $param => $value ) {
						$request = new WP_REST_Request( 'GET', '/wp/v2/categories' );
						$request->set_param( $param, $value );
						$request->set_param( 'hide_empty', false );
						$response = rest_do_request( $request );

						$this->assertSame( 200, $response->get_status(), "{$prefix} {$param}" );
						$this->assertSame( array(), $response->get_data(), "{$prefix} {$param}" );
					}

					foreach ( array(
						'include' => array( $this->fr_post ),
						'slug'    => array( 'pain-de-seigle' ),
					) as $param => $value ) {
						$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
						$request->set_param( $param, $value );

						$this->assertSame( array(), rest_do_request( $request )->get_data(), "{$prefix} posts {$param}" );
					}
				}

				$this->visit( 'http://example.org/' );
				$this->assertSame(
					array(),
					get_terms(
						array(
							'taxonomy'   => 'category',
							'include'    => array( $this->fr_category ),
							'hide_empty' => false,
						)
					)
				);
				$this->assertFalse( get_term_by( 'slug', $category_slug, 'category' ) );
			}
		);
	}

	public function test_core_rest_selectors_reach_it_for_editors(): void {
		$this->as_role(
			'editor',
			function (): void {
				CurrentRequest::detect( 'example.org', '/wp-json/wp/v2/categories' );

				$request = new WP_REST_Request( 'GET', '/wp/v2/categories' );
				$request->set_param( 'include', array( $this->fr_category ) );
				$request->set_param( 'hide_empty', false );

				$this->assertSame( array( 'Boulangerie' ), wp_list_pluck( rest_do_request( $request )->get_data(), 'name' ) );
			}
		);
	}

	/**
	 * @dataProvider visitors
	 */
	public function test_comments_on_its_posts_stay_out_of_comment_lists( string $role ): void {
		self::factory()->comment->create(
			array(
				'comment_post_ID' => $this->fr_post,
				'comment_content' => 'Très bon',
			)
		);
		self::factory()->comment->create(
			array(
				'comment_post_ID' => $this->de_post,
				'comment_content' => 'Sehr gut',
			)
		);

		$this->as_role(
			$role,
			function (): void {
				$this->visit( 'http://example.org/comments/feed/' );

				$this->assertSame( array( 'Sehr gut' ), wp_list_pluck( get_comments(), 'comment_content' ) );
			}
		);

		$this->as_role(
			'editor',
			function (): void {
				$this->visit( 'http://example.org/comments/feed/' );

				$this->assertCount( 2, get_comments() );
			}
		);
	}

	public function test_core_sitemaps_list_none_of_its_addresses(): void {
		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();

		foreach ( array( '', 'editor' ) as $role ) {
			$this->as_role(
				$role,
				function (): void {
					$sitemaps = wp_sitemaps_get_server();
					$listed   = array();

					foreach ( array( 'http://example.org/', 'http://example.org/de/' ) as $home ) {
						$this->visit( $home . 'wp-sitemap.xml' );

						$posts  = wp_list_pluck( $sitemaps->registry->get_provider( 'posts' )->get_url_list( 1, 'post' ), 'loc' );
						$terms  = wp_list_pluck( $sitemaps->registry->get_provider( 'taxonomies' )->get_url_list( 1, 'category' ), 'loc' );
						$listed = array_merge( $listed, $posts, $terms );
					}

					// Each live edition's sitemap lists its own posts.
					$this->assertContains( 'http://example.org/de/roggenbrot/', $listed );
					$this->assertContains( 'http://example.org/rye-bread/', $listed );
					$this->assertNotContains( get_permalink( $this->fr_post ), $listed );
					foreach ( $listed as $loc ) {
						$this->assertStringNotContainsString( '/fr/', $loc );
					}

					// The hidden edition has none, also for people who may see it.
					$this->visit( 'http://example.org/fr/wp-sitemap.xml' );
					$this->assertTrue( is_404() );
				}
			);
		}
	}

	public function test_its_domain_is_a_404_for_visitors(): void {
		$this->set_address(
			'fr',
			array(
				'mode'   => 'domain',
				'domain' => 'example.fr',
			)
		);

		$this->assertNull( $this->request( 'http://example.fr/' ) );
		$this->assertTrue( is_404() );
		$this->assertSame( 'http://example.org/', home_url( '/' ) );

		$this->as_role(
			'editor',
			function (): void {
				$this->assertNull( $this->request( 'http://example.fr/pain-de-seigle/' ) );
				$this->assertSame( $this->fr_post, get_queried_object_id() );
			}
		);
	}

	public function test_editors_see_it(): void {
		$this->as_role(
			'editor',
			function (): void {
				$this->assertNull( $this->request( 'http://example.org/fr/' ) );
				$this->assertFalse( is_404() );
				$this->assertSame( 'fr', CurrentRequest::edition()->id );
				$this->assertSame( array( 'Pain de seigle' ), $this->main_query_titles() );

				$this->assertNull( $this->request( 'http://example.org/fr/pain-de-seigle/' ) );
				$this->assertSame( $this->fr_post, get_queried_object_id() );

				$redirect = $this->request( 'http://example.org/?p=' . $this->fr_post );
				$this->assertSame( 'http://example.org/fr/pain-de-seigle/', $redirect['location'] ?? null );

				CurrentRequest::detect( 'example.org', '/wp-json/wp/v2/posts' );
				$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->fr_post ) )->get_status() );
				$this->assertContains( 'Pain de seigle', wp_list_pluck( ( new WP_Query( array( 'edition' => 'all' ) ) )->posts, 'post_title' ) );
			}
		);
	}
}
