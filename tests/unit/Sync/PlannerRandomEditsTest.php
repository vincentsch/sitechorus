<?php
/**
 * Updates after many random edits.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Planner;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\RandomPages;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * Edits originals at random, always the same way for the same seed: texts,
 * images, lists, tables and groups are added, removed, moved, changed and
 * rewritten. Whatever was edited, an update brings every text once and in
 * the original's order or reports what it left out, keeps the images both
 * have, and never loses what a person wrote.
 *
 * @phpstan-type Node array{0:string,1:string|list<array<mixed>>,2?:int}
 */
final class PlannerRandomEditsTest extends TestCase {

	/**
	 * Originals tried per format and test.
	 */
	private const RUNS = 400;

	/**
	 * Formats, with the format's name.
	 *
	 * @return array<string,array{0:ContentFormat}>
	 */
	public static function formats(): array {
		return array(
			'blocks'     => array( ContentFormat::Blocks ),
			'HTML'       => array( ContentFormat::Html ),
			'LiveCanvas' => array( ContentFormat::LiveCanvas ),
			'Markdown'   => array( ContentFormat::Markdown ),
		);
	}

	/**
	 * The texts of a post's content, in order.
	 *
	 * @param SegmentedPost $post Post.
	 * @return list<string>
	 */
	private static function texts( SegmentedPost $post ): array {
		return array_map( static fn ( Segment $segment ): string => $segment->text, $post->content()->segments() );
	}

	/**
	 * Originals before and after random edits.
	 *
	 * @param ContentFormat $format Format.
	 * @return iterable<int,array{0:SegmentedPost,1:SegmentedPost}>
	 */
	private static function originals( ContentFormat $format ): iterable {
		for ( $seed = 1; $seed <= self::RUNS; $seed++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
			mt_srand( $seed );
			$before = RandomPages::nodes( 'any', RandomPages::number( 1, 6 ) );
			$after  = RandomPages::edited( $before );

			if ( ContentFormat::Markdown === $format && ( RandomPages::run_together( $before ) || RandomPages::run_together( $after ) ) ) {
				continue;
			}

			sitechorus_fake_reset();
			yield $seed => array( SyncFixtures::post( 'Beans', RandomPages::content( $before, $format ), $format ), SyncFixtures::post( 'Beans', RandomPages::content( $after, $format ), $format ) );
		}
	}

	/**
	 * How often content shows each image and ruler.
	 *
	 * @param string $content Content.
	 * @return array<string,int>
	 */
	private static function shown( string $content ): array {
		preg_match_all( '~garden\.example/\d+\.jpg|<hr\b|^[> ]*\*{3}$~m', $content, $found );

		return array_count_values( array_map( static fn ( string $shown ): string => trim( $shown, '> ' ), $found[0] ) );
	}

