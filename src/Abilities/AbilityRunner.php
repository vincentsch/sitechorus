<?php
/**
 * Runs an ability through its REST route.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Abilities;

use SiteChorus\Api\Authentication;
use SiteChorus\Api\Caller;
use SiteChorus\Api\Errors;
use SiteChorus\Api\Idempotency;
use SiteChorus\Api\RestApi;
use SiteChorus\Api\Route;
use SiteChorus\Jobs\Selection;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\Source;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Sync\SegmentPages;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * An ability runs its route: the input becomes a request for the route
 * (path parameters, query parameters, the JSON body, `dry_run`, and
 * `idempotency_key` as the `Idempotency-Key` header), dispatched as the
 * WordPress user who is logged in, never with a token. The answer then
 * passes the two `rest_post_dispatch` steps that `rest_do_request()` skips,
 * so validation, the permission policy, idempotency, dry runs, the error
 * catalogue and the answer's shape are the REST API's.
 *
 * Two rules are stricter than the REST API, as in the CLI's MCP tools: a
 * destructive ability changes the site only with `confirm: true`, and a
 * run or a take with a paid source starts only with `confirm_estimate`,
 * even where the site starts paid runs without a confirmed estimate.
 */
final class AbilityRunner {

	/**
	 * Most pages of its route an ability that reads several pages reads in
	 * one call: 1,000 parts with the route's largest page.
	 */
	public const PAGES_PER_CALL = 5;

	/**
	 * Create the runner.
	 *
	 * @param AbilityDefinition $definition Ability.
	 * @param Route             $route      Its route.
	 */
	public function __construct(
		private readonly AbilityDefinition $definition,
		private readonly Route $route
	) {
	}

	/**
	 * Whether the current WordPress user may run the ability: the login and
	 * the policy action its route checks. The route still checks the posts,
	 * terms and runs it touches.
	 *
	 * @return bool
	 */
	public function permitted(): bool {
		return true === RestApi::authorize( $this->route, self::caller() );
	}

	/**
	 * Run the ability.
	 *
	 * @param mixed $input Input WordPress validated against the input schema.
	 * @return mixed The route's answer, or a WP_Error.
	 */
	public function run( mixed $input ): mixed {
		$input   = self::to_array( $input );
		$dry_run = $this->route->is_idempotent_write() && self::flag( $input['dry_run'] ?? false );
		$request = $this->request( $input, $dry_run );

		if ( $this->definition->needs_confirm() && ! $dry_run && ! self::flag( $input['confirm'] ?? false ) ) {
			return $this->refusal(
				$request,
				Errors::error( 'sitechorus_confirmation_required', __( 'This changes the site only with confirm: true. Nothing was changed.', 'sitechorus' ), 400 )
			);
		}

		if ( AbilityDefinition::ESTIMATE_FOR_RUN === $this->definition->estimate && ! self::has_estimate( $input ) ) {
			$source = self::run_source( $input );

			if ( null !== $source && $source->capabilities()->paid ) {
				return $this->refusal(
					$request,
					Errors::error(
						'sitechorus_estimate_required',
						/* translators: %s: Translation source, such as "WordPress AI". */
						sprintf( __( '%s costs money, so sitechorus/create-job needs confirm_estimate. Nothing was started.', 'sitechorus' ), $source->label() ),
						409,
						array(
							'source'    => $source->id(),
							'next_step' => array( 'text' => __( 'Call sitechorus/estimate-job with the same arguments and show the estimate to the person. If they agree, call sitechorus/create-job again with confirm_estimate set to the estimate\'s id.', 'sitechorus' ) ),
						)
					)
				);
			}
		}

		if ( AbilityDefinition::ESTIMATE_FOR_TAKE === $this->definition->estimate && ! $dry_run && 'take' === ( $input['resolution'] ?? null ) && ! self::has_estimate( $input ) ) {
			// The take's dry run stores and answers the one-part estimate when its source is paid.
			$preview = $this->dispatch( $this->request( $input, true ) );

			if ( $preview->is_error() ) {
				return self::error( $preview );
			}

			$estimate = self::stored_estimate( $preview );

			if ( null !== $estimate ) {
				return $this->refusal(
					$request,
					Errors::error(
						'sitechorus_estimate_required',
						__( 'This take costs money, so sitechorus/resolve-conflict needs confirm_estimate. Nothing was changed.', 'sitechorus' ),
						409,
						array(
							'estimate_id' => $estimate['id'],
							'estimate'    => $estimate,
							'next_step'   => array( 'text' => __( 'Show the estimate to the person. If they agree, call sitechorus/resolve-conflict again with confirm: true and confirm_estimate set to the estimate\'s id.', 'sitechorus' ) ),
						)
					)
				);
			}
		}//end if

		if ( $this->definition->every_page ) {
			return $this->every_page( $input );
		}

		return self::answer( $this->dispatch( $request ) );
	}

