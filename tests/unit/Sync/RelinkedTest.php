<?php
/**
 * Changes of only the markup inside a text: a link's address, a code word.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Planner;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * An update keeps the translated text and writes the new markup into it.
 */
final class RelinkedTest extends TestCase {

	private const TWO_LINKS = '<p>Buy a <a href="https://shop.example/hose">hose</a> and a <a href="https://shop.example/timer">timer</a>.</p>';

	protected function setUp(): void {
		parent::setUp();
		sitechorus_fake_reset();
	}

	/**
	 * A post with content in a format.
	 *
	 * @param string        $content Content.
	 * @param ContentFormat $format  Format.
	 * @return SegmentedPost
	 */
	private static function post( string $content, ContentFormat $format = ContentFormat::Html ): SegmentedPost {
		return SyncFixtures::post( 'Beans', $content, $format );
	}

	/**
	 * Edits of a text's markup, per format.
	 *
	 * @return array<string,array{0:ContentFormat,1:string,2:string,3:string,4:string,5:string}>
	 */
	public function edits(): array {
		return array(
			'a link in a block'           => array( ContentFormat::Blocks, "<!-- wp:paragraph -->\n<p>Read the <a href=\"https://garden.example/mulch\">guide</a>.</p>\n<!-- /wp:paragraph -->", 'garden.example/mulch', 'garden.example/mulch-2027', 'link', 'Read the guide.' ),
			'a button'                    => array( ContentFormat::Blocks, "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link\" href=\"https://garden.example/plan\">Get the plan</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->", '/plan"', '/plan-2027"', 'link', 'Get the plan' ),
			'a link in a classic post'    => array( ContentFormat::Html, "<p>First.</p>\n<p>Read the <a href=\"/mulch\">guide</a>.</p>", '/mulch', '/mulch-2027', 'link', 'Read the guide.' ),
			'a link in a bare text'       => array( ContentFormat::Html, "First.\n\nRead the <a href=\"/mulch\">guide</a>.", '/mulch', '/mulch-2027', 'link', 'Read the guide.' ),
			'a link on a LiveCanvas page' => array( ContentFormat::LiveCanvas, '<section class="a"><p>Read the <a href="/mulch">guide</a>.</p></section>', '/mulch', '/mulch-2027', 'link', 'Read the guide.' ),
			'a link in Markdown'          => array( ContentFormat::Markdown, "First.\n\nRead the [guide](https://garden.example/mulch).", '/mulch', '/mulch-2027', 'link', 'Read the guide.' ),
			'a link gets an attribute'    => array( ContentFormat::Html, '<p>Read the <a href="/mulch">guide</a>.</p>', '<a href', '<a rel="sponsored" href', 'link', 'Read the guide.' ),
			'a code word'                 => array( ContentFormat::Html, '<p>Run <code>water --litres=2</code> once.</p>', 'litres=2', 'litres=3', 'code', 'Run once.' ),
			'a code word in Markdown'     => array( ContentFormat::Markdown, 'Run `water --litres=2` once.', 'litres=2', 'litres=3', 'code', 'Run once.' ),
			'bold becomes italic'         => array( ContentFormat::Html, '<p>Water <strong>once</strong>.</p>', 'strong>', 'em>', 'layout', 'Water once.' ),
			'an image between words'      => array( ContentFormat::Html, '<p>Press <img src="/a.png"> now.</p>', '/a.png', '/b.png', 'image', 'Press now.' ),
			'an address in the text'      => array( ContentFormat::Html, '<p>Write to beds@garden.example today.</p>', 'beds@', 'plants@', 'other', 'Write to today.' ),
		);
	}

