<?php
/**
 * Seed a lab site with a Polylang site built through Polylang's own
 * functions while Polylang is active (it stays active): the small bilingual
 * site (the default), or with the argument `parity` the site shaped like the
 * first real migration. Runs inside WordPress through `wp eval-file` and
 * writes the manifest to wp-content/sitechorus-lab-seed.json.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_location = 'primary';
$sitechorus_shape    = isset( $args[0] ) && 'parity' === $args[0] ? 'parity' : 'small';

if ( 'parity' === $sitechorus_shape ) {
	require_once __DIR__ . '/polylang-parity-site.php';

	$sitechorus_manifest = SiteChorusLabPolylangParitySite::build( $sitechorus_location );
} else {
	require_once __DIR__ . '/polylang-site.php';

	$sitechorus_manifest = SiteChorusLabPolylangSite::build( $sitechorus_location );
}

file_put_contents( WP_CONTENT_DIR . '/sitechorus-lab-seed.json', (string) wp_json_encode( $sitechorus_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Lab seed output.

if ( 'parity' === $sitechorus_shape ) {
	WP_CLI::log( sprintf( 'Seeded the Polylang parity site: English (default, no prefix) and German (/de/, created first); %d posts, %d terms, %d menus.', count( $sitechorus_manifest['posts'] ), count( $sitechorus_manifest['terms'] ), count( $sitechorus_manifest['menus'] ) ) );
} else {
	WP_CLI::log( sprintf( 'Seeded the Polylang site: English (default, no prefix), German (/de/) and inactive French; %d posts, %d terms, %d menus.', count( $sitechorus_manifest['posts'] ), count( $sitechorus_manifest['terms'] ), count( $sitechorus_manifest['menus'] ) ) );
}
