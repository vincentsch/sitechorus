<?php
/**
 * Stores the settings document.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Settings;

/**
 * Reads and writes the settings document: one small, autoloaded option
 * holding versioned JSON.
 */
final class SettingsStore {

	public const OPTION = 'sitechorus_settings';

	/**
	 * Version of the stored document format.
	 */
	public const DOCUMENT_VERSION = 1;

	/**
	 * Last stored value decoded, to skip decoding the same JSON again.
	 *
	 * @var string|null
	 */
	private static ?string $cached_raw = null;

	/**
	 * Settings decoded from the last stored value. Settings never change once
	 * made, so every reader shares them.
	 *
	 * @var Settings|null
	 */
	private static ?Settings $cached_settings = null;

	/**
	 * Current settings. Defaults when nothing is stored or the document is
	 * unreadable. Decoded once per stored value: a page asks for them once
	 * per link it makes. A new value, stored or put in place by a filter, is
	 * read at once.
	 *
	 * @return Settings
	 */
	public function get(): Settings {
		$stored = get_option( self::OPTION, '' );
		$raw    = is_string( $stored ) ? $stored : '';

		if ( null === self::$cached_settings || $raw !== self::$cached_raw ) {
			$document              = self::decode( $raw );
			self::$cached_settings = null === $document ? Settings::defaults() : Settings::from_array( $document['settings'] );
			self::$cached_raw      = $raw;
		}

		return self::$cached_settings;
	}

	/**
	 * Store settings.
	 *
	 * @param Settings $settings Settings to store.
	 */
	public function save( Settings $settings ): void {
		update_option( self::OPTION, self::encode( $settings ), true );
	}

	/**
	 * Create the settings document with defaults if it is missing or unreadable.
	 * Existing settings are kept as they are.
	 */
	public function ensure_exists(): void {
		if ( null === self::decode( get_option( self::OPTION, '' ) ) ) {
			$this->save( Settings::defaults() );
		}
	}

	/**
	 * Encode settings as a versioned JSON document.
	 *
	 * @param Settings $settings Settings.
	 * @return string
	 */
	public static function encode( Settings $settings ): string {
		return (string) wp_json_encode(
			array(
				'version'  => self::DOCUMENT_VERSION,
				'settings' => $settings->to_array(),
			)
		);
	}

	/**
	 * Decode a stored document.
	 *
	 * @param mixed $stored Stored option value.
	 * @return array{version:int,settings:array<mixed>}|null Null when the value is not a settings document.
	 */
	public static function decode( mixed $stored ): ?array {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		$document = json_decode( $stored, true );

		if ( ! is_array( $document ) || ! is_int( $document['version'] ?? null ) || ! is_array( $document['settings'] ?? null ) ) {
			return null;
		}

		return array(
			'version'  => $document['version'],
			'settings' => $document['settings'],
		);
	}
}
