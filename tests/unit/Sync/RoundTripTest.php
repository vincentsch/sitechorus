<?php
/**
 * Rebuilding content from segments.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Placeholders;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Tests\Support\SegmentFixtures;

final class RoundTripTest extends TestCase {

	/**
	 * Every fixture.
	 *
	 * @return array<string,array{string}>
	 */
	public static function fixtures(): array {
		$cases = array();

		foreach ( array_keys( SegmentFixtures::FILES ) as $name ) {
			$cases[ $name ] = array( $name );
		}

		return $cases;
	}

	/**
	 * @dataProvider fixtures
	 */
	public function test_an_unchanged_rebuild_is_byte_identical( string $name ): void {
		$content = SegmentFixtures::segmented( $name );

		$this->assertNotEmpty( $content->segments() );
		$this->assertSame( SegmentFixtures::read( $name ), $content->rebuild( $content->texts() ) );
		$this->assertSame( SegmentFixtures::read( $name ), $content->rebuild( array() ) );
	}

	/**
	 * @dataProvider fixtures
	 */
	public function test_a_rebuild_with_new_texts_changes_only_segment_ranges_and_restores_all_markup( string $name ): void {
		$original = SegmentFixtures::segmented( $name );
		$texts    = array();

		foreach ( $original->segments() as $segment ) {
			$texts[ $segment->key ] = Destination::Plain === $segment->destination ? $segment->text : self::transform( $segment->text );
		}

		$rebuilt = $original->rebuild( $texts );
		$again   = SegmentFixtures::segmenter( SegmentFixtures::FILES[ $name ] )->segment( $rebuilt );

		$this->assertNotSame( $original->content, $rebuilt );
		$this->assertSame( array_keys( $original->texts() ), array_keys( $again->texts() ), 'The structure stays the same.' );
		$this->assertSame( $texts, $again->texts(), 'Every text reads back exactly, so it was escaped for where it landed.' );

		foreach ( $original->segments() as $segment ) {
			$this->assertSame( self::markup( $segment->placeholders ), self::markup( (array) $again->segment( $segment->key )?->placeholders ), $segment->key );
		}

		$this->assertSame( self::skeleton( $original ), self::skeleton( $again ), 'Bytes outside the segments are unchanged.' );
	}

	public function test_new_text_is_escaped_for_each_destination(): void {
		$content = SegmentFixtures::segmented( 'blocks-post.html' );
		$rebuilt = $content->rebuild(
			array(
				'blocks/1/p'        => 'Gieße <1>morgens</1> & "nie" <mittags>.',
				'blocks/6/img/@alt' => 'Ein "Beet" & <Tomaten>',
				'blocks/7/@label'   => 'Suche -- "Notizen" & <mehr>',
			)
		);

		$this->assertStringContainsString( '<p>Gieße <a href="https://garden.example/morning" target="_blank" rel="noreferrer noopener">morgens</a> &amp; "nie" &lt;mittags&gt;.</p>', $rebuilt );
		$this->assertStringContainsString( 'alt="Ein &quot;Beet&quot; &amp; &lt;Tomaten&gt;"', $rebuilt );
		$this->assertStringContainsString( '{"label":"Suche \u002d\u002d \u0022Notizen\u0022 \u0026 \u003cmehr\u003e","buttonText":"Find","placeholder":"Tomatoes, beans …"}', $rebuilt );

		$markdown = SegmentFixtures::segmented( 'markdown-post.md' )->rebuild(
			array(
				'md/1/p'         => "# Roggen *braucht* <1>Zeit</1>, [nicht] `Kneten`.\n- <2>Zimmer</2> 1. Stufe",
				'md/6/tr/1/td/0' => 'Vorteig | Sauerteig',
			)
		);

		$this->assertStringContainsString( "\\# Roggen \\*braucht\\* **Zeit**, \\[nicht\\] \\`Kneten\\`.\n\\- *Zimmer* 1. Stufe", $markdown );
		$this->assertStringContainsString( '| Vorteig \\| Sauerteig | 12 h |', $markdown );
	}

	public function test_markdown_line_breaks_get_the_container_prefix_back(): void {
		$content = SegmentFixtures::segmented( 'markdown-post.md' );
		$rebuilt = $content->rebuild(
			array(
				'md/5/0/p'  => "Roggenteig klebt.\nGib kein Mehl dazu.\nNie.",
				'md/3/li/2' => "Ein Sauerteig, der sauer riecht,\nnicht scharf",
			)
		);

		$this->assertStringContainsString( "> Roggenteig klebt.\n> Gib kein Mehl dazu.\n> Nie.", $rebuilt );
		$this->assertStringContainsString( "- Ein Sauerteig, der sauer riecht,\n  nicht scharf\n  - If it smells", $rebuilt );
	}

	/**
	 * Reverse the inner words of each text piece between placeholders and
	 * add characters that need escaping.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function transform( string $text ): string {
		$output = '';

		foreach ( Placeholders::pieces( $text ) as $piece ) {
			if ( 'text' !== $piece['type'] ) {
				$output .= $piece['value'];
				continue;
			}

			$value   = $piece['value'];
			$leading = strlen( $value ) - strlen( ltrim( $value ) ) > 0 ? ' ' : '';
			$closing = strlen( $value ) - strlen( rtrim( $value ) ) > 0 ? ' ' : '';
			$words   = (array) preg_split( '/\s+/u', trim( $value ), -1, PREG_SPLIT_NO_EMPTY );

			// The words next to a placeholder stay in place, so nothing new touches it.
			if ( count( $words ) > 2 ) {
				$words = array_merge( array( $words[0] ), array_reverse( array_slice( $words, 1, -1 ) ), array( $words[ count( $words ) - 1 ] ) );
			}

			$output .= $leading . implode( ' ', $words ) . $closing;
		}

		return $output . ' "Q" & <';
	}

	/**
	 * Placeholder markup by number.
	 *
	 * @param array<int,\SiteChorus\Sync\Placeholder> $placeholders Placeholders.
	 * @return array<int,string>
	 */
	private static function markup( array $placeholders ): array {
		return array_map( static fn ( $placeholder ): string => $placeholder->markup, $placeholders );
	}

	/**
	 * The content without the outermost segment ranges.
	 *
	 * @param SegmentedContent $content Content.
	 * @return list<string>
	 */
	private static function skeleton( SegmentedContent $content ): array {
		$pieces = array();
		$cursor = 0;

		foreach ( $content->segments() as $segment ) {
			if ( $segment->start < $cursor ) {
				continue;
			}

			$pieces[] = substr( $content->content, $cursor, $segment->start - $cursor );
			$cursor   = $segment->end;
		}

		$pieces[] = substr( $content->content, $cursor );

		return $pieces;
	}
}
