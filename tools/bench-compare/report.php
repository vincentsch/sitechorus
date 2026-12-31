<?php
/**
 * The comparison benchmark's report, from the raw results `measure.php run`
 * wrote.
 *
 * Tools/bench-compare.sh calls it as:
 *
 *   php report.php <results.json> [--wpml-skipped=1] [--write=<file>]
 *
 * Prints the tables to standard output. With --write it also writes the
 * whole document from template.md: the method, the machine and every
 * version, the site's size, one table per page (queries and server time,
 * cold and warm, English and German, plain WordPress first), the time to
 * first byte, what the plugins tried to send, which sitemaps list German
 * pages, and how to run it again.
 *
 * Numbers are medians with the lowest and highest sample. "Extra" compares
 * with plain WordPress on the same page in English, the page a site without
 * a multilingual plugin serves. A time difference is "about the same" when
 * each median lies within the other's range.
 *
 * @package SiteChorus\Tools
 */

// The plugins, the raw results and the site's content, as measure.php reads them.
require_once __DIR__ . '/plugins.php';
require_once __DIR__ . '/lab.php';
require_once __DIR__ . '/stats.php';
require_once __DIR__ . '/content.php';

/**
 * The report of one run.
 */
final class SiteChorusBenchReport {

	/**
	 * Measured page => its name in the report, in the report's order.
	 */
	public const PAGES = array(
		'front'    => 'Front page',
		'article'  => 'Article',
		'category' => 'Category archive',
		'sitemap'  => 'Posts sitemap',
		'admin'    => 'Admin post list',
	);

	/**
	 * Pages a visitor sees, which the query budget covers.
	 */
	public const FRONT_END = array( 'front', 'article', 'category', 'sitemap' );

	/**
	 * Language code => its name in the report.
	 */
	public const LANGUAGES = array(
		'en' => 'English',
		'de' => 'German',
	);

	/**
	 * SiteChorus's budget of extra queries per front-end page when every
	 * request starts with an empty object cache (architecture.md).
	 */
	public const QUERY_BUDGET = 4;

	/**
	 * Why WordPress's own queries change with SiteChorus active, as
	 * checked query by query on WordPress 7.1 (front page, article,
	 * category archive and posts sitemap, both languages, cold and warm).
	 */
	public const EARLY_ASSETS = "Where WordPress's own queries change: SiteChorus registers its switcher's script and style on `init` (priority 5), so WordPress sets up its script and style lists before it registers its core block styles (`init`, priority 9). With a classic theme such as Twenty Twenty-One, WordPress registers those styles there only when its style list is already set up, so with SiteChorus it does, on the sitemap too. On a cold request that reads the cached list of the core block style files (the `wp_core_block_css_files` transient), finds it deleted and writes it again: 2 queries. And the script setting `can_compress_scripts`, which WordPress reads itself later on a page that prints scripts, is read by SiteChorus's code first, so WordPress's own code runs 1 query fewer there; the sitemap prints no scripts, so WordPress does not read it there.";

	/**
	 * The raw results.
	 *
	 * @var array<string,mixed>
	 */
	private array $data;

	/**
	 * Plugin keys of the run, in the report's order, plain WordPress first.
	 *
	 * @var list<string>
	 */
	private array $plugins;

	/**
	 * Whether WPML was asked for and skipped for want of a local copy.
	 *
	 * @var bool
	 */
	private bool $wpml_skipped;

	/**
	 * Measured requests by plugin, page and language.
	 *
	 * @var array<string,array<string,array<string,array<string,mixed>>>>
	 */
	private array $requests = array();

	/**
	 * Read a run.
	 *
	 * @param array<string,mixed> $data         Raw results.
	 * @param bool                $wpml_skipped Whether WPML was skipped.
	 */
	public function __construct( array $data, bool $wpml_skipped ) {
		$this->data         = $data;
		$this->wpml_skipped = $wpml_skipped;
		$this->plugins      = array_values( array_intersect( array_keys( SiteChorusBenchPlugins::NAMES ), array_keys( $data['results'] ) ) );

		foreach ( $data['results'] as $plugin => $requests ) {
			foreach ( $requests as $request ) {
				$this->requests[ $plugin ][ $request['page'] ][ $request['language'] ] = $request;
			}
		}
	}

	/**
	 * Median and range of one number over a request's cold or warm samples.
	 *
	 * @param string $plugin   Plugin key.
	 * @param string $page     Page key.
	 * @param string $language Language code.
	 * @param string $state    `cold` or `warm`.
	 * @param string $field    `queries`, `server_ms` or `ttfb_ms`.
	 * @return array{median:float,min:float,max:float,n:int}|null
	 */
	public function stat( string $plugin, string $page, string $language, string $state, string $field ): ?array {
		if ( ! isset( $this->requests[ $plugin ][ $page ][ $language ] ) ) {
			return null;
		}

		return SiteChorusBenchStats::summary( array_column( $this->requests[ $plugin ][ $page ][ $language ][ $state ], $field ) );
	}

	/**
	 * Statements a request sent to the database beyond `$wpdb`'s count and
	 * beyond what plain WordPress sends that way on the same page (the
	 * connection's own setup).
	 *
	 * @param string $plugin   Plugin key.
	 * @param string $page     Page key.
	 * @param string $language Language code.
	 * @param string $state    `cold` or `warm`.
	 * @return float|null Median, or null when not measured.
	 */
	public function uncounted( string $plugin, string $page, string $language, string $state ): ?float {
		$own   = $this->outside( $plugin, $page, $language, $state );
		$plain = $this->outside( 'plain', $page, 'en', $state );

		return null === $own || null === $plain ? null : $own - $plain;
	}

