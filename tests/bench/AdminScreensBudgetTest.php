<?php
/**
 * The admin screens' query budget, measured on the bilingual lab site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Bench;

use SiteChorus\Admin\ActivityScreen;
use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SeoCheckScreen;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\StringsScreen;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Sources\WordPressAiClient;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\StringsService;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorusLabBilingualSite;

/**
 * Renders every SiteChorus screen and `view=` state this repository has, as
 * an administrator on the bilingual lab content, and counts its database
 * queries with the object cache flushed first.
 *
 * - Queries: each screen has a fixed budget. The same screen is rendered
 *   again after 30 more posts in each language; its count must not grow,
 *   which shows the screen reads cached counts and pages its lists instead
 *   of loading every item. Where WordPress has its AI client with AI on
 *   (7.0 and later), the screens that say whether WordPress AI can
 *   translate read its last stored check, one query more
 *   (`READ_WORDPRESS_AI_CHECK`).
 * - Time: the median of five renders is reported in `.lab/bench/latest.json`
 *   (`admin`), but never fails the bench, because absolute times differ
 *   between machines. A review round checks it against the 300 ms of
 *   `ux.md` principle 9.
 *
 * @phpstan-type Row array{screen:string,query:array<string,string>,queries:int,queries_with_more_content:int,budget:int,median_ms:float,passed:bool}
 */
final class AdminScreensBudgetTest extends EditionsTestCase {

	/**
	 * Most queries per screen, object cache flushed. Numbers that do not
	 * grow with content.
	 */
	public const BUDGETS = array(
		'overview'         => 36,
		'seo-check'        => 9,
		'languages'        => 10,
		'languages-add'    => 5,
		'languages-edit'   => 12,
		'languages-launch' => 26,
		'translations'     => 30,
		'translations-fr'  => 29,
		'jobs'             => 8,
		'strings'          => 14,
		'activity'         => 9,
		'activity-runs'    => 9,
		'settings'         => 6,
		'settings-address' => 6,
		'settings-content' => 16,
		'settings-sources' => 9, // One of them asks whether a tool is connected, for the coding agent's card.
		'settings-tools'   => 10,
		'settings-privacy' => 6,
	);

	/**
	 * The screens that say whether WordPress AI can translate. Where
	 * WordPress has its AI client with AI on, they read the source's last
	 * stored check (`SourceChecks`, an option not autoloaded), so their
	 * budget has one query more there.
	 */
	public const READ_WORDPRESS_AI_CHECK = array( 'languages-edit', 'settings-sources' );

	/**
	 * Renders per screen for the median.
	 */
	public const SAMPLES = 5;

