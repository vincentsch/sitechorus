<?php
/**
 * The schema of the export.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Api;

use SiteChorus\Api\ExportSchemas;
use SiteChorus\Api\OpenApi;
use SiteChorus\Export\Exporter;
use SiteChorus\Tests\Support\OpenApiContract;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class ExportSchemasTest extends TestCase {

	/**
	 * Every object schema in a schema, by its path.
	 *
	 * @param array<int|string,mixed> $schema Schema.
	 * @param string                  $path   Where it is.
	 * @return array<string,array<string,mixed>>
	 */
	private static function objects( array $schema, string $path ): array {
		$objects = in_array( 'object', (array) ( $schema['type'] ?? array() ), true ) ? array( $path => $schema ) : array();

		foreach ( $schema as $key => $value ) {
			if ( is_array( $value ) ) {
				$objects += self::objects( $value, "{$path}/{$key}" );
			}
		}

		return $objects;
	}

	public function test_no_object_takes_a_field_the_schema_does_not_name(): void {
		$open = array();

		foreach ( ExportSchemas::components() as $name => $component ) {
			foreach ( self::objects( $component, $name ) as $path => $object ) {
				if ( isset( $object['properties'] ) ) {
					$this->assertFalse( $object['additionalProperties'] ?? true, $path );
					$this->assertSame( array(), array_diff( $object['required'] ?? array(), array_keys( $object['properties'] ) ), $path );
				} elseif ( is_array( $object['additionalProperties'] ?? null ) ) {
					$this->assertNotSame( array(), $object['additionalProperties'], "{$path} describes its values." );
				} else {
					$open[] = $path;
				}
			}
		}

		$this->assertSame( array(), $open, 'Every object names its fields or describes its values.' );
		$this->assertSame(
			array( array( '$ref' => '#/components/schemas/ExportMarket' ), array( 'type' => 'null' ) ),
			ExportSchemas::components()['ExportEdition']['properties']['market']['anyOf'],
			'The market details have a shape of their own, with every field required.'
		);
		$this->assertSame( array( 'country', 'currency', 'units', 'data' ), ExportSchemas::components()['ExportMarket']['required'] );
	}

	public function test_the_schema_of_its_own_needs_no_other_file(): void {
		$schema     = json_decode( OpenApi::to_json( ExportSchemas::standalone( '1.2.3' ) ), true );
		$references = array();
		array_walk_recursive(
			$schema,
			static function ( mixed $value, mixed $key ) use ( &$references ): void {
				if ( '$ref' === $key ) {
					$references[] = (string) $value;
				}
			}
		);
		$references = array_values( array_unique( $references ) );
		$names      = array_keys( $schema['$defs'] );
		sort( $references );
		sort( $names );

		$this->assertSame( 'https://json-schema.org/draft/2020-12/schema', $schema['$schema'] );
		$this->assertSame( '#/$defs/Export', $schema['$ref'] );
		$this->assertSame( array_map( static fn ( string $name ): string => '#/$defs/' . $name, $names ), $references, 'Every definition is used and every reference resolves.' );
		$this->assertSame( array( 'Export', 'ExportEdition', 'ExportImage', 'ExportMarket', 'ExportMember', 'ExportSettings', 'ExportText' ), $names );
		$this->assertStringContainsString( 'SiteChorus 1.2.3', $schema['description'] );
		$this->assertStringContainsString( 'readers ignore fields they do not know', $schema['description'] );
	}

	public function test_the_documented_example_is_a_valid_export(): void {
		$answer   = OpenApiContract::document()['paths']['/export']['get']['responses'][200]['content']['application/json'];
		$document = json_decode( OpenApi::to_json( OpenApi::document( OpenApi::placeholder_servers(), '1.2.3' ) ) );
		$example  = $document->paths->{'/export'}->get->responses->{'200'}->content->{'application/json'}->examples->small_site->value;

		$this->assertSame( '#/components/schemas/Export', $answer['schema']['$ref'] );
		$this->assertSame( Exporter::FORMAT, $example->format );
		$this->assertSame( array(), OpenApiContract::export_problems( (string) json_encode( $example ) ) );

		// The check does find what is wrong: a field nobody described, and one that is missing.
		$example->editions[0]->counts = 3;
		$this->assertNotSame( array(), OpenApiContract::export_problems( (string) json_encode( $example ) ) );
		unset( $example->editions[0]->counts, $example->editions[0]->locale );
		$this->assertNotSame( array(), OpenApiContract::export_problems( (string) json_encode( $example ) ) );
	}
}
