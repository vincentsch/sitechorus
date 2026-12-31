<?php
/**
 * Tests of the comparison benchmark's tools (tools/bench-compare.sh and
 * tools/bench-compare/): the site's content definition, the plugin and
 * statistics helpers, the grouping of SiteChorus's own queries, the report
 * written from a run's raw results, and the options both scripts refuse
 * before they create anything.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use SiteChorusBenchContent;
use SiteChorusBenchPlugins;
use SiteChorusBenchStats;

final class ComparisonBenchmarkTest extends TestCase {

	/**
	 * Files the test wrote, removed after each test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public static function setUpBeforeClass(): void {
		$tools = dirname( __DIR__, 3 ) . '/tools/bench-compare';

		require_once $tools . '/content.php';
		require_once $tools . '/plugins.php';
		require_once $tools . '/stats.php';
		require_once $tools . '/measurement.php';
	}

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}

		$this->files = array();
	}

	public function test_the_site_has_100_posts_10_pages_8_categories_and_20_tags_in_both_languages(): void {
		$size  = SiteChorusBenchContent::size();
		$posts = SiteChorusBenchContent::posts();

		$this->assertSame( 100, $size['posts'] );
		$this->assertSame( 10, $size['pages'] );
		$this->assertSame( 8, $size['categories'] );
		$this->assertSame( 20, $size['tags'] );
		$this->assertSame( 8, $size['menu_items'] );
		$this->assertGreaterThan( 0, $size['featured'] );
		$this->assertCount( $size['posts'], $posts );
		$this->assertArrayHasKey( SiteChorusBenchContent::MEASURED_POST, $posts );
		$this->assertArrayHasKey( SiteChorusBenchContent::MEASURED_CATEGORY, SiteChorusBenchContent::CATEGORIES );
		$this->assertArrayHasKey( SiteChorusBenchContent::FRONT_PAGE, SiteChorusBenchContent::PAGES );
		$this->assertArrayHasKey( SiteChorusBenchContent::POSTS_PAGE, SiteChorusBenchContent::PAGES );

		foreach ( array( 'en', 'de' ) as $language ) {
			$names = SiteChorusBenchContent::names( $language );

			$this->assertCount( $size['posts'], array_unique( $names['post'] ), "Every {$language} post has its own title." );
			$this->assertCount( $size['pages'], array_unique( $names['page'] ) );
			$this->assertCount( $size['categories'], array_unique( $names['category'] ) );
			$this->assertCount( $size['tags'], array_unique( $names['post_tag'] ) );

			$slugs = array_map( static fn ( array $post ): string => $post[ $language ]['slug'], $posts );
			$this->assertCount( $size['posts'], array_unique( $slugs ), "Every {$language} post has its own slug." );
		}
	}

	public function test_every_english_text_has_a_german_text_that_differs(): void {
		$texts = SiteChorusBenchContent::texts();
		$posts = SiteChorusBenchContent::posts();
		$post  = $posts[ SiteChorusBenchContent::MEASURED_POST ];

		$this->assertSame( $post['de']['title'], $texts[ $post['en']['title'] ] );
		$this->assertSame( SiteChorusBenchContent::SITE['title']['de'], $texts[ SiteChorusBenchContent::SITE['title']['en'] ] );

		foreach ( $texts as $english => $german ) {
			$this->assertNotSame( '', $german, "\"{$english}\" has a German text." );
			$this->assertNotSame( $english, $german, "\"{$english}\" is translated." );
		}

		// German titles must not repeat an English one, or the check after seeding could not tell them apart.
		$this->assertSame( array(), array_intersect( SiteChorusBenchContent::names( 'en' )['post'], SiteChorusBenchContent::names( 'de' )['post'] ) );
	}

	public function test_each_lab_may_run_only_its_own_multilingual_plugin(): void {
		$this->assertTrue( SiteChorusBenchPlugins::is_multilingual( 'polylang' ) );
		$this->assertTrue( SiteChorusBenchPlugins::is_multilingual( 'translatepress-multilingual' ) );
		$this->assertTrue( SiteChorusBenchPlugins::is_multilingual( 'wpml-string-translation' ) );
		$this->assertFalse( SiteChorusBenchPlugins::is_multilingual( 'classic-editor' ) );

		$this->assertTrue( SiteChorusBenchPlugins::is_own( 'polylang', 'polylang' ) );
		$this->assertFalse( SiteChorusBenchPlugins::is_own( 'polylang', 'sitechorus' ) );
		$this->assertTrue( SiteChorusBenchPlugins::is_own( 'wpml', 'wpml-string-translation' ) );
		$this->assertFalse( SiteChorusBenchPlugins::is_own( 'plain', 'sitechorus' ), 'The plain lab runs no multilingual plugin.' );
	}

	public function test_the_summary_is_the_median_with_the_lowest_and_highest_value(): void {
		$this->assertSame(
			array(
				'median' => 3.0,
				'min'    => 1.0,
				'max'    => 9.0,
				'n'      => 3,
			),
			SiteChorusBenchStats::summary( array( 9, 1, 3 ) )
		);
		$this->assertSame( 2.5, SiteChorusBenchStats::summary( array( 4, 1, 2, 3 ) )['median'] );
		$this->assertSame( 0, SiteChorusBenchStats::summary( array() )['n'] );
	}

	public function test_sitechorus_own_queries_are_grouped_by_hook_and_code(): void {
		$queries = array(
			array( 'SELECT 1', 0.1, "require('index.php'), wp_nav_menu, apply_filters('term_link'), WP_Hook->apply_filters, SiteChorus\\Routing\\Links::term_link, SiteChorus\\Content\\EditionTerms->edition_of, wp_get_object_terms" ),
			array( 'SELECT 2', 0.1, "require('index.php'), wp_nav_menu, apply_filters('term_link'), WP_Hook->apply_filters, SiteChorus\\Routing\\Links::term_link, SiteChorus\\Content\\EditionTerms->edition_of, wp_get_object_terms, _prime_term_caches" ),
			array( 'SELECT 3', 0.1, "require('index.php'), do_action('init'), WP_Hook->do_action, WP_Hook->apply_filters, SiteChorus\\Switcher\\Assets::register, wp_register_script, get_option" ),
			array( 'SELECT 4', 0.1, "require('index.php'), WP_Query->get_posts" ),
		);

		$this->assertSame(
			array(
				array(
					'hook'  => 'term_link',
					'entry' => 'SiteChorus\\Routing\\Links::term_link',
					'inner' => 'SiteChorus\\Content\\EditionTerms->edition_of',
					'count' => 2,
				),
				array(
					'hook'  => 'init',
					'entry' => 'SiteChorus\\Switcher\\Assets::register',
					'inner' => 'SiteChorus\\Switcher\\Assets::register',
					'count' => 1,
				),
			),
			sitechorus_bench_sources( $queries )
		);
	}

	public function test_the_document_shows_every_plugin_against_plain_wordpress(): void {
		$document = $this->document( self::synthetic_run( 6 ) );

		$this->assertStringNotContainsString( '{{', $document, 'Every placeholder of the template is filled.' );
		$this->assertStringNotContainsString( '—', $document, 'No em dashes (style.md).' );
		$this->assertDoesNotMatchRegularExpression( '/\S - /', $document, 'No " - " separators (style.md); list items may start with one.' );
		$this->assertStringContainsString( 'under SiteChorus, Polylang and TranslatePress', $document );
		$this->assertStringContainsString( 'WPML was not measured', $document );

		// One table per page, plain WordPress first.
		$front = self::section( $document, '### Front page' );
		$rows  = array_values( array_filter( explode( "\n", $front ), static fn ( string $line ): bool => str_starts_with( $line, '| ' ) && ! str_starts_with( $line, '| Plugin' ) && ! str_starts_with( $line, '| ---' ) ) );
		$this->assertStringStartsWith( '| Plain WordPress | English | 28 / 26 |', $rows[0] );
		$this->assertStringContainsString( '| SiteChorus | English | 34 / 32 | +6 / +6 |', $front );
		$this->assertStringContainsString( '+10.0 ms', $front, 'A difference outside the measured ranges is shown.' );
		$this->assertMatchesRegularExpression( '/\| Polylang \| English \|[^\n]*about the same \|/', $front, 'A difference within the measured ranges is about the same.' );

		$sitemap = self::section( $document, '### Posts sitemap' );
		$this->assertStringContainsString( '| TranslatePress | German | no German sitemap |', $sitemap );
		$this->assertStringContainsString( 'TranslatePress lists no German address in the sitemaps', $document );
		$this->assertStringContainsString( 'German with SiteChorus and Polylang; English with TranslatePress', $document );
		$this->assertStringContainsString( "- TranslatePress registered 10 texts on the German pages. 9 got their German text from the site's content; 1 text from WordPress or the theme (a date or the like) keeps its English text, stored as the reviewed translation, as it stays English in the other labs. So no measured German page has a text TranslatePress still has to translate, as on a finished site.\n", $document );

		// What each plugin tried to send.
		$this->assertStringContainsString( '- **SiteChorus**: nothing, in', $document );
		$this->assertStringContainsString( '`POST https://api.example.invalid/` 6 times, on Admin post list', $document );

		// Versions and machine.
		$this->assertStringContainsString( '- SiteChorus 1.0.0, commit 0123456', $document );
		$this->assertStringContainsString( '- WordPress 7.1.4, theme Twenty Twenty-One 2.9', $document );
		$this->assertStringContainsString( 'Database: MySQL 8.0.46', $document );
	}

	public function test_the_document_says_why_sitechorus_needs_more_than_its_budget(): void {
		$document = $this->document( self::synthetic_run( 6 ) );

		$this->assertStringContainsString( 'That is more than its budget of 4 extra queries per front-end page', $document );
		$this->assertStringContainsString( '### Why SiteChorus needs more than 4 extra queries', $document );
		$this->assertStringContainsString( '| Front page | English | 6 / 6 | 6 / 6 | 0 / 0 |', $document );
		$this->assertStringContainsString( 'the language of one category or tag a link leads to, looked up on its own (`term_link` hook, `SiteChorus\\Routing\\Links::term_link` to `SiteChorus\\Content\\EditionTerms->edition_of`): front page 6', $document );
	}

	public function test_the_note_says_how_early_asset_registration_changes_wordpress_own_queries(): void {
		$run    = self::synthetic_run( 6 );
		$assets = array(
			'hook'  => 'init',
			'entry' => 'SiteChorus\\Switcher\\Assets::register',
			'inner' => 'SiteChorus\\Switcher\\Assets::register',
			'count' => 1,
		);

		$this->assertStringNotContainsString( 'wp_core_block_css_files', $this->document( $run ), 'Without the early registration among the sources, no such paragraph.' );

		$run['explain']['sitechorus']['front']['en']['cold']['sources'][] = $assets;
		$document = $this->document( $run );

		$this->assertStringContainsString( "WordPress's script settings, read because SiteChorus registers its switcher's files on every request (`init` hook, `SiteChorus\\Switcher\\Assets::register`)", $document );
		$this->assertStringContainsString( "Where WordPress's own queries change: SiteChorus registers its switcher's script and style on `init` (priority 5)", $document );
		$this->assertStringContainsString( '(the `wp_core_block_css_files` transient), finds it deleted and writes it again: 2 queries.', $document );

		$run['labs']['plain']['facts']['wordpress'] = '7.2.0';
		$this->assertStringNotContainsString( 'wp_core_block_css_files', $this->document( $run ), 'Checked on WordPress 7.1 only.' );
	}

	public function test_the_document_needs_no_note_within_the_budget(): void {
		$document = $this->document( self::synthetic_run( 3 ) );

		$this->assertStringContainsString( 'That is within its budget of 4 extra queries per front-end page', $document );
		$this->assertStringNotContainsString( '### Why SiteChorus needs more', $document );
	}

	public function test_the_reading_says_where_a_plugin_sends_statements_outside_the_query_count(): void {
		$run = self::synthetic_run( 3 );

		$this->assertStringNotContainsString( 'straight to the database', $this->document( $run ), 'No sentence when every request sends as many as plain WordPress.' );

		// One statement more than plain WordPress on each German page, cold and warm.
		foreach ( $run['results']['translatepress'] as $index => $request ) {
			if ( 'de' !== $request['language'] ) {
				continue;
			}

			foreach ( array( 'cold', 'warm' ) as $state ) {
				foreach ( array_keys( $request[ $state ] ) as $sample ) {
					++$run['results']['translatepress'][ $index ][ $state ][ $sample ]['statements'];
				}
			}
		}

		$document = $this->document( $run );

		$this->assertStringContainsString( " It also sent 1 statement per request straight to the database on its 3 German pages, cold and warm, outside `\$wpdb`'s count, which the query columns leave out. On its other pages it sent no more such statements than plain WordPress.\n", $document );
		$this->assertStringNotContainsString( 'per request straight to the database, outside', $document, 'The sentence says where.' );

		// Two more, on the cold admin post list only.
		$run = self::synthetic_run( 3 );

		foreach ( $run['results']['translatepress'] as $index => $request ) {
			if ( 'admin' !== $request['page'] ) {
				continue;
			}

			foreach ( array_keys( $request['cold'] ) as $sample ) {
				$run['results']['translatepress'][ $index ]['cold'][ $sample ]['statements'] += 2;
			}
		}

		$this->assertStringContainsString( " It also sent 2 statements per request straight to the database on the admin post list, cold only, outside `\$wpdb`'s count, which the query columns leave out. In its other requests it sent no more such statements than plain WordPress.\n", $this->document( $run ) );
	}

	public function test_the_sitemap_note_gives_the_size_of_each_sitemap_and_its_hreflang_links(): void {
		$run = self::synthetic_run( 3 );

		$this->assertStringContainsString( "  - Size of the posts sitemaps in bytes, English / German: plain WordPress 1,000; SiteChorus 4,000 / 4,000, with 300 / 300 hreflang links; Polylang 1,000 / 1,000; TranslatePress 1,000. The other sitemaps carry no hreflang links.\n", $this->document( $run ) );

		unset( $run['labs']['polylang']['observed']['sitemap_hreflang'] );
		$this->assertStringNotContainsString( 'Size of the posts sitemaps', $this->document( $run ), 'Raw results without the counts get no size line.' );
	}

	public function test_the_document_counts_one_round_and_drops_the_lines_of_a_plugin_not_measured(): void {
		$run = self::synthetic_run( 3 );
		unset( $run['results']['translatepress'], $run['labs']['translatepress'] );
		$document = $this->document( $run );

		$this->assertStringContainsString( '1 round through the labs; per round, page and language 3 cold samples, 2 warm-up requests and 3 warm samples, so 3 cold and 3 warm samples in all.', $document );
		$this->assertStringNotContainsString( '| TranslatePress |', $document, 'No row for a plugin that was not measured.' );
		$this->assertStringContainsString( "German with SiteChorus and Polylang. The check after seeding looks for the German texts in the page body, which a visitor reads.\n- No lab has WordPress's German language files", $document, 'No empty line is left where the TranslatePress lines would be.' );
	}

	public function test_lab_refuses_to_leave_sitechorus_inactive_for_a_seed_that_needs_it(): void {
		list( $status, $output ) = self::shell( 'tools/lab.sh', array( 'create', 'option-check-only', '--without-sitechorus', '--seed', 'bilingual' ) );

		$this->assertSame( 1, $status );
		$this->assertStringContainsString( '--without-sitechorus works with the plain and polylang seeds and --no-seed only.', $output );
		$this->assertDirectoryDoesNotExist( dirname( __DIR__, 3 ) . '/.lab/sites/option-check-only' );

		list( $status, $output ) = self::shell( 'tools/lab.sh', array( 'create', 'option-check-only', '--without-sitechorus', '--no-seed', '--fake-deepl' ) );

		$this->assertSame( 1, $status );
		$this->assertStringContainsString( 'need SiteChorus active', $output );
	}

	public function test_the_benchmark_refuses_wrong_options_before_it_creates_a_lab(): void {
		list( $status, $output ) = self::shell( 'tools/bench-compare.sh', array( '--rounds=0' ) );
		$this->assertSame( 1, $status );
		$this->assertStringContainsString( '--rounds takes a whole number of at least 1.', $output );

		list( $status, $output ) = self::shell( 'tools/bench-compare.sh', array( '--samples=5' ) );
		$this->assertSame( 1, $status );
		$this->assertStringContainsString( '--samples takes two whole numbers', $output );

		list( $status, $output ) = self::shell( 'tools/bench-compare.sh', array( '--only=weglot' ) );
		$this->assertSame( 1, $status );
		$this->assertStringContainsString( "Unknown plugin 'weglot'.", $output );

		list( $status, $output ) = self::shell( 'tools/lab.sh', array( 'create', '--help' ) );
		$this->assertSame( 1, $status );
		$this->assertStringContainsString( '[--without-sitechorus]', $output, 'The usage lines list the option.' );
	}

	/**
	 * Write a run's raw results, run report.php on them and return the
	 * document it wrote.
	 *
	 * @param array<string,mixed> $run Raw results.
	 * @return string
	 */
	private function document( array $run ): string {
		$results  = tempnam( sys_get_temp_dir(), 'sitechorus-bench-' );
		$document = tempnam( sys_get_temp_dir(), 'sitechorus-bench-' );

		$this->files[] = $results;
		$this->files[] = $document;
		file_put_contents( $results, (string) json_encode( $run ) );

		$output = array();
		$status = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__, 3 ) . '/tools/bench-compare/report.php' ) . ' ' . escapeshellarg( $results ) . ' --wpml-skipped=1 --write=' . escapeshellarg( $document ) . ' 2>&1', $output, $status );

		$this->assertSame( 0, $status, implode( "\n", $output ) );

		return (string) file_get_contents( $document );
	}

	/**
	 * Run one of the repository's shell scripts and return its exit status
	 * and output.
	 *
	 * @param string   $script    Script, relative to the repository.
	 * @param string[] $arguments Arguments.
	 * @return array{0:int,1:string}
	 */
	private static function shell( string $script, array $arguments ): array {
		$root   = dirname( __DIR__, 3 );
		$output = array();
		$status = 1;

		exec( 'bash ' . escapeshellarg( $root . '/' . $script ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $arguments ) ) . ' 2>&1', $output, $status );

		return array( $status, implode( "\n", $output ) );
	}

	/**
	 * The part of a document from a heading to the next heading.
	 *
	 * @param string $document Document.
	 * @param string $heading  Heading line.
	 * @return string
	 */
	private static function section( string $document, string $heading ): string {
		$start = (int) strpos( $document, $heading );
		$next  = strpos( $document, "\n#", $start + strlen( $heading ) );

		return false === $next ? substr( $document, $start ) : substr( $document, $start, $next - $start );
	}

	/**
	 * A run's raw results: plain WordPress, SiteChorus (with the given extra
	 * queries on every front-end page, and larger sitemaps with hreflang
	 * links), Polylang (as fast as plain WordPress) and TranslatePress
	 * (without a German sitemap, and sending a request from the admin post
	 * list). Every request sends as many statements outside `$wpdb`'s count
	 * as plain WordPress.
	 *
	 * @param int $extra SiteChorus's extra queries.
	 * @return array<string,mixed>
	 */
	private static function synthetic_run( int $extra ): array {
		$pages   = array(
			'front'    => array( 28, 26 ),
			'article'  => array( 37, 35 ),
			'category' => array( 38, 36 ),
			'sitemap'  => array( 10, 10 ),
			'admin'    => array( 40, 40 ),
		);
		$plugins = array(
			'plain'          => array( 0, array( 20.0, 21.0, 22.0 ), array( 'en' ) ),
			'sitechorus'     => array( $extra, array( 30.0, 31.0, 32.0 ), array( 'en', 'de' ) ),
			'polylang'       => array( 8, array( 20.5, 21.0, 21.5 ), array( 'en', 'de' ) ),
			'translatepress' => array( 12, array( 40.0, 45.0, 50.0 ), array( 'en', 'de' ) ),
		);
		$folders = array(
			'sitechorus'     => 'sitechorus',
			'polylang'       => 'polylang',
			'translatepress' => 'translatepress-multilingual',
		);
		$run     = array(
			'started'    => '2026-12-16T09:00:00+00:00',
			'finished'   => '2026-12-16T09:20:00+00:00',
			'load'       => array(
				'before' => array( 0.5, 0.5, 0.5 ),
				'after'  => array( 0.7, 0.6, 0.5 ),
			),
			'machine'    => array(
				'processor' => 'Test processor',
				'cores'     => 4,
				'threads'   => 8,
				'memory_gb' => 16.0,
				'os'        => 'Test system, kernel 1.0',
				'php_cli'   => '8.3.6',
				'database'  => array(
					'version' => '8.0.46',
					'comment' => 'MySQL Community Server - GPL',
				),
			),
			'settings'   => array(
				'rounds'  => 1,
				'cold'    => 3,
				'warm'    => 3,
				'warm_up' => 2,
				'workers' => 4,
			),
			'sitechorus' => array(
				'commit'  => '0123456789abcdef0123456789abcdef01234567',
				'changed' => false,
			),
			'results'    => array(),
			'labs'       => array(),
			'explain'    => array(),
		);

		foreach ( $plugins as $plugin => list( $more, $times, $languages ) ) {
			foreach ( $pages as $page => list( $cold, $warm ) ) {
				foreach ( 'admin' === $page ? array( 'en' ) : $languages as $language ) {
					if ( 'translatepress' === $plugin && 'sitemap' === $page && 'de' === $language ) {
						continue;
					}

					$frontend = 'admin' !== $page;
					$queries  = static fn ( int $base ): int => $base + ( $frontend || 'sitechorus' !== $plugin ? $more : 2 );
					$http     = 'translatepress' === $plugin && 'admin' === $page ? array(
						array(
							'method' => 'POST',
							'url'    => 'https://api.example.invalid/',
						),
					) : array();

					$bytes = 'sitechorus' === $plugin && 'sitemap' === $page ? 4000 : 1000;

					$run['results'][ $plugin ][] = array(
						'page'     => $page,
						'language' => $language,
						'path'     => ( 'de' === $language ? '/de' : '' ) . '/' . $page . '/',
						'admin'    => ! $frontend,
						'cold'     => self::samples( $queries( $cold ), $times, $http, $bytes ),
						'warm'     => self::samples( $queries( $warm ), $times, $http, $bytes ),
					);

					if ( 'sitechorus' === $plugin && $frontend ) {
						$run['explain']['sitechorus'][ $page ][ $language ] = array(
							'cold' => self::explained( $queries( $cold ), $more ),
							'warm' => self::explained( $queries( $warm ), $more ),
						);
					}

					if ( 'plain' === $plugin && $frontend ) {
						$run['explain']['plain'][ $page ][ $language ] = array(
							'cold' => self::explained( $cold, 0 ),
							'warm' => self::explained( $warm, 0 ),
						);
					}
				}//end foreach
			}//end foreach

			$active = array();

			if ( isset( $folders[ $plugin ] ) ) {
				$active[ $folders[ $plugin ] ] = array(
					'name'    => $plugin,
					'version' => 'sitechorus' === $plugin ? '1.0.0' : '3.0.0',
				);
			}

			$run['labs'][ $plugin ] = array(
				'lab'       => 'bench-' . $plugin,
				'addresses' => array_fill_keys( $languages, array() ),
				'size'      => SiteChorusBenchContent::size(),
				'facts'     => array(
					'wordpress'      => '7.1.4',
					'theme'          => array(
						'name'    => 'Twenty Twenty-One',
						'version' => '2.9',
					),
					'active_plugins' => $active,
				),
				'observed'  => ( 'plain' === $plugin ? array() : array( 'german_document_title' => 'translatepress' !== $plugin ) ) + array(
					'sitemap_hreflang' => array_fill_keys( 'translatepress' === $plugin ? array( 'en' ) : $languages, 'sitechorus' === $plugin ? 300 : 0 ),
				),
				'extra'     => 'translatepress' === $plugin ? array(
					'registered' => 10,
					'translated' => 9,
					'kept'       => array( 'March 2026' ),
				) : array(),
			);
		}//end foreach

		return $run;
	}

	/**
	 * Samples of one request: the same queries every time, the given server
	 * times.
	 *
	 * @param int                                          $queries Queries.
	 * @param float[]                                      $times   Server times.
	 * @param array<int,array{method:string,url:string}> $http    Outgoing requests of each sample.
	 * @param int                                          $bytes   Size of the answer.
	 * @return list<array<string,mixed>>
	 */
	private static function samples( int $queries, array $times, array $http, int $bytes ): array {
		return array_map(
			static fn ( float $time ): array => array(
				'round'      => 1,
				'queries'    => $queries,
				'statements' => $queries + 2,
				'server_ms'  => $time,
				'ttfb_ms'    => $time + 0.5,
				'bytes'      => $bytes,
				'http'       => $http,
				'opcache'    => true,
				'php'        => '8.3.6',
			),
			$times
		);
	}

	/**
	 * One request of the explaining pass: its queries and SiteChorus's own.
	 *
	 * @param int $queries Queries.
	 * @param int $own     SiteChorus's own queries.
	 * @return array{queries:int,sources:list<array<string,mixed>>}
	 */
	private static function explained( int $queries, int $own ): array {
		return array(
			'queries' => $queries,
			'sources' => 0 === $own ? array() : array(
				array(
					'hook'  => 'term_link',
					'entry' => 'SiteChorus\\Routing\\Links::term_link',
					'inner' => 'SiteChorus\\Content\\EditionTerms->edition_of',
					'count' => $own,
				),
			),
		);
	}
}
