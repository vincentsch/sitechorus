<?php
/**
 * The OpenAPI document.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

/**
 * Builds the OpenAPI 3.1 document of `sitechorus/v1` from the route
 * definitions, the schemas and the error catalogue. It needs no WordPress
 * functions, so `composer run openapi` writes the same document to
 * `docs/openapi.json` without a running site; only `servers` differs.
 */
final class OpenApi {

	public const VERSION = '3.1.0';

	/**
	 * Statuses whose error responses every route documents.
	 */
	private const COMMON_ERRORS = array( 'sitechorus_invalid_parameter', 'sitechorus_invalid_json', 'sitechorus_route_not_found', 'sitechorus_request_failed' );

	/**
	 * Error codes of a bearer token that cannot be used, on every resource route.
	 */
	private const TOKEN_ERRORS = array( 'sitechorus_invalid_token', 'sitechorus_https_required' );

	/**
	 * Error codes of routes that need a login.
	 */
	private const LOGIN_ERRORS = array( 'sitechorus_authentication_required', 'sitechorus_authentication_failed', 'sitechorus_invalid_nonce' );

	/**
	 * Error codes of routes with a scope and a policy action.
	 */
	private const PERMISSION_ERRORS = array( 'sitechorus_insufficient_scope', 'sitechorus_forbidden' );

	/**
	 * Error codes of writes taking an `Idempotency-Key`.
	 */
	private const IDEMPOTENCY_ERRORS = array( 'sitechorus_invalid_idempotency_key', 'sitechorus_idempotency_conflict', 'sitechorus_idempotency_in_progress' );

