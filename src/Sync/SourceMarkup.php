<?php
/**
 * What a translation source's answer may bring into a part that is written
 * as it comes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use UnexpectedValueException;
use WP_HTML_Decoder;
use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

/**
 * The one rule for a run source's text for a part that is written as it
 * comes: a plain part (custom fields, SEO fields, slugs, theme and plugin
 * texts, image texts) or a block setting, which a theme or a block may
 * print without escaping. Every other part (page content, titles,
 * excerpts, term names and descriptions, captions) is escaped where it
 * lands (`Escaper`), so a source cannot add elements there anyway.
 *
 * A source's answer keeps only the markup the original's part renders
 * (`OriginalMarkup`). Both are read as a browser's tokenizer reads them,
 * with WordPress's HTML API (`MarkupReader`), and the text is written anew
 * from what was read. A tag of the original counts only where WordPress's
 * HTML processor builds an element from it outside a `template`, and in a
 * `select` only where browsers that read it the older way build one too:
 * not one a browser ignores, such as an `img` in a `select` or a `body` in
 * the content, and not one in a `template`, whose content a page never
 * runs, so an answer cannot bring such a tag to life by moving it.
 *
 * - Markers such as `<1/>` (template variables, printf placeholders,
 *   inline markup) are no tags: they stand as tokens of two private-use
 *   characters that neither the answer nor the original has, named after
 *   the marker, and come back at the end. The answer's own characters all
 *   stay.
 * - Text comes back as written: "5 < 10", "AT&T" and entities stay. Only
 *   where a tag between two pieces of text is removed, a `<` before it is
 *   written as `&lt;` when what now follows could start a tag (a letter,
 *   `/`, `!`, `?` or a marker), and a `&` as `&amp;` when what follows
 *   could make it an entity. A `<` at the very end is written as `&lt;`,
 *   because what a theme prints next could start a tag with it.
 * - A `<` right before a marker could start a tag all the same, because
 *   the marker stands for something the text does not show (a name, an
 *   address) that may begin with a letter. It stays only where the
 *   original has the same `<`, marker and text up to the next `>` (as in
 *   `%1$s <%2$s>`); else it is written as `&lt;`.
 * - A start tag the same as one of the original's (the element and every
 *   attribute with its value, as a browser reads them) is written as the
 *   original has it. That is the only way an element or attribute
 *   WordPress does not allow in posts by itself gets in (`iframe`, `svg`,
 *   an attribute a post may not carry, and every `on…`, `data-…` and
 *   `style` attribute), so the answer cannot point an original's
 *   `<iframe>` elsewhere, fill its `onclick` or lay a fixed overlay over
 *   the page with its `style` (WordPress allows `position` in posts).
 *   A marker stands in an attribute value only where the original has
 *   it in the same attribute of the same element, so a marker for a name
 *   a visitor gave cannot become a `javascript:` link.
 * - Any other start tag of an element the original renders and WordPress
 *   allows in posts is written anew from its attribute values as a browser
 *   reads them, and goes through `wp_kses()` with the original's own
 *   elements and attributes. So its checks of addresses and styles see
 *   `javascript&#58` as `javascript:`. Its values stand between the
 *   quotation marks the original has (`"`, else `'`, else none), so the
 *   rule for quotation marks below reads it as it reads the original.
 *   Every other start tag is removed, and the part does not fail.
 * - An end tag stays only where it closes an element written before it in
 *   the text, or where the original has the same end tag that closes
 *   nothing. Elements left open are closed at the end, unless the original
 *   leaves the same ones open.
 * - Elements whose content is no markup (`script`, `style`, `iframe`,
 *   `noscript`, `xmp` and the like) never carry the source's text: one is
 *   kept only whole and the same as one of the original's, and removed
 *   whole otherwise, also when it is not closed. `plaintext` and all that
 *   follows it go. The text of a `textarea` or `title` is written as text.
 * - `frameset`, `frame`, `html` and `body` tags never stay, not even the
 *   original's own (`NEVER_KEPT`). The check below reads a text as the
 *   content of a page, where browsers ignore them, but where the text
 *   starts a document (a saved file, a frame's `srcdoc`) a `frameset` with
 *   nothing before it replaces the page, and in a page a `body` or `html`
 *   tag adds its attributes to the page's own elements.
 * - While a `select` is open, `svg`, `math` and every element whose content
 *   is no markup or is text go. Browsers read a `select` in two ways:
 *   newer ones build `svg` and `math` in it, where a `style` holds markup;
 *   older ones do not build a `style` or `noscript` there and read its
 *   content as markup. WordPress 6.9's HTML processor reads a `select` the
 *   older way and WordPress 7.1's the newer way, so the check below sees
 *   only one of the two. Honest content of a `select` is `option`,
 *   `optgroup` and text.
 * - Comments, and what browsers read as one, are removed when the original
 *   has none, and written as `<!--…-->` with their text made harmless
 *   otherwise. An unfinished tag or comment at the end is written as text,
 *   or removed when it is a comment or an element without markup.
 * - Last, the text as it would be written is checked on its own, read
 *   again from scratch: every start tag must be one of the original's or
 *   one `wp_kses()` with the original's elements leaves as it is, every
 *   end tag one of an element the original renders, every element without
 *   markup one of the original's, a comment only where the original has
 *   one, nothing unfinished, and WordPress's HTML processor must stand
 *   where it stands after the original (nothing left open that the
 *   original does not leave open). When that fails, the answer's text is
 *   written without any markup: tags, comments and the content of elements
 *   a visitor does not read go, and its `<`, `>` and `&` are entities
 *   (`text_only()`). So a fault in the steps above can cost a text its
 *   look, never let markup through.
 * - An original WordPress's HTML processor cannot read (misnested tags
 *   such as `<b><p>x</b></p>`) has no place to compare with, so the check
 *   above always fails for it. Its answer keeps its markup only when it is
 *   the original's byte for byte, in the same order, with other text only,
 *   which can start no tag and is empty, only spaces, or more wherever the
 *   original's is (`same_markup()`): a browser then builds the same
 *   elements from both.
 *
 * A text can be harmful without markup too, where a theme prints it into
 * an attribute or uses it as a link (`refuses()`): there is nothing to
 * remove, so its part fails with `REFUSED` and keeps its old text.
 *
 * - An answer that starts with an executable scheme, read as a browser
 *   reads a link (character references decoded as in an attribute value,
 *   then spaces and control characters dropped at the start, tabs and line
 *   breaks dropped everywhere), is refused unless the original starts with
 *   the same scheme. The schemes are `javascript:`, `vbscript:`, and
 *   `data:` with a media type a browser runs as a page or a script
 *   (`EXECUTABLE_DATA`). Any other word before a colon is text, as in
 *   "Rauchstopp: So gelingt es", and so is `Data: 2023/2024`. A title such
 *   as "JavaScript: Eine Einführung" is refused, because browsers run
 *   `javascript:` followed by a space; such a part is translated by hand.
 * - An answer that would end an attribute and add one that can do harm
 *   (`HARMFUL_ATTRIBUTES`) is refused unless the original has the same
 *   quotation mark: a `"` or `'` followed, at an attribute's start, by an
 *   event handler (`on…`), `style`, an attribute WordPress reads as an
 *   address, or `srcset`, `srcdoc`, `xlink:href`, `ping` or `http-equiv`,
 *   and then `=`. So `Die Formel "E=mc2"` is text.
 * - When a pattern fails on an answer (PHP's PCRE gives up on very long
 *   texts), the part is refused.
 * - An answer far longer than its original, more than eight times as long
 *   and more than 16 KB longer (`MAX_GROWTH`), is refused before it is
 *   read, with `TOO_LONG` and the reason `ANSWER_SIZE`, because checking
 *   costs time in proportion to its length.
 *
 * It applies whoever the run is for, with `unfiltered_html` or without,
 * because the text comes from the source, not from that person. The
 * runner applies it to every text it writes from a source (`answers()`),
 * the texts it reuses from an earlier run included. By hand and the coding
 * agent write through the parts endpoints as a signed-in person, with that
 * person's rules.
 */
