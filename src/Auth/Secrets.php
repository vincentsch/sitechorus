<?php
/**
 * Tokens and codes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * Makes opaque tokens and codes and hashes them for storage. A token is 32
 * random bytes in base64url with a prefix secret scanners recognise:
 * `sc_at_` for access tokens, `sc_rt_` for refresh tokens and `sc_pat_` for
 * personal access tokens. Only the SHA-256 hash is ever stored.
 */
final class Secrets {

	public const ACCESS_PREFIX   = 'sc_at_';
	public const REFRESH_PREFIX  = 'sc_rt_';
	public const PERSONAL_PREFIX = 'sc_pat_';

	/**
	 * A new token or code.
	 *
	 * @param string $prefix Prefix, empty for codes.
	 * @return string
	 */
	public static function generate( string $prefix = '' ): string {
		return $prefix . self::base64url( random_bytes( 32 ) );
	}

	/**
	 * The stored form of a token or code.
	 *
	 * @param string $secret Token or code.
	 * @return string Hex SHA-256 hash.
	 */
	public static function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/**
	 * Whether a value has the shape of one of SiteChorus's tokens.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_token( string $value ): bool {
		return 1 === preg_match( '/^sc_(?:at|rt|pat)_[A-Za-z0-9_-]{43}$/', $value );
	}

	/**
	 * The kind of token a prefix stands for, null for anything else.
	 *
	 * @param string $token Token.
	 * @return string|null `access`, `refresh` or `personal`.
	 */
	public static function kind( string $token ): ?string {
		if ( ! self::is_token( $token ) ) {
			return null;
		}

		return match ( true ) {
			str_starts_with( $token, self::ACCESS_PREFIX ) => StoredToken::KIND_ACCESS,
			str_starts_with( $token, self::REFRESH_PREFIX ) => StoredToken::KIND_REFRESH,
			default => StoredToken::KIND_PERSONAL,
		};
	}

	/**
	 * Bytes in base64url without padding.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Token encoding, not obfuscation.
	}
}