	/**
	 * The document.
	 *
	 * @param list<array<string,mixed>> $servers        Server objects.
	 * @param string                    $plugin_version Plugin version.
	 * @param array<string,string>      $oauth          The site's `authorization` (consent screen) and `token` addresses; example addresses when empty.
	 * @return array<string,mixed>
	 */
	public static function document( array $servers, string $plugin_version, array $oauth = array() ): array {
		$oauth += array(
			'authorization' => 'https://example.com/wp-admin/admin.php?page=sitechorus-authorize',
			'token'         => 'https://example.com/wp-json/sitechorus/v1/oauth/token',
		);

		$paths = array();

		foreach ( Routes::all() as $route ) {
			$paths[ $route->path ][ strtolower( $route->method ) ] = self::operation( $route );
		}

		return array(
			'openapi'             => self::VERSION,
			'info'                => array(
				'title'       => 'SiteChorus API',
				'version'     => $plugin_version,
				'summary'     => 'Editions, translation groups, content state and settings of a SiteChorus site.',
				'description' => self::description(),
				'license'     => array(
					'name'       => 'GNU General Public License v3.0 or later',
					'identifier' => 'GPL-3.0-or-later',
				),
			),
			'jsonSchemaDialect'   => 'https://spec.openapis.org/oas/3.1/dialect/base',
			'servers'             => $servers,
			'tags'                => array(
				array( 'name' => 'Site' ),
				array( 'name' => 'Editions' ),
				array( 'name' => 'Content' ),
				array(
					'name'        => 'Media',
					'description' => 'The alt text, caption, title and description of media files in each language.',
				),
				array(
					'name'        => 'Menus',
					'description' => 'Classic menus and their versions in each language, which replace them on that language\'s pages.',
				),
				array(
					'name'        => 'Site texts',
					'description' => 'The site title, the tagline and other registered texts in each language.',
				),
				array(
					'name'        => 'Strings',
					'description' => 'Texts of the active theme and plugins and of the site, translated per language and compiled into files WordPress loads before the language packs.',
				),
				array(
					'name'        => 'Search engines',
					'description' => 'What front-end pages tell search engines: robots answers, canonical addresses and hreflang links.',
				),
				array(
					'name'        => 'Switcher',
					'description' => 'Where the language switcher is on the site, and adding it to the header or a menu in one step.',
				),
				array(
					'name'        => 'Sync',
					'description' => 'Translating a post yourself: fetch its parts, translate them, send them back, and see what changed since.',
				),
				array(
					'name'        => 'Jobs',
					'description' => 'Translation runs in the background with a source: estimate, confirm, follow, stop and retry. Operations that may spend money carry `x-sitechorus-costs-money: true`.',
				),
				array(
					'name'        => 'Sources',
					'description' => 'Translation sources (by hand, coding agent, WordPress AI): readiness, monthly caps and a test.',
				),
				array(
					'name'        => 'Imports',
					'description' => 'Taking over a site from another multilingual plugin (Polylang): a preview first, then an import in the background that keeps every address and ID.',
				),
				array(
					'name'        => 'Export',
					'description' => 'Everything SiteChorus knows about a site as one JSON document, for people who manage; never a key, a token or a person.',
				),
				array( 'name' => 'Groups' ),
				array( 'name' => 'Settings' ),
				array( 'name' => 'Activity' ),
				array( 'name' => 'Connected tools' ),
				array(
					'name'        => 'OAuth',
					'description' => 'The OAuth 2.1 protocol endpoints. They follow their RFCs: form-encoded requests (JSON where noted), RFC responses and `{ "error", "error_description" }` errors, client authentication with `client_id`, `Cache-Control: no-store`, and neither dry runs nor idempotency.',
				),
			),
			'paths'               => $paths,
			'components'          => array(
				'schemas'         => Schemas::components(),
				'securitySchemes' => array(
					'oauth2'              => array(
						'type'        => 'oauth2',
						'description' => 'OAuth 2.1 with public clients. Tools without a browser use the device flow (`POST /oauth/device`, then poll `POST /oauth/token`). Access tokens start with `sc_at_`. Scopes never exceed the user\'s capabilities, which are checked on every request.',
						'flows'       => array(
							'authorizationCode' => array(
								'authorizationUrl' => $oauth['authorization'],
								'tokenUrl'         => $oauth['token'],
								'refreshUrl'       => $oauth['token'],
								'scopes'           => array_combine(
									Scope::names(),
									array_map( static fn ( Scope $scope ): string => $scope->description(), Scope::cases() )
								),
							),
						),
					),
					'bearerToken'         => array(
						'type'        => 'http',
						'scheme'      => 'bearer',
						'description' => 'An OAuth access token (`sc_at_...`) or a personal access token (`sc_pat_...`) in `Authorization: Bearer ...`, or in `X-SiteChorus-Authorization: Bearer ...` where the host strips `Authorization`. Tokens work only on `sitechorus/v1` and need HTTPS except on development hosts.',
					),
					'applicationPassword' => array(
						'type'        => 'http',
						'scheme'      => 'basic',
						'description' => 'A WordPress application password. Counts as holding every scope; the user\'s capabilities apply.',
					),
					'cookieNonce'         => array(
						'type'        => 'apiKey',
						'in'          => 'header',
						'name'        => 'X-WP-Nonce',
						'description' => 'The WordPress login cookie with a REST nonce (`wp_create_nonce( \'wp_rest\' )`). Counts as holding every scope; the user\'s capabilities apply.',
					),
				),
				'examples'        => self::error_examples(),
				'headers'         => array(
					'RequestId' => array(
						'description' => 'ULID of the answer, for support and logs. Errors repeat it as `data.request_id`.',
						'schema'      => array( 'type' => 'string' ),
					),
				),
				'parameters'      => array(
					'IdempotencyKey' => array(
						'name'        => Idempotency::HEADER,
						'in'          => 'header',
						'required'    => false,
						'description' => 'Run the write at most once. A repeat within 24 hours with the same parameters returns the first response with `Idempotent-Replayed: true`. Keys belong to the caller. Dry runs ignore the key.',
						'schema'      => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 255,
							'pattern'   => '^[\x21-\x7E]+$',
						),
					),
				),
			),
			'x-sitechorus-scopes' => array_combine(
				Scope::names(),
				array_map( static fn ( Scope $scope ): string => $scope->description(), Scope::cases() )
			),
		);
	}

	/**
	 * Servers of the committed document, which belongs to no site.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function placeholder_servers(): array {
		return array(
			array(
				'url'         => 'https://example.com/wp-json/sitechorus/v1',
				'description' => 'Example site. Use your site\'s API root, which discovery reports as `api.root`; without pretty permalinks it is `https://example.com/?rest_route=/sitechorus/v1`.',
			),
		);
	}

	/**
	 * The document as pretty JSON with a final newline.
	 *
	 * @param array<string,mixed> $document Document.
	 * @return string
	 */
	public static function to_json( array $document ): string {
		return (string) json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Runs without WordPress too.
	}

	/**
	 * The operation of a route.
	 *
	 * @param Route $route Route.
	 * @return array<string,mixed>
	 */
	private static function operation( Route $route ): array {
		$operation = array(
			'operationId' => $route->operation_id,
			'summary'     => $route->summary,
			'tags'        => array( $route->tag ),
		);

		if ( '' !== $route->description ) {
			$operation['description'] = $route->description;
		}

		$parameters = array();

		foreach ( $route->path_params as $name => $param ) {
			$parameters[] = array(
				'name'        => $name,
				'in'          => 'path',
				'required'    => true,
				'description' => $param['description'],
				'schema'      => $param['schema'],
			);
		}

		foreach ( $route->query_params() as $name => $param ) {
			$parameters[] = array(
				'name'        => $name,
				'in'          => 'query',
				'required'    => $param['required'] ?? false,
				'description' => $param['description'],
				'schema'      => $param['schema'],
			);
		}

		if ( $route->is_idempotent_write() ) {
			$parameters[] = array( '$ref' => '#/components/parameters/IdempotencyKey' );
		}

		if ( array() !== $parameters ) {
			$operation['parameters'] = $parameters;
		}

		if ( null !== $route->body ) {
			$content = array();

			foreach ( $route->body_types as $type ) {
				$content[ $type ] = array( 'schema' => array( '$ref' => '#/components/schemas/' . $route->body ) );
			}

			if ( isset( $route->examples['request'] ) && isset( $content['application/json'] ) ) {
				$content['application/json']['examples'] = $route->examples['request'];
			}

			$operation['requestBody'] = array(
				'required' => true,
				'content'  => $content,
			);
		}

		$operation['responses'] = $route->protocol ? self::protocol_responses( $route ) : self::responses( $route );
		$operation['security']  = $route->login || null !== $route->scope
			? array(
				array( 'oauth2' => null === $route->scope ? array() : array( $route->scope->value ) ),
				array( 'bearerToken' => array() ),
				array( 'applicationPassword' => array() ),
				array( 'cookieNonce' => array() ),
			)
			: array( (object) array() );

		if ( $route->protocol ) {
			$operation['x-sitechorus-protocol'] = true;
		}

		$operation['x-sitechorus-scope']         = $route->scope?->value;
		$operation['x-sitechorus-policy-action'] = null === $route->action
			? null
			: array(
				'id'    => $route->action->value,
				'label' => $route->action->label(),
			);
		$operation['x-sitechorus-idempotent']    = $route->is_idempotent_write();
		$operation['x-sitechorus-dry-run']       = $route->is_idempotent_write();
		$operation['x-sitechorus-costs-money']   = $route->costs_money;

		return $operation;
	}

	/**
	 * Success and error responses of a route, by HTTP status.
	 *
	 * @param Route $route Route.
	 * @return array<int,array<string,mixed>>
	 */
	private static function responses( Route $route ): array {
		$responses = array();

		foreach ( $route->responses as $status => $schema ) {
			$responses[ $status ] = array(
				'description' => match ( $status ) {
					201 => 'Created.',
					202 => 'Accepted: the run is queued and works in the background.',
					default => 'Success.',
				},
				'headers'     => self::request_id_header(),
				'content'     => array(
					$route->response_type => array(
						'schema' => array( '$ref' => '#/components/schemas/' . $schema ),
					),
				),
			);

			if ( isset( $route->examples[ $status ] ) ) {
				$responses[ $status ]['content'][ $route->response_type ]['examples'] = $route->examples[ $status ];
			}
		}

		$codes = array_merge( self::COMMON_ERRORS, self::TOKEN_ERRORS, $route->errors );

		if ( $route->login || null !== $route->scope ) {
			$codes = array_merge( $codes, self::LOGIN_ERRORS );
		}

		if ( null !== $route->scope || null !== $route->action ) {
			$codes = array_merge( $codes, self::PERMISSION_ERRORS );
		}

		if ( $route->is_idempotent_write() ) {
			$codes = array_merge( $codes, self::IDEMPOTENCY_ERRORS );
		}

		$by_status = array();
		$catalogue = ErrorCatalogue::all();

		foreach ( array_unique( $codes ) as $code ) {
			foreach ( $catalogue[ $code ]['statuses'] ?? array() as $status ) {
				$by_status[ $status ][] = $code;
			}
		}

		ksort( $by_status );

		foreach ( $by_status as $status => $status_codes ) {
			sort( $status_codes );

			$examples = array();
			foreach ( $status_codes as $code ) {
				$examples[ $code ] = array( '$ref' => '#/components/examples/' . self::example_name( $code, $status ) );
			}

			$responses[ $status ] = array(
				'description'              => 'Error: ' . implode( ', ', $status_codes ) . '.',
				'x-sitechorus-error-codes' => $status_codes,
				'headers'                  => self::request_id_header(),
				'content'                  => array(
					'application/json' => array(
						'schema'   => array( '$ref' => '#/components/schemas/Error' ),
						'examples' => $examples,
					),
				),
			);
		}

		return $responses;
	}

	/**
	 * Responses of an OAuth protocol endpoint: its success and RFC errors.
	 *
	 * @param Route $route Route.
	 * @return array<int,array<string,mixed>>
	 */
	private static function protocol_responses( Route $route ): array {
		$responses = array();

		foreach ( $route->responses as $status => $schema ) {
			$responses[ $status ] = array(
				'description' => match ( $status ) {
					201 => 'Created.',
					202 => 'Accepted: the run is queued and works in the background.',
					default => 'Success.',
				},
				'headers'     => self::request_id_header(),
				'content'     => array(
					'application/json' => array(
						'schema' => array( '$ref' => '#/components/schemas/' . $schema ),
					),
				),
			);
		}

		foreach ( $route->oauth_errors as $status => $codes ) {
			$responses[ $status ] = array(
				'description'               => 'OAuth error: ' . implode( ', ', $codes ) . '.',
				'x-sitechorus-oauth-errors' => $codes,
				'headers'                   => self::request_id_header(),
				'content'                   => array(
					'application/json' => array(
						'schema' => array( '$ref' => '#/components/schemas/OAuthError' ),
					),
				),
			);
		}

		ksort( $responses );

		return $responses;
	}

	/**
	 * The request ID header every answer has.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function request_id_header(): array {
		return array( RestApi::REQUEST_ID_HEADER => array( '$ref' => '#/components/headers/RequestId' ) );
	}

	/**
	 * Name of the example of an error code with a status. Codes with one
	 * status use the code itself.
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status.
	 * @return string
	 */
	private static function example_name( string $code, int $status ): string {
		$statuses = ErrorCatalogue::all()[ $code ]['statuses'] ?? array( $status );

		return count( $statuses ) > 1 ? $code . '.' . $status : $code;
	}

	/**
	 * One example per error code and status, with its next step filled in
	 * for an example request (post 41 into English).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function error_examples(): array {
		$context  = array(
			'site'    => 'https://example.com',
			'main'    => 'de',
			'kind'    => 'post',
			'id'      => 41,
			'edition' => 'en',
			'key'     => 'blocks/3/p',
			'source'  => 20,
			'scope'   => 'translate',
		);
		$examples = array();

		$specific = ErrorCatalogue::examples();

		foreach ( ErrorCatalogue::all() as $code => $entry ) {
			foreach ( $entry['statuses'] as $status ) {
				$examples[ self::example_name( $code, $status ) ] = array(
					'summary' => $code,
					'value'   => array(
						'code'    => $code,
						'message' => $specific[ $code ]['message'] ?? $entry['description'],
						'data'    => array(
							'status'     => $status,
							'request_id' => '01JD4QK7M3V8X2N5P9R1T6W0YZ',
							'details'    => (object) ( $specific[ $code ]['details'] ?? array() ),
							'next_step'  => NextStep::for_code( $code, $context ),
						),
					),
				);
			}
		}

		return $examples;
	}

	/**
	 * Description of the whole API.
	 *
	 * @return string
	 */
	private static function description(): string {
		return implode(
			"\n\n",
			array(
				'The API of the SiteChorus WordPress plugin. The admin screens, WP-CLI and this API share one set of services and one permission policy.',
				'Start with `GET /guide`: a short Markdown guide each site generates for agents, with its languages, sources and login command, the words of the answers and what they mean to the person, what SiteChorus does after each action, and the workflows below with the site\'s IDs filled in. Discovery (`GET /`) links it as `api.guide`.',
				'Conventions: JSON with `snake_case` fields and ISO 8601 UTC timestamps. Lists return `{ "items": [...], "next_cursor": ... }` with `limit` (default 50, at most 200) and an opaque `cursor`. Writes accept `dry_run=true` and an `Idempotency-Key` header; a dry run answers the real response\'s shape with `"dry_run": true` and a `summary` of plain sentences, and changes nothing. Every answer carries `X-SiteChorus-Request-Id`. Errors use WordPress\'s error shape with stable `sitechorus_*` codes, `data.request_id` and `data.next_step` (`text`, and where they apply `cli`, `api` and `docs`, filled with the request\'s IDs); see `docs/developer/api-errors.md`.',
				'Translating a site yourself: 1. `GET /coverage` or `GET /content?edition=en&status=missing` to see what is missing or outdated. 2. `GET /content/post/{id}/segments?edition=en` (`only=changed` for an update), page by page with `cursor`. 3. Translate every part that is not `locked`, keeping the `<n>…</n>` placeholders. 4. `PUT /content/post/{id}/translations/en/segments` with the `batch_id`, the `source_fingerprint` and at most 200 parts per request, with an `Idempotency-Key`. 5. `GET /content/post/{id}/sync?edition=en` shows `status: "up_to_date"` when everything arrived. Parts edited by hand are decisions: settle them with `POST /content/post/{id}/conflicts`.',
				'Running a translation source: 1. `GET /sources` to see which sources are ready. 2. `POST /jobs` with `dry_run: true` (or `POST /jobs/estimate`) and the `selection`, `editions` and `source`: the answer has the estimate in words and parts, and for a paid source its `id`, valid for an hour. 3. `POST /jobs` with the same body and `confirm_estimate` set to that `id`: 202 with the queued run, its estimate and the reservation against the monthly cap. 4. `GET /jobs/{id}` until `status` is `done`, `cancelled` or `failed`; each item has its status, note and error with a next step. 5. Retry failed items with `POST /jobs` and `selection: { job_items_failed_of: "<run>" }`. One estimate starts one run; an unclear outcome is never sent again.',
				'Every resource route declares the OAuth scope it needs (`x-sitechorus-scope`) and the permission policy action it performs (`x-sitechorus-policy-action`), and checks both. Tokens hold the scopes granted when the tool connected. A WordPress login (cookie with REST nonce, or an application password) holds every scope. Either way the user\'s capabilities are checked on every request, so a login never exceeds its user. 401 and 403 answers carry `WWW-Authenticate: Bearer` with `error="invalid_token"` or `error="insufficient_scope", scope="..."`.',
				'Log in tools with the OAuth endpoints (tag OAuth, `x-sitechorus-protocol: true`), which follow their RFCs instead of these conventions. Writes that hand out a token (`POST /tokens`) take neither `dry_run` nor `Idempotency-Key`.',
			)
		);
	}
}
