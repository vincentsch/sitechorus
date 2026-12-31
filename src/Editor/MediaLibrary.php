<?php
/**
 * "Translate texts" in the Media Library's list.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Media\MediaParts;
use SiteChorus\Security\Capabilities;
use WP_Post;

/**
 * The Media Library's list mode (`ux.md` 5.10) gets the bulk action
 * "Translate texts" next to WordPress's own, for people who may start runs,
 * on a site with a language besides the main one. "Apply" opens the
 * Translate dialog's page with the checked images (`objects=media:12,…`):
 * a run fills the alt text, caption, title and description each image has
 * no version of in a language, and never changes a stored text. It goes
 * into every language where one of the images misses a text, else into
 * every language besides the main one.
 */
final class MediaLibrary {

	/**
	 * The bulk action.
	 */
	public const BULK_TRANSLATE = 'sitechorus_translate_texts';

	/**
	 * Most images one bulk action sends to the Translate dialog.
	 */
	public const MAX_BULK = 100;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'load-upload.php', array( self::class, 'on_load' ), 10, 0 );
	}

	/**
	 * On the Media Library: the bulk action, for people who may translate,
	 * once the site has a second language.
	 */
	public static function on_load(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) || count( ( new EditionRegistry() )->all() ) < 2 ) {
			return;
		}

		add_filter( 'bulk_actions-upload', array( self::class, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( self::class, 'handle_bulk' ), 10, 3 );
	}

	/**
	 * The bulk action "Translate texts", after WordPress's own.
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public static function bulk_actions( array $actions ): array {
		$actions[ self::BULK_TRANSLATE ] = __( 'Translate texts', 'sitechorus' );

		return $actions;
	}

	/**
	 * Handle "Translate texts": the Translate dialog's page with the checked
	 * images. Checks the list's nonce and the capability before using the
	 * checked images.
	 *
	 * @param string $redirect Address WordPress goes to.
	 * @param string $action   Bulk action.
	 * @param array  $post_ids Checked attachments.
	 * @phpstan-param array<int|string> $post_ids
	 * @return string
	 */
	public static function handle_bulk( string $redirect, string $action, array $post_ids ): string {
		if ( self::BULK_TRANSLATE !== $action ) {
			return $redirect;
		}

		check_admin_referer( 'bulk-media' );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn ( int $id ): bool => $id > 0 ) ) ), 0, self::MAX_BULK );

		_prime_post_caches( $ids, false, true );

		$images = array_values( array_filter( $ids, static fn ( int $id ): bool => 'attachment' === get_post_type( $id ) ) );

		if ( array() === $images ) {
			return $redirect;
		}

		return TranslateRequest::objects(
			array_map( static fn ( int $id ): ObjectRef => new ObjectRef( JobItem::KIND_MEDIA, $id ), $images ),
			self::editions( $images ),
			'media'
		)->url();
	}

	/**
	 * The languages to translate into: every language besides the main one,
	 * in display order, where one of the images misses a text the main
	 * language has; every language besides the main one when none does.
	 *
	 * @param array $images Attachment IDs.
	 * @phpstan-param list<int> $images
	 * @return list<string>
	 */
	public static function editions( array $images ): array {
		$registry = new EditionRegistry();
		$main     = $registry->main()->id;
		$others   = array();
		$missing  = array();

		foreach ( $registry->all() as $edition ) {
			if ( $edition->id === $main ) {
				continue;
			}

			$others[] = $edition->id;

			foreach ( $images as $id ) {
				$attachment = get_post( $id );

				if ( $attachment instanceof WP_Post && array() !== MediaParts::to_fill( $attachment, $edition->id ) ) {
					$missing[] = $edition->id;
					break;
				}
			}
		}

		return array() === $missing ? $others : $missing;
	}
}