	/**
	 * Median of the statements outside `$wpdb`'s count of a request.
	 *
	 * @param string $plugin   Plugin key.
	 * @param string $page     Page key.
	 * @param string $language Language code.
	 * @param string $state    `cold` or `warm`.
	 * @return float|null
	 */
	private function outside( string $plugin, string $page, string $language, string $state ): ?float {
		if ( ! isset( $this->requests[ $plugin ][ $page ][ $language ] ) ) {
			return null;
		}

		$values = array();

		foreach ( $this->requests[ $plugin ][ $page ][ $language ][ $state ] as $sample ) {
			if ( ! is_int( $sample['statements'] ) ) {
				return null;
			}

			$values[] = $sample['statements'] - $sample['queries'];
		}

		return SiteChorusBenchStats::summary( $values )['median'];
	}

	/**
	 * Whether two measurements are about the same: each median lies within
	 * the other's range.
	 *
	 * @param array{median:float,min:float,max:float,n:int} $one   One.
	 * @param array{median:float,min:float,max:float,n:int} $other The other.
	 * @return bool
	 */
	public static function about_the_same( array $one, array $other ): bool {
		return $one['median'] >= $other['min'] && $one['median'] <= $other['max'] && $other['median'] >= $one['min'] && $other['median'] <= $one['max'];
	}

	/**
	 * A count: whole numbers without decimals.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	public static function count( float $value ): string {
		return floor( $value ) === $value ? (string) (int) $value : number_format( $value, 1, '.', '' );
	}

	/**
	 * Milliseconds with one decimal.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	public static function ms( float $value ): string {
		return number_format( $value, 1, '.', '' );
	}

	/**
	 * A difference with its sign.
	 *
	 * @param float  $value Difference.
	 * @param string $unit  Unit after the number, if any.
	 * @return string
	 */
	public static function difference( float $value, string $unit = '' ): string {
		$text = floor( $value ) === $value ? (string) abs( (int) $value ) : number_format( abs( $value ), 1, '.', '' );

		return ( $value < 0 ? '-' : '+' ) . $text . $unit;
	}

	/**
	 * A time difference with its sign and one decimal.
	 *
	 * @param float $value Difference in milliseconds.
	 * @return string
	 */
	public static function milliseconds( float $value ): string {
		return ( $value < 0 ? '-' : '+' ) . number_format( abs( $value ), 1, '.', '' ) . ' ms';
	}

	/**
	 * Queries as shown in a table: the median, and the range when it varies.
	 *
	 * @param array{median:float,min:float,max:float,n:int} $stat Queries.
	 * @return string
	 */
	public static function queries( array $stat ): string {
		$text = self::count( $stat['median'] );

		return $stat['min'] === $stat['max'] ? $text : $text . ' (' . self::count( $stat['min'] ) . ' to ' . self::count( $stat['max'] ) . ')';
	}

	/**
	 * A time as shown in a table: the median, with the range.
	 *
	 * @param array{median:float,min:float,max:float,n:int} $stat Time.
	 * @return string
	 */
	public static function time( array $stat ): string {
		return self::ms( $stat['median'] ) . ' (' . self::ms( $stat['min'] ) . ' to ' . self::ms( $stat['max'] ) . ')';
	}

	/**
	 * The rows of one plugin on one page: its languages, English first.
	 *
	 * @param string $plugin Plugin key.
	 * @param string $page   Page key.
	 * @return list<string> Language codes.
	 */
	private function languages( string $plugin, string $page ): array {
		if ( 'admin' === $page || 'plain' === $plugin ) {
			return array( 'en' );
		}

		return array_keys( $this->data['labs'][ $plugin ]['addresses'] );
	}

	/**
	 * One table per page.
	 *
	 * @return string Markdown.
	 */
	public function tables(): string {
		$out = '';

		foreach ( self::PAGES as $page => $title ) {
			$out .= '### ' . $title . "\n\n";
			$out .= "| Plugin | Language | Queries, cold / warm | Extra queries, cold / warm | Server time cold, ms | Server time warm, ms | Extra time, cold / warm |\n";
			$out .= "| --- | --- | --- | --- | --- | --- | --- |\n";

			foreach ( $this->plugins as $plugin ) {
				foreach ( $this->languages( $plugin, $page ) as $language ) {
					$out .= '| ' . SiteChorusBenchPlugins::NAMES[ $plugin ] . ' | ' . self::LANGUAGES[ $language ] . ' | ' . $this->row( $plugin, $page, $language ) . " |\n";
				}
			}

			$out .= "\n";
		}

		return $out;
	}

	/**
	 * The cells of one row after the plugin and the language.
	 *
	 * @param string $plugin   Plugin key.
	 * @param string $page     Page key.
	 * @param string $language Language code.
	 * @return string
	 */
	private function row( string $plugin, string $page, string $language ): string {
		$cells = array();

		if ( null === $this->stat( $plugin, $page, $language, 'warm', 'queries' ) ) {
			return 'sitemap' === $page ? 'no German sitemap |  |  |  | ' : 'not measured |  |  |  | ';
		}

		$queries = array();
		$extra   = array();
		$times   = array();
		$slower  = array();

		foreach ( array( 'cold', 'warm' ) as $state ) {
			$own       = $this->stat( $plugin, $page, $language, $state, 'queries' );
			$time      = $this->stat( $plugin, $page, $language, $state, 'server_ms' );
			$queries[] = self::queries( $own );
			$times[]   = self::time( $time );

			if ( 'plain' !== $plugin ) {
				$plain    = $this->stat( 'plain', $page, 'en', $state, 'queries' );
				$extra[]  = self::difference( $own['median'] - $plain['median'] );
				$base     = $this->stat( 'plain', $page, 'en', $state, 'server_ms' );
				$slower[] = self::about_the_same( $time, $base ) ? 'about the same' : self::milliseconds( $time['median'] - $base['median'] );
			}
		}

		$cells[] = implode( ' / ', $queries );
		$cells[] = implode( ' / ', $extra );
		$cells[] = $times[0];
		$cells[] = $times[1];
		$cells[] = implode( ' / ', $slower );

		return implode( ' | ', $cells );
	}

