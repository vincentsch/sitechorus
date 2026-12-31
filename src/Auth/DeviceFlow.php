<?php
/**
 * The device authorization grant.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Storage\OAuthTime;
use SiteChorus\Support\ServiceError;

/**
 * Device flow (RFC 8628) for the CLI and agents:
 *
 * 1. the tool asks for a device code and gets a user code such as `WDJB-MJHT`;
 * 2. a person opens the approval screen, checks the code and approves or
 *    denies, and may narrow the scopes;
 * 3. the tool polls the token endpoint until it gets its tokens.
 */
final class DeviceFlow {

	public const POLL_PENDING  = 'authorization_pending';
	public const POLL_SLOW     = 'slow_down';
	public const POLL_DENIED   = 'access_denied';
	public const POLL_EXPIRED  = 'expired_token';
	public const POLL_USED     = 'invalid_grant';
	public const POLL_APPROVED = 'approved';

	/**
	 * Codes.
	 *
	 * @var OAuthCodesTable
	 */
	private OAuthCodesTable $codes;

	/**
	 * Clients.
	 *
	 * @var Clients
	 */
	private Clients $clients;

	/**
	 * Token issuer.
	 *
	 * @var TokenIssuer
	 */
	private TokenIssuer $issuer;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the flow.
	 *
	 * @param OAuthCodesTable|null $codes   Codes.
	 * @param Clients|null         $clients Clients.
	 * @param TokenIssuer|null     $issuer  Token issuer.
	 * @param Policy|null          $policy  Permission policy.
	 */
	public function __construct( ?OAuthCodesTable $codes = null, ?Clients $clients = null, ?TokenIssuer $issuer = null, ?Policy $policy = null ) {
		$this->codes   = $codes ?? new OAuthCodesTable();
		$this->clients = $clients ?? new Clients();
		$this->issuer  = $issuer ?? new TokenIssuer();
		$this->policy  = $policy ?? new Policy();
	}

	/**
	 * Start a device authorization.
	 *
	 * @param Client   $client         Client.
	 * @param string[] $scopes         Requested scopes.
	 * @phpstan-param list<string> $scopes
	 * @param string   $device_name    Name of the device, may be empty.
	 * @param string   $client_version Version of the tool, may be empty.
	 * @param string   $ip             Address of the request.
	 * @param string   $user_agent     User agent of the request.
	 * @return array{device_code:string,user_code:string,expires_in:int,interval:int}
	 */
	public function start( Client $client, array $scopes, string $device_name, string $client_version, string $ip, string $user_agent ): array {
		$now         = time();
		$device_code = Secrets::generate();

		do {
			$user_code = UserCode::generate();
		} while ( $this->codes->user_code_in_use( UserCode::hash( $user_code ), $now ) );

		$this->codes->insert(
			Secrets::hash( $device_code ),
			array(
				'kind'               => PendingCode::KIND_DEVICE,
				'user_code_hash'     => UserCode::hash( $user_code ),
				'client_id'          => $client->id,
				'scopes'             => Scopes::to_string( $scopes ),
				'status'             => PendingCode::STATUS_PENDING,
				'device_name'        => mb_substr( $device_name, 0, 200 ),
				'client_version'     => mb_substr( $client_version, 0, 50 ),
				'request_ip'         => $ip,
				'request_user_agent' => $user_agent,
				'poll_interval'      => Lifetimes::DEVICE_INTERVAL,
				'created_at'         => OAuthTime::format( $now ),
				'expires_at'         => OAuthTime::format( $now + Lifetimes::DEVICE_CODE ),
			)
		);

		return array(
			'device_code' => $device_code,
			'user_code'   => $user_code,
			'expires_in'  => Lifetimes::DEVICE_CODE,
			'interval'    => Lifetimes::DEVICE_INTERVAL,
		);
	}

	/**
	 * The request behind a user code, if it is still waiting for a decision.
	 *
	 * @param string $user_code Code as the person typed it.
	 * @return PendingCode|null
	 */
	public function find_pending( string $user_code ): ?PendingCode {
		if ( '' === UserCode::normalize( $user_code ) ) {
			return null;
		}

		$code = $this->codes->find_by_user_code( UserCode::hash( $user_code ) );

		if ( null === $code || PendingCode::STATUS_PENDING !== $code->status || $code->is_expired( time() ) ) {
			return null;
		}

		return $code;
	}

	/**
	 * The client of a request.
	 *
	 * @param PendingCode $code Request.
	 * @return Client|null
	 */
	public function client( PendingCode $code ): ?Client {
		return $this->clients->find( $code->client_id );
	}

