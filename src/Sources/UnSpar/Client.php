<?php
/**
 * Every call to UnSpar.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Jobs\NamedLock;
use SiteChorus\Security\SecretBox;
use SiteChorus\Sources\SourceFailure;

/**
 * The one transport to UnSpar: `wp_remote_request()` with a 15-second
 * timeout, the user agent `SiteChorus/{version}; {home host}`, JSON bodies
 * (form fields for the OAuth token endpoint, as the standard asks) and
 * `Authorization: Bearer` with the access token or the API key. Tests
 * replace the transport through the `pre_http_request` filter.
 *
 * `api()` calls UnSpar with the stored connection:
 *
 * - it makes no call at all when the connection was made for another site
 *   address (a copied site), and checks that before any secret is opened;
 * - an access token less than a minute from its expiry is refreshed
 *   first; a `401` refreshes once and repeats the call;
 * - refreshes run under a named lock and read the tokens again after
 *   taking it, so two background actions end with one valid pair;
 * - a failed refresh ends the connection (`expired` when the connection's
 *   expiry has passed, else `revoked`), and so do secrets that cannot be
 *   opened (`secrets_unreadable`) and a key that answers `401`.
 *
 * Every failure is a `SourceFailure` with a catalogue code and a sentence,
 * never UnSpar's raw answer.
 *
 * @phpstan-type Response array{status:int,data:array<string,mixed>,headers:array<string,string>}
 */
final class Client {

	public const TIMEOUT = 15;

	/**
	 * Seconds before its expiry at which an access token is refreshed.
	 */
	private const REFRESH_MARGIN = MINUTE_IN_SECONDS;

	/**
	 * Days a connection lives after its last refresh (the contract's lifetime).
	 */
	private const CONNECTION_DAYS = 30;

	/**
	 * Where UnSpar is.
	 *
	 * @var Address
	 */
	public readonly Address $address;

	/**
	 * The stored connection.
	 *
	 * @var Connection
	 */
	public readonly Connection $connection;

	/**
	 * Secret box.
	 *
	 * @var SecretBox
	 */
	private SecretBox $box;

	/**
	 * The lock of refreshes.
	 *
	 * @var NamedLock|null
	 */
	private ?NamedLock $lock;

	/**
	 * Create the client.
	 *
	 * @param Address|null    $address    UnSpar's address.
	 * @param Connection|null $connection Stored connection.
	 * @param SecretBox|null  $box        Secret box.
	 * @param NamedLock|null  $lock       Refresh lock; the database lock when null.
	 */
	public function __construct( ?Address $address = null, ?Connection $connection = null, ?SecretBox $box = null, ?NamedLock $lock = null ) {
		$this->address    = $address ?? new Address();
		$this->connection = $connection ?? new Connection( $this->address );
		$this->box        = $box ?? new SecretBox();
		$this->lock       = $lock;
	}

	/**
	 * The secret box the connection's secrets are sealed with.
	 *
	 * @return SecretBox
	 */
	public function box(): SecretBox {
		return $this->box;
	}

	/**
	 * Send one request.
	 *
	 * @param string              $method  HTTP method.
	 * @param string              $url     Address on UnSpar.
	 * @param array<string,mixed> $options `json` (body), `raw` (a JSON body already encoded), `form` (form fields), `bearer` (token or key), `headers`.
	 * @return Response
	 * @throws SourceFailure `sitechorus_unspar_unreachable` when UnSpar did not answer.
	 */
	public function send( string $method, string $url, array $options = array() ): array {
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => self::user_agent(),
		);

		if ( is_string( $options['bearer'] ?? null ) && '' !== $options['bearer'] ) {
			$headers['Authorization'] = 'Bearer ' . $options['bearer'];
		}

		$body = null;

		if ( is_array( $options['form'] ?? null ) ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
			$body                    = http_build_query( $options['form'], '', '&', PHP_QUERY_RFC3986 );
		} elseif ( is_string( $options['raw'] ?? null ) ) {
			// A body built and stored before, sent byte for byte (the one safe resend).
			$headers['Content-Type'] = 'application/json';
			$body                    = $options['raw'];
		} elseif ( array_key_exists( 'json', $options ) ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = self::encode( $options['json'] );
		}

