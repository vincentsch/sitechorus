<?php
/**
 * Segments, units and containers found by a segmenter.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\Unit;

/**
 * What a segmenter found in a text, ready to become a `SegmentedContent`.
 */
final class Parts {

	/**
	 * Segments.
	 *
	 * @var list<Segment>
	 */
	public array $segments = array();

	/**
	 * Units.
	 *
	 * @var list<Unit>
	 */
	public array $units = array();

	/**
	 * Insert positions at the start of containers.
	 *
	 * @var array<string,int|null>
	 */
	public array $containers = array();

	/**
	 * Add what another segmenter found.
	 *
	 * @param Parts $other Parts.
	 */
	public function merge( Parts $other ): void {
		$this->segments   = array_merge( $this->segments, $other->segments );
		$this->units      = array_merge( $this->units, $other->units );
		$this->containers = $other->containers + $this->containers;
	}

	/**
	 * The segmented content.
	 *
	 * @param string $content   The text.
	 * @param string $separator Bytes between two units when the content shows none.
	 * @param string $gap       Pattern of the bytes allowed between two units.
	 * @return SegmentedContent
	 */
	public function content( string $content, string $separator, string $gap = '/^\s*$/' ): SegmentedContent {
		return new SegmentedContent( $content, $this->segments, $this->units, $this->containers, $separator, $gap );
	}
}
