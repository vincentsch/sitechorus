<?php
/**
 * Links of navigation blocks on pages of other editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Menus;

use SiteChorus\Content\BlockReferences;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\VisibleTargets;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_Block;
use WP_Block_List;
use WP_Post;
use WP_Term;

/**
 * When a navigation block renders on a page of an edition other than the
 * main one, each link and submenu that points to a post or term (an `id`
 * with the `kind` `post-type` or `taxonomy`) follows the rule of
 * VisibleTargets: its address always becomes the target's, and its label
 * the target's title when the navigation post is not the edition's own (no
 * translated navigation post exists, so the labels are the main edition's).
 * A left-out link disappears; a left-out submenu's children take its place.
 *
 * Synced navigation posts are swapped for the edition's translation before
 * (BlockReferences). Page lists list the edition's pages through the query
 * filter on their own.
 */
final class NavigationLinks {

	/**
	 * Blocks that link to a post or term.
	 */
	public const BLOCKS = array( 'core/navigation-link', 'core/navigation-submenu' );

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'block_core_navigation_render_inner_blocks', array( self::class, 'map' ), 10, 1 );
	}

	/**
	 * Map the links of a navigation block about to render.
	 *
	 * @param mixed $inner_blocks Inner blocks of the navigation block.
	 * @return mixed
	 */
	public static function map( mixed $inner_blocks ): mixed {
		if ( ! $inner_blocks instanceof WP_Block_List ) {
			return $inner_blocks;
		}

		$edition = MenuRendering::edition();
		$count   = count( $inner_blocks );

		if ( null === $edition || 0 === $count ) {
			return $inner_blocks;
		}

		$parsed = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$block    = $inner_blocks[ $i ];
			$parsed[] = $block instanceof WP_Block ? $block->parsed_block : ( is_array( $block ) ? $block : array() );
		}

		$refs = array();
		self::collect( $parsed, $refs );

		if ( array() === $refs ) {
			return $inner_blocks;
		}

		$targets = ( new VisibleTargets() )->resolve( array_values( $refs ), $edition, EditionUrls::current()->document(), RequestContext::hides_hidden_editions() );
		self::prime( $targets );

		$navigation = BlockReferences::current_navigation();
		$labels     = null === $navigation || ! $navigation['own'];
		$mapped     = MenuTree::blocks_without(
			$parsed,
			static fn ( array $block ): ?array => self::map_block( $block, $targets, $labels )
		);

		for ( $i = 0; $i < $count; $i++ ) {
			unset( $inner_blocks[ $i ] );
		}

		foreach ( $mapped as $i => $block ) {
			$inner_blocks[ $i ] = $block;
		}

		return $inner_blocks;
	}

	/**
	 * The post or term a link block points to, or null.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return ObjectRef|null
	 */
	public static function linked( array $block ): ?ObjectRef {
		if ( ! in_array( $block['blockName'] ?? null, self::BLOCKS, true ) || ! is_array( $block['attrs'] ?? null ) ) {
			return null;
		}

		$id   = $block['attrs']['id'] ?? null;
		$kind = $block['attrs']['kind'] ?? null;

		if ( ! is_numeric( $id ) || (int) $id <= 0 ) {
			return null;
		}

		return match ( $kind ) {
			'post-type' => ObjectRef::post( (int) $id ),
			'taxonomy' => ObjectRef::term( (int) $id ),
			default => null,
		};
	}

	/**
	 * Collect the linked objects of blocks and their inner blocks.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param array<string,ObjectRef>        $refs   Found objects by key.
	 */
	private static function collect( array $blocks, array &$refs ): void {
		foreach ( $blocks as $block ) {
			$ref = self::linked( $block );

			if ( null !== $ref ) {
				$refs[ $ref->key() ] = $ref;
			}

			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				self::collect( $block['innerBlocks'], $refs );
			}
		}
	}

	/**
	 * Load the targets' posts and terms in one query each.
	 *
	 * @param array<string,int> $targets Object key => target ID.
	 */
	private static function prime( array $targets ): void {
		$posts = array();
		$terms = array();

		foreach ( $targets as $key => $target ) {
			if ( $target <= 0 ) {
				continue;
			}

			if ( str_starts_with( $key, ObjectRef::POST . ':' ) ) {
				$posts[] = $target;
			} else {
				$terms[] = $target;
			}
		}

		if ( array() !== $posts ) {
			_prime_post_caches( $posts, false, false );
		}

		if ( array() !== $terms ) {
			_prime_term_caches( $terms, false );
		}
	}

	/**
	 * One block with its target's address and, when asked, title.
	 *
	 * @param array<string,mixed> $block   Parsed block.
	 * @param array<string,int>   $targets Object key => target ID, 0 to leave it out.
	 * @param bool                $labels  Whether labels become the target's title.
	 * @return array<string,mixed>|null Null to leave the block out.
	 */
	private static function map_block( array $block, array $targets, bool $labels ): ?array {
		$ref = self::linked( $block );

		if ( null === $ref || ! isset( $targets[ $ref->key() ] ) ) {
			return $block;
		}

		$target = $targets[ $ref->key() ];

		if ( $target <= 0 ) {
			return null;
		}

		$link  = null;
		$title = null;

		if ( $ref->is_post() ) {
			$post  = get_post( $target );
			$link  = $post instanceof WP_Post ? get_permalink( $post ) : false;
			$title = $post instanceof WP_Post ? (string) apply_filters( 'the_title', $post->post_title, $post->ID ) : null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, as menus apply it.
		} else {
			$term  = get_term( $target );
			$link  = $term instanceof WP_Term ? get_term_link( $term ) : false;
			$title = $term instanceof WP_Term ? $term->name : null;
		}

		if ( ! is_string( $link ) ) {
			return $block;
		}

		$block['attrs']['id']  = $target;
		$block['attrs']['url'] = $link;

		if ( $labels && null !== $title && '' !== $title ) {
			$block['attrs']['label'] = $title;
		}

		return $block;
	}
}
