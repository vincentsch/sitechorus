<?php
/**
 * Facts about the page being served.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\PageFacts;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\RequestsTestCase;

final class PageFactsTest extends RequestsTestCase {

	private int $garden;
	private int $garten;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'product',
			array(
				'public'      => true,
				'has_archive' => true,
			)
		);
		$this->use_permalinks( '/%postname%/' );
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );
		update_option( 'posts_per_page', 1 );

		$this->garden = $this->term_in( 'en', 'category', array( 'name' => 'Garden' ) );
		$this->garten = $this->term_in( 'de', 'category', array( 'name' => 'Garten' ) );
		$this->link( 'term', $this->garden, $this->garten );
		$this->author = self::factory()->user->create( array( 'user_login' => 'gardener' ) );

		// Newest first: an English original, then a German post.
		$this->dated( 'en', 'Roses', 2, array( 'post_category' => array( $this->garden ) ) );
		$this->dated( 'de', 'Tomaten', 1, array( 'post_category' => array( $this->garten ) ) );
		$this->dated( 'en', 'Pears', 3, array( 'post_author' => $this->author ) );
		$this->dated( 'en', 'Spade', 4, array( 'post_type' => 'product' ) );
	}

	public function tear_down(): void {
		unregister_post_type( 'product' );

		parent::tear_down();
	}

	/**
	 * A published post on a given day.
	 *
	 * @param string              $edition Edition.
	 * @param string              $title   Title.
	 * @param int                 $day     Day of January 2026.
	 * @param array<string,mixed> $args    More fields.
	 */
	private function dated( string $edition, string $title, int $day, array $args = array() ): int {
		return $this->post_in(
			$edition,
			$args + array(
				'post_title' => $title,
				'post_date'  => sprintf( '2026-01-%02d 10:00:00', $day ),
			)
		);
	}

	/**
	 * Facts of a page, and the number of queries computing them took.
	 *
	 * @param string $url         Address.
	 * @param bool   $flush_cache Whether to start with an empty object cache.
	 * @return array{0:PageFacts,1:int}
	 */
	private function facts( string $url, bool $flush_cache = true ): array {
		global $wpdb;

		$this->visit( $url, $flush_cache );
		$before = $wpdb->num_queries;
		$facts  = PageFacts::current();

		$this->assertSame( $facts, PageFacts::current(), 'The facts are computed once.' );

		return array( $facts, $wpdb->num_queries - $before );
	}

	public function test_an_archive_listing_an_item_of_its_own_needs_no_query(): void {
		list( $facts, $queries ) = $this->facts( 'http://example.org/de/page/3/' );
		$this->assertSame( array( 'Tomaten' ), $this->main_query_titles() );
		$this->assertTrue( $facts->own_content );
		$this->assertFalse( $facts->stand_in );
		$this->assertSame( 0, $queries );
	}

	public function test_pages_of_stand_ins_count_the_whole_archive(): void {
		list( $facts, $queries ) = $this->facts( 'http://example.org/de/' );
		$this->assertSame( array( 'Pears' ), $this->main_query_titles() );
		$this->assertTrue( $facts->own_content );
		$this->assertLessThanOrEqual( 1, $queries );

		list( $facts, $queries ) = $this->facts( 'http://example.org/de/page/2/', false );
		$this->assertTrue( $facts->own_content );
		$this->assertSame( 0, $queries, 'The answer is cached.' );

		list( $facts ) = $this->facts( 'http://example.org/de/author/gardener/' );
		$this->assertTrue( is_author() );
		$this->assertSame( array( 'Pears' ), $this->main_query_titles() );
		$this->assertFalse( $facts->own_content );

		list( $facts ) = $this->facts( 'http://example.org/de/product/' );
		$this->assertTrue( is_post_type_archive() );
		$this->assertSame( array( 'Spade' ), $this->main_query_titles() );
		$this->assertFalse( $facts->own_content );
	}

	public function test_term_archives_read_the_own_counts(): void {
		$empty = $this->term_in( 'de', 'category', array( 'name' => 'Leer' ) );
		$fruit = $this->term_in( 'de', 'category', array( 'name' => 'Obst' ) );
		$this->link( 'term', $this->term_in( 'en', 'category', array( 'name' => 'Fruit' ) ), $fruit );
		$this->dated( 'en', 'Plums', 5, array( 'post_category' => array( (int) get_term_by( 'slug', 'fruit', 'category' )->term_id ) ) );

		list( $facts, $queries ) = $this->facts( 'http://example.org/de/category/garten/' );
		$this->assertSame( array( 'Roses' ), $this->main_query_titles() );
		$this->assertTrue( $facts->own_content );
		$this->assertLessThanOrEqual( 1, $queries );

		list( $facts ) = $this->facts( 'http://example.org/de/category/garten/page/2/' );
		$this->assertSame( array( 'Tomaten' ), $this->main_query_titles() );
		$this->assertTrue( $facts->own_content );

		list( $facts, $queries ) = $this->facts( 'http://example.org/de/category/leer/' );
		$this->assertSame( $empty, get_queried_object_id() );
		$this->assertFalse( $facts->own_content );
		$this->assertSame( 0, $queries );

		list( $facts ) = $this->facts( 'http://example.org/de/category/obst/' );
		$this->assertSame( array( 'Plums' ), $this->main_query_titles() );
		$this->assertFalse( $facts->own_content );
	}

	public function test_later_pages_count_items_of_their_own_on_other_pages(): void {
		$beds  = $this->term_in( 'en', 'post_tag', array( 'name' => 'Beds' ) );
		$beete = $this->term_in( 'de', 'post_tag', array( 'name' => 'Beete' ) );
		$this->link( 'term', $beds, $beete );
		$this->dated( 'en', 'Hoe', 6, array( 'tags_input' => array( $beds ) ) );
		$this->post_in(
			'de',
			array(
				'post_title' => 'Mulch',
				'post_date'  => '2025-12-01 10:00:00',
				'tags_input' => array( $beete ),
			)
		);
		$this->post_in(
			'de',
			array(
				'post_title' => 'Spaten',
				'post_type'  => 'product',
				'post_date'  => '2025-12-01 10:00:00',
			)
		);
		$this->post_in(
			'de',
			array(
				'post_title'  => 'Birnen',
				'post_author' => $this->author,
				'post_date'   => '2025-12-01 10:00:00',
			)
		);

		// The product type is registered again for every test, after its archive's pagination rules were made.
		$pages = array(
			'tag/beete'       => 'http://example.org/de/tag/beete/page/2/',
			'product'         => 'http://example.org/de/?post_type=product&paged=2',
			'author/gardener' => 'http://example.org/de/author/gardener/page/2/',
		);

		foreach ( $pages as $archive => $page_2 ) {
			list( $facts ) = $this->facts( "http://example.org/de/{$archive}/" );
			$this->assertCount( 1, $this->main_query_titles() );
			$this->assertNotContains( $this->main_query_titles()[0], array( 'Mulch', 'Spaten', 'Birnen' ), "Page 1 of {$archive} lists a stand-in." );
			$this->assertTrue( $facts->own_content, "{$archive}, page 1" );

			list( $facts ) = $this->facts( $page_2 );
			$this->assertContains( $this->main_query_titles()[0], array( 'Mulch', 'Spaten', 'Birnen' ), "Page 2 of {$archive} lists its own item." );
			$this->assertTrue( $facts->own_content, "{$archive}, page 2" );
		}
	}

	public function test_archives_of_content_without_a_language_have_content_of_their_own(): void {
		register_taxonomy( 'season', 'post', array( 'public' => true ) );
		register_post_type(
			'note',
			array(
				'public'      => true,
				'has_archive' => true,
			)
		);
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'translatable_post_types' => array( 'post', 'page', 'product' ),
				'translatable_taxonomies' => array( 'category', 'post_tag' ),
			)
		);
		$this->use_permalinks( '/%postname%/' );

		try {
			$winter = self::factory()->term->create(
				array(
					'taxonomy' => 'season',
					'name'     => 'Winter',
				)
			);
			wp_set_object_terms( $this->dated( 'en', 'Kale', 7 ), array( $winter ), 'season' );
			self::factory()->post->create(
				array(
					'post_title'  => 'Frost dates',
					'post_type'   => 'note',
					'post_status' => 'publish',
				)
			);

			list( $facts ) = $this->facts( 'http://example.org/de/note/' );
			$this->assertSame( array( 'Frost dates' ), $this->main_query_titles() );
			$this->assertTrue( $facts->own_content );

			list( $facts ) = $this->facts( 'http://example.org/de/season/winter/' );
			$this->assertSame( array( 'Kale' ), $this->main_query_titles() );
			$this->assertFalse( $facts->own_content, 'Only an English stand-in is filed under the term.' );

			$grunkohl = $this->post_in(
				'de',
				array(
					'post_title' => 'Grünkohl',
					'post_date'  => '2025-12-01 10:00:00',
				)
			);
			wp_set_object_terms( $grunkohl, array( $winter ), 'season' );

			list( $facts ) = $this->facts( 'http://example.org/de/season/winter/' );
			$this->assertSame( array( 'Kale' ), $this->main_query_titles() );
			$this->assertTrue( $facts->own_content, 'A German post is filed under the term on page 2.' );
		} finally {
			unregister_taxonomy( 'season' );
			unregister_post_type( 'note' );
		}
	}

	public function test_other_pages_are_not_archives(): void {
		list( $facts ) = $this->facts( 'http://example.org/de/tomaten/' );
		$this->assertTrue( is_single() );
		$this->assertNull( $facts->own_content );
		$this->assertFalse( $facts->stand_in );

		list( $facts ) = $this->facts( 'http://example.org/de/?s=tomaten' );
		$this->assertNull( $facts->own_content );

		list( $facts ) = $this->facts( 'http://example.org/de/feed/' );
		$this->assertNull( $facts->own_content );
	}
}
