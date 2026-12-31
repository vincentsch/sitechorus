<?php
/**
 * Registers SiteChorus with WordPress's Abilities API.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Abilities;

use LogicException;
use SiteChorus\Api\Route;
use SiteChorus\Api\Routes;

/**
 * The `sitechorus` category and one ability per tool of the CLI's MCP
 * server, so an agent that reaches the site through WordPress's MCP adapter
 * finds the same workflows. Everything here runs inside WordPress's two
 * abilities hooks, which fire only when something first uses the abilities
 * registry (the `wp-abilities/v1` routes, the MCP adapter), so ordinary
 * pages and screens do no extra work.
 *
 * A site may offer fewer abilities with the filter `sitechorus_abilities`:
 * `all`, the default, offers every one; `read` only those that
 * change nothing; `none` no ability and no category. Any other answer,
 * `false` too, counts as `none`, so a mistake never offers more.
 */
final class AbilityHooks {

	/**
	 * Register hooks; nothing when a site removed the Abilities API.
	 */
	public static function register_hooks(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/**
	 * The abilities the site offers, as the filter `sitechorus_abilities`
	 * chooses: `all`, `read` (only the abilities that change nothing) or
	 * anything else for none.
	 *
	 * @return list<AbilityDefinition>
	 */
	public static function offered(): array {
		return match ( apply_filters( 'sitechorus_abilities', 'all' ) ) {
			'all'   => AbilityTable::all(),
			'read'  => array_values( array_filter( AbilityTable::all(), static fn ( AbilityDefinition $definition ): bool => $definition->is_read() ) ),
			default => array(),
		};
	}

	/**
	 * Register the category of every SiteChorus ability, unless the site
	 * offers none.
	 */
	public static function register_category(): void {
		if ( array() === self::offered() ) {
			return;
		}

		wp_register_ability_category(
			AbilityTable::CATEGORY,
			array(
				'label'       => __( 'SiteChorus', 'sitechorus' ),
				'description' => __( 'Languages, translations and translation runs of this site.', 'sitechorus' ),
			)
		);
	}

	/**
	 * Register every ability the site offers, with schemas built from its
	 * route's definition. An ability whose definition does not fit its
	 * route is left out and logged, never fatal: with the MCP adapter
	 * active, the registry is built on every REST request.
	 */
	public static function register_abilities(): void {
		$offered = self::offered();

		if ( array() === $offered ) {
			return;
		}

		$routes  = self::routes();
		$schemas = new AbilitySchemas();

		foreach ( $offered as $definition ) {
			try {
				$args = self::args( $definition, $routes, $schemas );
			} catch ( LogicException $problem ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A broken definition must not break the site; the log names it.
				error_log( sprintf( 'SiteChorus left out the ability %1$s: %2$s', $definition->name, $problem->getMessage() ) );
				continue;
			}

			wp_register_ability( $definition->name, $args );
		}
	}

	/**
	 * The registration arguments of an ability.
	 *
	 * @param AbilityDefinition   $definition Ability.
	 * @param array<string,Route> $routes     The API's routes by method and path.
	 * @param AbilitySchemas      $schemas    Schema builder.
	 * @return array<string,mixed>
	 * @throws LogicException When the ability names a route that does not exist, or its schemas cannot be built.
	 */
	public static function args( AbilityDefinition $definition, array $routes, AbilitySchemas $schemas ): array {
		$route = $routes[ $definition->method . ' ' . $definition->path ] ?? null;

		if ( null === $route ) {
			throw new LogicException( sprintf( 'It names a route that does not exist: %1$s %2$s.', esc_html( $definition->method ), esc_html( $definition->path ) ) );
		}

		$runner = new AbilityRunner( $definition, $route );

		return array(
			'label'               => $definition->label,
			'description'         => $definition->description,
			'category'            => AbilityTable::CATEGORY,
			'input_schema'        => $schemas->input( $definition, $route ),
			'output_schema'       => $schemas->output( $route ),
			'execute_callback'    => static fn ( mixed $input = null ): mixed => $runner->run( $input ),
			'permission_callback' => static fn (): bool => $runner->permitted(),
			'meta'                => array(
				'annotations'  => $definition->annotations(),
				'show_in_rest' => true,
				// The pinned MCP adapter offers abilities with this flag through its default server.
				'mcp'          => array( 'public' => true ),
			),
		);
	}

	/**
	 * The API's routes by method and path.
	 *
	 * @return array<string,Route>
	 */
	public static function routes(): array {
		$routes = array();

		foreach ( Routes::all() as $route ) {
			$routes[ $route->method . ' ' . $route->path ] = $route;
		}

		return $routes;
	}
}
