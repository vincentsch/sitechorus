<?php
/**
 * Market pages for search engines with no SEO plugin: their indexability,
 * canonical, hreflang, Open Graph locales and the page report.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\Counterparts;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Seo\PageReport;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\MarketsTestCase;

final class MarketPagesSearchTest extends MarketsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		register_post_type(
			'product',
			array(
				'public'      => true,
				'has_archive' => 'products',
				'rewrite'     => array( 'slug' => 'product' ),
			)
		);
		$this->use_permalinks( '/%postname%/' );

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

		// German only, in no group.
		$this->ids['ratgeber'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ratgeber',
				'post_title' => 'Ratgeber',
			)
		);
		// English only: English is no language of the market's base language.
		$this->ids['imprint'] = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'imprint',
				'post_title' => 'Imprint',
			)
		);
		// Posts are not shown as market pages.
		$this->ids['notiz'] = $this->post_in(
			'de',
			array(
				'post_name'  => 'notiz',
				'post_title' => 'Notiz',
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

	public function tear_down(): void {
		unregister_post_type( 'product' );

		parent::tear_down();
	}

	/**
	 * The search engine part of a page's head: robots, WordPress's
	 * canonical and SiteChorus's tags.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private function head( string $url ): string {
		$this->visit( $url );
		do_action( 'wp' );

		ob_start();
		wp_robots();
		rel_canonical();
		HeadTags::alternates();

		return (string) ob_get_clean();
	}

	/**
	 * The hreflang links of a head, language => address.
	 *
	 * @param string $head Head markup.
	 * @return array<string,string>
	 */
	private static function hreflang( string $head ): array {
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $head, $found, PREG_SET_ORDER );

		$links = array();

		foreach ( $found as $match ) {
			$links[ $match[1] ] = html_entity_decode( $match[2] );
		}

		return $links;
	}

	/**
	 * The canonical addresses of a head.
	 *
	 * @param string $head Head markup.
	 * @return list<string>
	 */
	private static function canonicals( string $head ): array {
		preg_match_all( "#<link rel=[\"']canonical[\"'] href=[\"']([^\"']+)[\"']#", $head, $found );

		return array_values( array_map( 'html_entity_decode', $found[1] ) );
	}

	/**
	 * The Open Graph locales of a head, the page's first.
	 *
	 * @param string $head Head markup.
	 * @return list<string>
	 */
	private static function open_graph_locales( string $head ): array {
		preg_match_all( '#<meta property="og:locale(?::alternate)?" content="([^"]+)"#', $head, $found );

		return array_values( $found[1] );
	}

	public function test_a_market_page_is_judged_as_its_post_with_its_market_address_as_canonical(): void {
		$head = $this->head( 'http://example.org/at/leitfaden/' );

		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id() );
		$this->assertTrue( Alternates::current()->verdict->indexable );
		$this->assertNull( Alternates::current()->verdict->reason, 'Never a stand-in.' );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertSame( array( 'http://example.org/at/leitfaden/' ), self::canonicals( $head ) );
		$this->assertSame( array( 'de_AT', 'en_US', 'de_DE' ), self::open_graph_locales( $head ), 'The Open Graph locales follow the hreflang set.' );

		update_option( 'blog_public', '0' );
		$this->head( 'http://example.org/at/leitfaden/' );
		$this->assertSame( 'blog_not_public', Alternates::current()->verdict->reason );
	}

	public function test_every_page_of_the_group_prints_the_same_hreflang_set(): void {
		$expected = array(
			'en'        => 'http://example.org/guide/',
			'de'        => 'http://example.org/de/leitfaden/',
			'de-AT'     => 'http://example.org/at/leitfaden/',
			'x-default' => 'http://example.org/guide/',
		);

		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/at/leitfaden/' ) ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/de/leitfaden/' ) ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/guide/' ) ) );

		// A page in no group has its market page as its one other version; English, the x-default, has none.
		$alone = array(
			'de'    => 'http://example.org/de/ratgeber/',
			'de-AT' => 'http://example.org/at/ratgeber/',
		);

		$this->assertSame( $alone, self::hreflang( $this->head( 'http://example.org/at/ratgeber/' ) ) );
		$this->assertSame( $alone, self::hreflang( $this->head( 'http://example.org/de/ratgeber/' ) ) );
	}

	public function test_a_page_not_assigned_to_a_language_yet_and_its_market_page_name_each_other(): void {
		global $wpdb;

		// A market of the main language, whose pages may wait for the background assignment.
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language'       => 'en-GB',
				'locale'         => 'en_GB',
				'address'        => array(
					'mode'   => 'prefix',
					'prefix' => 'uk',
				),
				'market'         => array( 'country' => 'GB' ),
				'content_policy' => 'market_pages',
			)
		);
		$this->use_permalinks( '/%postname%/' );
		$wpdb->delete(
			( new IndexTable() )->name(),
			array(
				'object_type' => 'post',
				'object_id'   => $this->ids['imprint'],
			)
		);
		IndexTable::changed();
		Counterparts::forget();
		MarketPages::forget();

		$expected = array(
			'en'        => 'http://example.org/imprint/',
			'en-GB'     => 'http://example.org/uk/imprint/',
			'x-default' => 'http://example.org/imprint/',
		);
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/imprint/' ) ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/uk/imprint/' ) ) );
	}

	public function test_a_page_with_one_version_prints_no_hreflang(): void {
		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/imprint/' ) ) );
		$this->assertSame( 'no_counterparts', Alternates::current()->exclusion() );

		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/de/notiz/' ) ), 'Its type is not shown as market pages.' );
		$this->assertSame( 'no_counterparts', Alternates::current()->exclusion() );
	}

	public function test_a_page_left_out_of_the_market_has_no_market_version_and_a_draft_there_gives_way(): void {
		add_post_meta( $this->ids['ratgeber'], MarketPages::MARK, 'de-at' );
		MarketPages::forget();

		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/de/ratgeber/' ) ) );

		$draft = $this->post_in(
			'de-at',
			array(
				'post_type'   => 'page',
				'post_name'   => 'leitfaden-at',
				'post_title'  => 'Leitfaden AT',
				'post_status' => 'draft',
			)
		);
		$this->link( 'post', $this->ids['guide'], $this->ids['leitfaden'], $draft );
		MarketPages::forget();

		$this->assertSame( 'http://example.org/at/leitfaden/', self::hreflang( $this->head( 'http://example.org/de/leitfaden/' ) )['de-AT'] ?? null, 'A draft there does not count.' );
	}

	public function test_a_market_front_page_has_the_alternates_of_its_group(): void {
		$expected = array(
			'en'        => 'http://example.org/',
			'de'        => 'http://example.org/de/',
			'de-AT'     => 'http://example.org/at/',
			'x-default' => 'http://example.org/',
		);

		$head = $this->head( 'http://example.org/at/' );

		$this->assertSame( $this->ids['startseite'], get_queried_object_id() );
		$this->assertTrue( Alternates::current()->verdict->indexable, 'Never a stand-in.' );
		$this->assertSame( array( 'http://example.org/at/' ), self::canonicals( $head ) );
		$this->assertSame( $expected, self::hreflang( $head ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/de/' ) ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/' ) ) );
	}

	public function test_the_posts_page_is_shown_as_a_market_page_with_what_the_market_lists(): void {
		$blog    = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'blog',
				'post_title' => 'Blog',
			)
		);
		$journal = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'journal',
				'post_title' => 'Journal',
			)
		);
		$this->link( 'post', $blog, $journal );
		$this->post_in( 'en', array( 'post_title' => 'Note' ) );
		update_option( 'page_for_posts', $blog );
		$this->choose_types( array( 'page', 'post' ) );

		$expected = array(
			'en'        => 'http://example.org/blog/',
			'de'        => 'http://example.org/de/journal/',
			'de-AT'     => 'http://example.org/at/journal/',
			'x-default' => 'http://example.org/blog/',
		);

		$this->assertNull( $this->request( 'http://example.org/at/journal/' ), 'Served, not sent to its own address.' );
		$this->assertTrue( is_home() );
		$this->assertSame( $journal, get_queried_object_id() );
		$this->assertSame( array( 'Notiz' ), $this->main_query_titles(), 'What the market language shows, not the German list as such.' );

		$head = $this->head( 'http://example.org/at/journal/' );
		$this->assertTrue( Alternates::current()->verdict->indexable, 'Never a stand-in.' );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertSame( $expected, self::hreflang( $head ) );
		$this->assertSame( 'http://example.org/at/journal/', get_post_type_archive_link( 'post' ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/de/journal/' ) ) );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/blog/' ) ) );

		// Without posts of its own or as market pages, the market's posts page lists nothing: no version of the others.
		$this->choose_types( array( 'page' ) );
		$this->head( 'http://example.org/at/journal/' );
		$this->assertSame( array(), $this->main_query_titles() );
		$this->assertFalse( Alternates::current()->verdict->indexable );
		$this->assertArrayNotHasKey( 'de-AT', self::hreflang( $this->head( 'http://example.org/de/journal/' ) ) );
	}

	public function test_a_post_type_archive_counts_market_pages_as_its_own(): void {
		$this->choose_types( array( 'page', 'product' ) );
		$this->post_in(
			'de',
			array(
				'post_type'  => 'product',
				'post_name'  => 'spaten',
				'post_title' => 'Spaten',
			)
		);

		$expected = array(
			'de'    => 'http://example.org/de/products/',
			'de-AT' => 'http://example.org/at/products/',
		);

		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/at/products/' ) ) );
		$this->assertTrue( Alternates::current()->verdict->indexable );
		$this->assertSame( $expected, self::hreflang( $this->head( 'http://example.org/de/products/' ) ) );

		// Without market pages of the type, the Austrian archive lists nothing of its own.
		$this->choose_types( array( 'page' ) );
		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/de/products/' ) ) );
	}

	public function test_a_hidden_market_language_keeps_its_hidden_answer_and_is_no_version(): void {
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		MarketPages::forget();

		$this->as_role(
			'administrator',
			function (): void {
				$this->head( 'http://example.org/at/leitfaden/' );
				$this->assertSame( 'hidden_edition', Alternates::current()->verdict->reason );

				// Those who may see it find the market page in the switcher, never in the hreflang links.
				$head = $this->head( 'http://example.org/guide/' );
				$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( self::hreflang( $head ) ) );
				$this->assertSame( array( Target::VERSION, 'http://example.org/at/leitfaden/' ), self::targets()['de-at'] ?? null );
			}
		);

		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/de/ratgeber/' ) ) );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( self::hreflang( $this->head( 'http://example.org/de/leitfaden/' ) ) ) );
		$this->assertArrayNotHasKey( 'de-at', self::targets() );
	}

	/**
	 * The page visited last's versions: address and whether it is the page
	 * itself, by edition.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	private static function versions(): array {
		$versions = array();

		foreach ( Alternates::current()->versions() as $version ) {
			$versions[ $version->edition->id ] = array( $version->url, $version->current );
		}

		return $versions;
	}

	/**
	 * The language switcher's targets on the page visited last: kind and
	 * address, by edition.
	 *
	 * @return array<string,array{0:string,1:string|null}>
	 */
	private static function targets(): array {
		$targets = array();

		foreach ( Targets::for_page( Alternates::current(), 'home' ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}

		return $targets;
	}

	public function test_a_market_page_is_the_current_version_and_the_others_are_its_posts_own(): void {
		$this->head( 'http://example.org/at/leitfaden/' );

		$this->assertSame(
			array(
				'en'    => array( 'http://example.org/guide/', false ),
				'de'    => array( 'http://example.org/de/leitfaden/', false ),
				'de-at' => array( 'http://example.org/at/leitfaden/', true ),
			),
			self::versions()
		);
		$this->assertSame(
			array(
				'en'    => array( Target::VERSION, 'http://example.org/guide/' ),
				'de'    => array( Target::VERSION, 'http://example.org/de/leitfaden/' ),
				'de-at' => array( Target::CURRENT, 'http://example.org/at/leitfaden/' ),
			),
			self::targets()
		);

		$this->head( 'http://example.org/guide/' );

		$this->assertSame(
			array(
				'en'    => array( 'http://example.org/guide/', true ),
				'de'    => array( 'http://example.org/de/leitfaden/', false ),
				'de-at' => array( 'http://example.org/at/leitfaden/', false ),
			),
			self::versions()
		);
		$this->assertSame( array( Target::VERSION, 'http://example.org/at/leitfaden/' ), self::targets()['de-at'] ?? null );

		$this->head( 'http://example.org/de/leitfaden/' );
		$this->assertSame( array( Target::VERSION, 'http://example.org/at/leitfaden/' ), self::targets()['de-at'] ?? null );
	}

	public function test_a_date_archive_the_market_language_shows_nothing_of_is_no_version(): void {
		$this->post_in(
			'en',
			array(
				'post_name'  => 'harvest',
				'post_title' => 'Harvest',
				'post_date'  => '2026-11-05 10:00:00',
			)
		);
		$this->post_in(
			'de',
			array(
				'post_name'  => 'ernte',
				'post_title' => 'Ernte',
				'post_date'  => '2026-11-06 10:00:00',
			)
		);

		// It has no posts of its own then, and posts are not shown as market pages.
		$this->head( 'http://example.org/2026/11/' );
		$this->assertNotSame( Target::VERSION, self::targets()['de-at'][0] ?? null );
		$this->visit( 'http://example.org/at/2026/11/' );
		$this->assertTrue( is_404() );

		$this->choose_types( array( 'page', 'post' ) );

		$this->head( 'http://example.org/2026/11/' );
		$this->assertSame( array( Target::VERSION, 'http://example.org/at/2026/11/' ), self::targets()['de-at'] ?? null );
		$this->visit( 'http://example.org/at/2026/11/' );
		$this->assertFalse( is_404() );
	}

	public function test_the_page_report_answers_a_market_address_as_its_head_prints_it(): void {
		$report = ( new PageReport() )->for_url( Actor::command_line(), 'http://example.org/at/leitfaden/' );

		$this->assertSame( 'de-at', $report['edition'] );
		$this->assertSame( 'singular', $report['request'] );
		$this->assertTrue( $report['indexable'] );
		$this->assertNull( $report['reason'] );
		$this->assertTrue( $report['hreflang'] );
		$this->assertSame( 'http://example.org/at/leitfaden/', $report['canonical'] );
		$this->assertSame(
			array(
				array(
					'edition'  => 'en',
					'hreflang' => 'en',
					'url'      => 'http://example.org/guide/',
				),
				array(
					'edition'  => 'de',
					'hreflang' => 'de',
					'url'      => 'http://example.org/de/leitfaden/',
				),
				array(
					'edition'  => 'de-at',
					'hreflang' => 'de-AT',
					'url'      => 'http://example.org/at/leitfaden/',
				),
			),
			$report['alternates']
		);
		$this->assertSame( 'http://example.org/guide/', $report['x_default'] );

		$head  = $this->head( 'http://example.org/at/leitfaden/' );
		$links = array_column( $report['alternates'], 'url', 'hreflang' ) + array( 'x-default' => $report['x_default'] );
		$this->assertSame( self::hreflang( $head ), $links );
		$this->assertSame( array( $report['canonical'] ), self::canonicals( $head ) );
	}
}
