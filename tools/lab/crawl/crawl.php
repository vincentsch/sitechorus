<?php
/**
 * Crawl a lab site over HTTP and run the crawl checks.
 *
 * Usage: php tools/lab/crawl/crawl.php <site-address> <manifest.json> <report.json>
 *
 * Starts at the manifest's start addresses (home pages and the sitemap
 * index) and its fixture addresses, follows every link to the same site
 * found in pages (`<a href>`, feed and other alternate links) and sitemaps
 * (`<loc>`), and fetches each
 * address once without following redirects; the target of a redirect is
 * fetched like any other address. Admin, login and REST addresses are not
 * crawled. Then every check in tools/lab/crawl/checks/ runs on the results.
 * Writes a JSON report and exits with 1 when a check found problems.
 *
 * Runs outside WordPress; needs PHP's curl extension.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Command-line output.

require __DIR__ . '/SiteChorusLabCrawl.php';

if ( ! isset( $argv[3] ) ) {
	fwrite( STDERR, "Usage: php crawl.php <site-address> <manifest.json> <report.json>\n" );
	exit( 1 );
}

$sitechorus_manifest = json_decode( (string) file_get_contents( $argv[2] ), true );

if ( ! is_array( $sitechorus_manifest ) ) {
	fwrite( STDERR, "The manifest {$argv[2]} is not readable.\n" );
	exit( 1 );
}

$sitechorus_crawl  = new SiteChorusLabCrawl( rtrim( $argv[1], '/' ), $sitechorus_manifest );
$sitechorus_checks = glob( __DIR__ . '/checks/*.php' );
$sitechorus_report = $sitechorus_crawl->run( false === $sitechorus_checks ? array() : $sitechorus_checks );

file_put_contents( $argv[3], (string) json_encode( $sitechorus_report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

$sitechorus_failed = 0;

foreach ( $sitechorus_report['checks'] as $sitechorus_name => $sitechorus_problems ) {
	$sitechorus_failed += count( $sitechorus_problems );
	printf( "  %-28s %s\n", $sitechorus_name, array() === $sitechorus_problems ? 'ok' : count( $sitechorus_problems ) . ' problem(s)' );

	foreach ( array_slice( $sitechorus_problems, 0, 20 ) as $sitechorus_problem ) {
		printf( "      %s\n", $sitechorus_problem );
	}
}

printf( "  %d addresses fetched, %d problem(s).\n", count( $sitechorus_report['responses'] ), $sitechorus_failed );

exit( 0 === $sitechorus_failed ? 0 : 1 );
