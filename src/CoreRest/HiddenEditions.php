<?php
/**
 * Keeps hidden editions out of core REST reads.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\CoreRest;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_Error;
use WP_Post;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Terms_Controller;
use WP_Term;

/**
 * A single post or term of a hidden edition, requested by ID through the
 * core REST API, is a 404 for users who may not see hidden editions, with or
 * without a prefix. Collections leave them out through the query filter.
 * The check reads the object directly, so it does not depend on query filters.
 */
final class HiddenEditions {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'check_single_read' ), 10, 3 );
	}

	/**
	 * Refuse a single read of a hidden edition's post or term.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function check_single_read( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( $response instanceof WP_Error || ! is_array( $handler ) || ! $request instanceof WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}

		$callback = $handler['callback'] ?? null;

		if ( ! is_array( $callback ) || 'get_item' !== ( $callback[1] ?? null ) || ! is_numeric( $request['id'] ) || ! RequestContext::hides_hidden_editions() ) {
			return $response;
		}

		$objects = new ObjectEditions();
		$edition = null;

		if ( $callback[0] instanceof WP_REST_Posts_Controller ) {
			$post    = get_post( (int) $request['id'] );
			$edition = $post instanceof WP_Post ? $objects->of_post( $post ) : null;

			if ( self::is_hidden( $edition ) ) {
				return new WP_Error( 'rest_post_invalid_id', __( 'There is no post with this ID.', 'sitechorus' ), array( 'status' => 404 ) );
			}
		} elseif ( $callback[0] instanceof WP_REST_Terms_Controller ) {
			$term    = get_term( (int) $request['id'] );
			$edition = $term instanceof WP_Term ? $objects->of_term( $term ) : null;

			if ( self::is_hidden( $edition ) ) {
				return new WP_Error( 'rest_term_invalid', __( 'There is no term with this ID.', 'sitechorus' ), array( 'status' => 404 ) );
			}
		}

		return $response;
	}

	/**
	 * Whether an edition is hidden.
	 *
	 * @param string|null $edition Edition ID.
	 * @return bool
	 */
	private static function is_hidden( ?string $edition ): bool {
		if ( null === $edition ) {
			return false;
		}

		$found = EditionUrls::current()->document()->find( $edition );

		return null !== $found && ! $found->is_live();
	}
}
