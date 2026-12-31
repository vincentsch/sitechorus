<?php
/**
 * `wp sitechorus leave-untranslated`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Leave an original untranslated in a language on purpose.
 */
final class LeaveUntranslatedCommand {

	/**
	 * Leave an original untranslated in a language on purpose, or translate it after all.
	 *
	 * An original left untranslated is not missing in that language: it is
	 * left out of Missing, of the words to translate and of every "everything
	 * missing" run. A run or copy that names it still translates it, which
	 * takes the mark back. Prints JSON; exit codes: 0 success or dry run, 1
	 * invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <kind>
	 * : `post` or `term`.
	 *
	 * <id>
	 * : The original's ID.
	 *
	 * --edition=<edition>
	 * : The language it stays untranslated in.
	 *
	 * [--undo]
	 * : Translate it after all: it is missing in the language again.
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
	 *     wp sitechorus leave-untranslated post 41 --edition=de
	 *     wp sitechorus leave-untranslated post 41 --edition=de --undo
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$kind = $args[0] ?? '';

		if ( ! in_array( $kind, ObjectRef::KINDS, true ) || 1 !== preg_match( '/^[1-9][0-9]*$/', $args[1] ?? '' ) ) {
			WP_CLI::error( 'Name the original by its kind and ID, for example: post 41.' );
		}

		$ref     = new ObjectRef( $kind, (int) $args[1] );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$undo    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'undo', false );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new LeftUntranslated() )->set( Actor::command_line(), $ref, $edition, ! $undo, $dry_run ) );
	}
}
