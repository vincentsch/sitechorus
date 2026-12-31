<?php
/**
 * `wp sitechorus switcher`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Security\Actor;
use SiteChorus\Switcher\PlacementService;
use WP_CLI;

/**
 * Where the language switcher is, and adding it to the header or a menu.
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success or
 * dry run, 1 invalid arguments, 2 refused by a rule or validation, 3 not found.
 * Without `--user` the command line is trusted, as with every WP-CLI command;
 * with `--user` the command runs as that user and their permissions apply.
 */
final class SwitcherCommand {

	/**
	 * List every switcher on the site and what the setup suggests, as `GET /switcher/placements` does.
	 *
	 * `found` lists the switchers stored on the site. `seen` is the last
	 * front-end page that asked for the switcher from PHP (the theme's
	 * `sitechorus_switcher()`, `pll_the_languages()`, or the shortcode or
	 * block printed from code), while it counts; `placed` is true when
	 * either is there.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus switcher list
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		Output::run( static fn (): array => ( new PlacementService() )->report( Actor::command_line() ) );
	}

	/**
	 * Add the switcher to the header or a menu in every language, as `POST /switcher/placements` does.
	 *
	 * `header` adds the block to the header template part of a block theme;
	 * `menu` adds the switcher item at the end of a classic menu and of its
	 * versions in other languages. A switcher that is already there changes
	 * nothing.
	 *
	 * ## OPTIONS
	 *
	 * <placement>
	 * : Where to add it.
	 * ---
	 * options:
	 *   - header
	 *   - menu
	 * ---
	 *
	 * [--menu=<id>]
	 * : For `menu`: the menu's term ID. Default: the menu at the theme's first menu location.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus switcher place header --dry-run
	 *     wp sitechorus switcher place menu --menu=12
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function place( array $args, array $assoc_args ): void {
		$placement = $args[0] ?? '';
		$menu      = $assoc_args['menu'] ?? null;
		$dry_run   = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( null !== $menu && ( ! is_string( $menu ) || 1 !== preg_match( '/^[1-9][0-9]*$/', $menu ) ) ) {
			WP_CLI::error( 'Name the menu by its term ID, for example --menu=12. `wp sitechorus menus list` shows the IDs.' );
		}

		$menu_id = is_string( $menu ) ? (int) $menu : null;

		Output::run( static fn (): array => ( new PlacementService() )->place( Actor::command_line(), $placement, $menu_id, $dry_run ) );
	}
}
