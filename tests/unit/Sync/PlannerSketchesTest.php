<?php
/**
 * Updates of pages with parts that have no text.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\PageSketch;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * Code blocks, images, rulers and forms that the original moved, wrapped or
 * changed, and that a person removed, changed or added in the translation:
 * what a person did stays, and everything else follows the original. The
 * pages are sketches, see `PageSketch`.
 */
final class PlannerSketchesTest extends TestCase {

	private const ALL  = array( ContentFormat::Blocks, ContentFormat::Html, ContentFormat::Markdown );
	private const HTML = array( ContentFormat::Blocks, ContentFormat::Html );

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * The original before and after an edit, the translation as a person
	 * left it, and the updated translation.
	 *
	 * @return iterable<string,array{0:string,1:string,2:string,3:string,4?:list<ContentFormat>}>
	 */
	private static function sketches(): iterable {
		// What a person removed does not come back.
		yield 'removed, its group went' => array( 'p:One g[ hr ]', 'p:One hr', 'p:One', 'p:One' );
		yield 'removed, it got a group' => array( 'p:One hr p:Two', 'p:One g[ hr ] p:Two', 'p:One p:Two', 'p:One p:Two' );
		yield 'removed, its group got a ruler' => array( 'p:One g[ code:1 ] p:Two', 'p:One g[ code:1 hr ] p:Two', 'p:One p:Two', 'p:One p:Two' );
		yield 'removed, changed in the original' => array( 'p:One code:1 p:Two', 'p:One code:2 p:Two', 'p:One p:Two', 'p:One p:Two' );
		yield 'removed, moved in the original' => array( 'p:One code:1 p:Two', 'p:One p:Two code:1', 'p:One p:Two', 'p:One p:Two' );
		yield 'removed, the text beside it is another' => array( 'p:One g[ code:2 p:Two_is_here. ]', 'p:One g[ code:2 p:Four_and_more. ]', 'p:One g[ p:Two_is_here. ]', 'p:One g[ new:Four_and_more. ]' );
		yield 'removed, a paragraph beside it is new' => array( 'p:One g[ code:2 p:Two ]', 'p:One g[ code:2 p:Two p:Three ]', 'p:One g[ p:Two ]', 'p:One g[ p:Two new:Three ]' );
		yield 'removed from a group of its own' => array( 'p:One g[ image:1 ]', 'p:One image:1', 'p:One g[ ]', 'p:One g[ ]' );
		yield 'removed from a column' => array( 'cols[ col[ p:One ] col[ g[ image:1 ] ] ]', 'cols[ col[ p:One ] col[ image:1 ] ]', 'cols[ col[ p:One ] col[ ] ]', 'cols[ col[ p:One ] col[ ] ]', array( ContentFormat::Blocks ) );
		yield 'one of the same removed, one more in the original' => array( 'p:One hr p:Two hr p:Three', 'p:One hr p:Two hr p:Three hr', 'p:One p:Two p:Three', 'p:One p:Two p:Three hr' );
		yield 'one of the same removed, others got a group' => array( 'p:One code:1 g[ p:Two code:1 ] g[ code:1 p:Three ]', 'p:One code:1 g[ g[ p:Two code:1 ] ] g[ code:1 p:Three ]', 'p:One g[ p:Two code:1 ] g[ code:1 p:Three ]', 'p:One g[ g[ p:Two code:1 ] ] g[ code:1 p:Three ]' );
		yield 'one of the same removed by each' => array( 'p:One code:1 p:Two code:1 p:Three', 'p:One p:Two code:1 p:Three', 'p:One code:1 p:Two p:Three', 'p:One code:1 p:Two p:Three' );
		yield 'removed, the text beside it got a group with a new one' => array( 'p:One code:1', 'p:One g[ p:New_words_here. code:1 ]', 'p:One', 'p:One g[ new:New_words_here. ]' );
		yield 'removed, another form got a group' => array( 'form:1 form:2 p:One form:3', 'form:1 form:2 p:One g[ p:New_words_here. form:3 ]', 'form:1 p:One form:3', 'form:1 p:One g[ new:New_words_here. form:3 ]' );
		yield 'removed, the one beside it got a group too' => array( 'p:One code:1 code:2', 'p:One g[ code:1 code:2 ]', 'p:One code:1', 'p:One g[ code:1 ]' );
		yield 'removed, changed while a text got a group' => array( 'p:One p:Two code:1', 'p:One g[ p:Two ] code:2', 'p:One p:Two', 'p:One g[ p:Two ]' );
		yield 'a text removed, it got a group' => array( 'p:Alfa_one_text. hr p:One', 'g[ p:Alfa_one_text. ] hr p:One', 'hr p:One', 'hr p:One' );

		// What a person changed or added is there once, as they made it.
		yield 'changed, it got a group' => array( 'p:One code:1 p:Two', 'p:One g[ code:1 ] p:Two', 'p:One code:1! p:Two', 'p:One code:1! p:Two' );
		yield 'changed, a form in a group' => array( 'p:One form:1', 'p:One g[ form:1 ]', 'p:One form:1!', 'p:One form:1!' );
		yield 'another ruler, in a group' => array( 'p:One hr', 'p:One g[ hr ]', 'p:One hr.own', 'p:One hr.own' );
		yield 'another image, in a group' => array( 'p:One image:1', 'p:One g[ image:1 ]', 'p:One image:9', 'p:One image:9' );
		yield 'changed, its group went' => array( 'p:One g[ code:3 ]', 'p:One code:3', 'p:One g[ code:3! ]', 'p:One g[ code:3! ]' );
		yield 'changed, everything got a group' => array( 'p:One code:1 p:Two', 'g[ p:One code:1 p:Two ]', 'p:One code:1! p:Two', 'g[ p:One code:1! p:Two ]' );
		yield 'changed, a group with the text after it' => array( 'p:Alpha_here. code:2 p:Pine_Bravo_here.', 'p:Alpha_here. g[ code:2 p:Pine_Bravo_here. ]', 'p:Alpha_here. code:2! p:Pine_Bravo_here.', 'p:Alpha_here. g[ code:2! p:Pine_Bravo_here. ]' );
		yield 'changed deep inside, a group between went' => array( 'g[ g[ g[ p:One code:1 ] p:Two ] p:Three ]', 'g[ g[ p:One code:1 ] p:Two p:Three ]', 'g[ g[ g[ p:One code:1! ] p:Two ] p:Three ]', 'g[ g[ p:One code:1! ] p:Two p:Three ]' );
		yield 'a ruler added, its group went' => array( 'p:One g[ hr code:3 ]', 'p:One hr code:3', 'p:One g[ hr.own hr code:3 ]', 'p:One g[ hr.own hr code:3 ]' );
		yield 'a ruler added at the end, a group got a text' => array( 'g[ hr ] p:One', 'g[ p:New hr ] p:One', 'g[ hr ] p:One hr.own', 'g[ new:New hr ] p:One hr.own' );
		yield 'a form added at the end, the rest got a group' => array( 'p:Alpha_here. form:2 p:Bravo_here.', 'g[ p:Alpha_here. form:2 ] p:Bravo_here.', 'p:Alpha_here. form:2 p:Bravo_here. form:91', 'g[ p:Alpha_here. form:2 ] p:Bravo_here. form:91' );
		yield 'one more of the same, changed in the original' => array( 'p:One code:1 p:Two', 'p:One code:2 p:Two', 'p:One code:1 code:1 p:Two', 'p:One code:2 code:1 p:Two' );
		yield 'moved out of a column, a text is new in there' => array( 'g[ p:One code:1 ] p:Two', 'g[ p:One p:New code:1 ] p:Two', 'g[ p:One ] code:1 p:Two', 'g[ p:One new:New ] code:1 p:Two' );
		yield 'changed, the one beside it got a group too' => array( 'p:One code:1 code:2', 'p:One g[ code:1 code:2 ]', 'p:One code:1 code:2!', 'p:One g[ code:1 ] code:2!' );
		yield 'another image, the code before it got a group' => array( 'code:1 image:2', 'g[ image:2 code:1 ]', 'code:1 image:9', 'g[ code:1 ] image:9' );
		yield 'another image, changed in a group' => array( 'image:1 hr', 'g[ image:3 ] hr', 'image:9 hr', 'image:9 hr' );
		yield 'a text rewritten, two groups got one' => array( 'image:1 g[ code:2 ] p:Alfa_one_text. g[ p:Bravo_two_words. ] p:Charlie_third_line.', 'image:1 g[ g[ p:Bravo_two_words. ] code:2 ] p:Alfa_one_text. p:Charlie_third_line.', 'image:1 g[ code:2 ] p:Rewritten_by_hand. g[ p:Bravo_two_words. ] p:Charlie_third_line.', 'image:1 g[ code:2 ] p:Rewritten_by_hand. g[ p:Bravo_two_words. ] p:Charlie_third_line.' );
		yield 'a text added in a group, everything got one' => array( 'g[ code:1 ] p:Alfa_one_text. code:2', 'g[ g[ code:1 ] p:Alfa_one_text. g[ code:2 ] ]', 'g[ p:My_own_words. code:1 ] p:Alfa_one_text. code:2', 'g[ p:My_own_words. code:1 ] p:Alfa_one_text. code:2', self::HTML );
		yield 'a text added in a quote, everything got one' => array( 'g[ code:1 ] p:Alfa_one_text. code:2', 'g[ g[ code:1 ] p:Alfa_one_text. g[ code:2 ] ]', 'g[ p:My_own_words. code:1 ] p:Alfa_one_text. code:2', 'g[ g[ code:1 ] p:Alfa_one_text. g[ code:2 ] ] g[ p:My_own_words. ]', array( ContentFormat::Markdown ) );
		yield 'a text rewritten, its group went' => array( 'code:1 g[ p:Alfa_one_text. ]', 'p:Alfa_one_text. code:1', 'code:1 g[ p:Rewritten_by_hand. ]', 'p:Rewritten_by_hand. code:1' );
		yield 'a text added deep inside, its groups went' => array( 'g[ g[ p:Alfa_one_text. ] ] p:Bravo_two_words.', 'g[ p:Bravo_two_words. ] p:Alfa_one_text.', 'g[ g[ p:My_own_words. p:Alfa_one_text. ] ] p:Bravo_two_words.', 'g[ p:Bravo_two_words. ] g[ g[ p:My_own_words. ] ] p:Alfa_one_text.', self::HTML );
		yield 'a text added deep inside, its quotes went' => array( 'g[ g[ p:Alfa_one_text. ] ] p:Bravo_two_words.', 'g[ p:Bravo_two_words. ] p:Alfa_one_text.', 'g[ g[ p:My_own_words. p:Alfa_one_text. ] ] p:Bravo_two_words.', 'g[ p:Bravo_two_words. ] p:Alfa_one_text. g[ g[ p:My_own_words. ] ]', array( ContentFormat::Markdown ) );
		yield 'a ruler added deep inside, a group between went' => array( 'image:1 g[ p:Alfa_one_text. g[ hr image:4 hr ] ]', 'image:1 p:Alfa_one_text. g[ hr image:4 hr hr ]', 'image:1 g[ p:Alfa_one_text. g[ hr.own hr image:4 hr ] ]', 'image:1 g[ p:Alfa_one_text. g[ hr.own hr image:4 hr ] ]', self::HTML );
		yield 'a ruler added deep inside, a quote between went' => array( 'image:1 g[ p:Alfa_one_text. g[ hr image:4 hr ] ]', 'image:1 p:Alfa_one_text. g[ hr image:4 hr hr ]', 'image:1 g[ p:Alfa_one_text. g[ hr.own hr image:4 hr ] ]', 'image:1 p:Alfa_one_text. g[ g[ hr.own hr image:4 hr ] ]', array( ContentFormat::Markdown ) );

		// What nobody touched ends up as in the original.
		yield 'a ruler moved in a group' => array( 'g[ hr p:One ] p:Two', 'g[ p:One hr ] p:Two', '', 'g[ p:One hr ] p:Two' );
		yield 'a ruler left its place, another got a text' => array( 'g[ hr hr ] hr p:One', 'g[ hr hr p:New ] p:One hr', '', 'g[ hr hr new:New ] p:One hr' );
		yield 'a ruler left a group that went' => array( 'p:One g[ p:Two hr ] p:Three', 'g[ hr ] p:One p:Three', '', 'g[ hr ] p:One p:Three' );
		yield 'a code block and a text got a group' => array( 'code:1 p:One', 'g[ code:1 p:One ]', '', 'g[ code:1 p:One ]' );
		yield 'another ruler before the same ones' => array( 'p:One hr hr', 'p:One hr.own hr hr', '', 'p:One hr.own hr hr' );
		yield 'a ruler changed, one new, a code block gone' => array( 'p:One hr p:Two code:1', 'p:One hr.own p:Two hr', '', 'p:One hr.own p:Two hr' );
		yield 'two forms changed places' => array( 'p:One form:1 form:2', 'p:One form:2 form:1', '', 'p:One form:2 form:1' );
		yield 'a group around two groups' => array( 'g[ g[ p:One ] g[ code:1 ] p:Two ]', 'g[ g[ g[ p:One ] g[ code:1 ] ] p:Two ]', '', 'g[ g[ g[ p:One ] g[ code:1 ] ] p:Two ]' );
		yield 'columns with more in them' => array( 'cols[ col[ g[ hr hr image:1 ] ] col[ g[ hr p:One ] p:Two ] ]', 'cols[ col[ g[ hr hr p:New image:1 ] ] col[ g[ p:One hr ] p:Two ] ]', '', 'cols[ col[ g[ hr hr new:New image:1 ] ] col[ g[ p:One hr ] p:Two ] ]' );
	}

