<?php
/**
 * Input and output schemas of the abilities.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Abilities;

use LogicException;
use SiteChorus\Api\Route;
use SiteChorus\Api\Schemas;

/**
 * Builds an ability's schemas from its route's definition, the same one the
 * OpenAPI document is built from, so they cannot drift from the API.
 *
 * WordPress checks an ability's input and output with its REST schema rules,
 * which do not follow `$ref` and know only part of JSON Schema. Every
 * `$ref` is therefore resolved from the components, `const` becomes a
 * one-value `enum` with its `type`, and only keywords WordPress understands
 * are kept. Extra fields stay allowed where the route allows them.
 */
final class AbilitySchemas {

	/**
	 * The input field sent as the `Idempotency-Key` header.
	 */
	public const IDEMPOTENCY_KEY = 'idempotency_key';

	/**
	 * Where component schemas live in the OpenAPI document.
	 */
	private const COMPONENTS = '#/components/schemas/';

	/**
	 * Component schemas by name.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $components;

	/**
	 * Keywords WordPress's schema rules check, and `required`.
	 *
	 * @var list<string>
	 */
	private array $keywords;

	/**
	 * Create the builder.
	 *
	 * @param array<string,array<string,mixed>>|null $components Component schemas; all of the API's by default.
	 */
	public function __construct( ?array $components = null ) {
		$this->components = $components ?? Schemas::components();
		$this->keywords   = array_values( array_merge( rest_get_allowed_schema_keywords(), array( 'required' ) ) );
	}

	/**
	 * The input schema: one object with the route's path and query
	 * parameters and its body's fields, `idempotency_key` for writes that
	 * take one, and `confirm` for destructive abilities. Its default is an
	 * empty object, so an ability called without input gets one.
	 *
	 * @param AbilityDefinition $definition Ability.
	 * @param Route             $route      Its route.
	 * @return array<string,mixed>
	 * @throws LogicException When a body field has the name of a parameter.
	 */
	public function input( AbilityDefinition $definition, Route $route ): array {
		$properties = array();
		$required   = array();

		foreach ( $route->path_params as $name => $parameter ) {
			$properties[ $name ] = $this->parameter( $parameter );
			$required[]          = $name;
		}

		foreach ( $route->query_params() as $name => $parameter ) {
			// An ability that reads several pages at once has no page size; its cursor goes on where the last call stopped.
			if ( $definition->every_page && 'limit' === $name ) {
				continue;
			}

			$properties[ $name ] = $this->parameter( $parameter );

			if ( true === ( $parameter['required'] ?? false ) ) {
				$required[] = $name;
			}
		}

		$additional = false;

		if ( null !== $route->body ) {
			$body = $this->resolve( array( '$ref' => self::COMPONENTS . $route->body ) );

			foreach ( $body['properties'] ?? array() as $name => $schema ) {
				if ( 'dry_run' === $name && isset( $properties['dry_run'] ) ) {
					continue;
				}

				if ( isset( $properties[ $name ] ) ) {
					throw new LogicException( sprintf( 'The body of %1$s %2$s has a field named like a parameter: %3$s.', esc_html( $route->method ), esc_html( $route->path ), esc_html( (string) $name ) ) );
				}

				$properties[ $name ] = $schema;
			}

			foreach ( $body['required'] ?? array() as $name ) {
				$required[] = $name;
			}

			$additional = $body['additionalProperties'] ?? true;
		}//end if

		if ( $route->is_idempotent_write() ) {
			$properties[ self::IDEMPOTENCY_KEY ] = array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 255,
				'pattern'     => '^[\x21-\x7E]+$',
				'description' => 'Run the write at most once: a repeat within 24 hours with the same key and input gives the first answer again. 1 to 255 visible ASCII characters. Dry runs ignore it.',
			);
		}

		if ( $definition->needs_confirm() ) {
			$properties['confirm'] = array(
				'type'        => 'boolean',
				'default'     => false,
				'description' => 'Set to true to change the site, only after the person agreed to what the dry run showed. Without it and without dry_run, nothing is changed.',
			);
		}

		$schema = array( 'type' => 'object' );

		if ( array() !== $properties ) {
			$schema['properties'] = $properties;
		}

		if ( array() !== $required ) {
			$schema['required'] = array_values( array_unique( $required ) );
		}

