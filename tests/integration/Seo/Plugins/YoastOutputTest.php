<?php
/**
 * Yoast SEO's output per edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use OutOfBoundsException;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\Yoast;
use SiteChorus\Seo\Integrations\YoastLocaleAlternates;
use SiteChorus\Settings\SettingsService;
use WP_Query;
use WPSEO_Options;
use WPSEO_Taxonomy_Sitemap_Provider;
use Yoast\WP\SEO\Memoizers\Meta_Tags_Context_Memoizer;
use Yoast\WP\SEO\Presenters\Open_Graph\Locale_Presenter;

/**
 * @group yoast
 */
final class YoastOutputTest extends PluginOutputTestCase {

	protected function sitemap_index(): string {
		return 'sitemap_index.xml';
	}

	protected function noindex_post( int $post_id ): void {
		update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
	}

	protected function plugin_noindex(): bool {
		$robots = (array) apply_filters(
			'wpseo_robots_array',
			array(
				'index'  => 'index',
				'follow' => 'follow',
			),
			null
		);

		return 'noindex' === ( $robots['index'] ?? '' );
	}

	protected function plugin_canonical( string $canonical ): string {
		return (string) apply_filters( 'wpseo_canonical', $canonical, null );
	}

	protected function plugin_post_canonical( int $post_id ): string {
		$meta = YoastSEO()->meta->for_post( $post_id );

		return false === $meta ? '' : (string) $meta->canonical;
	}

	protected function plugin_open_graph_locales(): array {
		$locales    = array( (string) apply_filters( 'wpseo_og_locale', 'xx_XX', null ) );
		$presenters = (array) apply_filters( 'wpseo_frontend_presenters', array( new Locale_Presenter() ), null );

		foreach ( $presenters as $presenter ) {
			if ( $presenter instanceof YoastLocaleAlternates ) {
				$locales = array_merge( $locales, $presenter->get() );
				$this->assertStringContainsString( '<meta property="og:locale:alternate"', $presenter->present() );
			}
		}

		return $locales;
	}

	protected function plugin_schema_language(): string {
		return (string) apply_filters( 'wpseo_schema_piece_language', 'en-US', array() );
	}

