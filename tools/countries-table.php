<?php
/**
 * Generates and checks the bundled tables of countries and currencies.
 *
 * Usage: php tools/countries-table.php generate|check
 *
 * `generate` writes data/countries.php and data/currencies.php from the
 * Unicode CLDR data that PHP's intl extension carries. It runs once, and
 * again when ISO adds or retires a code; read the diff before committing.
 *
 * - Countries: every ISO 3166-1 alpha-2 code, which is CLDR's regular
 *   two-letter regions without the codes CLDR uses that ISO 3166-1 does
 *   not assign (NOT_ISO below), with the English name and the usual
 *   currency: the first currency CLDR lists for the country that is in use
 *   and legal tender, or null where there is none (Antarctica).
 * - Currencies: every ISO 4217 currency a country of the table uses today
 *   (legal tender or not, so funds codes such as CHE are in), with its
 *   English name. Not the codes for precious metals, units of account,
 *   testing or "no currency", which no country uses.
 * - English names come from CLDR, with the short or variant name where the
 *   standard one carries a separator or an addition ("Congo (DRC)", "Hong
 *   Kong") and "and" for "&".
 * - CHANGES below are what happened after the CLDR version the generator
 *   was first run with (CLDR 44.1); a newer CLDR that knows them gives the
 *   same tables.
 *
 * `check` checks both files without intl: their guard, codes, order and
 * names, and that every country's currency is in the currencies table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

// The data files refuse to load outside WordPress unless ABSPATH is set.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/**
 * Two-letter regions CLDR treats as regular that ISO 3166-1 does not assign:
 * exceptional reservations (AC, CP, CQ, DG, EA, IC, TA) and the
 * user-assigned XK.
 */
const SITECHORUS_COUNTRIES_NOT_ISO = array( 'AC', 'CP', 'CQ', 'DG', 'EA', 'IC', 'TA', 'XK' );

/**
 * Where the English name comes from another CLDR form than the standard one.
 */
const SITECHORUS_COUNTRIES_NAME_FORMS = array(
	'CD' => 'Countries%variant',
	'CG' => 'Countries%variant',
	'HK' => 'Countries%short',
	'MO' => 'Countries%short',
	'PS' => 'Countries%short',
);

/**
 * What happened after CLDR 44.1.
 *
 * - `usual`: a country's usual currency now. Bulgaria adopted the euro on
 *   1 January 2026; the Caribbean guilder replaced the Netherlands Antillean
 *   guilder in Curaçao and Sint Maarten on 31 March 2025.
 * - `added`: currencies ISO 4217 added since, with their English names. The
 *   Zimbabwe Gold has circulated next to the US dollar since 2024.
 * - `retired`: currencies no country uses any more.
 * - `used`: further currencies in use, by country.
 */
const SITECHORUS_COUNTRIES_CHANGES = array(
	'usual'   => array(
		'BG' => 'EUR',
		'CW' => 'XCG',
		'SX' => 'XCG',
	),
	'added'   => array(
		'XCG' => 'Caribbean Guilder',
		'ZWG' => 'Zimbabwean Gold',
	),
	'retired' => array( 'ANG', 'BGN' ),
	'used'    => array(
		'ZW' => array( 'ZWG' ),
	),
);

/**
 * A child of a resource bundle, or null.
 *
 * @param mixed      $bundle Bundle.
 * @param string|int $key Key or index.
 * @return mixed
 */
function sitechorus_countries_get( mixed $bundle, string|int $key ): mixed {
	return $bundle instanceof ResourceBundle ? $bundle->get( $key ) : null;
}

/**
 * The entries of a resource bundle table or array.
 *
 * @param mixed $bundle Bundle.
 * @return array<string|int,mixed>
 */
function sitechorus_countries_entries( mixed $bundle ): array {
	$entries = array();

	if ( $bundle instanceof ResourceBundle ) {
		foreach ( $bundle as $key => $value ) {
			$entries[ $key ] = $value;
		}
	}

	return $entries;
}

/**
 * Expand CLDR's code ranges: `AC~G` is AC, AD, AE, AF, AG.
 *
 * @param string $range A code or a range.
 * @return list<string>
 */
