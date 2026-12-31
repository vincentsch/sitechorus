<?php
/**
 * Checks the bundled languages table.
 *
 * Usage: php tools/languages-table.php check
 *
 * Checks every row of data/languages.php, that each flag exists in
 * assets/flags/, and that data/language-names.php has the same tags in the
 * same order with the same English names. The names file is read as text,
 * because its gettext calls need WordPress.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

/**
 * Check one row of the languages table.
 *
 * @param string   $root Repository root.
 * @param mixed    $row The row.
 * @param int      $number Row number, counted from 1.
 * @param string[] $tags Tags of the rows before this one.
 * @return list<string> Problems found in the row.
 */
function sitechorus_languages_table_row_problems( string $root, mixed $row, int $number, array $tags ): array {
	$keys  = array( 'tag', 'name', 'native_name', 'direction', 'locale', 'flag' );
	$label = 'Row ' . $number;

	if ( ! is_array( $row ) || array_keys( $row ) !== $keys ) {
		return array( $label . ' must have exactly the keys ' . implode( ', ', $keys ) . ', in that order.' );
	}

	foreach ( $row as $key => $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return array( $label . ': ' . $key . ' must be a non-empty string.' );
		}
	}

	$label    = $label . ' (' . $row['tag'] . ')';
	$problems = array();

	if ( ! preg_match( '/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $row['tag'] ) ) {
		$problems[] = $label . ': the tag is not a supported language tag.';
	}
	if ( in_array( $row['tag'], $tags, true ) ) {
		$problems[] = $label . ': the tag appears more than once.';
	}
	if ( ! in_array( $row['direction'], array( 'ltr', 'rtl' ), true ) ) {
		$problems[] = $label . ': the direction must be ltr or rtl.';
	}
	if ( ! preg_match( '/^[a-z0-9-]+$/', $row['flag'] ) || ! is_file( $root . '/assets/flags/' . $row['flag'] . '.svg' ) ) {
		$problems[] = $label . ': assets/flags/' . $row['flag'] . '.svg does not exist.';
	}

	return $problems;
}

// The data files refuse to load outside WordPress unless ABSPATH is set.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/**
 * Check the languages table, its names file and the flag set.
 *
 * @param string $root Repository root.
 * @return list<string> Problems found, empty when everything is fine.
 */
function sitechorus_languages_table_problems( string $root ): array {
	$problems = array();
	$rows     = require $root . '/data/languages.php';

	if ( ! is_array( $rows ) || ! array_is_list( $rows ) || array() === $rows ) {
		return array( 'data/languages.php must return a non-empty list of rows.' );
	}

	$tags  = array();
	$names = array();

	foreach ( $rows as $index => $row ) {
		$problems = array_merge( $problems, sitechorus_languages_table_row_problems( $root, $row, $index + 1, $tags ) );
		$tags[]   = is_array( $row ) && is_string( $row['tag'] ?? null ) ? $row['tag'] : '';
		$names[]  = is_array( $row ) && is_string( $row['name'] ?? null ) ? $row['name'] : '';
	}

	$source = (string) file_get_contents( $root . '/data/language-names.php' );
	preg_match_all( "/^\t'([^']+)'\s*=>\s*_x\(\s*'((?:[^'\\\\]|\\\\.)*)',\s*'language name',\s*'sitechorus'\s*\),$/m", $source, $matches );
	$name_tags  = $matches[1];
	$name_texts = array_map( 'stripslashes', $matches[2] );
	$entries    = preg_match_all( '/=>/', $source );

	if ( count( $name_tags ) !== $entries ) {
		$problems[] = 'data/language-names.php has entries that are not of the form \'tag\' => _x( \'Name\', \'language name\', \'sitechorus\' ),';
	}
	if ( $name_tags !== $tags ) {
		$problems[] = 'data/language-names.php must have the tags of data/languages.php, in the same order.';
	} elseif ( $name_texts !== $names ) {
		foreach ( $tags as $index => $tag ) {
			if ( $name_texts[ $index ] !== $names[ $index ] ) {
				$problems[] = 'data/language-names.php names ' . $tag . ' "' . $name_texts[ $index ] . '", data/languages.php "' . $names[ $index ] . '".';
			}
		}
	}

	return $problems;
}

if ( 'check' !== ( $argv[1] ?? '' ) ) {
	fwrite( STDERR, "Usage: php tools/languages-table.php check\n" );
	exit( 1 );
}

$sitechorus_root     = dirname( __DIR__ );
$sitechorus_problems = sitechorus_languages_table_problems( $sitechorus_root );

if ( array() !== $sitechorus_problems ) {
	fwrite( STDERR, "Languages table problems:\n- " . implode( "\n- ", $sitechorus_problems ) . "\n" );
	exit( 1 );
}

echo 'Languages table: ' . count( require $sitechorus_root . '/data/languages.php' ) . " languages, ok.\n";
