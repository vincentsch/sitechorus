<?php
/**
 * Approvals started in UnSpar and not returned yet.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

/**
 * One transient per OAuth `state`, for ten minutes: the PKCE verifier, the
 * WordPress user who started it, where to return (`ReturnAddress`'s
 * stored values), the client and redirect address used, and the time. A
 * state is used once: taking it deletes it.
 *
 * @phpstan-type Pending array{verifier:string,user_id:int,return:array<string,mixed>,client_id:string,redirect_uri:string,created_at:int}
 */
final class PendingApprovals {

	/**
	 * Prefix of the transients; uninstall removes them with every other
	 * `sitechorus_` transient.
	 */
	public const PREFIX = 'sitechorus_unspar_state_';

	/**
	 * How long an approval may take.
	 */
	public const LIFETIME = 10 * MINUTE_IN_SECONDS;

	/**
	 * A new random state.
	 *
	 * @return string
	 */
	public static function new_state(): string {
		return self::random();
	}

	/**
	 * A new PKCE verifier of 43 characters.
	 *
	 * @return string
	 */
	public static function new_verifier(): string {
		return self::random();
	}

	/**
	 * Whether a value has the shape of a state this site issues.
	 *
	 * @param string $state Value.
	 * @return bool
	 */
	public static function is_state( string $state ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $state );
	}

	/**
	 * Store an approval under its state.
	 *
	 * @param string $state   State.
	 * @param array  $pending What to remember.
	 * @phpstan-param Pending $pending
	 */
	public function store( string $state, array $pending ): void {
		set_transient( self::PREFIX . $state, $pending, self::LIFETIME );
	}

	/**
	 * Take the approval of a state for a user. It is removed when it
	 * belongs to the user, so it cannot be used twice; another user's
	 * approval stays where it is and is not given out.
	 *
	 * @param string $state   State from the address.
	 * @param int    $user_id User who returned.
	 * @return Pending|null The approval, or null when it is unknown, used, too old or another user's.
	 */
	public function take( string $state, int $user_id ): ?array {
		if ( ! self::is_state( $state ) ) {
			return null;
		}

		$pending = get_transient( self::PREFIX . $state );

		if ( ! is_array( $pending ) || ! is_int( $pending['user_id'] ?? null ) || $pending['user_id'] !== $user_id || $user_id <= 0 ) {
			return null;
		}

		delete_transient( self::PREFIX . $state );

		if ( ! is_int( $pending['created_at'] ?? null ) || time() - $pending['created_at'] > self::LIFETIME || ! is_string( $pending['verifier'] ?? null ) || ! is_string( $pending['client_id'] ?? null ) || ! is_string( $pending['redirect_uri'] ?? null ) ) {
			return null;
		}

		return array(
			'verifier'     => $pending['verifier'],
			'user_id'      => $pending['user_id'],
			'return'       => is_array( $pending['return'] ?? null ) ? $pending['return'] : array(),
			'client_id'    => $pending['client_id'],
			'redirect_uri' => $pending['redirect_uri'],
			'created_at'   => $pending['created_at'],
		);
	}

	/**
	 * 32 random bytes, base64url without padding (43 characters).
	 *
	 * @return string
	 */
	private static function random(): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of random bytes, as PKCE requires.
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}
}
