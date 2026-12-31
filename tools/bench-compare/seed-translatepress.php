<?php
/**
 * The TranslatePress lab of the comparison benchmark: the English site,
 * with German as TranslatePress's second language at /de/. TranslatePress
 * translates a page's text when the page is served, so the German texts
 * go into its own translation tables later
 * (`translatepress-strings.php`), after every German page was rendered
 * once and TranslatePress registered its texts.
 *
 * @package SiteChorus\Tools
 */

/**
 * Builds the TranslatePress site: TranslatePress's settings with English
 * as the default language and German published at /de/ (saved through
 * TranslatePress's own settings class, which also makes its tables and
 * its language switcher entries), its floating switcher off and its
 * switcher entries for English and German at the end of the primary menu.
 */
final class SiteChorusBenchTranslatePressSeed {

	/**
	 * Build the site.
	 *
	 * @return array{addresses:array<string,array<string,string>>,render:list<string>}
	 * @throws RuntimeException When TranslatePress is not active.
	 */
	public static function build(): array {
		if ( ! class_exists( 'TRP_Translate_Press' ) ) {
			throw new RuntimeException( 'TranslatePress must be active to build its benchmark site.' );
		}

		// Saving the settings asks WordPress for a German language pack, with these admin functions.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';

		$trp      = TRP_Translate_Press::get_trp_instance();
		$settings = get_option( 'trp_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		$settings['default-language']                     = 'en_US';
		$settings['translation-languages']                = array( 'en_US', 'de_DE' );
		$settings['publish-languages']                    = array( 'en_US', 'de_DE' );
		$settings['url-slugs']                            = array(
			'en_US' => 'en',
			'de_DE' => 'de',
		);
		$settings['add-subdirectory-to-default-language'] = 'no';
		$settings['force-language-to-custom-links']       = 'yes';
		$settings['trp-ls-floater']                       = 'no';

		update_option( 'trp_settings', $trp->get_component( 'settings' )->sanitize_settings( $settings ) );

		// The switcher goes into the menu only, as for the other plugins.
		$switcher                       = $trp->get_component( 'language_switcher_tab' )->get_initial_config();
		$switcher['floater']['enabled'] = false;
		update_option( 'trp_language_switcher_settings', $switcher );

		$site = new SiteChorusBenchSite();

		SiteChorusBenchSite::clear_defaults();

		$images  = $site->images();
		$english = $site->write( 'en' );

		SiteChorusBenchSite::featured_images( $english['posts'], $images );

		$menu = SiteChorusBenchSite::menu( 'en', $english );

		foreach ( array( 'en_US', 'de_DE' ) as $code ) {
			SiteChorusBenchSite::menu_post_item( $menu, 'language_switcher', self::switcher_entry( $code ) );
		}

		SiteChorusBenchSite::locate_menu( $menu );
		SiteChorusBenchSite::widgets();
		SiteChorusBenchSite::reading( $english );

		$addresses = SiteChorusBenchSite::english_addresses( $english );

		return array(
			'addresses' => array(
				'en' => $addresses,
				'de' => array_map( array( self::class, 'german' ), $addresses ),
			),
			// Every German page, rendered once so TranslatePress registers its texts.
			'render'    => array_map( array( self::class, 'german' ), array_merge( array( '/' ), SiteChorusBenchSite::every_address( $english ) ) ),
		);
	}

	/**
	 * The German address of an English one: TranslatePress serves German
	 * under its language slug and keeps the English slugs.
	 *
	 * @param string $path English path.
	 * @return string
	 */
	public static function german( string $path ): string {
		return '/de' . $path;
	}

	/**
	 * The ID of TranslatePress's switcher entry for a language.
	 *
	 * @param string $code Language code.
	 * @return int
	 * @throws RuntimeException When TranslatePress made no entry for it.
	 */
	private static function switcher_entry( string $code ): int {
		foreach ( get_posts(
			array(
				'post_type'      => 'language_switcher',
				'posts_per_page' => -1,
			)
		) as $entry ) {
			if ( $code === $entry->post_content ) {
				return (int) $entry->ID;
			}
		}

		throw new RuntimeException( esc_html( 'TranslatePress made no language switcher entry for ' . $code . '.' ) );
	}
}
