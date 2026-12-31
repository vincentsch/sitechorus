<?php
/**
 * Stores the editions document.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

/**
 * Reads and writes the editions document: one small, autoloaded option
 * holding versioned JSON.
 */
final class EditionsStore {

	public const OPTION = 'sitechorus_editions';

	/**
	 * Version of the stored document format.
	 */
	public const DOCUMENT_VERSION = 1;

	/**
	 * Last raw value decoded, to skip decoding the same JSON twice.
	 *
	 * @var string|null
	 */
	private static ?string $cached_raw = null;

	/**
	 * Document decoded from the last raw value.
	 *
	 * @var EditionsDocument|null
	 */
	private static ?EditionsDocument $cached_document = null;

	/**
	 * The stored document, or null when none is stored or it is unreadable.
	 *
	 * @return EditionsDocument|null
	 */
	public function load(): ?EditionsDocument {
		$raw = get_option( self::OPTION, '' );

		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}

		if ( $raw !== self::$cached_raw ) {
			self::$cached_raw      = $raw;
			self::$cached_document = self::decode( $raw );
		}

		return self::$cached_document;
	}

	/**
	 * The stored document as the database holds it now, read past the
	 * option cache, which in a long WP-Cron process can be minutes old;
	 * null when none is stored or it is unreadable. For a step that must not
	 * act on a language list another request has changed since.
	 *
	 * @return EditionsDocument|null
	 */
	public function load_stored(): ?EditionsDocument {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past the option cache on purpose; one small row.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::OPTION ) );
		$raw = is_string( $raw ) ? maybe_unserialize( $raw ) : null;

		return is_string( $raw ) && '' !== $raw ? self::decode( $raw ) : null;
	}

	/**
	 * Store a document.
	 *
	 * @param EditionsDocument $document Document.
	 */
	public function save( EditionsDocument $document ): void {
		update_option( self::OPTION, self::encode( $document ), true );
	}

	/**
	 * Encode a document as versioned JSON.
	 *
	 * @param EditionsDocument $document Document.
	 * @return string
	 */
	public static function encode( EditionsDocument $document ): string {
		return (string) wp_json_encode( array( 'version' => self::DOCUMENT_VERSION ) + $document->to_array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Decode a stored document.
	 *
	 * @param string $raw Stored JSON.
	 * @return EditionsDocument|null Null when the value is not an editions document.
	 */
	public static function decode( string $raw ): ?EditionsDocument {
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) || ! is_int( $data['version'] ?? null ) || ! is_string( $data['main_edition'] ?? null ) || ! is_array( $data['editions'] ?? null ) ) {
			return null;
		}

		$editions = array();

		foreach ( $data['editions'] as $edition ) {
			if ( is_array( $edition ) && is_string( $edition['id'] ?? null ) ) {
				$editions[] = Edition::from_array( $edition );
			}
		}

		if ( array() === $editions ) {
			return null;
		}

		return new EditionsDocument( $data['main_edition'], $editions );
	}
}
