<?php
/**
 * The comparison benchmark's checks and measurements, over HTTP, outside
 * WordPress.
 *
 * Tools/bench-compare.sh calls it as:
 *
 *   php measure.php check <workdir> <plugin>:<lab> ...
 *   php measure.php run <workdir> <output.json> <rounds> <cold> <warm> <plugin>:<lab> ...
 *   php measure.php explain <workdir> <output.json> <plugin>:<lab> ...
 *
 * `check` checks each lab after seeding and writes the plan of what to
 * measure to <workdir>/plan.json: each lab runs no multilingual plugin but
 * its own, with debug mode, WP-Cron and a persistent object cache off;
 * each holds the site's English content in full (and its German posts and
 * terms when the plugin makes them); every address to measure answers 200;
 * German pages show German text and no English title; the language
 * switcher in the English pages' primary menu links to the German
 * addresses measured; the posts sitemap of each language is found through
 * the sitemap index (a plugin without one for German gets none); and a
 * plugin that registers texts when a page is served registers none while
 * the measured pages are served again. It exits with 1 and a clear message
 * on the first lab that fails.
 *
 * `run` measures every planned request, one at a time, in rounds that go
 * through the labs in turn (each round starts with the next lab): per page
 * and language, cold samples (each after the lab's transients are
 * deleted), two warm-up requests, then warm samples. It writes every
 * sample with the machine, the database server and the lab facts to the
 * output file.
 *
 * `explain` runs after `run`, with SAVEQUERIES on in the labs it names:
 * one cold and one warm request per front-end page, recording which
 * SiteChorus code ran SiteChorus's own queries, added to the output file.
 *
 * @package SiteChorus\Tools
 */

// The labs and the site's content, as report.php reads them too.
require_once __DIR__ . '/plugins.php';
require_once __DIR__ . '/lab.php';
require_once __DIR__ . '/content.php';

/**
 * Stop with a message.
 *
 * @param string $message Message.
 * @return never
 */
