<?php
/**
 * The navigation post WordPress makes when a block theme has none.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Menus;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Post;
use WP_REST_Request;

/**
 * A block theme's header has a navigation block without a menu, and the
 * site a classic menu: the first request that renders the block (or asks
 * the block editor's route for it) makes WordPress write the navigation
 * post. German is live at `/de/`, French hidden at `/fr/`.
 */
final class NavigationFallbackTest extends RequestsTestCase {

	private int $menu;

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
		$this->add_hidden_french();

		$about = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_title' => 'About',
				'post_name'  => 'about',
			)
		);
		$this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_title' => 'Impressum',
				'post_name'  => 'impressum',
			)
		);

		$this->menu = (int) wp_create_nav_menu( 'Main menu' );
		wp_update_nav_menu_item(
			$this->menu,
			0,
			array(
				'menu-item-object-id' => $about,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
	}

	/**
	 * Requests that may be the first: address, whether it is a 404, and
	 * the role of who makes it.
	 *
	 * @return array<string,array{0:string,1:bool,2:string}>
	 */
	public static function first_requests(): array {
		return array(
			'home of a hidden language, for a visitor'  => array( '/fr/', true, '' ),
			'missing page under a hidden language'      => array( '/fr/contact/', true, '' ),
			'hidden language named by the URL argument' => array( '/?lang=fr', false, '' ),
			'hidden language, for an administrator'     => array( '/fr/', false, 'administrator' ),
			'missing page under a live language'        => array( '/de/nichts/', true, '' ),
			'page of a live language'                   => array( '/de/impressum/', false, '' ),
			'missing page of the main language'         => array( '/nothing/', true, '' ),
			'page of the main language'                 => array( '/about/', false, '' ),
			'REST under a hidden language'              => array( '/fr/wp-json/wp-block-editor/v1/navigation-fallback', false, 'administrator' ),
			'REST under a live language'                => array( '/de/wp-json/wp-block-editor/v1/navigation-fallback', false, 'administrator' ),
			'REST under a live language, plain address' => array( '/de/?rest_route=/wp-block-editor/v1/navigation-fallback', false, 'administrator' ),
			'REST under the main language'              => array( '/wp-json/wp-block-editor/v1/navigation-fallback', false, 'administrator' ),
		);
	}

	/**
	 * Whichever request comes first, WordPress makes one navigation post,
	 * in the main language, and every later request finds it.
	 *
	 * @dataProvider first_requests
	 *
	 * @param string $address   Address of the first request.
	 * @param bool   $not_found Whether it is a 404.
	 * @param string $role      Role of who makes it, empty for a visitor.
	 */
	public function test_the_first_request_makes_one_navigation_post_in_the_main_language( string $address, bool $not_found, string $role ): void {
		$this->make( $address, $not_found, $role );

		$made = $this->navigation_posts();
		$this->assertCount( 1, $made, 'The first request made one navigation post.' );
		$this->assertSame( 'Main menu', $made[0]->post_title );
		$this->assertSame( 'main-menu', $made[0]->post_name );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $made[0]->ID ) ) );

		foreach ( self::first_requests() as list( $other, $is_404, $as ) ) {
			$this->make( $other, $is_404, $as );
		}

		$this->assertSame( array( $made[0]->ID ), wp_list_pluck( $this->navigation_posts(), 'ID' ), 'Every other request found that one.' );
	}

	/**
	 * New objects get the request's language again once the navigation post
	 * is there, also after a REST request, where no block renders.
	 */
	public function test_later_objects_of_the_request_get_its_language_again(): void {
		$this->make( '/de/wp-json/wp-block-editor/v1/navigation-fallback', false, 'administrator' );
		$this->assertCount( 1, $this->navigation_posts() );
		$this->assertSame( 'de', EditionContext::for_new_object( new EditionRegistry() ) );

		$this->make( '/fr/', true, '' );
		$this->assertSame( 'fr', EditionContext::for_new_object( new EditionRegistry() ) );
	}

	/**
	 * Make a request that needs the navigation: a page whose header has a
	 * navigation block without a menu, or the block editor's REST route.
	 *
	 * @param string $address   Address.
	 * @param bool   $not_found Whether it is a 404.
	 * @param string $role      Role of who makes it, empty for a visitor.
	 */
	private function make( string $address, bool $not_found, string $role ): void {
		$this->as_role(
			$role,
			function () use ( $address, $not_found ): void {
				if ( str_contains( $address, 'navigation-fallback' ) ) {
					CurrentRequest::detect( 'example.org', $address );
					$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp-block-editor/v1/navigation-fallback' ) )->get_status(), $address );
					return;
				}

				$this->visit( 'http://example.org' . $address );
				$this->assertSame( $not_found, is_404(), $address );
				do_blocks( '<!-- wp:navigation {"overlayMenu":"never"} /-->' );
			}
		);
	}

	/**
	 * Every navigation post of the site, whatever its language.
	 *
	 * @return list<WP_Post>
	 */
	private function navigation_posts(): array {
		return get_posts(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
	}
}
