<?php
/**
 * A block found by the block parser.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

/**
 * One block with byte offsets into the content it was read from.
 */
final class ParsedBlock {

	/**
	 * Blocks inside this one, in order.
	 *
	 * @var list<ParsedBlock>
	 */
	public array $children = array();

	/**
	 * Create a block.
	 *
	 * @param string|null  $name             Block name such as `core/paragraph`; null for freeform content.
	 * @param array<mixed> $attributes       Attributes from the block comment.
	 * @param int          $start            Where the opening comment (or the freeform content) starts.
	 * @param int          $inner_start      Where the inner content starts.
	 * @param int          $inner_end        Where the inner content ends.
	 * @param int          $end              Where the closing comment ends.
	 * @param int          $attributes_start Where the attribute JSON starts, or -1.
	 * @param int          $attributes_end   Where the attribute JSON ends, or -1.
	 */
	public function __construct(
		public readonly ?string $name,
		public readonly array $attributes,
		public readonly int $start,
		public readonly int $inner_start,
		public int $inner_end,
		public int $end,
		public readonly int $attributes_start = -1,
		public readonly int $attributes_end = -1
	) {
	}

	/**
	 * The block's own HTML: its inner content without the inner blocks.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	public function html_ranges(): array {
		$ranges = array();
		$cursor = $this->inner_start;

		foreach ( $this->children as $child ) {
			$ranges[] = array( $cursor, $child->start );
			$cursor   = $child->end;
		}

		$ranges[] = array( $cursor, $this->inner_end );

		return $ranges;
	}
}
