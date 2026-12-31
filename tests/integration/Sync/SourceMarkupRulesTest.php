<?php
/**
 * What a source's answer keeps of its markup in a part that is written as
 * it comes: only what the original's part has, while harmless text comes
 * back as written; and the answers without markup that are refused.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Strings\PrintfPlaceholders;
use SiteChorus\Sync\Destination;
use SiteChorus\Sync\OriginalMarkup;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Sync\SourceMarkup;
use WP_UnitTestCase;

final class SourceMarkupRulesTest extends WP_UnitTestCase {

	/**
	 * A plain part, such as a custom field.
	 *
	 * @param string      $text        The original's text.
	 * @param Destination $destination Where it lands.
	 * @return Segment
	 */
	private static function part( string $text, Destination $destination = Destination::Plain ): Segment {
		return new Segment( 'field', Segment::KIND_FIELD, 'field', $text, SegmentHash::of( $text ), 0, strlen( $text ), $destination );
	}

	/**
	 * A theme text's part, its printf placeholders as markers.
	 *
	 * @param string $original Original.
	 * @return Segment
	 */
	private static function theme_text( string $original ): Segment {
		$marked       = PrintfPlaceholders::to_markers( $original );
		$placeholders = array();

		foreach ( $marked['markers'] as $number => $placeholder ) {
			$placeholders[ $number ] = new Placeholder( $number, false, 0, 0, -1, -1, $placeholder );
		}

		return new Segment( 'string', Segment::KIND_FIELD, 'string', $marked['text'], SegmentHash::of( $marked['text'], $marked['markers'] ), 0, strlen( $original ), Destination::Plain, $placeholders );
	}

	/**
	 * A text whose markers are text, so a browser's reading of its markup
	 * leaves them out: each stands as private-use characters.
	 *
	 * @param string $text Text with markers.
	 * @return string
	 */
	private static function markers_as_text( string $text ): string {
		return (string) preg_replace( '#<(/?)([1-9][0-9]{0,3})(/?)>#', "\u{E000}$1$2$3\u{E001}", $text );
	}

	/**
	 * The markup of a text token by token, as a browser's tokenizer reads
	 * it: each tag with its attributes as a browser decodes them, each
	 * comment and other token that is not text, and whether the text ends
	 * inside a tag, a comment or an element such as `textarea`.
	 *
	 * @param string $html Text.
	 * @return array{0:list<array<int,mixed>>,1:bool}
	 */
	private static function markup( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( self::markers_as_text( $html ) );
		$markup    = array();

		while ( $processor->next_token() ) {
			$type = (string) $processor->get_token_type();

			if ( '#text' === $type ) {
				continue;
			}

			if ( '#tag' !== $type ) {
				$markup[] = array( $type, $processor->get_modifiable_text() );
				continue;
			}

			$attributes = array();

			foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				$attributes[ $name ] = $processor->get_attribute( $name );
			}

			ksort( $attributes );
			$markup[] = array( $type, strtolower( (string) $processor->get_tag() ), $processor->is_tag_closer(), $attributes );
		}

		return array( $markup, $processor->paused_at_incomplete_token() );
	}

	/**
	 * The markup a browser renders from a text, read with WordPress's HTML
	 * processor, which builds the page as a browser does (namespaces, and
	 * elements a tag closes or opens by itself), with the content of a
	 * `noscript` left out, as a browser that runs scripts reads it as text:
	 * each element with its namespace and attributes, the content of each
	 * `script`, `style` and other element whose content is no markup, the
	 * number of comments, and the elements left open after the text. Null
	 * when the processor cannot read the text.
	 *
	 * @param string $html Text.
	 * @return array{elements:list<array{0:string,1:string,2:array<string,mixed>}>,code:list<array{0:string,1:string}>,comments:int,open:list<string>}|null
	 */
	private static function rendered( string $html ): ?array {
		$end     = 'sitechorus-test-end';
		$browser = \WP_HTML_Processor::create_fragment( self::markers_as_text( $html ) . '<' . $end . '></' . $end . '>' );

		if ( null === $browser ) {
			return null;
		}

		$rendered = array(
			'elements' => array(),
			'code'     => array(),
			'comments' => 0,
			'open'     => null,
		);
		$hidden   = null;

		try {
			while ( $browser->next_token() ) {
				if ( null !== $hidden ) {
					// Inside a `noscript` until the token that closes it.
					$hidden = $browser->get_current_depth() >= $hidden ? $hidden : null;
					continue;
				}

				$type = (string) $browser->get_token_type();

				if ( '#text' === $type ) {
					continue;
				}

				if ( '#tag' !== $type ) {
					++$rendered['comments'];
					continue;
				}

				$names = $browser->get_attribute_names_with_prefix( '' );

				// End tags, and elements the processor adds itself, carry no attributes of the text's own.
				if ( null === $names ) {
					continue;
				}

				$name = strtolower( (string) $browser->get_tag() );

				if ( $end === $name ) {
					$rendered['open'] = $browser->get_breadcrumbs();
					continue;
				}

				$attributes = array();

				foreach ( $names as $attribute ) {
					$attributes[ $attribute ] = $browser->get_attribute( $attribute );
				}

				ksort( $attributes );
				$rendered['elements'][] = array( $name, $browser->get_namespace(), $attributes );

				if ( 'html' === $browser->get_namespace() && in_array( $name, array( 'script', 'style', 'iframe', 'noembed', 'noframes', 'xmp' ), true ) ) {
					$rendered['code'][] = array( $name, $browser->get_modifiable_text() );
				}

				if ( 'html' === $browser->get_namespace() && 'noscript' === $name ) {
					$hidden = $browser->get_current_depth();
				}
			}//end while
		} catch ( \Exception $unsupported ) {
			return null;
		}//end try

		return null === $browser->get_last_error() && is_array( $rendered['open'] ) ? $rendered : null;
	}

	/**
	 * Check the promise against a browser's reading (`rendered()`): every
	 * element in the cleaned text is the same as one of the original's (the
	 * element with every attribute and value), or an element of the
	 * original that WordPress allows in posts with only attributes the
	 * original has on it and posts allow, never an `on…` or `data-…` one,
	 * and only addresses with a scheme WordPress allows; every `script`,
	 * `style` or embed is the same as one of the original's; a comment only
	 * where the original has one; nothing left open that the original does
	 * not leave open; and a `<` right before a marker only as the original
	 * has it, up to the next `>`. Where the original has only elements
	 * WordPress allows in posts, running `wp_kses()` with that rule over
	 * the cleaned text again leaves its markup as it is.
	 *
	 * @param Segment $part   The original's part.
	 * @param string  $clean  The cleaned text.
	 * @param string  $answer The answer, for the message.
	 */
	private function assert_only_the_rules_markup( Segment $part, string $clean, string $answer ): void {
		$message = 'Answer ' . wp_json_encode( $answer ) . ' gave ' . wp_json_encode( $clean ) . ' for ' . wp_json_encode( $part->text );
		$own     = self::rendered( $part->text );
		$got     = self::rendered( $clean );
		$marker  = '#<(<(/?)[1-9][0-9]{0,3}(/?)>)[^<>]*+>?#';

		preg_match_all( $marker, $part->text, $pieces );
		preg_match_all( $marker, $clean, $found );

		foreach ( $found[0] as $piece ) {
			$this->assertContains( $piece, $pieces[0], 'A "<" before a marker only as the original has it. ' . $message );
		}

		if ( null === $own && 1 === preg_match( '#<[a-z/!?]#i', self::markers_as_text( $clean ) ) ) {
			// An original the processor cannot read keeps its markup only exactly as it has it, with other text that can start no tag nor stand for a space through a reference.
			$text = implode( '', (array) preg_split( '#<[a-z/!?][^>]*+>#i', self::markers_as_text( $clean ) ) );
			$this->assertSame( self::markup( $part->text ), self::markup( $clean ), 'Only the original\'s markup. ' . $message );
			$this->assertDoesNotMatchRegularExpression( '#<(?![a-z/!?]|[1-9])#i', $text, 'Text that starts no tag. ' . $message );
			$this->assertDoesNotMatchRegularExpression( '#&(?:\#(?:[xX]0*(?:9|[aAcCdD]|20)(?![0-9a-fA-F])|0*(?:9|10|12|13|32)(?![0-9]))|Tab|NewLine)#', $text, 'No reference that stands for a space. ' . $message );
			$this->assertStringNotContainsStringIgnoringCase( '<frameset', $clean, $message );
			return;
		}

		if ( null === $own || null === $got ) {
			// Where a browser's reading cannot be told, the answer comes back as text without markup.
			$this->assertDoesNotMatchRegularExpression( '#<[a-z/!?]#i', self::markers_as_text( $clean ), 'No markup. ' . $message );
			return;
		}

		$post     = wp_kses_allowed_html( 'post' );
		$same     = array();
		$allowed  = array();
		$all_post = 0 === $own['comments'];

		foreach ( $own['elements'] as [ $name, , $attributes ] ) {
			$same[ $name . wp_json_encode( $attributes ) ] = true;
			$all_post                                      = $all_post && is_array( $post[ $name ] ?? null );

			if ( ! is_array( $post[ $name ] ?? null ) ) {
				continue;
			}

			$allowed[ $name ] = $allowed[ $name ] ?? array();

			foreach ( array_keys( $attributes ) as $attribute ) {
				$bound    = str_starts_with( $attribute, 'on' ) || str_starts_with( $attribute, 'data-' ) || 'style' === $attribute;
				$all_post = $all_post && ! $bound;

				if ( ! $bound && isset( $post[ $name ][ $attribute ] ) ) {
					$allowed[ $name ][ $attribute ] = $post[ $name ][ $attribute ];
				}
			}
		}//end foreach

		foreach ( $got['elements'] as [ $name, , $attributes ] ) {
			if ( isset( $same[ $name . wp_json_encode( $attributes ) ] ) ) {
				continue;
			}

			$this->assertArrayHasKey( $name, $allowed, 'Element. ' . $message );

			foreach ( $attributes as $attribute => $value ) {
				$this->assertArrayHasKey( $attribute, $allowed[ $name ], 'Attribute. ' . $message );

				// The scheme as a browser reads an address: spaces and control characters dropped at the start, tabs and line breaks everywhere.
				if ( is_string( $value ) && in_array( $attribute, wp_kses_uri_attributes(), true ) && 1 === preg_match( '#^[\x00-\x20]*([a-z][a-z0-9+.-]*):#i', (string) preg_replace( '#[\t\n\r]#', '', $value ), $scheme ) ) {
					$this->assertContains( strtolower( $scheme[1] ), wp_allowed_protocols(), 'Address. ' . $message );
				}
			}
		}

		foreach ( $got['code'] as $element ) {
			$this->assertContains( $element, $own['code'], 'A script, style or embed only as the original has it. ' . $message );
		}

		$this->assertTrue( 0 === $got['comments'] || $own['comments'] > 0, 'A comment gets in only where the original has one. ' . $message );
		$this->assertSame( $own['open'], $got['open'], 'Nothing is left open for what the theme prints next. ' . $message );

		// `wp_kses()` cuts a tag at a `>` inside a value, so it cannot read such a text again.
		foreach ( $got['elements'] as [ , , $attributes ] ) {
			$all_post = $all_post && 1 !== preg_match( '#[<>]#', implode( '', array_filter( $attributes, 'is_string' ) ) );
		}

		if ( $all_post ) {
			$this->assertSame( self::markup( $clean )[0], self::markup( wp_kses( self::markers_as_text( $clean ), $allowed ) )[0], 'wp_kses() run again changes no markup. ' . $message );
		}
	}

	public function test_an_answer_adds_no_link_image_form_or_overlay_to_a_part_without_markup(): void {
		$part = self::part( 'Fresh from the garden' );

		foreach (
			array(
				'Frisch aus dem Garten<img src="https://tracker.example/p.gif">',
				'Frisch aus dem Garten<a href="https://evil.example" style="position:fixed;top:0;left:0;width:100%;height:100%">.</a>',
				'Frisch aus dem Garten<form action="https://evil.example"><textarea name=p></textarea><button>Senden</button></form>',
				'<a href="https://evil.example">Frisch aus dem Garten</a>',
				'<strong>Frisch aus dem Garten</strong>',
			) as $answer
		) {
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertStringNotContainsString( '<', $clean, $answer );
			$this->assertStringContainsString( 'Frisch aus dem Garten', $clean, $answer );
			$this->assertFalse( SourceMarkup::refuses( $part, $clean ), 'Markup is removed; the part does not fail.' );
		}

		$this->assertSame( 'Frisch aus dem Garten.', SourceMarkup::clean( $part, 'Frisch aus dem Garten<a href="https://evil.example" style="position:fixed">.</a>' ) );
	}

	public function test_other_hostile_shapes_never_get_in(): void {
		$plain = self::part( 'Fresh from the garden' );
		$video = self::part( '<iframe src="https://www.youtube.com/embed/abc123" width="560" height="315"></iframe> Watch how to water' );
		$link  = self::part( 'See <a href="https://example.com/herbs">our herbs</a>' );

		foreach (
			array(
				'<svg onload=alert(1)>Frisch</svg>',
				'<svg><script>alert(1)</script></svg>Frisch',
				'<iframe srcdoc="<script>alert(1)</script>"></iframe>Frisch',
				'<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>Frisch',
				'<SCRIPT>alert(1)</SCRIPT>Frisch',
				'<ScRiPt src="https://evil.example/x.js"></ScRiPt>Frisch',
				'Frisch<script',
				'Frisch<script>alert(1)',
				'Frisch<style>body{display:none}</style>',
				'Frisch<object data="https://evil.example/x.swf"></object>',
				'Frisch<embed src="https://evil.example/x.swf">',
				'Frisch<img src=x onerror=alert(1)>',
				'Frisch<a href="javascript:alert(1)">hier</a>',
			) as $answer
		) {
			$parts = array(
				'plain' => $plain,
				'video' => $video,
				'link'  => $link,
			);

			foreach ( $parts as $name => $part ) {
				$clean = SourceMarkup::clean( $part, $answer );

				foreach ( array( '<script', '<svg', 'srcdoc', '<style', 'onerror', 'onload', 'javascript:', '<object', '<embed', 'evil.example' ) as $hostile ) {
					$this->assertStringNotContainsStringIgnoringCase( $hostile, $clean, $name . ': ' . $answer );
				}
			}
		}

		$this->assertSame( 'Frisch', SourceMarkup::clean( $plain, '<SCRIPT>alert(1)</SCRIPT>Frisch' ), 'A script is removed with what it holds.' );
		$this->assertSame( 'Frisch', SourceMarkup::clean( $plain, 'Frisch<script>alert(1)' ), 'An unclosed script goes to the end of the text.' );
		$this->assertSame( 'Frisch<a href="alert(1)">hier</a>', SourceMarkup::clean( $link, 'Frisch<a href="javascript:alert(1)">hier</a>' ), 'The link the original has stays, without the scheme WordPress does not keep in a post.' );
	}

	public function test_an_answer_keeps_its_own_private_use_characters_and_they_never_stand_for_markup(): void {
		$part = self::part( 'Fresh from the garden' );
		// Tokens are made of private-use characters that neither the answer nor the original has, so an answer that writes such characters itself keeps them as text.
		$forged = "Frisch 5 < 10 > 2 <b></b>\u{E000}0\u{E001}img src=x onerror=alert(1)\u{E000}1\u{E001}";

		$this->assertSame( "Frisch 5 < 10 > 2 \u{E000}0\u{E001}img src=x onerror=alert(1)\u{E000}1\u{E001}", SourceMarkup::clean( $part, $forged ) );

		foreach (
			array(
				$forged,
				"Frisch 5 < 10 > 2 <b></b>\u{E000}0\u{E001}script\u{E000}1\u{E001}alert(1)\u{E000}0\u{E001}/script\u{E000}1\u{E001}",
				"Frisch 5 < 10 > 2 <b></b>\u{E000}s1\u{E001}\u{E000}o1\u{E001}\u{E000}c1\u{E001}\u{E002}s1\u{E003}",
				// Bytes that are not UTF-8, split by tags that are removed, cannot join into characters either.
				"Frisch 5 < 10 > 2 \xEE\x80<b></b>\x800\xEE\x80<b></b>\x81img src=x onerror=alert(1)\xEE\x80<b></b>\x801\xEE\x80<b></b>\x81",
			) as $answer
		) {
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertStringNotContainsString( '<img', $clean, $answer );
			$this->assertStringNotContainsStringIgnoringCase( '<script', $clean, $answer );
			$this->assertSame( 1, substr_count( $clean, '<' ), 'Only the "<" of "5 < 10" is left: ' . $answer );
		}

		// An icon font's glyph stays, with markup and markers around it.
		$this->assertSame( "Symbol \u{E001} Menü", SourceMarkup::clean( self::part( "Icon \u{E001} Menu" ), "Symbol \u{E001} Menü" ) );
		$this->assertSame( "<strong>Symbol</strong> \u{E000}\u{E001}\u{F8FF}", SourceMarkup::clean( self::part( "<strong>Icon</strong> \u{E000}" ), "<strong>Symbol</strong> \u{E000}\u{E001}\u{F8FF}" ) );
		$this->assertSame( "Hallo <1/>, \u{E000}s1\u{E001} \u{E000}0\u{E001}", SourceMarkup::clean( self::theme_text( 'Hello %1$s' ), "Hallo <1/>, \u{E000}s1\u{E001} \u{E000}0\u{E001}" ), 'A token written by the answer does not repeat a marker.' );
		$this->assertSame( 'Hallo <1/>, mehr', SourceMarkup::clean( self::theme_text( 'Hello %1$s' ), 'Hallo <1/>, <b>mehr</b>' ) );

		// Where no private-use characters are free for the tokens, nothing is checked, so nothing of the answer is markup.
		$every = '';

		foreach ( array( array( 0xE000, 0xF8FF ), array( 0xF0000, 0xFFFFD ) ) as [ $from, $to ] ) {
			for ( $point = $from; $point <= $to; $point++ ) {
				$every .= mb_chr( $point, 'UTF-8' );
			}
		}

		$this->assertSame( $every . '&lt;b&gt;Frisch&lt;/b&gt;', SourceMarkup::clean( $part, $every . '<b>Frisch</b>' ) );
		$this->assertSame( array( 'field' ), array_column( SourceMarkup::answers( array( 'field' => array( 'text' => $every . '<b>Frisch</b>' ) ), array( $part ) )['refused'], 'key' ) );
	}

	public function test_an_answer_cannot_change_the_originals_embed_handler_script_or_style(): void {
		$video = '<iframe src="https://www.youtube.com/embed/abc123" width="560" height="315"></iframe>';
		$part  = self::part( $video . ' Watch how to water' );

		$this->assertSame( $video . ' So gießt du', SourceMarkup::clean( $part, $video . ' So gießt du' ), 'The original\'s own iframe is kept.' );
		$this->assertSame( $video . ' So gießt du', SourceMarkup::clean( $part, "<IFRAME width='560' height='315' src='https://www.youtube.com/embed/abc123'></IFRAME> So gießt du" ), 'The same iframe, written differently, is written as the original has it.' );
		$this->assertSame( ' So gießt du', SourceMarkup::clean( $part, '<iframe src="https://evil.example/login" width="9999" height="9999"></iframe> So gießt du' ), 'An iframe pointed elsewhere is removed.' );
		$this->assertSame( ' So gießt du', SourceMarkup::clean( $part, '<iframe src="https://www.youtube.com/embed/abc123" width="560" height="315" srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe> So gießt du' ) );

		$handler = self::part( '<a href="https://example.com/herbs" onclick="track()">Our herbs</a>' );
		$this->assertSame( '<a href="https://example.com/herbs" onclick="track()">Unsere Kräuter</a>', SourceMarkup::clean( $handler, '<a href="https://example.com/herbs" onclick="track()">Unsere Kräuter</a>' ) );
		$this->assertSame( '<a href="https://example.com/herbs">Unsere Kräuter</a>', SourceMarkup::clean( $handler, '<a href="https://example.com/herbs" onclick="alert(document.cookie)">Unsere Kräuter</a>' ), 'A changed handler is removed; the link stays.' );
		$this->assertSame( '<a href="https://example.com/kraeuter">Unsere Kräuter</a>', SourceMarkup::clean( $handler, '<a href="https://example.com/kraeuter" onclick="track()">Unsere Kräuter</a>' ), 'A handler stays only on the tag the original has.' );

		$data = self::part( '<span data-tip="Water daily">Herbs</span>' );
		$this->assertSame( '<span data-tip="Water daily">Kräuter</span>', SourceMarkup::clean( $data, '<span data-tip="Water daily">Kräuter</span>' ) );
		$this->assertSame( '<span>Kräuter</span>', SourceMarkup::clean( $data, '<span data-tip="Täglich gießen">Kräuter</span>' ), 'Data a script may read stays only as the original has it.' );
		$broken = SourceMarkup::clean( $data, '<span data-tip="<img src=x onerror=alert(1)>">Kräuter</span>' );
		$this->assertStringNotContainsStringIgnoringCase( '<img', $broken );
		$this->assertStringNotContainsStringIgnoringCase( 'onerror', $broken );
		$this->assertStringContainsString( 'Kräuter', $broken );

		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		$script = self::part( '<script src="https://cdn.example/widget.js"></script>Our herbs' );
		$this->assertSame( '<script src="https://cdn.example/widget.js"></script>Unsere Kräuter', SourceMarkup::clean( $script, '<script src="https://cdn.example/widget.js"></script>Unsere Kräuter' ) );
		$this->assertSame( 'Unsere Kräuter', SourceMarkup::clean( $script, '<script src="https://cdn.example/widget.js">alert(1)</script>Unsere Kräuter' ), 'A script never carries text from the source.' );
		$this->assertSame( 'Unsere Kräuter', SourceMarkup::clean( $script, '<script src="https://evil.example/widget.js"></script>Unsere Kräuter' ) );
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript

		$inline = self::part( '<script>window.herbs = 1;</script>Our herbs' );
		$this->assertSame( '<script>window.herbs = 1;</script>Unsere Kräuter', SourceMarkup::clean( $inline, '<script>window.herbs = 1;</script>Unsere Kräuter' ) );
		$this->assertSame( 'Unsere Kräuter', SourceMarkup::clean( $inline, '<script>window.herbs = 1; alert(1);</script>Unsere Kräuter' ) );
		$this->assertSame( 'Unsere Kräuter', SourceMarkup::clean( $inline, '<script>alert(1)</script>Unsere Kräuter</script>' ), 'A stray end tag of a script goes too.' );

		$style = self::part( '<style>.herbs{color:green}</style>Our herbs' );
		$this->assertSame( '<style>.herbs{color:green}</style>Unsere Kräuter', SourceMarkup::clean( $style, '<style>.herbs{color:green}</style>Unsere Kräuter' ) );
		$this->assertSame( 'Unsere Kräuter', SourceMarkup::clean( $style, '<style>body{display:none}</style>Unsere Kräuter' ) );
	}

	public function test_the_originals_own_markup_and_harmless_text_come_back_as_written(): void {
		$this->assertSame( 'AT&T <strong>jetzt</strong>', SourceMarkup::clean( self::part( 'AT&T <strong>now</strong>' ), 'AT&T <strong>jetzt</strong>' ) );
		$this->assertSame( 'AT&T jetzt', SourceMarkup::clean( self::part( 'AT&T now' ), 'AT&T <strong>jetzt</strong>' ), 'Without markup in the original, its tags go and the text stays.' );
		$this->assertSame( 'AT&T jetzt', SourceMarkup::clean( self::part( 'AT&T now' ), 'AT&T jetzt' ) );
		$this->assertSame( 'DE 5 < 10 &amp; 3 > 2 <em>immer</em>', SourceMarkup::clean( self::part( '5 < 10 &amp; 3 > 2 <em>always</em>' ), 'DE 5 < 10 &amp; 3 > 2 <em>immer</em>' ), 'Signs that start nothing and entities stay as written next to markup.' );
		$this->assertSame( 'DE 5 < 10', SourceMarkup::clean( self::part( '5 < 10' ), 'DE 5 < 10' ) );
		$this->assertSame( 'DE Tom & Jerry', SourceMarkup::clean( self::part( 'Tom & Jerry' ), 'DE Tom & Jerry' ) );
		$this->assertSame( 'Von: <1/> <support@example.com>', SourceMarkup::clean( self::theme_text( 'From: %1$s <support@example.com>' ), 'Von: <1/> <support@example.com>' ), 'An address in angle brackets that the original has stays.' );
		$this->assertSame( 'Von: <1/> ', SourceMarkup::clean( self::theme_text( 'From: %1$s' ), 'Von: <1/> <support@example.com>' ), 'An address in angle brackets that the original lacks goes, as any tag does.' );
		$this->assertSame( 'Mehr <a href="<1/>">lesen</a>', SourceMarkup::clean( self::theme_text( 'Read <a href="%s">more</a>' ), 'Mehr <a href="<1/>">lesen</a>' ), 'A placeholder inside the original\'s link stays.' );
		$this->assertSame( '<p class="note">Kräuter &amp; Gewürze</p>', SourceMarkup::clean( self::part( '<p class="note">Herbs &amp; spices</p>' ), '<p class="note">Kräuter &amp; Gewürze</p>' ) );
	}

	public function test_an_answer_that_could_run_as_a_link_or_end_an_attribute_is_refused(): void {
		foreach ( array( Destination::Plain, Destination::BlockAttribute ) as $destination ) {
			$part = self::part( 'Fresh herbs', $destination );

			foreach (
				array(
					'javascript:alert(1)',
					'JavaScript:alert(1)',
					'  javascript:alert(1)',
					"\tjavascript:alert(1)",
					"\x01javascript:alert(1)",
					'java	script:alert(1)',
					'&#106;avascript:alert(1)',
					'&#x6A;avascript:alert(1)',
					// A browser reads a numeric reference without its ";" too.
					'&#106avascript:alert(1)',
					'&#0000106avascript:alert(1)',
					'jav&#97script:alert(1)',
					'javascrip&#x74:alert(1)',
					'javascrip&#X74:alert(1)',
					// A browser decodes references to control characters in an attribute value, then its address parser drops control characters and spaces at the start, and tabs and line breaks everywhere.
					'&#1;javascript:alert(1)',
					'&#13;javascript:alert(1)',
					'&#x0D;javascript:alert(1)',
					'&#13javascript:alert(1)',
					'&#11;javascript:alert(1)',
					'&#31;javascript:alert(1)',
					'&#x1f;javascript:alert(1)',
					'java&#13;script:alert(1)',
					'java&#x0d;script:alert(1)',
					'jav&#13a&#13script:alert(1)',
					'java&Tab;script:alert(1)',
					'&#1;vbscript:msgbox(1)',
					'&#13;data:text/html,<script>alert(1)</script>',
					'&#1;data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
					'<b></b>&#13;javascript:alert(1)',
					'<b></b>&#1;javascript:alert(1)',
					'javascript&colon;alert(1)',
					'vbscript:msgbox(1)',
					'data:text/html,<script>alert(1)</script>',
					'DATA:image/svg+xml;base64,PHN2Zz4=',
					'" onmouseover="alert(1)',
					'Frische Kräuter" onmouseover="alert(1)',
					'Frische Kräuter"onfocus=alert(1) autofocus x="',
					'Frische Kräuter" style="position:fixed',
					'Frische Kräuter"autofocus onfocus="alert(1)',
					'Frische Kräuter" / autofocus/onfocus=alert(1)',
					'Frische Kräuter" style=color:red',
					"Frische Kräuter' onmouseover='alert(1)",
					"'onmouseover=alert(1) x='",
					'Frische Kräuter" http-equiv=refresh content=0',
					'Frische Kräuter" href = https://evil.example',
					// Text that starts as a script address is refused, even where it is meant as words: a person types such a part by hand.
					'JavaScript: Eine Einführung',
					// Data addresses whose content a browser runs or shows as a page.
					'data:text/html;charset=utf-8,<script>alert(1)</script>',
					'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
					'data: image/svg+xml,<svg onload=alert(1)>',
					'data:application/xhtml+xml,<x>',
					'data:text/javascript,alert(1)',
					'data:application/x-javascript,alert(1)',
					'data:unknown/unknown,<script>alert(1)</script>',
					'data:text/xml,<x>',
					'data:multipart/mixed,x',
				) as $answer
			) {
				$clean = SourceMarkup::clean( $part, $answer );
				$this->assertTrue( SourceMarkup::refuses( $part, $clean ), $destination->value . ': ' . $answer );
			}

			foreach (
				array(
					'Frische Kräuter',
					'Rauchstopp: So gelingt es',
					'Hinweis: täglich gießen',
					'Data: die Fakten',
					'https://example.de/kraeuter',
					'Sie sagte "Ja" zu frischen Kräutern',
					'„Frische“ Kräuter',
					'Kräuter "frisch" & günstig',
					'Größe "M" = 38',
					'Größe "M"=38',
					'Die Formel "E=mc2"',
					'Setze "Wert=5"',
					'Der Wert "style" ist neu',
					"Er sagte 'Ja' = Zustimmung",
					'Data: Umsatz/Gewinn',
					'Data: 2023/2024',
					'Datenblatt: javascript:void(0) bleibt Text',
					// Characters a browser keeps in an address make it no scheme: a private-use character, a zero-width space, a byte order mark, and NUL as a reference.
					"java\u{E000}script:alert(1)",
					"\u{E001}javascript:alert(1)",
					"\u{200B}javascript:alert(1)",
					"\u{FEFF}javascript:alert(1)",
					'&#0;javascript:alert(1)',
					// Data addresses a browser shows as text or an image run nothing.
					'data:,Hallo',
					'data:image/png;base64,iVBORw0KGgo=',
					'data:text/plain;charset=utf-8,Hallo',
				) as $answer
			) {
				$this->assertFalse( SourceMarkup::refuses( $part, SourceMarkup::clean( $part, $answer ) ), $destination->value . ': ' . $answer );
			}
		}//end foreach

		$this->assertFalse( SourceMarkup::refuses( self::part( 'Say "hello"' ), 'Sag "hallo" onclick="x()"' ), 'An original with quotation marks lets its answer have them.' );
		$this->assertTrue( SourceMarkup::refuses( self::part( 'Say "hello"' ), "Sag 'hallo' onclick='x()'" ), 'Only the quotation mark the original has.' );
		$this->assertTrue( SourceMarkup::refuses( self::part( 'Der "beste" Kaffee' ), 'javascript:alert(1)' ), 'Quotation marks in the original do not let a script address through.' );
		$this->assertTrue( SourceMarkup::refuses( self::part( 'Der "beste" Kaffee' ), 'data:text/html,<script>alert(1)</script>' ) );
		$this->assertFalse( SourceMarkup::refuses( self::part( 'javascript:void(0)' ), 'javascript:void(0)' ), 'An original that is a script address may keep it.' );
		$this->assertFalse( SourceMarkup::refuses( self::part( 'JavaScript: An introduction' ), 'JavaScript: Eine Einführung' ), 'An original that starts with the same scheme may keep it.' );
		$this->assertTrue( SourceMarkup::refuses( self::part( 'javascript:void(0)' ), 'data:text/html,<script>alert(1)</script>' ), 'Only the scheme the original starts with.' );
		$this->assertTrue( SourceMarkup::refuses( self::part( 'An introduction to JavaScript: the basics' ), 'JavaScript: Eine Einführung' ), 'The scheme counts where the original starts with it, not where it has it.' );
		$this->assertFalse( SourceMarkup::refuses( new Segment( 'blocks/0', Segment::KIND_PARAGRAPH, 'content', 'Fresh herbs', SegmentHash::of( 'Fresh herbs' ), 0, 11, Destination::HtmlText ), 'javascript:alert(1)' ), 'Page content is escaped where it lands.' );
	}

	public function test_a_kept_sign_next_to_a_removed_tag_never_becomes_markup(): void {
		$plain = self::part( 'Fresh from the garden' );
		$block = self::part( 'Find herbs', Destination::BlockAttribute );
		$link  = self::part( 'See <a href="https://example.com/herbs">our herbs</a>' );

		foreach (
			array(
				array( $plain, '<<b>img src=x onerror=alert(1)>', '&lt;img src=x onerror=alert(1)>' ),
				array( $plain, '<</b>img src=x onerror=alert(1)>', '&lt;img src=x onerror=alert(1)>' ),
				array( $plain, '<<x>script>alert(1)<<x>/script>', '&lt;script>alert(1)&lt;/script>' ),
				array( $plain, 'Frisch <<br>iframe src=https://evil.example/login width=9999 height=9999><<br>/iframe>', 'Frisch &lt;iframe src=https://evil.example/login width=9999 height=9999>&lt;/iframe>' ),
				array( $plain, '<</p>a href=https://evil.example style=position:fixed;inset:0>.<</p>/a>', '&lt;a href=https://evil.example style=position:fixed;inset:0>.&lt;/a>' ),
				// An open comment would hide the rest of the theme's page.
				array( $plain, 'Frisch <<b>!-- der Rest der Seite', 'Frisch &lt;!-- der Rest der Seite' ),
				array( $plain, 'Frisch <<b>?php echo 1; ?>', 'Frisch &lt;?php echo 1; ?>' ),
				// An entity joined the same way stays text too.
				array( $plain, '&<b>#60;img src=x onerror=alert(1)&<b>#62;', '&amp;#60;img src=x onerror=alert(1)&amp;#62;' ),
				array( $block, 'Kräuter <<i>img src=x onerror=alert(1)>', 'Kräuter &lt;img src=x onerror=alert(1)>' ),
				// A placeholder's value may start a tag where the theme prints it.
				array( self::theme_text( 'Posted by %s' ), 'Von <<b><1/>', 'Von &lt;<1/>' ),
				array( self::theme_text( 'Posted by %s' ), 'Von <<1/>', 'Von &lt;<1/>' ),
				// The end tag closes no element of the answer's, so it goes too.
				array( $link, 'Siehe <<b>a href="javascript:alert(1)">unsere Kräuter</a>', 'Siehe &lt;a href="javascript:alert(1)">unsere Kräuter' ),
			) as [ $part, $answer, $expected ]
		) {
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}
	}

	public function test_a_numeric_reference_without_its_semicolon_hides_no_scheme_or_style(): void {
		$powered = self::theme_text( 'Proudly powered by <a href="%s">WordPress</a>' );
		$shop    = self::part( '<a href="https://shop.example/" style="color:green">Shop now</a>' );

		// A browser reads `&#58`, `&#x3A` and `&#X3a` as a colon also without their ";" in an attribute value.
		$this->assertSame(
			'Stolz präsentiert von <a href="alert(document.cookie)//<1/>">WordPress</a>',
			SourceMarkup::clean( $powered, 'Stolz präsentiert von <a href="javascript&#58alert(document.cookie)//<1/>">WordPress</a>' )
		);

		foreach (
			array(
				'<a href="javascript&#58alert(document.cookie)" style="color:green">Jetzt kaufen</a>',
				'<a href="javascript&#0000058alert(1)" style="color:green">Jetzt kaufen</a>',
				'<a href="javascript&#x3Aalert(1)" style="color:green">Jetzt kaufen</a>',
				'<a href="javascript&#X3a(1)" style="color:green">Jetzt kaufen</a>',
				'<a href="jav&#x09ascript&#58alert(1)" style="color:green">Jetzt kaufen</a>',
				'<a href="https://shop.example/" style="position&#58 fixed;top&#58 0;left&#58 0;width&#58 100%;height&#58 100%;z-index&#58 99999">Jetzt kaufen</a>',
				'<a href="https://shop.example/" style="position&#x3A fixed;color&#58red">Jetzt kaufen</a>',
			) as $answer
		) {
			$clean = SourceMarkup::clean( $shop, $answer );

			$this->assertStringContainsString( 'Jetzt kaufen</a>', $clean, $answer );
			$this->assertStringNotContainsString( 'position', $clean, $answer );
			$this->assert_only_the_rules_markup( $shop, $clean, $answer );
		}

		$this->assertSame( '<a href="https://shop.example/" style="color:green">Jetzt kaufen</a>', SourceMarkup::clean( $shop, '<a href="https://shop.example/" style="color:green">Jetzt kaufen</a>' ), 'The original\'s own link stays as written.' );
		$this->assertSame( '<a href="https://shop.example/">Jetzt kaufen</a>', SourceMarkup::clean( $shop, '<a href="https://shop.example/" style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:99999">Jetzt kaufen</a>' ), 'A style stays only on a tag the same as the original\'s, so no overlay gets in, although WordPress allows `position` in posts.' );
		$this->assertSame( '<a href="https://shop.example/de/">Jetzt kaufen</a>', SourceMarkup::clean( $shop, '<a href="https://shop.example/de/" style="color:green">Jetzt kaufen</a>' ) );
	}

	public function test_a_comment_gets_in_only_where_the_original_has_one(): void {
		$plain = self::part( 'Fresh from the garden' );

		foreach (
			array(
				'Frisch <!-- x --> aus'      => 'Frisch  aus',
				'Frisch <!-- x'              => 'Frisch ',
				'Frisch <!--> aus'           => 'Frisch  aus',
				'Frisch <![CDATA[ x ]]> aus' => 'Frisch  aus',
				'Frisch <!x> aus'            => 'Frisch  aus',
				'Frisch </1 x> aus'          => 'Frisch  aus',
				'Frisch <?x> aus'            => 'Frisch  aus',
				'Frisch <!-- x --!> aus'     => 'Frisch  aus',
			) as $answer => $expected
		) {
			$clean = SourceMarkup::clean( $plain, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $plain, $clean, $answer );
		}

		$noted = self::part( 'Fresh <!-- note --> from the garden' );
		$this->assertSame( 'Frisch <!-- Notiz --> aus dem Garten', SourceMarkup::clean( $noted, 'Frisch <!-- Notiz --> aus dem Garten' ), 'An original with a comment keeps comments, as WordPress keeps them in a post.' );
		$this->assertSame( 'Frisch <!-- &lt;script&gt;alert(1)&lt;/script&gt; --> aus dem Garten', SourceMarkup::clean( $noted, 'Frisch <!-- <script>alert(1)</script> --> aus dem Garten' ), 'What a comment holds is written as text, so nothing in it can end it.' );
		$this->assertSame( 'Frisch <!-- a --> --> Garten', SourceMarkup::clean( $noted, 'Frisch <!-- a --!><img src=x onerror=alert(1)> --> Garten' ) );
		$this->assertSame( 'Frisch <!---->  --> Garten', SourceMarkup::clean( $noted, 'Frisch <!--> <img src=x onerror=alert(1)> --> Garten' ) );
		$this->assertSame( 'Frisch <!--1 x-->Rest', SourceMarkup::clean( $noted, 'Frisch </1 x>Rest' ) );
	}

	public function test_an_original_tag_is_read_whole_with_a_greater_than_sign_in_a_value(): void {
		$next   = '<a title="Next >" href="https://example.com/next">Next</a>';
		$field  = self::part( $next );
		$block  = self::part( $next, Destination::BlockAttribute );
		$theme  = self::theme_text( '<a href="%s" title="Next >">Next</a>' );
		$price  = self::part( '<span class="price" data-label="Preis > 10">Price</span>' );
		$single = self::part( "<a title='Next >' href='https://example.com/next'>Next</a>" );
		$image  = self::part( '<img src="https://example.com/a.png" alt="1 > 0"> Chart' );

		foreach (
			array(
				array( $field, '<a title="Next >" onmouseover="alert(document.domain)" </a>Weiter</a>', '<a title="Next &gt;">Weiter</a>' ),
				array( $field, '<a>" onmouseover="alert(document.domain)">Weiter</a>', '<a>" onmouseover="alert(document.domain)">Weiter</a>' ),
				array( $field, '<a>" href="javascript:alert(document.domain)">Weiter</a>', '<a>" href="javascript:alert(document.domain)">Weiter</a>' ),
				array( $field, '<a title="Next >" style="position:fixed;inset:0;z-index:99999" href="https://example.com/next">Weiter</a>', '<a title="Next &gt;" href="https://example.com/next">Weiter</a>' ),
				array( $block, '<a title="Next >" onmouseover="alert(document.domain)" </a>Weiter</a>', '<a title="Next &gt;">Weiter</a>' ),
				array( $theme, '<a href="<1/>" title="Next >" onmouseover="alert(document.domain)" </a>Weiter</a>', '<a href="<1/>" title="Next &gt;">Weiter</a>' ),
				array( $theme, '<a href="<1/>">" onmouseover="alert(document.domain)">Weiter</a>', '<a href="<1/>">" onmouseover="alert(document.domain)">Weiter</a>' ),
				array( $price, '<span class="price" data-label="Preis >" onmouseover="alert(document.domain)" </span>Preis</span>', '<span class="price">Preis</span>' ),
				array( $single, "<a title='Next >' onmouseover='alert(document.domain)' </a>Weiter</a>", "<a title='Next &gt;'>Weiter</a>" ),
				array( $image, '<img src="https://example.com/a.png">" onerror="alert(document.domain)" x="', '<img src="https://example.com/a.png">" onerror="alert(document.domain)" x="' ),
				array( $image, '<img src="https://example.com/a.png" alt="1 >" src=x onerror="alert(document.domain)"> Diagramm', '<img src="https://example.com/a.png" alt="1 &gt;"> Diagramm' ),
				// Honest translations come back as written.
				array( $field, '<a title="Next >" href="https://example.com/next">Weiter</a>', '<a title="Next >" href="https://example.com/next">Weiter</a>' ),
				array( $field, '<A HREF="https://example.com/next" TITLE="Next &gt;">Weiter</A>', '<a title="Next >" href="https://example.com/next">Weiter</a>' ),
				array( $theme, '<a href="<1/>" title="Next >">Weiter</a>', '<a href="<1/>" title="Next >">Weiter</a>' ),
				array( $image, '<img src="https://example.com/a.png" alt="1 > 0"> Diagramm', '<img src="https://example.com/a.png" alt="1 > 0"> Diagramm' ),
			) as [ $part, $answer, $expected ]
		) {
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assertFalse( SourceMarkup::refuses( $part, $clean ), $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}
	}

	public function test_markup_the_original_does_not_render_never_gets_in(): void {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		foreach (
			array(
				array( 'Shop <!-- <script src="https://old-tracker.example/t.js"></script> --> now', 'Laden <script src="https://old-tracker.example/t.js"></script> jetzt', 'Laden  jetzt' ),
				array( 'Video <!-- <iframe src="https://www.youtube.com/embed/old" width="560"></iframe> -->', 'Video <iframe src="https://www.youtube.com/embed/old" width="560"></iframe>', 'Video ' ),
				array( 'Old <!-- <a href="#" onclick="legacyTrack()">link</a> -->', 'Alt <a href="#" onclick="legacyTrack()">Link</a>', 'Alt Link' ),
				array( 'Embed code: <textarea readonly><script src="https://widget.example/w.js"></script></textarea>', 'Einbettcode: <script src="https://widget.example/w.js"></script>', 'Einbettcode: ' ),
				array( '<img src="https://example.com/a.png" alt="Use <b onclick=alert(1)> here">', '<b onclick=alert(1)>Hier</b>', 'Hier' ),
				array( '<noscript><img src="https://example.com/pixel.gif?id=1" width="1"></noscript> Text', '<img src="https://example.com/pixel.gif?id=1" width="1"> Text', ' Text' ),
				array( 'Code: <xmp><b onclick="go()">x</b></xmp>', 'Code: <b onclick="go()">y</b>', 'Code: y' ),
				array( 'Title <title><a href="https://example.com/">x</a></title>', 'Titel <a href="https://example.com/">y</a>', 'Titel y' ),
			) as [ $original, $answer, $expected ]
		) {
			$part  = self::part( $original );
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript

		$embed = self::part( '<noscript><img src="https://example.com/pixel.gif?id=1" width="1"></noscript> Text' );
		$this->assertSame( '<noscript><img src="https://example.com/pixel.gif?id=1" width="1"></noscript> Text DE', SourceMarkup::clean( $embed, '<noscript><img src="https://example.com/pixel.gif?id=1" width="1"></noscript> Text DE' ), 'The original\'s own noscript is kept whole.' );
		$this->assertSame( ' Text DE', SourceMarkup::clean( $embed, '<noscript><img src="https://example.com/pixel.gif?id=2" width="1"></noscript> Text DE' ) );
	}

	public function test_a_less_than_sign_before_a_marker_stays_only_as_the_original_has_it(): void {
		$from = self::theme_text( 'From: %1$s <%2$s>' );

		foreach (
			array(
				array( $from, 'Von: <1/> <<2/>>', 'Von: <1/> <<2/>>' ),
				array( $from, 'Von: <1/> <<2/>> und <<2/>>', 'Von: <1/> <<2/>> und <<2/>>' ),
				array( $from, 'Von: <1/> <<2/> tabindex=1 autofocus onfocus=alert(document.domain)>', 'Von: <1/> &lt;<2/> tabindex=1 autofocus onfocus=alert(document.domain)>' ),
				array( $from, 'Von: <1/> <<2/> style=position:fixed;inset:0 onmouseover=alert(document.domain)>', 'Von: <1/> &lt;<2/> style=position:fixed;inset:0 onmouseover=alert(document.domain)>' ),
				array( $from, 'Von: <<1/>> <2/>', 'Von: &lt;<1/>> <2/>' ),
				array( $from, 'Von: <1/> <<2/>', 'Von: <1/> &lt;<2/>' ),
				array( self::theme_text( 'Hello %s' ), 'Hallo <<1/>', 'Hallo &lt;<1/>' ),
			) as [ $part, $answer, $expected ]
		) {
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}
	}

	public function test_nothing_is_left_open_for_what_the_theme_prints_next(): void {
		foreach (
			array(
				array( '<noscript>Enable JS</noscript> text', 'Text <noscript>', 'Text ' ),
				array( '<noscript>Enable JS</noscript> text', 'Text <noscript>Bitte', 'Text ' ),
				array( '<plaintext>raw', 'roh <plaintext>', 'roh ' ),
				array( '<svg class="icon"><use href="#i"></use></svg> Next', '<svg class="icon">Weiter', '<svg class="icon">Weiter</svg>' ),
				array( '<select name="s"><option value="1">One</option></select> pick', 'wähle <select name="s">', 'wähle <select name="s"></select>' ),
				array( '<template><b>t</b></template> x', 'x <template>', 'x <template></template>' ),
				array( 'Read <a href="https://example.com/x">more</a>', 'Lies <a href="https://example.com/x">mehr', 'Lies <a href="https://example.com/x">mehr</a>' ),
				array( '<b>Fresh</b>', '<b>Frisch <i>', '<b>Frisch </b>' ),
				array( 'x <textarea name="t">a</textarea>', 'x <textarea name="t">b', 'x ' ),
				array( 'x <title>a</title>', 'x <title>b</title><title>c', 'x <title>b</title>' ),
				array( 'Fresh <!-- note --> garden', 'Frisch <!-- Notiz', 'Frisch ' ),
				// WordPress 6.9's tag processor warns on a text that ends with `<!--` and more dashes.
				array( 'Fresh <!-- note --> garden', 'Frisch <!---', 'Frisch ' ),
				array( 'Fresh <!-- note --> garden', 'Frisch <!-- Notiz --> Garten <!-----', 'Frisch <!-- Notiz --> Garten ' ),
				array( 'Read <a href="https://example.com/x">more</a>', 'Lies <a href="https://example.com/x" title="mehr', 'Lies &lt;a href="https://example.com/x" title="mehr' ),
				// What the original leaves open may stay open.
				array( '<b>Fresh', '<b>Frisch', '<b>Frisch' ),
				array( '<svg class="i"><style>.a{fill:red}</style><use href="#i"/></svg> Next', '<svg class="i"><style>.a{fill:red}</style><use href="#i"/></svg> Weiter', '<svg class="i"><style>.a{fill:red}</style><use href="#i"/></svg> Weiter' ),
				array( '<table><tr><td>One</td><td>Two</td></tr></table>', '<table><tr><td>Eins</td><td>Zwei</td></tr></table>', '<table><tr><td>Eins</td><td>Zwei</td></tr></table>' ),
			) as [ $original, $answer, $expected ]
		) {
			$part  = self::part( $original );
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}
	}

	public function test_an_element_is_checked_where_a_browser_puts_it(): void {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		foreach (
			array(
				// Inside `svg` or `math`, `style`, `script` and `noscript` hold markup that breaks out of them.
				array( '<style>/* <img src=x onerror=alert(1)> */</style><svg class="i"></svg> Text', '<svg class="i"><style>/* <img src=x onerror=alert(1)> */</style></svg> Text', ' Text' ),
				array( '<noscript><img src=x onerror=alert(1)></noscript><svg class="i"></svg> Text', '<svg class="i"><noscript><img src=x onerror=alert(1)></noscript></svg> Text', ' Text' ),
				array( '<script>var s = "<img src=x onerror=alert(1)>";</script><math></math> x', '<math><script>var s = "<img src=x onerror=alert(1)>";</script></math> x', ' x' ),
				// The end of a `noscript` inside a value or a `textarea` hides markup from a reader that does not run scripts.
				array( '<noscript><a title="</noscript>">x</a></noscript> Text', '<noscript><a title="</noscript><img src=x onerror=alert(1)>">x</a></noscript> Text', 'x Text' ),
				array( '<noscript><textarea></noscript> Text', '<noscript><textarea></noscript><img src=x onerror=alert(1)></textarea> Text', ' Text' ),
			) as [ $original, $answer, $expected ]
		) {
			$part  = self::part( $original );
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, 'Such an answer is written as its text without markup: ' . $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript

		$this->assertSame( '<select name="s"></select>', SourceMarkup::clean( self::part( '<select name="s"><option value="1">One</option></select>' ), '<select name="s"><svg><style><img src=x onerror=alert(1)></style></svg></select>' ) );
		$this->assertSame( '<svg class="i" viewBox="0 0 24 24"><title>Menü</title><path d="M0 0h24"/></svg> Menü', SourceMarkup::clean( self::part( '<svg class="i" viewBox="0 0 24 24"><title>Menu</title><path d="M0 0h24"/></svg> Menu' ), '<svg class="i" viewBox="0 0 24 24"><title>Menü</title><path d="M0 0h24"/></svg> Menü' ) );
		$this->assertSame( 'x <textarea name="t">b &amp; &lt;b&gt;c&lt;/b&gt;</textarea>', SourceMarkup::clean( self::part( 'x <textarea name="t">a</textarea>' ), 'x <textarea name="t">b &amp; <b>c</b></textarea>' ), 'What a textarea holds is text.' );
		$this->assertSame( 'x <textarea name="t"></textarea>', SourceMarkup::clean( self::part( 'x <textarea name="t">a</textarea>' ), 'x <textarea name="t"></textarea><img src=x onerror=alert(1)></textarea>' ) );
	}

	public function test_a_marker_moves_into_an_attribute_only_where_the_original_has_it(): void {
		$posted = self::theme_text( 'Posted by %s <a href="https://example.com/">here</a>' );
		$read   = self::theme_text( 'Read <a href="%1$s" title="By %2$s">more</a>' );

		// A placeholder for a name a visitor gave would make a link where the original prints it as text.
		$this->assertSame( 'Von <a>hier</a>', SourceMarkup::clean( $posted, 'Von <a href="<1/>">hier</a>' ) );
		$this->assertSame( 'Lies <a title="Von <2/>" href="<1/>">mehr</a>', SourceMarkup::clean( $read, 'Lies <a title="Von <2/>" href="<1/>">mehr</a>' ) );
		$this->assertSame( 'Lies <a>mehr</a>', SourceMarkup::clean( $read, 'Lies <a title="Von <1/>" href="<2/>">mehr</a>' ) );
		$this->assertSame( 'Lies <a href="<1/>">mehr</a>', SourceMarkup::clean( $read, 'Lies <a href="<1/>">mehr</a>' ) );
	}

	public function test_a_very_long_answer_is_refused_and_never_lets_a_handler_through(): void {
		// An original long enough that such an answer is read at all (`test_an_answer_far_longer_than_its_original_is_refused_unread`).
		$part = self::part( str_repeat( 'Fresh from the garden. ', 5500 ) );

		// About 1 MB before the handler: PHP's patterns gave up on such answers before.
		foreach ( array( 'a', ' onclick ', ' style ', '" on' ) as $filler ) {
			$answer = '"' . str_repeat( $filler, intdiv( 1000000, strlen( $filler ) ) ) . ' onmouseover=alert(1)';

			$this->assertLessThanOrEqual( 8 * strlen( $part->text ), strlen( $answer ) );

			$this->assertTrue( SourceMarkup::refuses( $part, SourceMarkup::clean( $part, $answer ) ), wp_json_encode( $filler ) );
			$this->assertSame( array( 'field' ), array_column( SourceMarkup::answers( array( 'field' => array( 'text' => $answer ) ), array( $part ) )['refused'], 'key' ), wp_json_encode( $filler ) );
		}
	}

	public function test_a_long_answer_takes_time_in_proportion_to_its_length(): void {
		// Originals long enough that these answers are read at all.
		$long  = str_repeat( ' Fresh from the garden.', 1500 );
		$plain = self::part( 'Fresh from the garden.' . $long );
		$link  = self::part( 'Read <a href="https://example.com/x" title="Next >">more</a> <strong>now</strong> <!-- note -->' . $long );

		foreach (
			array(
				array( $plain, '<b>' . str_repeat( '&', 200000 ) ),
				array( $plain, '<b>' . str_repeat( '>', 200000 ) ),
				array( $plain, str_repeat( '<a', 100000 ) ),
				array( $plain, str_repeat( '<<b>', 50000 ) ),
				array( self::theme_text( 'From: %1$s <%2$s>' . $long ), str_repeat( '<<1/>', 40000 ) ),
				array( $link, str_repeat( 'Lies <a href="https://example.com/x" title="Next >">mehr</a> <strong>jetzt</strong> <!-- Notiz --> 5 < 10 & ', 2000 ) ),
			) as [ $part, $answer ]
		) {
			$this->assertLessThanOrEqual( 8 * strlen( $part->text ), strlen( $answer ) );

			$start = self::cpu_seconds();
			SourceMarkup::clean( $part, $answer );

			// Well under a second on a laptop; before, a tenth of this length took over a minute.
			$this->assertLessThan( 3.0, self::cpu_seconds() - $start, strlen( $answer ) . ' bytes starting ' . wp_json_encode( substr( $answer, 0, 12 ) ) );
		}
	}

	/**
	 * The processor time this process has used, which does not grow while
	 * other processes keep the machine busy.
	 *
	 * @return float Seconds.
	 */
	private static function cpu_seconds(): float {
		$usage = function_exists( 'getrusage' ) ? getrusage() : false;

		if ( ! is_array( $usage ) ) {
			return microtime( true );
		}

		return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ( $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'] ) / 1000000;
	}

	public function test_an_answer_far_longer_than_its_original_is_refused_unread(): void {
		$short = self::part( 'Read more' );
		$long  = self::part( str_repeat( 'Read more about our garden. ', 147 ) );

		// A short original: 16 KB more than it, at least.
		$this->assertSame( 4116, strlen( $long->text ) );

		foreach (
			array(
				array( $short, 9 + 16384, false ),
				array( $short, 9 + 16385, true ),
				// A longer one: eight times as long.
				array( $long, 8 * 4116, false ),
				array( $long, 8 * 4116 + 1, true ),
			) as [ $part, $length, $refused ]
		) {
			$answer = '<b>' . str_repeat( 'Lies mehr. ', intdiv( $length, 11 ) );
			$answer = str_pad( $answer, $length, 'x' );
			$result = SourceMarkup::answers( array( 'field' => array( 'text' => $answer ) ), array( $part ) );

			$this->assertSame( $length, strlen( $answer ) );
			$this->assertSame( $refused ? array( SourceMarkup::TOO_LONG ) : array(), array_column( $result['refused'], 'code' ), (string) $length );
			$this->assertSame( $refused ? array() : array( 'field' ), array_keys( $result['texts'] ), (string) $length );
		}

		$this->assertSame( 'The translation of this part is far longer than its original, so it was not written.', SourceMarkup::answers( array( 'field' => array( 'text' => str_repeat( 'x', 20000 ) ) ), array( $short ) )['refused'][0]['message'] );
		$this->assertSame( htmlspecialchars( '<b>' . str_repeat( 'x', 20000 ) ), SourceMarkup::clean( $short, '<b>' . str_repeat( 'x', 20000 ) ), 'Without the check, every sign is text.' );

		// A translation into a script of three bytes a character, longer in words too, is far from the limit.
		$tamil = str_repeat( 'எங்கள் தோட்டத்தைப் பற்றி மேலும் படிக்கவும். ', 147 );
		$this->assertGreaterThan( 3 * strlen( $long->text ), strlen( $tamil ) );
		$this->assertSame( $tamil, SourceMarkup::answers( array( 'field' => array( 'text' => $tamil ) ), array( $long ) )['texts']['field'] );

		// Refused before it is read, however long.
		$start = self::cpu_seconds();
		$this->assertSame( array( SourceMarkup::TOO_LONG ), array_column( SourceMarkup::answers( array( 'field' => array( 'text' => str_repeat( '<p>x', 1500000 ) ) ), array( $short ) )['refused'], 'code' ) );
		$this->assertLessThan( 0.5, self::cpu_seconds() - $start );
	}

	public function test_an_open_select_keeps_no_svg_math_or_element_without_markup(): void {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		$script = '<label>Currency <select name="cur"><option>EUR</option><option>USD</option></select></label> <svg class="icon" aria-hidden="true"><use href="#globe"></use></svg> <script>document.getElementById("n").innerHTML = "<img src=/flag.png onerror=alert(document.domain)> Prices in EUR";</script>';
		$pixel  = 'Pick <select name="s"><option value="1">One</option></select> <math><mi>x</mi></math> <noscript><img src="https://example.com/pixel.gif" onerror="alert(document.domain)"></noscript>';
		$style  = '<select name="s"><option value="1">One</option></select> <svg class="i" viewBox="0 0 1 1"><use href="#a"></use></svg> <style>/* <img src=x onerror=alert(document.domain)> */ .a{color:red}</style>';
		$older  = '<select name="s"><option value="1">One</option></select> <style>/* </select><img src=x onerror=alert(document.domain)> */</style> <noscript><input autofocus onfocus="alert(document.domain)"></noscript>';

		foreach (
			array(
				// Browsers with the newer `select` build `svg` and `math` in it, where these hold markup; WordPress 6.9 drops them.
				array( $script, '<label>Währung <select name="cur"><svg class="icon" aria-hidden="true"><script>document.getElementById("n").innerHTML = "<img src=/flag.png onerror=alert(document.domain)> Prices in EUR";</script></svg></select></label>', '<label>Währung <select name="cur"></select></label>' ),
				array( $pixel, 'Wähle <select name="s"><math><noscript><img src="https://example.com/pixel.gif" onerror="alert(document.domain)"></noscript></math></select>', 'Wähle <select name="s"></select>' ),
				array( $style, '<select name="s"><svg class="i" viewBox="0 0 1 1"><style>/* <img src=x onerror=alert(document.domain)> */ .a{color:red}</style></svg></select>', '<select name="s"></select>' ),
				array( $style, '<select name="s"><option value="1">Eins<svg class="i" viewBox="0 0 1 1"><style>/* <img src=x onerror=alert(document.domain)> */ .a{color:red}</style></svg></option></select>', '<select name="s"><option value="1">Eins</option></select>' ),
				// Browsers with the older `select` build no `style` or `noscript` in it and read their content as markup.
				array( $older, '<select name="s"><style>/* </select><img src=x onerror=alert(document.domain)> */</style></select>', '<select name="s"></select>' ),
				array( $older, '<select name="s"><option value="1">Eins</option><noscript><input autofocus onfocus="alert(document.domain)"></noscript></select>', '<select name="s"><option value="1">Eins</option></select>' ),
				// After the `select`, all as the original has it.
				array( $script, '<label>Währung <select name="cur"><option>EUR</option><option>USD</option></select></label> <svg class="icon" aria-hidden="true"><use href="#globe"></use></svg> <script>document.getElementById("n").innerHTML = "<img src=/flag.png onerror=alert(document.domain)> Prices in EUR";</script>', '<label>Währung <select name="cur"><option>EUR</option><option>USD</option></select></label> <svg class="icon" aria-hidden="true"><use href="#globe"></use></svg> <script>document.getElementById("n").innerHTML = "<img src=/flag.png onerror=alert(document.domain)> Prices in EUR";</script>' ),
				array( $older, '<select name="s"><option value="1">Eins</option></select> <style>/* </select><img src=x onerror=alert(document.domain)> */</style>', '<select name="s"><option value="1">Eins</option></select> <style>/* </select><img src=x onerror=alert(document.domain)> */</style>' ),
			) as [ $original, $answer, $expected ]
		) {
			$part  = self::part( $original );
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}

		// The final check counts a `select` as open until its end tag closes it after all opened inside it, on its own.
		$passes   = new \ReflectionMethod( SourceMarkup::class, 'passes' );
		$original = OriginalMarkup::of( $style, array( "\u{E000}", "\u{E001}" ) );

		$this->assertTrue( $passes->invoke( null, '<select name="s"><option value="1">Eins</option></select> <svg class="i" viewBox="0 0 1 1"><use href="#a"></use></svg>', $original ) );
		$this->assertFalse( $passes->invoke( null, '<select name="s"><svg class="i" viewBox="0 0 1 1"><use href="#a"></use></svg></select>', $original ) );
		$this->assertFalse( $passes->invoke( null, '<select name="s"><option value="1">Eins</select> <svg class="i" viewBox="0 0 1 1"><use href="#a"></use></svg>', $original ) );
		$this->assertFalse( $passes->invoke( null, '<select name="s"><style>/* <img src=x onerror=alert(document.domain)> */ .a{color:red}</style></select>', $original ) );
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	public function test_a_tag_written_anew_has_the_quotation_marks_of_the_original(): void {
		foreach (
			array(
				array( "<a href='https://example.com/a' title='Start'>Start</a> or <a href='https://example.com/b'>Shop</a>", "<a href='https://example.com/a' title='Anfang'>Anfang</a> oder <a href='https://example.com/b'>Laden</a>" ),
				array( "<abbr title='Frequently asked questions'>FAQ</abbr> and <a href='https://example.com/help'>help</a>", "<abbr title='Häufige Fragen'>FAQ</abbr> und <a href='https://example.com/help'>Hilfe</a>" ),
				array( "<img alt='A dog' src='https://example.com/a.png'>", "<img alt='Ein Hund' src='https://example.com/a.png'>" ),
				array( "<a href='%1\$s' title='Edit'>Edit</a> | <a href='%2\$s'>View</a>", "<a href='<1/>' title='Bearbeiten'>Bearbeiten</a> | <a href='<2/>'>Ansehen</a>" ),
				array( "It's <a href='https://example.com/a' title='Start'>here</a> and <a href='https://example.com/b'>there</a>", "Es ist <a href='https://example.com/a' title='Anfang'>hier</a> und <a href='https://example.com/b'>dort</a>" ),
				array( '<a title=Home href=/x>Home</a>', '<a title=Start href=/x>Start</a>' ),
				array( '<a href="https://example.com/a" title="Start">Start</a>', '<a href="https://example.com/a" title="Anfang">Anfang</a>' ),
			) as [ $original, $answer ]
		) {
			$part   = str_contains( $original, '%1$s' ) ? self::theme_text( $original ) : self::part( $original );
			$result = SourceMarkup::answers( array( $part->key => array( 'text' => $answer ) ), array( $part ) );

			$this->assertSame( array(), $result['refused'], $answer );
			$this->assertSame( $answer, $result['texts'][ $part->key ] ?? null, $answer );
			$this->assert_only_the_rules_markup( $part, $answer, $answer );
		}

		$unquoted = self::part( '<a title=Home href=/x>Home</a>' );
		$single   = self::part( "<abbr title='Frequently asked questions'>FAQ</abbr>" );

		// Without quotation marks, every sign that could end the value is an entity, and an empty value is the attribute alone.
		$this->assertSame( '<a title=Zur&#32;Startseite&#32;&#61;&#32;&#96;&lt;&gt;&quot;&#039; href=/x>Start</a>', SourceMarkup::clean( $unquoted, '<a title="Zur Startseite = `<>&quot;\'" href=/x>Start</a>' ) );
		$this->assertSame( '<a title href=/x>Start</a>', SourceMarkup::clean( $unquoted, '<a title="" href=/x>Start</a>' ) );
		$this->assertSame( '<a title=Start href=alert(1)>Start</a>', SourceMarkup::clean( $unquoted, '<a title=Start href=javascript:alert(1)>Start</a>' ) );
		$this->assertSame( "<abbr title='Häufig gestellte &#039;Fragen&#039;'>FAQ</abbr>", SourceMarkup::clean( $single, '<abbr title="Häufig gestellte \'Fragen\'">FAQ</abbr>' ) );

		foreach ( array( '<a title=Zur&#32;Startseite&#32;&#61;&#32;&#96;&lt;&gt;&quot;&#039; href=/x>Start</a>', "<abbr title='Häufig gestellte &#039;Fragen&#039;'>FAQ</abbr>" ) as $written ) {
			$this->assertFalse( SourceMarkup::refuses( str_starts_with( $written, '<a' ) ? $unquoted : $single, $written ), $written );
		}

		$reader = new \WP_HTML_Tag_Processor( SourceMarkup::clean( $unquoted, '<a title="Zur Startseite = `<>&quot;\'" href=/x>Start</a>' ) );
		$reader->next_tag();
		$this->assertSame( 'Zur Startseite = `<>"\'', $reader->get_attribute( 'title' ) );

		// A quotation mark of the answer's own text that ends an attribute stays refused.
		$this->assertTrue( SourceMarkup::refuses( $unquoted, 'Start" href="javascript:alert(1)' ) );
		$this->assertSame( array( 'field' ), array_column( SourceMarkup::answers( array( 'field' => array( 'text' => 'Anfang" onmouseover="alert(1)' ) ), array( $single ) )['refused'], 'key' ) );
	}

	public function test_an_answer_the_check_refuses_keeps_its_text_without_markup(): void {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		$part = self::part( '<style>/* <img src=x onerror=alert(1)> */</style><svg class="i"></svg> Text <b>bold</b> <!-- note -->' );

		$this->assertSame( 'Text fett AT&amp;T 5 &lt; 10 &amp; mehr &lt;3 Feld', SourceMarkup::clean( $part, '<svg class="i"><style>/* <img src=x onerror=alert(1)> */</style></svg>Text <b>fett</b> <!-- Notiz -->AT&amp;T 5 &lt; 10 & mehr <3 <textarea>Feld</textarea><script>alert(1)</script><title>T</title><noscript>N</noscript>' ) );
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	public function test_an_unreadable_original_keeps_its_markup_where_only_the_text_changes(): void {
		foreach (
			array(
				array( '<p>Text <strong>bold <em>both</strong> italic</em></p>', '<p>Text <strong>fett <em>beides</strong> kursiv</em></p>' ),
				array( '<em><strong>x</em> y</strong>', '<em><strong>ein</em> zwei</strong>' ),
				array( '<b><p>Bold paragraph</b></p>', '<b><p>Fetter Absatz</b></p>' ),
				array( '<p><b>x</p>y</b>', '<p><b>eins</p>zwei</b>' ),
				array( '<table><b>x</b><tr><td>y</td></tr></table>', '<table><b>eins</b><tr><td>zwei</td></tr></table>' ),
				array( '<p>See <a href="https://example.com/x" onclick="track()">the <em>shop</a> now</em></p>', '<p>Siehe <a href="https://example.com/x" onclick="track()">den <em>Laden</a> jetzt</em></p>' ),
				array( '<p>Theme: <em><strong>%1$s</em> by %2$s</strong></p>', '<p>Thema: <em><strong><1/></em> von <2/></strong></p>' ),
				array( '<em><strong>"Quoted"</em> text</strong>', '<em><strong>„Zitat“ = 1 > 0</em> Text</strong>' ),
				// Character references, as DeepL writes them: they start no tag, and each piece of text stays "more".
				array( '<p>Note: <strong>bold <em>both</strong> italic</em></p>', '<p>Remarque&nbsp;: <strong>gras <em>les deux</strong> italique</em></p>' ),
				array( '<p>Tom and Jerry <strong>bold <em>both</strong> italic</em></p>', '<p>Tom &amp; Jerry <strong>fett <em>beides</strong> kursiv</em></p>' ),
				array( '<p>Tom and Jerry <strong>bold <em>both</strong> italic</em></p>', '<p>Tom & Jerry <strong>fett <em>beides</strong> kursiv</em></p>' ),
				array( '<p>Use <code>a < b</code> <strong>bold <em>both</strong> italic</em></p>', '<p>Nutze <code>a &lt; b</code> <strong>fett <em>beides</strong> kursiv</em></p>' ),
				array( '<p>Text <strong>bold <em>both</strong> italic</em></p>', '<p>Text <strong>fett <em>&#8222;beides&#8220;</strong> &#x2014; kursiv</em></p>' ),
				array( '<em><strong>Hello</strong> <b>big</em> world</b>', '<em><strong>こんにちは</strong> <b>大きな</em>世界</b>' ),
			) as [ $original, $answer ]
		) {
			$part  = str_contains( $original, '%1$s' ) ? self::theme_text( $original ) : self::part( $original );
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertNull( SourceMarkup::crumbs( self::markers_as_text( $part->text ) ), 'WordPress cannot read it: ' . $original );
			$this->assertSame( $answer, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}

		$part = self::part( '<p>Text <strong>bold <em>both</strong> italic</em></p>' );

		foreach (
			array(
				// A sign that can start a tag.
				'<p>Text <strong>fett <em>beides</strong> 5 < 10</em></p>'                => 'Text fett beides 5 &lt; 10',
				// A reference that stands for a space, which a browser reads as a space and the bytes do not show.
				'<p>Text <strong>&#32;<em>beides</strong> kursiv</em></p>'                => 'Text  beides kursiv',
				'<p>Text <strong>fett&#x20;<em>beides</strong> kursiv</em></p>'           => 'Text fett beides kursiv',
				// Markup that is not the original's, or not in its order.
				'<p>Text <strong>fett <em>beides</strong> kursiv</em> <img src=x onerror=alert(1)></p>' => 'Text fett beides kursiv ',
				'<p>Text <strong class="x">fett <em>beides</strong> kursiv</em></p>'      => 'Text fett beides kursiv',
				'<p>Text <em>beides <strong>fett</strong> kursiv</em></p>'                => 'Text beides fett kursiv',
				'<p>Text <strong>fett <em>beides</strong> kursiv</em></p><!-- x -->'      => 'Text fett beides kursiv',
				// Empty text where the original has some, or only spaces where it has more: a browser builds otherwise.
				'<p>Text <strong><em>beides</strong> kursiv</em></p>'                     => 'Text beides kursiv',
				'<p>Text <strong> <em>beides</strong> kursiv</em></p>'                    => 'Text  beides kursiv',
			) as $answer => $expected
		) {
			$clean = SourceMarkup::clean( $part, $answer );

			$this->assertSame( $expected, $clean, $answer );
			$this->assert_only_the_rules_markup( $part, $clean, $answer );
		}

		// What WordPress's tag processor reads otherwise than a browser keeps no markup.
		foreach (
			array(
				'<em><strong>x</em> y</strong><svg class="i"></svg>'                       => '<em><strong>ein</em> zwei</strong><svg class="i"></svg>',
				'<em><strong>x</em> y</strong><select name="s"><option>1</option></select>' => '<em><strong>ein</em> zwei</strong><select name="s"><option>1</option></select>',
				'<em><strong>x</em> y</strong><noscript>z</noscript>'                     => '<em><strong>ein</em> zwei</strong><noscript>z</noscript>',
				'<em><strong>x</em> y</strong><pre>z</pre>'                               => '<em><strong>ein</em> zwei</strong><pre>drei</pre>',
			) as $original => $answer
		) {
			$this->assertDoesNotMatchRegularExpression( '#<[a-z/!?]#i', SourceMarkup::clean( self::part( $original ), $answer ), $answer );
		}
	}

	public function test_an_unreadable_original_keeps_empty_text_and_spaces_apart(): void {
		// After <p><b>x</p>, spaces build a new b that the div goes into; without them the div comes first.
		$part = self::part( '<p><b>x</p> <div>y</div><em><strong>m</em> n</strong>' );

		$this->assertSame( '<p><b>eins</p> <div>zwei</div><em><strong>m</em> n</strong>', SourceMarkup::clean( $part, '<p><b>eins</p> <div>zwei</div><em><strong>m</em> n</strong>' ) );
		$this->assertSame( 'einszweim n', SourceMarkup::clean( $part, '<p><b>eins</p><div>zwei</div><em><strong>m</em> n</strong>' ) );
		$this->assertSame( 'eins zweim n', SourceMarkup::clean( self::part( '<p><b>x</p><div>y</div><em><strong>m</em> n</strong>' ), '<p><b>eins</p> <div>zwei</div><em><strong>m</em> n</strong>' ) );
	}

	public function test_frameset_frame_html_and_body_tags_never_stay(): void {
		$misnested = '<em><strong>m</em> n</strong>';
		$onload    = '<frameset onload="alert(document.domain)"></frameset>';

		// A frameset with nothing before it replaces the page where the text starts a document; the original's own goes too.
		$readable = self::part( '<p>Hello</p>' . $onload );
		$this->assertSame( '<p></p>', SourceMarkup::clean( $readable, '<p></p>' . $onload ) );
		$this->assertSame( '<p>Hallo</p>', SourceMarkup::clean( $readable, $onload . '<p>Hallo</p>' ) );
		$this->assertSame( "<p>\u{FFFD}</p>", SourceMarkup::clean( $readable, "<p>\u{FFFD}</p>" . $onload ) );
		$this->assertSame( '<p>Hallo</p>', SourceMarkup::clean( $readable, '<p>Hallo</p>' . $onload ), 'Also with text before it.' );
		$this->assertSame( 'Hallo', SourceMarkup::clean( self::part( 'Hello<frameset><frame src="https://example.com/f"></frameset>' ), 'Hallo<frameset><frame src="https://example.com/f"></frameset>' ) );

		// Chromium counts U+FFFD as a space when it decides whether a frameset replaces the page: an unreadable original's frameset is not kept as written either.
		foreach (
			array(
				array( '<p>Hello</p>' . $onload . $misnested, "<p>\u{FFFD}</p>" . $onload . $misnested, "\u{FFFD}m n" ),
				array( '<p>Hello</p>' . $onload . $misnested, "<p>\xFF\xFE</p>" . $onload . $misnested, "\u{FFFD}\u{FFFD}m n" ),
				array( '<p>&#0;</p>' . $onload . $misnested, '<p>&#0;</p>' . $onload . $misnested, "\u{FFFD}m n" ),
				array( '<p>&#xD800;</p>' . $onload . $misnested, '<p>Hallo</p>' . $onload . $misnested, 'Hallom n' ),
				array( 'Hello<frameset onpageshow="alert(1)"></frameset>' . $misnested, "\u{FFFD}<frameset onpageshow=\"alert(1)\"></frameset>" . $misnested, "\u{FFFD}m n" ),
				array( 'Hello<frameset><frame src="https://example.com/f"></frameset>' . $misnested, 'Hallo<frameset><frame src="https://example.com/f"></frameset>' . $misnested, 'Hallom n' ),
			) as [ $original, $answer, $expected ]
		) {
			$this->assertSame( $expected, SourceMarkup::clean( self::part( $original ), $answer ), $answer );
		}

		// In a page, a body or html tag adds its attributes to the page's own elements: one the original keeps in a template, where it does nothing, does not come alive.
		$this->assertSame( '<template></template>Hallo', SourceMarkup::clean( self::part( '<template><body onload="alert(document.domain)"></template>Hi' ), '<body onload="alert(document.domain)"><template></template>Hallo' ) );
		$this->assertSame( '<template></template>Hallo', SourceMarkup::clean( self::part( '<template><html onclick="alert(document.domain)"></template>Hi' ), '<html onclick="alert(document.domain)"><template></template>Hallo' ) );
		$this->assertSame( '<p>Hallo</p>', SourceMarkup::clean( self::part( '<body class="x"><p>Hi</p>' ), '<body class="x"><p>Hallo</p>' ) );
	}

	public function test_a_tag_a_page_never_runs_is_no_markup_of_the_original(): void {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		foreach (
			array(
				// A template's content is never run; moved out of it, it would be.
				array( '<template><img src="x" onerror="alert(document.domain)"></template>Hi', '<img src="x" onerror="alert(document.domain)"><template></template>Hallo', '<template></template>Hallo' ),
				array( '<template><script>alert(document.domain)</script></template>Hi', '<script>alert(document.domain)</script><template></template>Hallo', '<template></template>Hallo' ),
				array( '<div><template><style>*{color:red}</style></template>Hi</div>', '<div><style>*{color:red}</style><template></template>Hallo</div>', '<div><template></template>Hallo</div>' ),
				array( '<p>Hi</p><template><img src="https://tracker.example/p.gif"></template>', '<p>Hallo <img src="https://tracker.example/q.gif"></p><template></template>', '<p>Hallo </p><template></template>' ),
				array( '<template><b>x</b></template>Hi', '<template><b>x</b></template>Hallo', '<template>x</template>Hallo' ),
				// A select ignores such tags in WordPress and in browsers that read it the older way.
				array( '<select><option>a</option><img src="x" onerror="alert(document.domain)"></select>Hi', '<img src="x" onerror="alert(document.domain)"><select><option>a</option></select>Hallo', '<select><option>a</option></select>Hallo' ),
				array( '<select><option>a</option><div onclick="alert(1)">d</div></select>Hi', '<div onclick="alert(1)">d</div><select><option>a</option></select>Hallo', 'd<select><option>a</option></select>Hallo' ),
				// What the original runs stays.
				array( '<template><b>x</b></template><img src="x" onerror="track()">', '<img src="x" onerror="track()"><template></template>', '<img src="x" onerror="track()"><template></template>' ),
			) as [ $original, $answer, $expected ]
		) {
			$this->assertSame( $expected, SourceMarkup::clean( self::part( $original ), $answer ), $answer );
		}
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript

		$read = SourceMarkup::rendered( '<template><img src=x></template><select><img src=y><option>o</option></select><frameset></frameset><b>z</b>' );
		$this->assertSame( array( 0, 32, 51, 99 ), array_keys( $read['starts'] ), 'The template, the select, the option and the b; not the images or the frameset.' );

		// WordPress 7.1 reads a `select` the newer way and builds the `div` too.
		$read = SourceMarkup::rendered( '<select><div><option>o</option><hr><script>go()</script></div></select>' );
		$this->assertSame( array( 0, 13, 31, 35 ), array_keys( $read['starts'] ), 'The select, the option, the hr and the script, which every browser builds in a select; not the div.' );
	}

	public function test_any_answer_built_from_hostile_pieces_keeps_only_the_originals_markup(): void {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Texts under test, never printed.
		$pieces    = array( '<', '>', '&', '&#58', '&#x3A', '&lt;', '<b>', '</p>', '<x>', '<<b>', '<</p>', '<!--', '-->', '<!x', '<?', '</1 ', 'img src=x onerror=alert(1)', 'javascript:', 'a href=javascript:alert(1)', '<a href="javascript&#58alert(1)">', '<a href="https://example.com/x" style="position&#58fixed">', '<a title="x>y">', '<svg onload=alert(1)>', '<textarea>', '<script>', '</script>', '<strong>', '<strong >', '</strong>', '<a href="https://example.com/x">', '</a>', '<1/>', '<2/>', '"', "'", ' ', '=', '/', 'Frisch', 'aus', 'style=position:fixed', '<a title="Next >"', '<a title="Next >" href="https://example.com/next">', '" onmouseover="alert(1)"', '<img src="https://example.com/a.png" alt="1 > 0">', '<script src="https://old-tracker.example/t.js"></script>', '<a href="#" onclick="track()">', '<textarea readonly>', '</textarea>', '<noscript>', '</noscript>', '<img src="https://example.com/pixel.gif" width="1">', '<svg class="i">', '</svg>', '<style>', '</style>', '<math>', '<select name="s">', '<plaintext>', '<template>', '<table>', '<td>', '<title>', '<<2/>', '&#13;javascript:', '<!-- x -->', '<use href="#i"/>' );
		$originals = array(
			self::part( 'Fresh from the garden' ),
			self::theme_text( 'Read <a href="%s">more</a>' ),
			self::part( 'Read <a href="https://example.com/x" style="color:red">more</a>' ),
			self::part( 'Fresh <strong>herbs</strong>' ),
			self::part( '<a title="Next >" href="https://example.com/next">Next</a>' ),
			self::part( '<img src="https://example.com/a.png" alt="1 > 0"> Chart' ),
			self::part( 'Shop <!-- <script src="https://old-tracker.example/t.js"></script> <a href="#" onclick="track()">x</a> --> now' ),
			self::part( 'Embed: <textarea readonly><script src="https://widget.example/w.js"></script></textarea>' ),
			self::part( '<noscript><img src="https://example.com/pixel.gif" width="1"></noscript> Text' ),
			self::part( '<svg class="i"><style>.a{fill:red}</style><use href="#i"/></svg> Next' ),
			self::theme_text( 'From: %1$s <%2$s>' ),
			self::part( '<select name="s"><option value="1">One</option></select> <svg class="i" viewBox="0 0 1 1"><use href="#a"></use></svg> <style>/* <img src=x onerror=alert(1)> */</style>' ),
			self::part( "<a href='https://example.com/a' title='Start'>Start</a> or <a href=https://example.com/b title=Shop>Shop</a>" ),
			self::part( '<p>Text <strong>bold <em>both</strong> italic</em></p>' ),
		);
		$pieces    = array_merge( $pieces, array( '<select name="s">', '</select>', '<option value="1">', '</option>', '<svg class="i" viewBox="0 0 1 1">', '<style>/* <img src=x onerror=alert(1)> */</style>', "<a href='https://example.com/a' title='Start'>", '<a href=https://example.com/b title=Shop>', '<a title="Anfang" href=https://example.com/b>', '<p>', '</p>', '<strong>', '</strong>', '<em>', '</em>', "\n", 'Text' ) );
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript

		// A fixed seed, so every run checks the same answers.
		mt_srand( 20261221 );

		try {
			foreach ( $originals as $part ) {
				for ( $count = 0; $count < 100; $count++ ) {
					$answer = '';

					for ( $piece = mt_rand( 1, 9 ); $piece > 0; $piece-- ) {
						$answer .= $pieces[ mt_rand( 0, count( $pieces ) - 1 ) ];
					}

					$this->assert_only_the_rules_markup( $part, SourceMarkup::clean( $part, $answer ), $answer );
				}
			}

			// An original WordPress cannot read: its tags in order, now and then one left out, with text between them, mostly where the original has some.
			$part    = self::part( '<p>Text <strong>bold <em>both</strong> italic</em></p>' );
			$texts   = array( 'Text', 'a b', '"', "'", '=', '>', '-->', ']]>', '/', "x\ny" );
			$hostile = array( '<', '&', '&amp;', '<b>', ' ', "\n", '', '<1/>', '<!--', '&lt;' );
			$kept    = 0;

			for ( $count = 0; $count < 300; $count++ ) {
				$answer = '';

				foreach ( array(
					'<p>'       => false,
					'<strong>'  => true,
					'<em>'      => true,
					'</strong>' => true,
					'</em>'     => true,
					'</p>'      => false,
					''          => false,
				) as $tag => $text ) {
					if ( $text ? mt_rand( 0, 99 ) < 85 : mt_rand( 0, 99 ) < 15 ) {
						$answer .= $text ? $texts[ mt_rand( 0, count( $texts ) - 1 ) ] : $hostile[ mt_rand( 0, count( $hostile ) - 1 ) ];
					} elseif ( $text ) {
						$answer .= $hostile[ mt_rand( 0, count( $hostile ) - 1 ) ];
					}

					$answer .= 0 === mt_rand( 0, 29 ) ? '' : $tag;
				}

				$clean = SourceMarkup::clean( $part, $answer );
				$kept += $clean === $answer ? 1 : 0;

				$this->assert_only_the_rules_markup( $part, $clean, $answer );
			}

			// Both ways are taken often.
			$this->assertGreaterThan( 30, $kept );
			$this->assertLessThan( 270, $kept );
		} finally {
			mt_srand();
		}
	}

	public function test_refused_parts_are_left_out_of_the_texts_with_their_reason(): void {
		$parts = array(
			new Segment( 'tagline', Segment::KIND_FIELD, 'tagline', 'Fresh herbs', SegmentHash::of( 'Fresh herbs' ), 0, 11, Destination::Plain ),
			new Segment( 'link', Segment::KIND_FIELD, 'link', 'Our shop', SegmentHash::of( 'Our shop' ), 0, 8, Destination::Plain ),
		);

		$answers = SourceMarkup::answers(
			array(
				'tagline' => array( 'text' => 'Frische Kräuter<img src=x onerror=alert(1)>' ),
				'link'    => array( 'text' => 'javascript:alert(1)' ),
				'other'   => array( 'text' => 'Kept as it is' ),
			),
			$parts
		);

		$this->assertSame(
			array(
				'tagline' => 'Frische Kräuter',
				'other'   => 'Kept as it is',
			),
			$answers['texts']
		);
		$this->assertCount( 1, $answers['refused'] );
		$this->assertSame( 'link', $answers['refused'][0]['key'] );
		$this->assertSame( $parts[1]->hash, $answers['refused'][0]['hash'] );
		$this->assertSame( SourceMarkup::REFUSED, $answers['refused'][0]['code'] );
	}
}
