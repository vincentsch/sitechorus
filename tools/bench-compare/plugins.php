<?php
/**
 * The plugins the comparison benchmark compares, for its command line
 * scripts (`measure.php` and `report.php`), which run outside WordPress.
 *
 * @package SiteChorus\Tools
 */

/**
 * The plugins the benchmark compares, in the order the report shows them,
 * with their names and the folders of the multilingual plugins each lab
 * may run.
 */
final class SiteChorusBenchPlugins {

	/**
	 * Plugin key => name in the report.
	 */
	public const NAMES = array(
		'plain'          => 'Plain WordPress',
		'sitechorus'     => 'SiteChorus',
		'polylang'       => 'Polylang',
		'translatepress' => 'TranslatePress',
		'wpml'           => 'WPML',
	);

	/**
	 * Plugin key => the plugin folder each lab runs (none for plain WordPress).
	 */
	public const FOLDERS = array(
		'plain'          => '',
		'sitechorus'     => 'sitechorus',
		'polylang'       => 'polylang',
		'translatepress' => 'translatepress-multilingual',
		'wpml'           => 'sitepress-multilingual-cms',
	);

	/**
	 * Folders of multilingual plugins, and folder prefixes (ending in `*`)
	 * of their families. A lab runs none of them but its own.
	 */
	public const MULTILINGUAL = array( 'sitechorus', 'polylang', 'polylang-pro', 'polylang-for-woocommerce', 'translatepress-*', 'sitepress-multilingual-cms', 'wpml-*', 'woocommerce-multilingual', 'weglot', 'gtranslate', 'multilingualpress', 'multilingual-press', 'qtranslate-*', 'falang', 'linguise', 'bogo', 'wp-multilang', 'conveythis-translate', 'transposh-translation-filter-for-wordpress' );

	/**
	 * Whether a plugin folder is a multilingual plugin's.
	 *
	 * @param string $folder Plugin folder.
	 * @return bool
	 */
	public static function is_multilingual( string $folder ): bool {
		foreach ( self::MULTILINGUAL as $known ) {
			if ( $known === $folder || ( str_ends_with( $known, '*' ) && str_starts_with( $folder, substr( $known, 0, -1 ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a multilingual plugin folder belongs to a lab's own plugin.
	 *
	 * @param string $plugin Plugin key.
	 * @param string $folder Plugin folder.
	 * @return bool
	 */
	public static function is_own( string $plugin, string $folder ): bool {
		if ( 'wpml' === $plugin ) {
			return 'sitepress-multilingual-cms' === $folder || str_starts_with( $folder, 'wpml-' );
		}

		return '' !== self::FOLDERS[ $plugin ] && self::FOLDERS[ $plugin ] === $folder;
	}
}
