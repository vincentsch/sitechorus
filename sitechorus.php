<?php
/**
 * Plugin Name: SiteChorus
 * Plugin URI: https://www.sitechorus.com
 * Description: SiteChorus is a free WordPress plugin for multilingual sites.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Author: Vincent Schmalbach
 * Author URI: https://www.vincentschmalbach.com
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: sitechorus
 * Domain Path: /languages
 *
 * @package SiteChorus
 */

/*
 * Everything above the bootstrap call must stay parseable on old PHP versions,
 * so the guards below use plain functions and old array syntax only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'SITECHORUS_VERSION' ) ) {
	return;
}

define( 'SITECHORUS_VERSION', '0.1.0' );
define( 'SITECHORUS_FILE', __FILE__ );
define( 'SITECHORUS_DIR', __DIR__ );
define( 'SITECHORUS_MINIMUM_PHP', '8.2' );
define( 'SITECHORUS_MINIMUM_WORDPRESS', '6.9' );

/**
 * Remember why SiteChorus cannot start and show it as one admin notice.
 *
 * @param string $problem Which requirement failed: php, core or files.
 * @return void
 */
function sitechorus_stay_inactive( $problem ) {
	$GLOBALS['sitechorus_requirement_problem'] = $problem;

	add_action( 'admin_notices', 'sitechorus_render_requirement_notice' );
	add_action( 'network_admin_notices', 'sitechorus_render_requirement_notice' );
}

/**
 * Render the requirement notice for people who can fix it.
 *
 * @return void
 */
function sitechorus_render_requirement_notice() {
	if ( ! current_user_can( 'activate_plugins' ) || empty( $GLOBALS['sitechorus_requirement_problem'] ) ) {
		return;
	}

	$problem = $GLOBALS['sitechorus_requirement_problem'];

	if ( 'php' === $problem ) {
		$message = sprintf(
			/* translators: 1: Required PHP version, 2: PHP version the site runs on. */
			__( 'SiteChorus needs PHP %1$s or newer, but this site runs PHP %2$s. Ask your host to update PHP. SiteChorus stays switched off until then.', 'sitechorus' ),
			SITECHORUS_MINIMUM_PHP,
			PHP_VERSION
		);
	} elseif ( 'core' === $problem ) {
		$message = sprintf(
			/* translators: 1: Required WordPress version, 2: WordPress version the site runs on. */
			__( 'SiteChorus needs WordPress %1$s or newer, but this site runs WordPress %2$s. Update WordPress in Dashboard, Updates. SiteChorus stays switched off until then.', 'sitechorus' ),
			SITECHORUS_MINIMUM_WORDPRESS,
			isset( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : '?'
		);
	} else {
		$message = __( 'SiteChorus is missing some of its files. Delete the plugin and install it again from a complete download. SiteChorus stays switched off until then.', 'sitechorus' );
	}

	printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
}

if ( version_compare( PHP_VERSION, SITECHORUS_MINIMUM_PHP, '<' ) ) {
	sitechorus_stay_inactive( 'php' );
	return;
}

if ( ! isset( $GLOBALS['wp_version'] ) || version_compare( $GLOBALS['wp_version'], SITECHORUS_MINIMUM_WORDPRESS, '<' ) ) {
	sitechorus_stay_inactive( 'core' );
	return;
}

if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	sitechorus_stay_inactive( 'files' );
	return;
}

require_once __DIR__ . '/vendor/autoload.php';

SiteChorus\Plugin::boot();