final class SourceMarkup {

	/**
	 * The code of a part whose text is refused (`refuses()`).
	 */
	public const REFUSED = 'sitechorus_unsafe_text';

	/**
	 * The code of a part whose text is refused unread because it is far
	 * longer than its original (`too_long()`).
	 */
	public const TOO_LONG = 'sitechorus_text_too_long';

	/**
	 * The `reason` in the details of such a part, which tells it from a text
	 * longer than its part allows: a retry asks the source again, while a
	 * text over a part's limit has to be shortened.
	 */
	public const ANSWER_SIZE = 'answer_size';

	/**
	 * How many times as long as its original, in bytes, a source's text may
	 * be, and how many bytes longer at least. A translation's words grow by
	 * up to about twice (German, Finnish, short labels even more), and an
	 * original in Latin letters takes up to three bytes a character in Hindi,
	 * Thai, Tamil or Chinese: six times at most, so eight leaves room. The
	 * 16 KB cover a short original with a long translation. Checking costs
	 * time in proportion to the text, about two seconds for 100 KB of the
	 * slowest markup, so a longer text is refused before it is read.
	 */
	private const MAX_GROWTH = 8;

	/**
	 * See `MAX_GROWTH`.
	 */
	private const MAX_EXTRA_BYTES = 16384;

	/**
	 * Elements whose content is code or other text that is no markup, which
	 * the tag processor reads whole: kept only whole, as the original has
	 * them.
	 */
	private const RAW_TEXT = array( 'script', 'style', 'iframe', 'noembed', 'noframes', 'xmp' );

	/**
	 * Elements whose content is text, which the tag processor reads whole.
	 */
	private const TEXT_CONTENT = array( 'textarea', 'title' );

	/**
	 * Elements whose tags never stay (see the class): what they do depends
	 * on where the text is printed, which the check cannot see.
	 */
	private const NEVER_KEPT = array( 'frameset', 'frame', 'html', 'body' );

	/**
	 * The elements that browsers reading a `select` the older way build in
	 * it, as WordPress 6.9's HTML processor does; they ignore every other
	 * tag there. WordPress 7.1's processor reads a `select` the newer way
	 * and builds any element in it.
	 */
	private const BUILT_IN_ANY_SELECT = array( 'OPTION', 'OPTGROUP', 'HR', 'SCRIPT', 'TEMPLATE' );

	/**
	 * Media types of a `data:` address that a browser runs as a page or a
	 * script: HTML, XML and SVG documents (also those of any `+xml` type,
	 * which may hold XHTML with scripts), JavaScript and VBScript in every
	 * name browsers accept, `multipart/…`, and the types that make a
	 * browser guess what the content is (it may guess HTML). `;base64` only
	 * says how the content is written, never how it is shown, so it counts
	 * for nothing; without a type, or with one a browser cannot read, the
	 * content is plain text. Images, sound, video, PDF and plain text are
	 * shown, never run.
	 */
	private const EXECUTABLE_DATA = '~^(?:text/html|text/xml|application/xml|text/xsl|[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+\+xml|(?:text|application)/(?:x-)?(?:java|ecma|vb|j|live)script(?:1\.[0-5])?|text/vbs|multipart/[a-z0-9!#$&^_.+-]+|unknown/unknown|application/unknown|\*/\*)$~';

	/**
	 * Attributes, besides those WordPress reads as addresses
	 * (`wp_kses_uri_attributes()`: `href`, `src`, `action`, `formaction`,
	 * `data`, `poster`, `background` and the others), that do harm when an
	 * answer ends an attribute value and adds them to a theme's tag: every
	 * event handler (`on` and three letters or more, so `oncut` and
	 * `onfocus` but not `one=`), `style` (an overlay over the whole page),
	 * the addresses of `srcset`, `xlink:href` and `ping`, `srcdoc` (a page
	 * of its own) and `http-equiv` (a redirect from a `meta` tag). Other
	 * names, such as `title`, `id` or `name`, change nothing a visitor
	 * meets by themselves, and words like `Wert=5` stay text.
	 */
	private const HARMFUL_ATTRIBUTES = array( 'on[a-z]{3,}', 'style', 'srcset', 'srcdoc', 'xlink:href', 'ping', 'http-equiv' );

	/**
	 * A marker, as `Placeholders` reads one.
	 */
	private const MARKER = '#<(/?)([1-9][0-9]{0,3})(/?)>#';

	/**
	 * The element put after a text to see where a browser stands there.
	 */
	private const END = 'sitechorus-end';

	/**
	 * The private-use characters tokens may be made of: the Private Use Area
	 * of the Basic Multilingual Plane, then plane 15.
	 */
	private const TOKEN_RANGES = array( array( 0xE000, 0xF8FF ), array( 0xF0000, 0xFFFFD ) );

	/**
	 * Letters that may start a tag after `<`, and the signs that start an
	 * end tag, a comment or a processing instruction.
	 */
	private const TAG_START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ/!?';

	/**
	 * What may follow a `&` to make it an entity.
	 */
	private const ENTITY_START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ#';

	/**
	 * The texts of a source's answers by part key, each cleaned for the
	 * part it is for, and the parts whose text is refused, which are left
	 * out of `texts`. A text whose part is not among `$segments` stays as
	 * it is; nothing writes it without its part.
	 *
	 * @param array<string,array<string,mixed>> $received Answers by part key, each with its `text`.
	 * @param iterable                          $segments The original's parts.
	 * @phpstan-param iterable<Segment> $segments
	 * @return array{texts:array<string,string>,refused:list<array{key:string,hash:string,code:string,message:string,details:array<string,mixed>}>}
	 */
	public static function answers( array $received, iterable $segments ): array {
		$parts = array();

		foreach ( $segments as $segment ) {
			$parts[ $segment->key ] = $segment;
		}

		$texts   = array();
		$refused = array();

		foreach ( $received as $key => $answer ) {
			$key  = (string) $key;
			$text = is_string( $answer['text'] ?? null ) ? $answer['text'] : '';

			if ( ! isset( $parts[ $key ] ) ) {
				$texts[ $key ] = $text;
				continue;
			}

			if ( self::too_long( $parts[ $key ], $text ) ) {
				$refused[] = array(
					'key'     => $key,
					'hash'    => $parts[ $key ]->hash,
					'code'    => self::TOO_LONG,
					'message' => __( 'The translation of this part is far longer than its original, so it was not written.', 'sitechorus' ),
					'details' => array( 'reason' => self::ANSWER_SIZE ),
				);
				continue;
			}

			$clean = self::cleaned( $parts[ $key ], $text );

			if ( null === $clean || self::refuses( $parts[ $key ], $clean ) ) {
				$refused[] = array(
					'key'     => $key,
					'hash'    => $parts[ $key ]->hash,
					'code'    => self::REFUSED,
					'message' => __( 'The translation of this part could run code where a theme shows it, so it was not written.', 'sitechorus' ),
					'details' => array(),
				);
				continue;
			}

			$texts[ $key ] = $clean;
		}//end foreach

		return array(
			'texts'   => $texts,
			'refused' => $refused,
		);
	}

