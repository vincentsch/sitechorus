<?php
/**
 * Registers the `sitechorus/v1` API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Auth\OAuthError;
use SiteChorus\Auth\OAuthServer;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registers every route and applies the conventions they share:
 *
 * 1. login, scope and policy action are checked before anything else,
 *    including an idempotency replay;
 * 2. writes run with `dry_run`, and without it through the idempotency keys;
 * 3. service refusals and WordPress's own errors come back with stable
 *    `sitechorus_*` codes, and 401 and 403 answers carry `WWW-Authenticate`;
 * 4. every answer carries `X-SiteChorus-Request-Id`, and every error its
 *    `request_id` and a `next_step` filled with the request's IDs;
 * 5. a dry run of a write answers `"dry_run": true` and a `summary`.
 *
 * The OAuth protocol endpoints are the exception: they answer in their
 * RFCs' formats and take part in neither the error mapping nor idempotency.
 */
final class RestApi {

	public const NAMESPACE = 'sitechorus/v1';

	/**
	 * Header with the ULID of each answer, for support and logs.
	 */
	public const REQUEST_ID_HEADER = 'X-SiteChorus-Request-Id';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ), 10, 0 );
		add_filter( 'rest_endpoints', array( self::class, 'use_discovery_as_index' ), 10, 1 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'map_request_error' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'map_dispatch_error' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'finish_response' ), 20, 3 );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve_text' ), 10, 3 );
		add_filter( 'rest_exposed_cors_headers', array( self::class, 'expose_request_id' ), 10, 1 );
		add_action( ScheduledEvents::PRUNE_IDEMPOTENCY_KEYS, array( Idempotency::class, 'prune_expired' ), 10, 0 );
	}

	/**
	 * Register every route, grouping methods that share an address.
	 */
	public static function register_routes(): void {
		$by_path = array();

		foreach ( Routes::all() as $route ) {
			$by_path[ $route->wordpress_path() ][] = $route;
		}

		foreach ( $by_path as $path => $routes ) {
			register_rest_route( self::NAMESPACE, '/' . ltrim( $path, '/' ), array_map( array( self::class, 'endpoint' ), $routes ) );
		}
	}

	/**
	 * Serve discovery at the namespace address itself, in place of
	 * WordPress's automatic namespace index.
	 *
	 * @param mixed $endpoints Endpoints by route.
	 * @return mixed
	 */
	public static function use_discovery_as_index( mixed $endpoints ): mixed {
		$root = '/' . self::NAMESPACE;

		if ( is_array( $endpoints ) && isset( $endpoints[ $root . '/' ] ) ) {
			$endpoints[ $root ] = $endpoints[ $root . '/' ];
			unset( $endpoints[ $root . '/' ] );
		}

		return $endpoints;
	}

	/**
	 * The WordPress endpoint of a route.
	 *
	 * @param Route $route Route.
	 * @return array<string,mixed>
	 */
	public static function endpoint( Route $route ): array {
		return array(
			'methods'             => $route->method,
			'callback'            => static fn ( WP_REST_Request $request ): WP_REST_Response => self::handle( $route, $request ),
			'permission_callback' => static fn ( WP_REST_Request $request ): bool|WP_Error => self::authorize( $route, Authentication::caller(), $request ),
			'args'                => $route->wordpress_args(),
		);
	}

	/**
	 * Check login, scope and policy action. A route whose scope depends on
	 * the request (`scope_for`) has it resolved here, before the handler and
	 * before any idempotency replay.
	 *
	 * @param Route                $route   Route.
	 * @param Caller               $caller  Caller.
	 * @param WP_REST_Request|null $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>>|null $request
	 * @return true|WP_Error
	 */
	public static function authorize( Route $route, Caller $caller, ?WP_REST_Request $request = null ): bool|WP_Error {
		if ( $route->is_public() ) {
			return true;
		}

		if ( ! $caller->is_logged_in() ) {
			return Errors::error( 'sitechorus_authentication_required', __( 'Log in to use this part of the SiteChorus API, with a token from a connected tool or an application password.', 'sitechorus' ), 401 );
		}

		$scope = $route->scope ?? ( null !== $route->scope_for && null !== $request ? ( $route->scope_for )( $request ) : null );

		if ( null !== $scope && ! $caller->has_scope( $scope ) ) {
			return Errors::error(
				'sitechorus_insufficient_scope',
				/* translators: %s: Scope name, such as "manage". */
				sprintf( __( 'Your login does not allow this. It needs the "%s" permission.', 'sitechorus' ), $scope->value ),
				403,
				array( 'scope' => $scope->value )
			);
		}

		if ( null !== $route->action ) {
			try {
				( new Policy() )->require_action( $caller->actor(), $route->action );
			} catch ( ServiceError $refusal ) {
				return Errors::from_service( $refusal, $caller->actor() );
			}
		}

		return true;
	}

	/**
	 * Run a route after its checks passed.
	 *
	 * @param Route           $route   Route.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	public static function handle( Route $route, WP_REST_Request $request ): WP_REST_Response {
		$caller  = Authentication::caller();
		$dry_run = $route->is_idempotent_write() && true === $request->get_param( 'dry_run' );
		$run     = static fn (): WP_REST_Response => self::respond( $route, $request, $caller, $dry_run );

		// Dry runs neither read nor store keys, so a dry run and the real call can share one.
		if ( $route->is_idempotent_write() && ! $dry_run ) {
			return ( new Idempotency() )->run( $request, $caller, $run, self::replay_check( $route, $request, $caller ) );
		}

		$response = $run();

		// Responses that hand out a secret are never stored anywhere.
		if ( $route->issues_secret ) {
			foreach ( OAuthServer::NO_STORE_HEADERS as $name => $value ) {
				$response->header( $name, $value );
			}
		}

		return $response;
	}

	/**
	 * The route's object checks, run again before an idempotency replay. The
	 * permission callback has already checked login, scope and capability.
	 *
	 * @param Route           $route   Route.
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return (callable(mixed): ?WP_REST_Response)|null
	 */
	private static function replay_check( Route $route, WP_REST_Request $request, Caller $caller ): ?callable {
		$check = $route->replay_check;

		if ( null === $check ) {
			return null;
		}

		return static function ( mixed $stored ) use ( $check, $request, $caller ): ?WP_REST_Response {
			try {
				$check( $request, $caller, $stored );
			} catch ( ServiceError $refusal ) {
				return Errors::response( Errors::from_service( $refusal, $caller->actor() ) );
			}

			return null;
		};
	}

	/**
	 * Give errors WordPress raises before the handler (invalid parameters,
	 * invalid JSON) a SiteChorus code.
	 *
	 * @param mixed           $response Response so far, or an error.
	 * @param mixed           $handler  Matched handler.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function map_request_error( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		if ( $response instanceof WP_Error && self::is_protocol_route( $request->get_route() ) ) {
			return ( new OAuthError( 'invalid_request', $response->get_error_message() ) )->to_response();
		}

		if ( $response instanceof WP_Error && self::is_own_route( $request->get_route() ) ) {
			return Errors::from_wordpress( $response );
		}

		return $response;
	}

	/**
	 * Give errors WordPress raises outside a route (failed logins, unknown
	 * routes, expired nonces) a SiteChorus code.
	 *
	 * @param mixed           $result  Response.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function map_dispatch_error( mixed $result, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		if ( ! $result instanceof WP_REST_Response || ! $result->is_error() || ! self::is_own_route( $request->get_route() ) || self::is_protocol_route( $request->get_route() ) ) {
			return $result;
		}

		$data = $result->get_data();
		$code = is_array( $data ) ? ( $data['code'] ?? '' ) : ( is_object( $data ) ? ( $data->code ?? '' ) : '' );

		if ( is_string( $code ) && Errors::is_sitechorus_code( $code ) ) {
			return self::with_authenticate_header( $result );
		}

		$error = $result->as_error();
		if ( ! $error instanceof WP_Error ) {
			return $result;
		}

		$mapped = Errors::response( Errors::from_wordpress( $error ) );

		foreach ( $result->get_headers() as $name => $value ) {
			$mapped->header( $name, $value );
		}

		return self::with_authenticate_header( $mapped );
	}

	/**
	 * Give every answer of this API a request ID, and every error of a
	 * resource route its `request_id` and `next_step`. A next step a service
	 * gave in `details.next_step` moves to `data.next_step`.
	 *
	 * @param mixed           $result  Response.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function finish_response( mixed $result, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		if ( ! $result instanceof WP_REST_Response || ! self::is_own_route( $request->get_route() ) ) {
			return $result;
		}

		$request_id = Ulid::generate()->to_string();
		$result->header( self::REQUEST_ID_HEADER, $request_id );

		if ( ! $result->is_error() || self::is_protocol_route( $request->get_route() ) ) {
			return $result;
		}

		$data = json_decode( (string) wp_json_encode( $result->get_data() ), true );

		if ( ! is_array( $data ) || ! is_string( $data['code'] ?? null ) ) {
			return $result;
		}

		$extra   = is_array( $data['data'] ?? null ) ? $data['data'] : array();
		$details = is_array( $extra['details'] ?? null ) ? $extra['details'] : array();
		$given   = is_array( $details['next_step'] ?? null ) && is_string( $details['next_step']['text'] ?? null ) ? $details['next_step']['text'] : null;
		unset( $details['next_step'] );

		$extra['status']     = $extra['status'] ?? $result->get_status();
		$extra['request_id'] = $request_id;
		$extra['details']    = (object) $details;
		$extra['next_step']  = NextStep::for_code( $data['code'], self::context( $request, $details ), $given );
		$data['data']        = $extra;

		$result->set_data( $data );

		return $result;
	}

	/**
	 * Send a successful answer of a route that does not answer JSON, such as
	 * the Markdown guide, as its text instead of a JSON string. The headers,
	 * its `Content-Type` included, are already sent.
	 *
	 * @param mixed           $served  Whether the answer was already sent.
	 * @param mixed           $result  Response.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function serve_text( mixed $served, mixed $result, WP_REST_Request $request ): mixed {
		if ( true === $served || ! $result instanceof WP_REST_Response || $result->is_error() || ! self::is_own_route( $request->get_route() ) ) {
			return $served;
		}

		$data = $result->get_data();
		$type = (string) ( $result->get_headers()['Content-Type'] ?? '' );

		if ( ! is_string( $data ) || '' === $type || str_starts_with( $type, 'application/json' ) ) {
			return $served;
		}

		if ( 'HEAD' !== $request->get_method() ) {
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text with its own Content-Type, not HTML.
		}

		return true;
	}

	/**
	 * Let browsers read the request ID header of cross-origin answers.
	 *
	 * @param mixed $headers Exposed headers.
	 * @return mixed
	 */
	public static function expose_request_id( mixed $headers ): mixed {
		if ( is_array( $headers ) ) {
			$headers[] = self::REQUEST_ID_HEADER;
		}

		return $headers;
	}

	/**
	 * Values for next-step templates: the site, the main edition, the
	 * request's URL parameters, `edition`, `key` and `only` from the query or
	 * body, and the IDs an error names in its details.
	 *
	 * @param WP_REST_Request     $request Request.
	 * @param array<string,mixed> $details Error details.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return array<string,scalar|null>
	 */
	public static function context( WP_REST_Request $request, array $details = array() ): array {
		$context = array(
			'site' => home_url(),
			'main' => ( new EditionRegistry() )->main()->id,
		);

		foreach ( $request->get_url_params() as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$context[ (string) $name ] = $value;
			}
		}

		$body = Payload::body( $request );
		foreach ( array( 'edition', 'key', 'only' ) as $name ) {
			$value = $body[ $name ] ?? $request->get_query_params()[ $name ] ?? null;

			if ( is_scalar( $value ) && ! isset( $context[ $name ] ) ) {
				$context[ $name ] = $value;
			}
		}

		foreach ( array( 'source', 'post', 'scope', 'key', 'edition', 'group', 'import' ) as $name ) {
			if ( isset( $details[ $name ] ) && is_scalar( $details[ $name ] ) && ! isset( $context[ $name ] ) ) {
				$context[ $name ] = $details[ $name ];
			}
		}

		return $context;
	}

	/**
	 * Add `WWW-Authenticate` to 401 answers and to refusals for a missing
	 * scope (RFC 6750).
	 *
	 * @param WP_REST_Response $response Error response with a SiteChorus code.
	 * @return WP_REST_Response
	 */
	private static function with_authenticate_header( WP_REST_Response $response ): WP_REST_Response {
		$data = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$code = is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';

		if ( 'sitechorus_insufficient_scope' === $code ) {
			$scope = is_array( $data ) ? (string) ( $data['data']['details']['scope'] ?? '' ) : '';
			$response->header( 'WWW-Authenticate', sprintf( 'Bearer realm="SiteChorus", error="insufficient_scope", scope="%s"', $scope ) );
		} elseif ( 'sitechorus_invalid_token' === $code ) {
			$response->header( 'WWW-Authenticate', 'Bearer realm="SiteChorus", error="invalid_token"' );
		} elseif ( 401 === $response->get_status() ) {
			$response->header( 'WWW-Authenticate', 'Bearer realm="SiteChorus"' );
		}

		return $response;
	}

	/**
	 * Whether a REST route is one of the OAuth protocol endpoints.
	 *
	 * @param string $route Route, such as `/sitechorus/v1/oauth/token`.
	 * @return bool
	 */
	public static function is_protocol_route( string $route ): bool {
		$prefix = '/' . self::NAMESPACE . '/oauth/';

		return str_starts_with( $route, $prefix ) && in_array( rtrim( substr( $route, strlen( $prefix ) ), '/' ), array( 'metadata', 'register', 'device', 'token', 'revoke' ), true );
	}

	/**
	 * Whether a REST route belongs to this API.
	 *
	 * @param string $route Route, such as `/sitechorus/v1/editions`.
	 * @return bool
	 */
	public static function is_own_route( string $route ): bool {
		$root = '/' . self::NAMESPACE;

		return $root === $route || str_starts_with( $route, $root . '/' );
	}

	/**
	 * Check the body if the route asks for it, run the handler and turn a
	 * service refusal into an error response.
	 *
	 * @param Route           $route   Route.
	 * @param WP_REST_Request $request Request.
	 * @param Caller          $caller  Caller.
	 * @param bool            $dry_run Only report.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	private static function respond( Route $route, WP_REST_Request $request, Caller $caller, bool $dry_run ): WP_REST_Response {
		if ( $route->validate_body && null !== $route->body ) {
			$valid = rest_validate_value_from_schema( Payload::body( $request ), Schemas::component( $route->body ), 'body' );

			if ( $valid instanceof WP_Error ) {
				return Errors::response(
					Errors::error(
						'sitechorus_invalid_parameter',
						/* translators: %s: What is wrong with the request body. */
						sprintf( __( 'The request body is not valid: %s', 'sitechorus' ), $valid->get_error_message() ),
						400,
						array(
							'params'         => array( 'body' => $valid->get_error_message() ),
							'wordpress_code' => (string) $valid->get_error_code(),
						)
					)
				);
			}
		}

		try {
			$response = ( $route->handler )( $request, $caller, $dry_run );
		} catch ( ServiceError $refusal ) {
			return Errors::response( Errors::from_service( $refusal, $caller->actor() ) );
		}

		return $dry_run ? self::with_summary( $response ) : $response;
	}

	/**
	 * Mark a successful dry run as one and add its summary when the service
	 * did not write one.
	 *
	 * @param WP_REST_Response $response Response of a dry run.
	 * @return WP_REST_Response
	 */
	private static function with_summary( WP_REST_Response $response ): WP_REST_Response {
		$data = $response->get_data();

		if ( $response->is_error() || ! is_array( $data ) ) {
			return $response;
		}

		$data['dry_run'] = true;

		if ( ! isset( $data['summary'] ) ) {
			$data['summary'] = DryRunSummary::of( $data );
		}

		$response->set_data( $data );

		return $response;
	}
}