function sitechorus_countries_expand( string $range ): array {
	if ( ! str_contains( $range, '~' ) ) {
		return array( $range );
	}

	list( $start, $end ) = explode( '~', $range, 2 );
	$prefix              = substr( $start, 0, -1 );
	$last                = ord( $end );
	$codes               = array();

	for ( $letter = ord( substr( $start, -1 ) ); $letter <= $last; $letter++ ) {
		$codes[] = $prefix . chr( $letter );
	}

	return $codes;
}

/**
 * The ISO 4217 currencies CLDR says a country uses today, and the usual one:
 * the first of them that is legal tender.
 *
 * @param mixed                   $entries The country's CLDR currency entries.
 * @param array<string|int,mixed> $iso     ISO 4217 numeric codes by code.
 * @return array{usual:string|null,used:list<string>}
 */
function sitechorus_countries_in_use( mixed $entries, array $iso ): array {
	$usual = null;
	$used  = array();

	foreach ( sitechorus_countries_entries( $entries ) as $entry ) {
		$id = sitechorus_countries_get( $entry, 'id' );

		// Ended, not in ISO 4217 (CNH), or "no currency" (Antarctica).
		if ( ! is_string( $id ) || null !== sitechorus_countries_get( $entry, 'to' ) || ! isset( $iso[ $id ] ) || 'XXX' === $id ) {
			continue;
		}

		$used[] = $id;

		if ( null === $usual && 'false' !== sitechorus_countries_get( $entry, 'tender' ) ) {
			$usual = $id;
		}
	}

	return array(
		'usual' => $usual,
		'used'  => $used,
	);
}

/**
 * An English name in the plain words of the admin.
 *
 * @param string $name CLDR's name.
 * @return string
 */
function sitechorus_countries_plain( string $name ): string {
	return trim( str_replace( ' & ', ' and ', $name ) );
}

/**
 * Build both tables from CLDR.
 *
 * @return array{countries:array<string,array{name:string,currency:string|null}>,currencies:array<string,string>,cldr:string}
 */
function sitechorus_countries_build(): array {
	$supplemental = ResourceBundle::create( 'supplementalData', 'ICUDATA', false );
	$currency_map = sitechorus_countries_get( ResourceBundle::create( 'supplementalData', 'ICUDATA-curr', false ), 'CurrencyMap' );
	$numeric      = sitechorus_countries_entries( sitechorus_countries_get( ResourceBundle::create( 'currencyNumericCodes', 'ICUDATA', false ), 'codeMap' ) );
	$regions      = ResourceBundle::create( 'en', 'ICUDATA-region' );
	$names        = sitechorus_countries_get( ResourceBundle::create( 'en', 'ICUDATA-curr' ), 'Currencies' );
	$regular      = sitechorus_countries_get( sitechorus_countries_get( sitechorus_countries_get( $supplemental, 'idValidity' ), 'region' ), 'regular' );
	$codes        = array();

	foreach ( sitechorus_countries_entries( $regular ) as $range ) {
		foreach ( sitechorus_countries_expand( (string) $range ) as $code ) {
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $code ) && ! in_array( $code, SITECHORUS_COUNTRIES_NOT_ISO, true ) ) {
				$codes[] = $code;
			}
		}
	}

	sort( $codes );

	$countries = array();
	$used      = array();

	foreach ( $codes as $code ) {
		$form = SITECHORUS_COUNTRIES_NAME_FORMS[ $code ] ?? 'Countries';
		$name = sitechorus_countries_get( sitechorus_countries_get( $regions, $form ), $code );

		if ( ! is_string( $name ) || '' === $name ) {
			throw new RuntimeException( 'CLDR has no English name for ' . $code . '.' );
		}

		$in_use = sitechorus_countries_in_use( sitechorus_countries_get( $currency_map, $code ), $numeric );
		$usual  = SITECHORUS_COUNTRIES_CHANGES['usual'][ $code ] ?? $in_use['usual'];

		foreach ( array_merge( $in_use['used'], SITECHORUS_COUNTRIES_CHANGES['used'][ $code ] ?? array(), (array) $usual ) as $id ) {
			$used[ $id ] = true;
		}

		$countries[ $code ] = array(
			'name'     => sitechorus_countries_plain( $name ),
			'currency' => $usual,
		);
	}

	$currencies = array();

	foreach ( array_keys( $used ) as $id ) {
		if ( in_array( $id, SITECHORUS_COUNTRIES_CHANGES['retired'], true ) ) {
			continue;
		}

		$name = sitechorus_countries_get( sitechorus_countries_get( $names, $id ), 1 );
		$name = is_string( $name ) && '' !== $name ? $name : ( SITECHORUS_COUNTRIES_CHANGES['added'][ $id ] ?? '' );

		if ( '' === $name ) {
			throw new RuntimeException( 'CLDR has no English name for the currency ' . $id . '.' );
		}

		$currencies[ $id ] = sitechorus_countries_plain( $name );
	}

	ksort( $currencies );

	return array(
		'countries'  => $countries,
		'currencies' => $currencies,
		'cldr'       => (string) sitechorus_countries_get( $supplemental, 'cldrVersion' ),
	);
}