	/**
	 * An update brings every text of the original, once and in its order,
	 * keeps the images both have, and leaves nothing for the next one.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_an_update_follows_its_original( ContentFormat $format ): void {
		$reported = 0;

		foreach ( self::originals( $format ) as $seed => list( $before, $after ) ) {
			$result = SyncFixtures::update( $before, $after );

			if ( array() !== array_filter( $result['plan']->parts, static fn ( array $part ): bool => isset( $part['placed'] ) && ! $part['placed'] ) ) {
				++$reported;
				continue;
			}

			$found = (array) preg_replace( '/^(DE|NEW) /', '', self::texts( SyncFixtures::post( 'Beans', $result['content'], $format ) ) );
			$this->assertSame( self::texts( $after ), $found, "Seed $seed." );
			$this->assertTrue( $result['current'], "Seed $seed: nothing is left for the next update." );

			$had   = self::shown( $before->content()->content );
			$has   = self::shown( $after->content()->content );
			$shown = self::shown( $result['content'] );

			foreach ( $had + $has as $image => $count ) {
				$this->assertGreaterThanOrEqual( min( $had[ $image ] ?? 0, $has[ $image ] ?? 0 ), $shown[ $image ] ?? 0, "Seed $seed: $image" );
				$this->assertLessThanOrEqual( max( $had[ $image ] ?? 0, $has[ $image ] ?? 0 ), $shown[ $image ] ?? 0, "Seed $seed: $image" );
			}
		}//end foreach

		$this->assertLessThan( self::RUNS / 100, $reported, 'Hardly anything finds no place.' );
	}

	/**
	 * A post's content as an update should leave it: without the marks of a
	 * translation, however its lines are broken outside of code.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function plain( string $content ): string {
		return trim( (string) preg_replace( array( '/(?:DE|NEW) /', '~>\s*<~', '~[ \t]*\n[>\s]*~' ), array( '', ">\n<", "\n" ), $content ) );
	}

	/**
	 * An update carries over what the original changed around its texts, and
	 * translates nothing for it: classes, heading levels, images without a
	 * text and code blocks, which come and go.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_an_update_follows_the_markup_without_a_translation( ContentFormat $format ): void {
		$checked = 0;

		foreach ( self::restyled( $format, false ) as $seed => list( $before, $after ) ) {
			$result = SyncFixtures::update( $before, $after );

			$quotes = array_map( static fn ( SegmentedPost $post ): int => substr_count( $post->content()->content, '<blockquote' ), array( $before, $after ) );

			if ( 1 !== preg_match( '~\[caption]|\S !\[]~', $before->content()->content ) && $quotes[0] === $quotes[1] ) {
				// Else an image inside a text is translated with it, or a paragraph became a quote.
				$this->assertSame( array(), $result['plan']->translate, "Seed $seed." );
			}

			$this->assertSame( self::plain( $after->content()->content ), self::plain( $result['content'] ), "Seed $seed." );
			$this->assertTrue( $result['current'], "Seed $seed: nothing is left for the next update." );
			++$checked;
		}

		$this->assertGreaterThan( self::RUNS / 2, $checked );
	}

	/**
	 * Together with new, removed, moved and changed texts, hardly anything
	 * stands elsewhere or looks other than in the original.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_an_update_follows_the_markup_among_other_edits( ContentFormat $format ): void {
		$others = array();

		foreach ( self::restyled( $format, true ) as $seed => list( $before, $after ) ) {
			$result = SyncFixtures::update( $before, $after );
			$found  = (array) preg_replace( '/^(DE|NEW) /', '', self::texts( SyncFixtures::post( 'Beans', $result['content'], $format ) ) );

			$this->assertSame( self::texts( $after ), $found, "Seed $seed." );
			$this->assertTrue( $result['current'], "Seed $seed: nothing is left for the next update." );

			if ( self::plain( $after->content()->content ) !== self::plain( $result['content'] ) ) {
				$others[] = $seed;
			}
		}

		$this->assertLessThan( self::RUNS / 50, count( $others ), 'Seeds ' . implode( ', ', $others ) );
	}

	/**
	 * Originals with code blocks before and after a new look.
	 *
	 * @param ContentFormat $format Format.
	 * @param bool          $texts  Whether their texts are edited too.
	 * @return iterable<int,array{0:SegmentedPost,1:SegmentedPost}>
	 */
	private static function restyled( ContentFormat $format, bool $texts ): iterable {
		for ( $seed = 1; $seed <= self::RUNS; $seed++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
			mt_srand( $seed );
			$before = RandomPages::with_code( RandomPages::nodes( 'any', RandomPages::number( 1, 6 ) ) );
			$after  = RandomPages::restyled( $texts ? RandomPages::edited( $before ) : $before );
			$both   = array( RandomPages::content( $before, $format ), RandomPages::content( $after, $format ) );

			if ( '' === $both[1] || $both[0] === $both[1] || ( ContentFormat::Markdown === $format && ( RandomPages::run_together( $before ) || RandomPages::run_together( $after ) ) ) ) {
				continue;
			}

			sitechorus_fake_reset();
			yield $seed => array( SyncFixtures::post( 'Beans', $both[0], $format ), SyncFixtures::post( 'Beans', $both[1], $format ) );
		}
	}

