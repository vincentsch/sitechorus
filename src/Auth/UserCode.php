<?php
/**
 * User codes of the device flow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * The short code a person compares and types on the approval screen, such
 * as `WDJB-MJHT`: eight consonants (no vowels, so no words form), shown in
 * two groups. Case, spaces and dashes do not matter when it is typed.
 */
final class UserCode {

	public const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';
	public const LENGTH   = 8;

	/**
	 * A new code, already formatted.
	 *
	 * @return string
	 */
	public static function generate(): string {
		$code = '';

		for ( $i = 0; $i < self::LENGTH; $i++ ) {
			$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
		}

		return self::format( $code );
	}

	/**
	 * A typed code in its normalized form, empty when it cannot be a code.
	 *
	 * @param string $input Typed code.
	 * @return string
	 */
	public static function normalize( string $input ): string {
		$code = strtoupper( (string) preg_replace( '/[\s-]+/', '', $input ) );

		return 1 === preg_match( '/^[' . self::ALPHABET . ']{' . self::LENGTH . '}$/', $code ) ? $code : '';
	}

	/**
	 * A normalized code in two groups.
	 *
	 * @param string $code Normalized code.
	 * @return string
	 */
	public static function format( string $code ): string {
		return substr( $code, 0, 4 ) . '-' . substr( $code, 4 );
	}

	/**
	 * The stored form of a code.
	 *
	 * @param string $code Code, typed or formatted.
	 * @return string
	 */
	public static function hash( string $code ): string {
		return hash( 'sha256', 'user_code:' . self::normalize( $code ) );
	}
}
