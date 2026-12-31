<?php
/**
 * Listings of a language that shows originals for missing translations.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Query;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Query;

final class FallbackListingsTest extends RequestsTestCase {

	private int $garden;
	private int $garten;
	private int $vegetables;
	private int $roses;
	private int $rosen;

	public function set_up(): void {
		parent::set_up();
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );

		$this->garden     = $this->term_in( 'en', 'category', array( 'name' => 'Garden' ) );
		$this->garten     = $this->term_in( 'de', 'category', array( 'name' => 'Garten' ) );
		$this->vegetables = $this->term_in(
			'en',
			'category',
			array(
				'name'   => 'Vegetables',
				'parent' => $this->garden,
			)
		);
		$this->link( 'term', $this->garden, $this->garten );

		// Translated and published: the German post shows.
		$tomatoes = $this->dated( 'en', 'Tomatoes', 1, array( $this->garden ) );
		$tomaten  = $this->dated( 'de', 'Tomaten', 2, array( $this->garten ) );
		$this->link( 'post', $tomatoes, $tomaten );

		// A German draft does not hide the original.
		$this->roses = $this->dated( 'en', 'Roses', 3, array( $this->garden ) );
		$this->rosen = $this->dated(
			'de',
			'Rosen',
			4,
			array( $this->garten ),
			array( 'post_status' => 'draft' )
		);
		$this->link( 'post', $this->roses, $this->rosen );

		// A trashed German translation does not hide it either.
		$apples = $this->dated( 'en', 'Apples', 5 );
		$aepfel = $this->dated( 'de', 'Äpfel', 6 );
		$this->link( 'post', $apples, $aepfel );
		wp_trash_post( $aepfel );

		// Untranslated, in a child of the English category.
		$this->dated( 'en', 'Beans', 7, array( $this->vegetables ) );

		// Without a group.
		$this->dated( 'en', 'Plums', 8 );
		$this->dated( 'de', 'Roggenbrot', 9 );
	}

	/**
	 * A published post on a given day, so listings have a known order.
	 *
	 * @param string              $edition    Edition.
	 * @param string              $title      Title.
	 * @param int                 $day        Day of January 2026.
	 * @param int[]               $categories Categories.
	 * @param array<string,mixed> $args       More fields.
	 */
	private function dated( string $edition, string $title, int $day, array $categories = array(), array $args = array() ): int {
		return $this->post_in(
			$edition,
			$args + array(
				'post_title'    => $title,
				'post_date'     => sprintf( '2026-01-%02d 10:00:00', $day ),
				'post_category' => $categories,
			)
		);
	}

	/**
	 * Titles of a query's posts, sorted.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 * @return list<string>
	 */
	private function titles( array $args ): array {
		$titles = array_map( static fn ( $post ): string => $post->post_title, ( new WP_Query( $args + array( 'posts_per_page' => -1 ) ) )->posts );
		sort( $titles );

		return $titles;
	}

	private const GERMAN_LISTING = array( 'Apples', 'Beans', 'Plums', 'Roggenbrot', 'Roses', 'Tomaten' );

	public function test_listings_show_the_editions_posts_and_one_original_per_missing_translation(): void {
		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertSame( self::GERMAN_LISTING, $this->main_query_titles() );

		// Feeds list only the edition's own posts, also under "Show the original".
		$this->visit( 'http://example.org/de/feed/' );
		$this->assertTrue( is_feed() );
		$this->assertSame( array( 'Roggenbrot', 'Tomaten' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/?s=ro' );
		$this->assertTrue( is_search() );
		$this->assertSame( array( 'Roggenbrot', 'Roses' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/2026/01/' );
		$this->assertTrue( is_date() );
		$this->assertSame( self::GERMAN_LISTING, $this->main_query_titles() );

		$this->assertSame( self::GERMAN_LISTING, $this->titles( array() ) );

		$posts = get_posts(
			array(
				'suppress_filters' => false,
				'numberposts'      => -1,
			)
		);
		$found = array_map( static fn ( $post ): string => $post->post_title, $posts );
		sort( $found );
		$this->assertSame( self::GERMAN_LISTING, $found );
	}

	public function test_the_main_edition_and_named_editions_list_exactly_their_posts(): void {
		$this->visit( 'http://example.org/' );
		$this->assertSame( array( 'Apples', 'Beans', 'Plums', 'Roses', 'Tomatoes' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( 'Roggenbrot', 'Tomaten' ), $this->titles( array( 'edition' => 'de' ) ) );
		$this->assertSame( array( 'Apples', 'Beans', 'Plums', 'Roses', 'Tomatoes' ), $this->titles( array( 'edition' => 'en' ) ) );
	}

	public function test_stand_ins_keep_their_own_address_and_singular_requests_are_unchanged(): void {
		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertSame( 'http://example.org/roses/', get_permalink( $this->roses ) );

		$this->assertSame( 'http://example.org/roses/', $this->request( 'http://example.org/de/roses/' )['location'] ?? null );
	}

	public function test_a_published_translation_replaces_the_original(): void {
		wp_publish_post( $this->rosen );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( 'Apples', 'Beans', 'Plums', 'Roggenbrot', 'Rosen', 'Tomaten' ), $this->main_query_titles() );
	}

	public function test_term_archives_list_the_counterpart_terms_posts_with_their_children(): void {
		$this->assertNull( $this->request( 'http://example.org/de/category/garten/' ) );
		$this->assertTrue( is_category() );
		$this->assertSame( $this->garten, get_queried_object_id() );
		$this->assertSame( array( 'Beans', 'Roses', 'Tomaten' ), $this->main_query_titles() );

		wp_publish_post( $this->rosen );

		$this->visit( 'http://example.org/de/category/garten/' );
		$this->assertSame( array( 'Beans', 'Rosen', 'Tomaten' ), $this->main_query_titles() );
		$this->assertSame( array( $this->garden ), wp_get_post_categories( $this->roses ), 'Stored relationships do not change.' );

		$this->visit( 'http://example.org/category/garden/' );
		$this->assertSame( array( 'Beans', 'Roses', 'Tomatoes' ), $this->main_query_titles() );
	}

	public function test_term_archives_with_slugs_in_other_scripts_list_the_counterpart_terms_posts(): void {
		$herbs = $this->term_in( 'en', 'post_tag', array( 'name' => 'Herbs' ) );
		$travy = $this->term_in( 'de', 'post_tag', array( 'name' => 'Травы' ) );
		$this->link( 'term', $herbs, $travy );
		$this->dated( 'en', 'Basil', 10, array(), array( 'tags_input' => array( $herbs ) ) );

		$this->assertNull( $this->request( 'http://example.org/de/tag/' . rawurlencode( 'травы' ) . '/' ) );
		$this->assertTrue( is_tag() );
		$this->assertSame( $travy, get_queried_object_id() );
		$this->assertSame( array( 'Basil' ), $this->main_query_titles() );
	}

	public function test_hide_keeps_strict_listings(): void {
		( new EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => 'hide' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( 'Roggenbrot', 'Tomaten' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/category/garten/' );
		$this->assertSame( array( 'Tomaten' ), $this->main_query_titles() );
		$this->assertSame( array( 'Roggenbrot', 'Tomaten' ), $this->titles( array() ) );
	}

	public function test_the_fallback_edition_stands_in_before_the_main_edition(): void {
		$this->add_edition(
			'de-at',
			'Austrian German',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'content_policy'   => 'fallback',
				'fallback_edition' => 'de',
			)
		);
		$this->dated( 'de-at', 'Marillen', 10 );

		$this->visit( 'http://example.org/de-at/' );
		$this->assertSame( array( 'Apples', 'Beans', 'Marillen', 'Plums', 'Roggenbrot', 'Roses', 'Tomaten' ), $this->main_query_titles() );
	}

	public function test_a_post_kept_only_in_its_language_is_listed_in_no_other(): void {
		$plums = get_posts(
			array(
				'title'     => 'Plums',
				'post_type' => 'post',
				'edition'   => 'en',
				'fields'    => 'ids',
			)
		)[0];
		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $plums ), GroupMeta::ROLE_MARKET_ONLY );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array_values( array_diff( self::GERMAN_LISTING, array( 'Plums' ) ) ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/?s=plums' );
		$this->assertSame( array(), $this->main_query_titles(), 'Nor in its search.' );

		$this->visit( 'http://example.org/de/roggenbrot/' );
		$previous = get_adjacent_post( false, '', true );
		$this->assertSame( 'Beans', $previous instanceof \WP_Post ? $previous->post_title : null, 'Nor between its posts.' );

		// Its own language lists it as before.
		$this->visit( 'http://example.org/' );
		$this->assertContains( 'Plums', $this->main_query_titles() );

		( new PostRoles() )->set( Actor::system(), ObjectRef::post( $plums ), null );
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( self::GERMAN_LISTING, $this->main_query_titles() );
	}

	public function test_hidden_editions_never_stand_in_for_visitors(): void {
		$this->add_hidden_french();
		( new EditionService() )->update( Actor::system(), 'de', array( 'fallback_edition' => 'fr' ) );
		$this->dated( 'fr', 'Crêpes', 11 );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( self::GERMAN_LISTING, $this->main_query_titles() );

		$titles = $this->as_role(
			'administrator',
			function (): array {
				$this->visit( 'http://example.org/de/' );

				return $this->main_query_titles();
			}
		);
		$this->assertContains( 'Crêpes', $titles );
	}

	public function test_previous_and_next_post_links_follow_the_listing(): void {
		$this->visit( 'http://example.org/de/roggenbrot/' );
		$this->assertTrue( is_single() );

		$previous = get_adjacent_post( false, '', true );
		$this->assertSame( 'Plums', $previous instanceof \WP_Post ? $previous->post_title : null );
		$this->assertSame( '', get_adjacent_post( false, '', false ) );

		$this->visit( 'http://example.org/de/tomaten/' );
		$next = get_adjacent_post( false, '', false );
		$this->assertSame( 'Roses', $next instanceof \WP_Post ? $next->post_title : null );
	}

	public function test_archives_that_exist_answer_200_and_unknown_terms_404(): void {
		$empty = $this->term_in( 'de', 'category', array( 'name' => 'Leer' ) );

		$this->assertNull( $this->request( 'http://example.org/de/category/leer/' ) );
		$this->assertFalse( is_404() );
		$this->assertSame( $empty, get_queried_object_id() );
		$this->assertSame( array(), $this->main_query_titles() );

		$author = self::factory()->user->create( array( 'user_login' => 'gardener' ) );
		$this->dated( 'en', 'Pears', 12, array(), array( 'post_author' => $author ) );
		$this->assertNull( $this->request( 'http://example.org/de/author/gardener/' ) );
		$this->assertFalse( is_404() );
		$this->assertTrue( is_author() );
		$this->assertSame( array( 'Pears' ), $this->main_query_titles() );

		foreach ( array( 'product', 'tool' ) as $type ) {
			register_post_type(
				$type,
				array(
					'public'      => true,
					'has_archive' => true,
				)
			);
		}

		try {
			$this->dated( 'en', 'Spade', 13, array(), array( 'post_type' => 'product' ) );
			$this->assertNull( $this->request( 'http://example.org/de/?post_type=product' ) );
			$this->assertFalse( is_404() );
			$this->assertTrue( is_post_type_archive( 'product' ) );
			$this->assertSame( array( 'Spade' ), $this->main_query_titles(), 'Only a stand-in, still an archive.' );

			$this->assertNull( $this->request( 'http://example.org/de/?post_type=tool' ) );
			$this->assertFalse( is_404() );
			$this->assertTrue( is_post_type_archive( 'tool' ) );
			$this->assertSame( array(), $this->main_query_titles(), 'Empty, still an archive.' );
		} finally {
			unregister_post_type( 'product' );
			unregister_post_type( 'tool' );
		}

		$this->assertNull( $this->request( 'http://example.org/de/category/nichts/' ) );
		$this->assertTrue( is_404() );
	}

	public function test_fallback_listings_add_no_query_except_the_counterpart_terms(): void {
		global $wpdb;

		$count = function ( string $url, bool $flush ) use ( $wpdb ): int {
			$this->visit( $url, $flush );
			$before = $wpdb->num_queries;
			$this->visit( $url, $flush );

			return $wpdb->num_queries - $before;
		};

		$fallback = array(
			'home_cold'    => $count( 'http://example.org/de/', true ),
			'home_warm'    => $count( 'http://example.org/de/', false ),
			'archive_cold' => $count( 'http://example.org/de/category/garten/', true ),
			'archive_warm' => $count( 'http://example.org/de/category/garten/', false ),
		);

		( new EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => 'hide' ) );

		$hide = array(
			'home_cold'    => $count( 'http://example.org/de/', true ),
			'home_warm'    => $count( 'http://example.org/de/', false ),
			'archive_cold' => $count( 'http://example.org/de/category/garten/', true ),
			'archive_warm' => $count( 'http://example.org/de/category/garten/', false ),
		);

		$this->assertLessThanOrEqual( $hide['home_cold'], $fallback['home_cold'] );
		$this->assertLessThanOrEqual( $hide['home_warm'], $fallback['home_warm'] );
		// The counterpart terms (one cached index query), and WordPress loading
		// the English terms of the English posts the archive now lists.
		$this->assertLessThanOrEqual( $hide['archive_cold'] + 2, $fallback['archive_cold'] );
		$this->assertLessThanOrEqual( $hide['archive_warm'], $fallback['archive_warm'] );
	}
}
