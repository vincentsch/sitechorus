<?php
/**
 * `wp sitechorus export`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Export\Exporter;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * The export of everything SiteChorus knows, printed or written to a file.
 */
final class ExportCommand {

	/**
	 * Seconds after its last write that a temporary file of an export
	 * counts as left by a killed command.
	 */
	public const LEFTOVER_AGE = 10 * MINUTE_IN_SECONDS;

	/**
	 * Export everything SiteChorus knows about the site as JSON.
	 *
	 * Your languages, which pages are translations of each other and where
	 * they came from, the choices you made, translated texts and settings:
	 * the same document as `GET /export` and "Download the export" in
	 * Settings → Data and privacy. Your pages, menus and images themselves
	 * are in WordPress's own export (`wp export`). Keys, passwords, the
	 * sign-ins of connected tools and people are never in it. It changes
	 * nothing.
	 *
	 * Prints the document, or with `--out` writes it to a file and prints
	 * `file` and `bytes`.
	 * Exit codes: 0 success, 1 the file cannot be written or the database
	 * did not answer in full, 2 refused.
	 *
	 * ## OPTIONS
	 *
	 * [--out=<file>]
	 * : Write the document to this file, which only its owner can then read.
	 * A file with this name is replaced once the new one is complete; if the
	 * write fails, it stays as it was. Choose a place outside the folder
	 * visitors can reach.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus export > ~/sitechorus-export.json
	 *     wp sitechorus export --out=/home/me/sitechorus-export.json
	 *     wp sitechorus export | jq '.groups | length'
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$file = $assoc_args['out'] ?? null;

		if ( '' === $file ) {
			WP_CLI::error( 'Name the file with --out=<file>, for example --out=/home/me/sitechorus-export.json.' );
		}

		Output::run(
			static function () use ( $file ): ?array {
				$json = Exporter::to_json( ( new Exporter() )->export( Actor::command_line() ) );

				if ( null === $file ) {
					WP_CLI::line( rtrim( $json, "\n" ) );
					return null;
				}

				if ( ! self::write( $file, $json ) ) {
					WP_CLI::error( sprintf( 'Cannot write the export to %s. Check the folder, its permissions and the free space.', $file ) );
				}

				return array(
					'file'  => $file,
					'bytes' => strlen( $json ),
				);
			}
		);
	}

	/**
	 * Write a file only its owner can read. The contents go to a temporary
	 * file in the same folder, which replaces a file that is there only once
	 * all of it is written; after a failure the temporary file is deleted
	 * and the file that was there stays as it was. A command that was killed
	 * cannot delete its temporary file, so the next write to the same file
	 * deletes it first, once nothing has written to it for `LEFTOVER_AGE`
	 * seconds: a temporary file exists only while a finished export is
	 * written in one go, so an older one belongs to a killed command, and a
	 * newer one to another export that is still writing.
	 *
	 * @param string $file     Path.
	 * @param string $contents Contents.
	 * @return bool Whether all of it was written.
	 */
	private static function write( string $file, string $contents ): bool {
		self::remove_leftovers( $file );

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- A file the person at the command line named; its failure is reported by the caller instead of as a PHP warning.
		$temporary = dirname( $file ) . '/.' . basename( $file ) . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$umask     = umask( 0077 );
		$handle    = @fopen( $temporary, 'xb' );
		umask( $umask );

		if ( false === $handle ) {
			return false;
		}

		$written  = @fwrite( $handle, $contents );
		$complete = @fclose( $handle ) && strlen( $contents ) === $written;

		if ( $complete && @rename( $temporary, $file ) ) {
			return true;
		}

		@unlink( $temporary );

		return false;
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Delete the temporary files a killed write to this file left in its
	 * folder: hidden files named after it with the 12 characters `write()`
	 * adds that nothing has written to for `LEFTOVER_AGE` seconds, and no
	 * other file.
	 *
	 * @param string $file Path.
	 */
	private static function remove_leftovers( string $file ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- A folder the person at the command line named; one that cannot be listed leaves nothing to delete.
		$folder = dirname( $file );
		$names  = @scandir( $folder );
		$own    = '/^\\.' . preg_quote( basename( $file ), '/' ) . '\\.[0-9a-f]{12}\\.tmp$/D';

		foreach ( false === $names ? array() : $names as $name ) {
			if ( 1 !== preg_match( $own, $name ) ) {
				continue;
			}

			$changed = @filemtime( $folder . '/' . $name );

			if ( false !== $changed && $changed <= time() - self::LEFTOVER_AGE ) {
				@unlink( $folder . '/' . $name );
			}
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