	/**
	 * The time to first byte, cold and warm medians.
	 *
	 * @return string Markdown.
	 */
	public function ttfb(): string {
		$out  = '| Plugin | Language | ' . implode( ' | ', self::PAGES ) . " |\n";
		$out .= '| --- | --- |' . str_repeat( ' --- |', count( self::PAGES ) ) . "\n";

		foreach ( $this->plugins as $plugin ) {
			foreach ( $this->languages( $plugin, 'front' ) as $language ) {
				$cells = array();

				foreach ( array_keys( self::PAGES ) as $page ) {
					$cold    = $this->stat( $plugin, $page, $language, 'cold', 'ttfb_ms' );
					$warm    = $this->stat( $plugin, $page, $language, 'warm', 'ttfb_ms' );
					$cells[] = null === $warm ? '' : self::ms( $cold['median'] ) . ' / ' . self::ms( $warm['median'] );
				}

				$out .= '| ' . SiteChorusBenchPlugins::NAMES[ $plugin ] . ' | ' . self::LANGUAGES[ $language ] . ' | ' . implode( ' | ', $cells ) . " |\n";
			}
		}

		return $out;
	}

	/**
	 * Per plugin, the extra queries and time over plain WordPress on the
	 * front-end pages and the admin post list, and SiteChorus's budget.
	 *
	 * @return string Markdown.
	 */
	public function reading(): string {
		$out = '';

		foreach ( $this->plugins as $plugin ) {
			if ( 'plain' === $plugin ) {
				continue;
			}

			$front = array();
			$pages = 0;
			$same  = 0;
			$times = array();

			foreach ( self::FRONT_END as $page ) {
				foreach ( $this->languages( $plugin, $page ) as $language ) {
					if ( null === $this->stat( $plugin, $page, $language, 'warm', 'queries' ) ) {
						continue;
					}

					++$pages;

					foreach ( array( 'cold', 'warm' ) as $state ) {
						$front[] = $this->stat( $plugin, $page, $language, $state, 'queries' )['median'] - $this->stat( 'plain', $page, 'en', $state, 'queries' )['median'];
					}

					$time = $this->stat( $plugin, $page, $language, 'warm', 'server_ms' );
					$base = $this->stat( 'plain', $page, 'en', 'warm', 'server_ms' );

					if ( self::about_the_same( $time, $base ) ) {
						++$same;
					} else {
						$times[] = $time['median'] - $base['median'];
					}
				}//end foreach
			}//end foreach

			$name  = SiteChorusBenchPlugins::NAMES[ $plugin ];
			$admin = array();

			foreach ( array( 'cold', 'warm' ) as $state ) {
				$admin[] = self::difference( $this->stat( $plugin, 'admin', 'en', $state, 'queries' )['median'] - $this->stat( 'plain', 'admin', 'en', $state, 'queries' )['median'] );
			}

			$line = sprintf(
				'- **%s**: %s queries over plain WordPress on the %d front-end pages measured, cold and warm, and %s on the admin post list (cold / warm).',
				$name,
				self::span( $front ),
				$pages,
				implode( ' / ', $admin )
			);

			if ( 0 === count( $times ) ) {
				$line .= ' Warm server time: about the same as plain WordPress on every front-end page.';
			} else {
				$line .= sprintf(
					' Warm server time: %s %s.',
					min( $times ) === max( $times ) ? self::milliseconds( $times[0] ) : self::milliseconds( min( $times ) ) . ' to ' . self::milliseconds( max( $times ) ),
					$same > 0 ? sprintf( 'on %d of them, about the same as plain WordPress on the other %d', count( $times ), $same ) : 'on each of them'
				);
			}

			$line .= $this->uncounted_statements( $plugin );

			if ( 'sitechorus' === $plugin ) {
				$most  = max( $front );
				$line .= $most <= self::QUERY_BUDGET
					? sprintf( ' That is within its budget of %d extra queries per front-end page when every request starts with an empty object cache.', self::QUERY_BUDGET )
					: sprintf( ' That is more than its budget of %d extra queries per front-end page when every request starts with an empty object cache; the note after the tables shows why.', self::QUERY_BUDGET );
			}

			$out .= $line . "\n";
		}//end foreach

		return $out;
	}