	/**
	 * A source's text for a part, without markup the part's original does
	 * not render. When the check cannot run (a pattern fails, no token
	 * characters are free, or the text is far longer than the original),
	 * every `<` and `&` of the text is written as an entity; `answers()`
	 * refuses such a part instead.
	 *
	 * @param Segment $segment The original's part.
	 * @param string  $text    The source's text for it, with markers.
	 * @return string
	 */
	public static function clean( Segment $segment, string $text ): string {
		return self::cleaned( $segment, $text ) ?? htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Whether a source's text for a part is refused: it starts with an
	 * executable scheme the original does not start with, or it would end
	 * an attribute with a quotation mark the original lacks and add one
	 * that can do harm, or a pattern fails on it.
	 *
	 * @param Segment $segment The original's part.
	 * @param string  $text    The text as it would be written, with markers.
	 * @return bool
	 */
	public static function refuses( Segment $segment, string $text ): bool {
		if ( ! self::applies( $segment ) ) {
			return false;
		}

		try {
			$scheme = self::executable_scheme( $text );

			if ( null !== $scheme && self::executable_scheme( $segment->text ) !== $scheme ) {
				return true;
			}

			$quotes = implode( '', array_filter( array( '"', "'" ), static fn ( string $quote ): bool => ! str_contains( $segment->text, $quote ) ) );
			$first  = '' === $quotes ? strlen( $text ) : strcspn( $text, $quotes );

			if ( $first >= strlen( $text ) ) {
				return false;
			}

			$names = array_merge( self::HARMFUL_ATTRIBUTES, array_map( static fn ( string $name ): string => preg_quote( strtolower( $name ), '~' ), wp_kses_uri_attributes() ) );

			// After the first quotation mark a browser could read as the end of an attribute value, a harmful attribute with a value where an attribute name starts (right after a quotation mark, a space or a `/`).
			return null !== self::matched( '~(?<=[\s/"\'])(?:' . implode( '|', $names ) . ')\s*+=~i', $text, $first + 1 );
		} catch ( UnexpectedValueException $failed ) {
			unset( $failed );

			return true;
		}//end try
	}

	/**
	 * The attributes of the tag a reader stands on, in their order, by name
	 * in lower case, each value as a browser reads it (`true` for one
	 * without a value).
	 *
	 * @param WP_HTML_Tag_Processor $reader Reader on a start tag.
	 * @return array<string,string|true>
	 */
	public static function attributes( WP_HTML_Tag_Processor $reader ): array {
		$attributes = array();

		foreach ( $reader->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
			$value = $reader->get_attribute( $name );

			if ( is_string( $value ) || true === $value ) {
				$attributes[ strtolower( (string) $name ) ] = $value;
			}
		}

		return $attributes;
	}

	/**
	 * What makes two start tags the same: the element and every attribute
	 * with its value, as a browser reads them.
	 *
	 * @param string                    $name       Element, in lower case.
	 * @param array<string,string|true> $attributes Attributes (`attributes()`).
	 * @return string
	 */
	public static function key( string $name, array $attributes ): string {
		ksort( $attributes );

		return $name . "\0" . serialize( $attributes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A key compared in memory, never stored.
	}

	/**
	 * What makes two elements whose content is no markup the same: the start
	 * tag (`key()`) and the content byte for byte.
	 *
	 * @param string                    $name       Element, in lower case.
	 * @param array<string,string|true> $attributes Attributes (`attributes()`).
	 * @param string                    $content    Its content as written, or the whole element.
	 * @return string
	 */
	public static function code_key( string $name, array $attributes, string $content ): string {
		return self::key( $name, $attributes ) . "\0" . $content;
	}

	/**
	 * A start tag written anew from its element and attribute values, each
	 * value written with every character that could end it as an entity,
	 * between the quotation marks given (`"`, `'`), or without any: then
	 * also spaces, `=` and `` ` `` are entities, and an empty value is
	 * written as the attribute alone, which a browser reads the same.
	 * Attribute names a browser reads but WordPress does not are left out.
	 *
	 * @param string                    $name       Element, in lower case.
	 * @param array<string,string|true> $attributes Attributes (`attributes()`).
	 * @param string                    $quote      `"`, `'` or nothing.
	 * @return string
	 */
	public static function rebuilt( string $name, array $attributes, string $quote = '"' ): string {
		$tag = '<' . $name;

		foreach ( $attributes as $attribute => $value ) {
			// A name of digits only is an integer key.
			$attribute = (string) $attribute;

			if ( strspn( $attribute, 'abcdefghijklmnopqrstuvwxyz0123456789_:.-' ) !== strlen( $attribute ) || 1 !== strspn( $attribute, 'abcdefghijklmnopqrstuvwxyz_:', 0, 1 ) ) {
				continue;
			}

			$value = true === $value ? '' : htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );

			if ( '' === $quote ) {
				$value = strtr(
					$value,
					array(
						"\t" => '&#9;',
						"\n" => '&#10;',
						"\f" => '&#12;',
						"\r" => '&#13;',
						' '  => '&#32;',
						'='  => '&#61;',
						'`'  => '&#96;',
					)
				);
			}

			$tag .= ' ' . $attribute . ( '' === $value ? '' : '=' . $quote . $value . $quote );
		}//end foreach

		return $tag . '>';
	}

	/**
	 * The markers in attribute values, as tokens, by attribute.
	 *
	 * @param array<string,string|true> $attributes Attributes (`attributes()`).
	 * @param array{0:string,1:string}  $chars      The characters tokens start and end with.
	 * @return array<string,list<string>>
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	public static function markers_in( array $attributes, array $chars ): array {
		$markers = array();

		foreach ( $attributes as $attribute => $value ) {
			if ( is_string( $value ) && str_contains( $value, $chars[0] ) ) {
				$markers[ (string) $attribute ] = self::all( '~' . preg_quote( $chars[0], '~' ) . '[sco][0-9]++' . preg_quote( $chars[1], '~' ) . '~', $value );
			}
		}

		return $markers;
	}

	/**
	 * The attributes of a start tag that is not one of the original's,
	 * without those whose value holds a marker the original does not have
	 * in the same attribute of the same element: moved into an address,
	 * a marker for a name a visitor gave could make a `javascript:` link.
	 *
	 * @param string                    $name       Element, in lower case.
	 * @param array<string,string|true> $attributes Attributes (`attributes()`).
	 * @param OriginalMarkup            $original   The original's markup.
	 * @return array<string,string|true>
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function marked_attributes( string $name, array $attributes, OriginalMarkup $original ): array {
		foreach ( self::markers_in( $attributes, $original->chars ) as $attribute => $tokens ) {
			foreach ( $tokens as $token ) {
				if ( ! isset( $original->marked[ $name . "\0" . $attribute . "\0" . $token ] ) ) {
					unset( $attributes[ $attribute ] );
					break;
				}
			}
		}

		return $attributes;
	}

	/**
	 * Whether an element's content is no markup and is kept only whole.
	 *
	 * @param string $name Element, in lower case.
	 * @return bool
	 */
	public static function is_raw_text( string $name ): bool {
		return in_array( $name, self::RAW_TEXT, true );
	}

	/**
	 * Whether an element's content is text, read whole with its start tag.
	 *
	 * @param string $name Element, in lower case.
	 * @return bool
	 */
	public static function is_text_content( string $name ): bool {
		return in_array( $name, self::TEXT_CONTENT, true );
	}

	/**
	 * Whether an attribute gets into an answer only on a tag the same as
	 * one of the original's, wherever WordPress allows it: event handlers
	 * (`on…`), data a page's scripts may read (`data-…`), and `style`,
	 * which can lay a fixed overlay over the page.
	 *
	 * @param string $attribute Attribute name, in lower case.
	 * @return bool
	 */
	public static function is_bound( string $attribute ): bool {
		return str_starts_with( $attribute, 'on' ) || str_starts_with( $attribute, 'data-' ) || 'style' === $attribute;
	}

	/**
	 * Whether an element a start tag opens stays open until an end tag
	 * closes it: not a void element (`br`, `img`), nor one read whole with
	 * its content (`textarea`, `title`), nor one a `/>` closes, which it
	 * does for `svg` and `math` and inside them.
	 *
	 * @param string $name         Element, in lower case.
	 * @param bool   $self_closing Whether the tag ends with `/>`.
	 * @param bool   $foreign      Whether an `svg` or `math` element is open.
	 * @return bool
	 */
	public static function stays_open( string $name, bool $self_closing, bool $foreign ): bool {
		if ( self::is_text_content( $name ) || WP_HTML_Processor::is_void( $name ) ) {
			return false;
		}

		return ! $self_closing || ( ! $foreign && 'svg' !== $name && 'math' !== $name );
	}

	/**
	 * Where an element whose content a browser reads as text ends, such as a
	 * `noscript` (browsers run scripts, so they read it so): right after
	 * its end tag, read as a browser reads one, attributes included. Null
	 * when it is not closed.
	 *
	 * @param string $html The text.
	 * @param int    $from Where the element's content starts.
	 * @param string $name Element, in lower case.
	 * @return int|null
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	public static function raw_end( string $html, int $from, string $name ): ?int {
		$end = '~\G</' . $name . '(?:[\t\n\f\r /]++|[^\t\n\f\r />][^\t\n\f\r /=>]*+(?:[\t\n\f\r ]*+=[\t\n\f\r ]*+(?:"[^"]*+"|\'[^\']*+\'|[^\t\n\f\r >]*+))?)*+>~i';

		for ( $at = stripos( $html, '</' . $name, $from ); false !== $at; $at = stripos( $html, '</' . $name, $at + 1 ) ) {
			$after = $html[ $at + 2 + strlen( $name ) ] ?? '';

			if ( '' === $after || false === strpos( "\t\n\f\r />", $after ) ) {
				continue;
			}

			$found = self::matched( $end, $html, $at );

			return null === $found ? null : $at + strlen( $found[0] );
		}

		return null;
	}

	/**
	 * Add the pieces of a text where a `<` stands right before a marker, up
	 * to the next `>`, as in `<%2$s>`.
	 *
	 * @param string             $text        Text, its markers as tokens.
	 * @param string             $token_start The character each token starts with.
	 * @param array<string,true> $pieces      Pieces, extended.
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	public static function pieces_of( string $text, string $token_start, array &$pieces ): void {
		if ( ! str_contains( $text, '<' . $token_start ) ) {
			return;
		}

		foreach ( self::all( '~<' . preg_quote( $token_start, '~' ) . '[^<>]*+>~', $text ) as $piece ) {
			$pieces[ $piece ] = true;
		}
	}

	/**
	 * Where WordPress's HTML processor stands after a text, as the list of
	 * elements open around what would follow it; null when it cannot tell
	 * (markup it does not support, or too deep).
	 *
	 * @param string $html Text, its markers as tokens.
	 * @return list<string>|null
	 */
	public static function crumbs( string $html ): ?array {
		return self::tree( $html, null );
	}

	/**
	 * Where WordPress's HTML processor stands after a text (`crumbs()`),
	 * and where each start tag begins that it builds an element from: not
	 * one it ignores, such as a `body` or `frameset` in the content, not one
	 * inside a `template`, whose content a page never runs, and in a
	 * `select` only one browsers that read it the older way build too
	 * (`BUILT_IN_ANY_SELECT`), so not an `img` there. When the processor
	 * cannot read the text, `crumbs` is null and the starts say nothing.
	 *
	 * @param string $html Text, its markers as tokens.
	 * @return array{crumbs:list<string>|null,starts:array<int,true>}
	 */
	public static function rendered( string $html ): array {
		$starts = array();
		$crumbs = self::tree(
			$html,
			static function ( MarkupTree $tree ) use ( &$starts ): bool {
				// An end tag, or an element the processor adds itself, has no attributes to read.
				if ( '#tag' !== $tree->get_token_type() || $tree->is_tag_closer() || null === $tree->get_attribute_names_with_prefix( '' ) ) {
					return true;
				}

				$around = array_map( 'strval', (array) $tree->get_breadcrumbs() );
				array_pop( $around );

				if ( in_array( 'TEMPLATE', $around, true ) ) {
					return true;
				}

				if ( in_array( 'SELECT', $around, true ) && ! in_array( (string) $tree->get_tag(), self::BUILT_IN_ANY_SELECT, true ) ) {
					// Only browsers that read a `select` the newer way build it; the others ignore it.
					return true;
				}

				$span = $tree->span();

				if ( null === $span ) {
					return false;
				}

				$starts[ $span[0] ] = true;

				return true;
			}
		);

		return array(
			'crumbs' => $crumbs,
			'starts' => $starts,
		);
	}

	/**
	 * A source's text for a part, cleaned (see the class), or null when the
	 * check cannot run: a pattern fails, no two private-use characters are
	 * free for its tokens, or the text is far longer than the original.
	 *
	 * @param Segment $segment The original's part.
	 * @param string  $text    The source's text for it, with markers.
	 * @return string|null
	 */
	private static function cleaned( Segment $segment, string $text ): ?string {
		if ( ! self::applies( $segment ) ) {
			return $text;
		}

		if ( self::too_long( $segment, $text ) ) {
			return null;
		}

		// Bytes that are not UTF-8 become U+FFFD, and NUL goes, as `wp_kses()` takes it out.
		$text = str_replace( "\0", '', wp_scrub_utf8( $text ) );

		if ( ! str_contains( $text, '<' ) ) {
			// Without a `<` there is neither markup nor a marker.
			return $text;
		}

		try {
			$chars = self::token_characters( $text . $segment->text );

			if ( null === $chars ) {
				return null;
			}

			$markers  = array();
			$answer   = self::readable( self::with_tokens( $text, $chars, $markers ) );
			$source   = self::readable( self::with_tokens( $segment->text, $chars, $markers ) );
			$original = OriginalMarkup::of( $source, $chars );
			$kept     = strtr( self::built( $answer, $original ), $markers );

			if ( self::passes( $kept, $original ) ) {
				return $kept;
			}

			if ( null === $original->crumbs && self::same_markup( $answer, $source ) ) {
				// WordPress's HTML processor cannot read the original, but the answer has its markup byte for byte, only other text.
				return strtr( $answer, $markers );
			}

			// The check found markup the rule would not keep, so the answer's text is written without markup.
			return strtr( self::text_only( $answer ), $markers );
		} catch ( UnexpectedValueException $failed ) {
			unset( $failed );

			return null;
		}//end try
	}

	/**
	 * Whether a source's text for a part is far longer than the original
	 * (`MAX_GROWTH`), so it is refused before it is read.
	 *
	 * @param Segment $segment The original's part.
	 * @param string  $text    The source's text for it.
	 * @return bool
	 */
	private static function too_long( Segment $segment, string $text ): bool {
		$length = strlen( $segment->text );

		return self::applies( $segment ) && strlen( $text ) > max( self::MAX_GROWTH * $length, $length + self::MAX_EXTRA_BYTES );
	}

	/**
	 * The answer's text without any markup, as a visitor reads the text
	 * around its tags: tags and comments go, and so do the contents of
	 * elements a visitor does not read (`script`, `style`, `noscript`,
	 * `title` and the like), while a `textarea`'s text stays. Every `<`,
	 * `>` and `&` of the text is written as an entity. An unfinished tag at
	 * the end stays as text; an unfinished comment or element without
	 * markup goes.
	 *
	 * @param string $answer The answer, its markers as tokens.
	 * @return string
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function text_only( string $answer ): string {
		$reader = new MarkupReader( $answer );
		$out    = '';
		$at     = 0;

		while ( $reader->next_token() ) {
			[ $start, $length ] = $reader->span();

			if ( $start < $at ) {
				$at = max( $at, $start + $length );
				continue;
			}

			$at   = $start + $length;
			$type = (string) $reader->get_token_type();

			if ( '#text' === $type || ( '#tag' === $type && ! $reader->is_tag_closer() && 'TEXTAREA' === $reader->get_tag() ) ) {
				$out .= htmlspecialchars( (string) $reader->get_modifiable_text(), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			} elseif ( '#tag' === $type && ! $reader->is_tag_closer() && 'NOSCRIPT' === $reader->get_tag() ) {
				$at = self::raw_end( $answer, $at, 'noscript' ) ?? strlen( $answer );
			}
		}

		if ( $reader->paused_at_incomplete_token() && $at < strlen( $answer ) ) {
			$rest = substr( $answer, $at );

			if ( null === self::matched( '~^<(?:[!?]|/(?![a-z])|(?:script|style|iframe|noembed|noframes|xmp|textarea|title|noscript|plaintext)(?![a-z0-9-]))~i', $rest ) ) {
				$out .= htmlspecialchars( WP_HTML_Decoder::decode_text_node( $rest ), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			}
		}

		return $out;
	}

	/**
	 * Whether an answer has exactly the markup of an original that
	 * WordPress's HTML processor cannot read (misnested tags such as
	 * `<b><p>x</b></p>`), with other text only, so a browser builds the
	 * same elements from both: every tag, comment and element without
	 * markup the same byte for byte and in the same order, the answer's
	 * text without `<`, so it can start no tag (a `&` starts at most a
	 * character), and each piece of text between them empty, only spaces,
	 * or more where the original's is, which is all a browser's tree
	 * building reads of text (`text_kind()`). Empty and only spaces differ:
	 * after `<p><b>x</p>`, spaces build a new `b` that a following `div`
	 * goes into. Neither may have what WordPress's tag processor reads
	 * otherwise than a browser, or what reads text differently: `svg`,
	 * `math`, `select`, `noscript`, `plaintext`, `pre`, `listing`,
	 * `frameset`, `frame`, or an unfinished token.
	 *
	 * @param string $answer   The answer, its markers as tokens.
	 * @param string $original The original, its markers as tokens.
	 * @return bool
	 */
	private static function same_markup( string $answer, string $original ): bool {
		$ours   = self::layout( $answer );
		$theirs = self::layout( $original );

		if ( null === $ours || null === $theirs || $ours['markup'] !== $theirs['markup'] ) {
			return false;
		}

		foreach ( $ours['raw'] as $i => $raw ) {
			$kind = self::text_kind( $raw );

			if ( str_contains( $raw, '<' ) || null === $kind || self::text_kind( $theirs['raw'][ $i ] ) !== $kind ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A text's markup as written, token by token, with the text between as
	 * written; null when it has what `same_markup()` does not compare.
	 *
	 * @param string $html Text, its markers as tokens.
	 * @return array{markup:list<string>,raw:list<string>}|null
	 */
	private static function layout( string $html ): ?array {
		$reader = new MarkupReader( $html );
		$markup = array();
		$raw    = array( '' );

		while ( $reader->next_token() ) {
			[ $start, $length ] = $reader->span();
			$bytes              = substr( $html, $start, $length );

			if ( '#text' === $reader->get_token_type() ) {
				$raw[ count( $raw ) - 1 ] .= $bytes;
				continue;
			}

			if ( '#tag' === $reader->get_token_type() && ! $reader->is_tag_closer() && in_array( $reader->get_tag(), array( 'SVG', 'MATH', 'SELECT', 'NOSCRIPT', 'PLAINTEXT', 'PRE', 'LISTING', 'FRAMESET', 'FRAME' ), true ) ) {
				return null;
			}

			$markup[] = $bytes;
			$raw[]    = '';
		}

		if ( $reader->paused_at_incomplete_token() || str_contains( implode( '', $raw ), "\0" ) ) {
			return null;
		}

		return array(
			'markup' => $markup,
			'raw'    => $raw,
		);
	}

	/**
	 * What a browser's tree building reads of a piece of text, as written:
	 * whether it is empty (0), only spaces (1), or more (2); null when that
	 * depends on how its character references are read. A reference never
	 * stands for nothing, and only `&Tab;`, `&NewLine;` and the numbers of
	 * tab, line feed, form feed, carriage return and space stand for a
	 * space; with those left out, a piece with a `&` is more, as it is
	 * after a browser decodes it (`&nbsp;` is U+00A0, which is no space
	 * here). U+FFFD is more, as the standard has it; Chromium counts it as
	 * a space only for whether a later `frameset` replaces the page, and
	 * `same_markup()` compares no text with a `frameset`.
	 *
	 * @param string $text Text, as written.
	 * @return int|null
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function text_kind( string $text ): ?int {
		if ( '' === $text ) {
			return 0;
		}

		if ( str_contains( $text, '&' ) && null !== self::matched( '~&(?:#(?:[xX]0*+(?:9|[aAcCdD]|20)(?![0-9a-fA-F])|0*+(?:9|10|12|13|32)(?![0-9]))|Tab|NewLine)~', $text ) ) {
			return null;
		}

		return strspn( $text, " \t\n\f\r" ) === strlen( $text ) ? 1 : 2;
	}

	/**
	 * Whether the rule applies to a part: plain parts and block settings.
	 *
	 * @param Segment $segment Part.
	 * @return bool
	 */
	private static function applies( Segment $segment ): bool {
		return Destination::Plain === $segment->destination || Destination::BlockAttribute === $segment->destination;
	}

	/**
	 * The executable scheme a text starts with, read as a browser reads a
	 * link: character references decoded as in an attribute value
	 * (`&#1;`, `&#13;` and `&#106` without `;` included), spaces and control
	 * characters at the start dropped, tabs and line breaks dropped
	 * everywhere, without regard to case. Null when it starts with none:
	 * `javascript`, `vbscript`, or `data` with a media type a browser runs
	 * (`EXECUTABLE_DATA`), read up to the first `,` or `;`, without the
	 * spaces around it.
	 *
	 * @param string $text Text.
	 * @return string|null
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function executable_scheme( string $text ): ?string {
		$link = str_replace( array( "\t", "\n", "\r" ), '', ltrim( WP_HTML_Decoder::decode_attribute( $text ), "\x00..\x20" ) );

		$scheme = self::matched( '#^(javascript|vbscript):#i', $link );

		if ( null !== $scheme ) {
			return strtolower( $scheme[1] );
		}

		$type = self::matched( '#^data:([^,;]*+)#i', $link );

		if ( null !== $type && null !== self::matched( self::EXECUTABLE_DATA, strtolower( trim( $type[1], " \t\n\r\f" ) ) ) ) {
			return 'data';
		}

		return null;
	}

	/**
	 * Two private-use characters that a text does not have, for the start
	 * and the end of tokens; null when none are free.
	 *
	 * @param string $text Text.
	 * @return array{0:string,1:string}|null
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function token_characters( string $text ): ?array {
		// Read byte by byte, so bytes that are not UTF-8 in the original change nothing: U+E000 to U+F8FF, and plane 15.
		$used  = array_flip( self::all( '/\xEE[\x80-\xBF][\x80-\xBF]|\xEF[\x80-\xA3][\x80-\xBF]|\xF3[\xB0-\xBF][\x80-\xBF][\x80-\xBF]/', $text ) );
		$first = null;

		foreach ( self::TOKEN_RANGES as [ $from, $to ] ) {
			for ( $point = $from; $point <= $to; $point++ ) {
				// WordPress's encoder, as mb_chr() has no fallback in WordPress before 7.1.
				$char = WP_HTML_Decoder::code_point_to_utf8_bytes( $point );

				if ( isset( $used[ $char ] ) ) {
					continue;
				}

				if ( null !== $first ) {
					return array( $first, $char );
				}

				$first = $char;
			}
		}

		return null;
	}

	/**
	 * A text with its markers as tokens named after the marker: `<1/>`,
	 * `<1>` and `</1>` stand as the start character, `s1`, `o1` or `c1`, and
	 * the end character.
	 *
	 * @param string                   $text    Text with markers.
	 * @param array{0:string,1:string} $chars   The characters tokens start and end with.
	 * @param array<string,string>     $markers Each token's marker, extended.
	 * @return string
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function with_tokens( string $text, array $chars, array &$markers ): string {
		if ( ! str_contains( $text, '<' ) ) {
			return $text;
		}

		return self::replaced(
			self::MARKER,
			static function ( array $found ) use ( $chars, &$markers ): string {
				if ( '' !== $found[1] && '' !== $found[3] ) {
					return $found[0];
				}

				$token             = $chars[0] . ( '' !== $found[1] ? 'c' : ( '' !== $found[3] ? 's' : 'o' ) ) . $found[2] . $chars[1];
				$markers[ $token ] = $found[0];

				return $token;
			},
			$text
		);
	}

	/**
	 * A text as WordPress's tag processor can read it: version 6.9 warns
	 * on a text that ends with `<!--` and more dashes, so the dashes after
	 * `<!--` go. Such a comment is unfinished either way, and an unfinished
	 * comment goes with what follows it.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function readable( string $text ): string {
		$bare   = rtrim( $text, '-' );
		$dashes = strlen( $text ) - strlen( $bare );

		return $dashes > 2 && str_ends_with( $bare, '<!' ) ? $bare . '--' : $text;
	}

	/**
	 * The answer written anew from what a browser reads in it, keeping only
	 * the markup the original renders (see the class).
	 *
	 * @param string         $answer   The answer, its markers as tokens.
	 * @param OriginalMarkup $original The original's markup.
	 * @return string
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function built( string $answer, OriginalMarkup $original ): string {
		$token_start = $original->chars[0];
		$reader      = new MarkupReader( $answer );
		$text        = array(
			'out'    => '',
			'sign'   => '',
			'pieces' => $original->pieces,
			'start'  => $token_start,
		);
		$open        = array();
		$counts      = array();
		$stray       = $original->stray;
		$memo        = array();
		$at          = 0;

		while ( $reader->next_token() ) {
			[ $start, $length ] = $reader->span();

			if ( $start < $at ) {
				// Inside a `noscript`, which a browser reads as text, or a token running past its end: removed.
				$at = max( $at, $start + $length );
				continue;
			}

			$at   = $start + $length;
			$type = (string) $reader->get_token_type();

			if ( '#text' === $type ) {
				self::add_text( $text, substr( $answer, $start, $length ) );
				continue;
			}

			if ( '#tag' !== $type ) {
				if ( $original->comments ) {
					self::add_markup( $text, self::comment( (string) $reader->get_modifiable_text() ) );
				}

				continue;
			}

			$name = strtolower( (string) $reader->get_tag() );

			if ( in_array( $name, self::NEVER_KEPT, true ) ) {
				// Such a tag never stays (see the class).
				continue;
			}

			if ( $reader->is_tag_closer() ) {
				if ( ( $counts[ $name ] ?? 0 ) > 0 ) {
					// Elements opened inside it close first, so what is written stays nested.
					do {
						$closed = (string) array_pop( $open );
						--$counts[ $closed ];
						self::add_markup( $text, '</' . $closed . '>' );
					} while ( $closed !== $name );
				} elseif ( ( $stray[ $name ] ?? 0 ) > 0 ) {
					--$stray[ $name ];
					self::add_markup( $text, '</' . $name . '>' );
				}

				continue;
			}

			$attributes = self::attributes( $reader );

			if ( 'plaintext' === $name ) {
				// A browser reads all that follows as text: it goes.
				$at = strlen( $answer );
				break;
			}

			if ( ( $counts['select'] ?? 0 ) > 0 && self::kept_out_of_select( $name ) ) {
				// Browsers read a `select` in two ways (see the class): such an element goes, with its content.
				$at = 'noscript' === $name ? self::raw_end( $answer, $at, $name ) ?? strlen( $answer ) : $at;
				continue;
			}

			if ( 'noscript' === $name ) {
				$end    = self::raw_end( $answer, $at, $name ) ?? strlen( $answer );
				$region = substr( $answer, $start, $end - $start );
				$at     = $end;

				self::add_markup( $text, $original->code[ self::code_key( $name, array(), $region ) ] ?? '' );
				continue;
			}

			if ( self::is_raw_text( $name ) ) {
				self::add_markup( $text, $original->code[ self::code_key( $name, $attributes, (string) $reader->get_modifiable_text() ) ] ?? '' );
				continue;
			}

			$kept = $original->tags[ self::key( $name, $attributes ) ] ?? ( isset( $original->allowed[ $name ] ) ? self::quoted( self::kept_by_kses( $name, self::marked_attributes( $name, $attributes, $original ), $original->allowed, $memo ), $name, $original->quote ) : null );

			if ( self::is_text_content( $name ) ) {
				self::add_markup( $text, $kept ?? '' );
				self::add_text( $text, htmlspecialchars( (string) $reader->get_modifiable_text(), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ) );
				self::add_markup( $text, null === $kept ? '' : '</' . $name . '>' );
				continue;
			}

			if ( null === $kept ) {
				continue;
			}

			self::add_markup( $text, $kept );

			if ( self::stays_open( $name, $reader->has_self_closing_flag(), ( $counts['svg'] ?? 0 ) + ( $counts['math'] ?? 0 ) > 0 ) ) {
				$open[]          = $name;
				$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;
			}
		}//end while

		if ( $reader->paused_at_incomplete_token() && $at < strlen( $answer ) ) {
			$rest = substr( $answer, $at );

			// An unfinished comment or element without markup goes; an unfinished tag is text, each `<` in it that could start a tag written as `&lt;`.
			if ( null === self::matched( '~^<(?:[!?]|/(?![a-z])|(?:script|style|iframe|noembed|noframes|xmp|textarea|title|noscript|plaintext)(?![a-z0-9-]))~i', $rest ) ) {
				self::add_text( $text, self::replaced( '~<(?=[a-z/!?]|' . preg_quote( $token_start, '~' ) . '|\z)~i', static fn (): string => '&lt;', $rest ) );
			}
		}

		ksort( $counts );

		// What the original leaves open may stay open; anything else is closed.
		if ( array_filter( $counts ) !== $original->open ) {
			while ( array() !== $open ) {
				self::add_markup( $text, '</' . array_pop( $open ) . '>' );
			}
		}

		return '<' === $text['sign'] ? substr( $text['out'], 0, -1 ) . '&lt;' : $text['out'];
	}

	/**
	 * Add text of the answer to what is written: as it came, except a `<`
	 * or `&` before it that now could start a tag or an entity, and a `<`
	 * right before a marker (see the class).
	 *
	 * @param array{out:string,sign:string,pieces:array<string,true>,start:string} $text What is written, the sign it ends with, the original's pieces and the token start.
	 * @param string                                                               $raw  The text, as written.
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function add_text( array &$text, string $raw ): void {
		if ( '' === $raw ) {
			return;
		}

		if ( '<' === $text['sign'] && ( 1 === strspn( $raw, self::TAG_START, 0, 1 ) || str_starts_with( $raw, $text['start'] ) ) ) {
			$text['out'] = substr( $text['out'], 0, -1 ) . '&lt;';
		} elseif ( '&' === $text['sign'] && 1 === strspn( $raw, self::ENTITY_START, 0, 1 ) ) {
			$text['out'] = substr( $text['out'], 0, -1 ) . '&amp;';
		}

		if ( str_contains( $raw, '<' . $text['start'] ) ) {
			$pieces = $text['pieces'];
			$raw    = self::replaced(
				'~<' . preg_quote( $text['start'], '~' ) . '[^<>]*+>?~',
				static fn ( array $found ): string => str_ends_with( (string) $found[0], '>' ) && isset( $pieces[ (string) $found[0] ] ) ? (string) $found[0] : '&lt;' . substr( (string) $found[0], 1 ),
				$raw
			);
		}

		$last         = substr( $raw, -1 );
		$text['out'] .= $raw;
		$text['sign'] = '<' === $last || '&' === $last ? $last : '';
	}

	/**
	 * Add markup to what is written.
	 *
	 * @param array{out:string,sign:string,pieces:array<string,true>,start:string} $text   What is written (`add_text()`).
	 * @param string                                                               $markup Markup, or nothing.
	 */
	private static function add_markup( array &$text, string $markup ): void {
		if ( '' === $markup ) {
			return;
		}

		$text['out'] .= $markup;
		$text['sign'] = '';
	}

	/**
	 * A comment of the answer, made harmless: `<` and `>` as entities, no
	 * `--` and no `-` at either end, so it ends where it should.
	 *
	 * @param string $content The comment's text.
	 * @return string
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function comment( string $content ): string {
		$content = str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $content );

		return '<!--' . trim( self::replaced( '~-{2,}~', static fn (): string => '-', $content ), '-' ) . '-->';
	}

	/**
	 * A start tag as `wp_kses()` keeps it with the original's elements: the
	 * tag written anew (`rebuilt()`), then filtered; null when `wp_kses()`
	 * removes it.
	 *
	 * @param string                            $name       Element, in lower case.
	 * @param array<string,string|true>         $attributes Attributes (`attributes()`).
	 * @param array<string,array<string,mixed>> $allowed    The original's elements and attributes.
	 * @param array<string,string|null>         $memo       Tags already filtered, extended.
	 * @return string|null
	 */
	private static function kept_by_kses( string $name, array $attributes, array $allowed, array &$memo ): ?string {
		$tag = self::rebuilt( $name, $attributes );

		if ( ! array_key_exists( $tag, $memo ) ) {
			$kept         = wp_kses( $tag, $allowed );
			$memo[ $tag ] = str_starts_with( $kept, '<' . $name ) && str_ends_with( $kept, '>' ) && 1 === substr_count( $kept, '<' ) && 1 === substr_count( $kept, '>' ) ? $kept : null;
		}

		return $memo[ $tag ];
	}

	/**
	 * A start tag `wp_kses()` kept, written with the quotation mark the
	 * original's tags have (`OriginalMarkup::$quote`).
	 *
	 * @param string|null $tag   The tag as `wp_kses()` wrote it, with `"`, or null.
	 * @param string      $name  Element, in lower case.
	 * @param string      $quote `"`, `'` or nothing.
	 * @return string|null
	 */
	private static function quoted( ?string $tag, string $name, string $quote ): ?string {
		if ( null === $tag || '"' === $quote ) {
			return $tag;
		}

		$reader = new WP_HTML_Tag_Processor( $tag );

		return $reader->next_tag() ? self::rebuilt( $name, self::attributes( $reader ), $quote ) : null;
	}

	/**
	 * Whether an element stays out of an open `select`: `svg` and `math`,
	 * which browsers with the newer `select` build there, as WordPress 7.1
	 * does (so a `style` in them would hold markup), while WordPress 6.9
	 * drops them, and every element whose content is no markup or is text,
	 * which browsers with the older `select` do not build, so its content
	 * would be read as markup.
	 *
	 * @param string $name Element, in lower case.
	 * @return bool
	 */
	private static function kept_out_of_select( string $name ): bool {
		return in_array( $name, array( 'svg', 'math', 'noscript', 'plaintext' ), true ) || self::is_raw_text( $name ) || self::is_text_content( $name );
	}

	/**
	 * Whether a cleaned text keeps only markup the original's rule keeps,
	 * read again from scratch, twice: once token by token as a browser's
	 * tokenizer reads it (every tag, also one a browser would drop), and
	 * once as a browser builds its page from it, so a tag inside `svg` or
	 * `math`, where `style` and `noscript` hold markup, is checked too.
	 *
	 * @param string         $text     The cleaned text, with markers.
	 * @param OriginalMarkup $original The original's markup.
	 * @return bool
	 * @throws UnexpectedValueException When a pattern fails.
	 */
	private static function passes( string $text, OriginalMarkup $original ): bool {
		$markers = array();
		$html    = self::with_tokens( $text, $original->chars, $markers );

		if ( self::readable( $html ) !== $html ) {
			return false;
		}

		$reader  = new MarkupReader( $html );
		$memo    = array();
		$regions = array();
		$at      = 0;
		$select  = null;
		$lost    = false;

		while ( $reader->next_token() ) {
			[ $start, $length ] = $reader->span();

			if ( $start < $at ) {
				if ( $start + $length > $at ) {
					// A token running past the end of a `noscript` hides from this reading what a browser reads as markup.
					return false;
				}

				continue;
			}

			$at   = $start + $length;
			$type = (string) $reader->get_token_type();

			if ( '#text' === $type ) {
				continue;
			}

			if ( '#tag' !== $type ) {
				if ( ! $original->comments ) {
					return false;
				}

				continue;
			}

			$name = strtolower( (string) $reader->get_tag() );

			if ( in_array( $name, self::NEVER_KEPT, true ) ) {
				return false;
			}

			if ( $reader->is_tag_closer() ) {
				if ( ! isset( $original->names[ $name ] ) && ! isset( $original->stray[ $name ] ) ) {
					return false;
				}

				if ( null !== $select && ! $lost ) {
					// A `select` ends at its end tag only after every element opened inside it was closed in turn; else it counts as open to the end.
					if ( array() !== $select && end( $select ) === $name ) {
						array_pop( $select );
					} elseif ( array() === $select && 'select' === $name ) {
						$select = null;
					} else {
						$lost = true;
					}
				}

				continue;
			}

			if ( null !== $select ) {
				if ( self::kept_out_of_select( $name ) ) {
					return false;
				}

				if ( ! $lost && ! WP_HTML_Processor::is_void( $name ) ) {
					$select[] = $name;
				}
			} elseif ( 'select' === $name ) {
				$select = array();
			}

			if ( 'noscript' === $name ) {
				$end    = self::raw_end( $html, $at, $name ) ?? strlen( $html );
				$region = substr( $html, $start, $end - $start );
				$at     = $end;

				if ( ! isset( $original->code[ self::code_key( $name, array(), $region ) ] ) ) {
					return false;
				}

				$regions[ $start ] = $end;
				continue;
			}

			if ( 'plaintext' === $name || ! self::tag_passes( $name, self::attributes( $reader ), (string) $reader->get_modifiable_text(), true, $original, $memo ) ) {
				return false;
			}
		}//end while

		if ( $reader->paused_at_incomplete_token() ) {
			return false;
		}

		$skip   = 0;
		$crumbs = self::tree(
			$html,
			static function ( MarkupTree $tree ) use ( $original, $regions, &$skip, &$memo ): bool {
				$span = $skip > 0 ? $tree->span() : null;

				if ( null !== $span && $span[0] < $skip ) {
					// Inside a `noscript`, which a browser reads as text; the first reading compared it with the original's.
					return true;
				}

				$type = (string) $tree->get_token_type();

				if ( '#text' === $type ) {
					return true;
				}

				if ( '#tag' !== $type ) {
					return $original->comments;
				}

				$names = $tree->get_attribute_names_with_prefix( '' );

				if ( null === $names ) {
					// An end tag, which brings no markup of its own (the first reading checked each one written), or an element the processor adds itself: one implied by the page's structure, without attributes, or a copy of an element already checked.
					return true;
				}

				$name = strtolower( (string) $tree->get_tag() );

				if ( 'noscript' === $name && 'html' === $tree->get_namespace() ) {
					$span = $tree->span();

					if ( null === $span || ! isset( $regions[ $span[0] ] ) ) {
						return false;
					}

					$skip = $regions[ $span[0] ];

					return true;
				}

				return self::tag_passes( $name, self::attributes( $tree ), $tree->get_modifiable_text(), 'html' === $tree->get_namespace(), $original, $memo );
			}
		);

		return null !== $crumbs && $crumbs === $original->crumbs;
	}

	/**
	 * Whether a start tag in a cleaned text is one the rule keeps: one of
	 * the original's, or one `wp_kses()` with the original's elements
	 * leaves as it is; an element whose content is no markup only as the
	 * original has it whole. Inside `svg` or `math`, where such an element
	 * holds markup that is checked tag by tag, its start tag is enough.
	 *
	 * @param string                    $name       Element, in lower case.
	 * @param array<string,string|true> $attributes Attributes (`attributes()`).
	 * @param string                    $content    The content of an element read whole with it.
	 * @param bool                      $html       Whether the tag stands in HTML, not inside `svg` or `math`.
	 * @param OriginalMarkup            $original   The original's markup.
	 * @param array<string,string|null> $memo       Tags already filtered, extended.
	 * @return bool
	 */
	private static function tag_passes( string $name, array $attributes, string $content, bool $html, OriginalMarkup $original, array &$memo ): bool {
		if ( self::is_raw_text( $name ) || 'noscript' === $name ) {
			return $html ? isset( $original->code[ self::code_key( $name, $attributes, $content ) ] ) : isset( $original->code_tags[ self::key( $name, $attributes ) ] );
		}

		return isset( $original->tags[ self::key( $name, $attributes ) ] ) || ( self::marked_attributes( $name, $attributes, $original ) === $attributes && self::unchanged_by_kses( $name, $attributes, $original->allowed, $memo ) );
	}

	/**
	 * Where WordPress's HTML processor stands after a text, as the list of
	 * elements open around what would follow it, each token checked on the
	 * way; null when a check fails or the processor cannot tell (markup it
	 * does not support, or too deep).
	 *
	 * @param string                           $html  Text, its markers as tokens.
	 * @param (callable(MarkupTree):bool)|null $check Check of each token, or none.
	 * @return list<string>|null
	 */
	private static function tree( string $html, ?callable $check ): ?array {
		try {
			$tree = MarkupTree::create_fragment( $html . '<' . self::END . '></' . self::END . '>' );

			if ( ! $tree instanceof MarkupTree ) {
				return null;
			}

			$crumbs = null;

			while ( $tree->next_token() ) {
				// The element put after the text; one of the text's own with attributes is checked as any other.
				if ( strtoupper( self::END ) === $tree->get_tag() && array() === ( $tree->get_attribute_names_with_prefix( '' ) ?? array() ) ) {
					$crumbs = $tree->is_tag_closer() ? $crumbs : $tree->get_breadcrumbs();
					continue;
				}

				if ( null !== $check && ! $check( $tree ) ) {
					return null;
				}
			}

			return null === $tree->get_last_error() && is_array( $crumbs ) ? array_values( array_map( 'strval', $crumbs ) ) : null;
		} catch ( \Exception $failed ) {
			unset( $failed );

			return null;
		}//end try
	}

	/**
	 * Whether `wp_kses()` with the original's elements leaves a start tag as
	 * it is: the same element with the same attributes and values, as a
	 * browser reads them.
	 *
	 * @param string                            $name       Element, in lower case.
	 * @param array<string,string|true>         $attributes Attributes (`attributes()`).
	 * @param array<string,array<string,mixed>> $allowed    The original's elements and attributes.
	 * @param array<string,string|null>         $memo       Tags already filtered, extended.
	 * @return bool
	 */
	private static function unchanged_by_kses( string $name, array $attributes, array $allowed, array &$memo ): bool {
		if ( ! isset( $allowed[ $name ] ) ) {
			return false;
		}

		$known = "\1" . self::key( $name, $attributes );

		if ( ! array_key_exists( $known, $memo ) ) {
			$kept   = self::kept_by_kses( $name, $attributes, $allowed, $memo );
			$reader = new WP_HTML_Tag_Processor( (string) $kept );
			$same   = null !== $kept && $reader->next_token() && '#tag' === $reader->get_token_type() && strtolower( (string) $reader->get_tag() ) === $name && self::key( $name, self::attributes( $reader ) ) === self::key( $name, $attributes );

			$memo[ $known ] = $same ? '1' : null;
		}

		return null !== $memo[ $known ];
	}

	/**
	 * `preg_match()` that fails loudly: the match and its groups, or null
	 * when the pattern does not match.
	 *
	 * @param string $pattern Pattern.
	 * @param string $subject Subject.
	 * @param int    $offset  Where to start.
	 * @return array<int|string,string>|null
	 * @throws UnexpectedValueException When the pattern fails.
	 */
	private static function matched( string $pattern, string $subject, int $offset = 0 ): ?array {
		$result = preg_match( $pattern, $subject, $found, 0, $offset );

		if ( false === $result ) {
			throw new UnexpectedValueException( 'A pattern failed.' );
		}

		return 1 === $result ? $found : null;
	}

	/**
	 * `preg_match_all()` that fails loudly: every whole match.
	 *
	 * @param string $pattern Pattern.
	 * @param string $subject Subject.
	 * @return list<string>
	 * @throws UnexpectedValueException When the pattern fails.
	 */
	private static function all( string $pattern, string $subject ): array {
		if ( false === preg_match_all( $pattern, $subject, $found ) ) {
			throw new UnexpectedValueException( 'A pattern failed.' );
		}

		return $found[0];
	}

	/**
	 * `preg_replace_callback()` that fails loudly.
	 *
	 * @param string   $pattern  Pattern.
	 * @param callable $callback Callback.
	 * @param string   $subject  Subject.
	 * @return string
	 * @throws UnexpectedValueException When the pattern fails.
	 */
	private static function replaced( string $pattern, callable $callback, string $subject ): string {
		$result = preg_replace_callback( $pattern, $callback, $subject );

		if ( null === $result ) {
			throw new UnexpectedValueException( 'A pattern failed.' );
		}

		return $result;
	}
}
