<?php
/**
 * The markup of an original's part, as a source's answer may keep it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What a source's answer may keep of the markup of the original's part
 * (`SourceMarkup`), read as a browser reads the original
 * (`MarkupReader`): only the markup the original renders counts, never what
 * stands in its comments, in the content of a `textarea`, `script`,
 * `noscript` or other element whose content is no markup, or in an
 * attribute value, and only a start tag WordPress's HTML processor builds
 * an element from outside a `template` (`SourceMarkup::rendered()`): not
 * one a browser ignores, such as an `img` in a `select`, and not one in a
 * `template`, whose content a page never runs.
 *
 * Everything is read from the original with its markers as tokens named
 * after the marker (`SourceMarkup`), so an answer that orders its markers
 * differently compares the same.
 */
final class OriginalMarkup {

	/**
	 * Create the markup of an original.
	 *
	 * @param array<string,array<string,mixed>> $allowed  What `wp_kses()` may keep: the original's elements WordPress allows in posts, each with those of its attributes WordPress allows there, never an `on…`, `data-…` or `style` one.
	 * @param array<string,string>              $tags     The original's start tags by what makes two of them the same (`SourceMarkup::key()`): each as written, read whole; a `textarea` or `title` as `SourceMarkup` writes it.
	 * @param array<string,true>                $names    The elements the original renders, in lower case.
	 * @param array<string,string>              $code     The original's elements whose content is no markup (`script`, `style`, `iframe`, `noscript` and the like), each whole as written, by what makes two of them the same (`SourceMarkup::code_key()`).
	 * @param array<string,true>                $code_tags The start tags of those elements (`SourceMarkup::key()`).
	 * @param array<string,true>                $pieces   The original's `<` right before a marker, up to the next `>`, as in `<%2$s>`.
	 * @param bool                              $comments Whether the original has a comment, or something a browser reads as one.
	 * @param array<string,int>                 $open     The elements the original leaves open, by name, as `SourceMarkup` counts them.
	 * @param array<string,int>                 $stray    The end tags of the original that close none of its elements, by name.
	 * @param list<string>|null                 $crumbs   Where a browser stands after the original (`SourceMarkup::rendered()`); null when the HTML API cannot tell.
	 * @param array<string,true>                $marked   The markers the original has in attribute values, each as element, attribute and token, split by NUL.
	 * @param array{0:string,1:string}          $chars    The characters its tokens start and end with.
	 * @param string                            $quote    The quotation mark a tag written anew puts around its values: `"` when the original has one, else `'` when it has that, else none, so the rule for quotation marks (`SourceMarkup::refuses()`) reads it as the original.
	 */
	private function __construct(
		public readonly array $allowed,
		public readonly array $tags,
		public readonly array $names,
		public readonly array $code,
		public readonly array $code_tags,
		public readonly array $pieces,
		public readonly bool $comments,
		public readonly array $open,
		public readonly array $stray,
		public readonly ?array $crumbs,
		public readonly array $marked,
		public readonly array $chars,
		public readonly string $quote
	) {
	}

