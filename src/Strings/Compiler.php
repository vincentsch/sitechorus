<?php
/**
 * Compiled translation files of the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use SiteChorus\Editions\EditionRegistry;

/**
 * Writes the catalogue's translations (by people, runs and imports; never
 * the language packs' own) into one file per edition and text domain:
 * `wp-content/languages/sitechorus/<site>/<edition>/<domain>.l10n.php`,
 * in WordPress's `.l10n.php` format, so `Strings\Loader` can hand it to
 * WordPress before the language pack. `<site>` is the site's table prefix
 * without its trailing underscore (`directory()`), so every site of a
 * network or of a code root that serves several sites keeps its files in a
 * folder of its own.
 *
 * Files are written with `var_export()` into a temporary file that is then
 * renamed over the old one, so a request never reads half a file, and
 * nothing a person typed is ever written as code. Files whose edition or
 * text domain no longer has translations are removed. Only the site's own
 * folder is ever read or changed, so no site touches another's files.
 * Which files exist is recorded in one small autoloaded option, so loading
 * needs no query.
 *
 * When the folder cannot be written, the translations stay saved and the
 * option `sitechorus_strings_pending` (not autoloaded) remembers it; the
 * next change, scan or visit of Strings writes them.
 *
 * @phpstan-type FileList array<string,list<string>>
 */
final class Compiler {

	/**
	 * Option listing the compiled files: `{ "<edition>": ["<domain>", …] }`. Autoloaded.
	 */
	public const FILES_OPTION = 'sitechorus_strings_files';

	/**
	 * Option set while files could not be written. Not autoloaded.
	 */
	public const PENDING_OPTION = 'sitechorus_strings_pending';

	/**
	 * Folder under `WP_LANG_DIR`.
	 */
	public const FOLDER = 'sitechorus';

	/**
	 * The site's folder when its table prefix is empty. Table prefixes hold
	 * only letters, digits and underscores, so no prefix names this one.
	 */
	private const WITHOUT_PREFIX = 'no-prefix';

	/**
	 * The catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Installed language files, for the plural forms.
	 *
	 * @var LanguagePacks
	 */
	private LanguagePacks $packs;

	/**
	 * Create the compiler.
	 *
	 * @param Catalogue|null       $catalogue Catalogue.
	 * @param EditionRegistry|null $registry  Editions.
	 * @param LanguagePacks|null   $packs     Installed language files.
	 */
	public function __construct( ?Catalogue $catalogue = null, ?EditionRegistry $registry = null, ?LanguagePacks $packs = null ) {
		$this->catalogue = $catalogue ?? new Catalogue();
		$this->registry  = $registry ?? new EditionRegistry();
		$this->packs     = $packs ?? new LanguagePacks();
	}

	/**
	 * The folder of the site's compiled files: `WP_LANG_DIR/sitechorus/<site>`,
	 * where `<site>` is the site's table prefix without its trailing
	 * underscore (`wp` on most single sites, `wp_2` for a network's second
	 * site). The prefix tells apart the sites of one database, also on code
	 * roots that serve several sites, and stays when a site's domain changes.
	 * Reading it makes no query.
	 *
	 * @return string
	 */
	public static function directory(): string {
		global $wpdb;

		$prefix = $wpdb->prefix;
		$site   = str_ends_with( $prefix, '_' ) ? substr( $prefix, 0, -1 ) : $prefix;

		return self::base_directory() . '/' . ( '' === $site ? self::WITHOUT_PREFIX : $site );
	}

	/**
	 * The folder that holds every site's folder, `WP_LANG_DIR/sitechorus`.
	 * People and hosts make this one writable, so it is the folder SiteChorus
	 * names to them; the table prefix is never shown.
	 *
	 * @return string
	 */
	public static function base_directory(): string {
		return WP_LANG_DIR . '/' . self::FOLDER;
	}

	/**
	 * The compiled file of an edition and text domain.
	 *
	 * @param string $edition Edition ID.
	 * @param string $domain  Text domain.
	 * @return string
	 */
	public static function file( string $edition, string $domain ): string {
		return self::directory() . '/' . $edition . '/' . $domain . '.l10n.php';
	}