	/**
	 * Where a plugin sent statements straight to the database, outside
	 * `$wpdb`'s count and beyond what plain WordPress sends that way on the
	 * same page, as a sentence of the reading: on every page measured, on
	 * its German pages or on the pages named, cold, warm or both. Empty when
	 * it sent no more than plain WordPress anywhere.
	 *
	 * @param string $plugin Plugin key.
	 * @return string
	 */
	public function uncounted_statements( string $plugin ): string {
		$measured = array();
		$found    = array();
		$extra    = array();

		foreach ( array_keys( self::PAGES ) as $page ) {
			foreach ( $this->languages( $plugin, $page ) as $language ) {
				if ( null === $this->stat( $plugin, $page, $language, 'warm', 'queries' ) ) {
					continue;
				}

				$measured[ $page . ':' . $language ] = $language;

				foreach ( array( 'cold', 'warm' ) as $state ) {
					$more = $this->uncounted( $plugin, $page, $language, $state );

					if ( null !== $more && $more > 0 ) {
						$found[ $page . ':' . $language ][] = $state;
						$extra[]                            = $more;
					}
				}
			}
		}//end foreach

		if ( array() === $found ) {
			return '';
		}

		$both   = static fn ( array $states ): bool => 2 === count( $states );
		$alike  = 1 === count( array_unique( array_map( static fn ( array $states ): string => implode( ' ', $states ), $found ) ) );
		$german = array_keys( array_filter( $measured, static fn ( string $language ): bool => 'de' === $language ) );

		if ( $alike && count( $found ) === count( $measured ) ) {
			$where = 'on every page measured';
		} elseif ( $alike && array_keys( $found ) === $german ) {
			$where = 1 === count( $german ) ? 'on its German page' : sprintf( 'on its %d German pages', count( $german ) );
		} else {
			$names = array();

			foreach ( $found as $place => $states ) {
				list( $page, $language ) = explode( ':', $place );
				$notes                   = 'admin' === $page ? array() : array( self::LANGUAGES[ $language ] );

				if ( ! $alike && ! $both( $states ) ) {
					$notes[] = $states[0] . ' only';
				}

				$names[] = 'the ' . strtolower( self::PAGES[ $page ] ) . ( array() === $notes ? '' : ' (' . implode( ', ', $notes ) . ')' );
			}

			$where = 'on ' . self::listing( $names );
		}//end if

		if ( $alike ) {
			$states = reset( $found );
			$where .= ', ' . ( $both( $states ) ? 'cold and warm' : $states[0] . ' only' );
		}

		$sentence = sprintf( ' It also sent %s %s per request straight to the database %s, outside `$wpdb`\'s count, which the query columns leave out.', self::span( $extra, '', false ), 1.0 === max( $extra ) ? 'statement' : 'statements', $where );

		if ( count( array_filter( $found, $both ) ) === count( $measured ) ) {
			return $sentence;
		}

		return $sentence . ( count( array_filter( $found, $both ) ) === count( $found ) ? ' On its other pages it sent no more such statements than plain WordPress.' : ' In its other requests it sent no more such statements than plain WordPress.' );
	}

	/**
	 * The lowest and highest of some differences, as "+2 to +4" or "+3".
	 *
	 * @param float[] $values Differences.
	 * @param string  $unit   Unit after the numbers.
	 * @param bool    $signed Whether to show the sign.
	 * @return string
	 */
	public static function span( array $values, string $unit = '', bool $signed = true ): string {
		$low  = min( $values );
		$high = max( $values );
		$show = static fn ( float $value ): string => $signed ? self::difference( $value ) : self::count( $value );

		return $low === $high ? $show( $low ) . $unit : $show( $low ) . ' to ' . $show( $high ) . $unit;
	}

	/**
	 * The largest number of extra queries SiteChorus makes on a front-end
	 * page, cold or warm.
	 *
	 * @return float|null Null when SiteChorus was not measured.
	 */
	public function sitechorus_extra_queries(): ?float {
		if ( ! in_array( 'sitechorus', $this->plugins, true ) ) {
			return null;
		}

		$most = null;

		foreach ( self::FRONT_END as $page ) {
			foreach ( $this->languages( 'sitechorus', $page ) as $language ) {
				foreach ( array( 'cold', 'warm' ) as $state ) {
					$own = $this->stat( 'sitechorus', $page, $language, $state, 'queries' );

					if ( null !== $own ) {
						$extra = $own['median'] - $this->stat( 'plain', $page, 'en', $state, 'queries' )['median'];
						$most  = null === $most ? $extra : max( $most, $extra );
					}
				}
			}
		}

		return $most;
	}

	/**
	 * What SiteChorus's own queries look up, by the SiteChorus function a
	 * WordPress hook called and the one that ran the query (or the first
	 * alone), in plain words. Code not listed is shown by its names.
	 */
	public const SOURCES = array(
		'SiteChorus\Routing\FrontPages::filter_show_on_front SiteChorus\Storage\IndexTable->counterparts' => 'which page is the front page in the language shown',
		'SiteChorus\Seo\Alternates::prime SiteChorus\Storage\IndexTable->counterparts' => "the page's language versions, for its hreflang links",
		'SiteChorus\Seo\Integrations\SitemapRenderer->get_sitemap_xml' => "the listed posts' language versions, for the sitemap's hreflang links",
		'SiteChorus\Routing\Links::prime_menu_editions' => 'the languages of the posts and pages the menu links to, in one query',
		'SiteChorus\Routing\Links::term_link SiteChorus\Content\EditionTerms->edition_of' => 'the language of one category or tag a link leads to, looked up on its own',
		'SiteChorus\Routing\Links::term_link SiteChorus\Content\EditionTerms->prime_relationships' => 'the languages of the categories or tags in a list of links, in one query',
		'SiteChorus\Routing\Links::post_link SiteChorus\Content\EditionTerms->edition_of' => 'the language of one post a link leads to, looked up on its own',
		'SiteChorus\Menus\MenuRendering::menu SiteChorus\Menus\MenuLookup->query' => "the menu's version in the language shown, with what its items link to, in one query",
		'SiteChorus\Seo\Integrations\CoreSitemaps::prime_editions' => "the languages of the sitemap's posts, in one query",
		'SiteChorus\Switcher\Assets::register'          => "WordPress's script settings, read because SiteChorus registers its switcher's files on every request",
	);

