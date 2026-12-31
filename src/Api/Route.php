<?php
/**
 * One API route.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use Closure;
use SiteChorus\Security\PolicyAction;

/**
 * A route of `sitechorus/v1` as data: its address and method, the login,
 * scope and policy action it needs, its parameters and schemas, and the
 * handler. The REST registration and the OpenAPI document are both built
 * from these definitions.
 */
final class Route {

	/**
	 * Create a route.
	 *
	 * @param string                                                                            $method       HTTP method.
	 * @param string                                                                            $path         Path in OpenAPI form, such as `/editions/{id}`.
	 * @param string                                                                            $operation_id Stable operation ID.
	 * @param string                                                                            $summary      One sentence.
	 * @param string                                                                            $tag          Group in the documentation.
	 * @param Closure                                                                           $handler      Receives the request, the caller and the dry-run flag; returns the response.
	 * @param array<int,string>                                                                 $responses    Success statuses and the component schema of each.
	 * @param bool                                                                              $login        Whether a login is required.
	 * @param Scope|null                                                                        $scope        Scope required, null for none.
	 * @param PolicyAction|null                                                                 $action       Policy action performed, null for none.
	 * @param array<string,array{description:string,schema:array<string,mixed>}>                $path_params  Path parameters.
	 * @param array<string,array{description:string,schema:array<string,mixed>,required?:bool}> $query Query parameters.
	 * @param string|null                                                                       $body         Component schema of the JSON body.
	 * @param bool                                                                              $validate_body Whether to check the body against its schema before the handler.
	 * @param bool                                                                              $write        Whether the route changes something: it takes `dry_run` and `Idempotency-Key`.
	 * @param string[]                                                                          $errors       Error codes the route can answer with, besides the common ones.
	 * @phpstan-param list<string> $errors
	 * @param string                                                                            $description  Longer explanation.
	 * @param Closure|null                                                                      $replay_check For writes whose service checks the objects involved: runs those checks again before an idempotency replay and throws a ServiceError when the caller lost access. Receives the request, the caller and the stored response data.
	 * @param bool                                                                              $issues_secret Whether the response hands out a secret (a token): no dry run, no idempotency, never stored, `Cache-Control: no-store`.
	 * @param bool                                                                              $protocol     Whether this is an OAuth protocol endpoint: RFC request encodings, responses and errors, its own client authentication, no dry run or idempotency.
	 * @param string[]                                                                          $body_types   Accepted request body media types.
	 * @phpstan-param list<string> $body_types
	 * @param array<int,list<string>>                                                           $oauth_errors RFC error codes of a protocol endpoint, by HTTP status.
	 * @param Closure|null                                                                      $scope_for    For a route whose scope depends on the request: returns the scope it needs. Checked with the login, before the handler and any idempotency replay.
	 * @param array<int|string,mixed>                                                           $examples     Request and response examples: `request` (named bodies) and responses by HTTP status (named answers).
	 * @param bool                                                                              $costs_money  Whether the route may start a run with a paid source (`x-sitechorus-costs-money`).
	 * @param string                                                                            $response_type Media type of the success responses; errors are always JSON.
	 * @param bool                                                                              $idempotent   For a write: whether it takes `dry_run` and `Idempotency-Key`. Off for a write whose every call must be new, such as one that issues a fresh OAuth `state`.
	 * @phpstan-param Closure(\WP_REST_Request<array<string,mixed>>, Caller, bool): \WP_REST_Response $handler
	 * @phpstan-param (Closure(\WP_REST_Request<array<string,mixed>>, Caller, mixed): void)|null $replay_check
	 * @phpstan-param (Closure(\WP_REST_Request<array<string,mixed>>): ?Scope)|null $scope_for
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $path,
		public readonly string $operation_id,
		public readonly string $summary,
		public readonly string $tag,
		public readonly Closure $handler,
		public readonly array $responses,
		public readonly bool $login = true,
		public readonly ?Scope $scope = null,
		public readonly ?PolicyAction $action = null,
		public readonly array $path_params = array(),
		public readonly array $query = array(),
		public readonly ?string $body = null,
		public readonly bool $validate_body = false,
		public readonly bool $write = false,
		public readonly array $errors = array(),
		public readonly string $description = '',
		public readonly ?Closure $replay_check = null,
		public readonly bool $issues_secret = false,
		public readonly bool $protocol = false,
		public readonly array $body_types = array( 'application/json' ),
		public readonly array $oauth_errors = array(),
		public readonly ?Closure $scope_for = null,
		public readonly array $examples = array(),
		public readonly bool $costs_money = false,
		public readonly string $response_type = 'application/json',
		public readonly bool $idempotent = true
	) {
	}

	/**
	 * Whether the route takes `dry_run` and `Idempotency-Key`: writes, except
	 * those that hand out secrets, the protocol endpoints and writes marked
	 * as never repeated.
	 *
	 * @return bool
	 */
	public function is_idempotent_write(): bool {
		return $this->write && $this->idempotent && ! $this->issues_secret && ! $this->protocol;
	}

