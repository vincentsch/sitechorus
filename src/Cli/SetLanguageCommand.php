<?php
/**
 * `wp sitechorus set-language`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Api\DryRunSummary;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Change the language of a post or term that is not linked to translations.
 */
final class SetLanguageCommand {

	/**
	 * Change the language of a post or term that is not linked to translations.
	 *
	 * For a post or term written in another language than the one it is in.
	 * A linked one is refused: unlink it first. A post or term that would
	 * share its address with one already in that language is refused too,
	 * and nothing changes. Prints JSON; exit codes: 0 success or dry run, 1
	 * invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <kind>
	 * : What to change.
	 * ---
	 * options:
	 *   - post
	 *   - term
	 * ---
	 *
	 * <id>
	 * : Post ID or term ID.
	 *
	 * --edition=<id>
	 * : The language it is written in.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     # Post 34 was written in German but is still marked as English.
	 *     wp sitechorus set-language post 34 --edition=de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$kind    = (string) ( $args[0] ?? '' );
		$id      = (string) ( $args[1] ?? '' );
		$edition = $assoc_args['edition'] ?? '';

		if ( ! in_array( $kind, ObjectRef::KINDS, true ) ) {
			WP_CLI::error( 'The first argument must be post or term.' );
		}

		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $id ) ) {
			WP_CLI::error( sprintf( 'Invalid ID "%s". Use the post ID, or the term ID for terms.', $id ) );
		}

		if ( ! is_string( $edition ) || '' === $edition ) {
			WP_CLI::error( 'Name the language with --edition=<id>, for example --edition=de.' );
		}

		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$ref     = new ObjectRef( $kind, (int) $id );

		Output::run( static fn (): array => self::change( Actor::command_line(), $ref, (string) $edition, $dry_run ) );
	}

	/**
	 * The command's result: the report of `PATCH /content/{kind}/{id}`,
	 * with the dry run's summary.
	 *
	 * @param Actor     $actor   Who changes it.
	 * @param ObjectRef $ref     Post or term.
	 * @param string    $edition Language ID.
	 * @param bool      $dry_run Only report.
	 * @return array<string,mixed>
	 */
	public static function change( Actor $actor, ObjectRef $ref, string $edition, bool $dry_run ): array {
		$report = ( new EditionAssignments() )->change_unlinked( $actor, $ref, $edition, $dry_run );

		if ( $dry_run ) {
			$report['summary'] = DryRunSummary::of( $report );
		}

		return $report;
	}
}