		$schema['additionalProperties'] = $additional;
		$schema['default']              = (object) array();

		return $schema;
	}

	/**
	 * The output schema: the route's success answer, or `anyOf` its
	 * answers when it has several.
	 *
	 * @param Route $route Route.
	 * @return array<string,mixed>
	 */
	public function output( Route $route ): array {
		$alternatives = array();
		$description  = null;

		foreach ( array_unique( array_values( $route->responses ) ) as $component ) {
			$schema = $this->resolve( array( '$ref' => self::COMPONENTS . $component ) );
			$parts  = array( $schema );

			if ( isset( $schema['anyOf'] ) && ! isset( $schema['type'] ) ) {
				$description ??= $schema['description'] ?? null;
				$parts         = $schema['anyOf'];
			}

			foreach ( $parts as $part ) {
				if ( ! in_array( $part, $alternatives, true ) ) {
					$alternatives[] = $part;
				}
			}
		}

		if ( 1 === count( $alternatives ) ) {
			return $alternatives[0];
		}

		return ( null === $description ? array() : array( 'description' => $description ) ) + array( 'anyOf' => $alternatives );
	}

	/**
	 * A path or query parameter as a property.
	 *
	 * @param array<string,mixed> $parameter Parameter with `schema` and `description`.
	 * @return array<string,mixed>
	 */
	private function parameter( array $parameter ): array {
		$schema = $this->resolve( is_array( $parameter['schema'] ?? null ) ? $parameter['schema'] : array() );

		if ( ! isset( $schema['description'] ) && is_string( $parameter['description'] ?? null ) ) {
			$schema['description'] = $parameter['description'];
		}

		return $schema;
	}

	/**
	 * A schema WordPress can check: references resolved, `const` as a
	 * one-value `enum`, and only the keywords WordPress understands.
	 *
	 * @param array<string,mixed> $schema Schema.
	 * @param string[]            $trail  Components being resolved, to refuse a schema that contains itself.
	 * @phpstan-param list<string> $trail
	 * @return array<string,mixed>
	 * @throws LogicException When a reference is unknown or a schema contains itself.
	 */
	private function resolve( array $schema, array $trail = array() ): array {
		if ( isset( $schema['$ref'] ) && is_string( $schema['$ref'] ) ) {
			$name = substr( $schema['$ref'], strlen( self::COMPONENTS ) );

			if ( ! str_starts_with( $schema['$ref'], self::COMPONENTS ) || ! isset( $this->components[ $name ] ) ) {
				throw new LogicException( sprintf( 'Unknown schema reference %s.', esc_html( $schema['$ref'] ) ) );
			}

			if ( in_array( $name, $trail, true ) ) {
				throw new LogicException( sprintf( 'The schema %s contains itself, which WordPress cannot check.', esc_html( $name ) ) );
			}

			$siblings = $schema;
			unset( $siblings['$ref'] );

			return $this->resolve( $siblings, $trail ) + $this->resolve( $this->components[ $name ], array_merge( $trail, array( $name ) ) );
		}

		$clean = array();

		foreach ( $schema as $keyword => $value ) {
			if ( ! in_array( $keyword, $this->keywords, true ) ) {
				continue;
			}

			$clean[ $keyword ] = match ( $keyword ) {
				'properties', 'patternProperties', 'anyOf', 'oneOf' => is_array( $value ) ? array_map( fn ( mixed $sub ): mixed => is_array( $sub ) ? $this->resolve( $sub, $trail ) : $sub, $value ) : $value,
				'items', 'additionalProperties' => is_array( $value ) ? $this->resolve( $value, $trail ) : $value,
				default => $value,
			};
		}

		if ( array_key_exists( 'const', $schema ) ) {
			$clean['enum']   = array( $schema['const'] );
			$clean['type'] ??= self::type_of( $schema['const'] );
		}

		return $clean;
	}

	/**
	 * The JSON type of a value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function type_of( mixed $value ): string {
		return match ( true ) {
			is_bool( $value )   => 'boolean',
			is_int( $value )    => 'integer',
			is_float( $value )  => 'number',
			is_string( $value ) => 'string',
			null === $value     => 'null',
			is_array( $value ) && array_is_list( $value ) => 'array',
			default             => 'object',
		};
	}
}
