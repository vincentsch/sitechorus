<?php
/**
 * Gettext calls in JavaScript files.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * Finds `@wordpress/i18n` calls in JavaScript, as written (`__( 'Text',
 * 'domain' )`) and as bundlers leave them (`(0,o.__)("Text","domain")`,
 * `wp.i18n.__(…)`): `__`, `_x`, `_n` and `_nx`. Arguments are read with a
 * small scanner that knows strings, comments and brackets; the text,
 * plural, context and text domain must be one string literal each
 * (template literals without `${}` count), so texts built at runtime are
 * skipped. The file is only read, never run.
 */
final class JsCalls {

	/**
	 * Argument positions per function.
	 *
	 * @var array<string,array{text:int,plural:int|null,context:int|null,domain:int}>
	 */
	private const FUNCTIONS = array(
		'__'  => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'_x'  => array(
			'text'    => 0,
			'plural'  => null,
			'context' => 1,
			'domain'  => 2,
		),
		'_n'  => array(
			'text'    => 0,
			'plural'  => 1,
			'context' => null,
			'domain'  => 3,
		),
		'_nx' => array(
			'text'    => 0,
			'plural'  => 1,
			'context' => 3,
			'domain'  => 4,
		),
	);

	/**
	 * A call's name, possibly wrapped by a bundler, up to its opening parenthesis.
	 */
	private const CALL = '/(?<![A-Za-z0-9_$])(__|_x|_nx|_n)\s*\)?\s*\(/';

	/**
	 * The texts of a JavaScript source.
	 *
	 * @param string $code JavaScript source.
	 * @return list<FoundText>
	 */
	public static function find( string $code ): array {
		if ( 0 === preg_match_all( self::CALL, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$texts = array();

		foreach ( $matches as $match ) {
			$name      = $match[1][0];
			$open      = $match[0][1] + strlen( $match[0][0] ) - 1;
			$arguments = self::arguments( $code, $open );
			$text      = self::text( $name, $arguments );

			if ( null !== $text ) {
				$texts[] = $text;
			}
		}

		return $texts;
	}

	/**
	 * The arguments of a call from its opening parenthesis: each a string
	 * literal's text, or null when it is anything else.
	 *
	 * @param string $code JavaScript source.
	 * @param int    $open Offset of `(`.
	 * @return list<string|null>
	 */
	private static function arguments( string $code, int $open ): array {
		$arguments = array();
		$literal   = null;
		$other     = false;
		$depth     = 0;
		$length    = strlen( $code );

		for ( $i = $open; $i < $length; $i++ ) {
			$char = $code[ $i ];

			if ( '/' === $char && '/' === ( $code[ $i + 1 ] ?? '' ) ) {
				$end = strpos( $code, "\n", $i );
				$i   = false === $end ? $length : $end;
				continue;
			}

			if ( '/' === $char && '*' === ( $code[ $i + 1 ] ?? '' ) ) {
				$end = strpos( $code, '*/', $i + 2 );
				$i   = false === $end ? $length : $end + 1;
				continue;
			}

			if ( '"' === $char || "'" === $char || '`' === $char ) {
				$end   = self::string_end( $code, $i );
				$value = self::decode( substr( $code, $i + 1, $end - $i - 1 ), $char );

				if ( 1 === $depth ) {
					if ( null === $literal && ! $other && null !== $value ) {
						$literal = $value;
					} else {
						$other = true;
					}
				}

				$i = $end;
				continue;
			}

			if ( '(' === $char || '[' === $char || '{' === $char ) {
				++$depth;

				if ( $depth > 1 ) {
					$other = true;
				}

				continue;
			}

			if ( ')' === $char || ']' === $char || '}' === $char ) {
				--$depth;

				if ( 0 === $depth ) {
					$arguments[] = $other ? null : $literal;
					break;
				}

				continue;
			}

			if ( 1 === $depth && ',' === $char ) {
				$arguments[] = $other ? null : $literal;
				$literal     = null;
				$other       = false;
				continue;
			}

			if ( 1 === $depth && ! ctype_space( $char ) ) {
				$other = true;
			}
		}//end for

		return $arguments;
	}

	/**
	 * Offset of the quote that ends a string starting at an offset.
	 *
	 * @param string $code  Source.
	 * @param int    $start Offset of the opening quote.
	 * @return int
	 */
	private static function string_end( string $code, int $start ): int {
		$quote  = $code[ $start ];
		$length = strlen( $code );

		for ( $i = $start + 1; $i < $length; $i++ ) {
			if ( '\\' === $code[ $i ] ) {
				++$i;
				continue;
			}

			if ( $quote === $code[ $i ] ) {
				return $i;
			}
		}

		return $length;
	}

	/**
	 * A string literal's text: JavaScript's escapes decoded; null for a
	 * template literal with a placeholder.
	 *
	 * @param string $body  The literal between its quotes.
	 * @param string $quote The quote.
	 * @return string|null
	 */
	private static function decode( string $body, string $quote ): ?string {
		if ( '`' === $quote && str_contains( $body, '${' ) ) {
			return null;
		}

		$decoded = preg_replace_callback(
			'/\\\\(u\{[0-9a-fA-F]+\}|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2}|\r\n|.)/s',
			static function ( array $found ): string {
				$escape = $found[1];

				if ( ( 'u' === $escape[0] || 'x' === $escape[0] ) && strlen( $escape ) > 1 ) {
					return self::character( (int) hexdec( trim( substr( $escape, 1 ), '{}' ) ) );
				}

				return match ( $escape ) {
					'n' => "\n",
					't' => "\t",
					'r' => "\r",
					'b' => "\x08",
					'f' => "\f",
					'v' => "\v",
					'0' => "\0",
					"\n", "\r\n" => '',
					default => $escape,
				};
			},
			$body
		);

		return is_string( $decoded ) ? $decoded : null;
	}

	/**
	 * The UTF-8 character of a code point; empty for one that is not valid.
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	private static function character( int $code ): string {
		if ( $code < 1 || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ) {
			return '';
		}

		return html_entity_decode( '&#' . $code . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The text of a call, when its texts and domain are literal.
	 *
	 * @param string $name      Function.
	 * @param array  $arguments Arguments.
	 * @phpstan-param list<string|null> $arguments
	 * @return FoundText|null
	 */
	private static function text( string $name, array $arguments ): ?FoundText {
		$positions = self::FUNCTIONS[ $name ];
		$text      = $arguments[ $positions['text'] ] ?? null;
		$domain    = $arguments[ $positions['domain'] ] ?? null;
		$plural    = null === $positions['plural'] ? '' : ( $arguments[ $positions['plural'] ] ?? null );
		$context   = null === $positions['context'] ? '' : ( $arguments[ $positions['context'] ] ?? null );

		if ( null === $text || null === $domain || null === $plural || null === $context || '' === $text || '' === $domain || 'default' === $domain ) {
			return null;
		}

		return new FoundText( $domain, $text, $context, null === $positions['plural'] ? null : $plural );
	}
}
