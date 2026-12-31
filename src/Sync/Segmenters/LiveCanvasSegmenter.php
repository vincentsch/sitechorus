<?php
/**
 * Segments LiveCanvas pages.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\SegmentedContent;

/**
 * Segments pages built with LiveCanvas, which stores plain HTML in the post
 * content. Sections and editable regions (elements with LiveCanvas's
 * `editable` or `lc-helper` attributes) are structure: their attributes are
 * never translated, only the text inside them. An update adds, moves or
 * removes them whole, as the original has them. Keys start with `html/`, as for classic HTML.
 */
final class LiveCanvasSegmenter implements Segmenter {

	/**
	 * Attributes that mark LiveCanvas structure elements.
	 */
	public const STRUCTURE_ATTRIBUTES = array( 'editable', 'lc-helper' );

	/**
	 * Create the segmenter.
	 *
	 * @param HtmlSegmenter $html HTML segmenter.
	 */
	public function __construct( private readonly HtmlSegmenter $html ) {
	}

	/**
	 * Segment a LiveCanvas page.
	 *
	 * @param string $content HTML.
	 * @return SegmentedContent
	 */
	public function segment( string $content ): SegmentedContent {
		$structure = static function ( array $token ): bool {
			if ( in_array( $token['name'], array( 'section', 'main' ), true ) ) {
				return true;
			}

			foreach ( $token['attributes'] as $attribute ) {
				if ( in_array( $attribute['name'], self::STRUCTURE_ATTRIBUTES, true ) ) {
					return true;
				}
			}

			return false;
		};

		return $this->html
			->segment( $content, array( array( 0, strlen( $content ) ) ), new HtmlScope( ClassicSegmenter::ROOT, 'content', true, '', $structure ) )
			->content( $content, "\n" );
	}
}
