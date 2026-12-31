<?php
/**
 * The front-end performance budget, measured on the bilingual and the market
 * lab sites.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Bench;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Plugin;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Tests\Support\RedirectSent;
use SiteChorus\Tests\Support\RequestsTestCase;
use SiteChorus\Security\Actor;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringSource;
use SiteChorus\Strings\StringsService;
use SiteChorusLabBilingualSite;
use SiteChorusLabMarketSite;

/**
 * For each kind of front-end request in each live edition, compares the
 * request with SiteChorus active against the same object or listing with
 * SiteChorus inactive, requested at an address WordPress resolves on its
 * own (`?p=`, `?page_id=`, `?cat=`, `?tag_id=`, `?post_type=`, `?s=`), so
 * the baseline is always the same successful page.
 *
 * - Queries: every query of the request (`$wpdb->num_queries`), with
 *   SiteChorus active minus inactive; cold (object cache flushed first) and
 *   warm (the same request again). Fails above 2 extra queries warm or 4
 *   cold.
 * - Time: after one warm-up, the median of 11 warm samples per side,
 *   alternating between the sides, so a machine that slows down or speeds
 *   up affects both alike. A request is over budget when SiteChorus makes
 *   it both more than 25 % slower than the same page without SiteChorus
 *   and slower by more than the table's limit in typical pages: 1.0 for
 *   the block theme and 1.25 for the classic theme and the market site
 *   (`MAX_SLOWER_TYPICAL`), a typical page being the median time without
 *   SiteChorus of every request in the same table (one site with one
 *   theme), measured in the same run. On a quiet machine the limits are
 *   12 to 16 ms. Both limits are measured against the run's own baselines,
 *   so load on the machine, which slows both sides of every request alike,
 *   does not decide. A slowdown of fixed length, such as a wait, counts for
 *   less the busier the machine is, because the typical page grows with
 *   the load and the wait does not. A request over budget is measured
 *   again, twice, and fails when it is over budget every time; each new
 *   measurement is judged against the typical page grown or shrunk as the
 *   machine's pace changed since the first pass (the median change of the
 *   time without SiteChorus of that request and of the two requests
 *   nearest the typical page, measured again beside it), so a change in
 *   load between the two does not decide either. Time over budget fails;
 *   it never only warns.
 *
 * A request runs like a page load: WordPress parses it and runs the main
 * query, then the theme's template renders (sitemaps build their XML). The
 * canonical redirect is left out of both sides, because the baseline
 * addresses are not canonical. "Inactive" takes every SiteChorus hook off,
 * and every request starts with SiteChorus's per-request state cleared, as a
 * new PHP process would. The site's link index is resolved to the end when
 * it is built, so the pages measured map the links in their content: the
 * rye bread posts' links must lead to their page's language
 * (`SiteChorusLabBilingualSite::CONTENT_LINKS`). Prints a table and writes
 * `.lab/bench/latest.json`.
 *
 * The market site (`SiteChorusLabMarketSite`, on a site whose language is
 * German, with the block theme) is measured the same way: German
 * (Austria)'s market page, home, product archive, sitemap index and page
 * and product sitemaps under `/at/` against the same German pages at the
 * root with SiteChorus inactive. Its sitemaps hold fewer entries (at least
 * 8), and its rows go to the report's `market` section.
 *
 * @phpstan-type Row array{edition:string,request:string,address:string,baseline:string,queries:array{cold:array{active:int,inactive:int,extra:int},warm:array{active:int,inactive:int,extra:int}},time:array{active_ms?:float,inactive_ms?:float,extra_ms?:float,extra_percent?:float,typical_ms?:float,extra_typical?:float,limit_typical?:float,measured?:int},passed:bool}
 */
final class PerformanceBudgetTest extends RequestsTestCase {

	public const MAX_EXTRA_WARM     = 2;
	public const MAX_EXTRA_COLD     = 4;
	public const MAX_SLOWER_PERCENT = 25.0;

	/**
	 * The most a request may be slower, in typical pages of the same run
	 * (`typical_ms()`), by table. On a quiet development machine a typical
	 * page took 12 to 13 ms with the block theme, 10 to 12 ms with the
	 * classic theme and 12 to 13 ms on the market site, so the limits are
	 * 12 to 16 ms there, and they grow with the load. The classic theme's
	 * archives print ten posts with their links, and the market site's
	 * sitemaps and term archives vary more from run to run under load, so
	 * both leave more room in typical pages than the block theme. In every
	 * cell of the PHP, WordPress and database matrix, the worst rows took
	 * 0.61 (block), 1.14 (classic) and 0.80 (market) typical pages, and in
	 * runs on a machine under heavy load 0.78, 1.21 and 1.10.
	 *
	 * @var array{block:float,classic:float,market:float}
	 */
	public const MAX_SLOWER_TYPICAL = array(
		'block'   => 1.0,
		'classic' => 1.25,
		'market'  => 1.25,
	);

	public const SAMPLES = 11;

	/**
	 * How often a request over budget is measured again before it fails.
	 */
	public const MEASURED_AGAIN = 2;

	/**
	 * Results by theme, written after each theme.
	 *
	 * @var array<string,list<Row>>
	 */
	private static array $results = array();

	/**
	 * Where the links in content lead on the pages that hold them, by theme.
	 *
	 * @var array<string,array<string,list<string>>>
	 */
	private static array $content_links = array();

	/**
	 * Results of the market site.
	 *
	 * @var list<Row>
	 */
	private static array $market_results = array();

	/**
	 * The typical page of each table's first pass, in ms (`typical_ms()`).
	 *
	 * @var array<string,float>
	 */
	private static array $typical = array();

