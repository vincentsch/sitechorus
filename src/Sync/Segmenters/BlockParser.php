<?php
/**
 * Finds blocks and their byte ranges.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

/**
 * Reads block markup into a tree that keeps byte offsets: where each block
 * starts and ends, where its inner content and its attribute JSON are, and
 * the blocks inside it. Content between top-level blocks becomes a freeform
 * block (name null), as `parse_blocks()` does. The tree describes the
 * content; it is never serialized back.
 */
final class BlockParser {

	/**
	 * A block delimiter: opener, closer or void block, with its attribute JSON.
	 * Block attribute JSON never contains `--` (WordPress encodes it), so the
	 * object ends at the first `}` followed by the end of the comment.
	 */
	private const DELIMITER = '~<!--\s+(/)?wp:([a-z][a-z0-9_-]*/)?([a-z][a-z0-9_-]*)\s+(?:(\{.*?\})\s+)?(/)?-->~s';

	/**
	 * Parse content into top-level blocks.
	 *
	 * @param string $content Content.
	 * @return list<ParsedBlock>
	 */
	public static function parse( string $content ): array {
		preg_match_all( self::DELIMITER, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL );

		$top    = array();
		$stack  = array();
		$cursor = 0;

		foreach ( $matches as $match ) {
			$start  = (int) $match[0][1];
			$end    = $start + strlen( (string) $match[0][0] );
			$closer = null !== $match[1][0];
			$name   = ( null === $match[2][0] ? 'core/' : $match[2][0] ) . $match[3][0];
			$void   = null !== $match[5][0];

			if ( array() === $stack && $start > $cursor ) {
				self::freeform( $top, $content, $cursor, $start );
			}

			if ( $closer ) {
				$open = array_pop( $stack );

				if ( null === $open ) {
					continue;
				}

				$open->inner_end = $start;
				$open->end       = $end;
				self::attach( $top, $stack, $open );
				$cursor = $end;
				continue;
			}

			$attributes_start = null === $match[4][0] ? null : (int) $match[4][1];
			$attributes_json  = null === $match[4][0] ? '' : $match[4][0];
			$decoded          = '' === $attributes_json ? array() : json_decode( $attributes_json, true );

			$block = new ParsedBlock(
				$name,
				is_array( $decoded ) ? $decoded : array(),
				$start,
				$end,
				$end,
				$end,
				null === $attributes_start ? -1 : $attributes_start,
				null === $attributes_start ? -1 : $attributes_start + strlen( $attributes_json )
			);

			if ( $void ) {
				self::attach( $top, $stack, $block );
				$cursor = $end;
				continue;
			}

			$stack[] = $block;
		}//end foreach

		// Blocks left open run to the end of the content.
		while ( array() !== $stack ) {
			$open            = array_pop( $stack );
			$open->inner_end = strlen( $content );
			$open->end       = strlen( $content );
			self::attach( $top, $stack, $open );
			$cursor = strlen( $content );
		}

		if ( strlen( $content ) > $cursor ) {
			self::freeform( $top, $content, $cursor, strlen( $content ) );
		}

		return $top;
	}

	/**
	 * Attach a finished block to its parent or the top level.
	 *
	 * @param array       $top   Top-level blocks.
	 * @param array       $stack Open blocks.
	 * @param ParsedBlock $block Block.
	 * @phpstan-param list<ParsedBlock> $top
	 * @phpstan-param list<ParsedBlock> $stack
	 */
	private static function attach( array &$top, array $stack, ParsedBlock $block ): void {
		$parent = end( $stack );

		if ( false === $parent ) {
			$top[] = $block;
			return;
		}

		$parent->children[] = $block;
	}

	/**
	 * Add a freeform block for content between blocks, unless it is only spacing.
	 *
	 * @param array  $top     Top-level blocks.
	 * @param string $content Content.
	 * @param int    $start   Start offset.
	 * @param int    $end     End offset.
	 * @phpstan-param list<ParsedBlock> $top
	 */
	private static function freeform( array &$top, string $content, int $start, int $end ): void {
		if ( '' === trim( substr( $content, $start, $end - $start ) ) ) {
			return;
		}

		$top[] = new ParsedBlock( null, array(), $start, $start, $end, $end );
	}
}
