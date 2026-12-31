<?php
/**
 * Content formats and their segmenting speed.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Tests\Support\SegmentFixtures;

final class FormatsTest extends TestCase {

	public function test_markers_pick_the_format(): void {
		$this->assertSame( ContentFormat::Markdown, FormatDetector::from_markers( true, false, '<p>x</p>' ) );
		$this->assertSame( ContentFormat::LiveCanvas, FormatDetector::from_markers( true, true, '<p>x</p>' ), 'Built with LiveCanvas after it was written in Markdown.' );
		$this->assertSame( ContentFormat::Blocks, FormatDetector::from_markers( true, false, '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ), 'Moved to the block editor.' );
		$this->assertSame( ContentFormat::LiveCanvas, FormatDetector::from_markers( false, true, '<!-- wp:paragraph -->' ) );
		$this->assertSame( ContentFormat::Blocks, FormatDetector::from_markers( false, false, '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) );
		$this->assertSame( ContentFormat::Html, FormatDetector::from_markers( false, false, '<p>x</p>' ) );
	}

	public function test_each_format_names_its_text_and_the_markers_it_carries(): void {
		$this->assertSame( 'post_content_filtered', ContentFormat::Markdown->text_field() );
		$this->assertSame( array( '_is_githuber_markdown', '_is_githuber_markdown_enabled' ), ContentFormat::Markdown->carried_meta() );
		$this->assertSame( 'post_content', ContentFormat::LiveCanvas->text_field() );
		$this->assertSame( array( '_lc_livecanvas_enabled' ), ContentFormat::LiveCanvas->carried_meta() );
		$this->assertSame( array(), ContentFormat::Blocks->carried_meta() );
		$this->assertSame( array(), ContentFormat::Html->carried_meta() );
	}

	public function test_a_post_with_four_hundred_parts_segments_well_under_a_second(): void {
		$blocks = '';

		for ( $i = 0; $i < 400; $i++ ) {
			$blocks .= "<!-- wp:paragraph -->\n<p>Paragraph {$i} about <a href=\"https://garden.example/{$i}\">beds</a>, <strong>soil</strong> and water.</p>\n<!-- /wp:paragraph -->\n\n";
		}

		$started = microtime( true );
		$content = SegmentFixtures::segmenter( ContentFormat::Blocks )->segment( $blocks );
		$rebuilt = $content->rebuild( array_map( 'strtoupper', $content->texts() ) );
		$elapsed = microtime( true ) - $started;

		$this->assertCount( 400, $content->segments() );
		$this->assertNotSame( $blocks, $rebuilt );
		$this->assertLessThan( 1.0, $elapsed, sprintf( 'Took %.3f s.', $elapsed ) );
	}
}