	/**
	 * The caller an ability runs as: the WordPress user, whatever else the
	 * outer request carries.
	 *
	 * @return Caller
	 */
	private static function caller(): Caller {
		return Authentication::as_wordpress_login( static fn (): Caller => Authentication::caller() );
	}

	/**
	 * The request for the route.
	 *
	 * @param array<string,mixed> $input   Input.
	 * @param bool                $dry_run Whether to only report.
	 * @return WP_REST_Request
	 * @phpstan-return WP_REST_Request<array<string,mixed>>
	 */
	private function request( array $input, bool $dry_run ): WP_REST_Request {
		$path       = $this->route->path;
		$parameters = $this->route->query_params();
		$query      = array();
		$body       = array();

		foreach ( $input as $name => $value ) {
			if ( isset( $this->route->path_params[ $name ] ) ) {
				$path = str_replace( '{' . $name . '}', rawurlencode( is_scalar( $value ) ? (string) $value : '' ), $path );
			} elseif ( in_array( $name, array( 'dry_run', 'confirm', AbilitySchemas::IDEMPOTENCY_KEY ), true ) ) {
				continue;
			} elseif ( isset( $parameters[ $name ] ) ) {
				$query[ $name ] = $value;
			} elseif ( null !== $this->route->body ) {
				$body[ $name ] = $value;
			}
		}

		if ( $dry_run ) {
			$query['dry_run'] = true;
		}

		$request = new WP_REST_Request( $this->route->method, '/' . RestApi::NAMESPACE . $path );
		$request->set_query_params( $query );

		if ( null !== $this->route->body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( (object) $body ) );
		}

		$key = $input[ AbilitySchemas::IDEMPOTENCY_KEY ] ?? null;

		if ( is_string( $key ) && ! $dry_run ) {
			$request->set_header( Idempotency::HEADER, $key );
		}