	/**
	 * The sketches in each format.
	 *
	 * @return iterable<string,array{0:ContentFormat,1:string,2:string,3:string,4:string}>
	 */
	public static function updates(): iterable {
		foreach ( self::sketches() as $name => $sketch ) {
			foreach ( $sketch[4] ?? self::ALL as $format ) {
				yield "$name, $format->value" => array( $format, $sketch[0], $sketch[1], '' === $sketch[2] ? $sketch[0] : $sketch[2], $sketch[3] );
			}
		}
	}

	/** @dataProvider updates */
	public function test_an_update( ContentFormat $format, string $before, string $after, string $translation, string $expected ): void {
		$result = SyncFixtures::update( self::post( $before, $format ), self::post( $after, $format ), self::post( $translation, $format, 'DE ' ) );

		$this->assertPage( $expected, $result['content'], $format );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	/** Two edits of the original after a person's, and the translation after both updates. */
	public static function two_updates(): array {
		return array(
			'removed, it got a group and lost it' => array( 'p:One hr p:Two', 'p:One g[ hr ] p:Two', 'p:One hr p:Two', 'p:One p:Two', 'p:One p:Two' ),
			'removed, moved and back'             => array( 'p:One code:1 p:Two', 'p:One p:Two code:1', 'p:One code:1 p:Two', 'p:One p:Two', 'p:One p:Two' ),
			'removed, changed twice'              => array( 'p:One code:1 p:Two', 'p:One code:2 p:Two', 'p:One code:3 p:Two', 'p:One p:Two', 'p:One p:Two' ),
			'removed, then a text is another'     => array( 'p:One code:1 p:Two_is_a_long_text', 'p:One code:2 p:Two_is_a_long_text', 'p:One code:2 p:Two_is_a_long_text_now', 'p:One p:Two_is_a_long_text', 'p:One new:Two_is_a_long_text_now' ),
			'changed, changed twice'              => array( 'p:One code:1 p:Two', 'p:One code:2 p:Two', 'p:One code:3 p:Two', 'p:One code:1! p:Two', 'p:One code:1! p:Two' ),
			'changed, its group went and is back' => array( 'g[ p:One code:1 ] p:Two', 'p:One code:1 p:Two', 'g[ p:One code:1 ] p:Two', 'g[ p:One code:1! ] p:Two', 'g[ p:One code:1! ] p:Two', self::HTML ),
			'one of the same less, then more'     => array( 'p:One hr p:Two hr', 'p:One hr p:Two', 'p:One hr p:Two hr', 'p:One hr p:Two', 'p:One hr p:Two hr' ),
		);
	}

	/** @dataProvider two_updates */
	public function test_two_updates( string $before, string $after, string $later, string $translation, string $expected, array $formats = self::ALL ): void {
		foreach ( $formats as $format ) {
			$first  = SyncFixtures::update( self::post( $before, $format ), self::post( $after, $format ), self::post( $translation, $format, 'DE ' ) );
			$second = SyncFixtures::update( self::post( $after, $format ), self::post( $later, $format ), SyncFixtures::post( 'DE Beans', $first['content'], $format ), $first['baseline'] );

			$this->assertPage( $expected, $second['content'], $format );
			$this->assertTrue( $second['current'], 'Nothing is left for the next update.' );
		}
	}

	/**
	 * A post with the page of a sketch.
	 *
	 * @param string        $sketch Sketch.
	 * @param ContentFormat $format Format.
	 * @param string        $before What its texts start with.
	 * @return SegmentedPost
	 */
	private static function post( string $sketch, ContentFormat $format, string $before = '' ): SegmentedPost {
		return SyncFixtures::post( $before . 'Beans', PageSketch::page( $sketch, $format, $before ), $format );
	}

	/**
	 * Compare a page with a sketch of it, whatever the spaces between its
	 * parts.
	 *
	 * @param string        $sketch  Sketch.
	 * @param string        $content The page.
	 * @param ContentFormat $format  Format.
	 */
	private function assertPage( string $sketch, string $content, ContentFormat $format ): void {
		$lines = static fn ( string $page ): array => array_values( array_filter( array_map( 'trim', preg_split( '~\n|(?<=>)(?=<)~', $page ) ), static fn ( string $line ): bool => '' !== $line && '>' !== $line ) );

		$this->assertSame( $lines( PageSketch::page( $sketch, $format, 'DE ' ) ), $lines( $content ), $sketch );
	}
}
