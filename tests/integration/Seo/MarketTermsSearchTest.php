<?php
/**
 * Term archives of a market language for search engines with no SEO plugin:
 * their indexability, canonical, hreflang, WordPress's sitemaps and the
 * page report.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SimpleXMLElement;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Seo\PageReport;
use SiteChorus\Seo\RequestType;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketTermsSearchTest extends MarketsTestCase {

	/**
	 * Term and page IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$this->ids = $this->add_topics();
		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();

		// Jugs: two terms that have nothing to do with each other share a slug.
		$this->ids['kannen']    = $this->named_term( 'de', 'kannen' );
		$this->ids['kannen_at'] = $this->named_term( 'de-at', 'kannen' );
		// Cups: nothing in it is shown in German (Austria).
		$this->ids['tassen'] = $this->named_term( 'de', 'tassen' );

		$this->page_with( 'de', 'topic', array( $this->ids['kannen'] ), array( 'post_name' => 'glaskanne' ) );
		$this->page_with( 'de-at', 'topic', array( $this->ids['kannen_at'] ), array( 'post_name' => 'wiener-kanne' ) );
		$this->ids['ausverkauf'] = $this->page_with( 'de', 'topic', array( $this->ids['tassen'] ), array( 'post_name' => 'ausverkauf' ) );
		$this->leave_out( 'ausverkauf' );
	}

	/**
	 * Leave a page out of German (Austria).
	 *
	 * @param string $page Its name in `$ids`.
	 */
	private function leave_out( string $page ): void {
		( new MarketPages() )->set_shown( Actor::system(), ObjectRef::post( $this->ids[ $page ] ), 'de-at', false );
		MarketPages::forget();
		MarketTerms::forget();
	}

	/**
	 * The search engine part of a page's head.
	 *
	 * @param string $url Address.
	 * @return array{robots:string,canonical:list<string>,hreflang:array<string,string>}
	 */
	private function head( string $url ): array {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		wp_robots();
		rel_canonical();
		HeadTags::alternates();
		$head = (string) ob_get_clean();

		preg_match( "#<meta name='robots' content='([^']+)'#", $head, $robots );
		preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $head, $canonical );
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $head, $links );

		return array(
			'robots'    => $robots[1] ?? '',
			'canonical' => array_map( 'html_entity_decode', $canonical[1] ),
			'hreflang'  => array_combine( $links[1], array_map( 'html_entity_decode', $links[2] ) ),
		);
	}

	/**
	 * The entries of a topics sitemap as WordPress renders it at an address:
	 * address => language => address of the alternate.
	 *
	 * @param string $url      Address the sitemap is served at.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $page     Page number.
	 * @return array<string,array<string,string>>
	 */
	private function sitemap( string $url, string $taxonomy = 'topic', int $page = 1 ): array {
		$this->visit( $url );

		$server = wp_sitemaps_get_server();
		$list   = $server->registry->get_provider( 'taxonomies' )->get_url_list( $page, $taxonomy );
		$found  = array();

		if ( array() === $list ) {
			return $found;
		}

		$urlset = new SimpleXMLElement( (string) $server->renderer->get_sitemap_xml( $list ) );

		foreach ( $urlset->url as $entry ) {
			$links = array();

			foreach ( $entry->children( 'http://www.w3.org/1999/xhtml' )->link as $link ) {
				$attributes                                = $link->attributes();
				$links[ (string) $attributes['hreflang'] ] = (string) $attributes['href'];
			}

			$found[ (string) $entry->loc ] = $links;
		}

		ksort( $found );

		return $found;
	}

	public function test_a_market_term_archive_names_itself_and_every_page_of_its_group_names_the_same_versions(): void {
		$versions = array(
			'en'        => 'http://example.org/topic/grinders/',
			'de'        => 'http://example.org/de/topic/muehlen/',
			'de-AT'     => 'http://example.org/at/topic/muehlen/',
			'x-default' => 'http://example.org/topic/grinders/',
		);

		$head = $this->head( 'http://example.org/at/topic/muehlen/' );

		$this->assertSame( $this->ids['muehlen'], get_queried_object_id() );
		$this->assertSame( RequestType::TERM, Alternates::current()->type );
		$this->assertTrue( Alternates::current()->verdict->indexable );
		$this->assertNull( Alternates::current()->verdict->reason, 'Judged as its term is, never as a stand-in.' );
		$this->assertStringNotContainsString( 'noindex', $head['robots'] );
		$this->assertSame( array( 'http://example.org/at/topic/muehlen/' ), $head['canonical'] );
		$this->assertSame( $versions, $head['hreflang'] );

		foreach ( array( 'http://example.org/de/topic/muehlen/', 'http://example.org/topic/grinders/' ) as $url ) {
			$head = $this->head( $url );
			$this->assertSame( array( $url ), $head['canonical'] );
			$this->assertSame( $versions, $head['hreflang'] );
		}

		update_option( 'blog_public', '0' );
		$this->head( 'http://example.org/at/topic/muehlen/' );
		$this->assertSame( 'blog_not_public', Alternates::current()->verdict->reason );
	}

	public function test_later_pages_name_themselves_and_no_versions(): void {
		update_option( 'posts_per_page', 1 );
		$this->page_with( 'de', 'topic', array( $this->ids['muehlen'] ), array( 'post_name' => 'elektromuehle' ) );

		$head = $this->head( 'http://example.org/at/topic/muehlen/page/2/' );

		$this->assertFalse( is_404() );
		$this->assertSame( array( 'http://example.org/at/topic/muehlen/page/2/' ), $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'] );
		$this->assertSame( RequestType::EXCLUDED_PAGE, Alternates::current()->exclusion() );
	}

	public function test_a_markets_own_term_that_lists_only_market_pages_is_indexed_with_its_versions(): void {
		$this->assertSame( 0, get_term( $this->ids['kaffeefilter'] )->count );

		$versions = array(
			'de'    => 'http://example.org/de/topic/filter/',
			'de-AT' => 'http://example.org/at/topic/kaffeefilter/',
		);
		$head     = $this->head( 'http://example.org/at/topic/kaffeefilter/' );

		$this->assertTrue( Alternates::current()->verdict->indexable );
		$this->assertSame( array( 'http://example.org/at/topic/kaffeefilter/' ), $head['canonical'] );
		$this->assertSame( $versions, $head['hreflang'] );
		$this->assertSame( $versions, $this->head( 'http://example.org/de/topic/filter/' )['hreflang'] );

		// Nothing is left in it: neither page names the other any more.
		$this->leave_out( 'filterpapier' );
		$head = $this->head( 'http://example.org/at/topic/kaffeefilter/' );
		$this->assertSame( 'no_own_content', Alternates::current()->verdict->reason );
		$this->assertStringContainsString( 'noindex', $head['robots'] );
		$this->assertSame( array(), $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'] );
		$this->assertSame( array(), $this->head( 'http://example.org/de/topic/filter/' )['hreflang'] );
	}

	public function test_terms_that_are_not_shown_have_no_market_version(): void {
		$this->assertSame( array(), $this->head( 'http://example.org/de/topic/tassen/' )['hreflang'], 'Nothing in it is shown there.' );
		$this->assertSame( array(), $this->head( 'http://example.org/de/topic/kannen/' )['hreflang'], 'Another term has its address there.' );
		$this->assertSame( array(), $this->head( 'http://example.org/at/topic/kannen/' )['hreflang'] );

		$this->choose_taxonomies( array( 'label' ) );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $this->head( 'http://example.org/de/topic/muehlen/' )['hreflang'] ), 'Its taxonomy is not chosen.' );
	}

	public function test_a_hidden_market_language_is_named_to_nobody(): void {
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		MarketTerms::forget();

		$languages = fn (): array => array_keys( $this->head( 'http://example.org/de/topic/muehlen/' )['hreflang'] );

		$this->assertSame( array( 'en', 'de', 'x-default' ), $languages() );
		$this->as_role(
			'administrator',
			function () use ( $languages ): void {
				$this->assertSame( array( 'en', 'de', 'x-default' ), $languages() );

				$head = $this->head( 'http://example.org/at/topic/muehlen/' );
				$this->assertSame( $this->ids['muehlen'], get_queried_object_id(), 'Those who may see the language see the archive.' );
				$this->assertSame( 'hidden_edition', Alternates::current()->verdict->reason );
				$this->assertSame( array(), $head['hreflang'] );
			}
		);

		foreach ( array( 'http://example.org/de/wp-sitemap-taxonomies-topic-1.xml', 'http://example.org/wp-sitemap-taxonomies-topic-1.xml' ) as $url ) {
			foreach ( $this->sitemap( $url ) as $links ) {
				$this->assertArrayNotHasKey( 'de-AT', $links );
			}
		}
	}

	public function test_the_page_report_answers_as_the_head_does(): void {
		$report = ( new PageReport() )->for_url( Actor::command_line(), 'http://example.org/at/topic/muehlen/' );

		$this->assertSame( 'de-at', $report['edition'] );
		$this->assertSame( 'term', $report['request'] );
		$this->assertTrue( $report['indexable'] );
		$this->assertNull( $report['reason'] );
		$this->assertTrue( $report['hreflang'] );
		$this->assertSame( 'http://example.org/at/topic/muehlen/', $report['canonical'] );
		$this->assertSame( 'http://example.org/topic/grinders/', $report['x_default'] );

		$head = $this->head( 'http://example.org/at/topic/muehlen/' );
		$this->assertSame( $head['hreflang'], array_column( $report['alternates'], 'url', 'hreflang' ) + array( 'x-default' => $report['x_default'] ) );
		$this->assertSame( $head['canonical'], array( $report['canonical'] ) );
	}

	public function test_a_market_languages_sitemap_lists_every_term_archive_that_lists_something_there(): void {
		$grinders = array(
			'en'        => 'http://example.org/topic/grinders/',
			'de'        => 'http://example.org/de/topic/muehlen/',
			'de-AT'     => 'http://example.org/at/topic/muehlen/',
			'x-default' => 'http://example.org/topic/grinders/',
		);
		$filters  = array(
			'de'    => 'http://example.org/de/topic/filter/',
			'de-AT' => 'http://example.org/at/topic/kaffeefilter/',
		);

		$this->assertSame(
			array(
				'http://example.org/at/topic/kaffeefilter/' => $filters,
				'http://example.org/at/topic/kannen/'  => array(),
				'http://example.org/at/topic/muehlen/' => $grinders,
			),
			$this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-topic-1.xml' ),
			'Its own terms and the one it shows, each once; not the German term whose address is taken, nor the one with nothing shown in it.'
		);
		$this->assertSame(
			array(
				'http://example.org/de/topic/filter/'  => $filters,
				'http://example.org/de/topic/kannen/'  => array(),
				'http://example.org/de/topic/muehlen/' => $grinders,
				'http://example.org/de/topic/tassen/'  => array(),
			),
			$this->sitemap( 'http://example.org/de/wp-sitemap-taxonomies-topic-1.xml' )
		);
		$this->assertSame( array( 'http://example.org/topic/grinders/' => $grinders ), $this->sitemap( 'http://example.org/wp-sitemap-taxonomies-topic-1.xml' ) );
	}

	public function test_a_market_languages_sitemap_is_paged_like_the_others_and_follows_its_pages(): void {
		global $wpdb;

		add_filter( 'wp_sitemaps_max_urls', static fn (): int => 2 );

		$this->visit( 'http://example.org/at/wp-sitemap.xml' );
		$provider = wp_sitemaps_get_server()->registry->get_provider( 'taxonomies' );
		$this->assertSame( 2, $provider->get_max_num_pages( 'topic' ) );

		// WordPress remembers the count, as for the other languages.
		$before = $wpdb->num_queries;
		$this->assertSame( 2, $provider->get_max_num_pages( 'topic' ) );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertContains( 'http://example.org/at/wp-sitemap-taxonomies-topic-2.xml', array_column( $provider->get_sitemap_entries(), 'loc' ) );

		$first  = array_keys( $this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-topic-1.xml' ) );
		$second = array_keys( $this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-topic-2.xml', 'topic', 2 ) );
		$this->assertCount( 2, $first );
		$this->assertCount( 1, $second );
		$this->assertSame( array(), array_intersect( $first, $second ) );

		// WordPress's term queries notice a changed term, not a page left out of a market.
		$this->assertSame( 2, $provider->get_max_num_pages( 'topic' ) );
		$this->leave_out( 'handmuehle' );
		$this->assertSame( 1, $provider->get_max_num_pages( 'topic' ) );
		$this->assertArrayNotHasKey( 'http://example.org/at/topic/muehlen/', $this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-topic-1.xml' ) );
	}

	public function test_the_markets_own_categories_count_their_market_pages_without_being_chosen(): void {
		$this->choose_types( array( 'page', 'post' ) );

		$recipes    = $this->named_term( 'de', 'rezepte', 'category' );
		$recipes_at = $this->named_term( 'de-at', 'rezepte-at', 'category' );
		$tips       = $this->named_term( 'de', 'tipps', 'category' );
		$this->link( ObjectRef::TERM, $recipes, $recipes_at );
		$this->page_with(
			'de',
			'category',
			array( $recipes, $tips ),
			array(
				'post_type' => 'post',
				'post_name' => 'melange',
			)
		);

		// Posts without a category of their own land in the default one, which holds none here.
		$this->assertSame(
			array( 'http://example.org/at/category/rezepte-at/' ),
			array_keys( $this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-category-1.xml', 'category' ) )
		);

		$this->choose_taxonomies( array( 'topic', 'category' ) );
		$this->assertSame(
			array( 'http://example.org/at/category/rezepte-at/', 'http://example.org/at/category/tipps/' ),
			array_keys( $this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-category-1.xml', 'category' ) )
		);
	}

	public function test_a_language_without_market_pages_keeps_its_own_sitemap_query(): void {
		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = (string) $query;

			return $query;
		};

		add_filter( 'query', $capture );

		try {
			$german   = array_keys( $this->sitemap( 'http://example.org/de/wp-sitemap-taxonomies-topic-1.xml' ) );
			$austrian = array_keys( $this->sitemap( 'http://example.org/at/wp-sitemap-taxonomies-topic-1.xml' ) );
		} finally {
			remove_filter( 'query', $capture );
		}

		$this->assertSame(
			array(
				'http://example.org/de/topic/filter/',
				'http://example.org/de/topic/kannen/',
				'http://example.org/de/topic/muehlen/',
				'http://example.org/de/topic/tassen/',
			),
			$german
		);
		$this->assertSame( array( 'http://example.org/at/topic/kannen/' ), $austrian, 'Only terms with pages of its own.' );
		$this->assertNotSame( array(), $queries );

		foreach ( $queries as $query ) {
			$this->assertStringNotContainsString( 'sitechorus_sm', $query );
			$this->assertStringNotContainsString( 'sitechorus_lg', $query );
		}
	}
}
