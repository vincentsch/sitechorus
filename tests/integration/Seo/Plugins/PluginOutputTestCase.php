<?php
/**
 * What an SEO plugin prints, per edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use SiteChorus\Compat\Polylang\Layer as PolylangLayer;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Routing\Bases;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Seo\Indexability;
use SiteChorus\Seo\Integrations\PluginOutput;
use SiteChorus\Seo\Integrations\SeoPlugin;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\IndexabilityVerdict;
use SiteChorus\Tests\Integration\Seo\SearchEngineTestCase;

/**
 * The pinned SEO plugin's output follows the request edition through the
 * adapter's hooks: SiteChorus's `noindex` pages through the plugin's robots
 * filter without canonical, the plugin's own `noindex` in the indexability
 * answers, Open Graph locales and the schema language through the plugin,
 * sitemaps of the edition's posts only, `robots.txt` with every live
 * edition's sitemap, and the homepage texts as site texts.
 *
 * Plugins keep what they work out for the rest of the request (home
 * addresses, presentations), so these tests ask the plugin's hooks after
 * each visit rather than rendering several pages in one process; the crawl
 * renders each page in a request of its own.
 */
abstract class PluginOutputTestCase extends SearchEngineTestCase {

	/**
	 * The plugin's sitemap index file name.
	 *
	 * @return string
	 */
	abstract protected function sitemap_index(): string;

	/**
	 * Mark a post `noindex` in the plugin's storage.
	 *
	 * @param int $post_id Post.
	 */
	abstract protected function noindex_post( int $post_id ): void;

	/**
	 * Whether the plugin's robots answer for the page visited last is `noindex`.
	 *
	 * @return bool
	 */
	abstract protected function plugin_noindex(): bool;

	/**
	 * The plugin's canonical address for the page visited last, as its
	 * canonical filter leaves it.
	 *
	 * @param string $canonical The address it worked out.
	 * @return string
	 */
	abstract protected function plugin_canonical( string $canonical ): string;

	/**
	 * The canonical address the plugin works out itself for a post, whose
	 * page was visited last.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	abstract protected function plugin_post_canonical( int $post_id ): string;

	/**
	 * The Open Graph locales the plugin prints on the page visited last:
	 * `og:locale` first, then the alternates.
	 *
	 * @return list<string>
	 */
	abstract protected function plugin_open_graph_locales(): array;

	/**
	 * The schema's `inLanguage` on the page visited last.
	 *
	 * @return string
	 */
	abstract protected function plugin_schema_language(): string;

	/**
	 * The addresses of posts of the type `post` the plugin's sitemap lists
	 * on the edition visited last.
	 *
	 * @return list<string>
	 */
	abstract protected function sitemap_posts(): array;

	/**
	 * The plugin's homepage title setting as the plugin reads it on the
	 * page visited last, once the adapter had it read its settings again
	 * (as it does on `init`).
	 *
	 * @return string
	 */
	abstract protected function plugin_home_title(): string;

	/**
	 * The site text key of the plugin's homepage title.
	 *
	 * @return string
	 */
	abstract protected function home_title_key(): string;

	/**
	 * `robots.txt` as the plugin makes it, on the main edition's request.
	 *
	 * @return string
	 */
	protected function robots_txt(): string {
		return (string) apply_filters( 'robots_txt', "User-agent: *\nDisallow: /wp-admin/\n", true );
	}

	/**
	 * The adapter.
	 *
	 * @return SeoPlugin
	 */
	protected function plugin(): SeoPlugin {
		$plugin = SeoPlugins::active();
		$this->assertInstanceOf( SeoPlugin::class, $plugin );

		return $plugin;
	}

	public function test_the_plugins_noindex_counts_for_indexability_and_hreflang(): void {
		$this->assertSame( $this->plugin(), Indexability::adapter() );

		$this->noindex_post( $this->ids['post_de_2'] );
		$this->visit( 'http://example.org/tomatoes-2/' );

		$this->assertSame( array(), self::page()->hreflang(), 'The German version is noindex in the plugin, so the English page has no counterpart.' );

		$this->visit( 'http://example.org/de/tomaten-2/' );
		$this->assertSame( IndexabilityVerdict::SEO_PLUGIN, self::page()->verdict->reason );
	}

	public function test_sitechorus_noindex_pages_get_noindex_and_no_canonical_through_the_plugin(): void {
		// The German category lists only an English original: no content of its own.
		$this->visit( 'http://example.org/de/category/vorraete/' );
		$this->assertTrue( $this->plugin_noindex() );
		$this->assertSame( '', $this->plugin_canonical( 'http://example.org/de/category/vorraete/' ) );

		$this->visit( 'http://example.org/de/tomaten-2/' );
		$this->assertFalse( $this->plugin_noindex() );
		$this->assertSame( 'http://example.org/de/tomaten-2/', $this->plugin_canonical( 'http://example.org/de/tomaten-2/' ) );
	}

