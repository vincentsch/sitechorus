<?php
/**
 * Scopes of tokens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Api\Scope;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;

/**
 * Parses scope strings and decides which scopes a person may grant. A
 * person never grants more than their own capabilities allow:
 *
 * | Scope       | Needs |
 * | ----------- | ----- |
 * | `read`      | `sitechorus_translate` or `sitechorus_manage` |
 * | `write`     | `sitechorus_translate` |
 * | `translate` | `sitechorus_translate` |
 * | `manage`    | `sitechorus_manage` |
 *
 * The capabilities are checked again on every request, so a token never
 * exceeds its user, also after the user's role changes.
 */
final class Scopes {

	/**
	 * Scopes from a space-separated string, in canonical order. Null when the
	 * string names an unknown scope.
	 *
	 * @param string $scope Space-separated scopes.
	 * @return list<string>|null
	 */
	public static function parse( string $scope ): ?array {
		$names = preg_split( '/ +/', trim( $scope ), -1, PREG_SPLIT_NO_EMPTY );
		$names = false === $names ? array() : $names;

		if ( array() !== array_diff( $names, Scope::names() ) ) {
			return null;
		}

		return self::normalize( $names );
	}

	/**
	 * Known scopes in canonical order, without repeats.
	 *
	 * @param array<mixed> $names Scope names.
	 * @return list<string>
	 */
	public static function normalize( array $names ): array {
		return array_values( array_intersect( Scope::names(), $names ) );
	}

	/**
	 * Scopes as a space-separated string.
	 *
	 * @param string[] $scopes Scopes.
	 * @phpstan-param list<string> $scopes
	 * @return string
	 */
	public static function to_string( array $scopes ): string {
		return implode( ' ', self::normalize( $scopes ) );
	}

	/**
	 * Scopes someone with these capabilities may grant.
	 *
	 * @param bool $can_translate Holds `sitechorus_translate`.
	 * @param bool $can_manage    Holds `sitechorus_manage`.
	 * @return list<string>
	 */
	public static function grantable_with( bool $can_translate, bool $can_manage ): array {
		$scopes = array();

		if ( $can_translate || $can_manage ) {
			$scopes[] = Scope::Read->value;
		}

		if ( $can_translate ) {
			$scopes[] = Scope::Write->value;
			$scopes[] = Scope::Translate->value;
		}

		if ( $can_manage ) {
			$scopes[] = Scope::Manage->value;
		}

		return self::normalize( $scopes );
	}

	/**
	 * Scopes an actor may grant.
	 *
	 * @param Actor $actor Actor.
	 * @return list<string>
	 */
	public static function grantable( Actor $actor ): array {
		return self::grantable_with( $actor->can( Capabilities::TRANSLATE ), $actor->can( Capabilities::MANAGE ) );
	}
}
