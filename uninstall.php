<?php
/**
 * Uninstall SiteChorus.
 *
 * Kept parseable on old PHP versions, like the main plugin file.
 *
 * @package SiteChorus
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.2', '<' ) || ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	return;
}

require_once __DIR__ . '/vendor/autoload.php';

SiteChorus\Runtime\Uninstaller::uninstall();
