<?php
/**
 * Rewrite rules written with a language's prefix.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Editions\EditionAddress;

/**
 * Under a language's prefix (`/de/`) WordPress matches the rest of the
 * address against the rewrite rules, because the request edition's home
 * address ends in the prefix. Rules a theme or snippet wrote with the
 * prefix, as sites made with Polylang do (`^de/blog/?$` for a German
 * posts page stored as `blog-2`), would then never match. While WordPress
 * parses a request under a prefix, such rules are read without the prefix,
 * in their own place among the rules, before any rule they now equal.
 * Rules are stored as they are; nothing changes outside that parse.
 */
final class PrefixedRewriteRules {

	/**
	 * Whether WordPress is parsing a front-end request right now.
	 *
	 * @var bool
	 */
	private static bool $parsing = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'option_rewrite_rules', array( self::class, 'filter' ), 10, 1 );
	}

	/**
	 * WordPress starts or stops parsing a request.
	 *
	 * @param bool $parsing Whether it parses now.
	 */
	public static function parsing( bool $parsing ): void {
		self::$parsing = $parsing;
	}

	/**
	 * The rules as WordPress matches them while it parses a request under
	 * a prefix.
	 *
	 * @param mixed $rules Stored rules.
	 * @return mixed
	 */
	public static function filter( mixed $rules ): mixed {
		if ( ! self::$parsing || ! is_array( $rules ) || array() === $rules || ! RequestContext::is_front() ) {
			return $rules;
		}

		$request = CurrentRequest::request();
		$edition = CurrentRequest::edition();

		if ( RequestEdition::PREFIX !== $request->source || EditionAddress::PREFIX !== $edition->address->mode || null === $edition->address->prefix || '' === $edition->address->prefix ) {
			return $rules;
		}

		return self::without_prefix( $rules, $edition->address->prefix );
	}

	/**
	 * Rules with those that start with a prefix read without it, each in
	 * its own place; a rule they now equal keeps the first one.
	 *
	 * @param array<mixed> $rules  Rules, pattern => target.
	 * @param string       $prefix Prefix without slashes.
	 * @return array<mixed>
	 */
	public static function without_prefix( array $rules, string $prefix ): array {
		$pattern = '#^(\^?)' . preg_quote( $prefix, '#' ) . '/#';
		$found   = false;

		foreach ( array_keys( $rules ) as $rule ) {
			if ( is_string( $rule ) && 1 === preg_match( $pattern, $rule ) ) {
				$found = true;
				break;
			}
		}

		if ( ! $found ) {
			return $rules;
		}

		$read = array();

		foreach ( $rules as $rule => $target ) {
			$key = is_string( $rule ) ? (string) preg_replace( $pattern, '$1', $rule ) : $rule;

			if ( ! array_key_exists( $key, $read ) ) {
				$read[ $key ] = $target;
			}
		}

		return $read;
	}
}
