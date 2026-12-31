<?php
/**
 * Loads a pinned SEO plugin into the test site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

/**
 * The test site of one SEO plugin's group: the plugin is loaded after
 * SiteChorus and activated as WordPress would activate it, with its remote
 * features off (Rank Math: no account connection, only its sitemap and
 * schema modules; Yoast SEO: no tracking).
 */
final class SeoPluginSite {

	/**
	 * Main file of each plugin, relative to the plugins directory.
	 */
	private const FILES = array(
		'tsf'       => 'autodescription/autodescription.php',
		'yoast'     => 'wordpress-seo/wp-seo.php',
		'rank-math' => 'seo-by-rank-math/rank-math.php',
	);

	/**
	 * Main file of a plugin, or null.
	 *
	 * @param string $plugin `tsf`, `yoast` or `rank-math`.
	 * @return string|null
	 */
	public static function main_file( string $plugin ): ?string {
		return self::FILES[ $plugin ] ?? null;
	}

	/**
	 * Load the plugin now and activate it once WordPress's rewrite rules exist.
	 *
	 * @param string $plugin `tsf`, `yoast` or `rank-math`.
	 * @param string $file   Main file.
	 */
	public static function load( string $plugin, string $file ): void {
		if ( 'rank-math' === $plugin && ! defined( 'RANK_MATH_REGISTRATION_SKIP' ) ) {
			// Rank Math runs nothing until it is connected to an account or the connection is skipped.
			define( 'RANK_MATH_REGISTRATION_SKIP', true );
		}

		require WP_PLUGIN_DIR . '/' . $file;

		add_action(
			'setup_theme',
			static function () use ( $plugin, $file ): void {
				do_action( 'activate_' . $file, false );

				if ( 'rank-math' === $plugin ) {
					update_option( 'rank_math_modules', array( 'sitemap', 'rich-snippet' ) );
				}

				if ( 'yoast' === $plugin ) {
					$options             = (array) get_option( 'wpseo', array() );
					$options['tracking'] = false;
					update_option( 'wpseo', $options );
				}
			},
			0
		);
	}
}
