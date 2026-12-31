<?php
/**
 * Seed a lab site with the market site. Runs inside WordPress through
 * `wp eval-file`, with the theme variant (`block` or `classic`) as its
 * argument, and writes the manifest the crawl reads to
 * wp-content/sitechorus-lab-seed.json. With the arguments `seo <plugin>`
 * (`tsf`, `yoast` or `rank-math`), run after the plugin was activated, it
 * adds the plugin's settings and rewrites the manifest's expectations for
 * it.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_file = WP_CONTENT_DIR . '/sitechorus-lab-seed.json';

require_once __DIR__ . '/market-site.php';

if ( isset( $args[0] ) && 'seo' === $args[0] ) {
	$sitechorus_plugin   = (string) ( $args[1] ?? '' );
	$sitechorus_manifest = json_decode( (string) file_get_contents( $sitechorus_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Lab seed.

	if ( ! is_array( $sitechorus_manifest ) || ! isset( $sitechorus_manifest['market'] ) ) {
		WP_CLI::error( 'The market seed has not run on this lab: wp-content/sitechorus-lab-seed.json has no market section.' );
	}

	$sitechorus_manifest = SiteChorusLabMarketSite::with_seo_plugin( $sitechorus_manifest, $sitechorus_plugin );
	$sitechorus_message  = sprintf( 'Seeded %s on the market site: SEO titles and descriptions, homepage texts, the plugin\'s sitemaps per language.', $sitechorus_plugin );
} else {
	$sitechorus_theme    = isset( $args[0] ) && 'classic' === $args[0] ? 'classic' : 'block';
	$sitechorus_manifest = SiteChorusLabMarketSite::build( $sitechorus_theme );
	$sitechorus_message  = sprintf( 'Seeded German (root, market details), German (Austria) (/at/, market pages and term archives, an adapted guide, an imprint, a product and a review of its own, bases produkte and muehlenarten) and hidden German (Switzerland) (/ch/) for the %s theme: %d objects.', $sitechorus_theme, count( $sitechorus_manifest['ids'] ) );
}

file_put_contents( $sitechorus_file, (string) wp_json_encode( $sitechorus_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Lab seed output.

WP_CLI::log( $sitechorus_message );
