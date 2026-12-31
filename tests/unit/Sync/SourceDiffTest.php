<?php
/**
 * Unified diffs of a source, and word diffs of one part.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\SourceDiff;

final class SourceDiffTest extends TestCase {

	public function test_equal_texts_have_an_empty_diff(): void {
		$this->assertSame( '', SourceDiff::unified( array( 'a', 'b' ), array( 'a', 'b' ), 'old', 'new' ) );
	}

	public function test_changes_come_in_hunks_with_one_line_of_context(): void {
		$before = array( 'Title', 'One', 'Two', 'Three', 'Four', 'Five', 'Six' );
		$after  = array( 'New title', 'One', 'Two', 'Three', 'Four', 'Six', 'Seven' );

		$this->assertSame(
			implode(
				"\n",
				array(
					'--- post 41 (as translated)',
					'+++ post 41 (now)',
					'@@ -1,2 +1,2 @@',
					'-Title',
					'+New title',
					' One',
					'@@ -5,3 +5,3 @@',
					' Four',
					'-Five',
					' Six',
					'+Seven',
				)
			) . "\n",
			SourceDiff::unified( $before, $after, 'post 41 (as translated)', 'post 41 (now)' )
		);
	}

	public function test_an_addition_to_an_empty_text_starts_at_line_zero(): void {
		$this->assertSame( "--- a\n+++ b\n@@ -0,0 +1,1 @@\n+New\n", SourceDiff::unified( array(), array( 'New' ), 'a', 'b' ) );
	}

	public function test_a_word_diff_marks_the_changed_words_only(): void {
		$this->assertSame(
			array(
				array( ' ', 'Water them ' ),
				array( '-', 'early ' ),
				array( ' ', 'in the ' ),
				array( '-', 'morning' ),
				array( '+', 'evening' ),
				array( ' ', '.' ),
			),
			SourceDiff::words( 'Water them early in the morning.', 'Water them in the evening.' )
		);
	}

	public function test_a_rewritten_phrase_reads_as_one_removal_and_one_addition(): void {
		$this->assertSame(
			array(
				array( ' ', 'Gießen Sie ' ),
				array( '-', 'am besten früh am Morgen' ),
				array( '+', 'morgens, nicht abends' ),
				array( ' ', '. Nasse Blätter.' ),
			),
			SourceDiff::words( 'Gießen Sie am besten früh am Morgen. Nasse Blätter.', 'Gießen Sie morgens, nicht abends. Nasse Blätter.' )
		);
	}

	public function test_markers_are_single_words(): void {
		$this->assertSame(
			array(
				array( ' ', '<1>Mulch</1> keeps the soil ' ),
				array( '+', 'much ' ),
				array( ' ', 'longer moist.' ),
			),
			SourceDiff::words( '<1>Mulch</1> keeps the soil longer moist.', '<1>Mulch</1> keeps the soil much longer moist.' )
		);
		$this->assertSame(
			array(
				array( ' ', 'Read the ' ),
				array( '+', '<1>' ),
				array( ' ', 'guide' ),
				array( '+', '</1>' ),
				array( ' ', '.' ),
			),
			SourceDiff::words( 'Read the guide.', 'Read the <1>guide</1>.' )
		);
	}

	public function test_equal_new_and_empty_texts(): void {
		$this->assertSame( array( array( ' ', 'Same.' ) ), SourceDiff::words( 'Same.', 'Same.' ) );
		$this->assertSame( array( array( '+', 'New part.' ) ), SourceDiff::words( '', 'New part.' ) );
		$this->assertSame( array( array( '-', 'Old part.' ) ), SourceDiff::words( 'Old part.', '' ) );
		$this->assertSame( array(), SourceDiff::words( '', '' ) );
	}
}
