<?php
/**
 * What one lab of the comparison benchmark runs and holds, as JSON on
 * standard output. Runs inside WordPress through `wp eval-file`: the
 * WordPress, theme and plugin versions, the active plugins, the settings
 * that change what every request does (debug mode, WP-Cron, a persistent
 * object cache), and how many published posts, pages, categories and tags
 * of the site's English and German content the lab holds, counted by their
 * titles and names, whichever plugin made them.
 *
 * @package SiteChorus\Tools
 */

// The site's titles and names, to count what the lab holds.
require_once __DIR__ . '/content.php';

global $wpdb;

$sitechorus_bench_counts = array();

foreach ( array( 'en', 'de' ) as $sitechorus_bench_language ) {
	foreach ( SiteChorusBenchContent::names( $sitechorus_bench_language ) as $sitechorus_bench_type => $sitechorus_bench_names ) {
		$sitechorus_bench_list = implode( ', ', array_fill( 0, count( $sitechorus_bench_names ), '%s' ) );

		if ( 'post' === $sitechorus_bench_type || 'page' === $sitechorus_bench_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Counts on a lab site; the placeholders are built above.
			$sitechorus_bench_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_title IN ( {$sitechorus_bench_list} )", array_merge( array( $sitechorus_bench_type ), $sitechorus_bench_names ) ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Counts on a lab site; the placeholders are built above.
			$sitechorus_bench_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.name IN ( {$sitechorus_bench_list} )", array_merge( array( $sitechorus_bench_type ), $sitechorus_bench_names ) ) );
		}

		$sitechorus_bench_counts[ $sitechorus_bench_language ][ $sitechorus_bench_type ] = (int) $sitechorus_bench_count;
	}
}

if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

$sitechorus_bench_plugins = array();

foreach ( get_plugins() as $sitechorus_bench_file => $sitechorus_bench_data ) {
	if ( is_plugin_active( $sitechorus_bench_file ) ) {
		$sitechorus_bench_plugins[ dirname( $sitechorus_bench_file ) ] = array(
			'name'    => $sitechorus_bench_data['Name'],
			'version' => $sitechorus_bench_data['Version'],
		);
	}
}

$sitechorus_bench_links = get_plugins();
$sitechorus_bench_theme = wp_get_theme();

WP_CLI::line(
	(string) wp_json_encode(
		array(
			'wordpress'      => get_bloginfo( 'version' ),
			'theme'          => array(
				'name'    => $sitechorus_bench_theme->get( 'Name' ),
				'version' => $sitechorus_bench_theme->get( 'Version' ),
			),
			'active_plugins' => $sitechorus_bench_plugins,
			'sitechorus'     => isset( $sitechorus_bench_links['sitechorus/sitechorus.php'] ) ? $sitechorus_bench_links['sitechorus/sitechorus.php']['Version'] : null,
			'must_use'       => array_keys( get_mu_plugins() ),
			'debug'          => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'cron_off'       => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'object_cache'   => wp_using_ext_object_cache(),
			'permalinks'     => (string) get_option( 'permalink_structure' ),
			'counts'         => $sitechorus_bench_counts,
		),
		JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	)
);
