<?php
/**
 * Menu trees with items left out.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Menus;

/**
 * When a menu item is left out, its children stay: each remaining item
 * hangs from its nearest remaining ancestor, or the top level. Items keep
 * their order, so moved children take their parent's place among their new
 * siblings. Classic menus, menu versions and navigation submenus all use it.
 */
final class MenuTree {

	/**
	 * The parent of every remaining item once some are left out.
	 *
	 * @param array<int,int>  $parents  Item ID => parent item ID (0 at the top level), in menu order.
	 * @param array<int,bool> $left_out Item IDs left out.
	 * @return array<int,int> Remaining item ID => its new parent item ID, in menu order.
	 */
	public static function without( array $parents, array $left_out ): array {
		$remaining = array();

		foreach ( $parents as $item => $parent ) {
			if ( isset( $left_out[ $item ] ) ) {
				continue;
			}

			$seen = array( $item => true );

			// Walk up past left-out ancestors; a broken chain ends at the top.
			while ( 0 !== $parent && isset( $left_out[ $parent ] ) && ! isset( $seen[ $parent ] ) ) {
				$seen[ $parent ] = true;
				$parent          = $parents[ $parent ] ?? 0;
			}

			$remaining[ $item ] = isset( $parents[ $parent ] ) && ! isset( $left_out[ $parent ] ) ? $parent : 0;
		}

		return $remaining;
	}

	/**
	 * How many remaining items each left-out item hands to another parent:
	 * its direct children that stay.
	 *
	 * @param array<int,int>  $parents  Item ID => parent item ID, in menu order.
	 * @param array<int,bool> $left_out Item IDs left out.
	 * @return array<int,int> Left-out item ID => children moved.
	 */
	public static function children_moved( array $parents, array $left_out ): array {
		$moved = array_fill_keys( array_keys( $left_out ), 0 );

		foreach ( $parents as $item => $parent ) {
			if ( ! isset( $left_out[ $item ] ) && isset( $left_out[ $parent ] ) ) {
				++$moved[ $parent ];
			}
		}

		return $moved;
	}

	/**
	 * Parsed blocks without the ones left out: a left-out block's inner
	 * blocks take its place, in their order. Inner blocks are handled the
	 * same way at every depth.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param callable                       $map    Returns the block to keep (changed or not), or null to leave it out.
	 * @phpstan-param callable(array<string,mixed>): ?array<string,mixed> $map
	 * @return list<array<string,mixed>>
	 */
	public static function blocks_without( array $blocks, callable $map ): array {
		$kept = array();

		foreach ( $blocks as $block ) {
			$original = is_array( $block['innerBlocks'] ?? null ) ? array_values( $block['innerBlocks'] ) : array();
			$inner    = array() === $original ? array() : self::blocks_without( $original, $map );
			$block    = $map( $block );

			if ( null === $block ) {
				array_push( $kept, ...$inner );
				continue;
			}

			if ( $inner !== $original ) {
				$block = self::with_inner_blocks( $block, $inner );
			}

			$kept[] = $block;
		}

		return $kept;
	}

	/**
	 * A parsed block with other inner blocks: its markup keeps its text
	 * around them, with one inner block slot per inner block.
	 *
	 * @param array<string,mixed>            $block Parsed block.
	 * @param array<int,array<string,mixed>> $inner Inner blocks.
	 * @return array<string,mixed>
	 */
	private static function with_inner_blocks( array $block, array $inner ): array {
		$content = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
		$before  = array();
		$after   = array();
		$slots   = 0;

		foreach ( $content as $chunk ) {
			if ( ! is_string( $chunk ) ) {
				++$slots;
				continue;
			}

			if ( 0 === $slots ) {
				$before[] = $chunk;
			} else {
				$after[] = $chunk;
			}
		}

		// The text between inner blocks (whitespace in practice) is not kept.
		$block['innerBlocks']  = array_values( $inner );
		$block['innerContent'] = array_merge( array_slice( $before, 0, 1 ), array_fill( 0, count( $inner ), null ), array_slice( $after, -1 ) );

		return $block;
	}
}
