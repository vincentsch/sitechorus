<?php
/**
 * The options whose text differs per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Options;

/**
 * Site texts: option values that read differently per edition. The core
 * ones are the site title (`blogname`) and the tagline (`blogdescription`).
 * Plugins add theirs with the filter `sitechorus_translatable_options`
 * (`array $options`), each entry `{ key, label }`, where `key` is an option
 * name, or an option name and a path into an array option separated by
 * slashes (`autodescription-site-settings/homepage_title`). Only string
 * values are translated.
 *
 * @phpstan-type Entry array{key:string,label:string,option:string,path:list<string>}
 */
final class TranslatableOptions {

	/**
	 * A key: an option name, then path segments, separated by slashes.
	 */
	private const KEY_PATTERN = '/^[A-Za-z0-9_\-.:]{1,191}(?:\/[A-Za-z0-9_\-.:]{1,191})*$/';

	/**
	 * Entries worked out once the plugins have registered theirs.
	 *
	 * @var array<string,array<string,mixed>>|null
	 * @phpstan-var array<string,Entry>|null
	 */
	private static ?array $entries = null;

	/**
	 * Every registered site text by key, in order, the core ones first.
	 *
	 * @return array<string,array<string,mixed>>
	 * @phpstan-return array<string,Entry>
	 */
	public static function all(): array {
		if ( null !== self::$entries ) {
			return self::$entries;
		}

		$core = array(
			array(
				'key'   => 'blogname',
				'label' => __( 'Site title', 'sitechorus' ),
			),
			array(
				'key'   => 'blogdescription',
				'label' => __( 'Tagline', 'sitechorus' ),
			),
		);

		$registered = apply_filters( 'sitechorus_translatable_options', $core );
		$entries    = array();

		foreach ( is_array( $registered ) ? $registered : $core as $entry ) {
			$key   = is_array( $entry ) && is_string( $entry['key'] ?? null ) ? $entry['key'] : '';
			$label = is_array( $entry ) && is_string( $entry['label'] ?? null ) ? $entry['label'] : '';

			if ( 1 !== preg_match( self::KEY_PATTERN, $key ) || isset( $entries[ $key ] ) ) {
				continue;
			}

			$path            = explode( '/', $key );
			$option          = (string) array_shift( $path );
			$entries[ $key ] = array(
				'key'    => $key,
				'label'  => '' === $label ? $key : $label,
				'option' => $option,
				'path'   => $path,
			);
		}

		// Plugins register their texts while they load; keep the list once they have.
		if ( did_action( 'init' ) ) {
			self::$entries = $entries;
		}

		return $entries;
	}

	/**
	 * One registered site text, or null.
	 *
	 * @param string $key Key.
	 * @return array<string,mixed>|null
	 * @phpstan-return Entry|null
	 */
	public static function find( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * The names of the options that hold registered site texts.
	 *
	 * @return list<string>
	 */
	public static function option_names(): array {
		return array_values( array_unique( array_map( static fn ( array $entry ): string => $entry['option'], self::all() ) ) );
	}

	/**
	 * Read the registered texts again, for example after a filter changed.
	 */
	public static function forget(): void {
		self::$entries = null;
	}

	/**
	 * The text at a path inside an option value, or null when it is not a
	 * string.
	 *
	 * @param mixed    $value Option value.
	 * @param string[] $path  Path segments, empty for the value itself.
	 * @phpstan-param list<string> $path
	 * @return string|null
	 */
	public static function text_at( mixed $value, array $path ): ?string {
		foreach ( $path as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return null;
			}

			$value = $value[ $segment ];
		}

		return is_string( $value ) ? $value : null;
	}

	/**
	 * An option value with the text at a path replaced. Array options only;
	 * missing levels are added.
	 *
	 * @param mixed    $value Option value.
	 * @param string[] $path  Path segments, empty for the value itself.
	 * @phpstan-param list<string> $path
	 * @param string   $text  Text.
	 * @return mixed
	 */
	public static function with_text_at( mixed $value, array $path, string $text ): mixed {
		if ( array() === $path ) {
			return $text;
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		$segment           = (string) array_shift( $path );
		$value[ $segment ] = self::with_text_at( $value[ $segment ] ?? array(), $path, $text );

		return $value;
	}
}
