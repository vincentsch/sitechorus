<?php
/**
 * Times in the OAuth tables.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * The OAuth tables keep UTC `datetime` columns; the code works with Unix
 * timestamps.
 */
final class OAuthTime {

	/**
	 * A timestamp as a UTC `datetime` value.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * A UTC `datetime` value as a timestamp, null when empty.
	 *
	 * @param string $value Column value.
	 * @return int|null
	 */
	public static function parse( string $value ): ?int {
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		$timestamp = strtotime( $value . ' UTC' );

		return false === $timestamp ? null : $timestamp;
	}

	/**
	 * A timestamp in ISO 8601 UTC for the API, null for none.
	 *
	 * @param int|null $timestamp Unix timestamp.
	 * @return string|null
	 */
	public static function iso( ?int $timestamp ): ?string {
		return null === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}
}
