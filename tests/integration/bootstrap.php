<?php
/**
 * Integration test bootstrap: loads SiteChorus into the WordPress core test suite.
 *
 * @package SiteChorus\Tests
 */

use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\PolylangSite;
use SiteChorus\Tests\Support\SeoPluginSite;
use SiteChorus\Tests\Support\TestFolders;

$sitechorus_root  = dirname( __DIR__, 2 );
$sitechorus_tests = getenv( 'WP_TESTS_DIR' );

if ( ! is_string( $sitechorus_tests ) || ! is_file( $sitechorus_tests . '/includes/functions.php' ) ) {
	fwrite( STDERR, "The WordPress test suite was not found. Run the tests with composer run test:integration.\n" );
	exit( 1 );
}

require_once $sitechorus_root . '/vendor/autoload.php';

define( 'WP_TESTS_CONFIG_FILE_PATH', $sitechorus_root . '/tests/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $sitechorus_root . '/vendor/yoast/phpunit-polyfills' );

require_once $sitechorus_tests . '/includes/functions.php';

// This test database's own language and uploads folders (TestFolders), made
// and emptied before WordPress's installer starts, so every phpunit process
// starts with them as fresh as the passes of one run that share the database.
// However the suite is started (composer run test:integration, the bench, or
// phpunit called directly as parallel shards do), runs never meet there.
TestFolders::prepare( $sitechorus_tests . '/data/languages' );

// Uploads go to the same place; their addresses stay http://example.org/wp-content/uploads/….
tests_add_filter(
	'upload_dir',
	static function ( array $uploads ): array {
		$shared = WP_CONTENT_DIR . '/uploads';
		$own    = TestFolders::paths()['uploads'];

		foreach ( array( 'basedir', 'path' ) as $key ) {
			if ( is_string( $uploads[ $key ] ?? null ) && str_starts_with( $uploads[ $key ], $shared ) ) {
				$uploads[ $key ] = $own . substr( $uploads[ $key ], strlen( $shared ) );
			}
		}

		return $uploads;
	}
);

// No test may reach the network. Requests are blocked and recorded.
tests_add_filter( 'pre_http_request', array( HttpRecorder::class, 'block_and_record' ), 1, 3 );

// Action Scheduler's loopback queue runner stays off: a read of a run that waits for UnSpar would start it.
tests_add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

// Runs that wait for UnSpar never sleep in a test: the tests move the poll time instead.
tests_add_filter( 'sitechorus_runner_waits_for_polls', '__return_false' );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $sitechorus_root ): void {
		require $sitechorus_root . '/sitechorus.php';

		// The pinned Githuber MD, version 1 or 2, for the tests of Markdown posts (group githuber).
		if ( '2' === getenv( 'SITECHORUS_TEST_GITHUBER' ) ) {
			require WP_PLUGIN_DIR . '/wp-githuber-md/githuber-md.php';
		} elseif ( '1' === getenv( 'SITECHORUS_TEST_GITHUBER' ) ) {
			require WP_PLUGIN_DIR . '/wp-githuber-md-1/githuber-md.php';

			// PHP 8.4 reports the bundled Parsedown's implicitly nullable parameters
			// while compiling it. The deprecation belongs to the pinned library, so
			// load it once with deprecations not reported; every later notice counts.
			$sitechorus_level = error_reporting( error_reporting() & ~E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Test bootstrap; restored right after.
			require_once WP_PLUGIN_DIR . '/wp-githuber-md-1/vendor/erusev/parsedown/Parsedown.php';
			require_once WP_PLUGIN_DIR . '/wp-githuber-md-1/vendor/erusev/parsedown-extra/ParsedownExtra.php';
			error_reporting( $sitechorus_level ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Restores the level.
		}

		// The pinned Polylang, for the importer's fixture site (group polylang).
		if ( '1' === getenv( 'SITECHORUS_TEST_POLYLANG' ) ) {
			PolylangSite::load();
		}

		// One pinned SEO plugin, for the tests of its integration (groups tsf, yoast, rank-math).
		$sitechorus_seo = SeoPluginSite::main_file( (string) getenv( 'SITECHORUS_TEST_SEO' ) );

		if ( null !== $sitechorus_seo ) {
			SeoPluginSite::load( (string) getenv( 'SITECHORUS_TEST_SEO' ), $sitechorus_seo );
		}
	}
);

// WordPress's test bootstrap defines WP_LANG_DIR as its own data/languages,
// which every checkout shares; the config defined this database's folder
// first, so only that one warning about the second definition is dropped.
// PHP 8.5 adds to it that this will be an error in PHP 9.
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test bootstrap; restored right after.
	static fn ( int $level, string $message ): bool => E_WARNING === $level && str_starts_with( $message, 'Constant WP_LANG_DIR already defined' )
);

try {
	require $sitechorus_tests . '/includes/bootstrap.php';
} finally {
	restore_error_handler();
}
