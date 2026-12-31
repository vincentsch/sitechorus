<?php
/**
 * Gettext calls in PHP files.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * Finds WordPress's gettext calls in PHP source with `token_get_all()`,
 * without running anything: `__`, `_e`, `_x`, `_ex`, `_n`, `_nx`,
 * `esc_html__`, `esc_attr__`, `esc_html_e`, `esc_attr_e`, `esc_html_x`
 * and `esc_attr_x`. The text, plural, context and text domain must be
 * literal strings; calls built at runtime (variables, concatenation,
 * constants) are skipped, and so are calls without a text domain, whose
 * texts are WordPress's own.
 */
final class PhpCalls {

	/**
	 * Argument positions per function: the text, the plural, the context
	 * and the text domain (null where the function has none).
	 *
	 * @var array<string,array{text:int,plural:int|null,context:int|null,domain:int}>
	 */
	private const FUNCTIONS = array(
		'__'         => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'_e'         => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'esc_html__' => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'esc_attr__' => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'esc_html_e' => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'esc_attr_e' => array(
			'text'    => 0,
			'plural'  => null,
			'context' => null,
			'domain'  => 1,
		),
		'_x'         => array(
			'text'    => 0,
			'plural'  => null,
			'context' => 1,
			'domain'  => 2,
		),
		'_ex'        => array(
			'text'    => 0,
			'plural'  => null,
			'context' => 1,
			'domain'  => 2,
		),
		'esc_html_x' => array(
			'text'    => 0,
			'plural'  => null,
			'context' => 1,
			'domain'  => 2,
		),
		'esc_attr_x' => array(
			'text'    => 0,
			'plural'  => null,
			'context' => 1,
			'domain'  => 2,
		),
		'_n'         => array(
			'text'    => 0,
			'plural'  => 1,
			'context' => null,
			'domain'  => 3,
		),
		'_nx'        => array(
			'text'    => 0,
			'plural'  => 1,
			'context' => 3,
			'domain'  => 4,
		),
	);

	/**
	 * Tokens before a name that make it a method, a declaration or a class.
	 */
	private const NOT_A_CALL = array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST );

	/**
	 * The texts of a PHP source.
	 *
	 * @param string $code PHP source.
	 * @return list<FoundText>
	 */
	public static function find( string $code ): array {
		try {
			$tokens = token_get_all( $code );
		} catch ( \ParseError $error ) {
			return array();
		}

		$tokens = array_values(
			array_filter(
				$tokens,
				static fn ( mixed $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);

		$texts = array();
		$count = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$name = self::function_name( $tokens[ $i ] );

			if ( null === $name || '(' !== ( $tokens[ $i + 1 ] ?? null ) ) {
				continue;
			}

			$previous = $tokens[ $i - 1 ] ?? null;

			if ( is_array( $previous ) && in_array( $previous[0], self::NOT_A_CALL, true ) ) {
				continue;
			}

			$arguments = self::arguments( $tokens, $i + 1 );
			$text      = self::text( $name, $arguments );

			if ( null !== $text ) {
				$texts[] = $text;
			}
		}//end for

		return $texts;
	}

	/**
	 * The gettext function a token names, or null.
	 *
	 * @param mixed $token Token.
	 * @return string|null
	 */
	private static function function_name( mixed $token ): ?string {
		if ( ! is_array( $token ) ) {
			return null;
		}

		$name = match ( $token[0] ) {
			T_STRING => $token[1],
			T_NAME_FULLY_QUALIFIED => ltrim( $token[1], '\\' ),
			default => null,
		};

		return null !== $name && isset( self::FUNCTIONS[ $name ] ) ? $name : null;
	}

	/**
	 * The arguments of a call starting at its opening parenthesis: each a
	 * literal string, or null when it is anything else.
	 *
	 * @param array $tokens Tokens without whitespace and comments.
	 * @phpstan-param list<mixed> $tokens
	 * @param int   $open   Index of `(`.
	 * @return list<string|null>
	 */
	private static function arguments( array $tokens, int $open ): array {
		$arguments = array();
		$current   = array();
		$depth     = 0;
		$count     = count( $tokens );

		for ( $i = $open; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			$value = is_array( $token ) ? $token[1] : $token;

			if ( in_array( $value, array( '(', '[', '{' ), true ) || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;

				if ( 1 === $depth ) {
					continue;
				}
			} elseif ( in_array( $value, array( ')', ']', '}' ), true ) ) {
				--$depth;

				if ( 0 === $depth ) {
					$arguments[] = self::literal( $current );
					break;
				}
			} elseif ( ',' === $value && 1 === $depth ) {
				$arguments[] = self::literal( $current );
				$current     = array();
				continue;
			}

			$current[] = $token;
		}//end for

		return $arguments;
	}

	/**
	 * An argument's text when it is one literal string.
	 *
	 * @param array $tokens The argument's tokens.
	 * @phpstan-param list<mixed> $tokens
	 * @return string|null
	 */
	private static function literal( array $tokens ): ?string {
		if ( 1 !== count( $tokens ) || ! is_array( $tokens[0] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[0][0] ) {
			return null;
		}

		$raw   = $tokens[0][1];
		$quote = $raw[0];
		$body  = substr( $raw, 1, -1 );

		if ( "'" === $quote ) {
			return strtr(
				$body,
				array(
					'\\\\' => '\\',
					"\\'"  => "'",
				)
			);
		}

		// A double-quoted literal without variables: PHP's escapes.
		return stripcslashes( str_replace( '\\$', '$', $body ) );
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
