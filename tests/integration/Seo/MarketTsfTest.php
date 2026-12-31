<?php
/**
 * Market pages under The SEO Framework.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\Integrations\CoreRouteSitemaps;
use SiteChorus\Tests\Support\CatalogRoutes;
use SiteChorus\Tests\Support\MarketsTestCase;
use The_SEO_Framework\Data\Plugin\Post as PostData;
use The_SEO_Framework\Data\Plugin\Term as TermData;
use The_SEO_Framework\Meta\Breadcrumbs;
use The_SEO_Framework\Meta\Open_Graph;
use The_SEO_Framework\Meta\Schema\Entities\WebPage;
use The_SEO_Framework\Meta\URI;
use WP_Query;
use WP_Sitemaps_Taxonomies;

/**
 * The canonical address, `og:url`, schema and breadcrumbs of a market page
 * and of a market term archive name their market address, also when the
 * original has a custom canonical address; the market language's sitemap
 * lists its market pages (it has no alternates and lists no terms). Pages
 * the site serves from its own rules name the address it gives, and
 * WordPress's sitemaps stay on to list them.
 *
 * @group tsf
 */
final class MarketTsfTest extends MarketsTestCase {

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
	 * Visit a page with the plugin's post and term settings read afresh: it
	 * keeps them for the whole process.
	 *
	 * @param string $url Address.
	 */
	private function tsf_visit( string $url ): void {
		PostData::refresh_static_properties();
		TermData::refresh_static_properties();
		$this->visit( $url );
		do_action( 'wp' );
	}

	public function test_a_market_page_names_its_market_address(): void {
		$this->tsf_visit( 'http://example.org/at/leitfaden/' );
		$page = array( 'id' => $this->ids['leitfaden'] );

		$this->assertSame( $this->ids['leitfaden'], get_queried_object_id() );
		$this->assertSame( 'http://example.org/at/leitfaden/', URI::get_canonical_url( $page ) );
		$this->assertSame( 'http://example.org/at/leitfaden/', Open_Graph::get_url() );
		$this->assertSame( 'http://example.org/at/leitfaden/', WebPage::build( $page )['url'] ?? null );
		$this->assertSame( array( 'http://example.org/at/', 'http://example.org/at/leitfaden/' ), array_column( Breadcrumbs::get_breadcrumb_list( $page ), 'url' ) );
	}

	public function test_a_custom_canonical_address_of_the_original_stays_on_its_own_page(): void {
		update_post_meta( $this->ids['leitfaden'], '_genesis_canonical_uri', 'http://example.org/de/ratgeber/' );
		$page = array( 'id' => $this->ids['leitfaden'] );

		$this->tsf_visit( 'http://example.org/de/leitfaden/' );
		$this->assertSame( 'http://example.org/de/ratgeber/', URI::get_canonical_url( $page ) );

		$this->tsf_visit( 'http://example.org/at/leitfaden/' );
		$this->assertSame( 'http://example.org/at/leitfaden/', URI::get_canonical_url( $page ) );
		$this->assertSame( 'http://example.org/at/leitfaden/', WebPage::build( $page )['url'] ?? null );
	}

	/**
	 * The addresses of the pages the plugin's sitemap lists on the language
	 * visited last, from its query arguments.
	 *
	 * @return list<string>
	 */
	private static function sitemap_pages(): array {
		$args = (array) apply_filters(
			'the_seo_framework_sitemap_hpt_query_args',
			array(
				'posts_per_page' => 100,
				'post_type'      => array( 'page' ),
				'post_status'    => 'publish',
				'has_password'   => false,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$addresses = array_map( static fn ( $id ): string => (string) get_permalink( (int) $id ), ( new WP_Query( $args ) )->posts );
		sort( $addresses );

		return $addresses;
	}

	public function test_the_market_languages_sitemap_lists_its_market_pages(): void {
		// A page of its own, and a German page left out of the market.
		$this->post_in(
			'de-at',
			array(
				'post_type'  => 'page',
				'post_name'  => 'kontakt',
				'post_title' => 'Kontakt',
			)
		);
		$impressum = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'impressum',
				'post_title' => 'Impressum',
			)
		);
		add_post_meta( $impressum, MarketPages::MARK, 'de-at' );
		MarketPages::forget();

		$this->visit( 'http://example.org/at/' );
		$this->assertSame(
			array(
				'http://example.org/at/',
				'http://example.org/at/kontakt/',
				'http://example.org/at/leitfaden/',
				'http://example.org/at/ratgeber/',
			),
			self::sitemap_pages()
		);

		$this->visit( 'http://example.org/de/' );
		$this->assertSame(
			array(
				'http://example.org/de/',
				'http://example.org/de/impressum/',
				'http://example.org/de/leitfaden/',
				'http://example.org/de/ratgeber/',
			),
			self::sitemap_pages()
		);

		$this->visit( 'http://example.org/' );
		$this->assertSame(
			array(
				'http://example.org/',
				'http://example.org/guide/',
				'http://example.org/imprint/',
			),
			self::sitemap_pages()
		);
	}