	/**
	 * The markup of an original's part.
	 *
	 * @param string                   $original The original's text, its markers as tokens.
	 * @param array{0:string,1:string} $chars    The characters its tokens start and end with.
	 * @return self
	 * @throws \UnexpectedValueException When a pattern fails, so nothing is kept.
	 */
	public static function of( string $original, array $chars ): self {
		$post     = wp_kses_allowed_html( 'post' );
		$allowed  = array();
		$tags     = array();
		$names    = array();
		$code     = array();
		$tags_of  = array();
		$pieces   = array();
		$comments = false;
		$open     = array();
		$stray    = array();
		$marked   = array();
		$quote    = str_contains( $original, '"' ) ? '"' : ( str_contains( $original, "'" ) ? "'" : '' );
		$read     = SourceMarkup::rendered( $original );
		$reader   = new MarkupReader( $original );
		$at       = 0;

		while ( $reader->next_token() ) {
			[ $start, $length ] = $reader->span();

			if ( $start < $at ) {
				// Inside a `noscript`, which a browser reads as text; what a token running past its end hides is not counted.
				$at = max( $at, $start + $length );
				continue;
			}

			$at   = $start + $length;
			$type = (string) $reader->get_token_type();

			if ( '#text' === $type ) {
				SourceMarkup::pieces_of( substr( $original, $start, $length ), $chars[0], $pieces );
				continue;
			}

			if ( '#tag' !== $type ) {
				$comments = true;
				continue;
			}

			$name = strtolower( (string) $reader->get_tag() );

			if ( $reader->is_tag_closer() ) {
				if ( ( $open[ $name ] ?? 0 ) > 0 ) {
					--$open[ $name ];
				} else {
					$stray[ $name ] = ( $stray[ $name ] ?? 0 ) + 1;
				}

				continue;
			}

			$names[ $name ] = true;
			$attributes     = SourceMarkup::attributes( $reader );
			$rendered       = isset( $read['starts'][ $start ] );

			if ( 'plaintext' === $name ) {
				// A browser reads all that follows as text.
				break;
			}

			if ( 'noscript' === $name ) {
				$end    = SourceMarkup::raw_end( $original, $at, $name ) ?? strlen( $original );
				$region = substr( $original, $start, $end - $start );
				$at     = $end;

				if ( $rendered ) {
					$code[ SourceMarkup::code_key( $name, array(), $region ) ] = $region;
					$tags_of[ SourceMarkup::key( $name, $attributes ) ]        = true;
				}
				continue;
			}

			if ( SourceMarkup::is_raw_text( $name ) ) {
				if ( $rendered ) {
					$code[ SourceMarkup::code_key( $name, $attributes, (string) $reader->get_modifiable_text() ) ] = substr( $original, $start, $length );
					$tags_of[ SourceMarkup::key( $name, $attributes ) ] = true;
				}
				continue;
			}

			if ( SourceMarkup::stays_open( $name, $reader->has_self_closing_flag(), ( $open['svg'] ?? 0 ) + ( $open['math'] ?? 0 ) > 0 ) ) {
				$open[ $name ] = ( $open[ $name ] ?? 0 ) + 1;
			}

			if ( ! $rendered ) {
				// A tag a browser ignores, or one in a `template`, whose content a page never runs, is no markup of the original.
				continue;
			}

			foreach ( SourceMarkup::markers_in( $attributes, $chars ) as $attribute => $tokens ) {
				foreach ( $tokens as $token ) {
					$marked[ $name . "\0" . $attribute . "\0" . $token ] = true;
				}
			}

			// A `textarea` or `title` is one token with its content, which is text; its start tag is kept as written anew.
			$tags[ SourceMarkup::key( $name, $attributes ) ] = SourceMarkup::is_text_content( $name ) ? SourceMarkup::rebuilt( $name, $attributes, $quote ) : substr( $original, $start, $length );

			if ( ! is_array( $post[ $name ] ?? null ) ) {
				// An element WordPress does not allow in posts by itself gets in only as the original has it.
				continue;
			}

			$kept = $allowed[ $name ] ?? array();

			foreach ( array_keys( $attributes ) as $attribute ) {
				$attribute = (string) $attribute;

				// Event handlers, data the page's scripts may read, styles, and what posts may not carry get in only as the original has them.
				if ( ! SourceMarkup::is_bound( $attribute ) && isset( $post[ $name ][ $attribute ] ) ) {
					$kept[ $attribute ] = $post[ $name ][ $attribute ];
				}
			}

			$allowed[ $name ] = $kept;
		}//end while

		$open = array_filter( $open );
		ksort( $open );

		return new self( $allowed, $tags, $names, $code, $tags_of, $pieces, $comments, $open, $stray, $read['crumbs'], $marked, $chars, $quote );
	}
}
