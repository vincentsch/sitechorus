<?php
/**
 * `wp sitechorus menus`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Classic menus and their versions in each language.
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success or
 * dry run, 1 invalid arguments, 2 refused by a rule or validation, 3 not found.
 * Without `--user` the command line is trusted, as with every WP-CLI command;
 * with `--user` the command runs as that user and their permissions apply.
 */
final class MenusCommand {

	/**
	 * List every menu with its locations, its language and its versions, as `GET /menus` does.
	 *
	 * A version also lists in `untranslated` its labels, descriptions and
	 * title attributes that are still the same as in the main menu; the table
	 * shows how many. Change them under Appearance → Menus, or with WordPress's
	 * own `wp menu item update <item id> --title=<label>` (also
	 * `--description` and `--attr-title`).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus menus list
	 *     wp sitechorus menus list --format=table
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $table ): ?array {
				$menus = ( new MenuVersionService() )->all( Actor::command_line() )['menus'];

				if ( ! $table ) {
					return array( 'menus' => array_map( array( self::class, 'json' ), $menus ) );
				}

				WP_CLI\Utils\format_items( 'table', self::rows( $menus ), array( 'id', 'name', 'items', 'locations', 'edition', 'of', 'versions', 'untranslated' ) );

				return null;
			}
		);
	}

	/**
	 * Make a menu's version in another language, as `POST /menus/{id}/translations` does.
	 *
	 * Items that point to posts and terms point to their translations in the
	 * language, drafts included, so they can be published later. Items
	 * without a translation are left off and listed; their children move up.
	 * Labels, descriptions and title attributes are copied as they are, and
	 * `items.untranslated` lists those that are still the same as in the main
	 * menu (on a dry run with the main menu's item IDs). Change them under
	 * Appearance → Menus, or with WordPress's own
	 * `wp menu item update <item id> --title=<label>` (also `--description`
	 * and `--attr-title`).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Term ID of the main menu.
	 *
	 * --edition=<edition>
	 * : The language, for example `de`.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus menus translate 12 --edition=de --dry-run
	 *     wp sitechorus menus translate 12 --edition=de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function translate( array $args, array $assoc_args ): void {
		$id      = self::id( $args );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new MenuVersionService() )->translate( Actor::command_line(), $id, $edition, $dry_run ) );
	}

	/**
	 * Unlink a menu's version in a language, as `DELETE /menus/{id}/translations/{edition}` does. Both menus stay.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Term ID of the main menu, or of the version.
	 *
	 * --edition=<edition>
	 * : The language, for example `de`.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus menus unlink 12 --edition=de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function unlink( array $args, array $assoc_args ): void {
		$id      = self::id( $args );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run(
			static function () use ( $id, $edition, $dry_run ): array {
				$report = ( new MenuVersionService() )->unlink( Actor::command_line(), $id, $edition, $dry_run );

				foreach ( array( 'menu', 'version' ) as $field ) {
					$report[ $field ] = is_array( $report[ $field ] ?? null ) ? self::json( $report[ $field ] ) : $report[ $field ];
				}

				return $report;
			}
		);
	}

	/**
	 * One table row per menu, with the number of texts a version still has
	 * from its main menu.
	 *
	 * @param array<int,array<string,mixed>> $menus Menus.
	 * @return list<array<string,string>>
	 */
	public static function rows( array $menus ): array {
		$rows = array();

		foreach ( $menus as $menu ) {
			$versions = array();

			foreach ( is_array( $menu['versions'] ?? null ) ? $menu['versions'] : array() as $edition => $version ) {
				$versions[] = $edition . ': ' . ( null === $version ? '-' : (string) $version );
			}

			$rows[] = array(
				'id'           => (string) ( $menu['id'] ?? '' ),
				'name'         => (string) ( $menu['name'] ?? '' ),
				'items'        => (string) ( $menu['items'] ?? '' ),
				'locations'    => implode( ', ', is_array( $menu['locations'] ?? null ) ? $menu['locations'] : array() ),
				'edition'      => (string) ( $menu['edition'] ?? '' ),
				'of'           => null === ( $menu['of'] ?? null ) ? '' : (string) $menu['of'],
				'versions'     => implode( ', ', $versions ),
				'untranslated' => is_array( $menu['untranslated'] ?? null ) ? (string) count( $menu['untranslated'] ) : '',
			);
		}

		return $rows;
	}

	/**
	 * The menu ID argument.
	 *
	 * @param string[] $args Positional arguments.
	 * @phpstan-param list<string> $args
	 * @return int
	 */
	private static function id( array $args ): int {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the menu by its term ID, for example 12. `wp sitechorus menus list` shows the IDs.' );
		}

		return (int) $args[0];
	}

	/**
	 * A menu as JSON: `versions` stays an object when there are no other languages.
	 *
	 * @param array<string,mixed> $menu Menu.
	 * @return array<string,mixed>
	 */
	private static function json( array $menu ): array {
		if ( is_array( $menu['versions'] ?? null ) ) {
			$menu['versions'] = (object) $menu['versions'];
		}

		return $menu;
	}
}
