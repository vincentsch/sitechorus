<?php
/**
 * Market pages under Rank Math.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Rank Math's own hook names.

use RankMath\Frontend\Breadcrumbs;
use RankMath\OpenGraph\Facebook;
use RankMath\Paper\Paper;
use RankMath\Schema\JsonLD;
use RankMath\Schema\Webpage;
use RankMath\Sitemap\Generator;
use RankMath\Sitemap\Providers\Post_Type;
use RankMath\Sitemap\Providers\Taxonomy;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\CatalogRoutes;
use SiteChorus\Tests\Support\MarketsTestCase;

/**
 * The canonical address, `og:url`, schema and breadcrumbs of a market page
 * and of a market term archive name their market address, also when the
 * original has a custom canonical address; the market language's sitemaps
 * list its market pages and market term archives with their alternates, also
 * those of originals with a custom canonical address. Pages the site serves
 * from its own rules name the address it gives and have sitemaps of their own.
 *
 * @group rank-math
 */
final class MarketRankMathTest extends MarketsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->ids['guide']     = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'guide',
				'post_title' => 'Guide',
			)
		);
		$this->ids['leitfaden'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'leitfaden',
				'post_title' => 'Leitfaden',
			)
		);
		$this->link( 'post', $this->ids['guide'], $this->ids['leitfaden'] );

		$this->ids['ratgeber'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ratgeber',
				'post_title' => 'Ratgeber',
			)
		);
		$this->ids['imprint']  = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'imprint',
				'post_title' => 'Imprint',
			)
		);

		$this->ids['home']       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'home',
				'post_title' => 'Home',
			)
		);
		$this->ids['startseite'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'startseite',
				'post_title' => 'Startseite',
			)
		);
		$this->link( 'post', $this->ids['home'], $this->ids['startseite'] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['home'] );
	}

	/**
	 * Visit a page and have Rank Math work its answers out afresh: it keeps
	 * them for the whole process.
	 *
	 * @param string $url Address.
	 */
	private function rank_math_visit( string $url ): void {
		$this->visit( $url );
		Paper::reset();
	}

	/**
	 * Rank Math's `og:url` on the page visited last.
	 *
	 * @return string
	 */
	private static function open_graph_url(): string {
		ob_start();
		( new Facebook() )->url();
		preg_match( '#<meta property="og:url" content="([^"]+)"#', (string) ob_get_clean(), $found );

		return $found[1] ?? '';
	}

	public function test_a_market_page_names_its_market_address(): void {
		$this->rank_math_visit( 'http://example.org/at/leitfaden/' );

		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id() );
		$this->assertSame( 'http://example.org/at/leitfaden/', Paper::get()->get_canonical() );
		$this->assertSame( 'http://example.org/at/leitfaden/', self::open_graph_url() );

		$jsonld        = new JsonLD();
		$jsonld->parts = array(
			'published' => '',
			'modified'  => '',
		);
		$this->assertSame( 'http://example.org/at/leitfaden/', ( new Webpage() )->process( array(), $jsonld )['WebPage']['url'] ?? null );

		add_theme_support( 'rank-math-breadcrumbs' );

		try {
			// Its home crumb is off by default: the page's own crumb is the trail.
			$this->assertSame( array( 'http://example.org/at/leitfaden/' ), array_column( Breadcrumbs::get()->get_crumbs(), 1 ) );
		} finally {
			remove_theme_support( 'rank-math-breadcrumbs' );
		}
	}

	public function test_a_custom_canonical_address_of_the_original_stays_on_its_own_page(): void {
		update_post_meta( $this->ids['leitfaden'], 'rank_math_canonical_url', 'http://example.org/de/ratgeber/' );

		$this->rank_math_visit( 'http://example.org/de/leitfaden/' );
		$this->assertSame( 'http://example.org/de/ratgeber/', Paper::get()->get_canonical() );
		$this->assertSame( 'http://example.org/de/ratgeber/', self::open_graph_url() );

		$this->rank_math_visit( 'http://example.org/at/leitfaden/' );
		$this->assertSame( 'http://example.org/at/leitfaden/', Paper::get()->get_canonical() );
		$this->assertSame( 'http://example.org/at/leitfaden/', self::open_graph_url() );
	}

	/**
	 * The addresses Rank Math's page sitemap lists on the language visited
	 * last.
	 *
	 * @return list<string>
	 */
	private static function sitemap_pages(): array {
		$addresses = array_map( static fn ( array $link ): string => (string) $link['loc'], ( new Post_Type() )->get_sitemap_links( 'page', 100, 1 ) );
		sort( $addresses );

		return $addresses;
	}

	public function test_the_market_languages_sitemap_lists_its_market_pages_with_their_alternates(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame(
			array(
				'http://example.org/at/',
				'http://example.org/at/leitfaden/',
				'http://example.org/at/ratgeber/',
			),
			self::sitemap_pages()
		);
		$this->assertFalse( apply_filters( 'rank_math/sitemap/enable_caching', true ) );

		$output = (string) apply_filters( 'rank_math/sitemap/url', "<url><loc>http://example.org/at/leitfaden/</loc></url>\n", array( 'loc' => 'http://example.org/at/leitfaden/' ) );

		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="en" href="http://example.org/guide/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/leitfaden/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de-AT" href="http://example.org/at/leitfaden/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="x-default" href="http://example.org/guide/" />', $output );

		// German keeps its page at its own address, with the market page among its alternates.
		$this->visit( 'http://example.org/de/' );
		$this->assertSame(
			array(
				'http://example.org/de/',
				'http://example.org/de/leitfaden/',
				'http://example.org/de/ratgeber/',
			),
			self::sitemap_pages()
		);

		$output = (string) apply_filters( 'rank_math/sitemap/url', "<url><loc>http://example.org/de/ratgeber/</loc></url>\n", array( 'loc' => 'http://example.org/de/ratgeber/' ) );

		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/ratgeber/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de-AT" href="http://example.org/at/ratgeber/" />', $output );
		$this->assertStringNotContainsString( 'x-default', $output, 'English has no version.' );
	}

	public function test_a_market_term_archive_names_its_market_address(): void {
		$ids = $this->add_topics();
		$this->rank_math_visit( 'http://example.org/at/topic/muehlen/' );

		$this->assertSame( $ids['muehlen'], get_queried_object_id() );
		$this->assertSame( 'index', Paper::get()->get_robots()['index'] ?? null );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', Paper::get()->get_canonical() );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', self::open_graph_url() );

		add_theme_support( 'rank-math-breadcrumbs' );

		try {
			// After the taxonomy's name, which links nowhere.
			$this->assertSame( array( '', 'http://example.org/at/topic/muehlen/' ), array_column( Breadcrumbs::get()->get_crumbs(), 1 ) );
		} finally {
			remove_theme_support( 'rank-math-breadcrumbs' );
		}

		update_term_meta( $ids['muehlen'], 'rank_math_canonical_url', 'http://example.org/de/ratgeber/' );

		$this->rank_math_visit( 'http://example.org/de/topic/muehlen/' );
		$this->assertSame( 'http://example.org/de/ratgeber/', Paper::get()->get_canonical() );

		$this->rank_math_visit( 'http://example.org/at/topic/muehlen/' );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', Paper::get()->get_canonical() );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', self::open_graph_url() );
	}

	public function test_a_market_archive_that_lists_only_market_pages_is_no_empty_one(): void {
		$ids  = $this->add_topics();
		$tips = $this->named_term( 'de-at', 'tipps' );

		$robots = function ( string $url ): string {
			$this->rank_math_visit( $url );

			return (string) ( Paper::get()->get_robots()['index'] ?? '' );
		};

		// On by default on a site that went through its setup.
		rank_math()->settings->set( 'titles', 'noindex_empty_taxonomies', true );
		$this->assertSame( 0, get_term( $ids['kaffeefilter'] )->count );
		$this->assertSame( 'index', $robots( 'http://example.org/at/topic/kaffeefilter/' ) );
		$this->assertSame( 'http://example.org/at/topic/kaffeefilter/', Paper::get()->get_canonical() );
		$this->assertSame( 'noindex', $robots( 'http://example.org/at/topic/tipps/' ), 'Nothing is in it.' );
		$this->assertSame( $tips, get_queried_object_id() );

		// The term's own setting stands.
		update_term_meta( $ids['kaffeefilter'], 'rank_math_robots', array( 'noindex' ) );
		$this->assertSame( 'noindex', $robots( 'http://example.org/at/topic/kaffeefilter/' ) );
		rank_math()->settings->reset();
	}

	/**
	 * The addresses Rank Math's topics sitemap lists on a language.
	 *
	 * @param string $home The language's home.
	 * @return list<string>
	 */
	private function sitemap_topics( string $home ): array {
		$this->visit( $home );
		set_query_var( 'sitemap', 'topic' );
		$addresses = array_map( static fn ( array $link ): string => (string) $link['loc'], ( new Taxonomy() )->get_sitemap_links( 'topic', 100, 1 ) );
		sort( $addresses );

		return $addresses;
	}

	public function test_the_market_languages_sitemap_lists_its_term_archives_with_their_alternates(): void {
		$ids = $this->add_topics();

		$this->assertSame(
			array( 'http://example.org/at/topic/kaffeefilter/', 'http://example.org/at/topic/muehlen/' ),
			$this->sitemap_topics( 'http://example.org/at/' ),
			'Its own term, which lists only market pages, too.'
		);

		$output = (string) apply_filters( 'rank_math/sitemap/url', "<url><loc>http://example.org/at/topic/muehlen/</loc></url>\n", array( 'loc' => 'http://example.org/at/topic/muehlen/' ) );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="en" href="http://example.org/topic/grinders/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/topic/muehlen/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de-AT" href="http://example.org/at/topic/muehlen/" />', $output );

		$this->assertSame( array( 'http://example.org/de/topic/filter/', 'http://example.org/de/topic/muehlen/' ), $this->sitemap_topics( 'http://example.org/de/' ) );
		$this->assertSame( array( 'http://example.org/topic/grinders/' ), $this->sitemap_topics( 'http://example.org/' ) );

		// A term the site keeps out of search engines stays out of both languages' sitemaps.
		update_term_meta( $ids['muehlen'], 'rank_math_robots', array( 'noindex' ) );
		$this->assertSame( array( 'http://example.org/at/topic/kaffeefilter/' ), $this->sitemap_topics( 'http://example.org/at/' ) );
		$this->assertSame( array( 'http://example.org/de/topic/filter/' ), $this->sitemap_topics( 'http://example.org/de/' ) );
	}

	public function test_a_custom_canonical_address_leaves_only_the_originals_own_entry_out_of_the_sitemaps(): void {
		$ids = $this->add_topics();
		update_post_meta( $this->ids['leitfaden'], 'rank_math_canonical_url', 'https://partner.example/leitfaden/' );
		update_term_meta( $ids['muehlen'], 'rank_math_canonical_url', 'http://example.org/de/ratgeber/' );

		$this->assertSame( array( 'http://example.org/at/topic/kaffeefilter/', 'http://example.org/at/topic/muehlen/' ), $this->sitemap_topics( 'http://example.org/at/' ) );
		$this->assertSame( array( 'http://example.org/de/topic/filter/' ), $this->sitemap_topics( 'http://example.org/de/' ), 'As Rank Math decides.' );

		$this->visit( 'http://example.org/at/' );
		set_query_var( 'sitemap', 'page' );
		$this->assertContains( 'http://example.org/at/leitfaden/', self::sitemap_pages() );

		$this->visit( 'http://example.org/de/' );
		set_query_var( 'sitemap', 'page' );
		$this->assertNotContains( 'http://example.org/de/leitfaden/', self::sitemap_pages(), 'As Rank Math decides.' );
		$this->assertContains( 'http://example.org/de/ratgeber/', self::sitemap_pages() );
	}

	public function test_the_addresses_of_posts_keep_their_category_in_a_market_languages_sitemap(): void {
		$this->choose_types( array( 'page', 'post' ) );
		$this->use_permalinks( '/%category%/%postname%/' );
		$category = $this->named_term( 'de', 'rezepte', 'category' );
		$this->page_with(
			'de',
			'category',
			array( $category ),
			array(
				'post_type' => 'post',
				'post_name' => 'melange',
			)
		);

		$this->visit( 'http://example.org/at/' );
		set_query_var( 'sitemap', 'post' );
		$this->assertContains( 'http://example.org/at/rezepte/melange/', array_column( ( new Post_Type() )->get_sitemap_links( 'post', 100, 1 ), 'loc' ) );
	}

	public function test_a_page_from_the_sites_own_rules_names_its_own_address(): void {
		( new CatalogRoutes() )->register( $this->ids['ratgeber'] );
		$this->choose_types( array( 'post' ) );

		// Rank Math takes the first for the home, the second for the page that carries it.
		foreach ( array( 'http://example.org/at/preisvergleich/teekannen/', 'http://example.org/at/angebote/teekannen/' ) as $url ) {
			$this->rank_math_visit( $url );

			$this->assertSame( $url, Paper::get()->get_canonical() );
			$this->assertSame( $url, self::open_graph_url() );

			$jsonld        = new JsonLD();
			$jsonld->parts = array(
				'published' => '',
				'modified'  => '',
			);
			$this->assertSame( $url, ( new Webpage() )->process( array(), $jsonld )['WebPage']['url'] ?? null );
		}

		// A page the site keeps out of search engines has no canonical address.
		update_post_meta( $this->ids['ratgeber'], 'rank_math_robots', array( 'noindex' ) );
		$this->rank_math_visit( 'http://example.org/at/angebote/teekannen/' );
		$this->assertSame( '', (string) Paper::get()->get_canonical() );
		$this->rank_math_visit( 'http://example.org/de/ratgeber/' );
		$this->assertSame( 'http://example.org/de/ratgeber/', Paper::get()->get_canonical(), 'The page itself keeps its address.' );

		// Also with a page as the front page and none for the posts.
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['ratgeber'] );
		$this->rank_math_visit( 'http://example.org/at/preisvergleich/teekannen/' );
		$this->assertSame( 'http://example.org/at/preisvergleich/teekannen/', Paper::get()->get_canonical() );
		$this->assertSame( 'http://example.org/at/preisvergleich/teekannen/', self::open_graph_url() );
	}

	public function test_the_sites_own_routes_have_sitemaps_in_every_language(): void {
		$this->visit( 'http://example.org/at/' );
		$this->assertStringNotContainsString( 'routes-', ( new Generator() )->build_sitemap( '1', 1 ), 'None without the filter.' );
		$this->assertSame( '', ( new Generator() )->build_sitemap( 'routes-catalog', 1 ) );

		( new CatalogRoutes() )->register();
		$this->visit( 'http://example.org/at/' );

		$this->assertStringContainsString( '<loc>http://example.org/at/routes-catalog-sitemap.xml</loc>', ( new Generator() )->build_sitemap( '1', 1 ) );
		$xml = ( new Generator() )->build_sitemap( 'routes-catalog', 1 );
		$this->assertStringContainsString( 'xmlns:xhtml=', $xml );
		$this->assertStringContainsString( '<loc>http://example.org/at/preisvergleich/teekannen/</loc>', $xml );
		$this->assertStringContainsString( '<lastmod>2026-11-02T08:30:00+00:00</lastmod>', $xml );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/preisvergleich/teekannen/" />', $xml );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="x-default" href="http://example.org/preisvergleich/handmuehlen/" />', $xml );
		$this->assertSame( 2, substr_count( $xml, '<url>' ) );
		$this->assertSame( '', ( new Generator() )->build_sitemap( 'routes-catalog', 2 ), 'No such page.' );

		// In pages of Rank Math's size.
		rank_math()->settings->set( 'sitemap', 'items_per_page', 1 );

		try {
			$index = ( new Generator() )->build_sitemap( '1', 1 );
			$this->assertStringContainsString( '/at/routes-catalog-sitemap.xml</loc>', $index );
			$this->assertStringContainsString( '/at/routes-catalog-sitemap2.xml</loc>', $index );
			$this->assertStringContainsString( '<loc>http://example.org/at/preisvergleich/teekannen/</loc>', ( new Generator() )->build_sitemap( 'routes-catalog', 2 ) );
		} finally {
			rank_math()->settings->reset();
		}
	}

	public function test_with_one_live_language_the_sitemap_cache_is_off_while_the_site_has_its_own_routes(): void {
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		( new EditionService() )->hide( Actor::system(), 'de' );
		$this->assertTrue( apply_filters( 'rank_math/sitemap/enable_caching', true ), 'One live language and no routes: the cache may stay.' );

		// The plugin would keep a route's sitemap until a post or term of its type changes, which a route's pages are not.
		( new CatalogRoutes() )->declare_routes();
		$this->assertFalse( apply_filters( 'rank_math/sitemap/enable_caching', true ) );
	}
}
