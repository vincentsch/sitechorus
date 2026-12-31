<?php
/**
 * Proof Key for Code Exchange.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * PKCE (RFC 7636) with the S256 method only: the challenge is the base64url
 * SHA-256 hash of the verifier.
 */
final class Pkce {

	public const METHOD = 'S256';

	/**
	 * Whether a verifier has the allowed length and characters.
	 *
	 * @param string $verifier Code verifier.
	 * @return bool
	 */
	public static function is_valid_verifier( string $verifier ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier );
	}

	/**
	 * Whether a challenge has the shape of an S256 challenge.
	 *
	 * @param string $challenge Code challenge.
	 * @return bool
	 */
	public static function is_valid_challenge( string $challenge ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $challenge );
	}

	/**
	 * The S256 challenge of a verifier.
	 *
	 * @param string $verifier Code verifier.
	 * @return string
	 */
	public static function challenge( string $verifier ): string {
		return Secrets::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Whether a verifier belongs to a challenge.
	 *
	 * @param string $verifier  Code verifier.
	 * @param string $challenge Stored code challenge.
	 * @return bool
	 */
	public static function verify( string $verifier, string $challenge ): bool {
		return self::is_valid_verifier( $verifier ) && self::is_valid_challenge( $challenge ) && hash_equals( $challenge, self::challenge( $verifier ) );
	}
}