	/**
	 * Show posts and categories in German (Austria): `rezepte`, which has no
	 * version there, and `tipps` with its version `tipps-at`, which holds no
	 * post of its own. Categories, because the plugin keeps its list of the
	 * taxonomies it knows for the whole process.
	 *
	 * @return array<string,int> Term IDs by slug.
	 */
	private function add_categories(): array {
		$this->choose_types( array( 'page', 'post' ) );
		$this->choose_taxonomies( array( 'category' ) );

		$ids = array(
			'rezepte'  => $this->named_term( 'de', 'rezepte', 'category' ),
			'tipps'    => $this->named_term( 'de', 'tipps', 'category' ),
			'tipps-at' => $this->named_term( 'de-at', 'tipps-at', 'category' ),
		);
		$this->link( ObjectRef::TERM, $ids['tipps'], $ids['tipps-at'] );

		foreach ( array(
			'melange' => 'rezepte',
			'lagern'  => 'tipps',
		) as $slug => $category ) {
			$this->page_with(
				'de',
				'category',
				array( $ids[ $category ] ),
				array(
					'post_type' => 'post',
					'post_name' => $slug,
				)
			);
		}

		return $ids;
	}

	public function test_a_market_term_archive_names_its_market_address(): void {
		$ids  = $this->add_categories();
		$term = array(
			'id'  => $ids['rezepte'],
			'tax' => 'category',
		);

		$this->tsf_visit( 'http://example.org/at/category/rezepte/' );

		$this->assertSame( $ids['rezepte'], get_queried_object_id() );
		$this->assertTrue( Alternates::current()->verdict->indexable );
		$this->assertSame( 'http://example.org/at/category/rezepte/', URI::get_canonical_url( $term ) );
		$this->assertSame( 'http://example.org/at/category/rezepte/', WebPage::build( $term )['url'] ?? null );
		$this->assertSame( array( 'http://example.org/at/', 'http://example.org/at/category/rezepte/' ), array_column( Breadcrumbs::get_breadcrumb_list( $term ), 'url' ) );

		update_term_meta( $ids['rezepte'], 'autodescription-term-settings', array( 'canonical' => 'http://example.org/de/ratgeber/' ) );

		$this->tsf_visit( 'http://example.org/de/category/rezepte/' );
		$this->assertSame( 'http://example.org/de/ratgeber/', URI::get_canonical_url( $term ) );

		$this->tsf_visit( 'http://example.org/at/category/rezepte/' );
		$this->assertSame( 'http://example.org/at/category/rezepte/', URI::get_canonical_url( $term ) );
		$this->assertSame( 'http://example.org/at/category/rezepte/', WebPage::build( $term )['url'] ?? null );
	}

	public function test_a_market_archive_that_lists_only_market_pages_is_no_empty_one(): void {
		$ids      = $this->add_categories();
		$versions = array( 'http://example.org/de/category/tipps/', 'http://example.org/at/category/tipps-at/' );

		$this->assertSame( 0, get_term( $ids['tipps-at'] )->count );

		foreach ( $versions as $url ) {
			$this->tsf_visit( $url );
			$this->assertTrue( Alternates::current()->verdict->indexable, $url );
			$this->assertSame( $versions, array_map( static fn ( object $version ): string => $version->url, Alternates::current()->hreflang() ), 'Each names the other.' );
		}

		// The term's own setting stands.
		update_term_meta( $ids['tipps-at'], 'autodescription-term-settings', array( 'noindex' => 1 ) );
		$this->tsf_visit( $versions[0] );
		$this->assertSame( array(), Alternates::current()->hreflang() );
	}

