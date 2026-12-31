<?php
/**
 * `wp sitechorus set-role`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Change what a page or post is among its versions.
 */
final class SetRoleCommand {

	/**
	 * The word that ends `market_only`, as the API's null does.
	 */
	private const NONE = 'none';

	/**
	 * Change what a page or post is among its versions, as `POST /content/post/{id}/role` does.
	 *
	 * A version made from another post is a translation, which runs and
	 * automatic updates keep in step, or an adapted version, which only
	 * people change. A post without versions can be kept only in its own
	 * language: every other language then leaves it untranslated on purpose
	 * and never shows it. Prints JSON; exit codes: 0 success or dry run, 1
	 * invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post ID.
	 *
	 * <role>
	 * : What it is from now on.
	 * ---
	 * options:
	 *   - translation
	 *   - adaptation
	 *   - market_only
	 *   - none
	 * ---
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # The Austrian version differs on purpose: runs leave it alone.
	 *     wp sitechorus set-role 52 adaptation
	 *
	 *     # Runs and automatic updates of the page it was made from bring it up to date again.
	 *     wp sitechorus set-role 52 translation
	 *
	 *     # A legal page that exists only in its own language, and no longer.
	 *     wp sitechorus set-role 60 market_only
	 *     wp sitechorus set-role 60 none
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$role = $args[1] ?? '';

		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the page or post by its ID, for example: 52.' );
		}

		if ( self::NONE !== $role && ! in_array( $role, PostRoles::CHANGEABLE, true ) ) {
			WP_CLI::error( 'Name the role: ' . implode( ', ', PostRoles::CHANGEABLE ) . ' or ' . self::NONE . '.' );
		}

		$ref     = ObjectRef::post( (int) $args[0] );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new PostRoles() )->set( Actor::command_line(), $ref, self::NONE === $role ? null : $role, $dry_run ) );
	}
}