	public function test_open_graph_locales_and_the_schema_language_come_through_the_plugin(): void {
		$head = $this->head( 'http://example.org/tomatoes-2/' );

		$this->assertStringNotContainsString( 'og:locale', $head, 'SiteChorus prints no Open Graph locales of its own.' );
		$this->assertStringContainsString( 'hreflang="de"', $head, 'The hreflang links stay SiteChorus\'s.' );
		$this->assertSame( array( 'en_US', 'de_DE' ), $this->plugin_open_graph_locales() );

		$this->visit( 'http://example.org/de/tomaten-2/' );
		do_action( 'wp' );
		$this->assertSame( array( 'de_DE', 'en_US' ), $this->plugin_open_graph_locales() );
		$this->assertSame( 'de', $this->plugin_schema_language() );
	}

	public function test_each_editions_sitemap_lists_its_own_posts(): void {
		$this->visit( 'http://example.org/de/' );
		$german = $this->sitemap_posts();

		$this->visit( 'http://example.org/' );
		$english = $this->sitemap_posts();

		sort( $german );
		sort( $english );

		$this->assertSame(
			array(
				'http://example.org/de/tomaten-1/',
				'http://example.org/de/tomaten-2/',
				'http://example.org/de/tomaten-3/',
			),
			$german
		);
		$this->assertSame(
			array(
				'http://example.org/pickles/',
				'http://example.org/tomatoes-1/',
				'http://example.org/tomatoes-2/',
				'http://example.org/tomatoes-3/',
			),
			$english
		);
	}

	public function test_a_post_with_a_password_is_named_by_no_version_in_the_sitemap(): void {
		$english = array( 'http://example.org/tomatoes-2/' => ObjectRef::post( $this->ids['post_en_2'] ) );

		$this->visit( 'http://example.org/' );
		$this->assertArrayHasKey( 'de', PluginOutput::sitemap_alternates( $english )['http://example.org/tomatoes-2/'] ?? array() );

		$this->protect( 'post_de_2', 'garlic' );
		$this->visit( 'http://example.org/' );
		$this->assertSame( array(), PluginOutput::sitemap_alternates( $english )['http://example.org/tomatoes-2/'] ?? array() );

		$this->visit( 'http://example.org/de/' );
		$this->assertFalse( PluginOutput::lists_post( get_post( $this->ids['post_de_2'] ) ) );
		$this->assertTrue( PluginOutput::lists_post( get_post( $this->ids['post_de_1'] ) ) );
		$this->assertSame( array(), PluginOutput::sitemap_alternates( array( 'http://example.org/de/tomaten-2/' => ObjectRef::post( $this->ids['post_de_2'] ) ) )['http://example.org/de/tomaten-2/'] ?? array() );
	}

	public function test_a_translated_front_reaches_the_plugins_canonical_and_sitemap_without_an_adapter_change(): void {
		$this->use_permalinks( '/notes/%postname%/' );
		Bases::forget();
		( new SettingsService() )->update( Actor::system(), array( 'bases' => array( 'de' => array( 'front' => 'notizen' ) ) ) );

		$this->visit( 'http://example.org/de/notizen/tomaten-2/' );
		do_action( 'wp' );
		$this->assertSame( $this->ids['post_de_2'], get_queried_object_id() );
		$this->assertSame( 'http://example.org/de/notizen/tomaten-2/', $this->plugin_post_canonical( $this->ids['post_de_2'] ) );

		$this->visit( 'http://example.org/notes/tomatoes-2/' );
		do_action( 'wp' );
		$this->assertSame( 'http://example.org/notes/tomatoes-2/', $this->plugin_post_canonical( $this->ids['post_en_2'] ), 'The main language keeps its front.' );

		$this->visit( 'http://example.org/de/' );
		$german = $this->sitemap_posts();
		sort( $german );
		$this->assertSame(
			array(
				'http://example.org/de/notizen/tomaten-1/',
				'http://example.org/de/notizen/tomaten-2/',
				'http://example.org/de/notizen/tomaten-3/',
			),
			$german
		);

		$this->visit( 'http://example.org/' );
		$this->assertContains( 'http://example.org/notes/tomatoes-2/', $this->sitemap_posts() );
	}

