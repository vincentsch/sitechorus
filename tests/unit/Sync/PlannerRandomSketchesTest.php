<?php
/**
 * Updates of translations that people changed, after random edits.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\PageSketch;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * Edits small pages at random, always the same way for the same seed: the
 * original once or twice, its translation once by a person. Whatever was
 * edited, an update never loses, doubles or brings back anything: what a
 * person put into the translation is there once afterwards, what they took
 * out stays out, and what both pages have is there once.
 *
 * A page is a list of the parts `PageSketch` knows, and a group is one more
 * list inside it.
 */
final class PlannerRandomSketchesTest extends TestCase {

	/**
	 * Pages tried per format.
	 */
	private const RUNS = 1200;

	private const TEXTS = array( 'p:Alfa_one_text.', 'p:Bravo_two_words.', 'p:Charlie_third_line.', 'p:Delta_fourth_thing.', 'p:Echo_fifth_part.', 'p:Foxtrot_sixth_bit.' );

	/**
	 * What is on the page a test looks at so far.
	 *
	 * @var int
	 */
	private int $made = 0;

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/** Formats, with the format's name. */
	public static function formats(): array {
		return array(
			'blocks'   => array( ContentFormat::Blocks ),
			'HTML'     => array( ContentFormat::Html ),
			'Markdown' => array( ContentFormat::Markdown ),
		);
	}

	/** @dataProvider formats */
	public function test_an_update_never_loses_doubles_or_brings_back_anything( ContentFormat $format ): void {
		$tried = 0;

		for ( $seed = 1; $seed <= self::RUNS; $seed++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable.
			mt_srand( $seed );
			$this->made  = 0;
			$before      = $this->page();
			$after       = self::copy( $before );
			$translation = self::copy( $before );

			for ( $edits = self::number( 1, 2 ); $edits > 0; $edits-- ) {
				$this->edit_original( $after );
			}

			$this->edit_translation( $translation );

			$sketches = array_map( self::sketch( ... ), array( $before, $after, $translation ) );

			if ( $sketches[0] === $sketches[1] || in_array( '', $sketches, true ) ) {
				continue;
			}

			++$tried;
			$this->check( $format, $sketches, "$seed: " . implode( ' | ', $sketches ) );
		}

		$this->assertGreaterThan( self::RUNS / 2, $tried );
	}

