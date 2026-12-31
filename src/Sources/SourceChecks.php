<?php
/**
 * Stored results of source checks.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * The last result of each source's real check (one that may contact the
 * provider), so reads report it without calling anyone. Stored in the
 * option `sitechorus_source_checks`, not autoloaded.
 */
final class SourceChecks {

	public const OPTION = 'sitechorus_source_checks';

	/**
	 * The stored check of a source.
	 *
	 * @param string $source Source ID.
	 * @return array{ready:bool,reason:string,checked_at:string}|null
	 */
	public function get( string $source ): ?array {
		$stored = get_option( self::OPTION, array() );
		$check  = is_array( $stored ) ? ( $stored[ $source ] ?? null ) : null;

		if ( ! is_array( $check ) || ! is_bool( $check['ready'] ?? null ) ) {
			return null;
		}

		return array(
			'ready'      => $check['ready'],
			'reason'     => is_string( $check['reason'] ?? null ) ? $check['reason'] : '',
			'checked_at' => is_string( $check['checked_at'] ?? null ) ? $check['checked_at'] : '',
		);
	}

	/**
	 * Store a check.
	 *
	 * @param string $source Source ID.
	 * @param bool   $ready  Whether it passed.
	 * @param string $reason Reason code when it failed.
	 */
	public function store( string $source, bool $ready, string $reason = '' ): void {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$stored[ $source ] = array(
			'ready'      => $ready,
			'reason'     => $reason,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);

		update_option( self::OPTION, $stored, false );
	}
}
