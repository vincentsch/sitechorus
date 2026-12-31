<?php
/**
 * Activity entries of the UnSpar connection.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;

/**
 * `source_connected`, `source_disconnected` and `source_connection_ended`.
 * Entries name the WordPress user and the team, never a token, a key or an
 * UnSpar account.
 */
final class ConnectionActivity {

	/**
	 * "Lena Hartmann connected UnSpar (Birkenhof).": the team's name in
	 * parentheses, never next to the word "team", as UnSpar names personal
	 * teams "Lena's Team".
	 *
	 * @param Actor  $actor Who connected.
	 * @param string $kind  `oauth` or `key`.
	 * @param string $team  Team name.
	 */
	public static function connected( Actor $actor, string $kind, string $team ): void {
		// The log names who did it in front of the sentence (`Labels::activity_sentence()`), so it starts with its verb.
		( new ActivityLog() )->record(
			$actor,
			'source_connected',
			Connection::KIND_KEY === $kind
				/* translators: %s: UnSpar team name. */
				? sprintf( __( 'Connected UnSpar (%s) with a team key.', 'sitechorus' ), $team )
				/* translators: %s: UnSpar team name. */
				: sprintf( __( 'Connected UnSpar (%s).', 'sitechorus' ), $team ),
			null,
			'',
			'',
			array(
				'source' => UnSparSource::ID,
				'kind'   => $kind,
			)
		);
	}

	/**
	 * The sentence of a `source_connected` entry once the personal data of
	 * the person who connected is erased: without the team's name, which
	 * may be theirs ("Lena's Team").
	 *
	 * @param string $kind `oauth` or `key`.
	 * @return string
	 */
	public static function erased_sentence( string $kind ): string {
		return Connection::KIND_KEY === $kind ? __( 'Connected UnSpar with a team key.', 'sitechorus' ) : __( 'Connected UnSpar.', 'sitechorus' );
	}

	/**
	 * "Lena Hartmann disconnected UnSpar."
	 *
	 * @param Actor  $actor Who disconnected.
	 * @param string $kind  `oauth` or `key`.
	 * @param bool   $here  Whether only the stored connection was removed (UnSpar did not answer).
	 */
	public static function disconnected( Actor $actor, string $kind, bool $here ): void {
		( new ActivityLog() )->record(
			$actor,
			'source_disconnected',
			$here
				? __( 'Disconnected UnSpar here. UnSpar did not answer, so the connection ends there after 30 days without use.', 'sitechorus' )
				: __( 'Disconnected UnSpar.', 'sitechorus' ),
			null,
			'',
			'',
			array(
				'source' => UnSparSource::ID,
				'kind'   => $kind,
				'here'   => $here,
			)
		);
	}

	/**
	 * The connection ended by itself: "Found that the UnSpar connection
	 * ended because it was not used for 30 days.", so that it reads as a
	 * sentence after "SiteChorus" on the Activity screen.
	 *
	 * @param string $why  `expired`, `revoked` or `secrets_unreadable`.
	 * @param string $kind `oauth` or `key`.
	 */
	public static function ended( string $why, string $kind ): void {
		if ( Connection::ENDED_SECRETS === $why ) {
			$message = __( 'Could not read the saved UnSpar connection any more, probably because the site\'s security keys changed.', 'sitechorus' );
		} elseif ( Connection::KIND_KEY === $kind ) {
			$message = __( 'Found that UnSpar no longer accepts the saved key.', 'sitechorus' );
		} elseif ( Connection::ENDED_EXPIRED === $why ) {
			$message = __( 'Found that the UnSpar connection ended because it was not used for 30 days.', 'sitechorus' );
		} else {
			$message = __( 'Found that the UnSpar connection was ended in UnSpar.', 'sitechorus' );
		}

		( new ActivityLog() )->record(
			Actor::system(),
			'source_connection_ended',
			$message,
			null,
			'',
			'',
			array(
				'source' => UnSparSource::ID,
				'why'    => $why,
				'kind'   => $kind,
			)
		);
	}
}