	/**
	 * Hooks each theme's functions file added when it was loaded, by theme:
	 * PHP loads the file once per process, and a later test that switches
	 * to the theme again adds them again.
	 *
	 * @var array<string,list<array{0:string,1:int,2:callable,3:int}>>
	 */
	private static array $theme_hooks = array();

	/**
	 * Entries a measured child sitemap holds at least.
	 *
	 * @var int
	 */
	private int $min_sitemap_entries = 20;

	/**
	 * The site language before a test changed it, if one did.
	 *
	 * @var array{0:mixed}|null
	 */
	private ?array $previous_locale = null;

	/**
	 * The output of the last page load.
	 *
	 * @var string
	 */
	private string $output = '';

	/**
	 * SiteChorus hooks taken off while it is inactive.
	 *
	 * @var list<array{0:string,1:int,2:callable,3:int}>
	 */
	private array $detached = array();

	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/tools/lab/product-type.php';
		require_once dirname( __DIR__, 2 ) . '/tools/lab/bilingual-site.php';

		sitechorus_lab_register_product_type();
		$this->use_permalinks( '/%postname%/' );

		add_filter( 'wp_using_themes', '__return_true' );
		remove_action( 'template_redirect', 'redirect_canonical' );

		// get_header() and its siblings load their file once per process;
		// every measured page load needs them.
		foreach ( array( 'header', 'footer', 'sidebar' ) as $part ) {
			add_action( "get_{$part}", array( $this, 'load_theme_part' ), 10, 2 );
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function tear_down(): void {
		$this->attach();
		Compiler::remove_all();
		remove_filter( 'wp_using_themes', '__return_true' );
		add_action( 'template_redirect', 'redirect_canonical' );
		unregister_post_type( 'product' );
		MarketPages::forget();
		MarketTerms::forget();

		if ( taxonomy_exists( 'mill_type' ) ) {
			unregister_taxonomy( 'mill_type' );
		}

		if ( null !== $this->previous_locale ) {
			if ( null === $this->previous_locale[0] ) {
				unset( $GLOBALS['locale'] );
			} else {
				$GLOBALS['locale'] = $this->previous_locale[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the site language a test changed.
			}

			$this->previous_locale = null;
		}

		parent::tear_down();
	}

	/**
	 * Load a classic theme's header, footer or sidebar for this page load.
	 *
	 * @param mixed $name Part name, or null.
	 * @param mixed $args Arguments for the part.
	 */
	public function load_theme_part( $name = null, $args = array() ): void {
		$part      = substr( current_action(), 4 );
		$templates = is_string( $name ) && '' !== $name ? array( "{$part}-{$name}.php", "{$part}.php" ) : array( "{$part}.php" );
		$located   = locate_template( $templates );

		if ( '' !== $located ) {
			load_template( $located, false, is_array( $args ) ? $args : array() );
		}
	}

	public function test_block_theme_keeps_the_budget(): void {
		$this->bench( 'block', 'twentytwentyfive' );
	}

	public function test_classic_theme_keeps_the_budget(): void {
		// The theme is loaded after WordPress's own setup ran in this process.
		$this->setExpectedIncorrectUsage( "add_theme_support( 'title-tag' )" );
		$this->bench( 'classic', 'twentytwentyone' );
	}

	/**
	 * The market site, measured after the bilingual site so the bilingual
	 * rows are measured as before it existed.
	 */
	public function test_market_site_keeps_the_budget(): void {
		$this->assertTrue( wp_get_theme( 'twentytwentyfive' )->exists(), 'The twentytwentyfive theme is not installed. Run the bench with composer run bench.' );
		$this->use_german_site();
		$this->load_theme( 'twentytwentyfive' );

		require_once dirname( __DIR__, 2 ) . '/tools/lab/market-module.php';
		require_once dirname( __DIR__, 2 ) . '/tools/lab/market-site.php';

		// The module hooks in when it is loaded, once per process, and registers its taxonomy and rewrite rule during WordPress's setup, which is over.
		sitechorus_lab_register_market_module();
		sitechorus_lab_market_init();
		flush_rewrite_rules( false );

		SiteChorusLabMarketSite::build( 'block' );

		// The test case's tear_down drops WordPress's sitemaps and their query
		// variables after every test; without them a sitemap address would
		// load the front page.
		wp_sitemaps_get_server();

		$this->min_sitemap_entries = 8;
		$rows                      = array();
		$requests                  = $this->market_requests();

		foreach ( $requests as list( $edition, $request, $address, $baseline ) ) {
			$rows[] = $this->measure( $edition, $request, $address, $baseline );
		}

		$rows = $this->judged( 'market', $requests, $rows );

		self::$market_results = $rows;
		$this->report_market( $rows );

		// The sitemap rows measured sitemaps.
		foreach ( array(
			'/at/wp-sitemap.xml'                 => '<sitemapindex',
			'/at/wp-sitemap-posts-page-1.xml'    => '<urlset',
			'/at/wp-sitemap-posts-product-1.xml' => '<urlset',
		) as $sitemap => $root ) {
			$this->load( 'http://example.org' . $sitemap, false );
			$this->assertStringContainsString( $root, $this->output, "{$sitemap} is a sitemap." );
		}

		// The measured archive finds market pages: the German products. The theme prints them with a block pattern, which the bench does not register, so no archive row shows its list.
		$this->load( 'http://example.org/at/muehlenarten/elektrische-muehlen/', false );
		$this->assertContains( 'filtermuehle-timer', wp_list_pluck( $GLOBALS['wp_query']->posts, 'post_name' ), 'The archive lists the German products.' );
		$this->assertStringContainsString( 'Elektrische Mühlen</span></h1>', $this->output, 'It is the page of the term.' );

		// The measured guide and price comparison show their market's offers with the market's partner tag: German (Austria)'s under /at/, German's at the root.
		$pages = array(
			'/at/kaffeemuehlen-ratgeber/'           => 'de-at',
			'/at/preisvergleich/scheibenmuehle-64/' => 'de-at',
			'/kaffeemuehlen-ratgeber/'              => 'de',
			'/preisvergleich/scheibenmuehle-64/'    => 'de',
		);

		foreach ( $pages as $page => $edition ) {
			$this->load( 'http://example.org' . $page, false );

			foreach ( array( 'de', 'de-at' ) as $other ) {
				foreach ( (array) sitechorus_lab_market_shops( $other ) as $shop ) {
					if ( $other === $edition ) {
						$this->assertStringContainsString( $shop['name'], $this->output, "{$page} shows the offers of {$edition}." );
					} else {
						$this->assertStringNotContainsString( $shop['name'], $this->output, "{$page} shows no offers of {$other}." );
					}
				}
			}

			$this->assertStringContainsString( 'partner=' . SiteChorusLabMarketSite::MARKETS[ $edition ]['data']['partner_tag'], $this->output, "{$page} links offers with the partner tag of {$edition}." );
		}

		$failed = array_filter( $rows, static fn ( array $row ): bool => ! $row['passed'] );
		$this->assertSame( array(), array_values( array_map( static fn ( array $row ): string => $row['edition'] . ' ' . $row['request'] . ' (' . $row['address'] . ')', $failed ) ), 'These requests of the market site break the performance budget.' );
	}

	/**
	 * Start again as a site whose language is German: SiteChorus is set up
	 * anew, so German becomes the main language at the root.
	 */
	private function use_german_site(): void {
		global $wpdb;

		// No language data yet, as on a German site that installs SiteChorus.
		$taxonomies = "'" . EditionTerms::POST_TAXONOMY . "', '" . EditionTerms::TERM_TAXONOMY . "'";
		$wpdb->query( "DELETE tr FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) WHERE tt.taxonomy IN ({$taxonomies})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant taxonomy names.
		$wpdb->query( "DELETE t, tt FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt USING (term_id) WHERE tt.taxonomy IN ({$taxonomies})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant taxonomy names.
		$wpdb->query( 'DELETE FROM ' . ( new IndexTable() )->name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table name.
		wp_cache_flush();

		$this->previous_locale = array( $GLOBALS['locale'] ?? null );
		$GLOBALS['locale']     = 'de_DE'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The site's language, as WordPress keeps it.

		delete_option( SchemaManager::VERSION_OPTION );
		delete_option( EditionsStore::OPTION );
		delete_option( Backfill::STATE_OPTION );
		EditionContext::set_request( null );
		self::clear_plugin_state();

		Lifecycle::activate_site();
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
	}

	/**
	 * German (Austria)'s requests on the market site: edition, request,
	 * address with SiteChorus active, the same German page at the root.
	 *
	 * @return list<array{0:string,1:string,2:string,3:string}>
	 */
	private function market_requests(): array {
		$site = 'http://example.org';

		return array(
			array( 'de-at', 'market page', $site . '/at/kaffeemuehlen-ratgeber/', $site . '/kaffeemuehlen-ratgeber/' ),
			array( 'de-at', 'front page', $site . '/at/', $site . '/' ),
			array( 'de-at', 'post type archive', $site . '/at/produkte/', $site . '/products/' ),
			array( 'de-at', 'market term archive', $site . '/at/muehlenarten/elektrische-muehlen/', $site . '/muehlenart/elektrische-muehlen/' ),
			array( 'de-at', 'own route', $site . '/at/preisvergleich/scheibenmuehle-64/', $site . '/preisvergleich/scheibenmuehle-64/' ),
			array( 'de-at', 'sitemap index', $site . '/at/wp-sitemap.xml', $site . '/wp-sitemap.xml' ),
			array( 'de-at', 'pages sitemap', $site . '/at/wp-sitemap-posts-page-1.xml', $site . '/wp-sitemap-posts-page-1.xml' ),
			array( 'de-at', 'products sitemap', $site . '/at/wp-sitemap-posts-product-1.xml', $site . '/wp-sitemap-posts-product-1.xml' ),
		);
	}

	/**
	 * Seed the site, measure every request type, report and check the budget.
	 *
	 * @param string $variant    `block` or `classic`.
	 * @param string $stylesheet Theme directory.
	 */
	private function bench( string $variant, string $stylesheet ): void {
		$this->assertTrue( wp_get_theme( $stylesheet )->exists(), "The {$stylesheet} theme is not installed. Run the bench with composer run bench." );
		$this->load_theme( $stylesheet );

		$manifest = SiteChorusLabBilingualSite::build( $variant );
		$ids      = $manifest['ids'];
		$rows     = array();

		$this->translate_theme_texts( $stylesheet );

		$requests = $this->requests( $ids );

		foreach ( $requests as list( $edition, $request, $address, $baseline ) ) {
			$rows[] = $this->measure( $edition, $request, $address, $baseline );
		}

		$rows = $this->judged( $variant, $requests, $rows );

		self::$results[ $variant ]       = $rows;
		self::$content_links[ $variant ] = $this->content_links();
		$this->report( $variant, $rows );

		// The measured pages map real links: each leads where the page's language says.
		foreach ( SiteChorusLabBilingualSite::CONTENT_LINKS as $page => $links ) {
			$this->assertSame( array_values( $links ), self::$content_links[ $variant ][ $page ] ?? array(), "The links in the content of {$page} lead to the page's language." );
		}

		// German pages show the image versions' files (featured images, content images found by class and by address, the logo and the icon); English pages show the images themselves.
		foreach ( SiteChorusLabBilingualSite::image_files( $variant ) as $page => $files ) {
			$this->load( 'http://example.org' . $page, false );

			foreach ( $files['shows'] as $file ) {
				$this->assertStringContainsString( $file, $this->output, "{$page} shows {$file} ({$variant} theme)." );
			}

			foreach ( $files['absent'] as $file ) {
				$this->assertStringNotContainsString( $file, $this->output, "{$page} does not show {$file} ({$variant} theme)." );
			}

			// A content image's src keeps the size its address named, never the full size.
			foreach ( $files['sized'] ?? array() as $stem => $size ) {
				$this->assertMatchesRegularExpression( '#src="[^"]*/' . preg_quote( $stem, '#' ) . '(?:-[0-9]+)?-' . preg_quote( $size, '#' ) . '\.png"#', $this->output, "{$page} shows {$stem} in the size {$size} ({$variant} theme)." );
			}
		}

		$failed = array_filter( $rows, static fn ( array $row ): bool => ! $row['passed'] );
		$this->assertSame( array(), array_values( array_map( static fn ( array $row ): string => $row['edition'] . ' ' . $row['request'] . ' (' . $row['address'] . ')', $failed ) ), 'These requests break the performance budget.' );
	}

	/**
	 * Translate texts of the theme into German, so German pages load a
	 * compiled translation file, as a site with translated theme texts does.
	 *
	 * @param string $stylesheet Theme directory.
	 */
	private function translate_theme_texts( string $stylesheet ): void {
		$theme  = wp_get_theme( $stylesheet );
		$domain = (string) $theme->get( 'TextDomain' );
		$texts  = array_slice( ( new Scanner() )->texts_of( new StringSource( CatalogueString::FROM_THEME, $stylesheet, (string) $theme->get( 'Name' ), $theme->get_stylesheet_directory(), $domain ) ), 0, 40 );
		$ids    = ( new Catalogue() )->record( $texts, CatalogueString::FROM_THEME, $stylesheet, gmdate( 'Y-m-d H:i:s' ) );
		$values = array();

		foreach ( $texts as $text ) {
			if ( null === $text->plural ) {
				$values[ $ids[ $text->hash() ] ] = 'DE ' . $text->original;
			}
		}

		( new StringsService() )->set_many( Actor::system(), 'de', $values );
		$this->assertContains( $domain, Compiler::listed()['de'] ?? array(), 'German pages load a compiled translation file.' );
	}

	/**
	 * Switch to a theme and load it the way WordPress loads the active theme:
	 * its functions file, then what it hooked to the setup actions that
	 * already ran in this process.
	 *
	 * @param string $stylesheet Theme directory.
	 */
	private function load_theme( string $stylesheet ): void {
		global $wp_filter;

		switch_theme( $stylesheet );

		// WordPress adds these supports while it sets up the active theme.
		wp_enable_block_templates();
		_add_default_theme_supports();

		$file = get_stylesheet_directory() . '/functions.php';

		if ( ! is_file( $file ) ) {
			return;
		}

		// A theme an earlier test loaded: its functions file ran already and
		// what its setup did stays; only its hooks were taken off with the
		// test's.
		if ( isset( self::$theme_hooks[ $stylesheet ] ) ) {
			foreach ( self::$theme_hooks[ $stylesheet ] as list( $hook, $priority, $callback, $accepted ) ) {
				add_filter( $hook, $callback, $priority, $accepted );
			}

			return;
		}

		$hooks  = array( 'after_setup_theme', 'init', 'widgets_init' );
		$before = array();

		foreach ( $wp_filter as $hook => $handlers ) {
			$before[ $hook ] = array_map( 'array_keys', $handlers->callbacks );
		}

		require_once $file;

		self::$theme_hooks[ $stylesheet ] = array();

		foreach ( $wp_filter as $hook => $handlers ) {
			foreach ( $handlers->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $id => $callback ) {
					if ( ! in_array( $id, $before[ $hook ][ $priority ] ?? array(), true ) ) {
						self::$theme_hooks[ $stylesheet ][] = array( (string) $hook, (int) $priority, $callback['function'], (int) $callback['accepted_args'] );
					}
				}
			}
		}

		foreach ( $hooks as $hook ) {
			foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $priority => $callbacks ) {
				foreach ( $callbacks as $id => $callback ) {
					if ( ! in_array( $id, $before[ $hook ][ $priority ] ?? array(), true ) ) {
						call_user_func_array( $callback['function'], array() );
					}
				}
			}
		}
	}

	/**
	 * Request types per live edition: edition, request, address with
	 * SiteChorus active, address WordPress resolves without it.
	 *
	 * @param array<string,int> $ids Fixture IDs.
	 * @return list<array{0:string,1:string,2:string,3:string}>
	 */
	private function requests( array $ids ): array {
		$site = 'http://example.org';

		return array(
			array( 'en', 'front page', $site . '/', $site . '/' ),
			array( 'en', 'single post', $site . '/rye-bread/', $site . '/rye-bread/' ),
			array( 'en', 'page', $site . '/about/team/', $site . '/about/team/' ),
			array( 'en', 'category archive', $site . '/category/garden/', $site . '/category/garden/' ),
			array( 'en', 'tag archive', $site . '/tag/beds/', $site . '/tag/beds/' ),
			array( 'en', 'post type archive', $site . '/products/', $site . '/products/' ),
			array( 'en', 'search', $site . '/?s=bread', $site . '/?s=bread' ),
			array( 'en', '404', $site . '/no-such-address/', $site . '/no-such-address/' ),
			array( 'en', 'sitemap index', $site . '/wp-sitemap.xml', $site . '/wp-sitemap.xml' ),
			array( 'en', 'posts sitemap', $site . '/wp-sitemap-posts-post-1.xml', $site . '/wp-sitemap-posts-post-1.xml' ),
			array( 'de', 'front page', $site . '/de/', $site . '/?page_id=' . $ids['startseite'] ),
			array( 'de', 'single post', $site . '/de/roggenbrot/', $site . '/roggenbrot/' ),
			array( 'de', 'page', $site . '/de/ueber-uns/team/', $site . '/ueber-uns/team/' ),
			array( 'de', 'category archive', $site . '/de/c/garten/', $site . '/category/garten/' ),
			array( 'de', 'tag archive', $site . '/de/t/beete/', $site . '/tag/beete/' ),
			array( 'de', 'post type archive', $site . '/de/produkte/', $site . '/?post_type=product' ),
			array( 'de', 'search', $site . '/de/?s=brot', $site . '/?s=brot' ),
			array( 'de', '404', $site . '/de/no-such-address/', $site . '/no-such-address/' ),
			array( 'de', 'sitemap index', $site . '/de/wp-sitemap.xml', $site . '/wp-sitemap.xml' ),
			array( 'de', 'posts sitemap', $site . '/de/wp-sitemap-posts-post-1.xml', $site . '/wp-sitemap-posts-post-1.xml' ),
		);
	}

	/**
	 * Measure one request type.
	 *
	 * @param string $edition  Edition ID.
	 * @param string $request  Request type.
	 * @param string $address  Address with SiteChorus active.
	 * @param string $baseline Address without it.
	 * @return Row
	 */
	private function measure( string $edition, string $request, string $address, string $baseline ): array {
		$queries = array();

		// One unmeasured load each first: a first page load may store
		// something WordPress builds once (navigation fallbacks, options),
		// which must not count against either side.
		$this->detach();
		$this->load( $baseline, true );
		$this->attach();
		$this->load( $address, true );

		foreach ( array(
			'inactive' => $baseline,
			'active'   => $address,
		) as $mode => $url ) {
			if ( 'inactive' === $mode ) {
				$this->detach();
			}

			$queries['cold'][ $mode ] = $this->load( $url, true );
			$queries['warm'][ $mode ] = $this->load( $url, false );

			$this->attach();
		}

		$extra_cold = $queries['cold']['active'] - $queries['cold']['inactive'];
		$extra_warm = $queries['warm']['active'] - $queries['warm']['inactive'];

		return self::with_times(
			array(
				'edition'  => $edition,
				'request'  => $request,
				'address'  => (string) wp_make_link_relative( $address ),
				'baseline' => (string) wp_make_link_relative( $baseline ),
				'queries'  => array(
					'cold' => $queries['cold'] + array( 'extra' => $extra_cold ),
					'warm' => $queries['warm'] + array( 'extra' => $extra_warm ),
				),
				'time'     => array(),
				'passed'   => false,
			),
			$this->sample_times( $baseline, $address ),
			0.0,
			0.0,
			1
		);
	}

	/**
	 * Every request of a run judged against the budget, once the run's
	 * typical page time is known (`typical_ms()`). A busy machine can slow
	 * a few samples, so a request over budget is measured again, up to
	 * `MEASURED_AGAIN` times, and fails when it is over budget every time.
	 *
	 * The machine can get busier or quieter between the first pass and a
	 * new measurement, so a request measured again is judged against the
	 * typical page grown or shrunk as the machine's pace changed since then
	 * (`pace_since()`): a slowdown cannot pass because the load dropped
	 * after the first pass, and a good request does not fail because it
	 * rose.
	 *
	 * @param string                                           $table    `block`, `classic` or `market` (`MAX_SLOWER_TYPICAL`).
	 * @param list<array{0:string,1:string,2:string,3:string}> $requests Edition, request, address with SiteChorus and without, as measured.
	 * @param list<Row>                                        $rows     Their rows, in the same order.
	 * @return list<Row>
	 */
	private function judged( string $table, array $requests, array $rows ): array {
		$typical = self::typical_ms( $rows );
		$limit   = self::MAX_SLOWER_TYPICAL[ $table ];
		$first   = $rows;

		self::$typical[ $table ] = $typical;

		foreach ( $first as $index => $row ) {
			$times = array(
				'inactive' => (float) $row['time']['inactive_ms'],
				'active'   => (float) $row['time']['active_ms'],
			);
			$page  = $typical;
			$again = 0;

			while ( $again < self::MEASURED_AGAIN && self::is_slower( $times, $page, $limit ) ) {
				$times = $this->sample_times( $requests[ $index ][3], $requests[ $index ][2] );
				$page  = $typical * $this->pace_since( $first, $requests, $index, $times['inactive'], $typical );
				++$again;
			}

			$rows[ $index ] = self::with_times( $row, $times, $page, $limit, 1 + $again );
		}

		return $rows;
	}

	/**
	 * How much slower (above 1) or faster the machine serves pages now than
	 * during the first pass: the median of the fresh against the first time
	 * without SiteChorus of the request measured again and of the two other
	 * requests whose first time was nearest the typical page, measured now.
	 * The median keeps a single first measurement that a burst of load
	 * slowed from setting the limit. The two others are measured after the
	 * request, so a burst that starts in between must not raise its limit
	 * either: the pace goes above 1 only as far as the request's own page
	 * without SiteChorus, measured in turn with it, slowed down too.
	 *
	 * @param list<Row>                                        $first    The rows of the first pass.
	 * @param list<array{0:string,1:string,2:string,3:string}> $requests Their requests, in the same order.
	 * @param int                                              $index    The request measured again.
	 * @param float                                            $fresh    Its fresh time without SiteChorus, in ms.
	 * @param float                                            $typical  The first pass's typical page, in ms.
	 * @return float
	 */
	private function pace_since( array $first, array $requests, int $index, float $fresh, float $typical ): float {
		$then   = static fn ( int $row ): float => (float) $first[ $row ]['time']['inactive_ms'];
		$ratios = $then( $index ) > 0 ? array( $fresh / $then( $index ) ) : array();
		$others = array_values( array_diff( array_keys( $first ), array( $index ) ) );

		usort( $others, static fn ( int $a, int $b ): int => abs( $then( $a ) - $typical ) <=> abs( $then( $b ) - $typical ) );

		foreach ( array_slice( $others, 0, 2 ) as $other ) {
			if ( $then( $other ) > 0 ) {
				$ratios[] = $this->baseline_ms( $requests[ $other ][3] ) / $then( $other );
			}
		}

		if ( array() === $ratios ) {
			return 1.0;
		}

		$own = $then( $index ) > 0 ? $fresh / $then( $index ) : 1.0;

		return min( self::median( $ratios ), max( 1.0, $own ) );
	}

	/**
	 * The median time of a page without SiteChorus, from `SAMPLES` loads.
	 *
	 * @param string $baseline Address without SiteChorus.
	 * @return float Milliseconds.
	 */
	private function baseline_ms( string $baseline ): float {
		$samples = array();

		$this->detach();

		for ( $i = 0; $i < self::SAMPLES; $i++ ) {
			$start = hrtime( true );
			$this->load( $baseline, false );
			$samples[] = ( hrtime( true ) - $start ) / 1e6;
		}

		$this->attach();

		return self::median( $samples );
	}

	/**
	 * A row with its times and its verdict.
	 *
	 * @param Row                                $row      The request's row.
	 * @param array{inactive:float,active:float} $times    Median times.
	 * @param float                              $typical  The typical page time in ms the row is judged against (`judged()`); 0 before it is known.
	 * @param float                              $limit    The table's limit in typical pages.
	 * @param int                                $measured How often the request was measured.
	 * @return Row
	 */
	private static function with_times( array $row, array $times, float $typical, float $limit, int $measured ): array {
		$extra_ms = $times['active'] - $times['inactive'];

		$row['time']   = array(
			'active_ms'     => round( $times['active'], 2 ),
			'inactive_ms'   => round( $times['inactive'], 2 ),
			'extra_ms'      => round( $extra_ms, 2 ),
			'extra_percent' => round( $times['inactive'] > 0 ? $extra_ms / $times['inactive'] * 100 : 0.0, 1 ),
			'typical_ms'    => round( $typical, 2 ),
			'extra_typical' => round( $typical > 0 ? $extra_ms / $typical : 0.0, 2 ),
			'limit_typical' => $limit,
			'measured'      => $measured,
		);
		$row['passed'] = $typical > 0 && $row['queries']['warm']['extra'] <= self::MAX_EXTRA_WARM && $row['queries']['cold']['extra'] <= self::MAX_EXTRA_COLD && ! self::is_slower( $times, $typical, $limit );

		return $row;
	}

	/**
	 * The time of a typical page on this machine during the run: the
	 * median time without SiteChorus of one table's requests. Load slows
	 * it as it slows every request, so the limit in typical pages holds on
	 * a busy machine as on an idle one.
	 *
	 * @param list<Row> $rows The table's rows.
	 * @return float Milliseconds.
	 */
	private static function typical_ms( array $rows ): float {
		return self::median( array_map( static fn ( array $row ): float => (float) $row['time']['inactive_ms'], $rows ) );
	}

	/**
	 * The median of some numbers; 0 for none.
	 *
	 * @param list<float> $values Numbers.
	 * @return float
	 */
	private static function median( array $values ): float {
		sort( $values );
		$count = count( $values );

		if ( 0 === $count ) {
			return 0.0;
		}

		return 0 === $count % 2 ? ( $values[ $count / 2 - 1 ] + $values[ $count / 2 ] ) / 2 : $values[ intdiv( $count, 2 ) ];
	}

	/**
	 * Where the links in the content of the fixture pages lead, as a visitor
	 * gets them: each link's path, in order.
	 *
	 * @return array<string,list<string>>
	 */
	private function content_links(): array {
		$found = array();

		foreach ( array_keys( SiteChorusLabBilingualSite::CONTENT_LINKS ) as $page ) {
			$this->load( 'http://example.org' . $page, false );
			preg_match_all( '#<a href="([^"]+)">link [0-9]+</a>#', $this->output, $matches );

			$found[ $page ] = array_map( static fn ( string $href ): string => (string) wp_parse_url( html_entity_decode( $href ), PHP_URL_PATH ), $matches[1] );
		}

		return $found;
	}

	/**
	 * Median times of both sides, from samples that alternate between them so
	 * a machine that slows down or speeds up affects both alike.
	 *
	 * @param string $baseline Address without SiteChorus.
	 * @param string $address  Address with SiteChorus.
	 * @return array{inactive:float,active:float} Milliseconds.
	 */
	private function sample_times( string $baseline, string $address ): array {
		$samples = array(
			'inactive' => array(),
			'active'   => array(),
		);

		for ( $i = 0; $i < self::SAMPLES; $i++ ) {
			foreach ( array(
				'inactive' => $baseline,
				'active'   => $address,
			) as $mode => $url ) {
				if ( 'inactive' === $mode ) {
					$this->detach();
				}

				$start = hrtime( true );
				$this->load( $url, false );
				$samples[ $mode ][] = ( hrtime( true ) - $start ) / 1e6;

				$this->attach();
			}
		}

		$times = array();

		foreach ( $samples as $mode => $values ) {
			sort( $values );
			$times[ $mode ] = $values[ intdiv( self::SAMPLES, 2 ) ];
		}

		return $times;
	}

	/**
	 * Whether SiteChorus makes a request clearly slower: by more than 25 %
	 * of the same page without it, and by more than the table's limit in
	 * typical pages of the run.
	 *
	 * @param array{inactive:float,active:float} $times   Median times.
	 * @param float                              $typical The typical page time in ms.
	 * @param float                              $limit   The table's limit in typical pages (`MAX_SLOWER_TYPICAL`).
	 * @return bool
	 */
	private static function is_slower( array $times, float $typical, float $limit ): bool {
		$extra = $times['active'] - $times['inactive'];

		return $extra > $limit * $typical && $times['inactive'] > 0 && $extra / $times['inactive'] * 100 > self::MAX_SLOWER_PERCENT;
	}

	/**
	 * Run one request like a page load and count its queries.
	 *
	 * @param string $url  Address.
	 * @param bool   $cold Whether to start with an empty object cache.
	 * @return int
	 */
	private function load( string $url, bool $cold ): int {
		// Templates run at the global scope in WordPress and read these directly.
		global $wpdb, $wp, $wp_query, $wp_the_query, $wp_rewrite, $wp_filter, $post, $posts, $authordata, $page, $pages, $more, $numpages, $multipage, $wp_version;

		if ( $cold ) {
			wp_cache_flush();
		}

		self::clear_plugin_state();

		// A new page load starts with empty script and style queues; in one
		// process they would keep growing from page to page.
		unset( $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );

		// Hooks WordPress adds while it renders a page (block style loading
		// adds output buffer and footer callbacks on every page) belong to
		// that page; in one process they would pile up and run once for every
		// earlier page.
		$hooks = array_map( static fn ( \WP_Hook $hook ): \WP_Hook => clone $hook, $wp_filter );

		$before = $wpdb->num_queries;

		// SITECHORUS_BENCH_QUERIES=cold (or warm) lists the queries of every cold (or warm) request.
		$listing = ( $cold ? 'cold' : 'warm' ) === getenv( 'SITECHORUS_BENCH_QUERIES' );
		$queries = array();
		$record  = static function ( $sql ) use ( &$queries ) {
			$queries[] = preg_replace( '/\s+/', ' ', (string) $sql );

			return $sql;
		};

		if ( $listing ) {
			add_filter( 'query', $record );
		}

		$level = ob_get_level();
		ob_start();

		try {
			$this->visit( $url, false );

			if ( '' !== (string) get_query_var( 'sitemap' ) ) {
				self::without_sitemap_output();
				do_action( 'template_redirect' );
				echo $this->sitemap_xml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered into a discarded buffer.
			} else {
				include ABSPATH . WPINC . '/template-loader.php';
			}
		} catch ( RedirectSent $redirect ) {
			$this->fail( "{$url} redirected to {$redirect->getMessage()}; the bench needs addresses that answer directly." );
		} finally {
			// WordPress buffers the template to process it at the end; finish
			// every buffer this load opened, as the end of a request would.
			while ( ob_get_level() > $level + 1 ) {
				ob_end_flush();
			}

			$output       = (string) ob_get_clean();
			$this->output = $output;
			remove_filter( 'query', $record );
			$wp_filter = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the hooks as they were before the page load.
		}

		if ( $listing ) {
			fwrite( STDERR, "\n{$url} (" . strlen( $output ) . " bytes)\n  " . implode( "\n  ", $queries ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bench diagnostics.
		}

		return $wpdb->num_queries - $before;
	}

	/**
	 * Keep WordPress from sending the sitemap (headers and exit); the bench
	 * builds the same XML itself.
	 */
	private static function without_sitemap_output(): void {
		global $wp_filter;

		foreach ( isset( $wp_filter['template_redirect'] ) ? $wp_filter['template_redirect']->callbacks : array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \WP_Sitemaps ) {
					remove_action( 'template_redirect', $callback['function'], $priority );
				}
			}
		}
	}

	/**
	 * The XML of the requested sitemap, as WordPress builds it.
	 *
	 * @return string
	 */
	private function sitemap_xml(): string {
		$server  = wp_sitemaps_get_server();
		$sitemap = (string) get_query_var( 'sitemap' );

		if ( 'index' === $sitemap ) {
			return (string) $server->renderer->get_sitemap_index_xml( $server->index->get_sitemap_list() );
		}

		$provider = $server->registry->get_provider( $sitemap );
		$this->assertNotNull( $provider );
		$list = $provider->get_url_list( max( 1, (int) get_query_var( 'paged' ) ), (string) get_query_var( 'sitemap-subtype' ) );
		$this->assertGreaterThanOrEqual( $this->min_sitemap_entries, count( $list ), "The child sitemap needs at least {$this->min_sitemap_entries} entries, so lookups per entry show." );

		return (string) $server->renderer->get_sitemap_xml( $list );
	}

	/**
	 * Clear SiteChorus's per-request memory, as a new request would start.
	 */
	private static function clear_plugin_state(): void {
		foreach ( get_declared_classes() as $class ) {
			if ( ! str_starts_with( $class, 'SiteChorus\\' ) || str_starts_with( $class, 'SiteChorus\\Tests\\' ) || Plugin::class === $class ) {
				continue;
			}

			$reflection = new ReflectionClass( $class );
			$defaults   = $reflection->getDefaultProperties();

			foreach ( $reflection->getProperties() as $property ) {
				if ( $property->isStatic() && ! $property->isReadOnly() ) {
					$property->setValue( null, $defaults[ $property->getName() ] ?? null );
				}
			}
		}
	}

	/**
	 * Take every SiteChorus hook off, as if the plugin were inactive.
	 */
	private function detach(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook => $handlers ) {
			foreach ( $handlers->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( self::belongs_to_plugin( $callback['function'] ) ) {
						$this->detached[] = array( (string) $hook, (int) $priority, $callback['function'], (int) $callback['accepted_args'] );
						remove_filter( (string) $hook, $callback['function'], (int) $priority );
					}
				}
			}
		}
	}

	/**
	 * Put the hooks back.
	 */
	private function attach(): void {
		foreach ( $this->detached as list( $hook, $priority, $callback, $accepted ) ) {
			add_filter( $hook, $callback, $priority, $accepted );
		}

		$this->detached = array();
	}

	/**
	 * Whether a hook callback is SiteChorus's (or its bundled Action Scheduler's).
	 *
	 * @param mixed $callback Callback.
	 * @return bool
	 */
	private static function belongs_to_plugin( mixed $callback ): bool {
		$class = null;

		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
			$class = explode( '::', $callback, 2 )[0];
		} elseif ( $callback instanceof Closure ) {
			$file = (string) ( new ReflectionFunction( $callback ) )->getFileName();

			return str_starts_with( $file, dirname( __DIR__, 2 ) . '/src/' ) || str_contains( $file, '/action-scheduler/' );
		}

		if ( null === $class ) {
			return false;
		}

		return ( str_starts_with( $class, 'SiteChorus\\' ) && ! str_starts_with( $class, 'SiteChorus\\Tests\\' ) ) || str_starts_with( $class, 'ActionScheduler' );
	}