	/**
	 * Why SiteChorus needs more than its budget of extra queries on some
	 * front-end pages, from the pass that recorded which code ran each query
	 * (`measure.php explain`). Empty when it stays within the budget.
	 *
	 * @return string Markdown.
	 */
	public function budget_note(): string {
		$most = $this->sitechorus_extra_queries();

		if ( null === $most || $most <= self::QUERY_BUDGET ) {
			return '';
		}

		$explain = $this->data['explain'] ?? array();
		$out     = sprintf(
			'### Why SiteChorus needs more than %d extra queries

',
			self::QUERY_BUDGET
		);
		$out    .= sprintf( "SiteChorus's budget is %d extra queries per front-end page when every request starts with an empty object cache, and on some pages above it needs more.", self::QUERY_BUDGET );

		if ( ! isset( $explain['sitechorus'], $explain['plain'] ) ) {
			return $out . " This run did not record which code ran them.\n";
		}

		$out .= " A pass after the measured rounds, with WordPress's query log on, recorded which code ran each query. The last column is the rest of the extra queries: the change in the queries WordPress's own code ran with SiteChorus active. It is negative where SiteChorus's code ran a query that WordPress would otherwise have run itself later in the request.\n\n";
		$out .= "| Page | Language | Extra queries, cold / warm | Run by SiteChorus's code, cold / warm | Change in WordPress's own, cold / warm |\n";
		$out .= "| --- | --- | --- | --- | --- |\n";

		$sources = array();

		foreach ( self::FRONT_END as $page ) {
			foreach ( array_keys( $explain['sitechorus'][ $page ] ?? array() ) as $language ) {
				$cells = array(
					'extra'     => array(),
					'own'       => array(),
					'wordpress' => array(),
				);

				foreach ( array( 'cold', 'warm' ) as $state ) {
					$run   = $explain['sitechorus'][ $page ][ $language ][ $state ];
					$extra = $run['queries'] - $explain['plain'][ $page ]['en'][ $state ]['queries'];
					$own   = array_sum( array_column( $run['sources'], 'count' ) );

					$cells['extra'][]     = self::count( (float) $extra );
					$cells['own'][]       = self::count( (float) $own );
					$cells['wordpress'][] = self::count( (float) ( $extra - $own ) );

					foreach ( $run['sources'] as $source ) {
						$key = $source['hook'] . ' ' . $source['entry'] . ' ' . $source['inner'];

						$sources[ $key ]['source'] = $source;
						$sources[ $key ]['counts'][ $page ][ self::LANGUAGES[ $language ] ][ $state ] = $source['count'];
					}
				}

				$out .= '| ' . self::PAGES[ $page ] . ' | ' . self::LANGUAGES[ $language ] . ' | ' . implode( ' / ', $cells['extra'] ) . ' | ' . implode( ' / ', $cells['own'] ) . ' | ' . implode( ' / ', $cells['wordpress'] ) . " |\n";
			}//end foreach
		}//end foreach

		$out .= "\nSiteChorus's own queries, by what they look up (per page, cold / warm when they differ):\n\n";

		foreach ( $sources as $source ) {
			$out .= '- ' . self::describe( $source['source'] ) . ': ' . self::places( $source['counts'] ) . ".\n";
		}

		$early     = array_filter( $sources, static fn ( array $source ): bool => 'SiteChorus\\Switcher\\Assets::register' === $source['source']['entry'] );
		$wordpress = (string) ( $this->data['labs']['plain']['facts']['wordpress'] ?? '' );

		// Checked on WordPress 7.1 only: another version may set up its styles elsewhere.
		if ( array() !== $early && str_starts_with( $wordpress, '7.1.' ) ) {
			$out .= "\n" . self::EARLY_ASSETS . "\n";
		}

		return $out;
	}

	/**
	 * What one group of SiteChorus's queries looks up, with the code that
	 * ran it.
	 *
	 * @param array{hook:string,entry:string,inner:string,count:int} $source Source.
	 * @return string
	 */
	public static function describe( array $source ): string {
		$code  = ( '' !== $source['hook'] ? '`' . $source['hook'] . '` hook, ' : '' ) . '`' . $source['entry'] . '`' . ( $source['inner'] !== $source['entry'] ? ' to `' . $source['inner'] . '`' : '' );
		$words = self::SOURCES[ $source['entry'] . ' ' . $source['inner'] ] ?? self::SOURCES[ $source['entry'] ] ?? '';

		return '' !== $words ? $words . ' (' . $code . ')' : $code;
	}

	/**
	 * Where a group of queries ran and how often: "front page 3, article 2
	 * (German 3)", with "cold / warm" counts when they differ.
	 *
	 * @param array<string,array<string,array<string,int>>> $counts Page => language name => state => count.
	 * @return string
	 */
	public static function places( array $counts ): string {
		$parts = array();

		foreach ( $counts as $page => $languages ) {
			$texts = array();

			foreach ( $languages as $language => $states ) {
				$cold = $states['cold'] ?? 0;
				$warm = $states['warm'] ?? 0;

				$texts[ $language ] = $cold === $warm ? (string) $warm : $cold . ' / ' . $warm;
			}

			$english = $texts['English'] ?? null;
			$german  = $texts['German'] ?? null;
			$name    = strtolower( self::PAGES[ $page ] );

			if ( null === $english ) {
				$parts[] = $name . ' ' . $german . ' (German only)';
			} elseif ( null === $german || $german === $english ) {
				$parts[] = $name . ' ' . $english;
			} else {
				$parts[] = $name . ' ' . $english . ' (German ' . $german . ')';
			}
		}//end foreach

		return implode( ', ', $parts );
	}