		foreach ( is_array( $options['headers'] ?? null ) ? $options['headers'] : array() as $name => $value ) {
			$headers[ (string) $name ] = (string) $value;
		}

		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
		);

		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			$failure = self::unreachable();
			throw $failure;
		}

		$data    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$headers = array();

		foreach ( array( 'retry-after', 'content-type' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );

			if ( is_string( $value ) && '' !== $value ) {
				$headers[ $name ] = $value;
			}
		}

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'data'    => is_array( $data ) ? $data : array(),
			'headers' => $headers,
		);
	}

	/**
	 * Call the API with a credential that is not stored yet (while
	 * connecting). Rate limits and server errors become failures; other
	 * answers are returned for the caller to read.
	 *
	 * @param string                   $method      HTTP method.
	 * @param string                   $path        Path below `/api/v1`.
	 * @param string                   $credential  Access token or API key.
	 * @param array<string,mixed>|null $json        Body.
	 * @param string                   $idempotency `Idempotency-Key`, empty for none.
	 * @return Response
	 * @throws SourceFailure When UnSpar did not answer, asked to slow down or failed.
	 */
	public function call_with( string $method, string $path, string $credential, ?array $json = null, string $idempotency = '' ): array {
		$response = $this->send( $method, $this->address->api( $path ), self::options( $credential, $json, $idempotency ) );

		self::check_transient( $response );

		return $response;
	}

	/**
	 * Call the API with the stored connection.
	 *
	 * @param string                          $method      HTTP method.
	 * @param string                          $path        Path below `/api/v1`.
	 * @param array<string,mixed>|string|null $json        Body, or a JSON body already encoded.
	 * @param string                          $idempotency `Idempotency-Key`, empty for none.
	 * @return Response
	 * @throws SourceFailure When there is no usable connection, UnSpar did not answer, asked to slow down or failed.
	 */
	public function api( string $method, string $path, array|string|null $json = null, string $idempotency = '' ): array {
		$connection = $this->usable();

		if ( Connection::KIND_KEY === $connection['kind'] ) {
			$key      = $this->open( $connection['api_key'] );
			$response = $this->send( $method, $this->address->api( $path ), self::options( $key, $json, $idempotency ) );

			if ( 401 === $response['status'] ) {
				$failure = $this->end_connection( Connection::ENDED_REVOKED );
				throw $failure;
			}

			self::check_transient( $response );

			return $response;
		}

		$token    = $connection['access_expires_at'] - self::REFRESH_MARGIN <= time() ? $this->refresh( $connection['access_token'] ) : $this->open( $connection['access_token'] );
		$response = $this->send( $method, $this->address->api( $path ), self::options( $token, $json, $idempotency ) );

		if ( 401 === $response['status'] ) {
			$used     = (string) ( $this->connection->connection( true )['access_token'] ?? $connection['access_token'] );
			$token    = $this->refresh( $used );
			$response = $this->send( $method, $this->address->api( $path ), self::options( $token, $json, $idempotency ) );

			if ( 401 === $response['status'] ) {
				$failure = $this->end_connection( Connection::ENDED_REVOKED );
				throw $failure;
			}
		}

		self::check_transient( $response );

		return $response;
	}

	/**
	 * Refresh the access token under the lock and return the new one. When
	 * another request refreshed it meanwhile, its token is used instead.
	 *
	 * @param string $used The sealed access token the caller has.
	 * @return string Access token.
	 * @throws SourceFailure When the refresh failed or the connection ended.
	 */
	public function refresh( string $used ): string {
		$lock = $this->lock ?? new NamedLock( 'unspar', 10 );

		if ( ! $lock->acquire( 'refresh' ) ) {
			$failure = self::unreachable();
			throw $failure;
		}

		try {
			$connection = $this->usable( true );

			// Another request refreshed while this one waited: use its token.
			if ( $connection['access_token'] !== $used && $connection['access_expires_at'] - self::REFRESH_MARGIN > time() ) {
				return $this->open( $connection['access_token'] );
			}

			$refresh = $this->open( $connection['refresh_token'] );
			$pair    = ( new OAuthFlow( $this ) )->refresh( $refresh );

			if ( null === $pair ) {
				$expires = is_string( $connection['expires_at'] ) ? strtotime( $connection['expires_at'] ) : false;

				$failure = $this->end_connection( false !== $expires && $expires <= time() ? Connection::ENDED_EXPIRED : Connection::ENDED_REVOKED );
				throw $failure;
			}

			$this->connection->update(
				array(
					'access_token'      => $this->box->seal( $pair['access_token'] ),
					'refresh_token'     => $this->box->seal( $pair['refresh_token'] ),
					'access_expires_at' => time() + $pair['expires_in'],
					'expires_at'        => gmdate( 'Y-m-d\TH:i:s\Z', time() + self::CONNECTION_DAYS * DAY_IN_SECONDS ),
				)
			);

			return $pair['access_token'];
		} finally {
			$lock->release( 'refresh' );
		}//end try
	}

	/**
	 * The stored connection when it may be used: connected, and made for
	 * this site's address. The address is compared before any secret is
	 * opened, so a copied site reports the true reason.
	 *
	 * @param bool $fresh Read it past the cache.
	 * @return array{kind:string,access_token:string,refresh_token:string,access_expires_at:int,api_key:string,connected_site_id:string,site_url:string,user_id:int,connected_at:string,approved_at:string|null,expires_at:string|null,record:string}
	 * @throws SourceFailure `sitechorus_source_unavailable` when there is none or it belongs to another address.
	 */
	public function usable( bool $fresh = false ): array {
		$connection = $this->connection->connection( $fresh );

		if ( null === $connection ) {
			$ended = $this->connection->ended();

			$failure = null === $ended
				? SourceFailure::not_charged( 'sitechorus_source_unavailable', UnSparSource::next_step_for( UnSparSource::REASON_NOT_CONNECTED ), false, array( 'reason' => UnSparSource::REASON_NOT_CONNECTED ) )
				: SourceFailure::not_charged(
					'sitechorus_source_unavailable',
					UnSparSource::ended_sentence( $ended ),
					false,
					array(
						'reason' => UnSparSource::REASON_CONNECTION_ENDED,
						'why'    => $ended['why'],
					)
				);
			throw $failure;
		}

		if ( ! Connection::belongs_here( $connection ) ) {
			$failure = SourceFailure::not_charged( 'sitechorus_source_unavailable', UnSparSource::other_site_sentence( $connection['site_url'] ), false, array( 'reason' => UnSparSource::REASON_OTHER_SITE ) );
			throw $failure;
		}

		return $connection;
	}

	/**
	 * End the connection and the failure that says so.
	 *
	 * @param string $why `expired`, `revoked` or `secrets_unreadable`.
	 * @return SourceFailure
	 */
	public function end_connection( string $why ): SourceFailure {
		$kind = $this->connection->connection( true )['kind'] ?? Connection::KIND_OAUTH;

		if ( $this->connection->end( $why ) ) {
			ConnectionActivity::ended( $why, $kind );
		}

		$ended = $this->connection->ended() ?? array(
			'why'  => $why,
			'kind' => $kind,
			'at'   => '',
		);

		return SourceFailure::not_charged(
			'sitechorus_source_unavailable',
			UnSparSource::ended_sentence( $ended ),
			false,
			array(
				'reason' => UnSparSource::REASON_CONNECTION_ENDED,
				'why'    => $why,
			)
		);
	}

	/**
	 * The failure for an answer UnSpar refused: never its own text.
	 *
	 * @param array $response Answer.
	 * @phpstan-param Response $response
	 * @return SourceFailure
	 */
	public static function refused( array $response ): SourceFailure {
		return SourceFailure::not_charged(
			'sitechorus_source_failed',
			__( 'UnSpar refused the request. Try again, or connect again in Translation sources.', 'sitechorus' ),
			false,
			array(
				'reason'      => SourceFailure::REASON_REFUSED,
				'status'      => $response['status'],
				'unspar_code' => self::error_code( $response ),
			)
		);
	}

	/**
	 * UnSpar's error code of an answer (`error.code` of the API, `error`
	 * of OAuth), empty when there is none.
	 *
	 * @param array $response Answer.
	 * @phpstan-param Response $response
	 * @return string
	 */
	public static function error_code( array $response ): string {
		$error = $response['data']['error'] ?? null;

		if ( is_array( $error ) && is_string( $error['code'] ?? null ) ) {
			return sanitize_key( $error['code'] );
		}

		return is_string( $error ) ? sanitize_key( $error ) : '';
	}

	/**
	 * The failure of a call UnSpar did not answer.
	 *
	 * @return SourceFailure
	 */
	public static function unreachable(): SourceFailure {
		return SourceFailure::not_charged( 'sitechorus_unspar_unreachable', __( 'UnSpar did not answer. Try again in a minute.', 'sitechorus' ), true, array( 'reason' => SourceFailure::REASON_NO_ANSWER ) );
	}

	/**
	 * `SiteChorus/{version}; {home host}`.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'SiteChorus/' . ( defined( 'SITECHORUS_VERSION' ) ? (string) SITECHORUS_VERSION : '0' ) . '; ' . (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Throw for answers that say "later": a rate limit (retryable after
	 * `Retry-After`) and server errors.
	 *
	 * @param array $response Answer.
	 * @phpstan-param Response $response
	 * @throws SourceFailure When the answer is one of them.
	 */
	private static function check_transient( array $response ): void {
		if ( 429 === $response['status'] ) {
			$after   = $response['headers']['retry-after'] ?? '';
			$failure = SourceFailure::not_charged(
				'sitechorus_rate_limited',
				__( 'UnSpar asked to slow down. Try again in a minute.', 'sitechorus' ),
				true,
				array( 'retry_after' => ctype_digit( $after ) ? (int) $after : 60 )
			);
			throw $failure;
		}

		if ( $response['status'] >= 500 || 0 === $response['status'] ) {
			$failure = SourceFailure::not_charged(
				'sitechorus_source_failed',
				__( 'UnSpar did not answer. Try again in a minute.', 'sitechorus' ),
				503 === $response['status'],
				array(
					'reason' => SourceFailure::REASON_NO_ANSWER,
					'status' => $response['status'],
				)
			);
			throw $failure;
		}
	}

	/**
	 * Open a sealed secret of the connection, or end it when it cannot be read.
	 *
	 * @param string $sealed Sealed secret.
	 * @return string
	 * @throws SourceFailure When the secret cannot be opened.
	 */
	private function open( string $sealed ): string {
		$secret = '' === $sealed ? null : $this->box->open( $sealed );

		if ( null === $secret || '' === $secret ) {
			$failure = $this->end_connection( Connection::ENDED_SECRETS );
			throw $failure;
		}

		return $secret;
	}

	/**
	 * A JSON body as SiteChorus sends it to UnSpar.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	public static function encode( mixed $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Request options of an API call.
	 *
	 * @param string                          $credential  Bearer.
	 * @param array<string,mixed>|string|null $json        Body, or a JSON body already encoded.
	 * @param string                          $idempotency `Idempotency-Key`.
	 * @return array<string,mixed>
	 */
	private static function options( string $credential, array|string|null $json, string $idempotency ): array {
		$options = array( 'bearer' => $credential );

		if ( is_string( $json ) ) {
			$options['raw'] = $json;
		} elseif ( null !== $json ) {
			$options['json'] = $json;
		}

		if ( '' !== $idempotency ) {
			$options['headers'] = array( 'Idempotency-Key' => $idempotency );
		}

		return $options;
	}
}
