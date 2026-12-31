<?php
/**
 * The site's own routes in WordPress's sitemaps.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use RuntimeException;
use SimpleXMLElement;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\CoreRouteSitemaps;
use SiteChorus\Tests\Support\CatalogRoutes;
use SiteChorus\Tests\Support\MarketsTestCase;

/**
 * Each live language's index lists one sitemap per kind of route, in pages,
 * with the addresses the site gives in that language and their alternates.
 */
final class RouteSitemapsTest extends MarketsTestCase {

	private const XHTML = 'http://www.w3.org/1999/xhtml';

	/**
	 * The sitemaps as they were, for the tests after these.
	 *
	 * @var mixed
	 */
	private mixed $sitemaps_before = null;

	public function set_up(): void {
		parent::set_up();

		$this->sitemaps_before = $GLOBALS['wp_sitemaps'] ?? null;
		( new CatalogRoutes() )->register();
		$this->sitemaps_set_up();
	}

	public function tear_down(): void {
		$GLOBALS['wp_sitemaps'] = $this->sitemaps_before;

		parent::tear_down();
	}

	/**
	 * Have WordPress set up its sitemaps again, as it does on `init` once the
	 * site's plugins are loaded.
	 */
	private function sitemaps_set_up(): void {
		// What the sitemaps set up before add.
		remove_all_filters( 'robots_txt', 0 );
		$GLOBALS['wp_sitemaps'] = null;
		wp_sitemaps_get_server();
	}

	/**
	 * The sitemaps a language's index lists for the site's own routes.
	 *
	 * @param string $home The language's home.
	 * @return list<string>
	 */
	private function index( string $home ): array {
		$this->visit( $home );
		$listed = array_column( wp_sitemaps_get_server()->index->get_sitemap_list(), 'loc' );

		return array_values( array_filter( $listed, static fn ( string $url ): bool => str_contains( $url, '-sitechorusroutes-' ) ) );
	}

	/**
	 * The entries of a sitemap page as WordPress renders it: address =>
	 * `lastmod` and the alternates by language.
	 *
	 * @param string $home The language's home.
	 * @param int    $page Page.
	 * @return array<string,array{lastmod:string,links:array<string,string>}>
	 */
	private function sitemap( string $home, int $page = 1 ): array {
		$this->visit( $home );

		$server = wp_sitemaps_get_server();
		$list   = $server->registry->get_provider( CoreRouteSitemaps::NAME )->get_url_list( $page, 'catalog' );
		$found  = array();

		if ( array() === $list ) {
			return $found;
		}

		$urlset = new SimpleXMLElement( (string) $server->renderer->get_sitemap_xml( $list ) );

		foreach ( $urlset->url as $entry ) {
			$links = array();

			foreach ( $entry->children( self::XHTML )->link as $link ) {
				$attributes                                = $link->attributes();
				$links[ (string) $attributes['hreflang'] ] = (string) $attributes['href'];
			}

			$found[ (string) $entry->loc ] = array(
				'lastmod' => (string) $entry->lastmod,
				'links'   => $links,
			);
		}

		return $found;
	}

	public function test_each_language_lists_its_own_pages_with_their_versions(): void {
		$mills = array(
			'lastmod' => '2026-11-02T08:30:00+00:00',
			'links'   => array(
				'en'        => 'http://example.org/preisvergleich/handmuehlen/',
				'de'        => 'http://example.org/de/preisvergleich/handmuehlen/',
				'de-AT'     => 'http://example.org/at/preisvergleich/handmuehlen/',
				'x-default' => 'http://example.org/preisvergleich/handmuehlen/',
			),
		);
		$pots  = array(
			'lastmod' => '2026-11-02T08:30:00+00:00',
			'links'   => array(
				'de'    => 'http://example.org/de/preisvergleich/teekannen/',
				'de-AT' => 'http://example.org/at/preisvergleich/teekannen/',
			),
		);

		$this->assertSame( array( 'http://example.org/at/wp-sitemap-sitechorusroutes-catalog-1.xml' ), $this->index( 'http://example.org/at/' ) );
		$this->assertSame(
			array(
				'http://example.org/at/preisvergleich/handmuehlen/' => $mills,
				'http://example.org/at/preisvergleich/teekannen/'   => $pots,
			),
			$this->sitemap( 'http://example.org/at/' )
		);
		$this->assertSame(
			array(
				'http://example.org/de/preisvergleich/handmuehlen/' => $mills,
				'http://example.org/de/preisvergleich/teekannen/'   => $pots,
			),
			$this->sitemap( 'http://example.org/de/' )
		);
		$this->assertSame(
			array(
				'http://example.org/preisvergleich/handmuehlen/' => $mills,
				'http://example.org/preisvergleich/tea-towels/'  => array(
					'lastmod' => '2026-11-02T08:30:00+00:00',
					'links'   => array(),
				),
			),
			$this->sitemap( 'http://example.org/' )
		);

		// WordPress finds it at the address the index names.
		$this->visit( 'http://example.org/at/wp-sitemap-sitechorusroutes-catalog-1.xml' );
		$this->assertSame( array( CoreRouteSitemaps::NAME, 'catalog', 1 ), array( get_query_var( 'sitemap' ), get_query_var( 'sitemap-subtype' ), (int) get_query_var( 'paged' ) ) );
	}

