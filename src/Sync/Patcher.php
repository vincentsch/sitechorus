<?php
/**
 * Patches byte ranges of content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;

/**
 * Renders content with edits applied: each edit replaces a byte range (or
 * inserts at a position) with the output of a callback. Everything outside
 * the edits is copied byte for byte. An edit may contain other edits; the
 * outer edit's callback decides whether to render them, through
 * `render()` on a part of its range.
 *
 * @phpstan-type Edit array{start:int,end:int,order:int,produce:callable():string}
 */
final class Patcher {

	/**
	 * Edits added so far.
	 *
	 * @var list<Edit>
	 */
	private array $edits = array();

	/**
	 * The edits in the order they apply in, null when one was added since.
	 *
	 * @var list<Edit>|null
	 */
	private ?array $sorted = null;

	/**
	 * Create a patcher.
	 *
	 * @param string $content Original content.
	 */
	public function __construct( private readonly string $content ) {
	}

	/**
	 * Replace a range, or insert at a position when start and end are equal.
	 * Insertions at the same position keep the order they were added in.
	 *
	 * @param int               $start   Start offset.
	 * @param int               $end     End offset.
	 * @param callable():string $produce Produces the new bytes.
	 * @return int The edit's number, to leave it out of a later `render()`.
	 * @throws InvalidArgumentException When the range is outside the content.
	 */
	public function add( int $start, int $end, callable $produce ): int {
		if ( $start < 0 || $end < $start || $end > strlen( $this->content ) ) {
			throw new InvalidArgumentException( 'The range is outside the content.' );
		}

		$order         = count( $this->edits );
		$this->edits[] = array(
			'start'   => $start,
			'end'     => $end,
			'order'   => $order,
			'produce' => $produce,
		);
		$this->sorted  = null;

		return $order;
	}

	/**
	 * The whole content with every edit applied.
	 *
	 * @return string
	 */
	public function render_all(): string {
		return $this->render( 0, strlen( $this->content ), true );
	}

	/**
	 * A range of the content with the edits inside it applied. Insertions at
	 * either end of the range belong to the surrounding content and are left
	 * out unless `$whole` is set.
	 *
	 * @param int   $from  Start offset.
	 * @param int   $to    End offset.
	 * @param bool  $whole Whether the range is the whole content.
	 * @param array $skip  Edits to leave out, such as the removal of a unit being moved.
	 * @phpstan-param list<int> $skip
	 * @return string
	 * @throws InvalidArgumentException When two edits overlap in part.
	 */
	public function render( int $from, int $to, bool $whole = false, array $skip = array() ): string {
		$edits = $this->sorted();
		$low   = 0;
		$high  = count( $edits );

		while ( $low < $high ) {
			$middle = intdiv( $low + $high, 2 );

			if ( $edits[ $middle ]['start'] < $from ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}

		$output = '';
		$cursor = $from;

		for ( $count = count( $edits ); $low < $count && $edits[ $low ]['start'] <= $to; $low++ ) {
			$edit    = $edits[ $low ];
			$outside = $edit['start'] === $edit['end'] ? ! $whole && in_array( $edit['start'], array( $from, $to ), true ) : $edit['end'] > $to;

			// Inside an edit already applied; that edit rendered it or dropped it.
			if ( $edit['start'] < $cursor || $outside || in_array( $edit['order'], $skip, true ) ) {
				continue;
			}

			$output .= substr( $this->content, $cursor, $edit['start'] - $cursor );
			$output .= ( $edit['produce'] )();
			$cursor  = $edit['end'];
		}

		return $output . substr( $this->content, $cursor, $to - $cursor );
	}

	/**
	 * The edits by where they start, insertions first and an edit before
	 * those inside it.
	 *
	 * @return list<Edit>
	 * @throws InvalidArgumentException When two of them overlap in part.
	 */
	private function sorted(): array {
		if ( null !== $this->sorted ) {
			return $this->sorted;
		}

		$edits = $this->edits;
		$open  = array();

		usort(
			$edits,
			static fn ( array $a, array $b ): int => array( $a['start'], $a['start'] === $a['end'] ? 0 : 1, -$a['end'], $a['order'] )
				<=> array( $b['start'], $b['start'] === $b['end'] ? 0 : 1, -$b['end'], $b['order'] )
		);

		foreach ( $edits as $edit ) {
			while ( array() !== $open && end( $open ) <= $edit['start'] ) {
				array_pop( $open );
			}

			if ( array() !== $open && $edit['end'] > end( $open ) ) {
				throw new InvalidArgumentException( 'Two changes overlap.' );
			}

			$open[] = $edit['end'];
		}

		$this->sorted = $edits;

		return $edits;
	}
}