		return $request;
	}

	/**
	 * Dispatch a request as the WordPress user, with the error mapping and
	 * the request ID and next step that `rest_post_dispatch` adds.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_REST_Response
	 */
	private function dispatch( WP_REST_Request $request ): WP_REST_Response {
		$server   = rest_get_server();
		$response = Authentication::as_wordpress_login( static fn (): WP_REST_Response => rest_do_request( $request ) );

		return self::finished( RestApi::finish_response( RestApi::map_dispatch_error( $response, $server, $request ), $server, $request ) );
	}

	/**
	 * A refusal of the ability, with the request ID and next step of any
	 * other error of the route.
	 *
	 * @param WP_REST_Request $request Request the ability would have sent.
	 * @param WP_Error        $error   Refusal.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return WP_Error
	 */
	private function refusal( WP_REST_Request $request, WP_Error $error ): WP_Error {
		return self::error( self::finished( RestApi::finish_response( Errors::response( $error ), rest_get_server(), $request ) ) );
	}

	/**
	 * Read up to `PAGES_PER_CALL` pages of the route, from the input's
	 * `cursor` or the first page, and answer one document with their parts,
	 * as the CLI's `segments get` joins them: the first page's fields, every
	 * page's parts, and the next cursor when parts are left (null once the
	 * last page was read).
	 *
	 * @param array<string,mixed> $input Input.
	 * @return mixed
	 */
	private function every_page( array $input ): mixed {
		$pages  = array();
		$seen   = array();
		$read   = 0;
		$cursor = is_string( $input['cursor'] ?? null ) && '' !== $input['cursor'] ? $input['cursor'] : null;
		unset( $input['cursor'] );

		do {
			$query = array( 'limit' => SegmentPages::LIMIT_MAX ) + $input;

			if ( null !== $cursor ) {
				$query['cursor'] = $cursor;
			}

			$request  = $this->request( $query, false );
			$response = $this->dispatch( $request );

			if ( $response->is_error() ) {
				return self::error( $response );
			}

			$page   = json_decode( (string) wp_json_encode( $response->get_data() ) );
			$first  = $pages[0] ?? $page;
			$cursor = $page instanceof stdClass && is_string( $page->next_cursor ?? null ) && '' !== $page->next_cursor ? $page->next_cursor : null;
			$fits   = $page instanceof stdClass && $first instanceof stdClass && ( $page->batch_id ?? null ) === ( $first->batch_id ?? null ) && ( $page->source_fingerprint ?? null ) === ( $first->source_fingerprint ?? null );

			if ( ! $page instanceof stdClass || ! $fits || ( null !== $cursor && isset( $seen[ $cursor ] ) ) ) {
				return $this->refusal(
					$request,
					Errors::error(
						'sitechorus_source_changed',
						__( 'The pages of parts did not fit together, so the original may have changed while they were read.', 'sitechorus' ),
						409,
						array( 'next_step' => array( 'text' => __( 'Call sitechorus/get-segments again to read every part from the first page.', 'sitechorus' ) ) )
					)
				);
			}

			$pages[] = $page;

			if ( null !== $cursor ) {
				$seen[ $cursor ] = true;
			}
		} while ( null !== $cursor && ++$read < self::PAGES_PER_CALL );

		$joined   = $pages[0];
		$segments = array();

		foreach ( $pages as $page ) {
			$segments = array_merge( $segments, is_array( $page->segments ?? null ) ? $page->segments : array() );
		}

		$joined->segments = $segments;

		if ( property_exists( $joined, 'next_cursor' ) ) {
			$joined->next_cursor = $cursor;
		}

		return $joined;
	}

	/**
	 * The answer of a finished response: its data with objects as objects,
	 * so an empty object stays one, or a WP_Error.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return mixed
	 */
	private static function answer( WP_REST_Response $response ): mixed {
		if ( $response->is_error() ) {
			return self::error( $response );
		}

		return json_decode( (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * An error response as a WP_Error: the catalogue code, as data what the
	 * REST error carries (status, details, next step and request ID), and
	 * as message the sentence followed by the next step's text, so an agent
	 * sees what to do next where a client shows only the message.
	 *
	 * @param WP_REST_Response $response Error response.
	 * @return WP_Error
	 */
	private static function error( WP_REST_Response $response ): WP_Error {
		$data    = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$data    = is_array( $data ) ? $data : array();
		$extra   = is_array( $data['data'] ?? null ) ? $data['data'] : array();
		$message = is_string( $data['message'] ?? null ) ? $data['message'] : '';
		$next    = is_array( $extra['next_step'] ?? null ) && is_string( $extra['next_step']['text'] ?? null ) ? $extra['next_step']['text'] : '';

		$extra['status']  = $extra['status'] ?? $response->get_status();
		$extra['details'] = (object) ( is_array( $extra['details'] ?? null ) ? $extra['details'] : array() );

		return new WP_Error( is_string( $data['code'] ?? null ) ? $data['code'] : 'sitechorus_request_failed', trim( $message . ' ' . $next ), $extra );
	}

	/**
	 * A finished answer as a response.
	 *
	 * @param mixed $result What the REST steps returned.
	 * @return WP_REST_Response
	 */
	private static function finished( mixed $result ): WP_REST_Response {
		if ( $result instanceof WP_REST_Response ) {
			return $result;
		}

		return $result instanceof WP_Error ? Errors::response( $result ) : new WP_REST_Response( $result );
	}

	/**
	 * A boolean input as WordPress validated it: true, or `"true"` and `"1"`
	 * from a query string.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function flag( mixed $value ): bool {
		return is_bool( $value ) ? $value : is_scalar( $value ) && in_array( strtolower( (string) $value ), array( 'true', '1' ), true );
	}

	/**
	 * Whether the input names an estimate to confirm.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return bool
	 */
	private static function has_estimate( array $input ): bool {
		return is_string( $input['confirm_estimate'] ?? null ) && '' !== trim( $input['confirm_estimate'] );
	}

	/**
	 * The source a run would use: the one named, or for a retry of failed
	 * items without one, the source of the run it retries. Null when it is
	 * not known; the route then refuses the request itself.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return Source|null
	 */
	private static function run_source( array $input ): ?Source {
		$id = is_string( $input['source'] ?? null ) ? $input['source'] : '';

		if ( '' === $id ) {
			$selection = is_array( $input['selection'] ?? null ) ? $input['selection'] : array();
			$retried   = $selection[ Selection::FAILED_OF ] ?? null;
			$id        = is_string( $retried ) && '' !== $retried ? ( ( new JobsTable() )->find( $retried )->source ?? '' ) : '';
		}

		return '' === $id ? null : ( new Registry() )->find( $id );
	}

	/**
	 * The estimate a dry run stored, which only a paid source's dry run
	 * does; null for a free source, nothing to do, or a part the original
	 * no longer has.
	 *
	 * @param WP_REST_Response $preview Successful dry run.
	 * @return array<string,mixed>|null
	 */
	private static function stored_estimate( WP_REST_Response $preview ): ?array {
		$data     = json_decode( (string) wp_json_encode( $preview->get_data() ), true );
		$estimate = is_array( $data ) ? ( $data['estimate'] ?? null ) : null;

		return is_array( $estimate ) && is_string( $estimate['id'] ?? null ) && '' !== $estimate['id'] ? $estimate : null;
	}

	/**
	 * Input as an array with string keys; objects inside become arrays, as
	 * in a decoded JSON body.
	 *
	 * @param mixed $input Input.
	 * @return array<string,mixed>
	 */
	private static function to_array( mixed $input ): array {
		$decoded = json_decode( (string) wp_json_encode( $input ), true );

		return is_array( $decoded ) ? array_filter( $decoded, 'is_string', ARRAY_FILTER_USE_KEY ) : array();
	}
}
