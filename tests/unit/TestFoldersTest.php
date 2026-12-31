<?php
/**
 * The test run's own folders in the shared temporary folder: the base is
 * the current user's alone, and a base that someone else planted, such as
 * a link to a folder of the developer's, is refused before anything in it
 * is emptied.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SiteChorus\Tests\Support\TestFolders;

final class TestFoldersTest extends TestCase {

	/**
	 * A folder of this test's own, with everything it makes.
	 *
	 * @var string
	 */
	private string $root = '';

	protected function setUp(): void {
		parent::setUp();

		$this->root = sys_get_temp_dir() . '/sitechorus-test-folders-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->root, 0700 );
	}

	protected function tearDown(): void {
		self::remove( $this->root );

		parent::tearDown();
	}

	/**
	 * Remove a folder with what it holds, never following a link.
	 *
	 * @param string $path Path.
	 */
	private static function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		chmod( $path, 0700 );

		foreach ( array_diff( (array) scandir( $path ), array( '.', '..' ) ) as $entry ) {
			self::remove( $path . '/' . $entry );
		}

		rmdir( $path );
	}

	/**
	 * A folder of the developer's with a file in its `languages` folder.
	 *
	 * @return string
	 */
	private function developer_folder(): string {
		$folder = $this->root . '/developer';
		mkdir( $folder . '/languages', 0755, true );
		file_put_contents( $folder . '/languages/notes.txt', 'Keep me.' );

		return $folder;
	}

	public function test_a_planted_link_is_refused_and_what_it_points_to_stays(): void {
		$developer = $this->developer_folder();
		$planted   = $this->root . '/sitechorus-tests-127.0.0.1-sitechorus_tests';
		symlink( $developer, $planted );

		try {
			TestFolders::own_folder( $planted );
			$this->fail( 'A link is refused.' );
		} catch ( RuntimeException $refused ) {
			$this->assertStringContainsString( 'is not a folder of the current user', $refused->getMessage() );
		}

		$this->assertFileExists( $developer . '/languages/notes.txt' );
		$this->assertSame( 0755, fileperms( $developer ) & 0777, 'Nothing was changed where it points.' );
	}

	public function test_the_test_run_empties_nothing_behind_a_planted_base_folder(): void {
		$developer = $this->developer_folder();
		$before    = array(
			'SITECHORUS_DB_HOST'       => getenv( 'SITECHORUS_DB_HOST' ),
			'SITECHORUS_TESTS_DB_NAME' => getenv( 'SITECHORUS_TESTS_DB_NAME' ),
		);

		// A database name of this test's own, so no other run's folders are near.
		putenv( 'SITECHORUS_DB_HOST=planted-' . bin2hex( random_bytes( 4 ) ) );
		putenv( 'SITECHORUS_TESTS_DB_NAME=sitechorus_tests_planted' );
		$base = dirname( TestFolders::paths()['languages'] );
		symlink( $developer, $base );

		try {
			$this->expectException( RuntimeException::class );
			TestFolders::prepare( $this->root . '/no-language-files' );
		} finally {
			unlink( $base );

			foreach ( $before as $name => $value ) {
				putenv( false === $value ? $name : $name . '=' . $value );
			}

			$this->assertFileExists( $developer . '/languages/notes.txt', 'The developer\'s folder was not emptied.' );
		}
	}

	public function test_a_new_base_folder_is_the_current_users_alone(): void {
		$folder = $this->root . '/fresh';

		TestFolders::own_folder( $folder );
		$this->assertDirectoryExists( $folder );
		$this->assertSame( 0700, fileperms( $folder ) & 0777 );

		// A base folder an earlier run made for everyone to read is taken and closed.
		chmod( $folder, 0755 );
		TestFolders::own_folder( $folder );
		clearstatcache( true, $folder );
		$this->assertSame( 0700, fileperms( $folder ) & 0777 );
	}

	public function test_without_posix_the_user_is_the_owner_of_a_file_the_process_makes(): void {
		$file = $this->root . '/mine';
		file_put_contents( $file, 'Made by this process.' );

		$this->assertSame( fileowner( $file ), TestFolders::owner_of_a_new_file() );

		if ( function_exists( 'posix_geteuid' ) ) {
			$this->assertSame( posix_geteuid(), TestFolders::owner_of_a_new_file(), 'The same user the posix extension names.' );
		}
	}

	public function test_a_file_or_a_folder_of_another_user_is_refused(): void {
		$file = $this->root . '/file';
		file_put_contents( $file, 'Not a folder.' );

		try {
			TestFolders::own_folder( $file );
			$this->fail( 'A file is refused.' );
		} catch ( RuntimeException $refused ) {
			$this->assertStringContainsString( 'is not a folder of the current user', $refused->getMessage() );
		}

		if ( ! function_exists( 'posix_geteuid' ) ) {
			$this->markTestSkipped( 'Without the posix extension the test cannot tell whether it runs as root.' );
		}

		if ( 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Every folder belongs to the user root may use.' );
		}

		$this->expectException( RuntimeException::class );
		// The root folder belongs to root, and is checked before anything would change.
		TestFolders::own_folder( '/' );
	}
}
