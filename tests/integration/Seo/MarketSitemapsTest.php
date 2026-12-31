<?php
/**
 * WordPress's built-in sitemaps on a site with market pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SimpleXMLElement;
use SiteChorus\Content\PageFacts;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\Integrations\SitemapRenderer;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketSitemapsTest extends MarketsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();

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

		$this->ids['ratgeber']  = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ratgeber',
				'post_title' => 'Ratgeber',
			)
		);
		$this->ids['impressum'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'impressum',
				'post_title' => 'Impressum',
			)
		);
		add_post_meta( $this->ids['impressum'], MarketPages::MARK, 'de-at' );
		$this->ids['kontakt'] = $this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_name'  => 'kontakt',
				'post_title' => 'Kontakt',
			)
		);
		$this->ids['notiz']   = $this->post_in(
			'de',
			array(
				'post_name'  => 'notiz',
				'post_title' => 'Notiz',
			)
		);
		MarketPages::forget();
	}

	/**
	 * The entries of a child sitemap, as WordPress's provider lists them at an address.
	 *
	 * @param string $url      Address the sitemap is served at.
	 * @param string $subtype  Post type or taxonomy.
	 * @param string $provider `posts` or `taxonomies`.
	 * @return list<string>
	 */
	private function locations( string $url, string $subtype, string $provider = 'posts' ): array {
		$this->visit( $url );

		$list = wp_sitemaps_get_server()->registry->get_provider( $provider )->get_url_list( 1, $subtype );
		$locs = array_values( array_map( static fn ( array $entry ): string => (string) $entry['loc'], $list ) );

		sort( $locs );

		return $locs;
	}

	/**
	 * The alternates of each entry of a child sitemap as WordPress renders it
	 * at an address: address => language => address.
	 *
	 * @param string $url     Address the sitemap is served at.
	 * @param string $subtype Post type.
	 * @return array<string,array<string,string>>
	 */
	private function alternates( string $url, string $subtype ): array {
		$this->visit( $url );

		$server = wp_sitemaps_get_server();
		$this->assertInstanceOf( SitemapRenderer::class, $server->renderer );

		$urlset = new SimpleXMLElement( (string) $server->renderer->get_sitemap_xml( $server->registry->get_provider( 'posts' )->get_url_list( 1, $subtype ) ) );
		$found  = array();

		foreach ( $urlset->url as $entry ) {
			$links = array();

			foreach ( $entry->children( 'http://www.w3.org/1999/xhtml' )->link as $link ) {
				$attributes                                = $link->attributes();
				$links[ (string) $attributes['hreflang'] ] = (string) $attributes['href'];
			}

			$found[ (string) $entry->loc ] = $links;
		}

		return $found;
	}

	public function test_a_market_languages_sitemap_lists_its_own_pages_and_its_market_pages_at_their_market_addresses(): void {
		// WordPress lists the home, which lists the latest posts, first.
		$this->assertSame(
			array(
				'http://example.org/at/',
				'http://example.org/at/kontakt/',
				'http://example.org/at/leitfaden/',
				'http://example.org/at/ratgeber/',
			),
			$this->locations( 'http://example.org/at/wp-sitemap-posts-page-1.xml', 'page' ),
			'Each once; the page left out of the market is not there.'
		);
		$this->assertSame( array(), $this->locations( 'http://example.org/at/wp-sitemap-posts-post-1.xml', 'post' ), 'Posts are not shown as market pages.' );

		// The German sitemap keeps its pages at their own addresses.
		$this->assertSame(
			array(
				'http://example.org/de/',
				'http://example.org/de/impressum/',
				'http://example.org/de/leitfaden/',
				'http://example.org/de/ratgeber/',
			),
			$this->locations( 'http://example.org/de/wp-sitemap-posts-page-1.xml', 'page' )
		);
	}

	public function test_a_translator_reads_the_same_market_sitemap_as_a_visitor(): void {
		// German (Switzerland) falls back to German (Austria), which is hidden, then to German.
		$this->add_switzerland();
		$this->add_page_taxonomies();
		$topic = $this->named_term( 'de', 'preise' );
		$this->link( 'term', $topic, $this->named_term( 'de-at', 'preise-at' ) );
		$page = $this->page_with(
			'de',
			'topic',
			array( $topic ),
			array(
				'post_name'  => 'preise',
				'post_title' => 'Preise',
			)
		);
		$this->link(
			'post',
			$page,
			$this->post_in(
				'de-at',
				array(
					'post_type'  => 'page',
					'post_name'  => 'preise-at',
					'post_title' => 'Preise',
				)
			)
		);
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		MarketPages::forget();
		MarketTerms::forget();

		$sitemaps = fn (): array => array(
			$this->locations( 'http://example.org/ch/wp-sitemap-posts-page-1.xml', 'page' ),
			$this->locations( 'http://example.org/ch/wp-sitemap-taxonomies-topic-1.xml', 'topic', 'taxonomies' ),
		);
		$visitor  = $sitemaps();
		$this->assertContains( 'http://example.org/ch/preise/', $visitor[0], 'Visitors get the German page, as German (Austria) is hidden.' );
		$this->assertSame( array( 'http://example.org/ch/topic/preise/' ), $visitor[1] );

		// Someone who may see hidden languages would get German (Austria)'s versions on the market's pages, but not in its sitemap.
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$this->assertSame( $visitor, $sitemaps() );
	}

	public function test_market_pages_are_among_the_alternates_in_every_sitemap(): void {
		$group = array(
			'en'        => 'http://example.org/guide/',
			'de'        => 'http://example.org/de/leitfaden/',
			'de-AT'     => 'http://example.org/at/leitfaden/',
			'x-default' => 'http://example.org/guide/',
		);
		$alone = array(
			'de'    => 'http://example.org/de/ratgeber/',
			'de-AT' => 'http://example.org/at/ratgeber/',
		);

		$austrian = $this->alternates( 'http://example.org/at/wp-sitemap-posts-page-1.xml', 'page' );
		$this->assertSame( $group, $austrian['http://example.org/at/leitfaden/'] );
		$this->assertSame( $alone, $austrian['http://example.org/at/ratgeber/'] );
		$this->assertSame( array(), $austrian['http://example.org/at/kontakt/'], 'Its own page has no other version.' );

		$german = $this->alternates( 'http://example.org/de/wp-sitemap-posts-page-1.xml', 'page' );
		$this->assertSame( $group, $german['http://example.org/de/leitfaden/'] );
		$this->assertSame( $alone, $german['http://example.org/de/ratgeber/'] );
		$this->assertSame( array(), $german['http://example.org/de/impressum/'], 'Left out of the market, it has no market version.' );

		$english = $this->alternates( 'http://example.org/wp-sitemap-posts-page-1.xml', 'page' );
		$this->assertSame( $group, $english['http://example.org/guide/'] );
	}

	public function test_a_market_front_page_is_listed_at_the_market_languages_home(): void {
		$home       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'home',
				'post_title' => 'Home',
			)
		);
		$startseite = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'startseite',
				'post_title' => 'Startseite',
			)
		);
		$this->link( 'post', $home, $startseite );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );

		$this->assertContains( 'http://example.org/at/', $this->locations( 'http://example.org/at/wp-sitemap-posts-page-1.xml', 'page' ) );
		$this->assertSame(
			array(
				'en'        => 'http://example.org/',
				'de'        => 'http://example.org/de/',
				'de-AT'     => 'http://example.org/at/',
				'x-default' => 'http://example.org/',
			),
			$this->alternates( 'http://example.org/at/wp-sitemap-posts-page-1.xml', 'page' )['http://example.org/at/']
		);
	}

	/**
	 * The author archives a users sitemap lists at an address.
	 *
	 * @param string $url Address the sitemap is served at.
	 * @return list<string>
	 */
	private function author_locations( string $url ): array {
		$this->visit( $url );

		$list = wp_sitemaps_get_server()->registry->get_provider( 'users' )->get_url_list( 1 );
		$locs = array_values( array_map( static fn ( array $entry ): string => (string) $entry['loc'], $list ) );

		sort( $locs );

		return $locs;
	}

	public function test_a_market_languages_users_sitemap_lists_the_authors_its_author_archives_count(): void {
		$editor = self::factory()->user->create(
			array(
				'user_nicename' => 'redakteur',
				'role'          => 'author',
			)
		);
		$writer = self::factory()->user->create(
			array(
				'user_nicename' => 'autorin',
				'role'          => 'author',
			)
		);

		// A page of its own and a German post: its author archives list neither.
		wp_update_post(
			array(
				'ID'          => $this->ids['kontakt'],
				'post_author' => $editor,
			)
		);
		wp_update_post(
			array(
				'ID'          => $this->ids['notiz'],
				'post_author' => $writer,
			)
		);

		$this->assertSame( array(), $this->author_locations( 'http://example.org/at/wp-sitemap-users-1.xml' ) );
		$this->visit( 'http://example.org/at/author/redakteur/' );
		do_action( 'wp' );
		$this->assertSame( 'no_own_content', Alternates::current()->verdict->reason );

		// A post of its own.
		$this->post_in(
			'de-at',
			array(
				'post_name'   => 'neuigkeit',
				'post_title'  => 'Neuigkeit',
				'post_author' => $editor,
			)
		);
		$this->assertSame( array( 'http://example.org/at/author/redakteur/' ), $this->author_locations( 'http://example.org/at/wp-sitemap-users-1.xml' ) );

		// Posts shown as market pages count, as its author archives list them.
		$this->choose_types( array( 'page', 'post' ) );
		$this->assertSame(
			array( 'http://example.org/at/author/autorin/', 'http://example.org/at/author/redakteur/' ),
			$this->author_locations( 'http://example.org/at/wp-sitemap-users-1.xml' )
		);
		$this->visit( 'http://example.org/at/author/autorin/' );
		do_action( 'wp' );
		$this->assertTrue( Alternates::current()->verdict->indexable );
	}

	public function test_an_archive_counts_its_market_pages_anew_once_the_permalinks_change(): void {
		$this->choose_types( array( 'post' ) );
		$this->use_permalinks( '/%year%/%postname%/' );

		foreach ( array(
			'de'    => '2025-01-05 10:00:00',
			'de-at' => '2026-01-05 10:00:00',
		) as $edition => $date ) {
			$this->post_in(
				$edition,
				array(
					'post_name' => 'neues',
					'post_date' => $date,
				)
			);
		}

		$shows_2025 = static function (): bool {
			MarketPages::forget();

			return PageFacts::editions_with_own( array( 'post' ), array( 'de-at' ), 0, array( '2025-01-01 00:00:00', '2026-01-01 00:00:00' ) )['de-at'];
		};

		$this->assertTrue( $shows_2025(), 'The German post of 2025 has an address of its own in German (Austria).' );
		$this->use_permalinks( '/%postname%/' );
		$this->assertFalse( $shows_2025(), 'The post of 2026 has that address now.' );
	}

	public function test_a_site_without_market_pages_asks_nothing_more(): void {
		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = (string) $query;

			return $query;
		};

		add_filter( 'query', $capture );

		try {
			$this->alternates( 'http://example.org/de/wp-sitemap-posts-page-1.xml', 'page' );
			$this->visit( 'http://example.org/de/leitfaden/' );
			do_action( 'wp' );
			Alternates::current()->hreflang();
			PageFacts::editions_with_own( array( 'page' ), array( 'en', 'de', 'de-at' ) );
		} finally {
			remove_filter( 'query', $capture );
		}

		$this->assertNotSame( array(), $queries );

		foreach ( $queries as $query ) {
			// The groups' batch carries each member's marks as a column of rows it reads anyway; no query reads marks on its own.
			if ( ! str_contains( $query, 'AS sitechorus_marks' ) ) {
				$this->assertStringNotContainsString( MarketPages::MARK, $query );
			}
			$this->assertStringNotContainsString( 'sitechorus_sm', $query );
		}
	}
}
