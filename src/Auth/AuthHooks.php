<?php
/**
 * Hooks of the OAuth server.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Storage\OAuthMigration;
use SiteChorus\Storage\SchemaManager;

/**
 * Wires the OAuth server into WordPress: bearer logins on the API, the
 * metadata at `/.well-known/oauth-authorization-server`, removing a deleted
 * user's connections, and the daily cleanup.
 */
final class AuthHooks {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		BearerLogin::register_hooks();
		add_action( 'parse_request', array( self::class, 'serve_well_known' ), 0, 1 );
		add_action( 'deleted_user', array( self::class, 'remove_user' ), 10, 1 );
		add_action( 'remove_user_from_blog', array( self::class, 'remove_user_from_site' ), 10, 2 );
		add_action( ScheduledEvents::PRUNE_OAUTH, array( self::class, 'prune' ), 10, 0 );
	}

	/**
	 * Answer `/.well-known/oauth-authorization-server` with the metadata.
	 * Works when pretty permalinks send that address to WordPress.
	 *
	 * @param mixed $wp WordPress request.
	 */
	public static function serve_well_known( mixed $wp ): void {
		if ( ! $wp instanceof \WP || Metadata::WELL_KNOWN !== trim( (string) $wp->request, '/' ) ) {
			return;
		}

		header( 'Access-Control-Allow-Origin: *' );
		wp_send_json( Metadata::document(), 200 );
	}

	/**
	 * Remove the connections of a deleted user.
	 *
	 * @param mixed $user_id User ID.
	 */
	public static function remove_user( mixed $user_id ): void {
		// Sites of a network where SiteChorus never ran have no OAuth tables.
		if ( (int) get_option( SchemaManager::VERSION_OPTION, 0 ) < ( new OAuthMigration() )->version() ) {
			return;
		}

		if ( is_numeric( $user_id ) && (int) $user_id > 0 ) {
			( new Connections() )->remove_user( (int) $user_id );
		}
	}

	/**
	 * Remove a user's connections on a site of a network they leave.
	 *
	 * @param mixed $user_id User ID.
	 * @param mixed $blog_id Site ID.
	 */
	public static function remove_user_from_site( mixed $user_id, mixed $blog_id ): void {
		if ( ! is_numeric( $user_id ) || ! is_numeric( $blog_id ) ) {
			return;
		}

		$switched = get_current_blog_id() !== (int) $blog_id && switch_to_blog( (int) $blog_id );

		self::remove_user( $user_id );

		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Daily cleanup of expired tokens, codes and unused registrations.
	 */
	public static function prune(): void {
		( new TokenIssuer() )->prune();
	}
}
