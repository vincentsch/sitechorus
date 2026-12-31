<?php
/**
 * Idempotency keys for API writes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Storage\IdempotencyTable;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Runs a write at most once per `Idempotency-Key`.
 *
 * - A key belongs to its caller (the user, and the connection for token
 *   logins); two callers using the same key never see each other's results.
 * - The record holds the method, the route with its URL parameters and a
 *   hash of the effective parameters (query string and body together).
 * - The first request claims the key atomically before it changes anything.
 *   A duplicate arriving while it runs gets 409
 *   `sitechorus_idempotency_in_progress` with `Retry-After`. A claim left by a
 *   request that crashed expires after five minutes.
 * - A repeat within 24 hours with the same fingerprint gets the first
 *   response again, with `Idempotent-Replayed: true`; a different fingerprint
 *   gets 409 `sitechorus_idempotency_conflict`. Refusals are stored too.
 *
 * Callers run the login, scope and permission checks first, and leave dry
 * runs out entirely. Routes whose services also check the objects involved
 * pass a check that runs again before a stored response is handed out, so a
 * replay never outlives the caller's access to those objects.
 */
final class Idempotency {

	public const HEADER          = 'Idempotency-Key';
	public const REPLAYED_HEADER = 'Idempotent-Replayed';
	public const RETENTION       = 86400;
	// 24 hours.
	public const ABANDON_AFTER = 300;
	// Five minutes.
	public const RETRY_AFTER = 5;

	/**
	 * Parameters that only steer WordPress's REST transport.
	 */
	private const TRANSPORT_PARAMS = array( 'rest_route', '_wpnonce', '_method', '_envelope', '_jsonp' );

	/**
	 * Key storage.
	 *
	 * @var IdempotencyTable
	 */
	private IdempotencyTable $table;

	/**
	 * Create the runner.
	 *
	 * @param IdempotencyTable|null $table Key storage.
	 */
	public function __construct( ?IdempotencyTable $table = null ) {
		$this->table = $table ?? new IdempotencyTable();
	}

	/**
	 * Run a write, or answer from its stored record.
	 *
	 * @param WP_REST_Request              $request       Request.
	 * @param Caller                       $caller        Caller, already checked.
	 * @param callable(): WP_REST_Response $handler       Runs the write.
	 * @param callable|null                $before_replay Checks the caller again before a stored response is returned; returns a refusal to send instead, or null.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @phpstan-param (callable(mixed): ?WP_REST_Response)|null $before_replay
	 * @return WP_REST_Response
	 * @throws Throwable When the write fails unexpectedly; the claim is given back first.
	 */
	public function run( WP_REST_Request $request, Caller $caller, callable $handler, ?callable $before_replay = null ): WP_REST_Response {
		$key = $request->get_header( self::HEADER );

		if ( null === $key ) {
			return $handler();
		}

		if ( 1 !== preg_match( '/^[\x21-\x7E]{1,255}$/', $key ) ) {
			return Errors::response(
				Errors::error( 'sitechorus_invalid_idempotency_key', __( 'The Idempotency-Key header must be 1 to 255 visible ASCII characters.', 'sitechorus' ), 400 )
			);
		}

		$key_hash    = hash( 'sha256', $caller->idempotency_owner() . "\n" . $key );
		$method      = $request->get_method();
		$route       = $request->get_route();
		$fingerprint = self::fingerprint( $request );
		$existing    = $this->table->claim( $key_hash, $caller->user_id, $caller->connection, $method, $route, $fingerprint, self::RETENTION, self::ABANDON_AFTER );

		if ( null !== $existing ) {
			return $this->answer_repeat( $existing, $method, $route, $fingerprint, $before_replay );
		}

		try {
			$response = $handler();
		} catch ( Throwable $failure ) {
			$this->table->release( $key_hash );
			throw $failure;
		}

		$this->table->complete( $key_hash, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response;
	}

	/**
	 * Hash of the effective request parameters: query string and body
	 * together, with keys sorted, so a DELETE whose options are query
	 * parameters is covered too. URL parameters are part of the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return string
	 */
	public static function fingerprint( WP_REST_Request $request ): string {
		$json   = $request->get_json_params();
		$params = array_merge(
			$request->get_query_params(),
			$request->get_body_params(),
			is_array( $json ) ? $json : array()
		);

		foreach ( self::TRANSPORT_PARAMS as $name ) {
			unset( $params[ $name ] );
		}

		return hash( 'sha256', (string) wp_json_encode( self::canonical( $params ) ) );
	}

	/**
	 * Remove records older than the retention. Runs daily.
	 *
	 * @return int Number of records removed.
	 */
	public function prune(): int {
		return $this->table->prune( self::RETENTION );
	}

	/**
	 * Daily cleanup callback.
	 */
	public static function prune_expired(): void {
		( new self() )->prune();
	}

	/**
	 * Answer a request whose key already has a record.
	 *
	 * @param array{method:string,route:string,fingerprint:string,state:string,status_code:int,response:?string,created_at:string} $existing Record.
	 * @param string                                                                                                               $method      HTTP method.
	 * @param string                                                                                                               $route       Route.
	 * @param string                                                                                                               $fingerprint Fingerprint.
	 * @param callable|null                                                                                                        $before_replay Check before a stored response is returned.
	 * @phpstan-param (callable(mixed): ?WP_REST_Response)|null $before_replay
	 * @return WP_REST_Response
	 */
	private function answer_repeat( array $existing, string $method, string $route, string $fingerprint, ?callable $before_replay ): WP_REST_Response {
		if ( $existing['method'] !== $method || $existing['route'] !== $route || ! hash_equals( $existing['fingerprint'], $fingerprint ) ) {
			return Errors::response(
				Errors::error(
					'sitechorus_idempotency_conflict',
					__( 'This Idempotency-Key was already used for a different request. Use a new key for a new request.', 'sitechorus' ),
					409,
					array(
						'method' => $existing['method'],
						'route'  => $existing['route'],
					)
				)
			);
		}

		if ( IdempotencyTable::STATE_DONE !== $existing['state'] ) {
			$response = Errors::response(
				Errors::error( 'sitechorus_idempotency_in_progress', __( 'A request with this Idempotency-Key is still running. Try again in a few seconds.', 'sitechorus' ), 409 )
			);
			$response->header( 'Retry-After', (string) self::RETRY_AFTER );

			return $response;
		}

		if ( null !== $before_replay ) {
			// A refusal here is not stored: the record stays for when access returns.
			$refusal = $before_replay( null === $existing['response'] ? null : json_decode( $existing['response'], true ) );

			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		$response = new WP_REST_Response( null === $existing['response'] ? null : json_decode( $existing['response'] ), $existing['status_code'] );
		$response->header( self::REPLAYED_HEADER, 'true' );

		return $response;
	}

	/**
	 * A value with the keys of every map sorted.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonical( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}

		return array_map( array( self::class, 'canonical' ), $value );
	}
}
