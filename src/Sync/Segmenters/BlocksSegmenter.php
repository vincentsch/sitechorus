<?php
/**
 * Segments block content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

use SiteChorus\Sync\BlockAttributeRules;
use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Sync\Unit;

/**
 * Segments posts written with blocks. Each block is a unit (`blocks/3`,
 * inner blocks `blocks/3/0`). A block's own HTML is segmented with the HTML
 * rules; text attributes stored in the block comment become segments
 * (`blocks/7/@label`). HTML, code, preformatted and shortcode blocks, and
 * blocks that reference other posts, are kept as they are.
 */
final class BlocksSegmenter implements Segmenter {

	/**
	 * Key of the content root.
	 */
	public const ROOT = 'blocks';

	/**
	 * Blocks whose content is never translated here.
	 */
	public const KEPT = array( 'core/html', 'core/code', 'core/preformatted', 'core/shortcode', 'core/block', 'core/pattern', 'core/template-part' );

	/**
	 * Parts found so far.
	 *
	 * @var Parts
	 */
	private Parts $parts;

	/**
	 * Content being segmented.
	 *
	 * @var string
	 */
	private string $content = '';

	/**
	 * Create the segmenter.
	 *
	 * @param HtmlSegmenter       $html  HTML segmenter.
	 * @param BlockAttributeRules $rules Which comment attributes are translated.
	 */
	public function __construct( private readonly HtmlSegmenter $html, private readonly BlockAttributeRules $rules ) {
	}

	/**
	 * Segment block content.
	 *
	 * @param string $content Content.
	 * @return SegmentedContent
	 */
	public function segment( string $content ): SegmentedContent {
		$this->content = $content;
		$this->parts   = new Parts();
		$blocks        = BlockParser::parse( $content );

		$this->parts->containers[ self::ROOT ] = array() === $blocks ? 0 : $blocks[0]->start;

		foreach ( $blocks as $index => $block ) {
			$this->block( $block, self::ROOT . '/' . $index, self::ROOT );
		}

		return $this->parts->content( $content, "\n\n" );
	}

	/**
	 * Segment one block and its inner blocks.
	 *
	 * @param ParsedBlock $block     Block.
	 * @param string      $path      Its key.
	 * @param string      $container Key of its container.
	 */
	private function block( ParsedBlock $block, string $path, string $container ): void {
		$this->parts->units[]             = new Unit( $path, 'block', $container, $block->start, $block->end, array(), $block->name ?? 'freeform' );
		$this->parts->containers[ $path ] = array() === $block->children ? null : $block->children[0]->start;

		if ( null !== $block->name && in_array( $block->name, self::KEPT, true ) ) {
			return;
		}

		if ( null !== $block->name ) {
			$this->comment_attributes( $block, $path );
		}

		$this->parts->merge(
			$this->html->segment(
				$this->content,
				$block->html_ranges(),
				new HtmlScope( $path, 'content', null === $block->name, $path )
			)
		);

		foreach ( $block->children as $index => $child ) {
			$this->block( $child, $path . '/' . $index, $path );
		}
	}

	/**
	 * Segments for text attributes stored in the block comment.
	 *
	 * @param ParsedBlock $block Block.
	 * @param string      $path  Its key.
	 */
	private function comment_attributes( ParsedBlock $block, string $path ): void {
		$names = $this->rules->translatable( (string) $block->name );

		if ( array() === $names || $block->attributes_start < 0 ) {
			return;
		}

		$ranges = JsonRanges::of( $this->content, $block->attributes_start, $block->attributes_end );

		foreach ( $names as $name ) {
			$value = $block->attributes[ $name ] ?? null;
			$range = $ranges[ $name ] ?? null;

			if ( ! is_string( $value ) || null === $range || '"' !== $this->content[ $range[0] ] || ! HtmlSegmenter::has_words( $value ) || HtmlSegmenter::has_markers( $value ) || self::is_address( $value ) ) {
				continue;
			}

			$this->parts->segments[] = new Segment(
				$path . '/@' . $name,
				Segment::KIND_FIELD,
				'content',
				$value,
				SegmentHash::of( $value ),
				$range[0],
				$range[1],
				Destination::BlockAttribute,
				array(),
				$path
			);
		}//end foreach
	}

	/**
	 * Whether a value is a URL or an email address rather than text.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_address( string $value ): bool {
		return 1 === preg_match( '~^\s*(?:(?:https?|ftp|mailto|tel):|/|#|www\.)\S*\s*$|^\s*\S+@\S+\.\S+\s*$~i', $value );
	}
}