	protected function sitemap_posts(): array {
		global $wpdb;

		// Its provider keeps its queries' filters for the rest of the request, so run its query shape with them here.
		$join  = (string) apply_filters( 'wpseo_posts_join', false, 'post' );
		$where = (string) apply_filters( 'wpseo_posts_where', false, 'post' );
		$count = (int) $wpdb->get_var( "SELECT COUNT({$wpdb->posts}.ID) FROM {$wpdb->posts} " . apply_filters( 'wpseo_typecount_join', '', 'post' ) . " WHERE {$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_type = 'post' " . apply_filters( 'wpseo_typecount_where', '', 'post' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- The plugin's own query shape.
		$ids   = $wpdb->get_col( "SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} {$join} WHERE {$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_type = 'post' {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- The plugin's own query shape.

		$this->assertCount( $count, $ids, 'The count agrees with the list.' );

		return array_map( static fn ( $id ): string => (string) get_permalink( (int) $id ), $ids );
	}

	protected function home_title_key(): string {
		return 'wpseo_titles/title-home-wpseo';
	}

	protected function plugin_home_title(): string {
		Yoast::read_options_again();

		return (string) WPSEO_Options::get( 'title-home-wpseo' );
	}

	public function test_sitemap_entries_carry_their_alternates(): void {
		$this->visit( 'http://example.org/de/' );
		apply_filters( 'wpseo_sitemap_entry', array( 'loc' => 'http://example.org/de/tomaten-2/' ), 'post', get_post( $this->ids['post_de_2'] ) );

		$entry  = "\t<url>\n\t\t<loc>http://example.org/de/tomaten-2/</loc>\n\t</url>\n";
		$output = (string) apply_filters( 'wpseo_sitemap_url', $entry, array( 'loc' => 'http://example.org/de/tomaten-2/' ) );

		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="en" href="http://example.org/tomatoes-2/" />', $output );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/tomaten-2/" />', $output );
		$this->assertStringContainsString( 'hreflang="x-default"', $output );
		$this->assertStringEndsWith( "\t</url>\n", $output );
		$this->assertStringContainsString( 'xmlns:xhtml="http://www.w3.org/1999/xhtml"', (string) apply_filters( 'wpseo_sitemap_urlset', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' ) );
	}

	public function test_an_author_whose_profile_keeps_the_archive_out_of_search_engines_prints_no_hreflang(): void {
		$author = self::factory()->user->create(
			array(
				'user_nicename' => 'gardener',
				'role'          => 'author',
			)
		);

		foreach ( array( 'post_en_1', 'post_de_1' ) as $key ) {
			wp_update_post(
				array(
					'ID'          => $this->ids[ $key ],
					'post_author' => $author,
				)
			);
		}

		$this->assertNotSame( array(), self::hreflang( $this->head( 'http://example.org/de/author/gardener/' ) ) );

		// The profile's "Do not allow search engines to show this author's archives in search results."
		update_user_meta( $author, 'wpseo_noindex_author', 'on' );

		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/de/author/gardener/' ) ) );
		$this->assertSame( 'seo_plugin', self::page()->verdict->reason );
	}

	public function test_author_sitemap_entries_carry_their_alternates_where_the_author_has_posts_of_their_own(): void {
		$gardener = self::factory()->user->create(
			array(
				'user_nicename' => 'gardener',
				'role'          => 'author',
			)
		);
		$baker    = self::factory()->user->create(
			array(
				'user_nicename' => 'baker',
				'role'          => 'author',
			)
		);

		foreach ( array( 'post_en_1', 'post_de_1' ) as $key ) {
			wp_update_post(
				array(
					'ID'          => $this->ids[ $key ],
					'post_author' => $gardener,
				)
			);
		}

		wp_update_post(
			array(
				'ID'          => $this->ids['post_de_2'],
				'post_author' => $baker,
			)
		);

		$this->visit( 'http://example.org/de/' );

		$entries = array(
			'http://example.org/de/author/gardener/' => get_userdata( $gardener ),
			'http://example.org/de/author/baker/'    => get_userdata( $baker ),
		);
		$output  = array();

		foreach ( $entries as $loc => $user ) {
			apply_filters( 'wpseo_sitemap_entry', array( 'loc' => $loc ), 'user', $user );
		}

		foreach ( array_keys( $entries ) as $loc ) {
			$output[ $loc ] = (string) apply_filters( 'wpseo_sitemap_url', "\t<url>\n\t\t<loc>{$loc}</loc>\n\t</url>\n", array( 'loc' => $loc ) );
		}

		$gardener_links = $output['http://example.org/de/author/gardener/'];
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="en" href="http://example.org/author/gardener/" />', $gardener_links );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="de" href="http://example.org/de/author/gardener/" />', $gardener_links );
		$this->assertStringContainsString( '<xhtml:link rel="alternate" hreflang="x-default" href="http://example.org/author/gardener/" />', $gardener_links );
		// The baker has posts of their own only in German: nothing to list.
		$this->assertStringNotContainsString( 'xhtml:link', $output['http://example.org/de/author/baker/'] );
	}

	public function test_the_whole_head_names_the_main_address_of_content_that_is_not_translated(): void {
		$this->translate_only_pages();

		foreach ( array( 'pickles/', 'category/garden/', 'category/garden/page/2/' ) as $path ) {
			$this->visit( 'http://example.org/de/' . $path );
			do_action( 'wp' );
			YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->clear();
			ob_start();
			do_action( 'wpseo_head' );
			$head = (string) ob_get_clean();

			$this->assertStringContainsString( '<link rel="canonical" href="http://example.org/' . $path . '"', $head );
			$this->assertStringContainsString( '<meta property="og:url" content="http://example.org/' . ( 'pickles/' === $path ? $path : 'category/garden/' ) . '"', $head );
			$this->assertMatchesRegularExpression( '#"@type":(\["WebPage"[^]]*\]|"WebPage"|"CollectionPage"),"@id":"[^"]*","url":"http://example\.org/' . $path . '"#', str_replace( '\/', '/', $head ) );
			// Another post named from this page keeps its own address.
			$this->assertSame( 'http://example.org/de/ueber-uns/', YoastSEO()->meta->for_post( $this->ids['ueber_uns'] )->canonical );
		}
	}

	public function test_the_shop_of_another_language_names_the_shop_in_the_main_one(): void {
		// WooCommerce lists the products at the shop page's address, and Yoast shows them with the shop page's record.
		register_post_type(
			'product',
			array(
				'public'      => true,
				'has_archive' => 'shop',
			)
		);
		$this->use_permalinks( '/%postname%/' );
		( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'post', 'page' ) ) );
		self::factory()->post->create( array( 'post_type' => 'product' ) );
		$shop = $this->post_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'shop',
			)
		);
		add_filter( 'wpseo_frontend_page_type_simple_page_id', static fn (): int => $shop );
		add_action(
			'parse_query',
			static function ( WP_Query $query ) use ( $shop ): void {
				if ( $query->is_main_query() ) {
					$query->queried_object    = get_post( $shop );
					$query->queried_object_id = $shop;
				}
			}
		);

		$this->visit( 'http://example.org/de/shop/' );
		$this->assertTrue( is_post_type_archive( 'product' ) );
		do_action( 'wp' );
		YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->clear();
		ob_start();
		do_action( 'wpseo_head' );
		$head = (string) ob_get_clean();
		unregister_post_type( 'product' );

		$this->assertStringContainsString( '<link rel="canonical" href="http://example.org/shop/"', $head );
		$this->assertStringContainsString( '<meta property="og:url" content="http://example.org/shop/"', $head );
	}

	public function test_the_sitemaps_of_other_languages_leave_out_terms_that_are_not_translated(): void {
		$this->translate_only_pages();
		$listed = function ( string $home ): array {
			$this->visit( $home );
			set_query_var( 'sitemap', 'category' );

			return array_map( static fn ( array $link ): string => (string) $link['loc'], ( new WPSEO_Taxonomy_Sitemap_Provider() )->get_sitemap_links( 'category', 100, 1 ) );
		};

		$this->assertContains( 'http://example.org/category/garden/', $listed( 'http://example.org/' ) );
		$this->visit( 'http://example.org/de/' );
		set_query_var( 'sitemap', '1' );
		$this->assertStringNotContainsString( 'category', implode( ' ', array_column( ( new WPSEO_Taxonomy_Sitemap_Provider() )->get_index_links( 100 ), 'loc' ) ) );

		// Yoast answers a sitemap without entries this way, which its router turns into a 404 page.
		$this->expectException( OutOfBoundsException::class );
		$listed( 'http://example.org/de/' );
	}

	public function test_its_sitemap_cache_stays_off_while_two_editions_are_live(): void {
		$this->assertFalse( apply_filters( 'wpseo_enable_xml_sitemap_transient_caching', true ) );
	}
}
