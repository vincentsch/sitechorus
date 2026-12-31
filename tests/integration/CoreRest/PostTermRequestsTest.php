<?php
/**
 * Categories and tags of core REST for the post a request names.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\CoreRest;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\PostTermsFixture;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * What the block editor gets: the lists and new terms of a German post are
 * German, whatever the site's main language is.
 */
final class PostTermRequestsTest extends RequestsTestCase {

	use PostTermsFixture;

	private int $german;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		$this->add_hidden_french();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->german = $this->post_in( 'de' );
		wp_set_object_terms( $this->german, array(), 'category' );
	}

	/**
	 * Dispatch a core REST request.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Parameters.
	 */
	private function rest( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * The terms a collection lists, as `Name (language)`.
	 *
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Parameters.
	 * @return list<string>
	 */
	private function listed( string $route, array $params = array() ): array {
		$response = $this->rest( 'GET', $route, $params + array( 'per_page' => 100 ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( $response->get_headers()['X-WP-Total'], $response->get_data(), 'The total counts what is listed.' );

		return $this->named( array_column( $response->get_data(), 'id' ) );
	}

	public function test_lists_have_the_terms_of_the_posts_language(): void {
		$garden = $this->term( 'en', 'Garden', 'category' );
		$garten = $this->term( 'de', 'Garten', 'category' );
		$this->term( 'fr', 'Jardin', 'category' );
		$post = self::factory()->post->create();
		wp_set_object_terms( $post, array( $garden ), 'category' );
		$this->term( 'en', 'Tomatoes' );
		$this->term( 'de', 'Tomaten' );

		$params = array( 'sitechorus_post' => $this->german );
		$this->assertSame( array( 'Garten (de)' ), $this->listed( '/wp/v2/categories', $params ) );
		$this->assertSame( array( 'Tomaten (de)' ), $this->listed( '/wp/v2/tags', $params + array( 'search' => 'Tomat' ) ) );
		$this->assertSame( array( 'Garten (de)' ), $this->listed( '/wp/v2/Categories', $params ), 'WordPress matches routes without regard to case.' );

		// "Most used".
		$most = $params + array(
			'orderby'    => 'count',
			'order'      => 'desc',
			'hide_empty' => true,
		);
		$this->assertSame( array(), $this->listed( '/wp/v2/categories', $most ) );
		wp_set_object_terms( $this->german, array( $garten ), 'category' );
		$this->assertSame( array( 'Garten (de)' ), $this->listed( '/wp/v2/categories', $most ) );

		// The main language's posts have its own terms, and no request without a post changes.
		$this->assertSame( array( 'Garden (en)', 'Uncategorized (en)' ), $this->listed( '/wp/v2/categories', array( 'sitechorus_post' => $post ) ) );
		$this->assertSame( array( 'Garden (en)', 'Garten (de)', 'Jardin (fr)', 'Uncategorized (en)' ), $this->listed( '/wp/v2/categories' ) );
		$this->assert_nothing_entered();
	}

	public function test_a_term_of_another_language_the_post_has_is_listed_with_its_parents(): void {
		$plants = $this->term( 'en', 'Plants', 'category' );
		$fruit  = $this->term( 'en', 'Fruit', 'category', $plants );
		$berry  = $this->term( 'en', 'Berries', 'category', $fruit );
		$this->term( 'en', 'Tools', 'category' );
		$garten = $this->term( 'de', 'Garten', 'category' );
		$this->term( 'de', 'Beete', 'category', $garten );
		wp_set_object_terms( $this->german, array( $berry, $garten ), 'category' );
		$params = array( 'sitechorus_post' => $this->german );

		$this->assertSame( array( 'Beete (de)', 'Berries (en)', 'Fruit (en)', 'Garten (de)', 'Plants (en)' ), $this->listed( '/wp/v2/categories', $params ) );
		$this->assertSame( array( 'Berries (en)', 'Garten (de)' ), $this->listed( '/wp/v2/categories', $params + array( 'orderby' => 'count' ) + array( 'hide_empty' => true ) ), 'The most used terms are no tree.' );

		// Editors show the tags a post has by ID; a list to choose from has only the language's own.
		$tomato = $this->term( 'en', 'Tomato' );
		wp_set_object_terms( $this->german, array( $tomato ), 'post_tag' );
		$this->assertSame( array( 'Tomato (en)' ), $this->listed( '/wp/v2/tags', $params + array( 'include' => array( $tomato ) ) ) );
		$this->assertSame( array( 'Tomato (en)' ), $this->listed( '/wp/v2/tags', $params + array( 'post' => $this->german ) ) );
		$this->assertSame( array(), $this->listed( '/wp/v2/tags', $params + array( 'search' => 'Tomato' ) ) );

		// A German category below an English one keeps its place in the tree.
		wp_set_object_terms( $this->german, array(), 'category' );
		$this->term( 'de', 'Himbeeren', 'category', $berry );
		$this->assertSame( array( 'Beete (de)', 'Berries (en)', 'Fruit (en)', 'Garten (de)', 'Himbeeren (de)', 'Plants (en)' ), $this->listed( '/wp/v2/categories', $params ) );
	}

	public function test_a_new_term_gets_the_posts_language(): void {
		$english = $this->term( 'en', 'News' );
		$params  = array(
			'sitechorus_post' => $this->german,
			'name'            => 'News',
		);

		$made = $this->rest( 'POST', '/wp/v2/tags', $params );
		$this->assertSame( 201, $made->get_status() );
		$this->assertNotSame( $english, $made->get_data()['id'] );
		$this->assertSame( array( 'News (de)' ), $this->named( array( $made->get_data()['id'] ) ) );

		// Typed again, WordPress names the German one, which the editor then uses.
		$again = $this->rest( 'POST', '/wp/v2/tags', $params );
		$this->assertSame( 400, $again->get_status() );
		$this->assertSame( 'term_exists', $again->get_data()['code'] );
		$this->assertSame( $made->get_data()['id'], $again->get_data()['data']['term_id'] );

		$category = $this->rest( 'POST', '/wp/v2/categories', array( 'name' => 'Gemüse' ) + $params );
		$this->assertSame( array( 'Gemüse (de)' ), $this->named( array( $category->get_data()['id'] ) ) );
		$this->assert_nothing_entered();

		$other = $this->rest( 'POST', '/wp/v2/tags', array( 'name' => 'Weather' ) );
		$this->assertSame( array( 'Weather (en)' ), $this->named( array( $other->get_data()['id'] ) ), 'Another tool\'s request names no post.' );
	}

	public function test_lists_follow_the_post_to_another_language(): void {
		$this->term( 'en', 'Garden', 'category' );
		$this->term( 'de', 'Garten', 'category' );
		$post   = $this->post_in( 'en' );
		$params = array(
			'sitechorus_post' => $post,
			'search'          => 'Gar',
		);
		$this->assertSame( array( 'Garden (en)' ), $this->listed( '/wp/v2/categories', $params ) );

		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $post ), 'de' );
		$this->assertSame( array( 'Garten (de)' ), $this->listed( '/wp/v2/categories', $params ) );
	}

	public function test_a_market_offers_its_own_terms_only(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
			)
		);
		$this->term( 'de', 'Mühlen', 'category' );
		$this->term( 'de-at', 'Mühlen', 'category' );
		$austrian = $this->post_in( 'de-at' );
		wp_set_object_terms( $austrian, array(), 'category' );

		$this->assertSame( array( 'Mühlen (de-at)' ), $this->listed( '/wp/v2/categories', array( 'sitechorus_post' => $austrian ) ) );
		$this->assertSame( array( 'Mühlen (de)' ), $this->listed( '/wp/v2/categories', array( 'sitechorus_post' => $this->german ) ) );
	}

	public function test_the_post_counts_only_for_someone_who_may_edit_it(): void {
		$this->term( 'en', 'Garden', 'category' );
		$this->term( 'de', 'Garten', 'category' );
		$secret = $this->term( 'de', 'Geheim', 'category' );
		wp_set_object_terms( $this->german, array( $secret ), 'category' );
		$params = array( 'sitechorus_post' => $this->german );

		foreach ( array( '', 'subscriber', 'author' ) as $role ) {
			wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( $this->listed( '/wp/v2/categories' ), $this->listed( '/wp/v2/categories', $params ), "Role '$role' gets the answer it gets without the post." );
		}

		// An editor may edit it, and make categories.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'Garten (de)', 'Geheim (de)' ), $this->listed( '/wp/v2/categories', $params ) );
	}

	public function test_a_hidden_language_stays_hidden(): void {
		$this->term( 'en', 'Garden' );
		$this->term( 'fr', 'Jardin' );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$french = $this->post_in( 'fr', array( 'post_author' => $author ) );
		$params = array( 'sitechorus_post' => $french );
		$this->assertSame( array( 'Jardin (fr)' ), $this->listed( '/wp/v2/tags', $params ) );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'edit_post', $french ) );
		$this->assertSame( array( 'Garden (en)' ), $this->listed( '/wp/v2/tags', $params ), 'As without the post.' );
	}

	public function test_nothing_changes_where_nothing_is_translated(): void {
		register_taxonomy(
			'color',
			'post',
			array(
				'show_in_rest' => true,
				'public'       => false,
			)
		);
		register_post_type(
			'note',
			array(
				'show_in_rest' => true,
				'public'       => false,
				'taxonomies'   => array( 'post_tag' ),
			)
		);
		$this->reset_rest_server();
		$red = self::factory()->term->create(
			array(
				'taxonomy' => 'color',
				'name'     => 'Red',
			)
		);
		$this->term( 'en', 'Garden' );
		$this->term( 'de', 'Garten' );
		$note = self::factory()->post->create( array( 'post_type' => 'note' ) );

		$this->assertSame( array( $red ), array_column( $this->rest( 'GET', '/wp/v2/color', array( 'sitechorus_post' => $this->german ) )->get_data(), 'id' ) );
		$this->assertSame( array( 'Garden (en)', 'Garten (de)' ), $this->listed( '/wp/v2/tags', array( 'sitechorus_post' => $note ) ) );
		$this->assertSame( array( 'Garden (en)', 'Garten (de)' ), $this->listed( '/wp/v2/tags', array( 'sitechorus_post' => 'x' ) ) );
	}

	/**
	 * Routes of types registered in a test.
	 */
	private function reset_rest_server(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress makes the server again.
	}

	public function test_a_request_that_names_a_post_is_not_asked_for_a_language(): void {
		$asked = 0;
		add_filter(
			'sitechorus_rest_edition',
			static function () use ( &$asked ): string {
				++$asked;

				return 'fr';
			}
		);

		$made = $this->rest(
			'POST',
			'/wp/v2/tags',
			array(
				'sitechorus_post' => $this->german,
				'name'            => 'Kräuter',
			)
		);
		$this->assertSame( array( 'Kräuter (de)' ), $this->named( array( $made->get_data()['id'] ) ) );
		$this->assertSame( 0, $asked );

		$made = $this->rest( 'POST', '/wp/v2/tags', array( 'name' => 'Herbes' ) );
		$this->assertSame( array( 'Herbes (fr)' ), $this->named( array( $made->get_data()['id'] ) ) );
		$this->assertSame( 1, $asked );
		$this->assert_nothing_entered();
	}
}
