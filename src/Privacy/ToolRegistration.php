<?php
/**
 * Whose a tool's registration details are.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthConnectionsTable;

/**
 * A tool that registered itself keeps the IP address and the browser or
 * tool it registered from. One person registers a tool, and others may use
 * it, so a person's export shows those details only while nobody else has
 * a login or a token with the tool or answered one of its logins.
 * Registrations do not say who registered, so the erasure of anyone who
 * had a login or a stored login with the tool erases them
 * (`PersonalDataEraser`), and the daily cleanup erases them once no login
 * uses the tool any more (`Retention`).
 */
final class ToolRegistration {

	/**
	 * Whether only this person uses a tool.
	 *
	 * @param string                $client_id   Tool.
	 * @param int                   $user_id     Person.
	 * @param OAuthConnectionsTable $connections Tool logins and personal access tokens.
	 * @param OAuthCodesTable       $codes       Logins people answered.
	 * @return bool
	 */
	public static function is_only_theirs( string $client_id, int $user_id, OAuthConnectionsTable $connections, OAuthCodesTable $codes ): bool {
		$users = array_merge( $connections->user_ids_for_client( $client_id ), $codes->user_ids_for_client( $client_id ) );

		return array() === array_diff( $users, array( $user_id ) );
	}
}
