<?php
/**
 * The terms core REST lists and makes for one post.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\CoreRest;

use SiteChorus\Content\PostTerms;
use SiteChorus\Editions\EditionContext;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * The block editor lists, searches and makes categories and tags through
 * core REST collections such as `/wp/v2/categories`, which do not know the
 * post being edited. SiteChorus's editor script adds the post's ID to these
 * requests as `sitechorus_post`. A `GET` then lists the terms a post in its
 * language is offered (`Content\PostTerms`), and a term made with a `POST`
 * gets the post's language.
 *
 * The parameter counts only for a user who may edit the post, for a
 * translatable taxonomy of its type, and in a request without a language of
 * its own (a language prefix or domain). In every other request it is
 * ignored, so the answer is the same as without it and says nothing about
 * the post. A request dispatched while one that names a post runs is
 * answered for that post, too.
 */
final class PostTermRequests {

	/**
	 * Parameter that names the post.
	 */
	public const PARAMETER = 'sitechorus_post';

	/**
	 * Requests whose post is entered right now, innermost last, with what leaves it again.
	 *
	 * @var list<array{request:WP_REST_Request,entry:int}>
	 */
	private static array $entered = array();

	/**
	 * Register hooks: before `RestWriteEdition` asks for a language.
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter' ), 999, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave' ), -999, 3 );
	}

	/**
	 * A core REST callback is about to run: enter the post its terms are for.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function enter( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( $response instanceof WP_Error || ! $request instanceof WP_REST_Request || ! is_numeric( $request[ self::PARAMETER ] ) || null !== EditionContext::request_edition() ) {
			return $response;
		}

		$post = get_post( (int) $request[ self::PARAMETER ] );

		if ( ! $post instanceof WP_Post || ! self::is_for_terms_of( $request, $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}

		$edition = PostTerms::edition_for( $post );

		if ( null !== $edition ) {
			self::$entered[] = array(
				'request' => $request,
				'entry'   => PostTerms::enter( $post->ID, PostTerms::taxonomies( $post->post_type ), $edition ),
			);
		}

		return $response;
	}

	/**
	 * A core REST callback has run, or WordPress refused the request: leave
	 * its post, and those of requests inside it whose callback threw.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed The response, unchanged.
	 */
	public static function leave( mixed $response, mixed $handler, mixed $request ): mixed {
		foreach ( self::$entered as $position => $entry ) {
			if ( $entry['request'] === $request ) {
				EditionContext::leave_creating( $entry['entry'] );
				self::$entered = array_slice( self::$entered, 0, $position );
				break;
			}
		}

		return $response;
	}

	/**
	 * Whether a request names its post right now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function has_entered( WP_REST_Request $request ): bool {
		return in_array( $request, array_column( self::$entered, 'request' ), true );
	}

	/**
	 * Whether a request asks for a collection of terms posts like this one carry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post         $post    Post.
	 * @return bool
	 */
	private static function is_for_terms_of( WP_REST_Request $request, WP_Post $post ): bool {
		foreach ( PostTerms::taxonomies( $post->post_type ) as $taxonomy ) {
			// WordPress matches routes without regard to case.
			if ( 0 === strcasecmp( $request->get_route(), rest_get_route_for_taxonomy_items( $taxonomy ) ) ) {
				return true;
			}
		}

		return false;
	}
}
