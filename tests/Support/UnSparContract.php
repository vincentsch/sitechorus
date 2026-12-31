<?php
/**
 * Checks answers against UnSpar's pinned OpenAPI document.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * UnSpar's API document (`tests/fixtures/unspar/openapi.json`) with the
 * JSON Schema 2020-12 validator the plugin's own contract tests use.
 */
final class UnSparContract {

	private const DOCUMENT_ID = 'https://unspar.invalid/openapi.json';

	/**
	 * Validator with the document registered.
	 *
	 * @var Validator|null
	 */
	private static ?Validator $validator = null;

	/**
	 * The document as arrays.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $document = null;

	/**
	 * Problems of one answer; empty when it matches the documented answer.
	 * A `413` is the web server's answer to a body that is too large (its
	 * HTML page, never UnSpar's envelope), the one answer without it.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Documented path, such as `/api/v1/connected-sites/{connectedSite}`.
	 * @param int    $status Status.
	 * @param mixed  $body   Body (objects, not arrays).
	 * @return list<string>
	 */
	public static function problems( string $method, string $path, int $status, mixed $body ): array {
		// A body larger than the web server in front of UnSpar accepts is answered by that server, with its own HTML page.
		if ( 413 === $status ) {
			return is_string( $body ) && str_contains( $body, '413 Request Entity Too Large' ) ? array() : array( "{$method} {$path} 413 is not the web server's answer to a body that is too large." );
		}

		$document  = self::document();
		$operation = $document['paths'][ $path ][ strtolower( $method ) ] ?? null;

		if ( ! is_array( $operation ) ) {
			return array( "UnSpar documents no {$method} {$path}." );
		}

		$response = $operation['responses'][ (string) $status ] ?? null;

		if ( ! is_array( $response ) ) {
			// Errors UnSpar answers on every route (401, 403, 404, 409, 422, 429, 5xx) use its error envelope.
			if ( $status >= 400 ) {
				$response = array( 'content' => array( 'application/json' => array( 'schema' => array( '$ref' => '#/components/schemas/ErrorEnvelope' ) ) ) );
			} else {
				return array( "UnSpar documents no status {$status} for {$method} {$path}." );
			}
		}

		if ( isset( $response['$ref'] ) ) {
			$name     = substr( (string) $response['$ref'], strlen( '#/components/responses/' ) );
			$response = $document['components']['responses'][ $name ] ?? array();
		}

		$pointer = $response['content']['application/json']['schema']['$ref'] ?? null;

		if ( ! is_string( $pointer ) ) {
			return array( "{$method} {$path} {$status} has no JSON schema." );
		}

		$result = self::validator()->validate( $body, self::DOCUMENT_ID . $pointer );

		return $result->isValid() ? array() : array( "{$method} {$path} {$status} does not match {$pointer}: " . wp_json_encode( ( new ErrorFormatter() )->format( $result->error() ) ) );
	}

	/**
	 * The document.
	 *
	 * @return array<string,mixed>
	 */
	private static function document(): array {
		if ( null === self::$document ) {
			self::$document = (array) json_decode( (string) file_get_contents( self::path() ), true );
		}

		return self::$document;
	}

	/**
	 * The validator.
	 *
	 * @return Validator
	 */
	private static function validator(): Validator {
		if ( null === self::$validator ) {
			$validator = new Validator();
			$validator->setMaxErrors( 10 );
			$validator->parser()->setOption( 'allowDefaults', false );
			$validator->resolver()->registerRaw( (string) file_get_contents( self::path() ), self::DOCUMENT_ID );

			self::$validator = $validator;
		}

		return self::$validator;
	}

	/**
	 * Where the document is.
	 *
	 * @return string
	 */
	private static function path(): string {
		return dirname( __DIR__ ) . '/fixtures/unspar/openapi.json';
	}
}
