<?php
/**
 * Schema step: each site's compiled translation files in a folder of its own.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Editions\EditionValidator;
use SiteChorus\Strings\Compiler;

/**
 * Moves the compiled files of the string catalogue into the site's own
 * folder, `wp-content/languages/sitechorus/<table prefix>/`
 * (`Strings\Compiler::directory()`). Before, the files were in
 * `…/sitechorus/<edition>/` (on a network `…/sitechorus/site-<ID>/<edition>/`),
 * which every site of a code root that serves several sites shared.
 *
 * Changes no table. The files are first written again from the catalogue
 * into the site's folder, so the edition's pages keep their texts without
 * anyone opening Strings. Only when every file could be written are the old
 * ones removed: exactly the files the site's list
 * (`sitechorus_strings_files`) names, and the folders this leaves empty.
 * Nothing else there is touched, since other sites of the code root may
 * keep their files in the same place. When the folder cannot be written,
 * the old files stay, and the pending mark (`sitechorus_strings_pending`)
 * has the files written as soon as it can be.
 */
final class StringsSiteFolderMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 */
	private const VERSION = 10;

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return self::VERSION;
	}

	/**
	 * No table changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array();
	}

	/**
	 * Write the site's files into its own folder, then remove the ones the
	 * list names from the old place.
	 */
	public function setup(): void {
		// The list as it was, naming the files in the old place; compiling writes the new one.
		$listed = Compiler::listed();

		// A site without files, such as a new one, gets no folder.
		if ( array() === $listed && ! Compiler::is_pending() ) {
			return;
		}

		if ( ( new Compiler() )->compile() ) {
			self::remove_from_old_place( $listed );
		}
	}

	/**
	 * Remove the files of a site that never moved them, as uninstalling
	 * does for a site that was not updated while SiteChorus was active:
	 * before this schema version, the site's list names the files in the
	 * old place.
	 */
	public static function remove_files_not_moved(): void {
		$stored = ( new SchemaManager() )->stored_version();

		if ( null !== $stored && $stored < self::VERSION ) {
			self::remove_from_old_place( Compiler::listed() );
		}
	}

	/**
	 * Remove from the old place the files a list names, and the folders
	 * this leaves empty. Nothing else there is touched.
	 *
	 * @param array<string,list<string>> $listed Domains by edition.
	 */
	private static function remove_from_old_place( array $listed ): void {
		$old = Compiler::base_directory() . ( is_multisite() ? '/site-' . get_current_blog_id() : '' );

		foreach ( $listed as $edition => $domains ) {
			if ( ! EditionValidator::is_valid_id( $edition ) ) {
				continue;
			}

			foreach ( $domains as $domain ) {
				$file = $old . '/' . $edition . '/' . $domain . '.l10n.php';

				if ( Compiler::valid_domain( $domain ) && is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the edition's old folder only when it is empty; failing is fine.
			@rmdir( $old . '/' . $edition );
		}

		if ( is_multisite() ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the site's old folder only when it is empty; failing is fine.
			@rmdir( $old );
		}
	}
}
