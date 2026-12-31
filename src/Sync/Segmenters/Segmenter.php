<?php
/**
 * Turns a stored text into segments and units.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\SegmentedContent;

/**
 * A segmenter for one content format.
 */
interface Segmenter {

	/**
	 * Segment a stored text.
	 *
	 * @param string $content The format's text of record.
	 * @return SegmentedContent
	 */
	public function segment( string $content ): SegmentedContent;
}