	/**
	 * What each plugin tried to send during the measured requests.
	 *
	 * @return string Markdown.
	 */
	public function outgoing(): string {
		$out = '';

		foreach ( $this->plugins as $plugin ) {
			$sent  = array();
			$total = 0;

			foreach ( $this->requests[ $plugin ] as $page => $languages ) {
				foreach ( $languages as $language => $request ) {
					foreach ( array( 'cold', 'warm' ) as $state ) {
						foreach ( $request[ $state ] as $sample ) {
							++$total;

							foreach ( $sample['http'] as $call ) {
								$key = $call['method'] . ' ' . $call['url'];

								if ( ! isset( $sent[ $key ] ) ) {
									$sent[ $key ] = array(
										'count' => 0,
										'pages' => array(),
									);
								}

								++$sent[ $key ]['count'];
								$sent[ $key ]['pages'][ self::PAGES[ $page ] . ( 'admin' === $page ? '' : ' (' . self::LANGUAGES[ $language ] . ')' ) ] = true;
							}
						}
					}
				}//end foreach
			}//end foreach

			$name = SiteChorusBenchPlugins::NAMES[ $plugin ];

			if ( array() === $sent ) {
				$out .= sprintf( "- **%s**: nothing, in %d measured requests.\n", $name, $total );
				continue;
			}

			$calls = array();

			foreach ( $sent as $key => $call ) {
				$calls[] = sprintf( '`%s` %d times, on %s', $key, $call['count'], self::listing( array_keys( $call['pages'] ) ) );
			}

			$out .= sprintf( "- **%s**, in %d measured requests: %s.\n", $name, $total, implode( '; ', $calls ) );
		}//end foreach

		return $out;
	}

	/**
	 * Words joined with commas and "and".
	 *
	 * @param string[] $words Words.
	 * @return string
	 */
	public static function listing( array $words ): string {
		if ( count( $words ) < 2 ) {
			return implode( '', $words );
		}

		return implode( ', ', array_slice( $words, 0, -1 ) ) . ' and ' . $words[ count( $words ) - 1 ];
	}

	/**
	 * Which sitemaps each plugin lists its posts in.
	 *
	 * @return string Markdown.
	 */
	public function sitemaps(): string {
		$out = '';

		foreach ( $this->plugins as $plugin ) {
			if ( 'plain' === $plugin ) {
				continue;
			}

			$paths = array();

			foreach ( $this->languages( $plugin, 'sitemap' ) as $language ) {
				if ( isset( $this->requests[ $plugin ]['sitemap'][ $language ] ) ) {
					$paths[ $language ] = $this->requests[ $plugin ]['sitemap'][ $language ]['path'];
				}
			}

			$name = SiteChorusBenchPlugins::NAMES[ $plugin ];

			if ( isset( $paths['de'] ) ) {
				$out .= sprintf( "  - %s lists the German posts in a sitemap of their own, `%s`, next to the English `%s`.\n", $name, $paths['de'], $paths['en'] );
			} else {
				$out .= sprintf( "  - %s lists no German address in the sitemaps WordPress serves (`/wp-sitemap.xml`); the English posts are in `%s`. Its German sitemap row shows no number.\n", $name, $paths['en'] );
			}
		}//end foreach

		return $out . $this->sitemap_sizes();
	}

	/**
	 * How large each lab's measured posts sitemaps are and how many hreflang
	 * links they carry, which the check after seeding counted, as a list
	 * item under the sitemaps. Empty for raw results without those counts.
	 *
	 * @return string Markdown.
	 */
	public function sitemap_sizes(): string {
		$parts = array();
		$with  = 0;

		foreach ( $this->plugins as $plugin ) {
			$links = $this->data['labs'][ $plugin ]['observed']['sitemap_hreflang'] ?? null;

			if ( ! is_array( $links ) ) {
				return '';
			}

			$bytes = array();
			$count = array();

			foreach ( $this->languages( $plugin, 'sitemap' ) as $language ) {
				if ( ! isset( $this->requests[ $plugin ]['sitemap'][ $language ] ) ) {
					continue;
				}

				$request = $this->requests[ $plugin ]['sitemap'][ $language ];
				$bytes[] = number_format( SiteChorusBenchStats::summary( array_merge( array_column( $request['cold'], 'bytes' ), array_column( $request['warm'], 'bytes' ) ) )['median'] );
				$count[] = (int) ( $links[ $language ] ?? 0 );
			}

			$part = ( 'plain' === $plugin ? 'plain WordPress' : SiteChorusBenchPlugins::NAMES[ $plugin ] ) . ' ' . implode( ' / ', $bytes );

			if ( array() !== $count && max( $count ) > 0 ) {
				++$with;
				$part .= ', with ' . implode( ' / ', $count ) . ( array( 1 ) === $count ? ' hreflang link' : ' hreflang links' );
			}

			$parts[] = $part;
		}//end foreach

		if ( 0 === $with ) {
			$rest = ' None carries hreflang links.';
		} else {
			$rest = $with < count( $parts ) ? ' The other sitemaps carry no hreflang links.' : '';
		}

		return sprintf( "  - Size of the posts sitemaps in bytes, English / German: %s.%s\n", implode( '; ', $parts ), $rest );
	}

