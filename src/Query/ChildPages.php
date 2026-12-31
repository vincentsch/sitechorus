<?php
/**
 * Lists of child pages that follow the request edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Query;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_Query;

/**
 * On a front-end page of an edition other than the main one, a query for
 * the children of a page asks for the children of that page's version in
 * the request edition instead, so a German page listing the children of
 * the English "Services" page shows the German service pages. A parent is
 * replaced only when it has a published version in the request edition;
 * queries that name an edition (`edition`, `lang`) and the admin are never
 * changed, and sites with one edition never get here.
 *
 * Covered: `post_parent` and `post_parent__in` of `WP_Query` and
 * `get_posts()` (`pre_get_posts` runs even with `suppress_filters`),
 * `get_pages()` with `parent` (which it passes on as `post_parent`), and
 * the Page List block's `parentPageID` (it picks its subtree in PHP after
 * its query, so its attribute is replaced before it renders). Not covered:
 * `child_of` of `get_pages()` and `wp_list_pages()`, which WordPress
 * applies in PHP after the query.
 */
final class ChildPages {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'pre_get_posts', array( self::class, 'map_query' ), 5, 1 );
		add_filter( 'render_block_data', array( self::class, 'map_page_list' ), 10, 1 );
	}

	/**
	 * Replace the parents a query asks for with their versions in the
	 * request edition.
	 *
	 * @param mixed $query Query about to run.
	 */
	public static function map_query( mixed $query ): void {
		if ( ! $query instanceof WP_Query || null === self::edition() || ! self::lists_translatable( $query ) || null !== QueryFilter::query_editions( $query ) ) {
			return;
		}

		$parent = $query->get( 'post_parent' );
		$among  = $query->get( 'post_parent__in' );
		$ids    = is_numeric( $parent ) && (int) $parent > 0 ? array( (int) $parent ) : array();

		if ( is_array( $among ) ) {
			foreach ( $among as $id ) {
				if ( is_numeric( $id ) && (int) $id > 0 ) {
					$ids[] = (int) $id;
				}
			}
		}

		if ( array() === $ids ) {
			return;
		}

		$mapped = self::versions( $ids );

		if ( is_numeric( $parent ) && (int) $parent > 0 ) {
			$query->set( 'post_parent', $mapped[ (int) $parent ] ?? (int) $parent );
		}

		if ( is_array( $among ) && array() !== $among ) {
			$query->set(
				'post_parent__in',
				array_values( array_unique( array_map( static fn ( $id ): int => $mapped[ (int) $id ] ?? (int) $id, $among ) ) )
			);
		}
	}

	/**
	 * Replace the Page List block's parent page with its version in the
	 * request edition.
	 *
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function map_page_list( mixed $block ): mixed {
		if ( ! is_array( $block ) || 'core/page-list' !== ( $block['blockName'] ?? null ) || ! is_array( $block['attrs'] ?? null ) ) {
			return $block;
		}

		$parent = $block['attrs']['parentPageID'] ?? 0;

		if ( ! is_numeric( $parent ) || (int) $parent <= 0 || null === self::edition() ) {
			return $block;
		}

		$mapped = self::versions( array( (int) $parent ) )[ (int) $parent ] ?? null;

		if ( null !== $mapped ) {
			$block['attrs']['parentPageID'] = $mapped;
		}

		return $block;
	}

	/**
	 * Whether a query lists only translatable post types (so never
	 * attachments, whose parent is the post they belong to). Without a post
	 * type WordPress lists posts.
	 *
	 * @param WP_Query $query Query.
	 * @return bool
	 */
	private static function lists_translatable( WP_Query $query ): bool {
		$types = $query->get( 'post_type' );
		$types = is_array( $types ) ? $types : array( '' === $types || null === $types ? 'post' : $types );
		$check = new TranslatableTypes();

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) || 'any' === $type || ! $check->is_post_type( $type ) ) {
				return false;
			}
		}

		return array() !== $types;
	}

	/**
	 * The request edition when lists of child pages follow it: a front-end
	 * page of an edition other than the main one; null otherwise.
	 *
	 * @return string|null
	 */
	private static function edition(): ?string {
		if ( ! RequestContext::is_front() ) {
			return null;
		}

		$edition = CurrentRequest::edition()->id;

		return EditionUrls::current()->document()->is_main( $edition ) ? null : $edition;
	}

	/**
	 * The published versions of pages in the request edition, by page ID;
	 * pages already in it, or without a published version there, are left
	 * out. One query for all of them (`Content\Counterparts`).
	 *
	 * @param int[] $ids Page IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int,int>
	 */
	private static function versions( array $ids ): array {
		$edition = self::edition();

		if ( null === $edition ) {
			return array();
		}

		$refs    = array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), array_values( array_unique( $ids ) ) );
		$members = ( new Counterparts() )->of( $refs );
		$found   = array();

		foreach ( $refs as $ref ) {
			$group = $members[ $ref->key() ] ?? array();
			$own   = null;

			foreach ( $group as $member ) {
				$own = $member['id'] === $ref->id ? $member['edition'] : $own;
			}

			$version = null === $own || $own === $edition ? null : Counterparts::in_edition( $group, $edition );

			if ( null !== $version && 'publish' === $version['status'] ) {
				$found[ $ref->id ] = $version['id'];
			}
		}

		return $found;
	}
}
