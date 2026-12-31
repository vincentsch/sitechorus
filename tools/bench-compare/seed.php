<?php
/**
 * Seed one lab of the comparison benchmark. Runs inside WordPress through
 * `wp eval-file`, with the lab's plugin as its argument (`plain`,
 * `sitechorus`, `polylang`, `translatepress` or `wpml`): writes the site of
 * `content.php` in English with WordPress's own functions, lets the plugin
 * make the German version its own way, caches the list of WordPress's
 * translations as a site that reaches WordPress.org has it, and writes the
 * manifest the benchmark reads to wp-content/sitechorus-bench-seed.json.
 *
 * @package SiteChorus\Tools
 */

// The site writer and its content.
require_once __DIR__ . '/site.php';

$sitechorus_bench_plugin = isset( $args[0] ) ? (string) $args[0] : '';
$sitechorus_bench_seeds  = array(
	'plain'          => 'SiteChorusBenchPlainSeed',
	'sitechorus'     => 'SiteChorusBenchSiteChorusSeed',
	'polylang'       => 'SiteChorusBenchPolylangSeed',
	'translatepress' => 'SiteChorusBenchTranslatePressSeed',
	'wpml'           => 'SiteChorusBenchWpmlSeed',
);

if ( ! isset( $sitechorus_bench_seeds[ $sitechorus_bench_plugin ] ) ) {
	WP_CLI::error( 'Name the lab\'s plugin: plain, sitechorus, polylang, translatepress or wpml.' );
}

require_once __DIR__ . '/seed-' . $sitechorus_bench_plugin . '.php';

$sitechorus_bench_manifest = call_user_func( array( $sitechorus_bench_seeds[ $sitechorus_bench_plugin ], 'build' ) );

SiteChorusBenchSite::cache_translations_list();

// What the benchmark measures, as the plugin gives the addresses.
$sitechorus_bench_manifest = array(
	'plugin' => $sitechorus_bench_plugin,
	'size'   => SiteChorusBenchContent::size(),
) + $sitechorus_bench_manifest;

file_put_contents( WP_CONTENT_DIR . '/sitechorus-bench-seed.json', (string) wp_json_encode( $sitechorus_bench_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Lab seed output.

WP_CLI::log(
	sprintf(
		'Seeded the %s lab: %d posts, %d pages, %d categories and %d tags per language, in %s.',
		$sitechorus_bench_plugin,
		$sitechorus_bench_manifest['size']['posts'],
		$sitechorus_bench_manifest['size']['pages'],
		$sitechorus_bench_manifest['size']['categories'],
		$sitechorus_bench_manifest['size']['tags'],
		implode( ' and ', array_keys( $sitechorus_bench_manifest['addresses'] ) )
	)
);