	public function set_up(): void {
		parent::set_up();

		require_once dirname( __DIR__, 2 ) . '/tools/lab/product-type.php';
		require_once dirname( __DIR__, 2 ) . '/tools/lab/bilingual-site.php';

		sitechorus_lab_register_product_type();
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down(): void {
		unregister_post_type( 'product' );
		$_GET = array();
		switch_theme( WP_DEFAULT_THEME );
		Compiler::remove_all();

		parent::tear_down();
	}

	public function test_admin_screens_keep_their_query_budget(): void {
		switch_theme( 'twentytwentyfive' );
		SiteChorusLabBilingualSite::build( 'block' );

		// The cached check for Polylang data is made once on a site's first admin
		// load and then hourly (an autoloaded option); every load measured is a later one.
		PolylangDetector::has_data();

		while ( array() !== ( new Backfill() )->pending() ) {
			( new Backfill() )->run_batch();
		}

		// The theme's texts, so Strings lists a page of them.
		( new StringsService() )->scan_now( Actor::system() );

		// A finished SEO check, so Search engines lists its findings with their pages.
		( new LinkIndex() )->run_to_end();
		$this->assertSame( SeoCheck::DONE, ( new SeoCheck() )->run( Actor::system() ) );
		$this->assertNotSame( array(), array_merge( ...array_column( ( new SeoCheck() )->read( Actor::system() )['findings'] ?? array(), 'items' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );

		$screens  = $this->screens();
		$rows     = array();
		$ai_check = ( new WordPressAiClient() )->is_enabled();

		foreach ( $screens as $name => $screen ) {
			$rows[ $name ] = array(
				'screen'  => $name,
				'query'   => $screen['query'],
				'queries' => $this->queries( $screen ),
				'budget'  => self::BUDGETS[ $name ] + ( $ai_check && in_array( $name, self::READ_WORDPRESS_AI_CHECK, true ) ? 1 : 0 ),
			);
		}

		$this->add_content( 30 );

		foreach ( $screens as $name => $screen ) {
			$rows[ $name ]['queries_with_more_content'] = $this->queries( $screen );
			$rows[ $name ]['median_ms']                 = $this->median_ms( $screen );
			$rows[ $name ]['passed']                    = $rows[ $name ]['queries'] <= $rows[ $name ]['budget'] && $rows[ $name ]['queries_with_more_content'] <= $rows[ $name ]['queries'];
		}

		$this->report( array_values( $rows ) );

		$failed = array_keys( array_filter( $rows, static fn ( array $row ): bool => ! $row['passed'] ) );
		$this->assertSame( array(), $failed, 'These admin screens break their query budget.' );
	}

	/**
	 * The screens and states to measure.
	 *
	 * @return array<string,array{render:callable,query:array<string,string>}>
	 */
	private function screens(): array {
		return array(
			'overview'         => array(
				'render' => array( OverviewScreen::class, 'render' ),
				'query'  => array( 'page' => Screens::OVERVIEW ),
			),
			'seo-check'        => array(
				'render' => array( OverviewScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::OVERVIEW,
					'view' => SeoCheckScreen::VIEW,
				),
			),
			'languages'        => array(
				'render' => array( LanguagesScreen::class, 'render' ),
				'query'  => array( 'page' => Screens::LANGUAGES ),
			),
			'languages-add'    => array(
				'render' => array( LanguagesScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::LANGUAGES,
					'view' => 'add',
				),
			),
			'languages-edit'   => array(
				'render' => array( LanguagesScreen::class, 'render' ),
				'query'  => array(
					'page'    => Screens::LANGUAGES,
					'view'    => 'edit',
					'edition' => 'fr',
				),
			),
			'languages-launch' => array(
				'render' => array( LanguagesScreen::class, 'render' ),
				'query'  => array(
					'page'    => Screens::LANGUAGES,
					'view'    => 'launch',
					'edition' => 'fr',
				),
			),
			'translations'     => array(
				'render' => array( TranslationsScreen::class, 'render' ),
				'query'  => array( 'page' => Screens::TRANSLATIONS ),
			),
			'translations-fr'  => array(
				'render' => array( TranslationsScreen::class, 'render' ),
				'query'  => array(
					'page'    => Screens::TRANSLATIONS,
					'edition' => 'fr',
					'status'  => 'missing',
				),
			),
			'jobs'             => array(
				'render' => array( JobsScreen::class, 'render' ),
				'query'  => array( 'page' => Screens::JOBS ),
			),
			'strings'          => array(
				'render' => array( StringsScreen::class, 'render' ),
				'query'  => array(
					'page'    => Screens::STRINGS,
					'edition' => 'de',
				),
			),
			'activity'         => array(
				'render' => array( ActivityScreen::class, 'render' ),
				'query'  => array( 'page' => Screens::ACTIVITY ),
			),
			'activity-runs'    => array(
				'render' => array( ActivityScreen::class, 'render' ),
				'query'  => array(
					'page'    => Screens::ACTIVITY,
					'kind'    => 'languages',
					'edition' => 'de',
				),
			),
			'settings'         => array(
				'render' => array( SettingsScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::SETTINGS,
					'tab'  => 'general',
				),
			),
			'settings-address' => array(
				'render' => array( SettingsScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::SETTINGS,
					'tab'  => 'addresses',
				),
			),
			'settings-content' => array(
				'render' => array( SettingsScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::SETTINGS,
					'tab'  => 'content',
				),
			),
			'settings-sources' => array(
				'render' => array( SettingsScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::SETTINGS,
					'tab'  => 'sources',
				),
			),
			'settings-tools'   => array(
				'render' => array( SettingsScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::SETTINGS,
					'tab'  => 'tools',
				),
			),
			'settings-privacy' => array(
				'render' => array( SettingsScreen::class, 'render' ),
				'query'  => array(
					'page' => Screens::SETTINGS,
					'tab'  => 'privacy',
				),
			),
		);
	}

	/**
	 * Queries of one render with the object cache and SiteChorus's cached
	 * answers flushed, as on a first visit.
	 *
	 * @param array{render:callable,query:array<string,string>} $screen Screen.
	 * @return int
	 */
	private function queries( array $screen ): int {
		global $wpdb;

		wp_cache_flush();
		Placements::forget();
		$before = $wpdb->num_queries;
		$this->render( $screen );

		return $wpdb->num_queries - $before;
	}

	/**
	 * Median time of five warm renders, in milliseconds.
	 *
	 * @param array{render:callable,query:array<string,string>} $screen Screen.
	 * @return float
	 */
	private function median_ms( array $screen ): float {
		$times = array();

		for ( $sample = 0; $sample < self::SAMPLES; $sample++ ) {
			$start = hrtime( true );
			$this->render( $screen );
			$times[] = ( hrtime( true ) - $start ) / 1e6;
		}

		sort( $times );

		return round( $times[ intdiv( count( $times ), 2 ) ], 2 );
	}

	/**
	 * Render a screen into nothing.
	 *
	 * @param array{render:callable,query:array<string,string>} $screen Screen.
	 */
	private function render( array $screen ): void {
		$_GET = $screen['query'];
		ob_start();

		try {
			call_user_func( $screen['render'] );
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * More posts in each language: originals in English, German ones and
	 * French ones.
	 *
	 * @param int $count Posts per language.
	 */
	private function add_content( int $count ): void {
		for ( $index = 0; $index < $count; $index++ ) {
			self::factory()->post->create(
				array(
					'post_title'   => 'Garden note ' . $index,
					'post_content' => '<!-- wp:paragraph --><p>A short note about the garden.</p><!-- /wp:paragraph -->',
					'post_status'  => 'publish',
				)
			);
			foreach ( array(
				'de' => 'Gartennotiz ',
				'fr' => 'Note du jardin ',
			) as $edition => $title ) {
				EditionContext::creating_in(
					$edition,
					fn () => self::factory()->post->create(
						array(
							'post_title'  => $title . $index,
							'post_status' => 'publish',
						)
					)
				);
			}
		}
	}

	/**
	 * Print the table and write the results.
	 *
	 * @param list<Row> $rows Results.
	 */
	private function report( array $rows ): void {
		$lines   = array( '', 'Admin screens, bilingual lab (queries with the object cache flushed; time is reported, never failed)' );
		$lines[] = sprintf( '%-18s %8s %10s %8s %10s %s', 'screen', 'queries', '+content', 'budget', 'median ms', 'result' );

		foreach ( $rows as $row ) {
			$lines[] = sprintf( '%-18s %8d %10d %8d %10.2f %s', $row['screen'], $row['queries'], $row['queries_with_more_content'], $row['budget'], $row['median_ms'], $row['passed'] ? 'ok' : 'OVER BUDGET' );
		}

		fwrite( STDERR, implode( "\n", $lines ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bench report.

		BenchReport::write(
			'admin',
			array(
				'target_ms' => 300,
				'samples'   => self::SAMPLES,
				'screens'   => $rows,
			)
		);
	}
}
