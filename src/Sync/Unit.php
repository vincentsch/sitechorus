<?php
/**
 * A block-level piece of content that can be inserted, removed or moved.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * A unit: a block, a paragraph or heading, a list item, a table row, an
 * element around others or a Markdown block element. Units lie inside each
 * other or apart, never across. Every segment belongs to exactly one unit,
 * the innermost one that is no wrapper.
 */
final class Unit {

	/**
	 * The header row of a Markdown table. The line of dashes below it counts
	 * its cells, so the row is never added, moved, replaced or removed
	 * alone, only with its table.
	 */
	public const KIND_TABLE_HEAD = 'table_head';

	/**
	 * An element of classic HTML around other units, such as a `div` or a
	 * `section`. Texts inside it belong to the units in it.
	 */
	public const KIND_WRAPPER = 'wrapper';

	/**
	 * What it is by its markup: a block's name or a wrapper's tag, else its
	 * kind. Only units of the same name answer each other.
	 *
	 * @var string
	 */
	public readonly string $name;

	/**
	 * Create a unit.
	 *
	 * @param string $key       Location in this snapshot, such as `blocks/3` or `html/li/2`.
	 * @param string $kind      What it is: `block`, `paragraph`, `heading`, `list`, `list_item`, `table`, `table_row`, `table_head`, `quote`, `figure`, `code`, `image`, `wrapper` or `other`.
	 * @param string $container Key of the container it sits in (a parent block, list, table or element, or the content root).
	 * @param int    $start     Byte offset where it starts.
	 * @param int    $end       Byte offset where it ends.
	 * @param array  $segments  Keys of the segments that belong to it, in order.
	 * @phpstan-param list<string> $segments
	 * @param string $name      Its name when that is not its kind.
	 * @param bool   $open      Whether it goes on until a blank line: another open unit right below it would become part of it (a line of plain text, a Markdown paragraph).
	 * @param bool   $tight     Whether no blank line may come beside it: it is in an HTML block of Markdown, which ends at one.
	 * @param string $prefix    Markdown: what comes before every line where it stands, such as `> ` in a quote.
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $kind,
		public readonly string $container,
		public readonly int $start,
		public readonly int $end,
		public readonly array $segments = array(),
		string $name = '',
		public readonly bool $open = false,
		public readonly bool $tight = false,
		public readonly string $prefix = ''
	) {
		$this->name = '' === $name ? $kind : $name;
	}

	/**
	 * A copy that lists the segments belonging to it.
	 *
	 * @param array $segments Segment keys.
	 * @phpstan-param list<string> $segments
	 * @return self
	 */
	public function with_segments( array $segments ): self {
		return new self( $this->key, $this->kind, $this->container, $this->start, $this->end, $segments, $this->name, $this->open, $this->tight, $this->prefix );
	}

	/**
	 * A copy for a unit in an HTML block of Markdown.
	 *
	 * @return self
	 */
	public function in_html_block(): self {
		return new self( $this->key, $this->kind, $this->container, $this->start, $this->end, $this->segments, $this->name, false, true );
	}
}
