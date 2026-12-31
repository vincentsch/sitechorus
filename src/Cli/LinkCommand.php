<?php
/**
 * `wp sitechorus link`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Link existing posts or terms as translations of each other.
 */
final class LinkCommand {

	/**
	 * Link posts or terms as translations of each other.
	 *
	 * A member is an ID (the term ID for terms), optionally followed by
	 * `:<language>` to move it to that language first. If one of them already
	 * has translations, the others join them. Prints JSON; exit codes: 0
	 * success or dry run, 1 invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <kind>
	 * : What to link.
	 * ---
	 * options:
	 *   - post
	 *   - term
	 * ---
	 *
	 * <member>...
	 * : Two or more IDs, each optionally followed by `:<language>`.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     # English post 12 exists; post 34 was written in German but is still marked as English.
	 *     wp sitechorus link post 12 34:de
	 *
	 *     # Link category 5 (English) with category 9, which becomes German.
	 *     wp sitechorus link term 5 9:de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$kind    = array_shift( $args );
		$members = array();

		foreach ( $args as $arg ) {
			if ( 1 !== preg_match( '/^([1-9][0-9]*)(?::([a-z0-9]+(?:-[a-z0-9]+)*))?$/', $arg, $match ) ) {
				WP_CLI::error( sprintf( 'Invalid member "%s". Use an ID, optionally followed by :<language>, for example 34:de.', $arg ) );
				return;
			}

			$members[] = array(
				'id'      => (int) $match[1],
				'edition' => $match[2] ?? null,
			);
		}

		if ( ! in_array( $kind, ObjectRef::KINDS, true ) ) {
			WP_CLI::error( 'The first argument must be post or term.' );
		}

		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new TranslationGroups() )->link( Actor::command_line(), (string) $kind, $members, $dry_run ) );
	}
}