	public function test_a_long_list_comes_in_pages(): void {
		add_filter( 'wp_sitemaps_max_urls', static fn ( int $most, string $type ): int => 'route' === $type ? 1 : $most, 10, 2 );

		$this->assertSame(
			array(
				'http://example.org/de/wp-sitemap-sitechorusroutes-catalog-1.xml',
				'http://example.org/de/wp-sitemap-sitechorusroutes-catalog-2.xml',
			),
			$this->index( 'http://example.org/de/' )
		);
		$this->assertSame( array( 'http://example.org/de/preisvergleich/handmuehlen/' ), array_keys( $this->sitemap( 'http://example.org/de/' ) ) );
		$this->assertSame( array( 'http://example.org/de/preisvergleich/teekannen/' ), array_keys( $this->sitemap( 'http://example.org/de/', 2 ) ) );
		$this->assertSame( array(), $this->sitemap( 'http://example.org/de/', 3 ) );
	}

	public function test_a_hidden_language_has_none_and_is_named_nowhere(): void {
		( new EditionService() )->hide( Actor::system(), 'de-at' );
		MarketPages::forget();

		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $this->sitemap( 'http://example.org/de/' )['http://example.org/de/preisvergleich/handmuehlen/']['links'] ) );

		$this->as_role(
			'administrator',
			function (): void {
				$this->assertSame( array(), $this->index( 'http://example.org/at/' ) );
				$this->assertSame( array(), $this->sitemap( 'http://example.org/at/' ) );
				$this->assertArrayNotHasKey( 'de-AT', $this->sitemap( 'http://example.org/de/' )['http://example.org/de/preisvergleich/handmuehlen/']['links'] );
			}
		);
	}

	public function test_only_addresses_in_the_language_are_listed(): void {
		$this->setExpectedIncorrectUsage( 'sitechorus_own_routes' );
		add_filter(
			'sitechorus_own_routes',
			static function ( array $routes ): array {
				$routes['catalog']['count']   = static fn (): string => '6';
				$routes['catalog']['entries'] = static fn (): array => array(
					array( 'url' => 'http://example.org/de/preisvergleich/teekannen/' ),
					array( 'url' => 'https://elsewhere.example/at/preisvergleich/teekannen/' ),
					array( 'url' => '/at/preisvergleich/teekannen/' ),
					'http://example.org/at/preisvergleich/teekannen/',
					array(
						'url'      => 'http://example.org/at/preisvergleich/kaffeekannen/',
						'lastmod'  => '2026-11-03',
						'versions' => array(
							'de' => 'http://example.org/at/preisvergleich/kaffeekannen/',
							'en' => 'http://example.org/preisvergleich/coffee-pots/',
						),
					),
					array(
						'url'     => 'http://example.org/at/preisvergleich/siebe/',
						'lastmod' => 'gestern Abend',
					),
				);

				return $routes;
			},
			20
		);

		$this->assertSame(
			array(
				'http://example.org/at/preisvergleich/kaffeekannen/' => array(
					'lastmod' => '2026-11-03',
					'links'   => array(
						'en'        => 'http://example.org/preisvergleich/coffee-pots/',
						'de-AT'     => 'http://example.org/at/preisvergleich/kaffeekannen/',
						'x-default' => 'http://example.org/preisvergleich/coffee-pots/',
					),
				),
				'http://example.org/at/preisvergleich/siebe/' => array(
					'lastmod' => '',
					'links'   => array(),
				),
			),
			$this->sitemap( 'http://example.org/at/' )
		);
	}

	public function test_a_callback_that_fails_lists_nothing(): void {
		$this->setExpectedIncorrectUsage( 'sitechorus_own_routes' );
		add_filter(
			'sitechorus_own_routes',
			static function ( array $routes ): array {
				$fails = static function (): never {
					throw new RuntimeException( 'The catalog has no database.' );
				};

				$routes['catalog']['count']   = $fails;
				$routes['catalog']['entries'] = $fails;
				$routes['finder']             = array(
					'versions' => '__return_null',
					'count'    => '__return_null',
					'entries'  => '__return_null',
				);

				return $routes;
			},
			20
		);

		$log = (string) wp_tempnam( 'route-sitemaps' );
		$old = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Captures the log lines this test checks, then restores it.

		try {
			$this->assertSame( array(), $this->index( 'http://example.org/de/' ) );
			$this->assertSame( array(), $this->sitemap( 'http://example.org/de/' ) );
			$this->assertSame( array(), wp_sitemaps_get_server()->registry->get_provider( CoreRouteSitemaps::NAME )->get_url_list( 1, 'finder' ) );
			$this->assertSame( array(), wp_sitemaps_get_server()->registry->get_provider( CoreRouteSitemaps::NAME )->get_url_list( 1, 'brands' ), 'No such kind.' );
		} finally {
			ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the log.
		}

		$this->assertStringContainsString( 'The catalog has no database.', (string) file_get_contents( $log ) );
	}

	public function test_robots_txt_names_each_languages_index_once(): void {
		$this->visit( 'http://example.org/robots.txt' );
		preg_match_all( '/^Sitemap: (.+)$/m', (string) apply_filters( 'robots_txt', '', true ), $sitemaps );

		$this->assertSame( array( 'http://example.org/wp-sitemap.xml', 'http://example.org/de/wp-sitemap.xml', 'http://example.org/at/wp-sitemap.xml' ), $sitemaps[1] );
	}

	public function test_kinds_added_after_wordpress_set_up_its_sitemaps_get_a_notice_once_and_no_sitemap(): void {
		remove_all_filters( OwnRoutes::FILTER );
		$this->sitemaps_set_up();
		$told = array();
		add_action(
			'doing_it_wrong_run',
			static function ( string $function_name, string $message ) use ( &$told ): void {
				if ( OwnRoutes::FILTER === $function_name ) {
					$told[] = $message;
				}
			},
			10,
			2
		);
		$this->setExpectedIncorrectUsage( OwnRoutes::FILTER );

		// Later in the same request, the site's plugin declares its routes.
		( new CatalogRoutes() )->declare_routes();
		$this->assertSame( array( 'catalog' ), array_keys( OwnRoutes::kinds() ), 'The kinds are seen.' );
		$this->assertFalse( OwnRoutes::in_sitemaps(), 'The sitemaps were set up without them.' );
		OwnRoutes::forget();
		OwnRoutes::kinds();

		$this->assertCount( 1, $told );
		$this->assertStringContainsString( 'after WordPress set up its sitemaps during init', $told[0] );
		$this->assertNull( wp_sitemaps_get_server()->registry->get_provider( CoreRouteSitemaps::NAME ) );
		$this->assertSame( array(), $this->index( 'http://example.org/de/' ) );
	}

	public function test_a_provider_wordpress_refuses_gets_a_notice(): void {
		$this->setExpectedIncorrectUsage( 'WP_Sitemaps_Registry::add_provider' );
		add_filter( 'wp_sitemaps_add_provider', static fn ( mixed $provider, string $name ): mixed => CoreRouteSitemaps::NAME === $name ? false : $provider, 10, 2 );

		$this->sitemaps_set_up();

		$this->assertNull( wp_sitemaps_get_server()->registry->get_provider( CoreRouteSitemaps::NAME ) );
		$this->assertNotNull( wp_sitemaps_get_server()->registry->get_provider( 'posts' ), 'The others stay.' );
	}

	public function test_a_site_without_routes_has_no_such_sitemap(): void {
		remove_all_filters( 'sitechorus_own_routes' );
		$this->sitemaps_set_up();

		$this->assertNull( wp_sitemaps_get_server()->registry->get_provider( CoreRouteSitemaps::NAME ) );
		$this->assertSame( array(), $this->index( 'http://example.org/de/' ) );
	}
}
