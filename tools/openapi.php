<?php
/**
 * Writes or checks the committed OpenAPI document, the export's schema and
 * the error catalogue.
 *
 * Usage: php tools/openapi.php write|check
 *
 * The document is built from the route definitions without WordPress, so
 * the CLI repository can test against docs/openapi.json without a running
 * site. Only `servers` differs from the document a site serves. The schema
 * of the export is its `Export` component as a file of its own, for readers
 * who never call the API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

use SiteChorus\Api\ErrorCatalogue;
use SiteChorus\Api\ExportSchemas;
use SiteChorus\Api\OpenApi;

require dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * Write the generated files, or check that the committed ones are current.
 *
 * @param string $root Repository root.
 * @param bool   $write Whether to write instead of check.
 * @return int Exit code.
 */
function sitechorus_openapi_files( string $root, bool $write ): int {
	if ( ! preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( $root . '/sitechorus.php' ), $match ) ) {
		fwrite( STDERR, "Could not read the plugin version from sitechorus.php.\n" );
		return 1;
	}

	$files = array(
		'docs/openapi.json'            => OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), $match[1] ) ),
		'docs/export-schema.json'      => OpenApi::to_json( ExportSchemas::standalone( $match[1] ) ),
		'docs/developer/api-errors.md' => ErrorCatalogue::markdown(),
	);
	$stale = array();

	foreach ( $files as $file => $contents ) {
		$target = $root . '/' . $file;

		if ( $write ) {
			if ( ! is_dir( dirname( $target ) ) ) {
				mkdir( dirname( $target ), 0777, true );
			}
			file_put_contents( $target, $contents );
			echo 'Wrote ' . $file . "\n";
		} elseif ( ! is_file( $target ) || file_get_contents( $target ) !== $contents ) {
			$stale[] = $file;
		}
	}

	if ( array() !== $stale ) {
		fwrite( STDERR, 'Out of date: ' . implode( ', ', $stale ) . ". Run composer run openapi and commit the result.\n" );
		return 1;
	}

	if ( ! $write ) {
		echo "docs/openapi.json, docs/export-schema.json and docs/developer/api-errors.md are current.\n";
	}

	return 0;
}

exit( sitechorus_openapi_files( dirname( __DIR__ ), 'write' === ( $argv[1] ?? 'check' ) ) );
