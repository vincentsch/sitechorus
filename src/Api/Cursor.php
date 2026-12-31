<?php
/**
 * Opaque list cursors.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Support\ServiceError;

/**
 * A list position as an opaque string. The cursor records where the last
 * page ended, so pages stay stable while content changes. Each list has its
 * own cursor type, and a cursor from one list is refused by another.
 */
final class Cursor {

	/**
	 * Encode a position.
	 *
	 * @param string              $type     List the cursor belongs to.
	 * @param array<string,mixed> $position Position of the last item returned.
	 * @return string
	 */
	public static function encode( string $type, array $position ): string {
		// Characters as they are, not escaped, so a position that holds a title stays short.
		$json = (string) wp_json_encode( array( 't' => $type ) + $position, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Opaque cursor, not obfuscation.
	}

	/**
	 * Decode a cursor of a list.
	 *
	 * @param string   $cursor Cursor from a previous page.
	 * @param string   $type   List the cursor must belong to.
	 * @param string[] $keys   Keys the position must have.
	 * @phpstan-param list<string> $keys
	 * @return array<string,mixed>
	 * @throws ServiceError When the cursor is not one of this list's.
	 */
	public static function decode( string $cursor, string $type, array $keys ): array {
		// Long enough for a position that holds a title, such as the titles
		// report's: about 3,000 characters of Latin script, or 1,000 in a
		// script of three bytes per character, such as Chinese.
		$json     = 1 === preg_match( '/^[A-Za-z0-9_-]{1,4096}$/', $cursor ) ? base64_decode( strtr( $cursor, '-_', '+/' ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Opaque cursor, not obfuscation.
		$position = is_string( $json ) ? json_decode( $json, true ) : null;

		if ( ! is_array( $position ) || ( $position['t'] ?? null ) !== $type || array() !== array_diff( $keys, array_keys( $position ) ) ) {
			$refusal = self::invalid();
			throw $refusal;
		}

		unset( $position['t'] );

		return $position;
	}

	/**
	 * The error for a cursor that does not belong to the list.
	 *
	 * @return ServiceError
	 */
	public static function invalid(): ServiceError {
		return ServiceError::invalid( 'sitechorus_invalid_cursor', __( 'The cursor is not valid for this list. Start again without a cursor.', 'sitechorus' ) );
	}
}
