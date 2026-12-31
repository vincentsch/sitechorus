<?php
/**
 * Validates the OpenAPI document and API responses against it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use SiteChorus\Api\ErrorCatalogue;
use SiteChorus\Api\OpenApi;
use SiteChorus\Api\RestApi;
use SiteChorus\Api\Route;
use SiteChorus\Api\Routes;

/**
 * Contract checks with a JSON Schema 2020-12 validator.
 *
 * The OpenAPI 3.1 schema in `fixtures/` is the official one (2022-10-07).
 * Opis 2.6 resolves its `$dynamicRef: "#meta"` to the document root instead
 * of the `$dynamicAnchor` in `$defs/schema`, so it is loaded with the
 * equivalent `$ref: "#/$defs/schema"`. Opis's default insertion is turned
 * off, so validation never changes the data it checks.
 */
final class OpenApiContract {

	private const OPENAPI_SCHEMA = 'https://spec.openapis.org/oas/3.1/schema/2022-10-07';
	private const DOCUMENT_ID    = 'https://sitechorus.invalid/openapi.json';
	private const EXPORT_ID      = 'https://sitechorus.invalid/export-schema.json';

	/**
	 * Validator with the schemas registered.
	 *
	 * @var Validator|null
	 */
	private static ?Validator $validator = null;

	/**
	 * Problems of an OpenAPI document; empty when it is valid.
	 *
	 * @param mixed $document Decoded document (objects, not arrays).
	 * @return array<string,mixed>
	 */
	public static function document_problems( mixed $document ): array {
		$result = self::validator()->validate( $document, self::OPENAPI_SCHEMA );

		return $result->isValid() ? array() : ( new ErrorFormatter() )->format( $result->error() );
	}

	/**
	 * Problems of a response against the documented operation; empty when it matches.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route, such as `/sitechorus/v1/editions/de`.
	 * @param int    $status HTTP status.
	 * @param mixed  $data   Response data.
	 * @return list<string>
	 */
	public static function response_problems( string $method, string $route, int $status, mixed $data ): array {
		$definition = self::route_for( $method, $route );

		if ( null === $definition ) {
			return array( "No documented operation for {$method} {$route}." );
		}

		$operation = self::document()['paths'][ $definition->path ][ strtolower( $method ) ];
		$response  = $operation['responses'][ $status ] ?? null;

		if ( null === $response ) {
			return array( "{$method} {$definition->path} does not document status {$status}." );
		}

		$json     = json_decode( (string) wp_json_encode( $data ) );
		$problems = array();

		if ( $status >= 400 && isset( $response['x-sitechorus-oauth-errors'] ) ) {
			$error = is_object( $json ) && isset( $json->error ) ? (string) $json->error : '';

			if ( ! in_array( $error, $response['x-sitechorus-oauth-errors'], true ) ) {
				$problems[] = "{$method} {$definition->path} does not document the OAuth error {$error} for status {$status}.";
			}
		} elseif ( $status >= 400 ) {
			$code = is_object( $json ) && isset( $json->code ) ? (string) $json->code : '';

			if ( ! in_array( $code, $response['x-sitechorus-error-codes'] ?? array(), true ) ) {
				$problems[] = "{$method} {$definition->path} does not document {$code} for status {$status}.";
			}

			if ( ! isset( ErrorCatalogue::all()[ $code ] ) ) {
				$problems[] = "{$code} is not in the error catalogue.";
			}
		}

		// Success answers use the route's media type (the guide is Markdown); errors are always JSON.
		$content = $response['content'];
		$pointer = ( $content['application/json'] ?? reset( $content ) )['schema']['$ref'];
		$result  = self::validator()->validate( $json, self::DOCUMENT_ID . $pointer );

		if ( ! $result->isValid() ) {
			$problems[] = "{$method} {$definition->path} {$status} does not match {$pointer}: " . wp_json_encode( ( new ErrorFormatter() )->format( $result->error() ) );
		}

		return $problems;
	}

	/**
	 * Problems of a request body against the documented operation; empty when it matches.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route.
	 * @param mixed  $body   Request body as sent.
	 * @return list<string>
	 */
	public static function request_problems( string $method, string $route, mixed $body ): array {
		$definition = self::route_for( $method, $route );

		if ( null === $definition ) {
			return array( "No documented operation for {$method} {$route}." );
		}

		$pointer = self::document()['paths'][ $definition->path ][ strtolower( $method ) ]['requestBody']['content']['application/json']['schema']['$ref'] ?? null;

		if ( null === $pointer ) {
			return array( "{$method} {$definition->path} documents no request body." );
		}

		$result = self::validator()->validate( json_decode( (string) wp_json_encode( $body ) ), self::DOCUMENT_ID . $pointer );

		return $result->isValid() ? array() : array( "The {$method} {$definition->path} body does not match {$pointer}: " . wp_json_encode( ( new ErrorFormatter() )->format( $result->error() ) ) );
	}

	/**
	 * Problems of an export against the committed `docs/export-schema.json`,
	 * which readers outside the plugin use; empty when it matches.
	 *
	 * @param string $json The export as JSON.
	 * @return array<string,mixed>
	 */
	public static function export_problems( string $json ): array {
		$result = self::validator()->validate( json_decode( $json ), self::EXPORT_ID );

		return $result->isValid() ? array() : ( new ErrorFormatter() )->format( $result->error() );
	}

	/**
	 * Compile a component schema; throws when it is not valid JSON Schema.
	 *
	 * @param string $name Component name.
	 */
	public static function compile_component( string $name ): void {
		self::validator()->validate( null, self::DOCUMENT_ID . '#/components/schemas/' . $name );
	}

	/**
	 * The route definition that serves a request.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route.
	 * @return Route|null
	 */
	public static function route_for( string $method, string $route ): ?Route {
		$root = '/' . RestApi::NAMESPACE;
		$path = $root === $route ? '/' : substr( $route, strlen( $root ) );

		foreach ( Routes::all() as $definition ) {
			if ( $definition->method === $method && 1 === preg_match( '@^' . $definition->wordpress_path() . '$@i', $path ) ) {
				return $definition;
			}
		}

		return null;
	}

	/**
	 * The generated document as arrays.
	 *
	 * @return array<string,mixed>
	 */
	public static function document(): array {
		return json_decode( OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), '0.0.0' ) ), true );
	}

	/**
	 * The validator, with the OpenAPI schema, the API document and the
	 * export's schema registered.
	 *
	 * @return Validator
	 */
	private static function validator(): Validator {
		if ( null === self::$validator ) {
			$validator = new Validator();
			$validator->setMaxErrors( 10 );
			$validator->parser()->setOption( 'allowDefaults', false );

			$schema = (string) file_get_contents( __DIR__ . '/fixtures/openapi-3.1-schema.json' );
			$validator->resolver()->registerRaw( str_replace( '"$dynamicRef": "#meta"', '"$ref": "#/$defs/schema"', $schema ), self::OPENAPI_SCHEMA );
			$validator->resolver()->registerRaw( OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), '0.0.0' ) ), self::DOCUMENT_ID );
			$validator->resolver()->registerRaw( (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/export-schema.json' ), self::EXPORT_ID );

			self::$validator = $validator;
		}

		return self::$validator;
	}
}
