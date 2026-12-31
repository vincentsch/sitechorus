<?php
/**
 * SiteChorus on the Plugins screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Security\Capabilities;

/**
 * The welcome notice after activation, shown once on the Plugins screen and
 * nowhere else (`ux.md` 5.17; next to an active Polylang, the offer to
 * preview the import instead), and the plugin row's links: "Get started"
 * until a language is live, then "Overview", plus "Settings", "Docs" and
 * "Support". SiteChorus shows no other notices besides its two safety
 * notices (the requirements guard and the failed upgrade).
 */
final class PluginsScreen {

	/**
	 * Option set on activation until the welcome notice was shown.
	 */
	public const WELCOME_OPTION = 'sitechorus_welcome_pending';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'load-plugins.php', array( self::class, 'on_load' ), 10, 0 );
		add_filter( 'plugin_action_links_' . plugin_basename( SITECHORUS_FILE ), array( self::class, 'action_links' ), 10, 1 );
		add_filter( 'plugin_row_meta', array( self::class, 'row_meta' ), 10, 2 );
	}

	/**
	 * Remember to welcome the person on the next visit of the Plugins screen.
	 */
	public static function welcome_after_activation(): void {
		update_option( self::WELCOME_OPTION, '1', false );
	}

	/**
	 * The Plugins screen loads: the welcome notice may show there.
	 */
	public static function on_load(): void {
		add_action( 'admin_notices', array( self::class, 'render_welcome' ), 10, 0 );
	}

	/**
	 * The welcome notice, once, for people who can set SiteChorus up. While
	 * SiteChorus waits for the import from Polylang, it says so and offers
	 * the preview of the import.
	 */
	public static function render_welcome(): void {
		if ( '1' !== get_option( self::WELCOME_OPTION ) || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		delete_option( self::WELCOME_OPTION );

		if ( PolylangDetector::waiting_for_import() ) {
			echo '<div class="notice notice-info is-dismissible sitechorus-welcome"><p>';
			echo esc_html__( 'SiteChorus found Polylang. Nothing changes for visitors until you import.', 'sitechorus' );
			echo '</p><p><a class="button button-primary" href="' . esc_url( PolylangImportScreen::url() ) . '">' . esc_html__( 'Preview the import', 'sitechorus' ) . '</a></p></div>';
			return;
		}

		echo '<div class="notice notice-info is-dismissible sitechorus-welcome"><p>';
		echo esc_html__( 'SiteChorus is ready. Add a language, translate your content and go live. Visitors see nothing until you say so.', 'sitechorus' );
		echo ' <a href="' . esc_url( Screens::url( Screens::OVERVIEW ) ) . '"><strong>' . esc_html__( 'Get started', 'sitechorus' ) . '</strong></a></p></div>';
	}

	/**
	 * The row's action links: "Get started" or "Overview", and "Settings".
	 *
	 * @param mixed $links Links WordPress shows.
	 * @return mixed
	 */
	public static function action_links( mixed $links ): mixed {
		if ( ! is_array( $links ) ) {
			return $links;
		}

		$own = array();

		if ( current_user_can( Capabilities::MANAGE ) || current_user_can( Capabilities::TRANSLATE ) ) {
			$own['sitechorus_overview'] = '<a href="' . esc_url( Screens::url( Screens::OVERVIEW ) ) . '">' . esc_html( self::is_set_up() ? __( 'Overview', 'sitechorus' ) : __( 'Get started', 'sitechorus' ) ) . '</a>';
		}

		if ( current_user_can( Capabilities::MANAGE ) ) {
			$own['sitechorus_settings'] = '<a href="' . esc_url( Screens::url( Screens::SETTINGS ) ) . '">' . esc_html__( 'Settings', 'sitechorus' ) . '</a>';
		}

		return $own + $links;
	}

	/**
	 * The row's meta links: "Docs" and "Support".
	 *
	 * @param mixed $meta Meta links.
	 * @param mixed $file Plugin file of the row.
	 * @return mixed
	 */
	public static function row_meta( mixed $meta, mixed $file ): mixed {
		if ( ! is_array( $meta ) || plugin_basename( SITECHORUS_FILE ) !== $file ) {
			return $meta;
		}

		$meta[] = '<a href="' . esc_url( Ui::DOCS_URL ) . '">' . esc_html__( 'Docs', 'sitechorus' ) . '</a>';
		$meta[] = '<a href="' . esc_url( Ui::SUPPORT_URL ) . '">' . esc_html__( 'Support', 'sitechorus' ) . '</a>';

		return $meta;
	}

	/**
	 * Whether the site is set up: a second language exists and every
	 * language is live. Going live is the checklist's last step, so this
	 * reads the editions document only and never counts content on the
	 * Plugins screen.
	 *
	 * @return bool
	 */
	private static function is_set_up(): bool {
		$editions = ( new EditionRegistry() )->all();

		return count( $editions ) > 1 && array() === array_filter( $editions, static fn ( Edition $edition ): bool => ! $edition->is_live() );
	}
}
