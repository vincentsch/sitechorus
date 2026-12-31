<?php
/**
 * How similar two texts are.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\Matcher;
use SiteChorus\Sync\MatchItem;
use SiteChorus\Sync\TextSimilarity;

final class TextSimilarityTest extends TestCase {

	/**
	 * Random words.
	 *
	 * @param int $count How many.
	 * @param int $kinds How many different ones there are.
	 * @return list<string>
	 */
	private static function words( int $count, int $kinds ): array {
		$words = array();

		for ( ; $count > 0; $count-- ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Repeatable with a seed.
			$words[] = 'wört' . mt_rand( 1, $kinds );
		}

		return $words;
	}

	public function test_placeholders_case_and_spacing_do_not_count(): void {
		$texts = new TextSimilarity();

		$this->assertSame( 1.0, $texts->of( 'Water in the <1>morning</1>.', 'water  in the morning.' ) );
		$this->assertGreaterThan( Matcher::SIMILAR, $texts->of( 'Water in the morning, not at noon.', 'Water in the morning, never at noon.' ) );
		$this->assertLessThan( Matcher::SIMILAR_IN_PLACE, $texts->of( 'Your tomatoes will thank you.', 'Order seeds before March.' ) );
		$this->assertSame( 0.0, $texts->of( '', 'Order seeds.' ) );
		$this->assertGreaterThan( 0.8, $texts->of( 'Tomatoes', 'Tomato' ), 'Short texts are compared letter by letter.' );
	}

	public function test_words_in_common_are_counted_in_their_order_however_long_the_texts_are(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
		mt_srand( 5 );

		foreach ( array( 3, 27, 28, 29, 59, 60, 61, 119, 120, 121, 250 ) as $length ) {
			foreach ( array( 2, 12, 400 ) as $kinds ) {
				$a     = self::words( $length, $kinds );
				$b     = self::words( $length + 7, $kinds );
				$table = array_fill( 0, count( $a ) + 1, array_fill( 0, count( $b ) + 1, 0 ) );

				foreach ( $a as $i => $word ) {
					foreach ( $b as $j => $other ) {
						$table[ $i + 1 ][ $j + 1 ] = $word === $other ? $table[ $i ][ $j ] + 1 : max( $table[ $i ][ $j + 1 ], $table[ $i + 1 ][ $j ] );
					}
				}

				$expected = 2 * $table[ count( $a ) ][ count( $b ) ] / ( count( $a ) + count( $b ) );
				$texts    = new TextSimilarity();

				$this->assertSame( (float) $expected, $texts->of( implode( ' ', $a ), implode( ' ', $b ) ), "$length words, $kinds different ones." );
				$this->assertSame( (float) $expected, $texts->of( implode( ' ', $b ), implode( ' ', $a ) ) );
			}
		}
	}

	public function test_a_text_split_in_two_is_told_from_one_that_got_longer(): void {
		$texts  = new TextSimilarity();
		$first  = 'Water the beans early in the morning.';
		$second = 'Never water them at noon in the sun.';

		$this->assertTrue( $texts->is_joined( "$first $second", $first, $second, Matcher::SPLIT, 0.15 ) );
		$this->assertFalse( $texts->is_joined( "$first Yes.", $first, $second, Matcher::SPLIT, 0.15 ) );
		$this->assertFalse( $texts->is_joined( $first, $first, 'Thanks.', Matcher::SPLIT, 0.15 ), 'The first alone is as similar.' );
	}

	public function test_a_long_post_written_anew_is_compared_quickly(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
		mt_srand( 6 );
		$items = static fn (): array => array_map(
			static function ( int $index ): MatchItem {
				$text = implode( ' ', self::words( 40, 300 ) );

				return new MatchItem( "blocks/$index/p", sha1( $text ), $text, 'paragraph' );
			},
			range( 0, 199 )
		);
		$old   = $items();
		$new   = $items();
		$start = hrtime( true );

		( new Matcher() )->align( $old, $new );

		// About 0.2 seconds; word tables took more than 30.
		$this->assertLessThan( 5.0, ( hrtime( true ) - $start ) / 1e9 );
	}
}