/**
 * A PHP single-quoted string.
 *
 * @param string $text Text.
 * @return string
 */
function sitechorus_countries_quote( string $text ): string {
	return "'" . addcslashes( $text, "'\\" ) . "'";
}

/**
 * The source of a data file.
 *
 * @param string   $summary First line of the doc comment.
 * @param string[] $lines   Further lines of the doc comment.
 * @param string[] $rows    The returned array's rows, one string each.
 * @return string
 */
function sitechorus_countries_file( string $summary, array $lines, array $rows ): string {
	$comment = ' * ' . $summary . "\n *\n";

	foreach ( $lines as $line ) {
		$comment .= rtrim( ' * ' . $line ) . "\n";
	}

	return "<?php\n/**\n" . $comment . " *\n * @package SiteChorus\n */\n\ndefined( 'ABSPATH' ) || exit;\n\nreturn array(\n" . implode( '', $rows ) . ");\n";
}

/**
 * Write both data files.
 *
 * @param string $root Repository root.
 * @return string What was written.
 */
function sitechorus_countries_generate( string $root ): string {
	if ( ! class_exists( 'ResourceBundle' ) ) {
		throw new RuntimeException( 'Generating the tables needs PHP\'s intl extension.' );
	}

	$tables = sitechorus_countries_build();
	$source = array(
		'',
		'Generated by `php tools/countries-table.php generate` from Unicode',
		'CLDR ' . $tables['cldr'] . ', with the changes since that the tool lists. Check',
		'changes with `php tools/countries-table.php check`.',
	);
	$rows   = array();

	foreach ( $tables['countries'] as $code => $country ) {
		$rows[] = "\t'" . $code . "' => array(\n\t\t'name'     => " . sitechorus_countries_quote( $country['name'] ) . ",\n\t\t'currency' => " . ( null === $country['currency'] ? 'null' : "'" . $country['currency'] . "'" ) . ",\n\t),\n";
	}

	file_put_contents(
		$root . '/data/countries.php',
		sitechorus_countries_file(
			'The countries SiteChorus knows for market details.',
			array(
				'One row per ISO 3166-1 alpha-2 code, ordered by code: the English name',
				'and the country\'s usual currency (an ISO 4217 code of',
				'data/currencies.php, or null where the country has none of its own).',
				'Admin screens name countries in the admin\'s language where PHP\'s intl',
				'extension can, else with these names (Markets\Countries).',
				...$source,
			),
			$rows
		)
	);

	$rows = array();

	foreach ( $tables['currencies'] as $code => $name ) {
		$rows[] = "\t'" . $code . "' => " . sitechorus_countries_quote( $name ) . ",\n";
	}

	file_put_contents(
		$root . '/data/currencies.php',
		sitechorus_countries_file(
			'The currencies SiteChorus knows for market details.',
			array(
				'One row per ISO 4217 code a country uses today, ordered by code, with',
				'its English name. Funds codes such as CHE are in; the codes for',
				'precious metals, units of account, testing and "no currency" are not.',
				'Admin screens name currencies in the admin\'s language where PHP\'s',
				'intl extension can, else with these names (Markets\Countries).',
				...$source,
			),
			$rows
		)
	);

	return 'Wrote data/countries.php (' . count( $tables['countries'] ) . ' countries) and data/currencies.php (' . count( $tables['currencies'] ) . ' currencies) from Unicode CLDR ' . $tables['cldr'] . '.';
}

