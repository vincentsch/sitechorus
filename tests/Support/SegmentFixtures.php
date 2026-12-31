<?php
/**
 * Segmenters and fixtures for tests of the sync engine.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Sync\BlockAttributeRules;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Protection;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\Segmenters\BlocksSegmenter;
use SiteChorus\Sync\Segmenters\ClassicSegmenter;
use SiteChorus\Sync\Segmenters\HtmlSegmenter;
use SiteChorus\Sync\Segmenters\LiveCanvasSegmenter;
use SiteChorus\Sync\Segmenters\MarkdownSegmenter;
use SiteChorus\Sync\Segmenters\Segmenter;

/**
 * The plugin-free fixtures of the four formats, and segmenters set up the
 * way a site with WordPress's core blocks sets them up.
 */
final class SegmentFixtures {

	/**
	 * Fixture files by name, with their format.
	 */
	public const FILES = array(
		'blocks-post.html'       => ContentFormat::Blocks,
		'blocks-spacing.html'    => ContentFormat::Blocks,
		'classic-page.html'      => ContentFormat::Html,
		'classic-crlf-post.html' => ContentFormat::Html,
		'markdown-post.md'       => ContentFormat::Markdown,
		'livecanvas-page.html'   => ContentFormat::LiveCanvas,
	);

	/**
	 * A fixture's content.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	public static function read( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/formats/' . $name );
	}

	/**
	 * A fixture, segmented.
	 *
	 * @param string $name File name.
	 * @return SegmentedContent
	 */
	public static function segmented( string $name ): SegmentedContent {
		return self::segmenter( self::FILES[ $name ] )->segment( self::read( $name ) );
	}

	/**
	 * The segmenter of a format.
	 *
	 * @param ContentFormat $format Format.
	 * @return Segmenter
	 */
	public static function segmenter( ContentFormat $format ): Segmenter {
		$protection = self::protection();
		$html       = new HtmlSegmenter( $protection );

		return match ( $format ) {
			ContentFormat::Blocks => new BlocksSegmenter( $html, self::block_rules() ),
			ContentFormat::Markdown => MarkdownSegmenter::with( $protection ),
			ContentFormat::LiveCanvas => new LiveCanvasSegmenter( $html ),
			ContentFormat::Html => new ClassicSegmenter( $html ),
		};
	}

	/**
	 * Protection rules with a few registered shortcodes.
	 *
	 * @return Protection
	 */
	public static function protection(): Protection {
		return new Protection( array( 'caption', 'gallery', 'contact-form-7', 'garden_calendar', 'lc_get_posts' ) );
	}

	/**
	 * Block attribute rules with definitions as WordPress's core blocks register them.
	 *
	 * @return BlockAttributeRules
	 */
	public static function block_rules(): BlockAttributeRules {
		$definitions = array(
			'core/search'          => array(
				'label'       => array(
					'type' => 'string',
					'role' => 'content',
				),
				'showLabel'   => array(
					'type'    => 'boolean',
					'default' => true,
				),
				'placeholder' => array(
					'type'    => 'string',
					'default' => '',
					'role'    => 'content',
				),
				'buttonText'  => array(
					'type' => 'string',
					'role' => 'content',
				),
			),
			'core/button'          => array(
				'url'        => array(
					'type'      => 'string',
					'source'    => 'attribute',
					'selector'  => 'a',
					'attribute' => 'href',
					'role'      => 'content',
				),
				'text'       => array(
					'type'     => 'rich-text',
					'source'   => 'rich-text',
					'selector' => 'a',
					'role'     => 'content',
				),
				'linkTarget' => array(
					'type'      => 'string',
					'source'    => 'attribute',
					'selector'  => 'a',
					'attribute' => 'target',
					'role'      => 'content',
				),
			),
			'core/image'           => array(
				'url' => array(
					'type'      => 'string',
					'source'    => 'attribute',
					'selector'  => 'img',
					'attribute' => 'src',
					'role'      => 'content',
				),
				'alt' => array(
					'type'      => 'string',
					'source'    => 'attribute',
					'selector'  => 'img',
					'attribute' => 'alt',
					'default'   => '',
					'role'      => 'content',
				),
				'id'  => array(
					'type' => 'number',
					'role' => 'content',
				),
			),
			'core/paragraph'       => array(
				'content' => array(
					'type'     => 'rich-text',
					'source'   => 'rich-text',
					'selector' => 'p',
					'role'     => 'content',
				),
				'dropCap' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
			'core/navigation-link' => array(
				'label' => array(
					'type' => 'string',
					'role' => 'content',
				),
				'url'   => array(
					'type' => 'string',
					'role' => 'content',
				),
				'id'    => array(
					'type' => 'number',
					'role' => 'content',
				),
			),
		);

		return new BlockAttributeRules( static fn ( string $name ): ?array => $definitions[ $name ] ?? null );
	}
}