	/**
	 * An update never loses what a person changed or added in the translation.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_an_update_never_loses_a_person_s_text( ContentFormat $format ): void {
		$checked = 0;

		foreach ( self::originals( $format ) as $seed => list( $before, $after ) ) {
			$german  = SyncFixtures::german( $before );
			$by_hand = array();

			foreach ( $german->content()->segments() as $segment ) {
				if ( 0 === RandomPages::number( 0, 4 ) ) {
					$by_hand[ $segment->key ] = 'HAND' . count( $by_hand ) . ' ' . $segment->text;
				}
			}

			$content = $german->content()->rebuild( $by_hand );
			$units   = $german->content()->children( array( 'markdown' => 'md' )[ $format->value ] ?? $format->value );
			$own     = array_values( $by_hand );

			if ( array() === $by_hand && array() !== $units ) {
				$place   = $units[ RandomPages::number( 0, count( $units ) - 1 ) ]->end;
				$own[]   = 'OWN words of a person.';
				$content = substr( $content, 0, $place ) . "\n\n" . RandomPages::content( array( array( 'p', $own[0] ) ), $format ) . "\n\n" . ltrim( substr( $content, $place ), "\n" );
			}

			$edited = SyncFixtures::post( 'DE Beans', $content, $format );
			$plan   = ( new Planner() )->plan( SyncFixtures::state( $after, $edited, SyncFixtures::baseline( $before, $german ) ), SyncFixtures::record(), '' );
			$found  = array_count_values( self::texts( SyncFixtures::post( 'Beans', SyncFixtures::apply( $plan, $after, $edited )['content'], $format ) ) );

			foreach ( array_intersect( $own, self::texts( $edited ) ) as $text ) {
				$this->assertSame( 1, $found[ $text ] ?? 0, "Seed $seed: \"$text\"" );
				++$checked;
			}

			$this->assertNotContains( Plan::REMOVE, array_column( array_filter( $plan->parts, static fn ( array $part ): bool => isset( $by_hand[ (string) $part['target'] ] ) ), 'action' ), "Seed $seed." );
		}//end foreach

		$this->assertGreaterThan( self::RUNS / 2, $checked );
	}

	/**
	 * An update never loses an image a person chose for the language while
	 * the original has the one it stands for, and does not bring that back.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_an_update_never_loses_a_person_s_image( ContentFormat $format ): void {
		$checked = 0;
		$beside  = 0;

		foreach ( self::originals( $format ) as $seed => list( $before, $after ) ) {
			$german = SyncFixtures::german( $before )->content()->content;
			$had    = self::shown( $german );
			$has    = self::shown( $after->content()->content );
			$own    = array();

			foreach ( array_keys( $had ) as $image ) {
				if ( str_ends_with( $image, '.jpg' ) && 0 === RandomPages::number( 0, 1 ) ) {
					$own[ $image ] = str_replace( '.jpg', '0000.jpg', $image );
				}
			}

			$edited = SyncFixtures::post( 'DE Beans', strtr( $german, $own ), $format );
			$result = array() === $own ? null : SyncFixtures::update( $before, $after, $edited )['content'];
			$shown  = self::shown( (string) $result );

			foreach ( null === $result ? array() : array_intersect_key( $own, $has ) as $image => $chosen ) {
				$this->assertSame( 1, $shown[ $chosen ] ?? 0, "Seed $seed: $chosen" );
				$beside += isset( $shown[ $image ] ) ? 1 : 0;
				++$checked;
			}
		}//end foreach

		$this->assertGreaterThan( self::RUNS / 4, $checked );
		$this->assertLessThan( self::RUNS / 100, $beside, 'Hardly any image of the original comes back beside the person\'s.' );
	}

	/**
	 * An update never loses a code block that a person changed or added in the
	 * translation, and does not bring back one they removed, also when the
	 * original puts groups around its texts or takes them away.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_an_update_leaves_a_person_s_code_alone( ContentFormat $format ): void {
		$code    = static fn ( string $line ): string => str_replace( '--now', $line, RandomPages::content( array( array( 'code', '', 7 ) ), $format ) );
		$checked = 0;
		$carried = 0;

		foreach ( self::regrouped( $format ) as $seed => list( $before, $after, $only_groups ) ) {
			$german = SyncFixtures::german( $before )->content()->content;
			$there  = substr_count( $german, '--now' );
			$place  = strpos( $german, '--now' );
			$edits  = array( 'added' => $german . "\n\n" . $code( '--mine' ) );

			if ( false !== $place ) {
				$edits['changed'] = substr_replace( $german, '--mine', $place, 5 );
			}

			foreach ( $edits as $edit => $content ) {
				$result = SyncFixtures::update( $before, $after, SyncFixtures::post( 'DE Beans', $content, $format ) );

				$this->assertSame( 1, substr_count( $result['content'], '--mine' ), "Seed $seed, $edit." );

				if ( $only_groups ) {
					if ( ContentFormat::Markdown !== $format ) {
						// There a group is a quote, which is new with everything in it.
						$this->assertLessThanOrEqual( substr_count( $content, '--now' ), substr_count( $result['content'], '--now' ), "Seed $seed, $edit: the original's does not come back." );
					}

					$this->assertSame( array() === $result['plan']->markup && array() === $result['plan']->operations, $content === $result['content'], "Seed $seed, $edit: an update that is announced does something." );
					$carried += array() === $result['plan']->operations ? 0 : 1;
				}

				$this->assertTrue( $result['current'] || ! $only_groups || ContentFormat::Markdown === $format, "Seed $seed, $edit: nothing is left for the next update." );
				++$checked;
			}
		}//end foreach

		$this->assertGreaterThan( self::RUNS, $checked );
		$this->assertGreaterThan( self::RUNS / 2, $carried, 'The groups are carried over around it.' );
	}

	/**
	 * Originals with code blocks before and after groups came and went, every
	 * other one with edited texts too.
	 *
	 * @param ContentFormat $format Format.
	 * @return iterable<int,array{0:SegmentedPost,1:SegmentedPost,2:bool}>
	 */
	private static function regrouped( ContentFormat $format ): iterable {
		for ( $seed = 1; $seed <= self::RUNS; $seed++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
			mt_srand( $seed );
			$before = RandomPages::with_code( RandomPages::nodes( 'any', RandomPages::number( 2, 6 ) ) );
			$texts  = 0 === $seed % 2;
			$after  = $texts ? RandomPages::edited( $before ) : $before;
			$after  = array() === $after ? array() : RandomPages::regrouped( $after );
			$both   = array( RandomPages::content( $before, $format ), RandomPages::content( $after, $format ) );

			if ( '' === $both[1] || $both[0] === $both[1] || ( ContentFormat::Markdown === $format && ( RandomPages::run_together( $before ) || RandomPages::run_together( $after ) ) ) ) {
				continue;
			}

			sitechorus_fake_reset();
			yield $seed => array( SyncFixtures::post( 'Beans', $both[0], $format ), SyncFixtures::post( 'Beans', $both[1], $format ), ! $texts );
		}
	}
}