	/**
	 * Approve a request with the scopes the person chose, never more than
	 * the tool asked for or the person may grant.
	 *
	 * @param Actor    $actor     Person approving.
	 * @param string   $user_code User code.
	 * @param string[] $chosen    Scopes the person left selected.
	 * @phpstan-param list<string> $chosen
	 * @return list<string> Granted scopes.
	 * @throws ServiceError When the person may not connect tools, chose no scope, or the request is gone.
	 */
	public function approve( Actor $actor, string $user_code, array $chosen ): array {
		$this->policy->require_connect_tools( $actor );

		$code   = $this->require_pending( $user_code );
		$scopes = array_values( array_intersect( $code->scopes, Scopes::normalize( $chosen ), Scopes::grantable( $actor ) ) );

		if ( array() === $scopes ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_scope', __( 'Choose at least one thing the tool may do.', 'sitechorus' ) );
			throw $refusal;
		}

		$changed = $this->codes->transition(
			$code->row_id,
			PendingCode::STATUS_PENDING,
			array(
				'status'         => PendingCode::STATUS_APPROVED,
				'user_id'        => $actor->user_id,
				'granted_scopes' => Scopes::to_string( $scopes ),
			)
		);

		if ( ! $changed ) {
			throw self::gone();
		}

		return $scopes;
	}

	/**
	 * Deny a request.
	 *
	 * @param Actor  $actor     Person denying.
	 * @param string $user_code User code.
	 * @throws ServiceError When the request is gone.
	 */
	public function deny( Actor $actor, string $user_code ): void {
		$code = $this->require_pending( $user_code );

		$this->codes->transition(
			$code->row_id,
			PendingCode::STATUS_PENDING,
			array(
				'status'  => PendingCode::STATUS_DENIED,
				'user_id' => $actor->user_id,
			)
		);
	}

	/**
	 * Answer a poll of the token endpoint.
	 *
	 * @param string $device_code Device code.
	 * @param Client $client      Client polling.
	 * @return TokenPair
	 * @throws OAuthError `authorization_pending`, `slow_down`, `access_denied`, `expired_token` or `invalid_grant`.
	 */
	public function poll( string $device_code, Client $client ): TokenPair {
		$now  = time();
		$code = '' === $device_code ? null : $this->codes->find( Secrets::hash( $device_code ), PendingCode::KIND_DEVICE );

		if ( null === $code || ! hash_equals( $code->client_id, $client->id ) ) {
			$refusal = new OAuthError( 'invalid_grant', __( 'The device code is not valid.', 'sitechorus' ) );
			throw $refusal;
		}

		$outcome = self::poll_outcome( $code, $now );

		if ( self::POLL_USED !== $outcome && self::POLL_EXPIRED !== $outcome ) {
			$this->codes->record_poll( $code->row_id, $now, self::POLL_SLOW === $outcome ? $code->poll_interval + Lifetimes::SLOW_DOWN_STEP : $code->poll_interval );
		}

		if ( self::POLL_APPROVED === $outcome && $this->codes->transition( $code->row_id, PendingCode::STATUS_APPROVED, array( 'status' => PendingCode::STATUS_USED ) ) ) {
			return $this->issuer->start_login( $code->user_id, $client, $code->granted_scopes, $code->device_name );
		}

		$refusal = match ( $outcome ) {
			self::POLL_PENDING => new OAuthError( 'authorization_pending', __( 'The request has not been approved yet. Keep polling.', 'sitechorus' ) ),
			self::POLL_SLOW => new OAuthError( 'slow_down', __( 'Polling too fast. Wait longer between requests.', 'sitechorus' ) ),
			self::POLL_DENIED => new OAuthError( 'access_denied', __( 'The request was denied.', 'sitechorus' ) ),
			self::POLL_EXPIRED => new OAuthError( 'expired_token', __( 'The device code has expired. Start the login again.', 'sitechorus' ) ),
			default => new OAuthError( 'invalid_grant', __( 'The device code was already used.', 'sitechorus' ) ),
		};

		throw $refusal;
	}

	/**
	 * What a poll of a device code gets, before anything changes.
	 *
	 * @param PendingCode $code Device code.
	 * @param int         $now  Current time.
	 * @return string One of the POLL_* values.
	 */
	public static function poll_outcome( PendingCode $code, int $now ): string {
		if ( PendingCode::STATUS_USED === $code->status ) {
			return self::POLL_USED;
		}

		if ( $code->is_expired( $now ) ) {
			return self::POLL_EXPIRED;
		}

		if ( null !== $code->last_polled_at && $now - $code->last_polled_at < $code->poll_interval ) {
			return self::POLL_SLOW;
		}

		return match ( $code->status ) {
			PendingCode::STATUS_APPROVED => self::POLL_APPROVED,
			PendingCode::STATUS_DENIED => self::POLL_DENIED,
			default => self::POLL_PENDING,
		};
	}

	/**
	 * A pending request by user code.
	 *
	 * @param string $user_code User code.
	 * @return PendingCode
	 * @throws ServiceError When there is none.
	 */
	private function require_pending( string $user_code ): PendingCode {
		$code = $this->find_pending( $user_code );

		if ( null === $code ) {
			throw self::gone();
		}

		return $code;
	}

	/**
	 * The error for a code that is wrong, expired or already decided.
	 *
	 * @return ServiceError
	 */
	private static function gone(): ServiceError {
		return ServiceError::not_found( 'sitechorus_connection_request_not_found', __( 'There is no waiting request with this code. Check the code your tool shows, or start the login again.', 'sitechorus' ) );
	}
}
