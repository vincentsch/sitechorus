<?php
/**
 * Other plugins that already tell search engines through IndexNow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

/**
 * The name of an active plugin that already sends IndexNow notifications
 * for new and changed posts, or null. SiteChorus then leaves saved pages to
 * that plugin and sends only a language's launch, which no other plugin
 * knows about.
 *
 * The built-in checks read only the lists of active plugins and the
 * plugin's own stored settings, and load no plugin code:
 *
 * - Microsoft's IndexNow plugin: a plugin in the folder `indexnow`, active
 *   on the site or on the whole network. Name: "IndexNow".
 * - Rank Math (folder `seo-by-rank-math`) with its Instant Indexing module
 *   on: `instant-indexing` in the option `rank_math_modules`, the list of
 *   modules Rank Math itself reads. Name: "Rank Math".
 *
 * Both were confirmed against the plugins' releases named in `qa.md`.
 * Other code names a sender through the filter `sitechorus_indexnow_sender`.
 */
final class IndexNowSenders {

	/**
	 * The filter that names another sender, or null for none.
	 */
	public const FILTER = 'sitechorus_indexnow_sender';

	/**
	 * The active sender's name, after the filter; null for none.
	 *
	 * @return string|null
	 */
	public static function active(): ?string {
		$name = apply_filters( 'sitechorus_indexnow_sender', self::built_in() );

		return is_string( $name ) && '' !== trim( $name ) ? trim( $name ) : null;
	}

	/**
	 * The sender the built-in checks find, or null.
	 *
	 * @return string|null
	 */
	public static function built_in(): ?string {
		if ( self::plugin_active( 'indexnow' ) ) {
			return 'IndexNow';
		}

		if ( self::plugin_active( 'seo-by-rank-math' ) && self::rank_math_instant_indexing() ) {
			return 'Rank Math';
		}

		return null;
	}

	/**
	 * Whether a plugin in a folder is active on the site or on the network.
	 *
	 * @param string $folder Plugin folder.
	 * @return bool
	 */
	private static function plugin_active( string $folder ): bool {
		$plugins = get_option( 'active_plugins', array() );
		$plugins = is_array( $plugins ) ? array_values( $plugins ) : array();

		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			$plugins = array_merge( $plugins, is_array( $network ) ? array_keys( $network ) : array() );
		}

		foreach ( $plugins as $plugin ) {
			if ( is_string( $plugin ) && str_starts_with( $plugin, $folder . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether Rank Math's Instant Indexing module is on.
	 *
	 * @return bool
	 */
	private static function rank_math_instant_indexing(): bool {
		$modules = get_option( 'rank_math_modules', array() );

		return is_array( $modules ) && in_array( 'instant-indexing', $modules, true );
	}
}
