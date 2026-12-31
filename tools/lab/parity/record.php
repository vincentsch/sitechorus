<?php
/**
 * Record what a site shows visitors and search engines, over HTTP only.
 *
 * Usage: php tools/lab/parity/record.php <site-address> <recording.json> [--start=/a/,/b/] [--prefixes=/de/]
 *
 * Read-only: it sends only GET requests without cookies, follows no
 * redirects and never fetches admin, login or REST addresses, so it can
 * record any site, before and after a move. `--start` adds addresses to
 * start from besides both homes, both sitemaps and `robots.txt`;
 * `--prefixes` names the language prefixes besides the root (default
 * `/de/`). See tools/lab/parity/README.md.
 *
 * Runs outside WordPress; needs PHP's curl and dom extensions.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Command-line output.

require __DIR__ . '/SiteChorusParityRecorder.php';

$sitechorus_positional = array();
$sitechorus_options    = array(
	'start'    => '',
	'prefixes' => '/de/',
);

foreach ( array_slice( $argv, 1 ) as $sitechorus_argument ) {
	if ( preg_match( '#^--(start|prefixes)=(.*)$#', $sitechorus_argument, $sitechorus_match ) ) {
		$sitechorus_options[ $sitechorus_match[1] ] = $sitechorus_match[2];
	} else {
		$sitechorus_positional[] = $sitechorus_argument;
	}
}

if ( count( $sitechorus_positional ) < 2 ) {
	fwrite( STDERR, "Usage: php record.php <site-address> <recording.json> [--start=/a/,/b/] [--prefixes=/de/]\n" );
	exit( 1 );
}

$sitechorus_list = static fn ( string $value ): array => array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn ( string $item ): bool => '' !== $item ) );

$sitechorus_recorder  = new SiteChorusParityRecorder( rtrim( $sitechorus_positional[0], '/' ), $sitechorus_list( $sitechorus_options['start'] ), $sitechorus_list( $sitechorus_options['prefixes'] ) );
$sitechorus_recording = $sitechorus_recorder->record();

file_put_contents( $sitechorus_positional[1], (string) json_encode( $sitechorus_recording, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

$sitechorus_statuses = array_count_values( array_map( static fn ( array $page ): string => (string) $page['status'], $sitechorus_recording['pages'] ) );
ksort( $sitechorus_statuses );

printf( "  %d addresses recorded (%s).\n", count( $sitechorus_recording['pages'] ), implode( ', ', array_map( static fn ( string $status, int $count ): string => $count . ' × ' . $status, array_keys( $sitechorus_statuses ), $sitechorus_statuses ) ) );

if ( $sitechorus_recording['probes']['limit_reached'] ) {
	fwrite( STDERR, '  The recording stopped at its limit of ' . SiteChorusParityRecorder::LIMIT . " addresses.\n" );
	exit( 1 );
}