	/**
	 * Update a translation and check what is on it.
	 *
	 * @param ContentFormat $format   Format.
	 * @param string[]      $sketches The original before and after, and the translation.
	 * @param string        $what     What to say about a page that is wrong.
	 */
	private function check( ContentFormat $format, array $sketches, string $what ): void {
		list( $before, $after, $translation ) = array_map( static fn ( string $sketch ): array => array_count_values( array_diff( explode( ' ', $sketch ), array( 'g[', ']' ) ) ), $sketches );

		$result = SyncFixtures::update( self::post( $sketches[0], $format ), self::post( $sketches[1], $format ), self::post( $sketches[2], $format, 'DE ' ) );
		$wrong  = array();

		foreach ( array_keys( $before + $after + $translation ) as $part ) {
			$then  = $before[ $part ] ?? 0;
			$now   = $after[ $part ] ?? 0;
			$there = $translation[ $part ] ?? 0;
			$count = self::count_of( $part, $result['content'], $format );

			if ( $count < $there + min( 0, $now - $then ) || $count > $there + max( 0, $now - $then ) ) {
				$wrong[ $part ] = $count;
			}
		}

		$this->assertSame( array(), $wrong, "$what\n{$result['content']}" );

		$open = array_filter( $result['plan']->parts, static fn ( array $part ): bool => Plan::CONFLICT === $part['action'] || ( Plan::INSERT === $part['action'] && empty( $part['placed'] ) ) );

		$this->assertTrue( $result['current'] || array() !== $open, "$what\n" . wp_json_encode( $result['plan']->parts ) );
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
	 * How often a part is on a page.
	 *
	 * @param string        $part   Part of a sketch.
	 * @param string        $page   The page.
	 * @param ContentFormat $format Format.
	 * @return int
	 */
	private static function count_of( string $part, string $page, ContentFormat $format ): int {
		list( $name, $value ) = array_pad( explode( ':', $part, 2 ), 2, '' );
		$own                  = str_ends_with( $value, '!' ) ? ' --own' : '';
		$value                = str_replace( '_', ' ', rtrim( $value, '!' ) );

		if ( str_starts_with( $name, 'hr' ) ) {
			// Beside a text, Markdown needs another ruler than the one of a person, so all of them count.
			$rulers = preg_match_all( ContentFormat::Markdown === $format ? '~^[> ]*(?:\*{3}|-{3}|_{3})$~m' : '~<hr\b[^>]*>~', $page );
			$own    = preg_match_all( ContentFormat::Markdown === $format ? '~^[> ]*(?:-{3}|_{3})$~m' : '~<hr class="[^"]*own"~', $page );

			return 'hr' === $name ? $rulers - $own : $own;
		}

		return match ( $name ) {
			'p'     => substr_count( $page, $value ),
			'code'  => (int) preg_match_all( "~run $value\\n[> ]*--now$own(?! --own)~", $page ),
			'image' => substr_count( $page, "/$value.jpg" ),
			// The original can change a form's address, and a person what is in it.
			'form'  => substr_count( $page, '' === $own ? "action=\"/$value\"><input name=\"q\"" : "<input name=\"q$own\"" ),
		};
	}

	/**
	 * A random page.
	 *
	 * @param int $depth How many groups are around it.
	 * @return ArrayObject<int,mixed>
	 */
	private function page( int $depth = 0 ): ArrayObject {
		$page = new ArrayObject();

		for ( $parts = 0 === $depth ? self::number( 2, 5 ) : self::number( 1, 3 ); $parts > 0; $parts-- ) {
			$page[] = $depth < 2 && 0 === self::number( 0, 3 ) ? $this->page( $depth + 1 ) : $this->part();
		}

		return $page;
	}

	/**
	 * A random part, another one each time but for rulers.
	 *
	 * @return string
	 */
	private function part(): string {
		$number = ++$this->made;

		return self::one_of( array( self::TEXTS[ $number ] ?? 'hr', self::TEXTS[ $number ] ?? 'hr', "code:$number", "code:$number", "image:$number", "form:$number", 'hr' ) );
	}

	/**
	 * Edit an original.
	 *
	 * @param ArrayObject<int,mixed> $page The page.
	 */
	private function edit_original( ArrayObject $page ): void {
		$what  = self::one_of( array( 'wrap', 'wrap', 'unwrap', 'move', 'move', 'change', 'add', 'remove' ) );
		$place = self::place( $page, 'unwrap' === $what ? 'group' : ( 'change' === $what ? 'code|image|form' : '' ) );

		if ( null === $place ) {
			return;
		}

		list( $group, $index ) = $place;
		$parts                 = $group->getArrayCopy();

		if ( 'wrap' === $what ) {
			$count = self::number( 1, count( $parts ) - $index );
			array_splice( $parts, $index, $count, array( new ArrayObject( array_slice( $parts, $index, $count ) ) ) );
		} elseif ( 'unwrap' === $what ) {
			array_splice( $parts, $index, 1, $parts[ $index ]->getArrayCopy() );
		} elseif ( 'change' === $what ) {
			$parts[ $index ] = explode( ':', $parts[ $index ] )[0] . ':3' . ( ++$this->made );
		} elseif ( 'add' === $what ) {
			array_splice( $parts, $index, 0, self::one_of( array( 'hr', 'p:Kilo_brand_new_' . ( ++$this->made ) . '.' ) ) );
		} else {
			array_splice( $parts, $index, 1 );
		}

		$moved = $group[ $index ];
		$group->exchangeArray( $parts );

		if ( 'move' === $what ) {
			$others = self::groups( $page );
			$into   = self::one_of( $others );
			$parts  = $into->getArrayCopy();
			array_splice( $parts, self::number( 0, count( $parts ) ), 0, array( $moved ) );
			$into->exchangeArray( $parts );
		}
	}

	/**
	 * Edit a translation by hand.
	 *
	 * @param ArrayObject<int,mixed> $page The page.
	 */
	private function edit_translation( ArrayObject $page ): void {
		$what  = self::one_of( array( 'nothing', 'remove', 'remove', 'change', 'another', 'add', 'rewrite', 'delete' ) );
		$place = self::place(
			$page,
			array(
				'remove'  => 'code|image|form',
				'change'  => 'code|form',
				'another' => 'image',
				'rewrite' => 'p',
				'delete'  => 'p',
			)[ $what ] ?? ''
		);

		if ( null === $place || 'nothing' === $what ) {
			return;
		}

		list( $group, $index ) = $place;
		$parts                 = $group->getArrayCopy();

		match ( $what ) {
			'change'  => $parts[ $index ] .= '!',
			'another' => $parts[ $index ]  = 'image:99',
			'rewrite' => $parts[ $index ]  = 'p:Yankee_rewritten_by_hand.',
			'add'     => array_splice( $parts, $index, 0, self::one_of( array( 'hr.own', 'code:99', 'image:99', 'form:99', 'p:Zulu_my_own_words.' ) ) ),
			default   => array_splice( $parts, $index, 1 ),
		};

		$group->exchangeArray( $parts );
	}

	/**
	 * A page and all groups on it.
	 *
	 * @param ArrayObject<int,mixed> $page The page.
	 * @return list<ArrayObject<int,mixed>>
	 */
	private static function groups( ArrayObject $page ): array {
		$groups = array( $page );

		foreach ( $page as $part ) {
			array_push( $groups, ...( $part instanceof ArrayObject ? self::groups( $part ) : array() ) );
		}

		return $groups;
	}

	/**
	 * A random part of a page.
	 *
	 * @param ArrayObject<int,mixed> $page The page.
	 * @param string                 $name Name of the part, several with a line between them, empty for any.
	 * @return array{0:ArrayObject<int,mixed>,1:int}|null The group it is in and its place there, null when there is none.
	 */
	private static function place( ArrayObject $page, string $name ): ?array {
		$places = array();

		foreach ( self::groups( $page ) as $group ) {
			foreach ( $group as $index => $part ) {
				if ( '' === $name || in_array( $part instanceof ArrayObject ? 'group' : explode( ':', $part )[0], explode( '|', $name ), true ) ) {
					$places[] = array( $group, $index );
				}
			}
		}

		return array() === $places ? null : self::one_of( $places );
	}

	/**
	 * The sketch of a page, without groups that hold nothing.
	 *
	 * @param ArrayObject<int,mixed> $page The page.
	 * @return string
	 */
	private static function sketch( ArrayObject $page ): string {
		$parts = array();

		foreach ( $page as $part ) {
			$inside  = $part instanceof ArrayObject ? self::sketch( $part ) : '';
			$parts[] = $part instanceof ArrayObject ? ( '' === $inside ? '' : "g[ $inside ]" ) : $part;
		}

		return implode( ' ', array_filter( $parts ) );
	}

	/**
	 * A copy of a page and of the groups on it.
	 *
	 * @param ArrayObject<int,mixed> $page The page.
	 * @return ArrayObject<int,mixed>
	 */
	private static function copy( ArrayObject $page ): ArrayObject {
		return new ArrayObject( array_map( static fn ( ArrayObject|string $part ): ArrayObject|string => $part instanceof ArrayObject ? self::copy( $part ) : $part, $page->getArrayCopy() ) );
	}

	/**
	 * One of some things.
	 *
	 * @template T
	 * @param array<int,T> $things Things.
	 * @return T
	 */
	private static function one_of( array $things ): mixed {
		return $things[ self::number( 0, count( $things ) - 1 ) ];
	}

	/**
	 * A random number.
	 *
	 * @param int $least Least.
	 * @param int $most  Most.
	 * @return int
	 */
	private static function number( int $least, int $most ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Repeatable.
		return mt_rand( $least, $most );
	}
}
