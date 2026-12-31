<?php
/**
 * What SiteChorus keeps about telling search engines through IndexNow.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

/**
 * The option `sitechorus_indexnow` (not autoloaded):
 *
 * - `key`: 32 lowercase hexadecimal characters, made the first time the
 *   setting is turned on and kept when it is turned off and on again;
 * - `sent_at`: when the last run sent something (ISO 8601, UTC), or null;
 * - `wait_until`: after a 429, the time before which nothing is sent
 *   (ISO 8601, UTC), or null;
 * - `refused`: the reason of the last refusal or unclear outcome for each
 *   host (`400`, `403`, `422` or `unclear`), so the same problem again
 *   writes no second Activity line; an accepted request clears its own
 *   host's entry;
 * - `last`: the last run's result, or null before the first run that sent
 *   something.
 *
 * Stored as an array, so `wp option patch` can change one field on a lab.
 *
 * @phpstan-type Last array{at:string,kind:string,edition:string|null,host:string,addresses:int,result:string,status:int|null,sentence:string}
 * @phpstan-type State array{key:string,sent_at:string|null,wait_until:string|null,refused:array<string,string>,last:Last|null}
 */
final class IndexNowState {

	public const OPTION = 'sitechorus_indexnow';

	/**
	 * The stored state, read from the database again (a long-running
	 * background process may hold an old copy); every field has its
	 * default when nothing is stored.
	 *
	 * @return State
	 */
	public static function get(): array {
		return self::stored( self::fresh( self::OPTION ) );
	}

	/**
	 * An option as the database holds it now, `array()` when it has none.
	 * A long-running process, such as an Action Scheduler batch, may keep
	 * an old value in its cache, or remember that the option did not exist
	 * when it last read or deleted it (`notoptions`). WordPress then answers
	 * from that memory without asking the database, and the next
	 * `update_option()` overwrites what another request stored meanwhile.
	 * Both are dropped first.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function fresh( string $option ): mixed {
		self::forget( $option );

		return get_option( $option, array() );
	}

	/**
	 * Drop what WordPress's cache knows about an option that is not
	 * autoloaded: its value, and that it did not exist.
	 *
	 * @param string $option Option name.
	 */
	public static function forget( string $option ): void {
		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
			unset( $missing[ $option ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}

		wp_cache_delete( $option, 'options' );
	}

	/**
	 * The state as this request knows it, through the options cache: for
	 * showing it, where a write earlier in the same request is already in
	 * the cache and the fresh read a run needs is not worth a query.
	 *
	 * @return State
	 */
	public static function shown(): array {
		return self::stored( get_option( self::OPTION, array() ) );
	}

	/**
	 * Store the state.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 */
	public static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * The key, made now when there is none yet.
	 *
	 * @return string
	 */
	public static function ensure_key(): string {
		$state = self::get();

		if ( '' === $state['key'] ) {
			$state['key'] = bin2hex( random_bytes( 16 ) );
			self::save( $state );
		}

		return $state['key'];
	}

	/**
	 * A stored time as a Unix time, null when there is none.
	 *
	 * @param string|null $time ISO 8601 time, UTC.
	 * @return int|null
	 */
	public static function time( ?string $time ): ?int {
		if ( null === $time || '' === $time ) {
			return null;
		}

		$unix = strtotime( $time );

		return false === $unix ? null : $unix;
	}

	/**
	 * A Unix time as it is stored.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function iso( int $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * The state as stored; malformed values read as their defaults.
	 *
	 * @param mixed $value Stored value.
	 * @return State
	 */
	private static function stored( mixed $value ): array {
		$value   = is_array( $value ) ? $value : array();
		$key     = is_string( $value['key'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $value['key'] ) ? $value['key'] : '';
		$refused = array();

		foreach ( is_array( $value['refused'] ?? null ) ? $value['refused'] : array() as $host => $reason ) {
			if ( is_scalar( $reason ) && '' !== (string) $reason ) {
				$refused[ (string) $host ] = (string) $reason;
			}
		}

		return array(
			'key'        => $key,
			'sent_at'    => is_string( $value['sent_at'] ?? null ) && null !== self::time( $value['sent_at'] ) ? $value['sent_at'] : null,
			'wait_until' => is_string( $value['wait_until'] ?? null ) && null !== self::time( $value['wait_until'] ) ? $value['wait_until'] : null,
			'refused'    => $refused,
			'last'       => self::stored_last( $value['last'] ?? null ),
		);
	}

	/**
	 * A stored `last`; null when it is missing or malformed.
	 *
	 * @param mixed $value Stored value.
	 * @return Last|null
	 */
	private static function stored_last( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! is_string( $value['at'] ?? null ) || ! is_string( $value['result'] ?? null ) || ! is_string( $value['sentence'] ?? null ) ) {
			return null;
		}

		return array(
			'at'        => $value['at'],
			'kind'      => 'launch' === ( $value['kind'] ?? null ) ? 'launch' : 'changes',
			'edition'   => is_string( $value['edition'] ?? null ) ? $value['edition'] : null,
			'host'      => is_string( $value['host'] ?? null ) ? $value['host'] : '',
			'addresses' => is_int( $value['addresses'] ?? null ) ? $value['addresses'] : 0,
			'result'    => $value['result'],
			'status'    => is_int( $value['status'] ?? null ) ? $value['status'] : null,
			'sentence'  => $value['sentence'],
		);
	}
}
