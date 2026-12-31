<?php
/**
 * Segments classic HTML content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\SegmentedContent;

/**
 * Segments posts stored as classic HTML (the classic editor, or HTML written
 * by hand). Keys start with `html/`, for example `html/p/3` or
 * `html/img/1/@alt`.
 */
final class ClassicSegmenter implements Segmenter {

	/**
	 * Key of the content root.
	 */
	public const ROOT = 'html';

	/**
	 * Create the segmenter.
	 *
	 * @param HtmlSegmenter $html HTML segmenter.
	 */
	public function __construct( private readonly HtmlSegmenter $html ) {
	}

	/**
	 * Segment classic HTML.
	 *
	 * @param string $content HTML.
	 * @return SegmentedContent
	 */
	public function segment( string $content ): SegmentedContent {
		return $this->html->segment( $content, array( array( 0, strlen( $content ) ) ), new HtmlScope( self::ROOT ) )->content( $content, "\n\n" );
	}
}
