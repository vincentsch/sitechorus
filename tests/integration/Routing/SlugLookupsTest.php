<?php
/**
 * Front-end lookups by slug and path prefer the request edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Routing\AddressResolver;
use SiteChorus\Tests\Support\RequestsTestCase;

final class SlugLookupsTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		$this->add_hidden_french();
	}

	/**
	 * A published post created in an edition.
	 *
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $args    Post fields.
	 * @return int
	 */
	private function create_in( string $edition, array $args ): int {
		return EditionContext::creating_in(
			$edition,
			fn (): int => self::factory()->post->create( $args + array( 'post_status' => 'publish' ) )
		);
	}

	public function test_posts_with_the_same_slug_resolve_per_edition(): void {
		$english = $this->create_in( 'en', array( 'post_name' => 'tomatoes' ) );
		$german  = $this->create_in( 'de', array( 'post_name' => 'tomatoes' ) );
		$french  = $this->create_in( 'fr', array( 'post_name' => 'tomatoes' ) );

		$this->assertNull( $this->request( 'http://example.org/tomatoes/' ) );
		$this->assertSame( $english, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/tomatoes/' ) );
		$this->assertSame( $german, get_queried_object_id() );

		$this->request( 'http://example.org/fr/tomatoes/' );
		$this->assertTrue( is_404(), 'A hidden edition stays a 404 for visitors.' );

		$this->as_role(
			'administrator',
			function () use ( $french ): void {
				$this->assertNull( $this->request( 'http://example.org/fr/tomatoes/' ) );
				$this->assertSame( $french, get_queried_object_id() );
			}
		);
	}

	public function test_a_shared_slug_lookup_returns_one_post_and_no_unpublished_one(): void {
		$german = $this->create_in(
			'de',
			array(
				'post_name'    => 'tomatoes',
				'post_content' => 'Veröffentlicht.',
			)
		);
		$draft  = $this->create_in(
			'en',
			array(
				'post_name'    => 'tomatoes',
				'post_status'  => 'draft',
				'post_content' => 'Unpublished draft text.',
			)
		);

		$this->assertNull( $this->request( 'http://example.org/de/tomatoes/' ) );
		$this->assertSame( array( $german ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'Exactly the published German post.' );
		$this->assertSame( 1, $GLOBALS['wp_query']->found_posts );

		ob_start();
		while ( have_posts() ) {
			the_post();
			the_content();
		}
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Veröffentlicht.', $html );
		$this->assertStringNotContainsString( 'Unpublished draft text.', $html );

		// The English address has only a draft; the published German post is
		// found and sent to its own address, the draft never shows.
		$this->assertSame( 'http://example.org/de/tomatoes/', $this->request( 'http://example.org/tomatoes/' )['location'] ?? null );
		$this->assertNotContains( $draft, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_a_published_post_of_another_edition_wins_over_a_draft(): void {
		$english = $this->create_in( 'en', array( 'post_name' => 'tomatoes' ) );
		$this->create_in(
			'de',
			array(
				'post_name'   => 'tomatoes',
				'post_status' => 'draft',
			)
		);

		$this->assertSame( 'http://example.org/tomatoes/', $this->request( 'http://example.org/de/tomatoes/' )['location'] ?? null );
		$this->assertSame( array( $english ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_a_page_path_prefers_a_published_page(): void {
		$german = $this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'blog',
			)
		);
		$this->create_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'blog-entwurf',
				'post_status' => 'draft',
			)
		);
		$this->create_in(
			'en',
			array(
				'post_type'   => 'page',
				'post_name'   => 'blog',
				'post_status' => 'draft',
			)
		);

		$this->assertSame( 'http://example.org/de/blog/', $this->request( 'http://example.org/blog/' )['location'] ?? null, 'Not the English draft at the English address.' );
		$this->assertNull( $this->request( 'http://example.org/de/blog/' ) );
		$this->assertSame( array( $german ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_a_post_is_found_where_another_editions_page_has_its_slug(): void {
		$this->use_permalinks( '/%postname%/' );

		$page    = array(
			'post_type' => 'page',
			'post_name' => 'offers',
		);
		$english = $this->create_in( 'en', array( 'post_name' => 'offers' ) );
		$this->create_in( 'fr', $page );

		$this->assertNull( $this->request( 'http://example.org/offers/' ), 'A language being prepared changes nothing.' );
		$this->assertSame( $english, get_queried_object_id() );
		$this->assertTrue( is_single() );

		$german = $this->create_in( 'de', $page );
		$this->assertNull( $this->request( 'http://example.org/offers/' ) );
		$this->assertSame( $english, get_queried_object_id(), 'The English post keeps its address.' );
		$this->assertNull( $this->request( 'http://example.org/de/offers/' ) );
		$this->assertSame( $german, get_queried_object_id(), 'The German page has its own.' );
		$this->assertTrue( is_page() );
		$this->assertSame( "post:{$english}@en", AddressResolver::resolve( 'http://example.org/offers/' ) );
		$this->assertSame( "post:{$german}@de", AddressResolver::resolve( 'http://example.org/de/offers/' ) );

		// Within a language the page answers, as in WordPress; an unpublished one hides nothing.
		$own = $this->create_in( 'en', $page );
		$this->assertNull( $this->request( 'http://example.org/offers/' ) );
		$this->assertSame( $own, get_queried_object_id() );
		wp_update_post(
			array(
				'ID'          => $own,
				'post_status' => 'draft',
			)
		);
		$this->assertNull( $this->request( 'http://example.org/offers/' ) );
		$this->assertSame( $english, get_queried_object_id() );

		// A draft post is not found instead of a page that has its own address.
		wp_update_post(
			array(
				'ID'          => $english,
				'post_status' => 'draft',
			)
		);
		wp_delete_post( $own, true );
		$this->assertSame( 'http://example.org/de/offers/', $this->request( 'http://example.org/offers/' )['location'] ?? null );
	}

	public function test_a_private_page_hides_a_post_only_from_people_who_may_read_the_page(): void {
		$this->use_permalinks( '/%postname%/' );

		$post = $this->create_in( 'en', array( 'post_name' => 'offers' ) );
		$page = $this->create_in(
			'en',
			array(
				'post_type'   => 'page',
				'post_name'   => 'offers',
				'post_status' => 'private',
			)
		);

		$this->assertNull( $this->request( 'http://example.org/offers/' ) );
		$this->assertSame( $post, get_queried_object_id(), 'Visitors see the post.' );

		$this->as_role(
			'administrator',
			function () use ( $page ): void {
				$this->assertNull( $this->request( 'http://example.org/offers/' ) );
				$this->assertSame( $page, get_queried_object_id() );
			}
		);
		$this->assertSame( "post:{$post}@en", AddressResolver::resolve( 'http://example.org/offers/' ), 'What visitors see.' );
	}

	public function test_a_post_found_only_in_another_edition_redirects_to_its_address(): void {
		$this->create_in( 'de', array( 'post_name' => 'tomaten' ) );
		$this->create_in( 'fr', array( 'post_name' => 'tomates' ) );

		$this->assertSame( 'http://example.org/de/tomaten/', $this->request( 'http://example.org/tomaten/' )['location'] ?? null );

		$this->assertNull( $this->request( 'http://example.org/de/tomates/' ), 'Never to a hidden edition.' );
		$this->assertTrue( is_404() );
	}

	public function test_posts_pages_with_the_same_slug_resolve_per_edition(): void {
		$home       = $this->create_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'home',
			)
		);
		$startseite = $this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'startseite',
			)
		);
		$en_blog    = $this->create_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'blog',
			)
		);
		$de_blog    = $this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'blog',
			)
		);
		$this->link( 'post', $home, $startseite );
		$this->link( 'post', $en_blog, $de_blog );
		$this->create_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->create_in( 'de', array( 'post_title' => 'Roggenbrot' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );
		update_option( 'page_for_posts', $en_blog );

		$this->assertNull( $this->request( 'http://example.org/blog/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( $en_blog, get_queried_object_id() );
		$this->assertSame( array( 'Rye bread' ), $this->main_query_titles() );

		$this->assertNull( $this->request( 'http://example.org/de/blog/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( $de_blog, get_queried_object_id() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );
		$this->assertSame( 'http://example.org/de/blog/', get_permalink( $de_blog ) );
	}

	public function test_child_pages_resolve_by_their_path_in_each_edition(): void {
		$en_garden = $this->create_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'garden',
			)
		);
		$de_garden = $this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'garden',
			)
		);
		$de_garten = $this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'garten',
			)
		);
		$en_beds   = $this->create_in(
			'en',
			array(
				'post_type'   => 'page',
				'post_name'   => 'beds',
				'post_parent' => $en_garden,
			)
		);
		$de_beds   = $this->create_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'beds',
				'post_parent' => $de_garden,
			)
		);
		$de_beete  = $this->create_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'beds',
				'post_parent' => $de_garten,
			)
		);

		$this->assertNull( $this->request( 'http://example.org/garden/beds/' ) );
		$this->assertSame( $en_beds, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/garden/beds/' ) );
		$this->assertSame( $de_beds, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/garten/beds/' ) );
		$this->assertSame( $de_beete, get_queried_object_id() );

		$this->assertSame( 'http://example.org/de/garten/beds/', $this->request( 'http://example.org/garten/beds/' )['location'] ?? null );
	}

	public function test_term_archives_find_the_request_editions_term(): void {
		$english = (int) EditionContext::creating_in( 'en', static fn () => wp_insert_term( 'Garten', 'category' ) )['term_id'];
		$german  = (int) EditionContext::creating_in( 'de', static fn () => wp_insert_term( 'Garten', 'category' ) )['term_id'];
		$this->create_in(
			'en',
			array(
				'post_title'    => 'Planting garlic',
				'post_category' => array( $english ),
			)
		);
		$this->create_in(
			'de',
			array(
				'post_title'    => 'Knoblauch pflanzen',
				'post_category' => array( $german ),
			)
		);

		$this->assertNull( $this->request( 'http://example.org/category/garten/' ) );
		$this->assertSame( $english, get_queried_object_id() );
		$this->assertSame( array( 'Planting garlic' ), $this->main_query_titles() );

		$this->assertNull( $this->request( 'http://example.org/de/category/garten/' ) );
		$this->assertSame( $german, get_queried_object_id() );
		$this->assertSame( array( 'Knoblauch pflanzen' ), $this->main_query_titles() );
		$this->assertSame( $german, get_term_by( 'slug', 'garten', 'category' )->term_id, 'Theme lookups by slug find the request edition\'s term.' );
	}

	public function test_lookups_outside_the_front_end_stay_unrestricted(): void {
		$english = $this->create_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'blog',
			)
		);
		$this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'blog',
			)
		);

		$this->assertSame( $english, get_page_by_path( 'blog' )->ID, 'WordPress\'s own lookup is unchanged.' );
		$this->assertCount(
			2,
			get_posts(
				array(
					'name'      => 'blog',
					'post_type' => 'page',
				)
			)
		);
	}
}
