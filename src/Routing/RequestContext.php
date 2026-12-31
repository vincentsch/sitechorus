<?php
/**
 * What kind of request this is.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use WP_Query;

/**
 * Answers the questions every edition-aware part of SiteChorus asks: is
 * this a front-end page, a core REST request, the admin, WP-Cron or WP-CLI,
 * and may the current user see hidden editions.
 */
final class RequestContext {

	/**
	 * Core REST callbacks running right now, for REST requests dispatched
	 * inside another request (embeds, `rest_do_request()`, tests).
	 *
	 * @var int
	 */
	private static int $rest_depth = 0;

	/**
	 * Whether a user may see hidden editions, by user ID.
	 *
	 * @var array<int,bool>
	 */
	private static array $can_see_hidden = array();

	/**
	 * While another address is served as a front-end page inside this
	 * request (`PageRun`): whether its viewer may see hidden editions. Null
	 * when no such page is being served.
	 *
	 * @var bool|null
	 */
	private static ?bool $page_run_viewer = null;

	/**
	 * How many pieces of background work this request is doing right now
	 * (`in_background()`), such as a translation run that Action Scheduler
	 * works through.
	 *
	 * @var int
	 */
	private static int $background = 0;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter_rest' ), -1000, 1 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave_rest' ), 1000, 1 );
		add_action( 'set_current_user', array( self::class, 'forget_user' ), 10, 0 );
	}

	/**
	 * A core REST callback starts.
	 *
	 * @param mixed $response Response so far.
	 * @return mixed
	 */
	public static function enter_rest( mixed $response ): mixed {
		++self::$rest_depth;

		return $response;
	}

	/**
	 * A core REST callback finished.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public static function leave_rest( mixed $response ): mixed {
		self::$rest_depth = max( 0, self::$rest_depth - 1 );

		return $response;
	}

	/**
	 * Forget access decisions, for example when the current user changes.
	 */
	public static function forget_user(): void {
		self::$can_see_hidden = array();
		CurrentRequest::forget();
	}

	/**
	 * Serve the next work as a front-end page, or stop doing so: while set,
	 * this request counts as a front-end page whose viewer may (or may not)
	 * see hidden editions, whether it is really a REST request or a WP-CLI
	 * command.
	 *
	 * @param bool|null $viewer_sees_hidden Whether the page's viewer may see hidden editions; null to stop.
	 */
	public static function serve_page_run( ?bool $viewer_sees_hidden ): void {
		self::$page_run_viewer = $viewer_sees_hidden;
	}

	/**
	 * The viewer setting of the page served inside this request, null when none.
	 *
	 * @return bool|null
	 */
	public static function page_run_viewer(): ?bool {
		return self::$page_run_viewer;
	}

	/**
	 * Do work that has no visitor, as WP-Cron and WP-CLI do, whatever request
	 * carries it. Action Scheduler also works through its queue in an
	 * asynchronous request to admin-ajax.php without a logged-in user; while
	 * the work runs, that request counts as trusted too, so lookups see
	 * hidden editions (WordPress's own `term_exists()` in
	 * `wp_set_object_terms()` included) and a run writes the same whichever
	 * runner picked it up. Nothing of it is shown to a visitor.
	 *
	 * @param callable():void $work Work.
	 */
	public static function in_background( callable $work ): void {
		++self::$background;

		try {
			$work();
		} finally {
			--self::$background;
		}
	}

	/**
	 * Whether this is a WP-CLI command.
	 *
	 * @return bool
	 */
	public static function is_cli(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/**
	 * Whether this is an XML-RPC request.
	 *
	 * @return bool
	 */
	public static function is_xmlrpc(): bool {
		return defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
	}

	/**
	 * Whether a core REST request is being served.
	 *
	 * @return bool
	 */
	public static function is_rest(): bool {
		if ( null !== self::$page_run_viewer ) {
			return false;
		}

		return self::$rest_depth > 0 || wp_is_serving_rest_request();
	}

	/**
	 * Whether the request has a request edition of its own: everything except
	 * the admin (including admin AJAX), WP-Cron, WP-CLI and XML-RPC, which
	 * use the main edition.
	 *
	 * @return bool
	 */
	public static function has_request_edition(): bool {
		if ( null !== self::$page_run_viewer ) {
			return true;
		}

		return ! is_admin() && ! wp_doing_cron() && ! self::is_cli() && ! self::is_xmlrpc();
	}

	/**
	 * Whether this is a front-end page (not core REST).
	 *
	 * @return bool
	 */
	public static function is_front(): bool {
		return self::has_request_edition() && ! self::is_rest();
	}

	/**
	 * Whether this is an admin screen. Admin AJAX is none, except the forms
	 * of the post and term lists (quick edit, and adding a term), which
	 * answer with the list's row.
	 *
	 * @return bool
	 */
	public static function is_admin_screen(): bool {
		return is_admin() && ( ! wp_doing_ajax() || doing_action( 'wp_ajax_inline-save' ) || doing_action( 'wp_ajax_inline-save-tax' ) || doing_action( 'wp_ajax_add-tag' ) );
	}

	/**
	 * Whether the request runs without a visitor: WP-Cron, WP-CLI, or
	 * background work such as a translation run (`in_background()`).
	 *
	 * @return bool
	 */
	public static function is_trusted(): bool {
		return null === self::$page_run_viewer && ( self::$background > 0 || self::is_cli() || wp_doing_cron() );
	}

	/**
	 * Whether the current user may see hidden editions. Before plugins have
	 * loaded, the user cannot be known yet and the answer is no.
	 *
	 * @return bool
	 */
	public static function can_see_hidden(): bool {
		if ( null !== self::$page_run_viewer ) {
			return self::$page_run_viewer;
		}

		if ( ! did_action( 'plugins_loaded' ) ) {
			return false;
		}

		$user_id = get_current_user_id();

		if ( ! isset( self::$can_see_hidden[ $user_id ] ) ) {
			self::$can_see_hidden[ $user_id ] = ( new Policy() )->can_see_hidden_editions( Actor::user( $user_id ) );
		}

		return self::$can_see_hidden[ $user_id ];
	}

	/**
	 * Whether SiteChorus may answer for a hidden edition, as when code
	 * switches to one: for people who may see it, and for work without a
	 * visitor (WP-Cron, WP-CLI, background work). Being on an admin screen is
	 * not enough, unlike for content lists (`hides_hidden_editions()`).
	 *
	 * @return bool
	 */
	public static function may_serve_hidden(): bool {
		return self::is_trusted() || self::can_see_hidden();
	}

	/**
	 * Whether hidden editions are left out of content for this request:
	 * for visitors without access, except on admin screens (admin lists are
	 * not filtered), in WP-Cron and WP-CLI, and during background work such
	 * as a translation run.
	 *
	 * @return bool
	 */
	public static function hides_hidden_editions(): bool {
		return ! self::is_trusted() && ! self::is_admin_screen() && ! self::can_see_hidden();
	}

	/**
	 * Whether the request asks for a sitemap of WordPress or of an SEO
	 * plugin (the `sitemap` query variable). A sitemap is the same for
	 * everyone, so what it lists, and where, is worked out as visitors see
	 * the site, also for someone who may see hidden languages.
	 *
	 * @return bool
	 */
	public static function serves_sitemap(): bool {
		global $wp_query;

		$asked = $wp_query instanceof WP_Query ? $wp_query->get( 'sitemap' ) : '';

		return is_string( $asked ) && '' !== $asked;
	}
}
