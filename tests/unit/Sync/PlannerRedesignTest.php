<?php
/**
 * Updates after a page was laid out anew.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * Puts the texts and images of a page into other boxes at random, always the
 * same way for the same seed, with some of them gone, new, rewritten or
 * moved. The translation then has the new layout with every text in its
 * place.
 *
 * @phpstan-type Leaf array{0:string,1:string}
 */
final class PlannerRedesignTest extends TestCase {

	/**
	 * Pages tried per format.
	 */
	private const RUNS = 400;

	private const WORDS = array( 'garden', 'beans', 'river', 'mountain', 'ticket', 'engine', 'window', 'letter', 'coffee', 'sugar', 'rocket', 'violin', 'market', 'bridge', 'winter', 'summer', 'paper', 'silver', 'candle', 'forest', 'planet', 'doctor', 'school', 'kitchen' );

	/**
	 * Formats with boxes.
	 *
	 * @return array<string,array{0:ContentFormat}>
	 */
	public static function formats(): array {
		return array(
			'blocks'     => array( ContentFormat::Blocks ),
			'HTML'       => array( ContentFormat::Html ),
			'LiveCanvas' => array( ContentFormat::LiveCanvas ),
		);
	}

	/**
	 * A number.
	 *
	 * @param int $from Smallest.
	 * @param int $to   Largest.
	 * @return int
	 */
	private static function number( int $from, int $to ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Repeatable with a seed.
		return mt_rand( $from, $to );
	}

	/**
	 * A sentence.
	 *
	 * @return string
	 */
	private static function sentence(): string {
		$words = array();

		for ( $count = self::number( 2, 7 ); $count > 0; $count-- ) {
			$words[] = self::WORDS[ self::number( 0, count( self::WORDS ) - 1 ) ];
		}

		return ucfirst( implode( ' ', $words ) ) . '.';
	}

	/**
	 * Texts and images in boxes at random.
	 *
	 * @param array         $leaves Texts and images.
	 * @param ContentFormat $format Format.
	 * @param int           $depth  How many boxes may be in each other.
	 * @phpstan-param list<Leaf> $leaves
	 * @return string
	 */
	private static function layout( array $leaves, ContentFormat $format, int $depth = 2 ): string {
		$is_blocks = ContentFormat::Blocks === $format;
		$boxes     = array();

		while ( array() !== $leaves ) {
			$inside = array_splice( $leaves, 0, self::number( 1, min( 4, count( $leaves ) ) ) );
			$name   = array( 'row', 'col', 'card', 'card-body', 'box' )[ self::number( 0, 4 ) ];

			if ( $depth > 0 && self::number( 0, 2 ) > 0 ) {
				$inner = self::layout( $inside, $format, $depth - 1 );
			} else {
				$inner = implode(
					"\n",
					array_map(
						static fn ( array $leaf ): string => match ( true ) {
							'img' === $leaf[0] => $is_blocks ? "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"{$leaf[1]}\" alt=\"\"/></figure>\n<!-- /wp:image -->" : "<img src=\"{$leaf[1]}\" alt=\"\">",
							! $is_blocks => "<{$leaf[0]}>{$leaf[1]}</{$leaf[0]}>",
							'p' === $leaf[0] => "<!-- wp:paragraph -->\n<p>{$leaf[1]}</p>\n<!-- /wp:paragraph -->",
							default => "<!-- wp:heading {\"level\":{$leaf[0][1]}} -->\n<{$leaf[0]} class=\"wp-block-heading\">{$leaf[1]}</{$leaf[0]}>\n<!-- /wp:heading -->",
						},
						$inside
					)
				);
			}

			$bare    = $depth < 2 && 0 === self::number( 0, 3 );
			$boxes[] = $bare ? $inner : ( $is_blocks ? "<!-- wp:group {\"className\":\"$name\"} -->\n<div class=\"wp-block-group $name\">$inner</div>\n<!-- /wp:group -->" : "<div class=\"$name\">\n$inner\n</div>" );
		}//end while

		return implode( "\n", $boxes );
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
	 * An update brings every text into its new place.
	 *
	 * @dataProvider formats
	 *
	 * @param ContentFormat $format Format.
	 */
	public function test_every_text_goes_to_its_new_place( ContentFormat $format ): void {
		for ( $seed = 1; $seed <= self::RUNS; $seed++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
			mt_srand( $seed );
			sitechorus_fake_reset();

			$leaves = array();
			$edited = array();

			for ( $number = self::number( 2, 9 ); $number > 0; $number-- ) {
				$leaves[] = 0 === self::number( 0, 6 ) ? array( 'img', "https://garden.example/$number.jpg" ) : array( array( 'p', 'h2', 'h3', 'p' )[ self::number( 0, 3 ) ], self::sentence() );
			}

			foreach ( $leaves as $leaf ) {
				$edit = self::number( 0, 9 );

				if ( $edit > 1 ) {
					$edited[] = $edit < 4 && 'img' !== $leaf[0] ? array( $leaf[0], self::sentence() ) : $leaf;
				}

				if ( 9 === $edit ) {
					$edited[] = array( 'p', self::sentence() );
				}
			}

			if ( count( $edited ) > 2 && 0 === self::number( 0, 1 ) ) {
				$moved = array_splice( $edited, self::number( 0, count( $edited ) - 2 ), self::number( 1, 2 ) );
				array_splice( $edited, self::number( 0, count( $edited ) ), 0, $moved );
			}

			if ( array() === $edited ) {
				continue;
			}

			$before = SyncFixtures::post( 'Beans', self::layout( $leaves, $format ), $format );
			$after  = SyncFixtures::post( 'Beans', self::layout( $edited, $format ), $format );
			$result = SyncFixtures::update( $before, $after );

			$this->assertSame( self::texts( $after ), preg_replace( '/^(DE|NEW) /', '', self::texts( SyncFixtures::post( 'Beans', $result['content'], $format ) ) ), "Seed $seed." );
			$this->assertTrue( $result['current'], "Seed $seed: nothing is left for the next update." );
			$this->assertSame( substr_count( $result['content'], '<div' ), substr_count( $result['content'], '</div' ), "Seed $seed." );

			foreach ( array_intersect( array_column( $leaves, 1 ), array_column( $edited, 1 ), (array) preg_grep( '/jpg$/', array_column( $leaves, 1 ) ) ) as $image ) {
				$this->assertSame( 1, substr_count( $result['content'], $image ), "Seed $seed: $image" );
			}
		}//end for
	}
}
