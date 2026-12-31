<?php
/**
 * Write the parity report from the results of compare.php and
 * lab-checks.php.
 *
 * Usage: php tools/lab/parity/report.php <report-dir> <result.json>...
 *
 * Writes <report-dir>/report.json and a readable <report-dir>/report.md:
 * one line per parity item with pass or fail and the evidence of the
 * checks that prove it, then every check with its problems. Exits with 1
 * when an item failed or has no check.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Command-line output.

if ( ! isset( $argv[2] ) ) {
	fwrite( STDERR, "Usage: php report.php <report-dir> <result.json>...\n" );
	exit( 1 );
}

$sitechorus_items = array(
	'1'     => 'English unprefixed, German at /de/, language read early, German locale',
	'2'     => 'Translation groups for pages, posts, categories and tags',
	'3'     => 'Every current address, the posts pages, bases, same slugs, feeds, wrong-prefix redirect',
	'4'     => 'Query filtering by language, lang arguments, suppress_filters false',
	'5'     => 'The pll_* functions',
	'6'     => 'Per-language menus keeping their item IDs',
	'7'     => 'The switcher menu item',
	'8'     => 'Site title and tagline per language, in bloginfo() and The SEO Framework',
	'9'     => 'Show in languages, the other-version link and child pages in the current language',
	'10'    => 'hreflang for translated objects, nothing for untranslated ones',
	'11'    => 'The SEO Framework: sitemaps, robots.txt, head output',
	'12'    => 'Admin: Classic Editor box, term screens, list filters, new posts in English',
	'13'    => 'No browser-language redirect, no cookie for anonymous visitors',
	'14'    => 'The Polylang importer: dry run, verification, going back',
	'15'    => 'Coexistence with LiveCanvas, Classic Editor, Redirection, Githuber MD, Contact Form 7',
	'fixed' => 'Fixed by the move: x-default, og:locale:alternate, the German home title',
	'all'   => 'No other difference',
);

$sitechorus_checks = array();

foreach ( array_slice( $argv, 2 ) as $sitechorus_file ) {
	$sitechorus_stage = basename( $sitechorus_file, '.json' );
	$sitechorus_read  = is_readable( $sitechorus_file ) ? json_decode( (string) file_get_contents( $sitechorus_file ), true ) : null;

	if ( ! is_array( $sitechorus_read ) ) {
		$sitechorus_checks[ $sitechorus_stage ] = array(
			'items'    => array( 'all' ),
			'reuse'    => 'lab',
			'evidence' => '',
			'problems' => array( 'The step wrote no results: ' . $sitechorus_file ),
			'allowed'  => array(),
			'stage'    => $sitechorus_stage,
		);
		continue;
	}

	foreach ( $sitechorus_read as $sitechorus_name => $sitechorus_result ) {
		$sitechorus_key                       = 'going-back' === $sitechorus_stage ? 'going-back: ' . $sitechorus_name : (string) $sitechorus_name;
		$sitechorus_result['stage']           = $sitechorus_stage;
		$sitechorus_checks[ $sitechorus_key ] = $sitechorus_result;

		if ( 'going-back' === $sitechorus_stage ) {
			// Going back proves the importer's promise, whatever the field.
			$sitechorus_checks[ $sitechorus_key ]['items'] = array( '14' );
			$sitechorus_checks[ $sitechorus_key ]['reuse'] = 'lab';
		}
	}
}//end foreach

$sitechorus_report = array(
	'passed' => true,
	'items'  => array(),
	'checks' => $sitechorus_checks,
);

foreach ( $sitechorus_items as $sitechorus_item => $sitechorus_title ) {
	$sitechorus_names    = array();
	$sitechorus_passed   = true;
	$sitechorus_evidence = array();

	foreach ( $sitechorus_checks as $sitechorus_name => $sitechorus_check ) {
		if ( in_array( (string) $sitechorus_item, $sitechorus_check['items'], true ) ) {
			$sitechorus_names[]    = $sitechorus_name;
			$sitechorus_passed     = $sitechorus_passed && array() === $sitechorus_check['problems'];
			$sitechorus_evidence[] = $sitechorus_name . ': ' . ( array() === $sitechorus_check['problems'] ? $sitechorus_check['evidence'] : count( $sitechorus_check['problems'] ) . ' problem(s)' );
		}
	}

	$sitechorus_passed                              = $sitechorus_passed && array() !== $sitechorus_names;
	$sitechorus_report['passed']                    = $sitechorus_report['passed'] && $sitechorus_passed;
	$sitechorus_report['items'][ $sitechorus_item ] = array(
		'title'    => $sitechorus_title,
		'passed'   => $sitechorus_passed,
		'checks'   => $sitechorus_names,
		'evidence' => $sitechorus_evidence,
	);
}//end foreach

foreach ( $sitechorus_checks as $sitechorus_check ) {
	$sitechorus_report['passed'] = $sitechorus_report['passed'] && array() === $sitechorus_check['problems'];
}

$sitechorus_dir = rtrim( $argv[1], '/' );
file_put_contents( $sitechorus_dir . '/report.json', (string) json_encode( $sitechorus_report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

$sitechorus_md  = "# Parity report\n\n";
$sitechorus_md .= ( $sitechorus_report['passed'] ? 'Every parity item passed.' : 'Some parity items failed.' ) . "\n\n";

foreach ( $sitechorus_report['items'] as $sitechorus_item => $sitechorus_entry ) {
	$sitechorus_md .= sprintf( "- %s %s. %s: %s\n", $sitechorus_entry['passed'] ? 'PASS' : 'FAIL', $sitechorus_item, $sitechorus_entry['title'], array() === $sitechorus_entry['evidence'] ? 'no check' : implode( '; ', $sitechorus_entry['evidence'] ) );
}

$sitechorus_md .= "\n## Checks\n\n| Check | Reusable on a real site | Result | Evidence |\n| --- | --- | --- | --- |\n";

foreach ( $sitechorus_checks as $sitechorus_name => $sitechorus_check ) {
	$sitechorus_md .= sprintf( "| %s | %s | %s | %s |\n", $sitechorus_name, 'http' === $sitechorus_check['reuse'] ? 'yes, HTTP only' : 'no, lab only', array() === $sitechorus_check['problems'] ? 'pass' : 'fail', str_replace( '|', '\\|', $sitechorus_check['evidence'] ) );
}

foreach ( $sitechorus_checks as $sitechorus_name => $sitechorus_check ) {
	if ( array() !== $sitechorus_check['problems'] ) {
		$sitechorus_md .= "\n### Problems: " . $sitechorus_name . "\n\n";

		foreach ( array_slice( $sitechorus_check['problems'], 0, 50 ) as $sitechorus_problem ) {
			$sitechorus_md .= '- ' . str_replace( "\n", ' ', $sitechorus_problem ) . "\n";
		}
	}
}

file_put_contents( $sitechorus_dir . '/report.md', $sitechorus_md );

foreach ( $sitechorus_report['items'] as $sitechorus_item => $sitechorus_entry ) {
	printf( "  %-4s %-6s %s\n", $sitechorus_entry['passed'] ? 'pass' : 'FAIL', $sitechorus_item, $sitechorus_entry['title'] );
}

exit( $sitechorus_report['passed'] ? 0 : 1 );
