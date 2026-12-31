<?php
/**
 * Router for PHP's built-in server: serves existing files directly and sends
 * everything else to WordPress, so pretty permalinks work in lab sites.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_path = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs before WordPress loads.
$sitechorus_file = $_SERVER['DOCUMENT_ROOT'] . $sitechorus_path;

if ( '/' !== $sitechorus_path && ( is_file( $sitechorus_file ) || is_file( rtrim( $sitechorus_file, '/' ) . '/index.php' ) ) ) {
	return false;
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';

require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