	public function test_wordpresss_term_sitemaps_list_the_market_term_archives_where_the_plugins_sitemap_is_off(): void {
		$this->add_categories();
		$provider = new WP_Sitemaps_Taxonomies();

		$this->visit( 'http://example.org/at/' );
		$this->assertEqualSets( array( 'http://example.org/at/category/rezepte/', 'http://example.org/at/category/tipps-at/' ), array_column( $provider->get_url_list( 1, 'category' ), 'loc' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertEqualSets( array( 'http://example.org/de/category/rezepte/', 'http://example.org/de/category/tipps/' ), array_column( $provider->get_url_list( 1, 'category' ), 'loc' ) );
	}

	/**
	 * The addresses the plugin's head tags and schema name on the page
	 * visited last, from what it would print without SiteChorus.
	 *
	 * @param string $address The address the plugin works out.
	 * @return array{canonical:string|null,og:string|null,schema:array<string,mixed>}
	 */
	private static function printed( string $address ): array {
		$tags  = (array) apply_filters(
			'the_seo_framework_meta_render_data',
			array(
				'canonical' => array(
					'tag'        => 'link',
					'attributes' => array(
						'rel'  => 'canonical',
						'href' => $address,
					),
				),
				'og:url'    => array(
					'attributes' => array(
						'property' => 'og:url',
						'content'  => $address,
					),
				),
			)
		);
		$site  = array(
			'@id' => 'http://example.org/#/schema/WebSite',
			'url' => 'http://example.org/',
		);
		$graph = (array) apply_filters( 'the_seo_framework_schema_graph_data', array( WebPage::build(), $site ), null );

		return array(
			'canonical' => $tags['canonical']['attributes']['href'] ?? null,
			'og'        => $tags['og:url']['attributes']['content'] ?? null,
			'schema'    => $graph,
		);
	}

	public function test_a_page_from_the_sites_own_rules_names_its_own_address(): void {
		( new CatalogRoutes() )->register( $this->ids['ratgeber'] );
		$this->choose_types( array( 'post' ) );
		// The plugin keeps what it worked out about an earlier test's page; a home without settings of its own may be indexed.
		add_filter( 'the_seo_framework_robots_meta_array', static fn ( array $meta, ?array $args ): array => null === $args ? array( 'noindex' => '' ) + $meta : $meta, 5, 2 );

		// The plugin takes the first for the home, the second for the page that carries it.
		foreach ( array( 'http://example.org/at/preisvergleich/teekannen/', 'http://example.org/at/angebote/teekannen/' ) as $url ) {
			$this->tsf_visit( $url );
			$printed = self::printed( 'http://example.org/at/' );

			$this->assertSame( $url, $printed['canonical'] );
			$this->assertSame( $url, $printed['og'] );
			$this->assertSame( array( $url, $url ), array( $printed['schema'][0]['@id'], $printed['schema'][0]['url'] ) );
			$this->assertSame( 'http://example.org/', $printed['schema'][1]['url'], 'The site keeps its own.' );
		}

		// A page the site keeps out of search engines has no canonical address.
		update_post_meta( $this->ids['ratgeber'], '_genesis_noindex', 1 );
		$this->tsf_visit( 'http://example.org/at/angebote/teekannen/' );
		$this->assertNull( self::printed( 'http://example.org/at/' )['canonical'] );
	}

	public function test_a_page_from_the_sites_own_rules_has_an_address_where_the_plugin_knows_none(): void {
		( new CatalogRoutes() )->register();
		add_filter( 'the_seo_framework_robots_meta_array', static fn ( array $meta, ?array $args ): array => null === $args ? array( 'noindex' => '' ) + $meta : $meta, 5, 2 );
		// The plugin has no address for WordPress's home request where the front page is a page and none shows the posts.
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->ids['ratgeber'] );

		$url = 'http://example.org/at/preisvergleich/teekannen/';
		$this->tsf_visit( $url );

		$open_graph = array(
			'og:type' => array(
				'attributes' => array(
					'property' => 'og:type',
					'content'  => 'website',
				),
			),
		);
		$tags       = (array) apply_filters( 'the_seo_framework_meta_render_data', $open_graph );
		$this->assertSame( $url, $tags['canonical']['attributes']['href'] );
		$this->assertSame( $url, $tags['og:url']['attributes']['content'] );
		$this->assertSame( array( 'canonical' ), array_keys( (array) apply_filters( 'the_seo_framework_meta_render_data', array() ) ), 'Nothing where its Open Graph tags are off.' );
	}

	public function test_wordpresss_sitemaps_stay_on_for_the_sites_own_routes_only(): void {
		$before = wp_sitemaps_get_server();
		$this->assertFalse( $before->sitemaps_enabled(), 'The plugin has a sitemap of its own.' );
		// The plugin keeps its sitemap address for the rest of the process; the robots.txt asked for below is the main language's.
		add_filter(
			'the_seo_framework_robots_txt_sections',
			static function ( array $sections ): array {
				if ( array() !== $sections['sitemaps']['sitemaps'] ) {
					$sections['sitemaps']['sitemaps'] = array( 'http://example.org/sitemap.xml' );
				}

				return $sections;
			},
			1
		);

		try {
			( new CatalogRoutes() )->register();
			$GLOBALS['wp_sitemaps'] = null;
			$this->assertTrue( wp_sitemaps_get_server()->sitemaps_enabled() );
			$this->assertSame( array( CoreRouteSitemaps::NAME ), array_keys( wp_sitemaps_get_server()->registry->get_providers() ) );

			$this->visit( 'http://example.org/at/' );
			$this->assertSame( array( 'http://example.org/at/wp-sitemap-sitechorusroutes-catalog-1.xml' ), array_column( wp_sitemaps_get_server()->index->get_sitemap_list(), 'loc' ) );
			$xml = (string) wp_sitemaps_get_server()->renderer->get_sitemap_xml( wp_sitemaps_get_server()->registry->get_provider( CoreRouteSitemaps::NAME )->get_url_list( 1, 'catalog' ) );
			$this->assertStringContainsString( '<loc>http://example.org/at/preisvergleich/teekannen/</loc>', $xml );
			$this->assertStringContainsString( 'hreflang="de" href="http://example.org/de/preisvergleich/teekannen/"', $xml );

			// robots.txt names the plugin's sitemap and the routes' index of each language.
			$this->visit( 'http://example.org/robots.txt' );
			preg_match_all( '/^Sitemap: (.+)$/m', (string) apply_filters( 'robots_txt', '', true ), $sitemaps );
			$this->assertEqualSets(
				array(
					'http://example.org/sitemap.xml',
					'http://example.org/de/sitemap.xml',
					'http://example.org/at/sitemap.xml',
					'http://example.org/wp-sitemap.xml',
					'http://example.org/de/wp-sitemap.xml',
					'http://example.org/at/wp-sitemap.xml',
				),
				$sitemaps[1]
			);

			// None of them where the plugin's setting keeps sitemaps out of robots.txt.
			$none = static fn ( mixed $options ): mixed => is_array( $options ) ? array( 'sitemaps_robots' => 0 ) + $options : $options;
			add_filter( 'the_seo_framework_get_options', $none );
			tsf()->data()->plugin()->flush_cache();
			$this->assertStringNotContainsString( 'Sitemap:', (string) apply_filters( 'robots_txt', '', true ) );
			remove_filter( 'the_seo_framework_get_options', $none );

			// A site that asks search engines to stay away has no sitemaps at all.
			update_option( 'blog_public', '0' );
			$this->assertFalse( wp_sitemaps_get_server()->sitemaps_enabled() );
		} finally {
			$GLOBALS['wp_sitemaps'] = $before;
			tsf()->data()->plugin()->flush_cache();
		}
	}

	public function test_kinds_added_after_wordpress_set_up_its_sitemaps_get_no_robots_txt_entry(): void {
		// The plugin keeps its sitemap address for the rest of the process; the robots.txt asked for below is the main language's.
		add_filter(
			'the_seo_framework_robots_txt_sections',
			static function ( array $sections ): array {
				if ( array() !== $sections['sitemaps']['sitemaps'] ) {
					$sections['sitemaps']['sitemaps'] = array( 'http://example.org/sitemap.xml' );
				}

				return $sections;
			},
			1
		);
		$before = $GLOBALS['wp_sitemaps'] ?? null;

		try {
			$this->visit( 'http://example.org/robots.txt' );
			$GLOBALS['wp_sitemaps'] = null;
			$this->assertFalse( wp_sitemaps_get_server()->sitemaps_enabled(), 'Set up without routes, as the plugin wants it.' );

			// Later in the same request, the site's plugin declares its routes.
			$this->setExpectedIncorrectUsage( OwnRoutes::FILTER );
			( new CatalogRoutes() )->declare_routes();

			preg_match_all( '/^Sitemap: (.+)$/m', (string) apply_filters( 'robots_txt', '', true ), $sitemaps );
			$this->assertEqualSets( array( 'http://example.org/sitemap.xml', 'http://example.org/de/sitemap.xml', 'http://example.org/at/sitemap.xml' ), $sitemaps[1], 'No sitemap of WordPress, which would answer 404.' );
			$this->assertFalse( wp_sitemaps_get_server()->sitemaps_enabled(), 'WordPress\'s sitemaps stay off in this request.' );
		} finally {
			$GLOBALS['wp_sitemaps'] = $before;
			tsf()->data()->plugin()->flush_cache();
		}
	}
}
