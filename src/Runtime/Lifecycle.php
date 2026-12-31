<?php
/**
 * Activation and deactivation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Runtime;

use SiteChorus\Admin\PluginsScreen;
use SiteChorus\Settings\SettingsStore;
use WP_Site;

/**
 * Activates and deactivates SiteChorus per site, including network activation
 * and sites added to a network later.
 */
final class Lifecycle {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		register_activation_hook( SITECHORUS_FILE, array( self::class, 'activate' ) );
		register_deactivation_hook( SITECHORUS_FILE, array( self::class, 'deactivate' ) );

		// Core sets up a new site's tables and roles at priority 10.
		add_action( 'wp_initialize_site', array( self::class, 'activate_new_site' ), 100, 1 );
	}

	/**
	 * Activate on the current site, or on every site for network activation.
	 *
	 * @param bool $network_wide Whether the plugin is being network activated.
	 */
	public static function activate( bool $network_wide = false ): void {
		self::for_each_site( $network_wide, array( self::class, 'activate_site' ) );
	}

	/**
	 * Activate on the current site: run the upgrade routine, create the
	 * settings document, grant capabilities, schedule recurring cleanup and
	 * welcome the person once on the Plugins screen.
	 */
	public static function activate_site(): void {
		( new SettingsStore() )->ensure_exists();
		Upgrader::install();
		ScheduledEvents::schedule();
		PluginsScreen::welcome_after_activation();
	}

	/**
	 * Activate on a site created after network activation.
	 *
	 * @param WP_Site $site New site.
	 */
	public static function activate_new_site( WP_Site $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active_for_network( plugin_basename( SITECHORUS_FILE ) ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );

		try {
			self::activate_site();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Deactivate: remove scheduled events and nothing else. Content, settings
	 * and tables stay so the site keeps working and can be reactivated.
	 *
	 * @param bool $network_wide Whether the plugin is being network deactivated.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		self::for_each_site( $network_wide, array( ScheduledEvents::class, 'clear' ) );
	}

	/**
	 * Run a callback on the current site, or on every site of the network.
	 *
	 * @param bool     $network_wide Whether to run on every site.
	 * @param callable $callback     Callback without arguments.
	 */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );

			try {
				$callback();
			} finally {
				restore_current_blog();
			}
		}
	}
}
