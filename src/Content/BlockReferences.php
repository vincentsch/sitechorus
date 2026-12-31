<?php
/**
 * Synced patterns and navigation menus in the request's language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Storage\IndexTable;

/**
 * Synced patterns (`core/block`) and navigation menus (`core/navigation`)
 * point at their post by ID. On front-end pages, the reference is swapped
 * for the request edition's published member of the same group before the
 * block renders. Without one, the block keeps its reference, so the page
 * always shows the pattern or menu it was built with. Editors (admin and
 * REST) always see the stored reference.
 *
 * One lookup per reference and edition, kept in the object cache until the
 * index or a post changes. Hidden editions never reach visitors without
 * access, because the request edition is then the main one.
 */
final class BlockReferences {

	/**
	 * Blocks that reference a post by its ID in the `ref` attribute.
	 */
	public const BLOCKS = array( 'core/block', 'core/navigation' );

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'render_block_data', array( self::class, 'swap' ), 10, 1 );
	}

	/**
	 * The navigation block being rendered: the navigation post it shows and
	 * whether that post is the request edition's own. Null before any, and
	 * for a navigation block without a post.
	 *
	 * @var array{ref:int,own:bool}|null
	 */
	private static ?array $navigation = null;

	/**
	 * Point a synced pattern or navigation block at the request edition's member.
	 *
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function swap( mixed $block ): mixed {
		if ( ! is_array( $block ) || ! in_array( $block['blockName'] ?? null, self::BLOCKS, true ) || ! is_array( $block['attrs'] ?? null ) ) {
			return $block;
		}

		$navigation = 'core/navigation' === $block['blockName'];
		$ref        = $block['attrs']['ref'] ?? null;

		if ( $navigation ) {
			self::$navigation = null;
		}

		if ( ! is_numeric( $ref ) || (int) $ref <= 0 || ! RequestContext::is_front() || ! IndexTable::is_ready() ) {
			return $block;
		}

		// A site with one language has nothing to swap.
		if ( count( EditionUrls::current()->document()->all() ) < 2 ) {
			return $block;
		}

		$edition = CurrentRequest::edition()->id;
		$found   = self::member( (int) $ref, $edition );
		$member  = $found['member'];

		if ( $member > 0 && $member !== (int) $ref ) {
			$block['attrs']['ref'] = $member;
		}

		if ( $navigation ) {
			self::$navigation = array(
				'ref' => $member > 0 ? $member : (int) $ref,
				'own' => $member > 0 || $found['edition'] === $edition,
			);
		}

		return $block;
	}

	/**
	 * The navigation post of the navigation block being rendered, and
	 * whether it is the request edition's own (a translation, or made in
	 * that edition). Null for a block without a navigation post.
	 *
	 * @return array{ref:int,own:bool}|null
	 */
	public static function current_navigation(): ?array {
		return self::$navigation;
	}

	/**
	 * The published member of a post's group in an edition (0 when there is
	 * none) and the post's own edition ('' when it has none).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $edition Edition ID.
	 * @return array{member:int,edition:string}
	 */
	private static function member( int $post_id, string $edition ): array {
		$key    = 'block_ref:' . $post_id . ':' . $edition . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' );
		$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) && is_int( $cached['member'] ?? null ) && is_string( $cached['edition'] ?? null ) ) {
			return $cached;
		}

		$found  = ( new IndexTable() )->published_translation( $post_id, $edition );
		$member = array(
			'member'  => null === $found ? 0 : $found['translation'],
			'edition' => null === $found ? '' : $found['edition'],
		);

		wp_cache_set( $key, $member, IndexTable::CACHE_GROUP );

		return $member;
	}
}
