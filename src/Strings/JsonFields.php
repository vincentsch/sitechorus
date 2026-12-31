<?php
/**
 * Translatable fields of block.json and theme.json.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

/**
 * The texts in a `block.json` or `theme.json`, found the way WordPress
 * translates them: by its i18n schema (`block-i18n.json`,
 * `theme-i18n.json`), where each translatable field names its gettext
 * context ("block title", "Color name"). `*` in an object of the schema
 * stands for every key.
 */
final class JsonFields {

	/**
	 * WordPress's schema for `block.json`.
	 */
	public const BLOCK_SCHEMA = 'block-i18n.json';

	/**
	 * WordPress's schema for `theme.json`.
	 */
	public const THEME_SCHEMA = 'theme-i18n.json';

	/**
	 * The texts of a decoded JSON file.
	 *
	 * @param mixed  $data   Decoded file (associative arrays).
	 * @param mixed  $schema Decoded i18n schema (associative arrays).
	 * @param string $domain Text domain.
	 * @return list<FoundText>
	 */
	public static function find( mixed $data, mixed $schema, string $domain ): array {
		$texts = array();
		self::walk( $schema, $data, $domain, $texts );

		return $texts;
	}

	/**
	 * A schema of WordPress, decoded; empty when it is missing.
	 *
	 * @param string $name `block-i18n.json` or `theme-i18n.json`.
	 * @return array<mixed>
	 */
	public static function schema( string $name ): array {
		$file = ABSPATH . 'wp-includes/' . $name;

		if ( ! is_readable( $file ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of WordPress itself.
		$decoded = json_decode( (string) file_get_contents( $file ), true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Walk the schema and the data together.
	 *
	 * @param mixed  $schema Schema node.
	 * @param mixed  $data   Data node.
	 * @param string $domain Text domain.
	 * @param array  $texts  Texts, extended.
	 * @phpstan-param list<FoundText> $texts
	 */
	private static function walk( mixed $schema, mixed $data, string $domain, array &$texts ): void {
		if ( is_string( $schema ) ) {
			if ( is_string( $data ) && '' !== $data ) {
				$texts[] = new FoundText( $domain, $data, $schema );
			}
			return;
		}

		if ( ! is_array( $schema ) || ! is_array( $data ) ) {
			return;
		}

		if ( array_is_list( $schema ) ) {
			foreach ( $data as $value ) {
				self::walk( $schema[0] ?? null, $value, $domain, $texts );
			}
			return;
		}

		foreach ( $data as $key => $value ) {
			if ( array_key_exists( (string) $key, $schema ) ) {
				self::walk( $schema[ (string) $key ], $value, $domain, $texts );
			} elseif ( array_key_exists( '*', $schema ) ) {
				self::walk( $schema['*'], $value, $domain, $texts );
			}
		}
	}
}