	/**
	 * Print the table and write the results.
	 *
	 * @param string    $variant Theme variant.
	 * @param list<Row> $rows    Results.
	 */
	private function report( string $variant, array $rows ): void {
		$lines = self::table( sprintf( '%s theme', $variant ), $variant, $rows );

		foreach ( self::$content_links[ $variant ] ?? array() as $page => $links ) {
			$lines[] = sprintf( 'Links in the content of %s lead to %s', $page, implode( ', ', $links ) );
		}

		fwrite( STDERR, implode( "\n", $lines ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bench report.

		self::write_budget();
		BenchReport::write( 'themes', self::$results );
		BenchReport::write( 'content_links', self::$content_links );
	}

	/**
	 * Print the market site's table and write its results.
	 *
	 * @param list<Row> $rows Results.
	 */
	private function report_market( array $rows ): void {
		$lines = self::table( 'market site, German (Austria) at /at/ against German at the root, block theme', 'market', $rows );

		fwrite( STDERR, implode( "\n", $lines ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bench report.

		self::write_budget();
		BenchReport::write( 'market', self::$market_results );
	}

	/**
	 * The lines of a results table.
	 *
	 * @param string    $title What was measured.
	 * @param string    $table `block`, `classic` or `market` (`MAX_SLOWER_TYPICAL`).
	 * @param list<Row> $rows  Results.
	 * @return list<string>
	 */
	private static function table( string $title, string $table, array $rows ): array {
		$width   = max( array( 3, ...array_map( static fn ( array $row ): int => strlen( $row['edition'] ), $rows ) ) );
		$lines   = array();
		$lines[] = '';
		$lines[] = sprintf( 'Performance budget, %s (extra queries: at most %d warm, %d cold; time fails above +%d %% and above %.2f typical pages, a typical page taking %.2f ms in this run; a request measured again is judged against the typical page grown or shrunk as the pace of the machine changed)', $title, self::MAX_EXTRA_WARM, self::MAX_EXTRA_COLD, (int) self::MAX_SLOWER_PERCENT, self::MAX_SLOWER_TYPICAL[ $table ], self::$typical[ $table ] ?? 0.0 );
		$lines[] = sprintf( '%-' . $width . 's %-18s %-34s %11s %11s %10s %10s %8s %8s %5s %s', 'ed', 'request', 'address', 'cold +/tot', 'warm +/tot', 'active ms', 'base ms', 'diff %', 'typical', 'runs', 'result' );

		foreach ( $rows as $row ) {
			$lines[] = sprintf(
				'%-' . $width . 's %-18s %-34s %4d / %4d %4d / %4d %10.2f %10.2f %8.1f %8.2f %5d %s',
				$row['edition'],
				$row['request'],
				$row['address'],
				$row['queries']['cold']['extra'],
				$row['queries']['cold']['active'],
				$row['queries']['warm']['extra'],
				$row['queries']['warm']['active'],
				$row['time']['active_ms'],
				$row['time']['inactive_ms'],
				$row['time']['extra_percent'],
				$row['time']['extra_typical'],
				$row['time']['measured'] ?? 1,
				$row['passed'] ? 'ok' : 'OVER BUDGET'
			);
		}

		return $lines;
	}

	/**
	 * Write the budget the results are held to.
	 */
	private static function write_budget(): void {
		BenchReport::write(
			'budget',
			array(
				'max_extra_queries_warm' => self::MAX_EXTRA_WARM,
				'max_extra_queries_cold' => self::MAX_EXTRA_COLD,
				'max_slower_percent'     => self::MAX_SLOWER_PERCENT,
				'max_slower_typical'     => self::MAX_SLOWER_TYPICAL,
				'samples'                => self::SAMPLES,
				'measured_again'         => self::MEASURED_AGAIN,
			)
		);
	}
}
