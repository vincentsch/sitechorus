<?php
/**
 * Finds content that is never translated.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Finds protected content inside text: shortcodes (with their enclosed
 * content, unless the shortcode is translatable), URLs and email addresses.
 * Protected content becomes a self-closing placeholder in a segment.
 *
 * @phpstan-type Shortcode array{start:int,end:int,tag:string,translatable:bool,inner_start:int,inner_end:int}
 */
final class Protection {

	/**
	 * Shortcodes whose enclosed content is translated by default: WordPress's
	 * own image captions.
	 */
	public const DEFAULT_TRANSLATABLE_SHORTCODES = array( 'caption', 'wp_caption' );

	/**
	 * URLs and email addresses.
	 */
	private const ADDRESS = '~(?:\b(?:https?|ftp)://|\bwww\.)[^\s<>"\'\[\]{}|\\\\^`]+|\b(?:mailto:)?[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}\b~';

	/**
	 * Shortcode tag names WordPress knows.
	 *
	 * @var array<string,true>
	 */
	private array $registered;

	/**
	 * Shortcodes whose enclosed content is translated.
	 *
	 * @var array<string,true>
	 */
	private array $translatable;

	/**
	 * Create the rules.
	 *
	 * @param array $registered   Registered shortcode tags.
	 * @param array $translatable Shortcodes whose enclosed content is translated.
	 * @phpstan-param list<string> $registered
	 * @phpstan-param list<string> $translatable
	 */
	public function __construct( array $registered = array(), array $translatable = self::DEFAULT_TRANSLATABLE_SHORTCODES ) {
		$this->registered   = array_fill_keys( $registered, true );
		$this->translatable = array_fill_keys( $translatable, true );
	}

	/**
	 * The rules of this site: WordPress's registered shortcodes, and the
	 * translatable ones after the `sitechorus_translatable_shortcodes` filter.
	 *
	 * @return self
	 */
	public static function for_site(): self {
		global $shortcode_tags;

		$registered = is_array( $shortcode_tags ) ? array_map( 'strval', array_keys( $shortcode_tags ) ) : array();

		/**
		 * Filters the shortcodes whose enclosed content is translated. Every
		 * other shortcode is kept exactly as it is, with its enclosed content.
		 *
		 * @param array $shortcodes Shortcode tags. Default `caption` and `wp_caption`.
		 * @phpstan-param list<string> $shortcodes
		 */
		$translatable = apply_filters( 'sitechorus_translatable_shortcodes', self::DEFAULT_TRANSLATABLE_SHORTCODES );

		return new self(
			$registered,
			is_array( $translatable ) ? array_values( array_filter( $translatable, 'is_string' ) ) : self::DEFAULT_TRANSLATABLE_SHORTCODES
		);
	}

	/**
	 * Shortcodes in a range of a text, outermost first, without overlaps. A
	 * bracketed word counts as a shortcode when WordPress knows the tag, or
	 * when it has attributes, closes itself or has a closing tag, so
	 * "[sic]" or "[1]" stay text.
	 *
	 * @param string $text  Text.
	 * @param int    $start Start offset.
	 * @param int    $end   End offset.
	 * @return list<Shortcode>
	 */
	public function shortcodes( string $text, int $start, int $end ): array {
		$found  = array();
		$offset = $start;

		while ( $offset < $end ) {
			$open = strpos( $text, '[', $offset );

			if ( false === $open || $open >= $end ) {
				break;
			}

			if ( 1 !== preg_match( '~\G\[(\[?)(/?)([A-Za-z][\w-]*)(\s[^\[\]]*?)?(/?)\](\]?)~', $text, $match, 0, $open ) || $open + strlen( $match[0] ) > $end ) {
				$offset = $open + 1;
				continue;
			}

			$length = strlen( $match[0] );

			// "[[tag]]" is the escaped, literal form.
			if ( '[' === $match[1] && ']' === $match[6] ) {
				$offset = $open + $length;
				continue;
			}

			$tag     = $match[3];
			$closing = '/' === $match[2];
			$self    = '/' === $match[5];
			$known   = isset( $this->registered[ $tag ] );
			$close   = $closing || $self ? false : $this->closing_tag( $text, $tag, $open + $length, $end );

			if ( ! $known && ! $self && false === $close && ( $closing || ! str_contains( $match[4], '=' ) ) ) {
				$offset = $open + 1;
				continue;
			}

			$tag_end = $open + $length - strlen( $match[6] ) - strlen( $match[1] );
			$first   = $open + strlen( $match[1] );

			if ( false !== $close ) {
				$found[] = array(
					'start'        => $first,
					'end'          => $close + strlen( '[/' . $tag . ']' ),
					'tag'          => $tag,
					'translatable' => isset( $this->translatable[ $tag ] ),
					'inner_start'  => $tag_end,
					'inner_end'    => $close,
				);
				$offset  = $close + strlen( '[/' . $tag . ']' );
				continue;
			}

			$found[] = array(
				'start'        => $first,
				'end'          => $tag_end,
				'tag'          => $tag,
				'translatable' => false,
				'inner_start'  => $tag_end,
				'inner_end'    => $tag_end,
			);
			$offset  = $tag_end;
		}//end while

		return $found;
	}

	/**
	 * URLs and email addresses in a range of a text, as byte ranges.
	 *
	 * @param string $text  Text.
	 * @param int    $start Start offset.
	 * @param int    $end   End offset.
	 * @return list<array{0:int,1:int}>
	 */
	public static function addresses( string $text, int $start, int $end ): array {
		$ranges = array();

		if ( $end <= $start || 1 !== preg_match( '/[\/@.]/', substr( $text, $start, $end - $start ) ) ) {
			return $ranges;
		}

		preg_match_all( self::ADDRESS, substr( $text, $start, $end - $start ), $matches, PREG_OFFSET_CAPTURE );

		foreach ( $matches[0] as $match ) {
			$value = self::trim_address( $match[0] );

			if ( '' !== $value ) {
				$ranges[] = array( $start + $match[1], $start + $match[1] + strlen( $value ) );
			}
		}

		return $ranges;
	}

	/**
	 * An address without punctuation that ends the sentence around it.
	 *
	 * @param string $address Matched address.
	 * @return string
	 */
	private static function trim_address( string $address ): string {
		$address = rtrim( $address, '.,;:!?\'"' );

		// A closing bracket belongs to the address only when it opens one too.
		while ( str_ends_with( $address, ')' ) && substr_count( $address, '(' ) < substr_count( $address, ')' ) ) {
			$address = rtrim( substr( $address, 0, -1 ), '.,;:!?' );
		}

		// An entity at the end (`&nbsp;`) is not part of the address.
		return (string) preg_replace( '/&[#A-Za-z0-9]+;?$/', '', $address );
	}

	/**
	 * Where the closing tag of a shortcode starts, or false.
	 *
	 * @param string $text   Text.
	 * @param string $tag    Tag name.
	 * @param int    $offset Where to look from.
	 * @param int    $end    Where to stop.
	 * @return int|false
	 */
	private function closing_tag( string $text, string $tag, int $offset, int $end ): int|false {
		$close = strpos( $text, '[/' . $tag . ']', $offset );

		return false !== $close && $close + strlen( $tag ) + 3 <= $end ? $close : false;
	}
}