	/**
	 * The words stay, so nothing is translated, and only the markup changes
	 * in the translation.
	 *
	 * @dataProvider edits
	 *
	 * @param ContentFormat $format Format.
	 * @param string        $before Original as translated.
	 * @param string        $from   What changes in it.
	 * @param string        $to     What it becomes.
	 * @param string        $what   What the change set says changed.
	 * @param string        $about  What it says to find it by.
	 */
	public function test_new_markup_in_a_text_keeps_the_translation( ContentFormat $format, string $before, string $from, string $to, string $what, string $about ): void {
		$source = self::post( $before, $format );
		$after  = self::post( str_replace( $from, $to, $before ), $format );
		$german = SyncFixtures::german( $source );
		$state  = SyncFixtures::state( $after, $german, SyncFixtures::baseline( $source, $german ) );

		$this->assertTrue( $state->needs_update );
		$this->assertSame( 0, $state->words );
		$this->assertSame( 1, $state->changed_parts() );
		$this->assertSame(
			array(
				'changed' => array(),
				'added'   => array(),
				'moved'   => array(),
				'removed' => array(),
				'markup'  => array(
					array(
						'change' => 'changed',
						'what'   => $what,
						'about'  => $about,
					),
				),
			),
			$state->change_set()
		);

		$result = SyncFixtures::update( $source, $after );
		$this->assertSame( array(), $result['plan']->translate );
		$this->assertCount( 1, $result['plan']->markup );
		$this->assertSame( str_replace( $from, $to, $german->content()->content ), $result['content'] );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	public function test_links_named_the_other_way_round_keep_their_words(): void {
		$source = self::post( self::TWO_LINKS );
		$after  = self::post( str_replace( '/timer', '/timer-2', self::TWO_LINKS ) );
		$text   = 'Mit <2>Zeitschaltuhr</2> und <1>Schlauch</1>.';
		$german = self::post( '<p>Mit <a href="https://shop.example/timer">Zeitschaltuhr</a> und <a href="https://shop.example/hose">Schlauch</a>.</p>' );
		$state  = SyncFixtures::state( $after, $german, SyncFixtures::baseline( $source, $german, array( 'html/p' => $text ) + array( 'title' => 'Beans' ) ) );
		$plan   = ( new Planner() )->plan( $state, SyncFixtures::record(), '' );

		$this->assertSame( array( 'html/p' => $text ), $plan->known );
		$this->assertSame( array(), $plan->translate );
		$this->assertSame(
			'<p>Mit <a href="https://shop.example/timer-2">Zeitschaltuhr</a> und <a href="https://shop.example/hose">Schlauch</a>.</p>',
			SyncFixtures::apply( $plan, $after, $german )['content']
		);
	}

	/**
	 * Translations in which it is not certain which link is which.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public function doubts(): array {
		return array(
			// Marked as up to date, so the text has its own numbers.
			'turned round by a person' => array( self::TWO_LINKS, '/timer', '<p>Mit <a href="https://shop.example/timer">Zeitschaltuhr</a> und <a href="https://shop.example/hose">Schlauch</a>.</p>' ),
			'a link of its own'        => array( self::TWO_LINKS, '/timer', '<p>Kaufe <a href="https://laden.example/schlauch">Schlauch</a> und <a href="https://shop.example/timer">Zeitschaltuhr</a>.</p>' ),
			'the same address twice'   => array( '<p>A <a href="/x">hose</a> and <a href="/x">timer</a>.</p>', '/x">timer', '<p>Ein <a href="/x">Schlauch</a> und <a href="/x">Zeitschaltuhr</a>.</p>' ),
		);
	}

	/**
	 * In doubt the part is translated again, as it always was.
	 *
	 * @dataProvider doubts
	 *
	 * @param string $before Original as translated.
	 * @param string $from   Address that changes.
	 * @param string $german Translation as it was marked as up to date.
	 */
	public function test_in_doubt_the_part_is_translated_again( string $before, string $from, string $german ): void {
		$source = self::post( $before );
		$after  = self::post( str_replace( $from, '/new' . $from, $before ) );
		$target = self::post( $german );
		$state  = SyncFixtures::state( $after, $target, SyncFixtures::baseline( $source, $target ) );

		$this->assertSame( PartState::CHANGED, $state->part( 'html/p' )?->state );
		$this->assertSame( array(), $state->change_set()['markup'] );
		$this->assertSame( array( 'html/p' ), ( new Planner() )->plan( $state, SyncFixtures::record(), '' )->translate );
	}

	public function test_a_changed_word_is_translated_with_its_new_link(): void {
		$result = SyncFixtures::update( self::post( self::TWO_LINKS ), self::post( str_replace( array( '/timer', 'Buy' ), array( '/timer-2', 'Get' ), self::TWO_LINKS ) ) );

		$this->assertSame( array( 'html/p' ), $result['plan']->translate );
		$this->assertSame( array(), $result['plan']->known );
		$this->assertStringContainsString( 'NEW Get a', $result['content'] );
		$this->assertStringContainsString( '/timer-2', $result['content'] );
	}

	public function test_a_text_edited_by_hand_still_waits_for_a_decision(): void {
		$source = self::post( self::TWO_LINKS );
		$german = SyncFixtures::german( $source );
		$edited = self::post( str_replace( 'DE Buy', 'Kaufe', $german->content()->content ) );
		$state  = SyncFixtures::state( self::post( str_replace( '/timer', '/timer-2', self::TWO_LINKS ) ), $edited, SyncFixtures::baseline( $source, $german ) );

		$this->assertSame( PartState::DECISION_CHANGED, $state->part( 'html/p' )?->decision );
		$this->assertSame( array(), $state->change_set()['markup'] );
	}

	public function test_other_parts_move_and_go_beside_it(): void {
		$source = self::post( "<h2>Tools</h2>\n<p>Water the roots.</p>\n" . self::TWO_LINKS . "\n<p>Feed them in June.</p>\n<p>Pick them in July.</p>" );
		$after  = self::post( "<h2>Tools</h2>\n" . str_replace( '/timer', '/timer-2', self::TWO_LINKS ) . "\n<p>Pick them in July.</p>\n<p>Water the roots.</p>" );
		$result = SyncFixtures::update( $source, $after );

		$this->assertSame( array(), $result['plan']->translate );
		$this->assertSame( SyncFixtures::german( $after )->content()->content, $result['content'] );
		$this->assertTrue( $result['current'] );
	}

	public function test_other_new_texts_do_not_hold_it_up(): void {
		$source = self::post( self::TWO_LINKS . "\n<p>Water the roots.</p>" );
		$after  = self::post( str_replace( array( '/timer', 'roots' ), array( '/timer-2', 'roots well' ), $source->content()->content ) );
		$german = SyncFixtures::german( $source );
		$plan   = ( new Planner() )->plan( SyncFixtures::state( $after, $german, SyncFixtures::baseline( $source, $german ) ), SyncFixtures::record(), '' );

		$this->assertSame( array( 'html/p/1' ), $plan->translate );
		$this->assertSame( str_replace( '/timer', '/timer-2', $german->content()->content ), SyncFixtures::apply( $plan, $after, $german, $plan->translate )['content'] );
		$this->assertSame( $plan->known, Plan::from_array( $plan->to_array() )->known, 'A waiting update keeps it.' );
	}

	public function test_an_adapted_version_counts_it_as_a_changed_part(): void {
		$source = self::post( self::TWO_LINKS );
		$german = SyncFixtures::german( $source );
		$state  = ( new \SiteChorus\Sync\Status() )->compare( self::post( str_replace( '/timer', '/timer-2', self::TWO_LINKS ) ), $german, SyncFixtures::baseline( $source, $german ), array(), true, '2026-12-28T10:00:00Z', true );

		$this->assertSame( PartState::CHANGED, $state->part( 'html/p' )?->state );
	}
}