function sitechorus_bench_fail( string $message ): void {
	fwrite( STDERR, 'Error: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Say something on standard error.
 *
 * @param string $message Message.
 */
function sitechorus_bench_say( string $message ): void {
	fwrite( STDERR, $message . "\n" );
}

/**
 * The labs named on the command line.
 *
 * @param string[] $pairs   `<plugin>:<lab>` pairs.
 * @param string   $workdir Working directory.
 * @return array<string,SiteChorusBenchLab>
 */
function sitechorus_bench_labs( array $pairs, string $workdir ): array {
	$labs  = array();
	$sites = dirname( $workdir, 2 ) . '/sites';

	foreach ( $pairs as $pair ) {
		list( $plugin, $name ) = explode( ':', $pair, 2 );
		$labs[ $plugin ]       = new SiteChorusBenchLab( $plugin, $name, $sites, $workdir );
	}

	return $labs;
}

/**
 * What the check expects on the measured pages, from the content
 * definition: texts each language's page shows, and English titles a
 * German page must not show.
 *
 * @return array<string,array<string,array{shows:list<string>,absent:list<string>}>>
 */
function sitechorus_bench_expected_texts(): array {
	$posts   = SiteChorusBenchContent::posts();
	$article = $posts[ SiteChorusBenchContent::MEASURED_POST ];
	$newest  = null;

	foreach ( $posts as $post ) {
		if ( in_array( SiteChorusBenchContent::MEASURED_CATEGORY, $post['categories'], true ) && ( null === $newest || $post['date'] > $newest['date'] ) ) {
			$newest = $post;
		}
	}

	$home     = SiteChorusBenchContent::PAGES[ SiteChorusBenchContent::FRONT_PAGE ];
	$category = SiteChorusBenchContent::CATEGORIES[ SiteChorusBenchContent::MEASURED_CATEGORY ];

	return array(
		'front'    => array(
			'en' => array(
				'shows'  => array( $home[5], SiteChorusBenchContent::SITE['title']['en'] ),
				'absent' => array(),
			),
			'de' => array(
				'shows'  => array( $home[6], SiteChorusBenchContent::SITE['title']['de'] ),
				'absent' => array( $home[5] ),
			),
		),
		'article'  => array(
			'en' => array(
				'shows'  => array( $article['en']['title'], $article['en']['paragraphs'][0] ),
				'absent' => array(),
			),
			'de' => array(
				'shows'  => array( $article['de']['title'], $article['de']['paragraphs'][0], $article['de']['paragraphs'][1] ),
				'absent' => array( $article['en']['title'], $article['en']['paragraphs'][0] ),
			),
		),
		'category' => array(
			'en' => array(
				'shows'  => array( $category[0], $newest['en']['title'] ),
				'absent' => array(),
			),
			'de' => array(
				'shows'  => array( $category[2], $newest['de']['title'] ),
				'absent' => array( $newest['en']['title'] ),
			),
		),
	);
}

/**
 * Text as a page shows it: entities decoded.
 *
 * @param string $html HTML.
 * @return string
 */
function sitechorus_bench_text( string $html ): string {
	return html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * The body of a page, what a visitor reads (the whole page when it has no
 * body element).
 *
 * @param string $html The page.
 * @return string
 */
function sitechorus_bench_body( string $html ): string {
	$start = stripos( $html, '<body' );
	$end   = false === $start ? false : strripos( $html, '</body>' );

	return false === $end ? $html : substr( $html, $start, $end - $start );
}

/**
 * The document title of a page, as its `<title>` element shows it.
 *
 * @param string $html The page.
 * @return string
 */
function sitechorus_bench_document_title( string $html ): string {
	return 1 === preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $match ) ? sitechorus_bench_text( trim( $match[1] ) ) : '';
}

/**
 * The primary menu of a page of the benchmark's theme (Twenty Twenty-One),
 * where every plugin's language switcher goes.
 *
 * @param string $html The page.
 * @return string The menu's HTML, empty when the page has none.
 */
function sitechorus_bench_primary_menu( string $html ): string {
	$start = strpos( $html, 'id="primary-menu-list"' );
	$end   = false === $start ? false : strpos( $html, '</nav>', $start );

	return false === $end ? '' : substr( $html, $start, $end - $start );
}

/**
 * The `<loc>` addresses of a sitemap or sitemap index.
 *
 * @param string $xml XML.
 * @return list<string>
 */
function sitechorus_bench_locations( string $xml ): array {
	preg_match_all( '#<loc>\s*([^<\s]+)\s*</loc>#', $xml, $matches );

	return array_values( array_unique( array_map( static fn ( string $url ): string => html_entity_decode( $url, ENT_QUOTES | ENT_XML1, 'UTF-8' ), $matches[1] ) ) );
}

/**
 * The posts sitemap of each language: of the posts sitemaps the lab's
 * sitemap indexes list (the main one and the German one), the one that
 * lists the language's measured article.
 *
 * @param SiteChorusBenchLab   $lab      Lab.
 * @param array<string,string> $articles Language => the measured article's path.
 * @return array<string,string> Language => path of its posts sitemap.
 */
function sitechorus_bench_sitemaps( SiteChorusBenchLab $lab, array $articles ): array {
	$candidates = array();

	foreach ( array( '/wp-sitemap.xml', '/de/wp-sitemap.xml' ) as $index ) {
		$response = $lab->get( $index );

		if ( 200 !== $response['status'] ) {
			continue;
		}

		foreach ( sitechorus_bench_locations( $response['body'] ) as $location ) {
			if ( 1 === preg_match( '#wp-sitemap-posts-post[^/]*\.xml$#', $location ) ) {
				$candidates[ $location ] = true;
			}
		}
	}

	$sitemaps = array();

	foreach ( array_keys( $candidates ) as $location ) {
		$path     = (string) parse_url( $location, PHP_URL_PATH );
		$response = $lab->get( $path );

		if ( 200 !== $response['status'] ) {
			continue;
		}

		$listed = sitechorus_bench_locations( $response['body'] );

		foreach ( $articles as $language => $article ) {
			$others = array_diff( $articles, array( $article ) );

			if ( ! isset( $sitemaps[ $language ] ) && in_array( $lab->url . $article, $listed, true ) && array() === array_intersect( array_map( static fn ( string $other ): string => $lab->url . $other, $others ), $listed ) ) {
				$sitemaps[ $language ] = $path;
			}
		}
	}

	return $sitemaps;
}

/**
 * How many texts TranslatePress has registered in the lab.
 *
 * @param SiteChorusBenchLab $lab Lab.
 * @return int
 */
function sitechorus_bench_registered_texts( SiteChorusBenchLab $lab ): int {
	$root   = dirname( __DIR__, 2 );
	$output = shell_exec( 'bash ' . escapeshellarg( $root . '/tools/lab.sh' ) . ' wp ' . escapeshellarg( $lab->name ) . ' -- eval-file ' . escapeshellarg( __DIR__ . '/translatepress-strings.php' ) . ' count 2>/dev/null' );
	$data   = json_decode( (string) $output, true );

	if ( ! is_array( $data ) || ! isset( $data['registered'] ) ) {
		sitechorus_bench_fail( "Could not count TranslatePress's texts in the {$lab->name} lab." );
	}

	return (int) $data['registered'];
}

/**
 * Check one lab after seeding and plan its requests. The texts are looked
 * for in the page body, what a visitor reads; what the plugin does with the
 * document title in the head is recorded for the report.
 *
 * @param SiteChorusBenchLab $lab Lab.
 * @return array{requests:list<array{page:string,language:string,path:string,admin:bool}>,observed:array<string,mixed>}
 */
function sitechorus_bench_check( SiteChorusBenchLab $lab ): array {
	$name  = $lab->label();
	$facts = $lab->facts;

	// Only the lab's own multilingual plugin, and none in the plain lab.
	$others = array_values(
		array_filter(
			array_keys( $facts['active_plugins'] ),
			static fn ( string $folder ): bool => SiteChorusBenchPlugins::is_multilingual( $folder ) && ! SiteChorusBenchPlugins::is_own( $lab->plugin, $folder )
		)
	);

	if ( array() !== $others ) {
		sitechorus_bench_fail( "The {$name} lab ({$lab->name}) runs another multilingual plugin: " . implode( ', ', $others ) . '. Each lab must run only its own.' );
	}

	$own = SiteChorusBenchPlugins::FOLDERS[ $lab->plugin ];

	if ( '' !== $own && ! isset( $facts['active_plugins'][ $own ] ) ) {
		sitechorus_bench_fail( "{$name} is not active in its lab ({$lab->name})." );
	}

	if ( ! empty( $facts['debug'] ) || empty( $facts['cron_off'] ) || ! empty( $facts['object_cache'] ) ) {
		sitechorus_bench_fail( "The {$name} lab ({$lab->name}) must run with WP_DEBUG off, WP-Cron off and no persistent object cache." );
	}

	// The same English content in every lab, and German posts and terms where the plugin makes them.
	$size     = SiteChorusBenchContent::size();
	$expected = array(
		'post'     => $size['posts'],
		'page'     => $size['pages'],
		'category' => $size['categories'],
		'post_tag' => $size['tags'],
	);
	$german   = in_array( $lab->plugin, array( 'sitechorus', 'polylang', 'wpml' ), true ) ? $expected : array_map( static fn (): int => 0, $expected );

	if ( $facts['counts']['en'] !== $expected ) {
		sitechorus_bench_fail( "The {$name} lab ({$lab->name}) does not hold the site's English content: " . sitechorus_bench_json( $facts['counts']['en'] ) . ', expected ' . sitechorus_bench_json( $expected ) . '.' );
	}

	if ( $facts['counts']['de'] !== $german ) {
		sitechorus_bench_fail( "The {$name} lab ({$lab->name}) does not hold the expected German posts and terms: " . sitechorus_bench_json( $facts['counts']['de'] ) . ', expected ' . sitechorus_bench_json( $german ) . '.' );
	}

	$addresses = $lab->manifest['addresses'];
	$texts     = sitechorus_bench_expected_texts();
	$plan      = array();
	$pages     = array();

	// A plugin that translates the site title only with an add-on shows the English one.
	if ( false === ( $lab->manifest['german_site_title'] ?? true ) ) {
		$texts['front']['de']['shows'] = array_values( array_diff( $texts['front']['de']['shows'], array( SiteChorusBenchContent::SITE['title']['de'] ) ) );
	}

	foreach ( array( 'front', 'article', 'category' ) as $page ) {
		foreach ( $addresses as $language => $paths ) {
			$pages[ $page . ':' . $language ] = $lab->get( $paths[ $page ] );
			$response                         = $pages[ $page . ':' . $language ];
			$body                             = sitechorus_bench_text( sitechorus_bench_body( $response['body'] ) );

			if ( 200 !== $response['status'] ) {
				sitechorus_bench_fail( "{$name}: {$paths[ $page ]} answers {$response['status']}" . ( '' !== $response['location'] ? " (to {$response['location']})" : '' ) . ', not 200.' );
			}

			foreach ( $texts[ $page ][ $language ]['shows'] as $text ) {
				if ( ! str_contains( $body, $text ) ) {
					sitechorus_bench_fail( "{$name}: {$paths[ $page ]} does not show \"{$text}\"." . ( 'de' === $language ? ' The German page is not translated.' : '' ) );
				}
			}

			foreach ( $texts[ $page ][ $language ]['absent'] as $text ) {
				if ( str_contains( $body, $text ) ) {
					sitechorus_bench_fail( "{$name}: the German page {$paths[ $page ]} still shows the English \"{$text}\"." );
				}
			}

			$plan[] = array(
				'page'     => $page,
				'language' => $language,
				'path'     => $paths[ $page ],
				'admin'    => false,
			);
		}//end foreach

		// The plugin's own switcher in the primary menu of the English page leads to the German address measured.
		if ( isset( $addresses['de'] ) ) {
			$target = $addresses['de'][ $page ];
			$menu   = sitechorus_bench_primary_menu( $pages[ $page . ':en' ]['body'] );

			if ( '' === $menu ) {
				sitechorus_bench_fail( "{$name}: the English page {$addresses['en'][ $page ]} shows no primary menu." );
			}

			if ( 1 !== preg_match( '#href=["\'](?:' . preg_quote( $lab->url, '#' ) . ')?' . preg_quote( $target, '#' ) . '["\']#', $menu ) ) {
				sitechorus_bench_fail( "{$name}: the language switcher in the primary menu of the English page {$addresses['en'][ $page ]} has no link to {$target}, the German address measured." );
			}
		}
	}//end foreach

	$observed = array();

	if ( isset( $pages['article:de'] ) ) {
		$article  = SiteChorusBenchContent::posts()[ SiteChorusBenchContent::MEASURED_POST ];
		$observed = array( 'german_document_title' => str_contains( sitechorus_bench_document_title( $pages['article:de']['body'] ), $article['de']['title'] ) );
	}

	$articles = array_map( static fn ( array $paths ): string => $paths['article'], $addresses );
	$sitemaps = sitechorus_bench_sitemaps( $lab, $articles );

	if ( ! isset( $sitemaps['en'] ) ) {
		sitechorus_bench_fail( "{$name}: no posts sitemap lists the English article {$articles['en']}." );
	}

	// The hreflang links each posts sitemap carries, which make it larger.
	$observed['sitemap_hreflang'] = array();

	foreach ( array_keys( $articles ) as $language ) {
		if ( isset( $sitemaps[ $language ] ) ) {
			$plan[] = array(
				'page'     => 'sitemap',
				'language' => $language,
				'path'     => $sitemaps[ $language ],
				'admin'    => false,
			);

			$observed['sitemap_hreflang'][ $language ] = (int) preg_match_all( '/<(?:[\w-]+:)?link\b[^>]*\shreflang=/i', $lab->get( $sitemaps[ $language ] )['body'] );
		}
	}

	$admin = $lab->get( '/wp-admin/edit.php', true );

	if ( 200 !== $admin['status'] || ! str_contains( $admin['body'], 'wp-list-table' ) ) {
		sitechorus_bench_fail( "{$name}: the administrator's post list answers {$admin['status']}" . ( '' !== $admin['location'] ? " (to {$admin['location']})" : '' ) . '.' );
	}

	$plan[] = array(
		'page'     => 'admin',
		'language' => 'en',
		'path'     => '/wp-admin/edit.php',
		'admin'    => true,
	);

	// TranslatePress registers the texts it has not seen when a page is served: none may be new now.
	if ( 'translatepress' === $lab->plugin ) {
		$before = sitechorus_bench_registered_texts( $lab );

		foreach ( $addresses['de'] as $path ) {
			$lab->get( $path );
		}

		$after = sitechorus_bench_registered_texts( $lab );

		if ( $after !== $before ) {
			sitechorus_bench_fail( "{$name}: TranslatePress still registers texts on the measured German pages ({$before} before, {$after} after serving them again)." );
		}
	}

	return array(
		'requests' => $plan,
		'observed' => $observed,
	);
}

/**
 * JSON for a message.
 *
 * @param mixed $value Value.
 * @return string
 */
function sitechorus_bench_json( $value ): string {
	return (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

/**
 * A connection to the labs' database server, from the variables the lab
 * tools use.
 *
 * @return mysqli
 */
function sitechorus_bench_database(): mysqli {
	$host = (string) getenv( 'SITECHORUS_DB_HOST' );
	$port = 3306;

	if ( str_contains( $host, ':' ) ) {
		list( $host, $port ) = explode( ':', $host, 2 );
	}

	// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses -- Outside WordPress: the benchmark's own connection to the labs' database server.
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );

	return new mysqli( $host, (string) getenv( 'SITECHORUS_DB_USER' ), (string) getenv( 'SITECHORUS_DB_PASSWORD' ), '', (int) $port );
	// phpcs:enable
}

/**
 * The machine and the database server.
 *
 * @param mysqli $db Connection.
 * @return array<string,mixed>
 */
function sitechorus_bench_machine( mysqli $db ): array {
	$cpuinfo = (string) @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing on some systems.
	$meminfo = (string) @file_get_contents( '/proc/meminfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing on some systems.
	$release = (string) @file_get_contents( '/etc/os-release' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing on some systems.

	preg_match( '/^model name\s*:\s*(.+)$/m', $cpuinfo, $model );
	preg_match_all( '/^processor\s*:/m', $cpuinfo, $threads );
	preg_match_all( '/^physical id\s*:\s*(\d+)\s*$.*?^core id\s*:\s*(\d+)\s*$/ms', $cpuinfo, $cores, PREG_SET_ORDER );
	preg_match( '/^MemTotal:\s*(\d+)\s*kB/m', $meminfo, $memory );
	preg_match( '/^PRETTY_NAME="?([^"\n]+)"?$/m', $release, $os );

	$physical = array_unique( array_map( static fn ( array $core ): string => $core[1] . ':' . $core[2], $cores ) );
	$server   = $db->query( 'SELECT VERSION(), @@version_comment' )->fetch_row();

	return array(
		'processor' => isset( $model[1] ) ? trim( $model[1] ) : php_uname( 'm' ),
		'cores'     => count( $physical ) > 0 ? count( $physical ) : count( $threads[0] ),
		'threads'   => count( $threads[0] ),
		'memory_gb' => isset( $memory[1] ) ? round( (int) $memory[1] / 1048576, 1 ) : null,
		'os'        => ( isset( $os[1] ) ? $os[1] : php_uname( 's' ) ) . ', kernel ' . php_uname( 'r' ),
		'php_cli'   => PHP_VERSION,
		'database'  => array(
			'version' => (string) $server[0],
			'comment' => (string) $server[1],
		),
	);
}

/**
 * The SiteChorus commit the labs run, and whether the plugin's own files
 * differ from it.
 *
 * @return array{commit:string,changed:bool}
 */
function sitechorus_bench_commit(): array {
	$root    = dirname( __DIR__, 2 );
	$git     = 'git -C ' . escapeshellarg( $root );
	$commit  = trim( (string) shell_exec( "{$git} rev-parse HEAD 2>/dev/null" ) );
	$changed = '' !== trim( (string) shell_exec( "{$git} status --porcelain -- sitechorus.php uninstall.php readme.txt composer.lock src assets languages data 2>/dev/null" ) );

	// composer.json counts where it changes what the plugin loads, not where it changes a script.
	$now  = json_decode( (string) file_get_contents( $root . '/composer.json' ), true );
	$then = json_decode( (string) shell_exec( "{$git} show HEAD:composer.json 2>/dev/null" ), true );

	foreach ( array( 'require', 'autoload' ) as $key ) {
		$changed = $changed || ( $now[ $key ] ?? null ) !== ( $then[ $key ] ?? null );
	}

	return array(
		'commit'  => $commit,
		'changed' => $changed,
	);
}

/**
 * Measure every planned request of every lab.
 *
 * @param array<string,SiteChorusBenchLab>                                              $labs   Labs by plugin.
 * @param array<string,list<array{page:string,language:string,path:string,admin:bool}>> $plans Plans by plugin.
 * @param int                                                                           $rounds Rounds.
 * @param int                                                                           $cold   Cold samples per page and round.
 * @param int                                                                           $warm   Warm samples per page and round.
 * @return array<string,mixed>
 */
function sitechorus_bench_run( array $labs, array $plans, int $rounds, int $cold, int $warm ): array {
	$db = sitechorus_bench_database();

	// Log the administrator in first. The login is a whole WordPress
	// request: left to the first admin sample, it would run after that
	// sample's transients were deleted and fill them again, so the sample
	// would not be cold.
	foreach ( $labs as $lab ) {
		$admin = $lab->get( '/wp-admin/edit.php', true );

		if ( 200 !== $admin['status'] ) {
			sitechorus_bench_fail( "{$lab->label()}: the administrator's post list answered {$admin['status']} before the measured rounds." );
		}
	}

	$started = gmdate( 'c' );
	$load    = sys_getloadavg();
	$order   = array_keys( $labs );
	$results = array();
	$serial  = 0;

	foreach ( $labs as $plugin => $lab ) {
		$results[ $plugin ] = array();

		foreach ( $plans[ $plugin ] as $index => $request ) {
			$results[ $plugin ][ $index ] = $request + array(
				'cold' => array(),
				'warm' => array(),
			);
		}
	}

	for ( $round = 0; $round < $rounds; $round++ ) {
		$turn = array_merge( array_slice( $order, $round % count( $order ) ), array_slice( $order, 0, $round % count( $order ) ) );

		foreach ( $turn as $plugin ) {
			$lab = $labs[ $plugin ];
			$lab->skip_log();
			sitechorus_bench_say( sprintf( 'Round %d of %d: %s (%d pages).', $round + 1, $rounds, $lab->label(), count( $plans[ $plugin ] ) ) );

			foreach ( $plans[ $plugin ] as $index => $request ) {
				$sample = static function ( string $mode ) use ( $lab, $request, $plugin, $round, &$serial ): array {
					$id       = sprintf( '%s-r%d-%s-%d', $plugin, $round + 1, $mode, ++$serial );
					$response = $lab->get( $request['path'], $request['admin'], $id );
					$numbers  = $lab->numbers( $id );

					if ( 200 !== $response['status'] ) {
						sitechorus_bench_fail( "{$lab->label()}: {$request['path']} answered {$response['status']} while it was measured." );
					}

					return array(
						'round'      => $round + 1,
						'queries'    => (int) $numbers['queries'],
						'statements' => $numbers['statements'],
						'server_ms'  => (float) $numbers['server_ms'],
						'ttfb_ms'    => $response['ttfb_ms'],
						'bytes'      => strlen( $response['body'] ),
						'http'       => $numbers['http'],
						'opcache'    => (bool) $numbers['opcache'],
						'php'        => (string) $numbers['php'],
					);
				};

				for ( $i = 0; $i < $cold; $i++ ) {
					$lab->delete_transients( $db );
					$results[ $plugin ][ $index ]['cold'][] = $sample( 'cold' );
				}

				for ( $i = 0; $i < 2; $i++ ) {
					$sample( 'warmup' );
				}

				for ( $i = 0; $i < $warm; $i++ ) {
					$results[ $plugin ][ $index ]['warm'][] = $sample( 'warm' );
				}
			}//end foreach
		}//end foreach
	}//end for

	return array(
		'started'    => $started,
		'finished'   => gmdate( 'c' ),
		'load'       => array(
			'before' => is_array( $load ) ? $load : null,
			'after'  => sys_getloadavg(),
		),
		'machine'    => sitechorus_bench_machine( $db ),
		'settings'   => array(
			'rounds'  => $rounds,
			'cold'    => $cold,
			'warm'    => $warm,
			'warm_up' => 2,
			'workers' => (int) ( getenv( 'SITECHORUS_LAB_WORKERS' ) ? getenv( 'SITECHORUS_LAB_WORKERS' ) : 4 ),
		),
		'sitechorus' => sitechorus_bench_commit(),
		'results'    => $results,
	);
}

/**
 * Wait until a lab's requests log their queries. The lab's PHP server looks
 * at a changed wp-config.php only every few seconds (OPcache's
 * revalidate_freq), so the first requests after SAVEQUERIES was turned on
 * may still run without it.
 *
 * @param SiteChorusBenchLab $lab    Lab.
 * @param string             $plugin Plugin of the lab.
 * @return void
 */
function sitechorus_bench_await_query_log( SiteChorusBenchLab $lab, string $plugin ): void {
	for ( $attempt = 1; $attempt <= 40; $attempt++ ) {
		$id       = sprintf( 'explain-%s-wait-%d', $plugin, $attempt );
		$response = $lab->get( '/', false, $id );
		$numbers  = $lab->numbers( $id );

		if ( 200 === $response['status'] && is_array( $numbers['sources'] ?? null ) ) {
			return;
		}

		usleep( 250000 );
	}

	sitechorus_bench_fail( "{$lab->label()}: its requests still ran without the query log (SAVEQUERIES) ten seconds after it was turned on." );
}

/**
 * Which code ran each lab's queries on the front-end pages, cold and warm:
 * a pass after the measured rounds, with SAVEQUERIES on in the labs, so it
 * slows no measured request. Records each page's queries and SiteChorus's
 * own among them, grouped by the code that ran them.
 *
 * @param array<string,SiteChorusBenchLab>                                              $labs  Labs by plugin.
 * @param array<string,list<array{page:string,language:string,path:string,admin:bool}>> $plans Plans by plugin.
 * @return array<string,array<string,array<string,array<string,mixed>>>> Plugin => page => language => cold and warm.
 */
function sitechorus_bench_explain( array $labs, array $plans ): array {
	$db      = sitechorus_bench_database();
	$explain = array();
	$serial  = 0;

	foreach ( $labs as $plugin => $lab ) {
		$lab->skip_log();
		sitechorus_bench_await_query_log( $lab, $plugin );

		foreach ( $plans[ $plugin ] as $request ) {
			if ( $request['admin'] ) {
				continue;
			}

			$sample = static function () use ( $lab, $request, $plugin, &$serial ): array {
				$id       = sprintf( 'explain-%s-%d', $plugin, ++$serial );
				$response = $lab->get( $request['path'], false, $id );
				$numbers  = $lab->numbers( $id );

				if ( 200 !== $response['status'] || ! is_array( $numbers['sources'] ?? null ) ) {
					sitechorus_bench_fail( "{$lab->label()}: {$request['path']} answered {$response['status']} without its query log (SAVEQUERIES) while its queries were explained." );
				}

				return array(
					'queries' => (int) $numbers['queries'],
					'sources' => $numbers['sources'],
				);
			};

			$lab->delete_transients( $db );
			$cold = $sample();
			$sample();
			$sample();

			$explain[ $plugin ][ $request['page'] ][ $request['language'] ] = array(
				'cold' => $cold,
				'warm' => $sample(),
			);
		}//end foreach
	}//end foreach

	return $explain;
}

$sitechorus_bench_command = $argv[1] ?? '';

if ( 'explain' === $sitechorus_bench_command && $argc >= 5 ) {
	$sitechorus_bench_workdir = $argv[2];
	$sitechorus_bench_result  = SiteChorusBenchLab::json( $argv[3] );
	$sitechorus_bench_plans   = SiteChorusBenchLab::json( $sitechorus_bench_workdir . '/plan.json' );

	$sitechorus_bench_result['explain'] = sitechorus_bench_explain( sitechorus_bench_labs( array_slice( $argv, 4 ), $sitechorus_bench_workdir ), $sitechorus_bench_plans );

	file_put_contents( $argv[3], json_encode( $sitechorus_bench_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	exit( 0 );
}

if ( 'check' === $sitechorus_bench_command && $argc >= 4 ) {
	$sitechorus_bench_workdir = $argv[2];
	$sitechorus_bench_plans   = array();

	$sitechorus_bench_observed = array();

	foreach ( sitechorus_bench_labs( array_slice( $argv, 3 ), $sitechorus_bench_workdir ) as $sitechorus_bench_plugin => $sitechorus_bench_lab ) {
		$sitechorus_bench_checked                              = sitechorus_bench_check( $sitechorus_bench_lab );
		$sitechorus_bench_plans[ $sitechorus_bench_plugin ]    = $sitechorus_bench_checked['requests'];
		$sitechorus_bench_observed[ $sitechorus_bench_plugin ] = $sitechorus_bench_checked['observed'];
		sitechorus_bench_say( sprintf( 'Checked the %s lab: %d addresses answer and show their language.', $sitechorus_bench_lab->label(), count( $sitechorus_bench_plans[ $sitechorus_bench_plugin ] ) ) );
	}

	file_put_contents( $sitechorus_bench_workdir . '/plan.json', json_encode( $sitechorus_bench_plans, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
	file_put_contents( $sitechorus_bench_workdir . '/observed.json', json_encode( $sitechorus_bench_observed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
	exit( 0 );
}

if ( 'run' === $sitechorus_bench_command && $argc >= 8 ) {
	$sitechorus_bench_workdir = $argv[2];
	$sitechorus_bench_labs    = sitechorus_bench_labs( array_slice( $argv, 7 ), $sitechorus_bench_workdir );
	$sitechorus_bench_plans   = SiteChorusBenchLab::json( $sitechorus_bench_workdir . '/plan.json' );
	$sitechorus_bench_result  = sitechorus_bench_run( $sitechorus_bench_labs, $sitechorus_bench_plans, max( 1, (int) $argv[4] ), max( 1, (int) $argv[5] ), max( 1, (int) $argv[6] ) );

	$sitechorus_bench_result['labs'] = array();
	$sitechorus_bench_observed       = SiteChorusBenchLab::json( $sitechorus_bench_workdir . '/observed.json' );

	foreach ( $sitechorus_bench_labs as $sitechorus_bench_plugin => $sitechorus_bench_lab ) {
		$sitechorus_bench_result['labs'][ $sitechorus_bench_plugin ] = array(
			'lab'       => $sitechorus_bench_lab->name,
			'addresses' => $sitechorus_bench_lab->manifest['addresses'],
			'size'      => $sitechorus_bench_lab->manifest['size'],
			'facts'     => $sitechorus_bench_lab->facts,
			'observed'  => $sitechorus_bench_observed[ $sitechorus_bench_plugin ] ?? array(),
			'extra'     => is_readable( $sitechorus_bench_workdir . '/' . $sitechorus_bench_plugin . '.extra.json' ) ? SiteChorusBenchLab::json( $sitechorus_bench_workdir . '/' . $sitechorus_bench_plugin . '.extra.json' ) : array(),
		);
	}

	file_put_contents( $argv[3], json_encode( $sitechorus_bench_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	exit( 0 );
}//end if

sitechorus_bench_fail( 'Use: measure.php check <workdir> <plugin>:<lab> ... | run <workdir> <output.json> <rounds> <cold> <warm> <plugin>:<lab> ... | explain <workdir> <output.json> <plugin>:<lab> ...' );
