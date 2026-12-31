<?php
/**
 * Parts of a translation that still have the original's text.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\SameAsOriginal;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SyncFixtures;

final class SameAsOriginalTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * A classic page with a paragraph and a list.
	 *
	 * @param string       $title     Title.
	 * @param string       $paragraph The paragraph.
	 * @param list<string> $items     The list items.
	 * @return SegmentedPost
	 */
	private function page( string $title, string $paragraph, array $items ): SegmentedPost {
		$list = '';
		foreach ( $items as $item ) {
			$list .= '<li>' . $item . '</li>';
		}

		return SyncFixtures::post( $title, '<p>' . $paragraph . '</p><ul>' . $list . '</ul>', ContentFormat::Html );
	}

	/**
	 * Compare two posts.
	 *
	 * @param SegmentedPost $original    The original.
	 * @param SegmentedPost $translation The translation.
	 * @return array{count:int,parts:list<array{key:string,text:string}>}
	 */
	private function compare( SegmentedPost $original, SegmentedPost $translation ): array {
		return SameAsOriginal::compare( $original->segments(), $translation->segments() );
	}

	public function test_counts_the_translations_parts_that_still_have_an_original_text_in_the_translations_order(): void {
		$original    = $this->page( 'Blutzucker im Alltag', 'Wer Diabetes hat, misst oft.', array( 'Blutzucker messen und notieren', 'Insulin richtig lagern', 'Mit dem Arzt sprechen' ) );
		$translation = $this->page( 'Blood sugar in daily life', 'People with diabetes measure often.', array( 'Mit dem Arzt sprechen', 'Store insulin correctly', 'Blutzucker messen und notieren' ) );

		$same = $this->compare( $original, $translation );

		$this->assertSame( 2, $same['count'] );
		$this->assertSame( array( 'Mit dem Arzt sprechen', 'Blutzucker messen und notieren' ), array_column( $same['parts'], 'text' ), 'In the translation\'s order, matched by text and not by key.' );

		$keys = array_map( static fn ( $segment ): string => $segment->key, $translation->segments() );
		$this->assertSame( array( $keys[2], $keys[4] ), array_column( $same['parts'], 'key' ), 'The keys are the translation\'s.' );
	}

	public function test_short_texts_never_count_and_three_words_do(): void {
		$items       = array( '42', 'Anna Schmidt', 'Typ 1', 'HbA1c', 'Insulin richtig lagern' );
		$original    = $this->page( 'Typ 1', 'Diabetes Typ 1', $items );
		$translation = $this->page( 'Typ 1', 'Diabetes Typ 1', $items );

		$same = $this->compare( $original, $translation );

		$this->assertSame( array( 'Insulin richtig lagern' ), array_column( $same['parts'], 'text' ), 'A number, a name, "Typ 1" and a term are left out; three words count.' );
		$this->assertSame( 1, $same['count'] );
	}

	public function test_texts_are_compared_trimmed_and_with_runs_of_white_space_collapsed(): void {
		$original    = $this->page( 'Title', "Check  the pots\n every day ", array( 'Water them in the morning' ) );
		$translation = $this->page( 'Titel', "Check the pots every\u{00A0}day", array( 'Water them  in the  morning.' ) );

		$same = $this->compare( $original, $translation );

		$this->assertSame( array( 'Check the pots every day' ), array_column( $same['parts'], 'text' ), 'The full stop makes the list item a different text.' );
	}

	public function test_markers_and_digits_are_no_words_and_marks_belong_to_their_letters(): void {
		$this->assertSame( 2, SameAsOriginal::words( '<1>Blutzucker</1> messen <2/> 120' ) );
		$this->assertSame( 1, SameAsOriginal::words( 'Typ 1' ) );
		$this->assertSame( 3, SameAsOriginal::words( 'Grüße aus Köln' ) );
		$this->assertSame( 3, SameAsOriginal::words( 'रक्त शर्करा मापें' ), 'A vowel sign does not split a word.' );
		$this->assertSame( 'a b c', SameAsOriginal::normalized( "\u{00A0} a \t b\n\nc " ) );
	}

	public function test_lists_20_parts_and_counts_them_all(): void {
		$items = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$items[] = 'Step number ' . str_repeat( 'x', $i ) . ' of the plan';
		}

		$same = $this->compare( $this->page( 'Plan', 'The whole plan.', $items ), $this->page( 'Plan', 'Der ganze Plan.', $items ) );

		$this->assertSame( 25, $same['count'] );
		$this->assertCount( SameAsOriginal::LISTED, $same['parts'] );
		$this->assertSame( $items[0], $same['parts'][0]['text'] );
		$this->assertSame( $items[19], $same['parts'][19]['text'] );
	}

	public function test_a_translation_with_every_text_translated_counts_nothing(): void {
		$original = $this->page( 'Watering tomatoes', 'Water them in the morning.', array( 'Check pots every day.' ) );

		$this->assertSame(
			array(
				'count' => 0,
				'parts' => array(),
			),
			$this->compare( $original, SyncFixtures::german( $original ) )
		);
	}

	public function test_variants_of_one_language_share_their_base_language(): void {
		$this->assertTrue( SameAsOriginal::variants( 'de', 'de-AT' ) );
		$this->assertTrue( SameAsOriginal::variants( 'de-at', 'de' ) );
		$this->assertTrue( SameAsOriginal::variants( 'pt-BR', 'pt-PT' ) );
		$this->assertFalse( SameAsOriginal::variants( 'de', 'en' ) );
		$this->assertFalse( SameAsOriginal::variants( 'en-GB', 'nl' ) );
	}
}
