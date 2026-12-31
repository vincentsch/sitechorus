<?php
/**
 * Every test database has its own language and uploads folders.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Tests\Support\TestFolders;
use WP_UnitTestCase;

/**
 * Two integration runs at the same time, from two checkouts or as an
 * agent's parallel shards, share the cached WordPress copy. Their language
 * and uploads folders lie outside it, one pair per database server and
 * database name, so they never write or delete each other's files.
 */
final class OwnTestFoldersTest extends WP_UnitTestCase {

	public function test_the_language_folder_lies_outside_the_shared_wordpress_copy(): void {
		$this->assertSame( TestFolders::paths()['languages'], WP_LANG_DIR );
		$this->assertStringStartsNotWith( ABSPATH, WP_LANG_DIR );
		$this->assertStringStartsNotWith( (string) realpath( ABSPATH ), (string) realpath( WP_LANG_DIR ) );
		$this->assertStringStartsWith( rtrim( sys_get_temp_dir(), '/' ) . '/sitechorus-tests-', WP_LANG_DIR );
		$database = (string) getenv( 'SITECHORUS_TESTS_DB_NAME' );
		$this->assertStringContainsString( '' === $database ? 'sitechorus_tests' : $database, WP_LANG_DIR );
		$this->assertTrue( wp_is_writable( WP_LANG_DIR ) );
	}

	public function test_the_language_folder_has_the_test_suites_own_language_files(): void {
		$this->assertContains( 'de_DE', get_available_languages(), 'German is installed on the test site, as in WordPress\'s own test data.' );
		$this->assertNotContains( 'nl_NL', get_available_languages() );
		$this->assertDirectoryDoesNotExist( WP_LANG_DIR . '/sitechorus', 'A process starts without compiled files of an earlier run.' );
	}

	public function test_uploads_are_written_outside_the_shared_wordpress_copy_at_their_usual_address(): void {
		$uploads = wp_upload_dir();

		$this->assertStringStartsWith( TestFolders::paths()['uploads'], $uploads['basedir'] );
		$this->assertStringStartsWith( TestFolders::paths()['uploads'], $uploads['path'] );
		$this->assertStringStartsNotWith( ABSPATH, $uploads['basedir'] );
		$this->assertStringStartsWith( 'http://example.org/wp-content/uploads', $uploads['baseurl'] );

		$upload = wp_upload_bits( 'own-folder.txt', null, 'A file of this run.' );

		$this->assertFalse( $upload['error'] );
		$this->assertStringStartsWith( TestFolders::paths()['uploads'], $upload['file'] );
		$this->assertStringStartsWith( 'http://example.org/wp-content/uploads/', $upload['url'] );
		wp_delete_file( $upload['file'] );
	}
}
