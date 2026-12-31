<?php
/**
 * Pages a site serves from its own rewrite rules, with no SEO plugin.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use RuntimeException;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Seo\PageReport;
use SiteChorus\Seo\RequestType;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\CatalogRoutes;
use SiteChorus\Tests\Support\MarketsTestCase;

/**
 * A catalog page WordPress takes for its home page, or one a page carries,
 * becomes a page of type `route` with the addresses the site gives; an
 * answer that cannot be right leaves the page as it is without the filter.
 */
final class OwnRoutesTest extends MarketsTestCase {

	private const CATALOG = array(
		'en'    => 'http://example.org/preisvergleich/handmuehlen/',
		'de'    => 'http://example.org/de/preisvergleich/handmuehlen/',
		'de-at' => 'http://example.org/at/preisvergleich/handmuehlen/',
	);

	/**
	 * The site's catalog.
	 *
	 * @var CatalogRoutes
	 */
	private CatalogRoutes $catalog;

	public function set_up(): void {
		parent::set_up();

		$this->catalog = new CatalogRoutes();
		$this->catalog->register();
		$this->post_in( 'en', array( 'post_title' => 'Latest news' ) );
		$this->post_in( 'de', array( 'post_title' => 'Neuigkeiten' ) );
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
	 * Run something whose errors go to a log of its own.
	 *
	 * @param callable():void $run What to run.
	 * @return string The log.
	 */
	private function logged( callable $run ): string {
		$log = (string) wp_tempnam( 'own-routes' );
		$old = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Captures the log line this test checks, then restores it.

		try {
			$run();
		} finally {
			ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the log.
		}

		return (string) file_get_contents( $log );
	}

	public function test_a_page_wordpress_takes_for_its_home_names_itself_and_its_versions(): void {
		$versions = array(
			'en'        => self::CATALOG['en'],
			'de'        => self::CATALOG['de'],
			'de-AT'     => self::CATALOG['de-at'],
			'x-default' => self::CATALOG['en'],
		);

		foreach ( self::CATALOG as $edition => $url ) {
			$this->catalog->calls['versions'] = 0;
			$head                             = $this->head( $url );

			$this->assertTrue( is_home(), 'WordPress takes it for the home listing posts.' );
			$this->assertSame( $edition, CurrentRequest::edition()->id );
			$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
			$this->assertTrue( Alternates::current()->verdict->indexable );
			$this->assertSame( array( $url ), $head['canonical'] );
			$this->assertSame( $versions, $head['hreflang'] );
			$this->assertStringNotContainsString( 'noindex', $head['robots'] );
			$this->assertSame( 1, $this->catalog->calls['versions'], 'The site is asked once per page.' );
		}
	}

	public function test_the_request_decides_the_page_whatever_its_query_string_or_a_static_front_page(): void {
		$front = $this->post_in( 'en', array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		$head = $this->head( self::CATALOG['de'] . '?utm_source=mail' );
		$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
		$this->assertSame( array( self::CATALOG['de'] ), $head['canonical'] );

		// The front page itself, and every page that is none of the catalog's, stay what they are.
		$head = $this->head( 'http://example.org/' );
		$this->assertSame( RequestType::FRONT_PAGE, Alternates::current()->type );
		$this->assertSame( array( 'http://example.org/' ), $head['canonical'] );

		$this->catalog->calls['versions'] = 0;
		$this->visit( 'http://example.org/?s=news' );
		$this->assertSame( RequestType::SEARCH, Alternates::current()->type );
		$this->visit( 'http://example.org/nothing-here/' );
		$this->assertSame( RequestType::NOT_FOUND, Alternates::current()->type );
		$this->assertSame( 0, $this->catalog->calls['versions'], 'No search and no 404 is a page of the site\'s own.' );
	}

	public function test_a_page_that_carries_the_route_gives_it_its_address(): void {
		$page = $this->post_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'angebote-vorlage',
			)
		);
		$this->catalog->register( $page );
		// Pages are no market pages here, so the German page itself leads out of German (Austria).
		$this->choose_types( array( 'post' ) );

		$expected = array(
			'de'    => 'http://example.org/de/angebote/teekannen/',
			'de-AT' => 'http://example.org/at/angebote/teekannen/',
		);

		foreach ( $expected as $url ) {
			$this->assertNull( $this->request( $url ), $url );
			$head = $this->head( $url );

			$this->assertSame( $page, get_queried_object_id() );
			$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
			$this->assertSame( array( $url ), $head['canonical'], 'WordPress prints the canonical of a page, with the address of the route.' );
			$this->assertSame( $expected, $head['hreflang'] );
		}

		$this->assertSame(
			array(
				'location' => 'http://example.org/de/angebote-vorlage/',
				'status'   => 301,
			),
			$this->request( 'http://example.org/at/?page_id=' . $page )
		);
		$this->assertSame( array( 'http://example.org/de/angebote-vorlage/' ), $this->head( 'http://example.org/de/angebote-vorlage/' )['canonical'] );
	}

