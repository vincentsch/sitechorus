<?php
/**
 * The SiteChorus abilities in WordPress's Abilities API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use SiteChorus\Abilities\AbilityHooks;
use SiteChorus\Abilities\AbilityTable;
use SiteChorus\Security\Capabilities;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Ability;

final class AbilityRegistryTest extends ApiTestCase {

	/**
	 * The abilities, their CLI tools' titles and kinds, in the CLI's order.
	 */
	private const ABILITIES = array(
		'sitechorus/get-status'        => array( 'Site status', 'read' ),
		'sitechorus/list-editions'     => array( 'Languages', 'read' ),
		'sitechorus/create-edition'    => array( 'Add a language', 'write' ),
		'sitechorus/launch-edition'    => array( 'Launch a language', 'destructive' ),
		'sitechorus/get-coverage'      => array( 'Coverage', 'read' ),
		'sitechorus/list-content'      => array( 'Content', 'read' ),
		'sitechorus/get-content'       => array( 'One post or term', 'read' ),
		'sitechorus/get-segments'      => array( 'Parts to translate', 'read' ),
		'sitechorus/apply-segments'    => array( 'Apply translated parts', 'write' ),
		'sitechorus/get-sync'          => array( 'What changed', 'read' ),
		'sitechorus/mark-up-to-date'   => array( 'Mark up to date', 'destructive' ),
		'sitechorus/resolve-conflict'  => array( 'Settle a decision', 'destructive' ),
		'sitechorus/estimate-job'      => array( 'Estimate a translation run', 'write' ),
		'sitechorus/create-job'        => array( 'Start a translation run', 'write' ),
		'sitechorus/get-job'           => array( 'One translation run', 'read' ),
		'sitechorus/cancel-job'        => array( 'Stop a translation run', 'write' ),
		'sitechorus/list-sources'      => array( 'Translation sources', 'read' ),
		'sitechorus/link-translations' => array( 'Link translations', 'write' ),
		'sitechorus/list-strings'      => array( 'Theme and plugin texts', 'read' ),
		'sitechorus/set-string'        => array( 'Translate a theme or plugin text', 'write' ),
		'sitechorus/place-switcher'    => array( 'Place the language switcher', 'write' ),
	);

	/**
	 * Abilities only a manager may use.
	 */
	private const MANAGER_ONLY = array( 'sitechorus/create-edition', 'sitechorus/launch-edition', 'sitechorus/place-switcher' );

	/**
	 * The SiteChorus abilities by name.
	 *
	 * @return array<string,WP_Ability>
	 */
	private static function abilities(): array {
		$found = array();

		foreach ( wp_get_abilities() as $ability ) {
			if ( AbilityTable::CATEGORY === $ability->get_category() ) {
				$found[ $ability->get_name() ] = $ability;
			}
		}

		return $found;
	}

	public function test_the_category_and_exactly_the_cli_tools_are_registered_with_their_titles_and_annotations(): void {
		$category = wp_get_ability_category( 'sitechorus' );

		$this->assertNotNull( $category );
		$this->assertSame( 'SiteChorus', $category->get_label() );
		$this->assertSame( 'Languages, translations and translation runs of this site.', $category->get_description() );

		$abilities = self::abilities();
		$this->assertSame( array_keys( self::ABILITIES ), array_keys( $abilities ) );

		foreach ( self::ABILITIES as $name => list( $label, $kind ) ) {
			$ability = $abilities[ $name ];
			$meta    = $ability->get_meta();

			$this->assertSame( $label, $ability->get_label(), $name );
			$this->assertNotSame( '', $ability->get_description(), $name );
			$this->assertStringNotContainsString( 'sitechorus_', $ability->get_description(), "{$name} names tools as the abilities have them." );
			$this->assertSame(
				array(
					'readonly'    => 'read' === $kind,
					'destructive' => 'destructive' === $kind,
					'idempotent'  => 'read' === $kind,
				),
				$meta['annotations'],
				$name
			);
			$this->assertTrue( $meta['show_in_rest'], $name );
			$this->assertSame( array( 'public' => true ), $meta['mcp'], $name );
		}

		$this->assertSame( 'Where the site stands: setup steps, what needs a person, runs working now, warnings and site facts. Call first; sitechorus/get-coverage has the counts per language.', $abilities['sitechorus/get-status']->get_description() );
		$this->assertStringContainsString( 'send the document back with sitechorus/apply-segments.', $abilities['sitechorus/get-segments']->get_description() );
		$this->assertStringEndsWith( 'Returns at most 1,000 parts per call; when next_cursor is not null, call again with cursor set to it for the rest.', $abilities['sitechorus/get-segments']->get_description() );
		$this->assertStringEndsWith( 'same_as_original counts the parts that still have the original\'s text, with up to 20 of them; show them to the person before the mark.', $abilities['sitechorus/mark-up-to-date']->get_description() );
	}

	public function test_every_ability_names_a_route_and_its_input_covers_the_routes_required_parameters(): void {
		$routes    = AbilityHooks::routes();
		$abilities = self::abilities();

		foreach ( AbilityTable::all() as $definition ) {
			$route = $routes[ $definition->method . ' ' . $definition->path ] ?? null;
			$this->assertNotNull( $route, "{$definition->name} names {$definition->method} {$definition->path}." );

			$input      = $abilities[ $definition->name ]->get_input_schema();
			$properties = array_keys( $input['properties'] ?? array() );
			$required   = array_keys( $route->path_params );

			foreach ( $route->query_params() as $name => $parameter ) {
				if ( true === ( $parameter['required'] ?? false ) ) {
					$required[] = $name;
				}
			}

			if ( null !== $route->body ) {
				$body     = \SiteChorus\Api\Schemas::component( $route->body );
				$required = array_merge( $required, $body['required'] ?? array() );
			}

			foreach ( $required as $name ) {
				$this->assertContains( $name, $properties, "{$definition->name} takes {$name}." );
				$this->assertContains( $name, $input['required'] ?? array(), "{$definition->name} requires {$name}." );
			}

			$this->assertSame( $route->is_idempotent_write(), in_array( 'dry_run', $properties, true ), "{$definition->name}: dry_run with writes." );
			$this->assertSame( $route->is_idempotent_write(), in_array( 'idempotency_key', $properties, true ), "{$definition->name}: idempotency_key with writes." );
			$this->assertSame( $definition->needs_confirm(), in_array( 'confirm', $properties, true ), "{$definition->name}: confirm with destructive abilities." );
			$this->assertSame( ! $definition->is_read(), $route->is_idempotent_write(), "{$definition->name}: every write takes dry_run." );
			$this->assertEquals( (object) array(), $input['default'], "{$definition->name}: an empty object when called without input." );
			$this->assertSame( 'object', $input['type'] );
		}

		// The ability reads pages of the route itself, so it takes where to go on from but not their size.
		$segments = $abilities['sitechorus/get-segments']->get_input_schema()['properties'];
		$this->assertArrayNotHasKey( 'limit', $segments );
		$this->assertArrayHasKey( 'cursor', $segments );

		foreach ( array( 'sitechorus/list-content', 'sitechorus/list-strings' ) as $name ) {
			$this->assertArrayHasKey( 'limit', $abilities[ $name ]->get_input_schema()['properties'], $name );
			$this->assertArrayHasKey( 'cursor', $abilities[ $name ]->get_input_schema()['properties'], $name );
		}

		// A fetched document of parts can be sent back as it is; fields of other bodies are checked.
		$this->assertTrue( $abilities['sitechorus/apply-segments']->get_input_schema()['additionalProperties'] );
		$this->assertFalse( $abilities['sitechorus/create-job']->get_input_schema()['additionalProperties'] );
		$this->assertFalse( $abilities['sitechorus/get-status']->get_input_schema()['additionalProperties'] );
	}

	public function test_schemas_use_only_what_wordpress_checks(): void {
		$allowed = array_merge( rest_get_allowed_schema_keywords(), array( 'required' ) );

		foreach ( self::abilities() as $name => $ability ) {
			foreach ( array(
				'input'  => $ability->get_input_schema(),
				'output' => $ability->get_output_schema(),
			) as $which => $schema ) {
				$this->assert_checkable( $schema, $allowed, "{$name} {$which}" );
			}
		}

		$selection = self::abilities()['sitechorus/create-job']->get_input_schema()['properties']['selection']['properties']['all'];
		$this->assertSame( 'boolean', $selection['type'] );
		$this->assertSame( array( true ), $selection['enum'] );

		$output = self::abilities()['sitechorus/resolve-conflict']->get_output_schema();
		$this->assertCount( 2, $output['anyOf'], 'A settled decision, or the run of a take.' );
		$this->assertSame( self::abilities()['sitechorus/create-job']->get_output_schema(), $output['anyOf'][1] );
	}

	public function test_the_permission_check_follows_the_api_for_each_role(): void {
		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );

		$people = array(
			'anonymous'  => 0,
			'subscriber' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'translator' => self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) ),
			'manager'    => self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);

		foreach ( $people as $who => $user_id ) {
			wp_set_current_user( $user_id );

			foreach ( self::abilities() as $name => $ability ) {
				$expected = match ( $who ) {
					'anonymous', 'subscriber' => false,
					'translator' => ! in_array( $name, self::MANAGER_ONLY, true ),
					'manager' => true,
				};

				$this->assertSame( $expected, $ability->check_permissions( array() ), "{$who} and {$name}" );
			}
		}
	}

	/**
	 * Check that WordPress can check a schema: no reference, every node
	 * typed, only keywords WordPress knows.
	 *
	 * @param array<string,mixed> $schema  Schema.
	 * @param list<string>        $allowed Keywords.
	 * @param string              $where   Where it is.
	 */
	private function assert_checkable( array $schema, array $allowed, string $where ): void {
		$this->assertSame( array(), array_diff( array_keys( $schema ), $allowed ), "{$where} uses only keywords WordPress checks." );
		$this->assertTrue( isset( $schema['type'] ) || isset( $schema['anyOf'] ) || isset( $schema['oneOf'] ), "{$where} has a type." );

		foreach ( $schema['required'] ?? array() as $name ) {
			$this->assertArrayHasKey( $name, $schema['properties'] ?? array(), "{$where} describes its required {$name}." );
		}

		foreach ( array( 'properties', 'patternProperties' ) as $keyword ) {
			foreach ( $schema[ $keyword ] ?? array() as $name => $sub ) {
				$this->assert_checkable( $sub, $allowed, "{$where}.{$name}" );
			}
		}

		foreach ( array( 'items', 'additionalProperties' ) as $keyword ) {
			if ( isset( $schema[ $keyword ] ) && is_array( $schema[ $keyword ] ) ) {
				$this->assert_checkable( $schema[ $keyword ], $allowed, "{$where}.{$keyword}" );
			}
		}

		foreach ( array( 'anyOf', 'oneOf' ) as $keyword ) {
			foreach ( $schema[ $keyword ] ?? array() as $index => $sub ) {
				$this->assert_checkable( $sub, $allowed, "{$where}.{$keyword}[{$index}]" );
			}
		}
	}
}
