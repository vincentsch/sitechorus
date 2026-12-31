<?php
/**
 * Inserting, removing, moving and replacing units.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Tests\Support\SegmentFixtures;

final class UnitOperationsTest extends TestCase {

	public function test_insert_a_paragraph_block_from_the_original(): void {
		$source = SegmentFixtures::segmented( 'blocks-post.html' );
		$target = $this->translation( $source );
		$after  = $this->unit_end( $target, 'blocks/0' );

		$result = $target->edit()->insert( $source, 'blocks/1', array( 'blocks/1/p' => 'Gieße <1>morgens</1>.' ), 'blocks/0' )->apply();

		$this->assertSame(
			substr( $target->content, 0, $after )
				. "\n\n<!-- wp:paragraph -->\n<p>Gieße <a href=\"https://garden.example/morning\" target=\"_blank\" rel=\"noreferrer noopener\">morgens</a>.</p>\n<!-- /wp:paragraph -->"
				. substr( $target->content, $after ),
			$result
		);
	}

	public function test_insert_a_list_item_block_and_a_classic_list_item(): void {
		$source = SegmentFixtures::segmented( 'blocks-post.html' );
		$target = $this->translation( $source );
		$after  = $this->unit_end( $target, 'blocks/2/0' );

		$this->assertSame(
			substr( $target->content, 0, $after ) . "\n\n<!-- wp:list-item -->\n<li>Geduld</li>\n<!-- /wp:list-item -->" . substr( $target->content, $after ),
			$target->edit()->insert( $source, 'blocks/2/2', array( 'blocks/2/2/li' => 'Geduld' ), 'blocks/2/0' )->apply()
		);

		$classic = SegmentFixtures::segmented( 'classic-page.html' );
		$german  = $this->translation( $classic );
		$after   = $this->unit_end( $german, 'html/li/2' );

		$this->assertSame(
			substr( $german->content, 0, $after ) . "\n\t<li>Bohnen, Erbsen &amp; Linsen</li>" . substr( $german->content, $after ),
			$german->edit()->insert( $classic, 'html/li/1', array( 'html/li/1' => 'Bohnen, Erbsen & Linsen' ), 'html/li/2' )->apply()
		);
	}

	public function test_a_unit_whose_container_is_missing_inserts_its_enclosing_unit(): void {
		$source = SegmentFixtures::segmented( 'blocks-post.html' );

		$this->assertSame( 'blocks/2/1/0', $source->enclosing_unit( 'blocks/2/1/0/0' )?->key, 'A list item of a nested list is enclosed by that list.' );
		$this->assertSame( 'blocks/3/table', $source->enclosing_unit( 'blocks/3/tr/1' )?->key );
		$this->assertNull( $source->enclosing_unit( 'blocks/1' ) );
	}

	public function test_remove_a_paragraph_with_the_spacing_before_it(): void {
		$target = $this->translation( SegmentFixtures::segmented( 'blocks-post.html' ) );

		$this->assertSame(
			substr( $target->content, 0, $this->unit_end( $target, 'blocks/0' ) ) . substr( $target->content, $this->unit_end( $target, 'blocks/1' ) ),
			$target->edit()->remove( 'blocks/1' )->apply()
		);

		$first = (int) $target->unit( 'blocks/0' )?->start;
		$this->assertSame(
			substr( $target->content, 0, $first ) . substr( $target->content, (int) $target->unit( 'blocks/1' )?->start ),
			$target->edit()->remove( 'blocks/0' )->apply(),
			'The first unit takes the spacing after it.'
		);
	}

	public function test_move_a_translated_paragraph_keeps_its_text(): void {
		$target = $this->translation( SegmentFixtures::segmented( 'blocks-post.html' ) );
		$moved  = $target->fragment( 'blocks/1' );
		$end0   = $this->unit_end( $target, 'blocks/0' );
		$end1   = $this->unit_end( $target, 'blocks/1' );
		$end3   = $this->unit_end( $target, 'blocks/3' );

		$this->assertStringContainsString( 'WATER IN THE', $moved );
		$this->assertSame(
			substr( $target->content, 0, $end0 ) . substr( $target->content, $end1, $end3 - $end1 ) . "\n\n" . $moved . substr( $target->content, $end3 ),
			$target->edit()->move( 'blocks/1', 'blocks/3' )->apply()
		);

		$start = (int) $target->unit( 'blocks/4/0' )?->start;
		$end40 = $this->unit_end( $target, 'blocks/4/0' );
		$end41 = $this->unit_end( $target, 'blocks/4/1' );

		$this->assertSame(
			substr( $target->content, 0, $start ) . $target->fragment( 'blocks/4/1' ) . "\n\n" . substr( $target->content, $start, $end40 - $start ) . substr( $target->content, $end41 ),
			$target->edit()->move( 'blocks/4/1', null )->apply(),
			'Moved to the start of its quote.'
		);
	}

	public function test_replace_a_table_row_whose_cells_changed(): void {
		$original = SegmentFixtures::read( 'blocks-post.html' );
		$target   = $this->translation( SegmentFixtures::segmented( 'blocks-post.html' ) );
		$changed  = SegmentFixtures::segmenter( ContentFormat::Blocks )->segment( str_replace( '<tr><td>August</td><td>Four</td></tr>', '<tr><td>August</td><td>Four</td><td>Daily</td></tr>', $original ) );
		$row      = $target->unit( 'blocks/3/tr/2' );

		$this->assertSame( array( 'blocks/3/td/2', 'blocks/3/td/3', 'blocks/3/td/4' ), $changed->unit( 'blocks/3/tr/2' )?->segments );
		$this->assertNotNull( $row );
		$this->assertSame(
			substr( $target->content, 0, $row->start ) . '<tr><td>AUGUST</td><td>VIER</td><td>Täglich</td></tr>' . substr( $target->content, $row->end ),
			$target->edit()->replace(
				'blocks/3/tr/2',
				$changed,
				'blocks/3/tr/2',
				array(
					'blocks/3/td/2' => 'AUGUST',
					'blocks/3/td/3' => 'VIER',
					'blocks/3/td/4' => 'Täglich',
				)
			)->apply()
		);
	}

	public function test_markdown_units_insert_remove_and_move_with_their_line_structure(): void {
		$source = SegmentFixtures::segmented( 'markdown-post.md' );
		$target = $this->translation( $source );

		$result = $target->edit()
			->insert( $source, 'md/4/li/1', array( 'md/4/li/1' => 'Lass den Teig ruhen.' ), 'md/4/li/2' )
			->remove( 'md/1' )
			->move( 'md/2', 'md/3' )
			->apply();

		$this->assertStringContainsString( "3. SHAPE IT WITH WET HANDS.\n2. Lass den Teig ruhen.\n\n> RYE", $result );
		$this->assertStringNotContainsString( 'KNEADING', $result );
		$this->assertStringContainsString( "  - IF IT SMELLS OF NAIL POLISH, FEED IT TWICE\n- [ ] A BANNETON (OPTIONAL)\n\n## WHAT YOU NEED\n\n1. MIX", $result );
		$this->assertStringStartsWith( "# BAKING RYE BREAD WITH A SLOW STARTER\n\n- 500 G RYE FLOUR", $result );
		$this->assertSame( SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( $result )->segment( 'md/3/li/3' )?->text, 'Lass den Teig ruhen.' );
	}

	public function test_texts_and_operations_apply_together_and_leave_added_content_alone(): void {
		$source = SegmentFixtures::segmented( 'blocks-post.html' );
		$added  = "<!-- wp:paragraph -->\n<p>A note a person added to the translation.</p>\n<!-- /wp:paragraph -->\n\n";
		$target = SegmentFixtures::segmenter( ContentFormat::Blocks )->segment( str_replace( '<!-- wp:table -->', $added . '<!-- wp:table -->', $this->translation( $source )->content ) );

		$result = $target->edit()
			->texts( array( 'blocks/1/p' => 'Gieße <1>morgens</1>.' ) )
			->move( 'blocks/1', 'blocks/2' )
			->remove( 'blocks/5' )
			->insert( $source, 'blocks/4', $source->texts(), 'blocks/2' )
			->apply();

		$this->assertStringContainsString( $added, $result );
		$this->assertStringContainsString( '<p>Gieße <a href="https://garden.example/morning" target="_blank" rel="noreferrer noopener">morgens</a>.</p>', $result );
		$this->assertStringNotContainsString( 'WATER IN THE', $result );
		$this->assertStringNotContainsString( 'NOT THE PLANT', $result, 'The quote was removed.' );
		$this->assertStringContainsString( 'Water the soil, not the plant.', $result, 'The original quote was inserted.' );
		$this->assertLessThan( strpos( $result, 'Gieße' ), strpos( $result, 'PATIENCE' ) );
		$this->assertLessThan( strpos( $result, 'Water the soil' ), strpos( $result, 'Gieße' ), 'Units placed after the same unit keep their order.' );
	}

	public function test_operations_are_checked(): void {
		$source = SegmentFixtures::segmented( 'blocks-post.html' );
		$target = $this->translation( $source );

		foreach (
			array(
				'other container' => static fn () => $target->edit()->move( 'blocks/2/0', 'blocks/1' ),
				'unknown unit'    => static fn () => $target->edit()->remove( 'blocks/99' ),
				'missing text'    => static fn () => $target->edit()->insert( $source, 'blocks/3', array( 'blocks/3/td/0' => 'Juni' ), 'blocks/2' ),
				'unknown key'     => static fn () => $target->edit()->texts( array( 'blocks/1/x' => 'X' ) ),
				'circle'          => static fn () => $target->edit()->move( 'blocks/1', 'blocks/2' )->move( 'blocks/2', 'blocks/1' )->apply(),
				'empty container' => static fn () => $target->edit()->insert( $source, 'blocks/1', $source->texts(), null, 'blocks/1' ),
			) as $case => $operation
		) {
			try {
				$operation();
				$this->fail( $case );
			} catch ( InvalidArgumentException $error ) {
				$this->assertNotSame( '', $error->getMessage(), $case );
			}
		}
	}

	/**
	 * A translation: the original with every text upper-cased.
	 *
	 * @param SegmentedContent $source Original.
	 * @return SegmentedContent
	 */
	private function translation( SegmentedContent $source ): SegmentedContent {
		$format = str_starts_with( (string) array_key_first( $source->texts() ), 'md/' ) ? ContentFormat::Markdown : ( str_starts_with( (string) array_key_first( $source->texts() ), 'html/' ) ? ContentFormat::Html : ContentFormat::Blocks );

		return SegmentFixtures::segmenter( $format )->segment( $source->rebuild( array_map( 'mb_strtoupper', $source->texts() ) ) );
	}

	public function test_units_without_spacing_between_them_move_and_remove_whole(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Html )->segment( '<p>One</p><p>Two</p><p>Three</p>' );

		$this->assertSame( '<p>One</p><p>Three</p><p>Two</p>', $content->edit()->move( 'html/p/1', 'html/p/2' )->apply() );
		$this->assertSame( '<p>Three</p><p>One</p><p>Two</p>', $content->edit()->move( 'html/p/2', null )->apply() );
		$this->assertSame( '<p>Two</p><p>Three</p><p>One</p>', $content->edit()->move( 'html/p/0', 'html/p/2' )->apply() );
		$this->assertSame( '<p>One</p><p>Three</p>', $content->edit()->remove( 'html/p/1' )->apply() );
		$this->assertSame(
			'<p>Drei</p><p>One</p>',
			$content->edit()->texts( array( 'html/p/2' => 'Drei' ) )->move( 'html/p/2', null )->remove( 'html/p/1' )->apply()
		);

		$markdown = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( "- One\n- Two\n- Three" );
		$this->assertSame( "- One\n- Three\n- Two", $markdown->edit()->move( 'md/0/li/1', 'md/0/li/2' )->apply() );
	}

	/**
	 * Where a unit ends.
	 *
	 * @param SegmentedContent $content Content.
	 * @param string           $key     Unit key.
	 * @return int
	 */
	private function unit_end( SegmentedContent $content, string $key ): int {
		return (int) $content->unit( $key )?->end;
	}
}
