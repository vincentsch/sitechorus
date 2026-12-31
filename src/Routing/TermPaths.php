<?php
/**
 * Term paths, as the permalinks write them.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\ObjectEditions;
use WP_Rewrite;
use WP_Term;

/**
 * The path of a term's archive after its taxonomy's base: the slugs of its
 * parents where the permalinks carry them, then its own.
 *
 * WordPress looks a term up by the last part of its path only, and a slug is
 * unique within a language only. In a language that shows market pages, two
 * terms of different languages can therefore answer to one address: the
 * language's own term below one parent, and the one it shows from another
 * language below another. `find()` tells them apart by the whole path.
 */
final class TermPaths {

	/**
	 * Whether the archive addresses of a taxonomy's terms carry the slugs of
	 * their parents.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function carry_parents( string $taxonomy ): bool {
		global $wp_rewrite;

		$object = get_taxonomy( $taxonomy );

		return false !== $object && is_array( $object->rewrite ) && ! empty( $object->rewrite['hierarchical'] ) && $wp_rewrite instanceof WP_Rewrite && ! empty( $wp_rewrite->get_extra_permastruct( $taxonomy ) );
	}

	/**
	 * Whether the archive addresses of a taxonomy's terms are made from
	 * slugs. A category on plain permalinks is addressed by its ID.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function are_slugs( string $taxonomy ): bool {
		global $wp_rewrite;

		return 'category' !== $taxonomy || ( $wp_rewrite instanceof WP_Rewrite && ! empty( $wp_rewrite->get_extra_permastruct( $taxonomy ) ) );
	}

	/**
	 * A term's path.
	 *
	 * @param WP_Term $term Term.
	 * @return string
	 */
	public static function of( WP_Term $term ): string {
		$slugs = array( $term->slug );

		if ( self::carry_parents( $term->taxonomy ) ) {
			foreach ( get_ancestors( (int) $term->term_id, $term->taxonomy, 'taxonomy' ) as $ancestor ) {
				$parent  = get_term( (int) $ancestor, $term->taxonomy );
				$slugs[] = $parent instanceof WP_Term ? $parent->slug : '';
			}
		}

		return implode( '/', array_reverse( $slugs ) );
	}

	/**
	 * A path as `of()` writes it, from one an address carries.
	 *
	 * @param string $path Path after the taxonomy's base.
	 * @return string
	 */
	public static function normalized( string $path ): string {
		$parts = array_map( static fn ( string $part ): string => sanitize_title_for_query( urldecode( $part ) ), explode( '/', trim( $path, '/' ) ) );

		return implode( '/', array_filter( $parts, static fn ( string $part ): bool => '' !== $part ) );
	}

	/**
	 * The term an address shows in the first of some languages that has one
	 * with this path, or null. Languages hidden from the visitor have none.
	 *
	 * @param string   $path     Path after the taxonomy's base.
	 * @param string   $taxonomy Taxonomy.
	 * @param string[] $editions Language IDs, the preferred ones first.
	 * @phpstan-param list<string> $editions
	 * @return WP_Term|null
	 */
	public static function find( string $path, string $taxonomy, array $editions ): ?WP_Term {
		$path  = self::normalized( $path );
		$parts = explode( '/', $path );
		$slug  = (string) end( $parts );

		if ( '' === $slug || array() === $editions ) {
			return null;
		}

		$terms   = get_terms(
			array(
				'taxonomy'               => $taxonomy,
				'slug'                   => $slug,
				'hide_empty'             => false,
				'edition'                => $editions,
				'update_term_meta_cache' => false,
			)
		);
		$objects = new ObjectEditions();
		$found   = array();

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term && self::of( $term ) === $path ) {
				$found[ (string) $objects->of_term( $term ) ] ??= $term;
			}
		}

		foreach ( $editions as $edition ) {
			if ( isset( $found[ $edition ] ) ) {
				return $found[ $edition ];
			}
		}

		return null;
	}
}