	/**
	 * Which plugins give the German pages a German document title (the
	 * `<title>` in the page head), as the check after seeding saw it.
	 *
	 * @return string Markdown, empty when no lab recorded it.
	 */
	public function titles(): string {
		$german  = array();
		$english = array();

		foreach ( $this->plugins as $plugin ) {
			$observed = $this->data['labs'][ $plugin ]['observed'] ?? array();

			if ( 'plain' === $plugin || ! array_key_exists( 'german_document_title', $observed ) ) {
				continue;
			}

			if ( $observed['german_document_title'] ) {
				$german[] = SiteChorusBenchPlugins::NAMES[ $plugin ];
			} else {
				$english[] = SiteChorusBenchPlugins::NAMES[ $plugin ];
			}
		}

		$parts = array();

		if ( array() !== $german ) {
			$parts[] = 'German with ' . self::listing( $german );
		}

		if ( array() !== $english ) {
			$parts[] = 'English with ' . self::listing( $english );
		}

		return array() === $parts ? '' : '- The document title of a German page (the `<title>` in the page head, which browsers and search results show): ' . implode( '; ', $parts ) . ". The check after seeding looks for the German texts in the page body, which a visitor reads.\n";
	}

	/**
	 * What TranslatePress registered and how its German texts were filled.
	 *
	 * @return string Markdown, empty without TranslatePress.
	 */
	public function translatepress_texts(): string {
		$extra = $this->data['labs']['translatepress']['extra'] ?? array();

		if ( ! isset( $extra['registered'] ) ) {
			return '';
		}

		$kept = count( $extra['kept'] );

		if ( 0 === $kept ) {
			$texts = sprintf( "TranslatePress registered %d texts on the German pages, and each got its German text from the site's content", $extra['registered'] );
		} else {
			$texts = sprintf(
				"TranslatePress registered %d texts on the German pages. %d got their German text from the site's content; %s",
				$extra['registered'],
				$extra['translated'],
				1 === $kept
					? '1 text from WordPress or the theme (a date or the like) keeps its English text, stored as the reviewed translation, as it stays English in the other labs'
					: $kept . ' texts from WordPress and the theme (dates and the like) keep their English text, stored as the reviewed translation, as they stay English in the other labs'
			);
		}

		return '- ' . $texts . ". So no measured German page has a text TranslatePress still has to translate, as on a finished site.\n";
	}

