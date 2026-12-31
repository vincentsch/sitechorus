<?php
/**
 * Small helpers the SEO plugin adapters share.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

/**
 * Checks for a plugin's public API, and reading text fields stored as
 * post meta.
 */
final class Api {

	/**
	 * The functions (`name`), classes (`Class`) and methods (`Class::method`)
	 * that do not exist. Classes load through the plugin's autoloader.
	 *
	 * @param string[] $names Names.
	 * @phpstan-param list<string> $names
	 * @return list<string>
	 */
	public static function missing( array $names ): array {
		$missing = array();

		foreach ( $names as $name ) {
			if ( str_contains( $name, '::' ) ) {
				list( $class, $method ) = explode( '::', $name, 2 );
				$exists                 = class_exists( $class ) && method_exists( $class, $method );
			} elseif ( str_contains( $name, '\\' ) || 1 === preg_match( '/^[A-Z]/', $name ) ) {
				$exists = class_exists( $name ) || interface_exists( $name );
			} else {
				$exists = function_exists( $name );
			}

			if ( ! $exists ) {
				$missing[] = $name;
			}
		}

		return $missing;
	}

	/**
	 * Text fields stored as single post meta values: the non-empty ones, by
	 * field name.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $keys    Meta key by field name.
	 * @return array<string,string>
	 */
	public static function post_meta( int $post_id, array $keys ): array {
		$found = array();

		foreach ( $keys as $name => $key ) {
			$value = get_post_meta( $post_id, $key, true );

			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$found[ $name ] = $value;
			}
		}

		return $found;
	}
}
