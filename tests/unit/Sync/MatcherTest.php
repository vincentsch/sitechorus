<?php
/**
 * Aligning two versions of a post.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\Alignment;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Matcher;
use SiteChorus\Sync\MatchItem;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SegmentFixtures;
use SiteChorus\Tests\Support\SyncFixtures;

final class MatcherTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * Align two versions and describe the result by text: pairs as
	 * "old → new (type)", then removed and added texts.
	 *
	 * @param SegmentedPost $before Old version.
	 * @param SegmentedPost $after  New version.
	 * @param bool          $positional Whether the matcher pairs by position.
	 * @param bool          $rewritten  Whether it also follows rewritten parts.
	 * @return array{same:int,moved:list<string>,changed:list<string>,removed:list<string>,added:list<string>}
	 */
	private function compare( SegmentedPost $before, SegmentedPost $after, bool $positional = false, bool $rewritten = false ): array {
		$old       = array_map( array( MatchItem::class, 'of' ), $before->segments() );
		$new       = array_map( array( MatchItem::class, 'of' ), $after->segments() );
		$alignment = ( new Matcher( $positional, $rewritten ) )->align( $old, $new );
		$result    = array(
			'same'    => 0,
			'moved'   => array(),
			'changed' => array(),
			'removed' => array(),
			'added'   => array(),
		);

		foreach ( $alignment->pairs() as $o => list( $n, $type ) ) {
			if ( Alignment::SAME === $type ) {
				++$result['same'];
			} elseif ( Alignment::MOVED === $type ) {
				$result['moved'][] = $new[ $n ]->text;
			} else {
				$result['changed'][] = $old[ $o ]->text . ' → ' . $new[ $n ]->text;
			}
		}

		foreach ( $alignment->removed() as $o ) {
			$result['removed'][] = $old[ $o ]->text;
		}

		foreach ( $alignment->added() as $n ) {
			$result['added'][] = $new[ $n ]->text;
		}

		return $result;
	}

	/**
	 * The blocks fixture with a replacement applied.
	 *
	 * @param array<string,string> $replacements Search and replace pairs.
	 * @param string               $title        Title.
	 * @return SegmentedPost
	 */
	private function blocks( array $replacements = array(), string $title = 'Watering tomatoes' ): SegmentedPost {
		return SyncFixtures::fixture( 'blocks-post.html', $title, strtr( SegmentFixtures::read( 'blocks-post.html' ), $replacements ) );
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->\n\n";
	}

	public function test_an_unchanged_post_matches_part_for_part(): void {
		$result = $this->compare( $this->blocks(), $this->blocks() );

		$this->assertSame( count( $this->blocks()->segments() ), $result['same'] );
		$this->assertSame( array(), array_merge( $result['moved'], $result['changed'], $result['removed'], $result['added'] ) );
	}

	public function test_a_typo_fix_and_a_rewritten_sentence_are_changes(): void {
		$after = $this->blocks(
			array(
				'Rough amounts for a sunny bed'  => 'Rough amounts for a sunny bed.',
				'Patience'                       => 'Patienec',
				'Water the soil, not the plant.' => 'Always pour the water on the soil and never over the plant.',
			)
		);

		$result = $this->compare( $this->blocks(), $after );

		$this->assertSame(
			array(
				'Patience → Patienec',
				'Rough amounts for a sunny bed → Rough amounts for a sunny bed.',
				'Water the soil, not the plant. → Always pour the water on the soil and never over the plant.',
			),
			$result['changed']
		);
		$this->assertSame( array(), array_merge( $result['moved'], $result['removed'], $result['added'] ) );
	}

	public function test_a_changed_title_is_a_change_of_the_title(): void {
		$result = $this->compare( $this->blocks(), $this->blocks( array(), 'Watering tomatoes in summer' ) );

		$this->assertSame( array( 'Watering tomatoes → Watering tomatoes in summer' ), $result['changed'] );
	}

	public function test_paragraphs_moved_up_and_down_keep_their_match(): void {
		$content = SegmentFixtures::read( 'classic-page.html' );
		$moved   = str_replace(
			array( "<blockquote>Gardening is a slow way to be happy.</blockquote>\n", "<h2>About our allotment</h2>\n" ),
			array( '', "<h2>About our allotment</h2>\n<blockquote>Gardening is a slow way to be happy.</blockquote>\n" ),
			$content
		);
		$down    = str_replace( "<h3>What we grow</h3>\n", '', $moved ) . "<h3>What we grow</h3>\n";

		$result = $this->compare( SyncFixtures::fixture( 'classic-page.html' ), SyncFixtures::fixture( 'classic-page.html', 'Watering tomatoes', $down ) );

		$this->assertEqualsCanonicalizing( array( 'Gardening is a slow way to be happy.', 'What we grow' ), $result['moved'] );
		$this->assertSame( array(), array_merge( $result['changed'], $result['removed'], $result['added'] ) );
	}

	public function test_inserted_and_deleted_paragraphs(): void {
		$content = SegmentFixtures::read( 'blocks-post.html' );
		$after   = str_replace( self::paragraph( 'Water in the <a href="https://garden.example/morning" target="_blank" rel="noreferrer noopener">morning</a>, not at noon, and keep the leaves dry.' ), '', $content );
		$after   = str_replace( '<!-- wp:buttons -->', self::paragraph( 'Mulch keeps the soil moist for days.' ) . '<!-- wp:buttons -->', $after );

		$this->assertNotSame( $content, $after );

		$result = $this->compare( $this->blocks(), $this->blocks( array( $content => $after ) ) );

		$this->assertSame( array( 'Water in the <1>morning</1>, not at noon, and keep the leaves dry.' ), $result['removed'] );
		$this->assertSame( array( 'Mulch keeps the soil moist for days.' ), $result['added'] );
		$this->assertSame( array(), array_merge( $result['moved'], $result['changed'] ) );
	}

	public function test_a_split_or_merged_paragraph_is_removed_and_added(): void {
		$markdown = SegmentFixtures::read( 'markdown-post.md' );
		$split    = str_replace(
			'Rye needs **time**, not kneading. Feed the starter the evening before and keep it at *room temperature*.',
			"Rye needs **time**, not kneading.\n\nFeed the starter the evening before and keep it at *room temperature*.",
			$markdown
		);

		$result = $this->compare( SyncFixtures::fixture( 'markdown-post.md' ), SyncFixtures::fixture( 'markdown-post.md', 'Watering tomatoes', $split ) );

		$this->assertSame( array( 'Rye needs <1>time</1>, not kneading. Feed the starter the evening before and keep it at <2>room temperature</2>.' ), $result['removed'] );
		$this->assertSame( array( 'Rye needs <1>time</1>, not kneading.', 'Feed the starter the evening before and keep it at <1>room temperature</1>.' ), $result['added'] );
		$this->assertSame( array(), $result['changed'] );

		$merged = $this->compare( SyncFixtures::fixture( 'markdown-post.md', 'Watering tomatoes', $split ), SyncFixtures::fixture( 'markdown-post.md' ) );

		$this->assertSame( $result['added'], $merged['removed'] );
		$this->assertSame( $result['removed'], $merged['added'] );
	}

	public function test_reordered_list_items_move(): void {
		$after = $this->blocks(
			array(
				"<li>A watering can with a long spout</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Mulch made of straw" => "<li>Mulch made of straw</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>A watering can with a long spout",
			)
		);

		$blocks = $this->compare( $this->blocks(), $after );
		$this->assertCount( 1, $blocks['moved'] );
		$this->assertSame( array(), array_merge( $blocks['changed'], $blocks['removed'], $blocks['added'] ) );

		$classic = str_replace( "\t<li>Tomatoes and peppers</li>\n\t<li>Beans, peas &amp; lentils</li>\n\t<li>Herbs <em>(mostly basil)</em></li>", "\t<li>Herbs <em>(mostly basil)</em></li>\n\t<li>Tomatoes and peppers</li>\n\t<li>Beans, peas &amp; lentils</li>", SegmentFixtures::read( 'classic-page.html' ) );
		$result  = $this->compare( SyncFixtures::fixture( 'classic-page.html' ), SyncFixtures::fixture( 'classic-page.html', 'Watering tomatoes', $classic ) );

		$this->assertSame( array( 'Herbs <1>(mostly basil)</1>' ), $result['moved'] );
		$this->assertSame( array(), array_merge( $result['changed'], $result['removed'], $result['added'] ) );
	}

	public function test_a_paragraph_put_into_a_quote_or_taken_out_of_one_moves(): void {
		$plain  = SyncFixtures::post( 'Beans', "Water early.\n\nMulch.\n\nWater early.", ContentFormat::Markdown );
		$quoted = SyncFixtures::post( 'Beans', "> Water early.\n>\n> Mulch.\n\nWater early.", ContentFormat::Markdown );

		foreach ( array( array( $plain, $quoted ), array( $quoted, $plain ) ) as list( $before, $after ) ) {
			$result = $this->compare( $before, $after );

			$this->assertSame( array( 'Water early.', 'Mulch.' ), $result['moved'] );
			$this->assertSame( array(), array_merge( $result['changed'], $result['removed'], $result['added'] ) );
		}

		// Other words are another text, there as anywhere.
		$result = $this->compare( $plain, SyncFixtures::post( 'Beans', "Water early.\n\n> Mulch well.\n\nWater early.", ContentFormat::Markdown ) );

		$this->assertSame( array( array( 'Mulch.' ), array( 'Mulch well.' ) ), array( $result['removed'], $result['added'] ) );
	}

	public function test_a_combination_of_edits(): void {
		$content = SegmentFixtures::read( 'livecanvas-page.html' );
		$after   = str_replace(
			array(
				'We bring the plants and put them in the ground.',
				"<li>Perennials</li>\n\t\t\t\t\t\t<li>Climbers</li>",
				'<p>A drawing of your garden with plants that suit the light.</p>',
				'<h1 class="display-4">Gardens that grow with you</h1>',
			),
			array(
				'We bring the plants and plant them in the ground.',
				"<li>Climbers</li>\n\t\t\t\t\t\t<li>Perennials</li>\n\t\t\t\t\t\t<li>Bulbs</li>",
				"<p>A drawing of your garden with plants that suit the light.</p>\n\t\t\t\t\t<p>We send it within a week.</p>",
				'<h1 class="display-4">Gardens that grow</h1>',
			),
			$content
		);

		$result = $this->compare( SyncFixtures::fixture( 'livecanvas-page.html', 'Garden care' ), SyncFixtures::fixture( 'livecanvas-page.html', 'Garden care in Kassel', $after ) );

		$this->assertSame(
			array(
				'Garden care → Garden care in Kassel',
				'Gardens that grow with you → Gardens that grow',
				'We bring the plants and put them in the ground. → We bring the plants and plant them in the ground.',
			),
			$result['changed']
		);
		$this->assertCount( 1, $result['moved'] );
		$this->assertSame( array( 'We send it within a week.', 'Bulbs' ), $result['added'] );
		$this->assertSame( array(), $result['removed'] );
	}

	public function test_unrelated_text_in_the_same_place_is_not_a_change_unless_paired_by_position(): void {
		$after = $this->blocks( array( 'Your tomatoes will thank you.' => 'Order seeds before March.' ) );

		$result = $this->compare( $this->blocks(), $after );
		$this->assertSame( array( 'Your tomatoes will thank you.' ), $result['removed'] );
		$this->assertSame( array( 'Order seeds before March.' ), $result['added'] );

		$positional = $this->compare( $this->blocks(), $after, true );
		$this->assertSame( array( 'Your tomatoes will thank you. → Order seeds before March.' ), $positional['changed'], 'A rewrite by a person in place is followed by position.' );
	}

	public function test_a_part_a_person_wrote_anew_is_followed_beside_one_of_their_own(): void {
		$old    = array( 'Water in the morning.', 'Feed them once a week.', 'That is all.' );
		$page   = static fn ( array $texts ): SegmentedPost => SyncFixtures::post( 'Beans', implode( "\n\n", array_map( static fn ( string $text ): string => "<p>$text</p>", $texts ) ), ContentFormat::Html );
		$own    = 'Our own tip: ask the neighbours!';
		$anew   = 'Nothing beats coffee grounds.';
		$before = $page( $old );

		// The one in its place comes first, so of two the first is the one written anew.
		$result = $this->compare( $before, $page( array( $old[0], $anew, $own, $old[2] ) ), true, true );
		$this->assertSame( array( "$old[1] → $anew" ), $result['changed'] );
		$this->assertSame( array( $own ), $result['added'] );
		$this->assertSame( array(), $result['removed'] );

		// One that still resembles the old text is it, wherever it stands.
		$result = $this->compare( $before, $page( array( $old[0], $own, 'Feed them twice a week.', $old[2] ) ), true, true );
		$this->assertSame( array( "$old[1] → Feed them twice a week." ), $result['changed'] );
		$this->assertSame( array( $own ), $result['added'] );
	}
	public function test_a_part_that_reads_back_as_two_is_none_of_them(): void {
		$page   = static fn ( string ...$texts ): SegmentedPost => SyncFixtures::post( 'Beans', implode( "\n\n", array_map( static fn ( string $text ): string => "<p>$text</p>", $texts ) ), ContentFormat::Html );
		$before = $page( 'Water in the morning.', 'We grow vegetables. Everyone is welcome on Saturdays.', 'That is all.' );
		$after  = $page( 'Water in the morning.', 'We grow vegetables.', 'Everyone is welcome on Saturdays.', 'That is all.' );

		// What was written has to be there as it was written (`BaselineWriter`).
		$this->assertSame( array(), $this->compare( $before, $after, true )['changed'] );

		// What a person made of it later is followed.
		$this->assertCount( 1, $this->compare( $before, $after, true, true )['changed'] );
	}
}
