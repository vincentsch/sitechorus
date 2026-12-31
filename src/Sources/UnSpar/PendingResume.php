<?php
/**
 * Translate dialogs waiting to reopen after connecting UnSpar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

/**
 * One transient per OAuth `state`, for ten minutes, written by the
 * callback screen once UnSpar approved: what the Translate dialog showed
 * when the person clicked "Connect UnSpar" (the selection, the options
 * such as the languages, publish behaviour, quality and whether it
 * translated again with or without the parts edited by hand, `again` and
 * `include_edited`, and the post of the editor). The screen the person returns to takes it with the
 * `resume` address argument (`sitechorus_resume` in the editor) and
 * reopens the dialog from it. It is taken once, and only by the person
 * who connected; another person's or an old one gives nothing.
 *
 * The same happens when the person cancelled on UnSpar's consent page
 * (`cancelled`): the dialog reopens where they were and says that
 * nothing was connected.
 *
 * @phpstan-type Resume array{screen:string,selection:array<mixed>,options:array<mixed>,post_id:int|null,filter:array<string,string>,cancelled:bool}
 */
final class PendingResume {

	/**
	 * Prefix of the transients; uninstall removes them with every other
	 * `sitechorus_` transient.
	 */
	public const PREFIX = 'sitechorus_unspar_resume_';

	/**
	 * How long a dialog waits to reopen.
	 */
	public const LIFETIME = 10 * MINUTE_IN_SECONDS;

	/**
	 * Remember a dialog to reopen.
	 *
	 * @param string              $state     The approval's state.
	 * @param int                 $user_id   Who connected.
	 * @param array<string,mixed> $back      `ReturnAddress`'s stored values.
	 * @param bool                $cancelled Whether the person cancelled in UnSpar instead of connecting.
	 * @return bool Whether it was stored (a state of the right shape, a user and a selection).
	 */
	public function store( string $state, int $user_id, array $back, bool $cancelled = false ): bool {
		if ( ! PendingApprovals::is_state( $state ) || $user_id <= 0 || ! is_array( $back['selection'] ?? null ) || array() === $back['selection'] ) {
			return false;
		}

		return set_transient(
			self::PREFIX . $state,
			array(
				'user_id'    => $user_id,
				'screen'     => is_string( $back['screen'] ?? null ) ? $back['screen'] : '',
				'selection'  => $back['selection'],
				'options'    => is_array( $back['options'] ?? null ) ? $back['options'] : array(),
				'post_id'    => is_int( $back['post_id'] ?? null ) ? $back['post_id'] : null,
				'filter'     => is_array( $back['filter'] ?? null ) ? $back['filter'] : array(),
				'cancelled'  => $cancelled,
				'created_at' => time(),
			),
			self::LIFETIME
		);
	}

	/**
	 * Take the dialog of a state for a user. It is removed when it belongs
	 * to the user, so it reopens once; another user's stays where it is
	 * and is not given out.
	 *
	 * @param string $state   State from the address.
	 * @param int    $user_id Who returned.
	 * @return Resume|null The dialog, or null when it is unknown, used, too old or another user's.
	 */
	public function take( string $state, int $user_id ): ?array {
		if ( ! PendingApprovals::is_state( $state ) || $user_id <= 0 ) {
			return null;
		}

		$pending = get_transient( self::PREFIX . $state );

		if ( ! is_array( $pending ) || ( $pending['user_id'] ?? null ) !== $user_id ) {
			return null;
		}

		delete_transient( self::PREFIX . $state );

		if ( ! is_int( $pending['created_at'] ?? null ) || time() - $pending['created_at'] > self::LIFETIME || ! is_array( $pending['selection'] ?? null ) ) {
			return null;
		}

		$filter = array();

		foreach ( is_array( $pending['filter'] ?? null ) ? $pending['filter'] : array() as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$filter[ $key ] = $value;
			}
		}

		return array(
			'screen'    => is_string( $pending['screen'] ?? null ) ? $pending['screen'] : '',
			'selection' => $pending['selection'],
			'options'   => is_array( $pending['options'] ?? null ) ? $pending['options'] : array(),
			'post_id'   => is_int( $pending['post_id'] ?? null ) ? $pending['post_id'] : null,
			'filter'    => $filter,
			'cancelled' => true === ( $pending['cancelled'] ?? false ),
		);
	}
}
