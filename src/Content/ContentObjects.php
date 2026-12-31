<?php
/**
 * Loads posts and terms.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * Loads posts and terms as content objects.
 */
final class ContentObjects {

	/**
	 * Load an object, or null when it does not exist.
	 *
	 * @param ObjectRef $ref Reference.
	 * @return ContentObject|null
	 */
	public function find( ObjectRef $ref ): ?ContentObject {
		if ( $ref->id <= 0 ) {
			return null;
		}

		if ( $ref->is_post() ) {
			$post = get_post( $ref->id );

			return $post instanceof WP_Post ? self::from_post( $post ) : null;
		}

		$term = get_term( $ref->id );

		return $term instanceof WP_Term ? self::from_term( $term ) : null;
	}

	/**
	 * Load an object that must exist.
	 *
	 * @param ObjectRef $ref Reference.
	 * @return ContentObject
	 * @throws ServiceError When it does not exist.
	 */
	public function get( ObjectRef $ref ): ContentObject {
		$item = $this->find( $ref );

		if ( null === $item ) {
			$refusal = self::missing( $ref );
			throw $refusal;
		}

		return $item;
	}

	/**
	 * The answer for an object that does not exist.
	 *
	 * @param ObjectRef $ref Reference.
	 * @return ServiceError
	 */
	public static function missing( ObjectRef $ref ): ServiceError {
		return ServiceError::not_found(
			'sitechorus_object_not_found',
			$ref->is_post()
				/* translators: %d: Post ID. */
				? sprintf( __( 'There is no post with the ID %d.', 'sitechorus' ), $ref->id )
				/* translators: %d: Term ID. */
				: sprintf( __( 'There is no term with the ID %d.', 'sitechorus' ), $ref->id ),
			$ref->to_array()
		);
	}

	/**
	 * A post as a content object.
	 *
	 * @param WP_Post $post Post.
	 * @return ContentObject
	 */
	public static function from_post( WP_Post $post ): ContentObject {
		return new ContentObject(
			ObjectRef::post( (int) $post->ID ),
			$post->post_type,
			$post->post_title,
			$post->post_status,
			$post->post_date
		);
	}

	/**
	 * A term as a content object.
	 *
	 * @param WP_Term $term Term.
	 * @return ContentObject
	 */
	public static function from_term( WP_Term $term ): ContentObject {
		return new ContentObject(
			ObjectRef::term( (int) $term->term_id ),
			$term->taxonomy,
			$term->name,
			'',
			'',
			(int) $term->term_taxonomy_id
		);
	}
}
