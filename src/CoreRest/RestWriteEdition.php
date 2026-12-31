<?php
/**
 * The language of posts and terms core REST creates without one.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\CoreRest;

use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * A core REST request that creates a post or a term (a `POST` to the
 * collection of a translatable post type or taxonomy, such as
 * `/wp/v2/posts` or a custom type's own namespace and base) without a
 * language of its own (no language prefix or domain) asks the filter
 * `sitechorus_rest_edition`. A language it names gives the new objects
 * that language, as a write under that language's prefix would: a live
 * language for anyone, a hidden one only for users who may see hidden
 * languages, and WordPress still checks that the user may create the
 * object. Any other answer is ignored and the main language applies.
 * A term made for a post the request names gets that post's language
 * (`PostTermRequests`), without asking.
 * Updates, SiteChorus's own API, the admin, WP-Cron, WP-CLI and XML-RPC
 * are never asked, each request of a batch is asked on its own, and
 * nothing is asked while no filter is added.
 */
final class RestWriteEdition {

	/**
	 * Requests whose new objects get a language right now, innermost last, with what ends that.
	 *
	 * @var list<array{request:WP_REST_Request,entry:int}>
	 */
	private static array $entered = array();

	/**
	 * Register hooks: ask after other plugins had their say about the
	 * request, and leave as soon as its callback has run (WordPress runs
	 * the hook also when the request was refused or failed).
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter' ), 1000, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave' ), -1000, 3 );
	}

	/**
	 * A core REST callback is about to run: for a request that creates a
	 * post or a term without a language of its own, ask which language its
	 * new objects get, and give them that language until the callback has
	 * run.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function enter( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( ! has_filter( 'sitechorus_rest_edition' ) || $response instanceof WP_Error || ! $request instanceof WP_REST_Request || ! self::creates_without_edition( $request ) ) {
			return $response;
		}

		$user = wp_get_current_user();

		/**
		 * The language of the posts and terms a core REST request creates
		 * when the request has no language of its own, such as a publishing
		 * tool's `POST /wp-json/wp/v2/posts`. Asked once for each such
		 * request, before WordPress checks that the user may create the
		 * object. Answer with a language ID, such as `de-at`. A language
		 * that does not exist, a hidden language for a user who may not see
		 * hidden languages, and any answer that is not a language ID are
		 * ignored, as if the filter had not answered (the main language
		 * applies). Objects that already exist never change their language.
		 *
		 * @param string|null     $edition Null, or an earlier answer.
		 * @param WP_REST_Request $request The request.
		 * @param WP_User         $user    The user the request is made by (ID 0 when nobody is logged in).
		 */
		$edition = self::allowed( apply_filters( 'sitechorus_rest_edition', null, $request, $user ), $user );

		if ( null !== $edition ) {
			self::$entered[] = array(
				'request' => $request,
				'entry'   => EditionContext::enter_creating( $edition ),
			);
		}

		return $response;
	}

	/**
	 * A core REST callback has run, or WordPress refused the request: new
	 * objects no longer get the language this request gave them. Requests
	 * dispatched inside it that never got this far (their callback threw)
	 * leave theirs too; a request that gave none leaves nothing.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function leave( mixed $response, mixed $handler, mixed $request ): mixed {
		$positions = array_keys( array_column( self::$entered, 'request' ), $request, true );

		if ( array() === $positions ) {
			return $response;
		}

		$from = (int) end( $positions );
		EditionContext::leave_creating( self::$entered[ $from ]['entry'] );
		self::$entered = array_slice( self::$entered, 0, $from );

		return $response;
	}

	/**
	 * Whether a request creates a post or a term without a language of its
	 * own: a `POST` to the collection of a translatable post type or
	 * taxonomy, in a request that has a request edition (not the admin,
	 * WP-Cron, WP-CLI or XML-RPC) where detection matched no language
	 * prefix or domain.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function creates_without_edition( WP_REST_Request $request ): bool {
		if ( 'POST' !== $request->get_method() || ! RequestContext::has_request_edition() || null !== EditionContext::request_edition() || PostTermRequests::has_entered( $request ) ) {
			return false;
		}

		$types       = new TranslatableTypes();
		$collections = array_merge(
			array_map( 'rest_get_route_for_post_type_items', $types->post_types() ),
			array_map( 'rest_get_route_for_taxonomy_items', $types->taxonomies() )
		);

		foreach ( $collections as $collection ) {
			// WordPress matches routes without regard to case.
			if ( '' !== $collection && 0 === strcasecmp( $request->get_route(), $collection ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The language an answer names, when new objects of the user may get
	 * it: any live language and the main language, and a hidden one when
	 * the user may see hidden languages. Null for any other answer.
	 *
	 * @param mixed   $answer Answer of the filter.
	 * @param WP_User $user   User the request is made by.
	 * @return string|null
	 */
	private static function allowed( mixed $answer, WP_User $user ): ?string {
		$document = EditionUrls::current()->document();
		$edition  = is_string( $answer ) ? $document->find( $answer ) : null;

		if ( null === $edition ) {
			return null;
		}

		if ( ! $edition->is_live() && ! $document->is_main( $edition->id ) && ! ( new Policy() )->can_see_hidden_editions( Actor::user( $user->ID ) ) ) {
			return null;
		}

		return $edition->id;
	}
}
