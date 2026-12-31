<?php
/**
 * Splits HTML into tokens with byte offsets.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync\Segmenters;

/**
 * A forgiving HTML tokenizer that records where every token starts and ends
 * instead of building a DOM, so nothing is ever re-serialized. Tag names are
 * lowercased; attribute values keep their byte ranges.
 *
 * @phpstan-type Attribute array{name:string,start:int,end:int,quoted:bool}
 * @phpstan-type Token array{type:string,start:int,end:int,name:string,attributes:list<Attribute>,self_closing:bool}
 */
final class HtmlTokenizer {

	/**
	 * Elements whose content is raw text, never markup.
	 */
	public const RAW_TEXT = array( 'script', 'style', 'textarea', 'title', 'xmp', 'noembed', 'noframes' );

	/**
	 * Tokens of a range of a text.
	 *
	 * Token types: `text`, `start`, `end`, `comment` (also doctype, CDATA and
	 * processing instructions) and `raw` (the content of a raw-text element).
	 *
	 * @param string $html  Text.
	 * @param int    $start Start offset.
	 * @param int    $end   End offset.
	 * @return list<Token>
	 */
	public static function tokenize( string $html, int $start, int $end ): array {
		$tokens = array();
		$offset = $start;
		$text   = $start;

		while ( $offset < $end ) {
			$open = strpos( $html, '<', $offset );

			if ( false === $open || $open >= $end ) {
				break;
			}

			$token = self::markup_at( $html, $open, $end );

			if ( null === $token ) {
				$offset = $open + 1;
				continue;
			}

			if ( $open > $text ) {
				$tokens[] = self::token( 'text', $text, $open );
			}

			$tokens[] = $token;
			$offset   = $token['end'];
			$text     = $offset;

			if ( 'start' === $token['type'] && ! $token['self_closing'] && in_array( $token['name'], self::RAW_TEXT, true ) ) {
				$close = self::raw_text_end( $html, $token['name'], $offset, $end );

				if ( $close > $offset ) {
					$tokens[] = self::token( 'raw', $offset, $close );
				}

				$offset = $close;
				$text   = $close;
			}
		}//end while

		if ( $end > $text ) {
			$tokens[] = self::token( 'text', $text, $end );
		}

		return $tokens;
	}

	/**
	 * The markup token starting at a `<`, or null when the `<` is text.
	 *
	 * @param string $html Text.
	 * @param int    $open Offset of `<`.
	 * @param int    $end  End offset.
	 * @return Token|null
	 */
	private static function markup_at( string $html, int $open, int $end ): ?array {
		if ( substr( $html, $open, 4 ) === '<!--' ) {
			$close = strpos( $html, '-->', $open + 4 );
			$stop  = false === $close || $close + 3 > $end ? $end : $close + 3;

			return self::token( 'comment', $open, $stop );
		}

		$next = $html[ $open + 1 ] ?? '';

		if ( '!' === $next || '?' === $next ) {
			$close = strpos( $html, '>', $open + 2 );
			$stop  = false === $close || $close + 1 > $end ? $end : $close + 1;

			return self::token( 'comment', $open, $stop );
		}

		if ( '/' === $next ) {
			if ( 1 !== preg_match( '/\G<\/([A-Za-z][A-Za-z0-9:-]*)[^>]*>/', $html, $match, 0, $open ) || $open + strlen( $match[0] ) > $end ) {
				return null;
			}

			return self::token( 'end', $open, $open + strlen( $match[0] ), strtolower( $match[1] ) );
		}

		if ( 1 !== preg_match( '/\G<([A-Za-z][A-Za-z0-9:-]*)/', $html, $match, 0, $open ) ) {
			return null;
		}

		$name       = strtolower( $match[1] );
		$offset     = $open + strlen( $match[0] );
		$attributes = array();

		while ( 1 === preg_match( '/\G[\s\/]*([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $html, $attribute, PREG_OFFSET_CAPTURE, $offset ) ) {
			if ( $offset + strlen( $attribute[0][0] ) > $end ) {
				return null;
			}

			foreach ( array( 2, 3, 4 ) as $group ) {
				if ( isset( $attribute[ $group ] ) && -1 !== $attribute[ $group ][1] ) {
					$attributes[] = array(
						'name'   => strtolower( $attribute[1][0] ),
						'start'  => $attribute[ $group ][1],
						'end'    => $attribute[ $group ][1] + strlen( $attribute[ $group ][0] ),
						'quoted' => 4 !== $group,
					);
					break;
				}
			}

			$offset += strlen( $attribute[0][0] );
		}

		if ( 1 !== preg_match( '/\G\s*(\/?)>/', $html, $close, 0, $offset ) || $offset + strlen( $close[0] ) > $end ) {
			return null;
		}

		$token                 = self::token( 'start', $open, $offset + strlen( $close[0] ), $name );
		$token['attributes']   = $attributes;
		$token['self_closing'] = '/' === $close[1];

		return $token;
	}

	/**
	 * Where the closing tag of a raw-text element starts, or the end.
	 *
	 * @param string $html   Text.
	 * @param string $name   Element name.
	 * @param int    $offset Where its content starts.
	 * @param int    $end    End offset.
	 * @return int
	 */
	private static function raw_text_end( string $html, string $name, int $offset, int $end ): int {
		if ( 1 === preg_match( '/<\/' . preg_quote( $name, '/' ) . '[\s>\/]/i', $html, $match, PREG_OFFSET_CAPTURE, $offset ) && $match[0][1] < $end ) {
			return (int) $match[0][1];
		}

		return $end;
	}

	/**
	 * A token.
	 *
	 * @param string $type  Type.
	 * @param int    $start Start offset.
	 * @param int    $end   End offset.
	 * @param string $name  Element name.
	 * @return Token
	 */
	private static function token( string $type, int $start, int $end, string $name = '' ): array {
		return array(
			'type'         => $type,
			'start'        => $start,
			'end'          => $end,
			'name'         => $name,
			'attributes'   => array(),
			'self_closing' => false,
		);
	}
}