	/**
	 * Whether a text domain can name a file: letters, digits, dots,
	 * underscores and hyphens, not starting with a dot.
	 *
	 * @param string $domain Text domain.
	 * @return bool
	 */
	public static function valid_domain( string $domain ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,190}$/', $domain );
	}

	/**
	 * The compiled files as the option lists them.
	 *
	 * @return array<string,list<string>>
	 */
	public static function listed(): array {
		static $parsed = array(
			'raw'   => null,
			'files' => array(),
		);

		// Read from the autoloaded options only, so a site without files makes no query.
		$all = wp_load_alloptions();
		$raw = $all[ self::FILES_OPTION ] ?? null;

		// The loader asks for every text domain a page loads; parse the list once while it stays the same.
		if ( $raw === $parsed['raw'] ) {
			return $parsed['files'];
		}

		$stored = null === $raw ? null : maybe_unserialize( $raw );
		$files  = array();

		foreach ( is_array( $stored ) ? $stored : array() as $edition => $domains ) {
			if ( is_string( $edition ) && is_array( $domains ) ) {
				$files[ $edition ] = array_values( array_filter( $domains, 'is_string' ) );
			}
		}

		$parsed = array(
			'raw'   => $raw,
			'files' => $files,
		);

		return $files;
	}

	/**
	 * Whether the site's folder can be written: it exists and is writable,
	 * or it can be created inside the nearest folder that exists, such as a
	 * writable `sitechorus` folder in a languages folder that is not.
	 *
	 * @return bool
	 */
	public static function is_writable(): bool {
		$folder = self::directory();

		while ( ! is_dir( $folder ) ) {
			// Something else in its place, such as a file, keeps the folder from being made.
			if ( file_exists( $folder ) || dirname( $folder ) === $folder ) {
				return false;
			}

			$folder = dirname( $folder );
		}

		return wp_is_writable( $folder );
	}

	/**
	 * Whether a file the list names is gone, for example after a deployment
	 * replaced the languages folder.
	 *
	 * @return bool
	 */
	public static function is_missing_files(): bool {
		foreach ( self::listed() as $edition => $domains ) {
			foreach ( $domains as $domain ) {
				if ( ! is_file( self::file( $edition, $domain ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether translations wait for the folder to become writable.
	 *
	 * @return bool
	 */
	public static function is_pending(): bool {
		return false !== get_option( self::PENDING_OPTION, false );
	}

	/**
	 * Write the files of some editions and text domains, or all of them,
	 * and remove the files in the site's folder that nothing is translated
	 * for any more. When some files were waiting for the folder, every file
	 * is written.
	 *
	 * @param list<array{edition:string,domain:string}>|null $pairs Editions and domains that changed; null for all.
	 * @return bool Whether everything could be written.
	 */
	public function compile( ?array $pairs = null ): bool {
		if ( self::is_pending() ) {
			$pairs = null;
		}

		$editions   = $this->registry->document()->ids();
		$translated = array();

		foreach ( $this->catalogue->translated_pairs() as $pair ) {
			if ( in_array( $pair['edition'], $editions, true ) && self::valid_domain( $pair['domain'] ) ) {
				$translated[ $pair['edition'] ][] = $pair['domain'];
			}
		}

		$listed = self::listed();
		$wanted = null === $pairs ? $translated : array();

		foreach ( $pairs ?? array() as $pair ) {
			if ( in_array( $pair['domain'], $translated[ $pair['edition'] ] ?? array(), true ) ) {
				$wanted[ $pair['edition'] ][] = $pair['domain'];
			}
		}

		if ( ! self::is_writable() || ! wp_mkdir_p( self::directory() ) ) {
			update_option( self::PENDING_OPTION, gmdate( 'Y-m-d H:i:s' ), false );
			return false;
		}

		$ok = true;

		foreach ( $wanted as $edition => $domains ) {
			foreach ( array_unique( $domains ) as $domain ) {
				$ok = $this->write( $edition, $domain ) && $ok;
			}
		}

		$files = array();

		// Remove the files of editions and domains without translations, in the site's own folder only.
		foreach ( self::merged( $listed, $this->found() ) as $edition => $domains ) {
			foreach ( $domains as $domain ) {
				if ( ! in_array( $domain, $translated[ $edition ] ?? array(), true ) && is_file( self::file( $edition, $domain ) ) ) {
					wp_delete_file( self::file( $edition, $domain ) );
				}
			}
		}

		foreach ( $translated as $edition => $domains ) {
			foreach ( array_unique( $domains ) as $domain ) {
				if ( is_file( self::file( $edition, $domain ) ) ) {
					$files[ $edition ][] = $domain;
				}
			}
		}

		$this->list_files( $files );

		if ( $ok ) {
			delete_option( self::PENDING_OPTION );
		} else {
			update_option( self::PENDING_OPTION, gmdate( 'Y-m-d H:i:s' ), false );
		}

		return $ok;
	}

	/**
	 * Remove the site's compiled files, its folder and the list, as
	 * uninstalling does. The `sitechorus` folder goes too once no other
	 * site has a folder in it.
	 */
	public static function remove_all(): void {
		foreach ( self::merged( self::listed(), ( new self() )->found() ) as $edition => $domains ) {
			foreach ( $domains as $domain ) {
				wp_delete_file( self::file( $edition, $domain ) );
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes SiteChorus's own folder when it is empty; failing is fine.
			@rmdir( self::directory() . '/' . $edition );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes SiteChorus's own folder when it is empty; failing is fine.
		@rmdir( self::directory() );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- The folder of every site's folder, when no other site has files in it.
		@rmdir( self::base_directory() );

		delete_option( self::FILES_OPTION );
		delete_option( self::PENDING_OPTION );
	}

	/**
	 * The contents of a file: the translations as WordPress's `.l10n.php`
	 * array, exported as data.
	 *
	 * @param string $domain  Text domain.
	 * @param string $locale  Locale.
	 * @param string $plurals Plural forms header.
	 * @param array  $items   Translations.
	 * @phpstan-param list<array{string:CatalogueString,translation:StringTranslation}> $items
	 * @return string
	 */
	public static function contents( string $domain, string $locale, string $plurals, array $items ): string {
		$messages = array();

		foreach ( $items as $item ) {
			$value = $item['translation']->file_value();

			if ( '' !== str_replace( "\0", '', $value ) ) {
				$messages[ $item['string']->file_key() ] = $value;
			}
		}

		$data = array(
			'domain'       => $domain,
			'language'     => $locale,
			'plural-forms' => $plurals,
			'generator'    => 'SiteChorus',
			'messages'     => $messages,
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- var_export writes the data as a PHP array; nothing is written as code.
		return "<?php\n// Translations by SiteChorus. Written again on every change; edit them under SiteChorus → Strings.\nreturn " . var_export( $data, true ) . ";\n";
	}

	/**
	 * Write one file atomically.
	 *
	 * @param string $edition Edition ID.
	 * @param string $domain  Text domain.
	 * @return bool
	 */
	private function write( string $edition, string $domain ): bool {
		$items = $this->catalogue->for_file( $edition, $domain );

		if ( array() === $items ) {
			return true;
		}

		$found   = $this->registry->find( $edition );
		$locale  = null === $found || '' === $found->locale ? get_locale() : $found->locale;
		$first   = $items[0]['string'];
		$plurals = $this->packs->plural_forms( $domain, $locale, $first->source_kind, $first->source_slug );
		$file    = self::file( $edition, $domain );

		if ( ! wp_mkdir_p( dirname( $file ) ) ) {
			return false;
		}

		$temporary = $file . '.' . wp_generate_password( 8, false ) . '.tmp';

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- An atomic replace needs a rename in the same folder; WP_Filesystem may ask for credentials on the front end.
		$written = false !== @file_put_contents( $temporary, self::contents( $domain, $locale, $plurals, $items ), LOCK_EX );

		if ( ! $written || ! @rename( $temporary, $file ) ) {
			wp_delete_file( $temporary );
			return false;
		}
		// phpcs:enable

		if ( function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( $file, true );
		}

		return true;
	}

	/**
	 * The files in the site's own folder, by edition, whatever the list
	 * says. Other sites' folders are never read.
	 *
	 * @return array<string,list<string>>
	 */
	private function found(): array {
		$files = array();

		$paths = glob( self::directory() . '/*/*.l10n.php' );

		foreach ( false === $paths ? array() : $paths as $path ) {
			$files[ basename( dirname( $path ) ) ][] = basename( $path, '.l10n.php' );
		}

		return $files;
	}

	/**
	 * Two lists of files together.
	 *
	 * @param array<string,list<string>> $one   Domains by edition.
	 * @param array<string,list<string>> $other Domains by edition.
	 * @return array<string,list<string>>
	 */
	private static function merged( array $one, array $other ): array {
		foreach ( $other as $edition => $domains ) {
			$one[ $edition ] = array_values( array_unique( array_merge( $one[ $edition ] ?? array(), $domains ) ) );
		}

		return $one;
	}

	/**
	 * Store the list of files, or remove it when there are none.
	 *
	 * @param array<string,list<string>> $files Domains by edition.
	 */
	private function list_files( array $files ): void {
		if ( array() === $files ) {
			delete_option( self::FILES_OPTION );
			return;
		}

		ksort( $files );

		if ( self::listed() !== $files ) {
			update_option( self::FILES_OPTION, $files, true );
		}
	}
}