	public function test_a_route_carried_by_a_page_with_a_password_names_no_versions(): void {
		$page = $this->post_in(
			'de',
			array(
				'post_type'     => 'page',
				'post_name'     => 'angebote-vorlage',
				'post_password' => 'secret',
			)
		);
		$this->catalog->register( $page );
		$this->choose_types( array( 'post' ) );

		$url = 'http://example.org/de/angebote/teekannen/';
		$this->assertNull( $this->request( $url ) );
		$head = $this->head( $url );

		$this->assertSame( $page, get_queried_object_id() );
		$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
		$this->assertSame( 'password_protected', Alternates::current()->verdict->reason, 'The page asks for a password at the address of the route as at its own.' );
		$this->assertSame( array(), $head['hreflang'] );
		$this->assertSame( array( $url ), $head['canonical'], 'A page with a password keeps its canonical.' );
		$this->assertStringNotContainsString( 'noindex', $head['robots'] );

		wp_update_post(
			array(
				'ID'            => $page,
				'post_password' => '',
			)
		);
		$this->assertNull( $this->request( $url ) );
		$this->assertSame( array( 'de', 'de-AT' ), array_keys( $this->head( $url )['hreflang'] ) );
	}

	public function test_later_pages_name_themselves_and_no_versions(): void {
		update_option( 'posts_per_page', 1 );
		$this->post_in( 'de', array( 'post_title' => 'Noch mehr Neuigkeiten' ) );

		$head = $this->head( self::CATALOG['de'] . 'page/2/' );

		$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
		$this->assertSame( 2, Alternates::current()->page );
		$this->assertSame( array( self::CATALOG['de'] . 'page/2/' ), $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'] );
		$this->assertSame( RequestType::EXCLUDED_PAGE, Alternates::current()->exclusion() );
	}

	public function test_a_page_kept_out_of_search_engines_prints_neither_canonical_nor_hreflang(): void {
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		MarketPages::forget();

		$head = $this->as_role( 'administrator', fn (): array => $this->head( self::CATALOG['de-at'] ) );
		$this->assertSame( array(), $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'] );
		$this->assertStringContainsString( 'noindex', $head['robots'] );

		$head = $this->head( self::CATALOG['de'] );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $head['hreflang'] ), 'A hidden language is never named.' );

		update_option( 'blog_public', '0' );
		$head = $this->head( self::CATALOG['de'] );
		$this->assertSame( 'blog_not_public', Alternates::current()->verdict->reason );
		$this->assertSame( array(), $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'] );
	}

	public function test_only_addresses_of_the_site_in_their_own_language_count(): void {
		$this->catalog->answer = static fn ( array $versions ): array => array(
			'de-at' => $versions['de-at'],
			'de'    => 'https://elsewhere.example/de/preisvergleich/handmuehlen/',
			'en'    => $versions['de'],
			'it'    => 'http://example.org/it/preisvergleich/handmuehlen/',
		);
		$head                  = $this->head( self::CATALOG['de-at'] );
		$this->assertSame( array( self::CATALOG['de-at'] ), $head['canonical'] );
		$this->assertSame( array(), $head['hreflang'], 'Nothing to compare it with is left.' );
		$this->assertCount( 1, Alternates::current()->versions() );

		$this->catalog->answer = static fn ( array $versions ): array => array( 'de' => '/de/preisvergleich/handmuehlen/' ) + $versions;
		$this->assertSame( array( 'en', 'de-AT', 'x-default' ), array_keys( $this->head( self::CATALOG['de-at'] )['hreflang'] ), 'A relative address is none.' );
	}

	public function test_a_language_on_its_own_domain_keeps_its_own_pages(): void {
		$this->set_address(
			'de-at',
			array(
				'mode'   => 'domain',
				'domain' => 'example.at',
			)
		);

		$head = $this->head( 'http://example.at/preisvergleich/teekannen/' );

		$this->assertSame( array( 'http://example.at/preisvergleich/teekannen/' ), $head['canonical'] );
		$this->assertSame(
			array(
				'de'    => 'http://example.org/de/preisvergleich/teekannen/',
				'de-AT' => 'http://example.at/preisvergleich/teekannen/',
			),
			$head['hreflang']
		);
	}

	/**
	 * Answers that cannot be right.
	 *
	 * @return array<string,array{0:callable,1:bool}> The answer, and whether the developer is told.
	 */
	public function wrong_answers(): array {
		return array(
			'another page of the catalog'     => array( fn ( array $versions ): array => array_map( static fn ( string $url ): string => str_replace( 'handmuehlen', 'teekannen', $url ), $versions ), true ),
			'without the page\'s own address' => array( static fn ( array $versions ): array => array( 'en' => $versions['en'] ), true ),
			'no array'                        => array( static fn (): string => 'http://example.org/', true ),
			'none of its pages'               => array( static fn () => null, false ),
		);
	}

	/**
	 * @dataProvider wrong_answers
	 *
	 * @param callable $answer What the site answers.
	 * @param bool     $told   Whether the developer is told.
	 */
	public function test_an_answer_that_names_another_page_is_ignored( callable $answer, bool $told ): void {
		if ( $told ) {
			$this->setExpectedIncorrectUsage( 'sitechorus_own_routes' );
		}

		remove_all_filters( 'sitechorus_own_routes' );
		$without = $this->head( self::CATALOG['de'] );
		$this->assertSame( RequestType::FRONT_PAGE, Alternates::current()->type );

		$this->catalog->answer = $answer;
		$this->catalog->declare_routes();

		$this->assertSame( $without, $this->head( self::CATALOG['de'] ) );
		$this->assertSame( RequestType::FRONT_PAGE, Alternates::current()->type );
	}

	public function test_a_callback_that_throws_takes_no_page_down(): void {
		$this->catalog->answer = static function (): never {
			throw new RuntimeException( 'The catalog has no database.' );
		};

		$log = $this->logged(
			function (): void {
				$head = $this->head( self::CATALOG['de'] );
				$this->assertSame( RequestType::FRONT_PAGE, Alternates::current()->type );
				$this->assertSame( array( 'http://example.org/de/' ), $head['canonical'] );
			}
		);

		$this->assertSame( 1, substr_count( $log, 'SiteChorus ignored the kind of route "catalog"' ), $log );
		$this->assertStringContainsString( 'The catalog has no database.', $log );
	}

	public function test_entries_that_cannot_work_are_left_out_and_the_others_stay(): void {
		$this->setExpectedIncorrectUsage( 'sitechorus_own_routes' );
		add_filter(
			'sitechorus_own_routes',
			static fn ( array $routes ): array => array(
				'Brand pages' => $routes['catalog'],
				'brands'      => array( 'versions' => '__return_null' ),
				'finder'      => 'nothing',
			) + $routes,
			20
		);

		$this->assertSame( array( self::CATALOG['de'] ), $this->head( self::CATALOG['de'] )['canonical'] );
		$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
	}

	public function test_the_first_kind_that_knows_the_page_answers(): void {
		add_filter(
			'sitechorus_own_routes',
			static fn ( array $routes ): array => array(
				'2026' => array(
					'versions' => static fn () => null,
					'count'    => static fn (): int => 0,
					'entries'  => static fn (): array => array(),
				),
			) + $routes,
			20
		);

		$this->assertSame( array( self::CATALOG['de'] ), $this->head( self::CATALOG['de'] )['canonical'] );
	}

	public function test_the_sites_filter_runs_once_per_request_and_sees_a_callback_added_later(): void {
		$asked = 0;
		add_filter(
			OwnRoutes::FILTER,
			static function ( array $routes ) use ( &$asked ): array {
				++$asked;

				return $routes;
			},
			5
		);

		$this->head( self::CATALOG['de'] );
		$this->assertSame( RequestType::ROUTE, Alternates::current()->type );
		$this->assertSame( array( 'catalog' ), array_keys( OwnRoutes::kinds() ) );
		$this->assertSame( 1, $asked, 'Once for the page, its head and its language links.' );

		// A callback added later in the request is seen.
		add_filter(
			OwnRoutes::FILTER,
			static fn ( array $routes ): array => $routes + array(
				'finder' => array(
					'versions' => '__return_null',
					'count'    => '__return_zero',
					'entries'  => '__return_empty_array',
				),
			),
			30
		);
		$this->assertSame( array( 'catalog', 'finder' ), array_keys( OwnRoutes::kinds() ) );
		$this->assertSame( 2, $asked );

		// The next request asks again.
		$this->head( self::CATALOG['de-at'] );
		$this->assertSame( 3, $asked );
	}

	public function test_the_site_may_ask_for_the_page_and_switch_languages_while_it_answers(): void {
		$this->catalog->answer = static function ( array $versions ): array {
			// What a site's own function might look at: the page answer it is part of.
			Alternates::current()->versions();

			return $versions;
		};

		$this->assertSame( array( self::CATALOG['de-at'] ), $this->head( self::CATALOG['de-at'] )['canonical'] );
		$this->assertSame( 'de-at', CurrentRequest::edition()->id );

		// Code that switches languages while the page is built does not turn it into another page.
		$this->catalog->calls['versions'] = 0;
		sitechorus_switch_edition( 'de' );
		$this->assertSame( self::CATALOG['de'], Alternates::current()->address );
		sitechorus_restore_edition();
		$this->assertSame( self::CATALOG['de-at'], Alternates::current()->address );
		$this->assertSame( 0, $this->catalog->calls['versions'] );
	}

	/**
	 * Where the switcher of the page visited last leads, by language.
	 *
	 * @return array<string,string|null>
	 */
	private static function targets(): array {
		$found = array();

		foreach ( Targets::for_page( Alternates::current(), 'home' ) as $target ) {
			$found[ $target->edition->id ] = $target->url;
		}

		return $found;
	}

	public function test_the_switcher_leads_to_the_same_page_in_the_other_languages(): void {
		$this->visit( self::CATALOG['de-at'] );
		do_action( 'wp' );

		$this->assertSame( self::CATALOG, self::targets() );

		// German has no such page, so the switcher leads to its home as it does for a post without a version.
		$this->visit( 'http://example.org/preisvergleich/tea-towels/' );
		$this->assertSame(
			array(
				'en'    => 'http://example.org/preisvergleich/tea-towels/',
				'de'    => 'http://example.org/de/',
				'de-at' => 'http://example.org/at/',
			),
			self::targets()
		);
	}

	public function test_the_page_report_names_the_route(): void {
		$report = ( new PageReport() )->for_url( Actor::command_line(), self::CATALOG['de-at'] );

		$this->assertSame( RequestType::ROUTE, $report['request'] );
		$this->assertSame( 'de-at', $report['edition'] );
		$this->assertSame( self::CATALOG['de-at'], $report['canonical'] );
		$this->assertSame( array_values( self::CATALOG ), array_column( $report['alternates'], 'url' ) );
		$this->assertSame( self::CATALOG['en'], $report['x_default'] );

		$report = ( new PageReport() )->for_url( Actor::command_line(), 'http://example.org/de/preisvergleich/teekannen/' );
		$this->assertSame( array( 'de', 'de-AT' ), array_column( $report['alternates'], 'hreflang' ) );
		$this->assertNull( $report['x_default'] );
	}

	public function test_a_site_without_the_filter_asks_nothing(): void {
		remove_all_filters( 'sitechorus_own_routes' );

		$head = $this->head( self::CATALOG['de'] );

		$this->assertSame( 0, $this->catalog->calls['versions'] );
		$this->assertSame( RequestType::FRONT_PAGE, Alternates::current()->type );
		$this->assertSame( array( 'http://example.org/de/' ), $head['canonical'] );
	}
}
