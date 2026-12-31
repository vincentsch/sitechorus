<?php
/**
 * Compare two recordings of a site and run the parity checks.
 *
 * Usage: php tools/lab/parity/compare.php <before.json> <after.json> <result.json> [--strict] [--manifest=<seed.json>]
 *
 * Runs every check in tools/lab/parity/checks/ on the two recordings made
 * with record.php, plus a check that fails on a difference in any field no
 * other check compares. Without `--strict` only the differences the move is
 * meant to make are allowed (see SiteChorusParityComparison); with it the
 * recordings must be the same. `--manifest` gives checks the lab's seed
 * manifest; without it, the checks that need one report nothing (the HTTP
 * checks run on any site). Writes the results as JSON and exits with 1 when
 * a check found problems.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Command-line output.

require __DIR__ . '/SiteChorusParityComparison.php';

$sitechorus_positional = array();
$sitechorus_strict     = false;
$sitechorus_manifest   = array();

foreach ( array_slice( $argv, 1 ) as $sitechorus_argument ) {
	if ( '--strict' === $sitechorus_argument ) {
		$sitechorus_strict = true;
	} elseif ( str_starts_with( $sitechorus_argument, '--manifest=' ) ) {
		$sitechorus_manifest = json_decode( (string) file_get_contents( substr( $sitechorus_argument, 11 ) ), true );
		$sitechorus_manifest = is_array( $sitechorus_manifest ) ? $sitechorus_manifest : array();
	} else {
		$sitechorus_positional[] = $sitechorus_argument;
	}
}

if ( count( $sitechorus_positional ) < 3 ) {
	fwrite( STDERR, "Usage: php compare.php <before.json> <after.json> <result.json> [--strict] [--manifest=<seed.json>]\n" );
	exit( 1 );
}

$sitechorus_read = static function ( string $file ): array {
	$data = json_decode( (string) file_get_contents( $file ), true );

	if ( ! is_array( $data ) || ! is_array( $data['pages'] ?? null ) ) {
		fwrite( STDERR, "The recording $file is not readable.\n" );
		exit( 1 );
	}

	return $data;
};

$sitechorus_comparison = new SiteChorusParityComparison( $sitechorus_read( $sitechorus_positional[0] ), $sitechorus_read( $sitechorus_positional[1] ), $sitechorus_strict, $sitechorus_manifest );
$sitechorus_files      = glob( __DIR__ . '/checks/*.php' );
$sitechorus_results    = $sitechorus_comparison->run( false === $sitechorus_files ? array() : $sitechorus_files );

if ( $sitechorus_strict ) {
	// The same recordings: every check's own expectations of the move do not apply.
	foreach ( $sitechorus_results as $sitechorus_name => $sitechorus_result ) {
		$sitechorus_results[ $sitechorus_name ]['problems'] = array_values( array_filter( $sitechorus_result['problems'], static fn ( string $problem ): bool => ! str_starts_with( $problem, 'after the move: ' ) ) );
	}
}

file_put_contents( $sitechorus_positional[2], (string) json_encode( $sitechorus_results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

$sitechorus_failed = 0;

foreach ( $sitechorus_results as $sitechorus_name => $sitechorus_result ) {
	$sitechorus_failed += count( $sitechorus_result['problems'] );
	printf( "  %-24s %-5s %s\n", $sitechorus_name, $sitechorus_result['reuse'], array() === $sitechorus_result['problems'] ? 'ok (' . count( $sitechorus_result['allowed'] ) . ' allowed)' : count( $sitechorus_result['problems'] ) . ' problem(s)' );

	foreach ( array_slice( $sitechorus_result['problems'], 0, 15 ) as $sitechorus_problem ) {
		printf( "      %s\n", $sitechorus_problem );
	}
}

exit( 0 === $sitechorus_failed ? 0 : 1 );
