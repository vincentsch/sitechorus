<?php
/**
 * WordPress test suite configuration, read from the environment.
 *
 * The test suite empties this database on every run, so it must be a
 * throwaway database named sitechorus_tests*.
 *
 * @package SiteChorus\Tests
 */

$sitechorus_tests_db_name = getenv( 'SITECHORUS_TESTS_DB_NAME' ) ? getenv( 'SITECHORUS_TESTS_DB_NAME' ) : 'sitechorus_tests';

if ( 1 !== preg_match( '/^sitechorus_tests[a-z0-9_]*$/', $sitechorus_tests_db_name ) ) {
	fwrite( STDERR, "Refusing to run: the test database must be named sitechorus_tests*.\n" );
	exit( 1 );
}

$sitechorus_core_dir = getenv( 'SITECHORUS_WP_CORE_DIR' );

if ( ! is_string( $sitechorus_core_dir ) || ! is_file( $sitechorus_core_dir . '/wp-settings.php' ) ) {
	fwrite( STDERR, "SITECHORUS_WP_CORE_DIR must point to a WordPress install. Run the tests with composer run test:integration.\n" );
	exit( 1 );
}

define( 'ABSPATH', rtrim( $sitechorus_core_dir, '/' ) . '/' );
define( 'WP_DEFAULT_THEME', 'default' );
define( 'WP_DEBUG', true );

// This database's own language folder, outside the WordPress copy every
// checkout shares. Only named here: WordPress's installer subprocess reads
// this file too, so the integration bootstrap makes and empties the folder.
require_once __DIR__ . '/Support/TestFolders.php';
define( 'WP_LANG_DIR', \SiteChorus\Tests\Support\TestFolders::paths()['languages'] );

define( 'DB_NAME', $sitechorus_tests_db_name );
define( 'DB_USER', getenv( 'SITECHORUS_DB_USER' ) ? getenv( 'SITECHORUS_DB_USER' ) : 'root' );
define( 'DB_PASSWORD', getenv( 'SITECHORUS_DB_PASSWORD' ) ? getenv( 'SITECHORUS_DB_PASSWORD' ) : '' );
define( 'DB_HOST', getenv( 'SITECHORUS_DB_HOST' ) ? getenv( 'SITECHORUS_DB_HOST' ) : '127.0.0.1' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'AUTH_KEY', 'sitechorus-tests-auth-key' );
define( 'SECURE_AUTH_KEY', 'sitechorus-tests-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'sitechorus-tests-logged-in-key' );
define( 'NONCE_KEY', 'sitechorus-tests-nonce-key' );
define( 'AUTH_SALT', 'sitechorus-tests-auth-salt' );
define( 'SECURE_AUTH_SALT', 'sitechorus-tests-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'sitechorus-tests-logged-in-salt' );
define( 'NONCE_SALT', 'sitechorus-tests-nonce-salt' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test suite reads this global.

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'SiteChorus Tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WPLANG', '' );