	/**
	 * The machine.
	 *
	 * @return string Markdown.
	 */
	public function machine(): string {
		$machine  = $this->data['machine'];
		$database = $machine['database'];
		$server   = stripos( $database['version'] . ' ' . $database['comment'], 'mariadb' ) !== false ? 'MariaDB' : 'MySQL';
		preg_match( '/^[0-9.]+/', $database['version'], $version );
		$sample  = $this->requests['plain']['front']['en']['warm'][0];
		$started = (int) strtotime( $this->data['started'] );
		$ended   = (int) strtotime( $this->data['finished'] );
		$load    = $this->data['load'];

		$lines = array(
			sprintf( '- Processor: %s, %d cores (%d threads)', $machine['processor'], $machine['cores'], $machine['threads'] ),
			sprintf( '- Memory: %s GB', self::count( (float) $machine['memory_gb'] ) ),
			sprintf( '- System: %s', $machine['os'] ),
			sprintf( "- PHP %s, OPcache %s, with PHP's built-in web server and %d workers per lab", $sample['php'], $sample['opcache'] ? 'on' : 'off', $this->data['settings']['workers'] ),
			sprintf( '- Database: %s %s, one server for every lab', $server, $version[0] ?? $database['version'] ),
			sprintf( '- Run on %s, from %s to %s UTC; load average (1 minute) %s before and %s after', gmdate( 'j F Y', $started ), gmdate( 'H:i', $started ), gmdate( 'H:i', $ended ), number_format( (float) $load['before'][0], 2 ), number_format( (float) $load['after'][0], 2 ) ),
		);

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * WordPress, the theme and every plugin's version.
	 *
	 * @return string Markdown.
	 */
	public function versions(): string {
		$facts  = $this->data['labs']['plain']['facts'];
		$commit = $this->data['sitechorus'];
		$lines  = array(
			sprintf( '- WordPress %s, theme %s %s', $facts['wordpress'], $facts['theme']['name'], $facts['theme']['version'] ),
		);

		foreach ( $this->plugins as $plugin ) {
			if ( 'plain' === $plugin ) {
				continue;
			}

			$folder  = SiteChorusBenchPlugins::FOLDERS[ $plugin ];
			$version = $this->data['labs'][ $plugin ]['facts']['active_plugins'][ $folder ]['version'];
			$line    = sprintf( '- %s %s', SiteChorusBenchPlugins::NAMES[ $plugin ], $version );

			if ( 'sitechorus' === $plugin ) {
				$line .= sprintf( ', commit %s%s', substr( $commit['commit'], 0, 7 ), $commit['changed'] ? ' with changes to the plugin\'s files that were not committed' : '' );
			}

			$lines[] = $line;
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * The site's size.
	 *
	 * @return string Markdown.
	 */
	public function size(): string {
		$size = SiteChorusBenchContent::size();

		return sprintf(
			'%d posts and %d pages per language (a static front page and a posts page among them), %d categories, %d tags, %d images used as the featured image of %d posts, and a primary menu with %d items and the language switcher.',
			$size['posts'],
			$size['pages'],
			$size['categories'],
			$size['tags'],
			$size['images'],
			$size['featured'],
			$size['menu_items']
		);
	}

	/**
	 * The plugins compared, as words.
	 *
	 * @return string
	 */
	public function compared(): string {
		$names = array();

		foreach ( $this->plugins as $plugin ) {
			if ( 'plain' !== $plugin ) {
				$names[] = SiteChorusBenchPlugins::NAMES[ $plugin ];
			}
		}

		return self::listing( $names );
	}

	/**
	 * The line about WPML.
	 *
	 * @return string Markdown, empty when WPML was measured or not asked for.
	 */
	public function wpml(): string {
		if ( in_array( 'wpml', $this->plugins, true ) ) {
			return "WPML ran from a local copy (the script never downloads it). Like SiteChorus and Polylang, it keeps every translation as a post, page or term of its own.\n";
		}

		return $this->wpml_skipped ? "WPML was not measured: this run had no local copy of it (set `SITECHORUS_WPML_DIR` to one), and the script never downloads it.\n" : '';
	}

	/**
	 * The samples per page and language.
	 *
	 * @return string
	 */
	public function samples(): string {
		$settings = $this->data['settings'];
		$count    = static fn ( int $number, string $one, string $more ): string => $number . ' ' . ( 1 === $number ? $one : $more );

		return sprintf(
			'%s; per round, page and language %s, %s and %s, so %d cold and %s in all',
			1 === $settings['rounds'] ? '1 round through the labs' : $settings['rounds'] . ' rounds that go through the labs in turn, each starting with the next lab',
			$count( $settings['cold'], 'cold sample', 'cold samples' ),
			$count( $settings['warm_up'], 'warm-up request', 'warm-up requests' ),
			$count( $settings['warm'], 'warm sample', 'warm samples' ),
			$settings['rounds'] * $settings['cold'],
			$count( $settings['rounds'] * $settings['warm'], 'warm sample', 'warm samples' )
		);
	}

	/**
	 * The whole document from the template.
	 *
	 * @param string $template Template with `{{name}}` placeholders.
	 * @return string
	 */
	public function document( string $template ): string {
		$values = array(
			'compared'       => $this->compared(),
			'date'           => gmdate( 'j F Y', (int) strtotime( $this->data['started'] ) ),
			'wpml'           => $this->wpml(),
			'size'           => $this->size(),
			'samples'        => $this->samples(),
			'reading'        => $this->reading(),
			'tables'         => $this->tables(),
			'ttfb'           => $this->ttfb(),
			'sitemaps'       => $this->sitemaps(),
			'titles'         => $this->titles(),
			'translatepress' => $this->translatepress_texts(),
			'outgoing'       => $this->outgoing(),
			'machine'        => $this->machine(),
			'versions'       => $this->versions(),
			'budgetnote'     => $this->budget_note(),
		);

		$value = static function ( array $found ) use ( $values ): string {
			if ( ! isset( $values[ $found[1] ] ) ) {
				throw new RuntimeException( 'The template names an unknown value: ' . $found[1] );
			}

			return rtrim( $values[ $found[1] ], "\n" );
		};

		// A value on a line of its own takes the line, and an empty one drops it.
		$document = preg_replace_callback(
			'/^\{\{([a-z]+)\}\}\n/m',
			static function ( array $found ) use ( $value ): string {
				$text = $value( $found );

				return '' === $text ? '' : $text . "\n";
			},
			$template
		);
		$document = preg_replace_callback( '/\{\{([a-z]+)\}\}/', $value, (string) $document );

		// No empty paragraphs where an optional value was empty.
		return preg_replace( "/\n{3,}/", "\n\n", (string) $document );
	}

	/**
	 * What the terminal shows after a run.
	 *
	 * @return string
	 */
	public function terminal(): string {
		$out  = "\n## Results\n\n" . $this->reading() . "\n" . $this->tables() . $this->budget_note() . "\n";
		$out .= "### Time to first byte (ms, cold / warm median)\n\n" . $this->ttfb() . "\n";
		$out .= "### Outgoing requests during the measured requests\n\n" . $this->outgoing();

		return $out;
	}
}

$sitechorus_bench_file    = $argv[1] ?? '';
$sitechorus_bench_skipped = false;
$sitechorus_bench_write   = '';

foreach ( array_slice( $argv, 2 ) as $sitechorus_bench_argument ) {
	if ( str_starts_with( $sitechorus_bench_argument, '--wpml-skipped=' ) ) {
		$sitechorus_bench_skipped = '1' === substr( $sitechorus_bench_argument, strlen( '--wpml-skipped=' ) );
	} elseif ( str_starts_with( $sitechorus_bench_argument, '--write=' ) ) {
		$sitechorus_bench_write = substr( $sitechorus_bench_argument, strlen( '--write=' ) );
	}
}

if ( '' === $sitechorus_bench_file || ! is_readable( $sitechorus_bench_file ) ) {
	fwrite( STDERR, "Use: report.php <results.json> [--wpml-skipped=1] [--write=<file>]\n" );
	exit( 1 );
}

$sitechorus_bench_report = new SiteChorusBenchReport( SiteChorusBenchLab::json( $sitechorus_bench_file ), $sitechorus_bench_skipped );

fwrite( STDOUT, $sitechorus_bench_report->terminal() );

$sitechorus_bench_most = $sitechorus_bench_report->sitechorus_extra_queries();

if ( null !== $sitechorus_bench_most && $sitechorus_bench_most > SiteChorusBenchReport::QUERY_BUDGET ) {
	fwrite( STDERR, sprintf( "\nSiteChorus made %s extra queries on a front-end page, more than its budget of %d. The document must say why.\n", SiteChorusBenchReport::count( $sitechorus_bench_most ), SiteChorusBenchReport::QUERY_BUDGET ) );
}

if ( '' !== $sitechorus_bench_write ) {
	file_put_contents( $sitechorus_bench_write, $sitechorus_bench_report->document( (string) file_get_contents( __DIR__ . '/template.md' ) ) );
	fwrite( STDERR, "\nWrote {$sitechorus_bench_write}.\n" );
}
