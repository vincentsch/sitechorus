<?php
/**
 * Read Plugin Check's strict JSON output and fail on any error or warning
 * that the allowlist does not explain.
 *
 * Usage: php tools/plugin-check-report.php result.json allowlist.php
 *
 * @package SiteChorus\Tools
 */

if ( PHP_SAPI !== 'cli' || $argc < 3 ) {
	fwrite( STDERR, "Usage: php tools/plugin-check-report.php result.json allowlist.php\n" );
	exit( 2 );
}

$raw       = (string) file_get_contents( $argv[1] );
$allowlist = require $argv[2];
$start     = strpos( $raw, '[' );
$results   = false === $start ? null : json_decode( substr( $raw, $start ), true );

if ( ! is_array( $results ) ) {
	if ( false !== strpos( $raw, 'Success: Checks complete. No errors found.' ) ) {
		fwrite( STDOUT, "Plugin Check: no errors and no warnings.\n" );
		exit( 0 );
	}

	fwrite( STDERR, "Plugin Check did not produce readable results:\n" . $raw . "\n" );
	exit( 1 );
}

$failures   = array();
$suppressed = 0;

foreach ( $results as $result ) {
	$code = (string) ( $result['code'] ?? '' );
	$file = (string) ( $result['file'] ?? '' );

	foreach ( $allowlist as $allowed ) {
		if ( $allowed['code'] === $code && $allowed['file'] === $file ) {
			++$suppressed;
			continue 2;
		}
	}

	$failures[] = sprintf(
		'%s %s in %s:%d: %s',
		strtoupper( (string) ( $result['type'] ?? 'finding' ) ),
		$code,
		$file,
		(int) ( $result['line'] ?? 0 ),
		html_entity_decode( wp_strip_all_tags_for_report( (string) ( $result['message'] ?? '' ) ) )
	);
}

/**
 * Remove HTML tags from a Plugin Check message.
 *
 * @param string $text Message.
 * @return string
 */
function wp_strip_all_tags_for_report( string $text ): string {
	return trim( (string) preg_replace( '/<[^>]+>/', '', $text ) );
}

if ( array() !== $failures ) {
	fwrite( STDERR, "Plugin Check found problems:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}

fwrite( STDOUT, sprintf( "Plugin Check: no errors and no warnings (%d known false positives suppressed).\n", $suppressed ) );
