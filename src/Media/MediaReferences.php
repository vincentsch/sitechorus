<?php
/**
 * The images whose own texts a post's pages show.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Lists the attachments whose own texts (alt text, caption, title,
 * description) a post's pages show, which `MediaHooks` shows in each
 * language: the featured image, the images of `[gallery ids="…"]`
 * shortcodes, and images in the content with a `wp-image-<id>` class and no
 * alt text of their own. An image whose alt text is written in the content
 * is left out: that alt text is a part of the post and is translated with
 * it.
 *
 * The list of each post is cached in the post meta `_sitechorus_images`
 * when its words are counted (`Sync\WordCounts`), which coverage reads; a
 * run works it out fresh.
 */
final class MediaReferences {

	/**
	 * The post meta of the cached list.
	 */
	public const META = '_sitechorus_images';

	/**
	 * The attachments a post's pages show the own texts of, in the order
	 * they appear: the featured image first.
	 *
	 * @param WP_Post $post Post.
	 * @return list<int>
	 */
	public static function of_post( WP_Post $post ): array {
		$ids       = array();
		$thumbnail = (int) get_post_meta( $post->ID, '_thumbnail_id', true );

		if ( $thumbnail > 0 ) {
			$ids[] = $thumbnail;
		}

		$content = (string) $post->post_content;

		if ( str_contains( $content, '[gallery' ) ) {
			$ids = array_merge( $ids, self::gallery_ids( $content ) );
		}

		if ( str_contains( $content, 'wp-image-' ) ) {
			$ids = array_merge( $ids, self::content_images( $content ) );
		}

		$ids = array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		_prime_post_caches( $ids, false, false );

		return array_values( array_filter( $ids, static fn ( int $id ): bool => 'attachment' === get_post_type( $id ) ) );
	}

	/**
	 * The images both a post and its translation show: a translation that
	 * exists counts only the original's images it shows too (the same
	 * attachment IDs), so an image of the translation's own is never taken
	 * for the original's. Without a translation, the original's.
	 *
	 * @param WP_Post      $original    Original.
	 * @param WP_Post|null $translation Its translation in the edition, if any.
	 * @return list<int>
	 */
	public static function shown_by( WP_Post $original, ?WP_Post $translation ): array {
		$images = self::of_post( $original );

		if ( null === $translation || array() === $images ) {
			return $images;
		}

		return array_values( array_intersect( $images, self::of_post( $translation ) ) );
	}

	/**
	 * The cached list of a post, or null when it was not counted yet.
	 *
	 * @param mixed $stored The stored meta value.
	 * @return list<int>|null
	 */
	public static function from_meta( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		return array_values( array_filter( array_map( 'intval', $stored ), static fn ( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Store a post's list, an empty list for a post without images.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $ids     Attachment IDs.
	 * @phpstan-param list<int> $ids
	 */
	public static function store( int $post_id, array $ids ): void {
		update_post_meta( $post_id, self::META, array_values( $ids ) );
	}

	/**
	 * The IDs of the `[gallery ids="…"]` shortcodes in a text.
	 *
	 * @param string $content Content.
	 * @return list<int>
	 */
	public static function gallery_ids( string $content ): array {
		if ( 0 === preg_match_all( '/' . get_shortcode_regex( array( 'gallery' ) ) . '/s', $content, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		$ids = array();

		foreach ( $matches as $match ) {
			// An escaped shortcode, [[gallery]], is not one.
			if ( '[' === $match[1] && ']' === $match[6] ) {
				continue;
			}

			$attributes = shortcode_parse_atts( $match[3] );
			$list       = is_array( $attributes ) && is_string( $attributes['ids'] ?? null ) ? $attributes['ids'] : '';

			foreach ( explode( ',', $list ) as $id ) {
				$ids[] = (int) trim( $id );
			}
		}

		return $ids;
	}

	/**
	 * The attachment IDs of images in a text that have a `wp-image-<id>`
	 * class and no alt text of their own.
	 *
	 * @param string $content Content.
	 * @return list<int>
	 */
	private static function content_images( string $content ): array {
		$ids = array();
		$tag = new WP_HTML_Tag_Processor( $content );

		while ( $tag->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$class = $tag->get_attribute( 'class' );

			if ( ! is_string( $class ) || 1 !== preg_match( '/(?:^|\s)wp-image-([0-9]+)(?:\s|$)/', $class, $match ) ) {
				continue;
			}

			$alt = $tag->get_attribute( 'alt' );

			if ( is_string( $alt ) && '' !== trim( $alt ) ) {
				// Written in the content, so a part of the post.
				continue;
			}

			$ids[] = (int) $match[1];
		}

		return $ids;
	}
}
