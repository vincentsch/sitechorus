<?php
/**
 * An authorization code or device code waiting to be exchanged.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * A stored code. The code itself is known only to the tool; the record
 * holds its hash, the client, the scopes and, for device codes, the user
 * code's hash and where the request came from.
 */
final class PendingCode {

	public const KIND_AUTHORIZATION = 'authorization';
	public const KIND_DEVICE        = 'device';

	public const STATUS_PENDING  = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_DENIED   = 'denied';
	public const STATUS_USED     = 'used';

	/**
	 * Create a record.
	 *
	 * @param int      $row_id             Row ID.
	 * @param string   $kind               `authorization` or `device`.
	 * @param string   $client_id          Client ID.
	 * @param int      $user_id            User who approved, 0 before.
	 * @param string[] $scopes             Requested scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string[] $granted_scopes     Scopes the person granted.
	 * @phpstan-param list<string> $granted_scopes
	 * @param string   $status             `pending`, `approved`, `denied` or `used`.
	 * @param string   $redirect_uri       Redirect URI of an authorization code.
	 * @param string   $code_challenge     PKCE challenge of an authorization code.
	 * @param string   $device_name        Name the tool gave for the device.
	 * @param string   $client_version     Version the tool reported.
	 * @param string   $request_ip         Address the request came from.
	 * @param string   $request_user_agent User agent of the request.
	 * @param string   $connection_id      Connection created from the code, once used.
	 * @param int      $poll_interval      Seconds the tool must wait between polls.
	 * @param int|null $last_polled_at     Last poll.
	 * @param int      $created_at         Creation time.
	 * @param int      $expires_at         Expiry.
	 */
	public function __construct(
		public readonly int $row_id,
		public readonly string $kind,
		public readonly string $client_id,
		public readonly int $user_id,
		public readonly array $scopes,
		public readonly array $granted_scopes,
		public readonly string $status,
		public readonly string $redirect_uri,
		public readonly string $code_challenge,
		public readonly string $device_name,
		public readonly string $client_version,
		public readonly string $request_ip,
		public readonly string $request_user_agent,
		public readonly string $connection_id,
		public readonly int $poll_interval,
		public readonly ?int $last_polled_at,
		public readonly int $created_at,
		public readonly int $expires_at
	) {
	}

	/**
	 * Whether the code has expired.
	 *
	 * @param int $now Current time.
	 * @return bool
	 */
	public function is_expired( int $now ): bool {
		return $now >= $this->expires_at;
	}
}