/**
 * Check a table's keys and names.
 *
 * @param string $file    File name, for messages.
 * @param mixed  $table   What the file returned.
 * @param string $pattern Pattern of the keys.
 * @return list<string> Problems found.
 */
function sitechorus_countries_key_problems( string $file, mixed $table, string $pattern ): array {
	if ( ! is_array( $table ) || array() === $table ) {
		return array( $file . ' must return a non-empty array.' );
	}

	$problems = array();
	$keys     = array_map( 'strval', array_keys( $table ) );
	$sorted   = $keys;

	sort( $sorted, SORT_STRING );

	foreach ( $keys as $key ) {
		if ( 1 !== preg_match( $pattern, $key ) ) {
			$problems[] = $file . ': ' . $key . ' is not a code of the right form.';
		}
	}

	if ( $sorted !== $keys ) {
		$problems[] = $file . ' must be ordered by code.';
	}

	return $problems;
}

/**
 * Check both data files.
 *
 * @param string $root Repository root.
 * @return array{problems:list<string>,countries:int,currencies:int}
 */
function sitechorus_countries_check( string $root ): array {
	$problems = array();

	foreach ( array( 'countries', 'currencies' ) as $name ) {
		$text = (string) file_get_contents( $root . '/data/' . $name . '.php' );

		if ( ! str_contains( $text, "\ndefined( 'ABSPATH' ) || exit;\n" ) ) {
			$problems[] = 'data/' . $name . '.php must start with the ABSPATH guard.';
		}
	}

	$countries  = require $root . '/data/countries.php';
	$currencies = require $root . '/data/currencies.php';
	$problems   = array_merge(
		$problems,
		sitechorus_countries_key_problems( 'data/countries.php', $countries, '/^[A-Z]{2}$/' ),
		sitechorus_countries_key_problems( 'data/currencies.php', $currencies, '/^[A-Z]{3}$/' )
	);

	if ( ! is_array( $countries ) || ! is_array( $currencies ) ) {
		return array(
			'problems'   => $problems,
			'countries'  => 0,
			'currencies' => 0,
		);
	}

	foreach ( $currencies as $code => $name ) {
		if ( ! is_string( $name ) || '' === $name || trim( $name ) !== $name ) {
			$problems[] = 'data/currencies.php: ' . $code . ' needs a name.';
		}
	}

	foreach ( $countries as $code => $row ) {
		if ( ! is_array( $row ) || array( 'name', 'currency' ) !== array_keys( $row ) ) {
			$problems[] = 'data/countries.php: ' . $code . ' must have exactly the keys name and currency, in that order.';
			continue;
		}
		if ( ! is_string( $row['name'] ) || '' === $row['name'] || trim( $row['name'] ) !== $row['name'] ) {
			$problems[] = 'data/countries.php: ' . $code . ' needs a name.';
		}
		if ( null !== $row['currency'] && ( ! is_string( $row['currency'] ) || ! isset( $currencies[ $row['currency'] ] ) ) ) {
			$problems[] = 'data/countries.php: the currency of ' . $code . ' is not in data/currencies.php.';
		}
	}

	return array(
		'problems'   => $problems,
		'countries'  => count( $countries ),
		'currencies' => count( $currencies ),
	);
}

$sitechorus_root = dirname( __DIR__ );
$sitechorus_mode = $argv[1] ?? '';

if ( 'generate' === $sitechorus_mode ) {
	try {
		echo sitechorus_countries_generate( $sitechorus_root ) . "\n";
	} catch ( RuntimeException $sitechorus_error ) {
		fwrite( STDERR, $sitechorus_error->getMessage() . "\n" );
		exit( 1 );
	}
	exit( 0 );
}

if ( 'check' !== $sitechorus_mode ) {
	fwrite( STDERR, "Usage: php tools/countries-table.php generate|check\n" );
	exit( 1 );
}

$sitechorus_result = sitechorus_countries_check( $sitechorus_root );

if ( array() !== $sitechorus_result['problems'] ) {
	fwrite( STDERR, "Countries table problems:\n- " . implode( "\n- ", $sitechorus_result['problems'] ) . "\n" );
	exit( 1 );
}

echo 'Countries table: ' . $sitechorus_result['countries'] . ' countries and ' . $sitechorus_result['currencies'] . " currencies, ok.\n";
