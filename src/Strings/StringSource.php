<?php
/**
 * A theme or plugin whose texts a scan reads.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use WP_Theme;

/**
 * One source of texts: the active theme, its parent, or an active plugin,
 * with its name for people, its directory (or, for a plugin of one file,
 * that file), its text domain and the folder of its translation files.
 */
final class StringSource {

	/**
	 * Create a source.
	 *
	 * @param string $kind        `theme` or `plugin`.
	 * @param string $slug        The theme's directory name, or the plugin's directory (or file) name.
	 * @param string $name        Name for people.
	 * @param string $path        Directory, or the file of a plugin of one file.
	 * @param string $domain      Text domain.
	 * @param string $domain_path Folder of its own translation files, relative to its directory.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $slug,
		public readonly string $name,
		public readonly string $path,
		public readonly string $domain,
		public readonly string $domain_path = ''
	) {
	}

	/**
	 * The active theme and its parent, then every active plugin except
	 * SiteChorus itself, whose visitor texts have their own settings.
	 *
	 * @return list<self>
	 */
	public static function active(): array {
		$sources = array();
		$theme   = wp_get_theme();

		if ( $theme->exists() ) {
			$sources[] = self::theme( $theme );
			$parent    = $theme->parent();

			if ( $parent instanceof WP_Theme && $parent->exists() ) {
				$sources[] = self::theme( $parent );
			}
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$own = plugin_basename( SITECHORUS_FILE );

		foreach ( array_unique( array_filter( $plugins, 'is_string' ) ) as $file ) {
			$path = WP_PLUGIN_DIR . '/' . $file;

			if ( $own === $file || ! is_file( $path ) || 0 !== validate_file( $file ) ) {
				continue;
			}

			$data = get_plugin_data( $path, false, false );
			$dir  = dirname( $file );
			$slug = '.' === $dir ? basename( $file, '.php' ) : $dir;

			$sources[] = new self(
				CatalogueString::FROM_PLUGIN,
				$slug,
				'' === (string) $data['Name'] ? $slug : (string) $data['Name'],
				'.' === $dir ? $path : WP_PLUGIN_DIR . '/' . $dir,
				'' === (string) $data['TextDomain'] ? $slug : (string) $data['TextDomain'],
				(string) $data['DomainPath']
			);
		}

		return $sources;
	}

	/**
	 * A theme as a source.
	 *
	 * @param WP_Theme $theme Theme.
	 * @return self
	 */
	private static function theme( WP_Theme $theme ): self {
		$domain = (string) $theme->get( 'TextDomain' );

		return new self(
			CatalogueString::FROM_THEME,
			$theme->get_stylesheet(),
			wp_strip_all_tags( (string) $theme->get( 'Name' ) ),
			$theme->get_stylesheet_directory(),
			'' === $domain ? $theme->get_stylesheet() : $domain,
			(string) $theme->get( 'DomainPath' )
		);
	}

	/**
	 * Whether the source is a plugin of one file.
	 *
	 * @return bool
	 */
	public function is_single_file(): bool {
		return is_file( $this->path );
	}

	/**
	 * The folder of its own translation files.
	 *
	 * @return string
	 */
	public function languages_dir(): string {
		$base = $this->is_single_file() ? dirname( $this->path ) : $this->path;
		$path = '' === $this->domain_path ? '/languages' : '/' . trim( $this->domain_path, '/' );

		return $base . $path;
	}

	/**
	 * The source as plain data, for the scan's state.
	 *
	 * @return array{kind:string,slug:string,name:string,path:string,domain:string,domain_path:string}
	 */
	public function to_array(): array {
		return array(
			'kind'        => $this->kind,
			'slug'        => $this->slug,
			'name'        => $this->name,
			'path'        => $this->path,
			'domain'      => $this->domain,
			'domain_path' => $this->domain_path,
		);
	}

	/**
	 * A source from plain data.
	 *
	 * @param array<string,mixed> $data Data.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		return new self(
			(string) ( $data['kind'] ?? '' ),
			(string) ( $data['slug'] ?? '' ),
			(string) ( $data['name'] ?? '' ),
			(string) ( $data['path'] ?? '' ),
			(string) ( $data['domain'] ?? '' ),
			(string) ( $data['domain_path'] ?? '' )
		);
	}
}
