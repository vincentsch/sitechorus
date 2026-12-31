<?php
/**
 * The Export card of Settings → Data and privacy and its download.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Export\Exporter;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;

/**
 * "Download the export": a small form of its own, outside the tab's
 * settings form, that posts to `admin-post.php` and gets the document of
 * `Export\Exporter` as a file. It works without JavaScript, and only the
 * button builds the export, never opening the tab.
 */
final class ExportDownload {

	/**
	 * The admin-post action, and the action of its nonce.
	 */
	public const ACTION = 'sitechorus_export';

	/**
	 * Name of the nonce field.
	 */
	public const NONCE_FIELD = 'sitechorus_export_nonce';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ), 10, 0 );
	}

	/**
	 * The "Export" card.
	 */
	public static function render_card(): void {
		Ui::padded_card_start( __( 'Export', 'sitechorus' ), 'sitechorus-settings-export-title' );
		echo '<p>' . esc_html__( 'Download what SiteChorus knows about your content as JSON: your languages, which pages are translations of each other and where they came from, the choices you made, translated texts and settings.', 'sitechorus' ) . '</p>';
		echo '<p class="sc-muted">' . esc_html__( 'Your pages, menus and images themselves are in WordPress\'s own export, under Tools → Export. Keys, passwords and the sign-ins of connected tools are never in this file. Runs, activity and change records are not in it either.', 'sitechorus' ) . '</p>';
		Ui::button_form( admin_url( 'admin-post.php' ), self::ACTION, self::NONCE_FIELD, array( 'action' => self::ACTION ), __( 'Download the export', 'sitechorus' ) );
		Ui::card_end();
	}

	/**
	 * Answer the form with the file. `admin-post.php` ends after its action,
	 * so nothing follows the document.
	 */
	public static function handle(): void {
		check_admin_referer( self::ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to export the SiteChorus data.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		try {
			$json = Exporter::to_json( ( new Exporter() )->export( Actor::current() ) );
		} catch ( ServiceError $error ) {
			wp_die(
				esc_html( $error->getMessage() ),
				'',
				array(
					'response'  => absint( $error->kind->http_status() ),
					'back_link' => true,
				)
			);
		}

		nocache_headers();

		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . self::file_name( home_url( '/' ) ) . '"' );
			header( 'X-Content-Type-Options: nosniff' );
		}

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON file, sent as one.
	}

	/**
	 * Name of the file: `sitechorus-export-<host>-<YYYY-MM-DD>.json`.
	 *
	 * @param string $site The site's address.
	 * @return string
	 */
	public static function file_name( string $site ): string {
		$host = preg_replace( '/[^a-z0-9.-]+/', '', strtolower( (string) wp_parse_url( $site, PHP_URL_HOST ) ) );

		return 'sitechorus-export-' . $host . '-' . gmdate( 'Y-m-d' ) . '.json';
	}
}