	/**
	 * Query parameters, with `dry_run` for writes.
	 *
	 * @return array<string,array{description:string,schema:array<string,mixed>,required?:bool}>
	 */
	public function query_params(): array {
		if ( ! $this->is_idempotent_write() ) {
			return $this->query;
		}

		return $this->query + array(
			'dry_run' => array(
				'description' => 'Report what would happen without changing anything. Also accepted in a JSON body.',
				'schema'      => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
		);
	}

	/**
	 * The route pattern WordPress matches, such as `/editions/(?P<id>[a-z0-9-]+)`.
	 *
	 * @return string
	 */
	public function wordpress_path(): string {
		$parts = preg_split( '/(\{[a-z_]+\})/', $this->path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$route = '';

		foreach ( false === $parts ? array() : $parts as $part ) {
			if ( 1 === preg_match( '/^\{([a-z_]+)\}$/', $part, $match ) ) {
				$route .= '(?P<' . $match[1] . '>' . self::pattern( $this->path_params[ $match[1] ]['schema'] ?? array() ) . ')';
			} else {
				$route .= preg_quote( $part, '@' );
			}
		}

		return $route;
	}

	/**
	 * Arguments for `register_rest_route()`: path and query parameters.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function wordpress_args(): array {
		$args = array();

		foreach ( $this->path_params as $name => $param ) {
			$args[ $name ] = $this->argument( $param['schema'], $param['description'], true );
		}

		// Required query parameters are checked by the handler, so logins are checked before them.
		foreach ( $this->query_params() as $name => $param ) {
			$args[ $name ] = $this->argument( $param['schema'], $param['description'], false );
		}

		return $args;
	}

	/**
	 * Whether the route is open to callers without a login.
	 *
	 * @return bool
	 */
	public function is_public(): bool {
		return ! $this->login && null === $this->scope;
	}

	/**
	 * A WordPress argument from a parameter schema.
	 *
	 * @param array<string,mixed> $schema      Schema.
	 * @param string              $description Description.
	 * @param bool                $required    Whether it is required.
	 * @return array<string,mixed>
	 */
	private function argument( array $schema, string $description, bool $required ): array {
		$keys = array( 'type', 'enum', 'minimum', 'maximum', 'format', 'pattern', 'default', 'minLength', 'maxLength' );

		return array_intersect_key( $schema, array_flip( $keys ) ) + array(
			'description' => $description,
			'required'    => $required,
		);
	}

	/**
	 * Route regex for a path parameter.
	 *
	 * @param array<string,mixed> $schema Parameter schema.
	 * @return string
	 */
	private static function pattern( array $schema ): string {
		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) ) {
			return implode( '|', array_map( static fn ( mixed $value ): string => preg_quote( (string) $value, '@' ), $schema['enum'] ) );
		}

		if ( 'integer' === ( $schema['type'] ?? null ) ) {
			return '[1-9][0-9]*';
		}

		if ( isset( $schema['pattern'] ) && is_string( $schema['pattern'] ) ) {
			return trim( $schema['pattern'], '^$' );
		}

		return '[^/]+';
	}
}
