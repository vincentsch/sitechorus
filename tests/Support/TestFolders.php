<?php
/**
 * The language and uploads folders of one test database.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

/**
 * Every test database gets its own language folder (`WP_LANG_DIR`) and its
 * own uploads folder, outside the shared WordPress copy, in the system's
 * temporary folder and named after the database server and the database
 * name. Integration runs of two checkouts, or an agent's parallel shards,
 * therefore never write or delete each other's files.
 *
 * `tests/wp-tests-config.php` loads this file with `require_once`, because
 * WordPress's installer subprocess reads the config without an autoloader,
 * and only asks for the paths. Only the integration bootstrap prepares the
 * folders (`prepare()`), once per phpunit process.
 *
 * Their base folder lies in a folder every user of the computer may write
 * to, under a name anyone can work out, and every run empties what is
 * inside. So it is made for the current user alone (0700), and a base that
 * is a link or belongs to someone else is refused (`own_folder()`): another
 * user could have planted it to point at a folder of the developer's.
 */
final class TestFolders {

	/**
	 * The folders of the test database the environment names, with the
	 * defaults `tests/wp-tests-config.php` uses.
	 *
	 * @return array{languages:string,uploads:string}
	 */
	public static function paths(): array {
		$base = self::base();

		return array(
			'languages' => $base . '/languages',
			'uploads'   => $base . '/uploads',
		);
	}

	/**
	 * The folder both folders of the test database lie in, named after the
	 * database server and the database name.
	 *
	 * @return string
	 */
	public static function base(): string {
		$host = getenv( 'SITECHORUS_DB_HOST' );
		$name = getenv( 'SITECHORUS_TESTS_DB_NAME' );
		$host = is_string( $host ) && '' !== $host ? $host : '127.0.0.1';
		$name = is_string( $name ) && '' !== $name ? $name : 'sitechorus_tests';

		return rtrim( sys_get_temp_dir(), '/\\' ) . '/sitechorus-tests-' . self::slug( $host ) . '-' . self::slug( $name );
	}

	/**
	 * Make both folders where needed, make the language folder writable
	 * again (a run that died while a test had made it read-only leaves it
	 * so) and empty both. The language folder then gets a fresh copy of the
	 * language files WordPress's test suite ships (`$wordpress_languages`),
	 * which some tests count on, such as German being installed on the test
	 * site, but none of the files SiteChorus's tests write there. Nothing is
	 * emptied when the base folder is refused.
	 *
	 * @param string $wordpress_languages The test suite's `data/languages`.
	 * @throws \RuntimeException When a folder is refused or cannot be made.
	 */
	public static function prepare( string $wordpress_languages ): void {
		$paths = self::paths();

		self::own_folder( self::base() );

		foreach ( $paths as $folder ) {
			// Only the current user can write into the base folder, so a link in it is one of theirs; still, a link is never emptied.
			if ( is_link( $folder ) ) {
				throw new \RuntimeException( 'The test folder ' . $folder . ' is a link, so it is not emptied. Remove it, then run the tests again.' );
			}

			if ( ! is_dir( $folder ) && ! mkdir( $folder, 0755 ) && ! is_dir( $folder ) ) {
				throw new \RuntimeException( 'Could not make the test folder ' . $folder . '.' );
			}

			chmod( $folder, 0755 );
			self::empty_folder( $folder );
		}

		if ( is_dir( $wordpress_languages ) ) {
			self::copy_wordpress_files( $wordpress_languages, $paths['languages'] );
		}
	}

	/**
	 * Make a folder that only the current user may enter (0700), or take
	 * an existing one when it is a real folder of the current user, and
	 * make it so. A link, a file, or a folder of another user is refused:
	 * the tests would empty what is inside. In a temporary folder with the
	 * sticky bit, no one else can swap the folder afterwards.
	 *
	 * @param string $folder Folder.
	 * @throws \RuntimeException When the folder is refused or cannot be made.
	 */
	public static function own_folder( string $folder ): void {
		$refused = 'The test folder ' . $folder . ' is not a folder of the current user, so it is not used. It may have been planted by another user of this computer. Remove it, then run the tests again.';

		if ( is_link( $folder ) ) {
			throw new \RuntimeException( $refused );
		}

		// `mkdir()` fails for a path that exists, a link too, which is then refused below.
		if ( ! file_exists( $folder ) && ! @mkdir( $folder, 0700 ) && ! file_exists( $folder ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failure is reported below.
			throw new \RuntimeException( 'Could not make the test folder ' . $folder . '.' );
		}

		clearstatcache( true, $folder );

		if ( is_link( $folder ) || ! is_dir( $folder ) || fileowner( $folder ) !== self::user() ) {
			throw new \RuntimeException( $refused );
		}

		chmod( $folder, 0700 );
	}

	/**
	 * The ID of the user the tests run as: the effective user, or without
	 * the `posix` extension the owner of a file the process makes
	 * (`owner_of_a_new_file()`). PHP's `getmyuid()` would give the owner of
	 * the script instead, which in a container can be another user.
	 *
	 * @return int
	 */
	private static function user(): int {
		return function_exists( 'posix_geteuid' ) ? posix_geteuid() : self::owner_of_a_new_file();
	}

	/**
	 * The owner of a file this process makes in the temporary folder and
	 * removes again: the user it runs as, found without the `posix`
	 * extension.
	 *
	 * @return int
	 * @throws \RuntimeException When no file can be made there.
	 */
	public static function owner_of_a_new_file(): int {
		$file = tempnam( sys_get_temp_dir(), 'sitechorus-owner-' );

		if ( false === $file ) {
			throw new \RuntimeException( 'Could not make a file in the temporary folder to find the user the tests run as.' );
		}

		clearstatcache( true, $file );
		$owner = fileowner( $file );
		unlink( $file );

		if ( false === $owner ) {
			throw new \RuntimeException( 'Could not read the owner of ' . $file . ' to find the user the tests run as.' );
		}

		return $owner;
	}

	/**
	 * A part of a folder name: letters, digits, dots, hyphens and
	 * underscores only (`127.0.0.1:33461` becomes `127.0.0.1-33461`).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function slug( string $value ): string {
		return (string) preg_replace( '/[^A-Za-z0-9._]+/', '-', $value );
	}

	/**
	 * Delete everything inside a folder, making each folder writable first.
	 *
	 * @param string $folder Folder.
	 */
	private static function empty_folder( string $folder ): void {
		$entries = scandir( $folder );

		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$path = $folder . '/' . $entry;

			if ( is_dir( $path ) && ! is_link( $path ) ) {
				chmod( $path, 0755 );
				self::empty_folder( $path );
				rmdir( $path );
			} else {
				unlink( $path );
			}
		}
	}

	/**
	 * Copy WordPress's own test language files, leaving out SiteChorus's
	 * folder of compiled files and the language packs of the tests' theme
	 * Birkenhof, which a run with an older config may have left there.
	 *
	 * @param string $from WordPress's test language folder.
	 * @param string $to   This database's language folder.
	 */
	private static function copy_wordpress_files( string $from, string $to ): void {
		$entries = scandir( $from );

		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || 'sitechorus' === $entry || str_starts_with( $entry, 'birkenhof-' ) ) {
				continue;
			}

			$source = $from . '/' . $entry;
			$target = $to . '/' . $entry;

			if ( is_dir( $source ) ) {
				if ( ! is_dir( $target ) ) {
					mkdir( $target, 0755 );
				}

				self::copy_wordpress_files( $source, $target );
			} else {
				copy( $source, $target );
			}
		}
	}
}
