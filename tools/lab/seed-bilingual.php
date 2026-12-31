<?php
/**
 * Seed a lab site with the bilingual blog. Runs inside WordPress through
 * `wp eval-file`, with the theme variant (`block` or `classic`) as its
 * argument, and writes the manifest the crawl reads to
 * wp-content/sitechorus-lab-seed.json.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_theme = isset( $args[0] ) && 'classic' === $args[0] ? 'classic' : 'block';

require_once __DIR__ . '/bilingual-site.php';

$sitechorus_manifest = SiteChorusLabBilingualSite::build( $sitechorus_theme, true );

file_put_contents( WP_CONTENT_DIR . '/sitechorus-lab-seed.json', (string) wp_json_encode( $sitechorus_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Lab seed output.

WP_CLI::log( sprintf( 'Seeded English (root), German (/de/, bases c, t, produkte) and hidden French (/fr/) for the %s theme: %d objects.', $sitechorus_theme, count( $sitechorus_manifest['ids'] ) ) );
