<?php
/**
 * Edition-aware links.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;

final class LinksTest extends RequestsTestCase {

	private int $en_post;
	private int $de_post;
	private int $en_page;
	private int $de_page;
	private int $de_recipe;
	private int $en_category;
	private int $de_category;
	private int $de_tag;
	private int $author;

	public function set_up(): void {
		parent::set_up();

		register_post_type(
			'recipe',
			array(
				'public'      => true,
				'has_archive' => 'recipes',
				'rewrite'     => array( 'slug' => 'recipe' ),
			)
		);
		EditionTerms::attach_post_types();
		$this->use_permalinks( '/%postname%/' );

		$this->add_german();

		$this->author      = self::factory()->user->create( array( 'user_nicename' => 'mira' ) );
		$this->en_post     = $this->post_in( 'en', array( 'post_name' => 'rye-bread' ) );
		$this->de_post     = $this->post_in( 'de', array( 'post_name' => 'roggenbrot' ) );
		$this->en_page     = $this->post_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'about',
			)
		);
		$this->de_page     = $this->post_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'ueber-uns',
			)
		);
		$this->de_recipe   = $this->post_in(
			'de',
			array(
				'post_type' => 'recipe',
				'post_name' => 'pflaumenkuchen',
			)
		);
		$this->en_category = $this->term_in( 'en', 'category', array( 'slug' => 'baking' ) );
		$this->de_category = $this->term_in( 'de', 'category', array( 'slug' => 'backen' ) );
		$this->de_tag      = $this->term_in( 'de', 'post_tag', array( 'slug' => 'brot' ) );
	}

	public function tear_down(): void {
		unregister_post_type( 'recipe' );

		parent::tear_down();
	}

	public function test_objects_link_to_their_own_edition_on_the_front_end(): void {
		foreach ( array( 'http://example.org/', 'http://example.org/de/' ) as $page ) {
			$this->visit( $page );

			$this->assertSame( 'http://example.org/rye-bread/', get_permalink( $this->en_post ), $page );
			$this->assertSame( 'http://example.org/de/roggenbrot/', get_permalink( $this->de_post ), $page );
			$this->assertSame( 'http://example.org/about/', get_permalink( $this->en_page ), $page );
			$this->assertSame( 'http://example.org/de/ueber-uns/', get_permalink( $this->de_page ), $page );
			$this->assertSame( 'http://example.org/de/recipe/pflaumenkuchen/', get_permalink( $this->de_recipe ), $page );
			$this->assertSame( 'http://example.org/category/baking/', get_term_link( $this->en_category ), $page );
			$this->assertSame( 'http://example.org/de/category/backen/', get_term_link( $this->de_category ), $page );
			$this->assertSame( 'http://example.org/de/tag/brot/', get_term_link( $this->de_tag ), $page );
			$this->assertSame( 'http://example.org/de/category/backen/feed/', get_category_feed_link( $this->de_category ), $page );
			$this->assertSame( 'http://example.org/de/roggenbrot/feed/', get_post_comments_feed_link( $this->de_post ), $page );
		}
	}

	public function test_other_front_end_links_follow_the_request_edition(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( 'http://example.org/de/', home_url( '/' ) );
		$this->assertSame( 'http://example.org/de/2026/', get_year_link( 2026 ) );
		$this->assertSame( 'http://example.org/de/2026/10/', get_month_link( 2026, 10 ) );
		$this->assertSame( 'http://example.org/de/2026/10/02/', get_day_link( 2026, 10, 2 ) );
		$this->assertSame( 'http://example.org/de/feed/', get_feed_link() );
		$this->assertSame( 'http://example.org/de/search/brot/', get_search_link( 'brot' ) );
		$this->assertSame( 'http://example.org/de/search/brot/feed/rss2/', get_search_feed_link( 'brot' ) );
		$this->assertSame( 'http://example.org/de/page/2/', get_pagenum_link( 2 ) );
		$this->assertSame( 'http://example.org/de/author/mira/', get_author_posts_url( $this->author ) );
		$this->assertSame( 'http://example.org/de/author/mira/feed/', get_author_feed_link( $this->author ) );
		$this->assertSame( 'http://example.org/de/recipes/', get_post_type_archive_link( 'recipe' ) );
		$this->assertSame( 'http://example.org/de/recipes/feed/', get_post_type_archive_feed_link( 'recipe' ) );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.org/2026/', get_year_link( 2026 ) );
		$this->assertSame( 'http://example.org/page/2/', get_pagenum_link( 2 ) );
	}

	public function test_pagination_under_a_prefix_keeps_the_prefix_once(): void {
		self::factory()->post->create_many( 3 );
		update_option( 'posts_per_page', 1 );

		$this->visit( 'http://example.org/de/page/2/' );

		$this->assertSame( 2, (int) get_query_var( 'paged' ) );
		$this->assertSame( 'http://example.org/de/page/3/', get_pagenum_link( 3 ) );
		$this->assertSame( 'http://example.org/de/', get_pagenum_link( 1 ) );
	}

	public function test_admin_links_keep_the_real_home_address(): void {
		set_current_screen( 'edit' );

		try {
			$this->assertSame( 'http://example.org/', home_url( '/' ) );
			$this->assertSame( 'http://example.org/2026/', get_year_link( 2026 ) );
			$this->assertSame( 'http://example.org/de/roggenbrot/', get_permalink( $this->de_post ) );
			$this->assertSame( 'http://example.org/de/category/backen/', get_term_link( $this->de_category ) );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_rest_responses_link_objects_to_their_own_edition(): void {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $this->de_post ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'http://example.org/de/roggenbrot/', $response->get_data()['link'] );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/categories/' . $this->de_category ) );
		$this->assertSame( 'http://example.org/de/category/backen/', $response->get_data()['link'] );
	}

	public function test_rest_internals_keep_the_real_home_address(): void {
		$this->visit( 'http://example.org/de/' );
		RequestContext::enter_rest( null );

		try {
			$this->assertSame( 'http://example.org/', home_url( '/' ) );
			$this->assertSame( 'http://example.org/wp-json/', get_rest_url() );
		} finally {
			RequestContext::leave_rest( null );
		}
	}

	public function test_domain_editions_link_to_their_domain(): void {
		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.de/roggenbrot/', get_permalink( $this->de_post ) );
		$this->assertSame( 'http://example.de/category/backen/', get_term_link( $this->de_category ) );
		$this->assertSame( 'http://example.org/rye-bread/', get_permalink( $this->en_post ) );

		$this->visit( 'http://example.de/' );
		$this->assertSame( 'http://example.de/', home_url( '/' ) );
		$this->assertSame( 'http://example.de/2026/', get_year_link( 2026 ) );
		$this->assertSame( 'http://example.org/rye-bread/', get_permalink( $this->en_post ) );
		$this->assertContains( 'example.de', apply_filters( 'allowed_redirect_hosts', array() ) );
	}

	public function test_plain_permalinks_carry_the_edition_argument(): void {
		$this->use_permalinks( '' );

		$this->visit( 'http://example.org/?edition=de' );

		$this->assertSame( 'http://example.org/?p=' . $this->en_post, get_permalink( $this->en_post ) );
		$this->assertSame( 'http://example.org/?p=' . $this->de_post . '&edition=de', get_permalink( $this->de_post ) );
		$this->assertSame( 'http://example.org/?page_id=' . $this->de_page . '&edition=de', get_permalink( $this->de_page ) );
		$this->assertSame( 'http://example.org/?cat=' . $this->de_category . '&edition=de', get_term_link( $this->de_category ) );
		$this->assertSame( 'http://example.org/?edition=de', home_url( '/' ) );
		$this->assertSame( 'http://example.org', home_url() );
		$this->assertSame( 'http://example.org/?m=2026&edition=de', get_year_link( 2026 ) );
		$this->assertSame( 'http://example.org/?feed=rss2&edition=de', get_feed_link() );
		$this->assertSame( 'http://example.org/?s=brot&edition=de', get_search_link( 'brot' ) );
		$this->assertSame( 'http://example.org/?author=' . $this->author . '&edition=de', get_author_posts_url( $this->author ) );
		$this->assertSame( 'http://example.org/?post_type=recipe&edition=de', get_post_type_archive_link( 'recipe' ) );
		$this->assertSame( 'http://example.org/?paged=2&edition=de', get_pagenum_link( 2, false ) );
		$this->assertStringContainsString( '<input type="hidden" name="edition" value="de" /></form>', get_search_form( array( 'echo' => false ) ) );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.org/?m=2026', get_year_link( 2026 ) );
		$this->assertStringNotContainsString( 'name="edition"', get_search_form( array( 'echo' => false ) ) );
	}
}