	/**
	 * Translate pages only, so every language shows the same posts and
	 * categories.
	 */
	protected function translate_only_pages(): void {
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'translatable_post_types' => array( 'page' ),
				'translatable_taxonomies' => array( 'post_tag' ),
			)
		);
	}

	public function test_content_that_is_not_translated_is_listed_once_at_its_main_address(): void {
		$this->translate_only_pages();

		foreach ( array( 'pickles/', 'category/garden/', 'category/garden/page/2/' ) as $path ) {
			$this->visit( 'http://example.org/de/' . $path );
			$this->assertFalse( $this->plugin_noindex(), $path );
			$this->assertSame( 'http://example.org/' . $path, $this->plugin_canonical( 'http://example.org/de/' . $path ) );
			// An address a person entered stays.
			$this->assertSame( 'https://partner.example/pickles/', $this->plugin_canonical( 'https://partner.example/pickles/' ) );

			$this->visit( 'http://example.org/' . $path );
			$this->assertSame( 'http://example.org/' . $path, $this->plugin_canonical( 'http://example.org/' . $path ) );
		}

		// A page has a language, and keeps its address.
		$this->visit( 'http://example.org/de/ueber-uns/' );
		$this->assertSame( 'http://example.org/de/ueber-uns/', $this->plugin_canonical( 'http://example.org/de/ueber-uns/' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array(), $this->sitemap_posts() );
		$this->visit( 'http://example.org/' );
		$this->assertContains( 'http://example.org/pickles/', $this->sitemap_posts() );
	}

	public function test_robots_txt_lists_every_live_editions_sitemap(): void {
		$this->visit( 'http://example.org/' );

		$robots = $this->robots_txt();

		$this->assertStringContainsString( 'Sitemap: http://example.org/' . $this->sitemap_index(), $robots );
		$this->assertStringContainsString( 'Sitemap: http://example.org/de/' . $this->sitemap_index(), $robots );
		$this->assertStringNotContainsString( '/fr/', $robots, 'The hidden edition has no sitemap.' );
	}

	public function test_the_homepage_title_is_a_site_text(): void {
		$this->assertArrayHasKey( $this->home_title_key(), TranslatableOptions::all() );

		( new SiteTextsService() )->update( Actor::system(), 'de', array( 'texts' => array( $this->home_title_key() => 'Unser Garten' ) ) );

		// The option filters are added once the plugins registered their texts.
		SiteTextFilters::register_option_filters();
		$this->visit( 'http://example.org/' );

		$this->assertNotSame( 'Unser Garten', $this->plugin_home_title() );

		$this->visit( 'http://example.org/de/' );

		$this->assertSame( 'Unser Garten', $this->plugin_home_title() );
	}

	public function test_polylangs_functions_do_not_turn_on_the_plugins_polylang_integration(): void {
		$this->assertTrue( PolylangLayer::is_active() );
		$this->assertTrue( function_exists( 'pll_current_language' ) );

		// Each plugin's own switch: The SEO Framework loads its compatibility
		// file, Yoast SEO checks POLYLANG_FILE, Rank Math creates its class,
		// and their Polylang code asks for PLL().
		$loaded = array_filter(
			array_map( 'wp_normalize_path', get_included_files() ),
			static fn ( string $file ): bool => str_ends_with( $file, '/compat/plugin-polylang.php' ) || str_contains( $file, '/3rdparty/polylang/' )
		);
		$this->assertSame( array(), array_values( $loaded ) );
		$this->assertFalse( defined( 'POLYLANG_FILE' ) );
		$this->assertFalse( defined( 'POLYLANG_VERSION' ) );
		$this->assertFalse( function_exists( 'PLL' ) );
		$this->assertFalse( class_exists( 'RankMath\\ThirdParty\\Polylang\\Polylang', false ) );

		$with = $this->plugin_answers();
		add_filter( PolylangLayer::FILTER, '__return_false' );

		try {
			$this->assertFalse( PolylangLayer::is_active() );
			$this->assertSame( $with, $this->plugin_answers(), 'The head and the sitemap are the same without the layer.' );
		} finally {
			remove_filter( PolylangLayer::FILTER, '__return_false' );
		}
	}

	/**
	 * What the plugin and SiteChorus print for a German page and the German sitemap.
	 *
	 * @return array<string,mixed>
	 */
	private function plugin_answers(): array {
		$head = $this->head( 'http://example.org/de/ueber-uns/' );

		return array(
			'head'      => $head,
			'locales'   => $this->plugin_open_graph_locales(),
			'language'  => $this->plugin_schema_language(),
			'canonical' => $this->plugin_canonical( 'http://example.org/de/ueber-uns/' ),
			'noindex'   => $this->plugin_noindex(),
			'sitemap'   => $this->sitemap_posts(),
		);
	}

	public function test_the_head_leaves_the_canonical_and_open_graph_to_the_plugin(): void {
		$head = $this->head( 'http://example.org/de/category/garten/' );

		$this->assertSame( array(), self::canonicals( $head ), 'The plugin prints the archive\'s canonical address.' );
		$this->assertTrue( $this->plugin()->prints_canonical() );
		ob_start();
		HeadTags::alternates();
		$this->assertStringNotContainsString( 'og:locale', (string) ob_get_clean() );
	}
}
