<?php
/**
 * Secrets at rest.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Security;

use SodiumException;

/**
 * Seals secrets (tokens and keys of translation services) before they are
 * stored, and opens them again. Each value gets its own random nonce and
 * is sealed with `sodium_crypto_secretbox`; the key is derived from the
 * site's `auth` and `secure_auth` salts and a fixed context string, so a
 * database dump alone does not reveal the secrets.
 *
 * `open()` answers null for a value it cannot read (the salts changed, the
 * value is damaged or was never sealed here), never an exception, so the
 * caller can tell the person to connect again.
 */
final class SecretBox {

	/**
	 * Marks the format of a sealed value.
	 */
	private const PREFIX = 'sb1:';

	/**
	 * Separates this key from every other use of the salts.
	 */
	private const CONTEXT = 'sitechorus|secret-box|v1';

	/**
	 * Encryption key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Create the box.
	 *
	 * @param string|null $key Raw key of SODIUM_CRYPTO_SECRETBOX_KEYBYTES bytes; the site's key when null.
	 */
	public function __construct( ?string $key = null ) {
		$this->key = $key ?? self::site_key();
	}

	/**
	 * The key derived from the site's salts.
	 *
	 * @return string
	 */
	public static function site_key(): string {
		return sodium_crypto_generichash( self::CONTEXT . '|' . wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Seal a secret.
	 *
	 * @param string $secret Secret.
	 * @return string Printable sealed value.
	 */
	public function seal( string $secret ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores binary ciphertext as text.
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, $this->key ) );
	}

	/**
	 * Open a sealed secret.
	 *
	 * @param string $sealed Sealed value.
	 * @return string|null The secret, or null when the value cannot be read.
	 */
	public function open( string $sealed ): ?string {
		if ( ! str_starts_with( $sealed, self::PREFIX ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads the stored ciphertext.
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true );

		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}

		try {
			$secret = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key );
		} catch ( SodiumException ) {
			return null;
		}

		return false === $secret ? null : $secret;
	}
}
