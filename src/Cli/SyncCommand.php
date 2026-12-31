<?php
/**
 * `wp sitechorus sync`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Jobs\PostRuns;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\SyncReport;
use SiteChorus\Sync\TranslationActions;
use WP_CLI;

/**
 * Where the translations of a post stand, and their pending updates.
 */
final class SyncCommand {

	/**
	 * Show where the translation of a post stands: status, change set, decisions and a text diff.
	 *
	 * Without `--edition`, every language but the post's own. With
	 * `--apply-pending` or `--discard-pending`, applies or drops the update
	 * waiting for a published translation under "Save updates as drafts".
	 * With `--update`, updates the translation now with a translation source,
	 * as a run under the same estimate and confirmation rules as `translate`.
	 * Prints JSON; exit codes: 0 success or dry run, 1 invalid arguments,
	 * 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post the translation is made from, usually the original.
	 *
	 * [--edition=<edition>]
	 * : The language of the translation.
	 *
	 * [--apply-pending]
	 * : Apply the pending update. Needs --edition.
	 *
	 * [--discard-pending]
	 * : Drop the pending update. Needs --edition.
	 *
	 * [--update]
	 * : Update the translation now: only the outstanding parts are sent, parts edited by hand are kept. Needs --edition.
	 *
	 * [--source=<source>]
	 * : With --update: the translation source. Defaults to the source that last updated the translation; an update that needs no new text needs none.
	 *
	 * [--yes]
	 * : With --update: start a paid run without asking.
	 *
	 * [--wait]
	 * : With --update: work through the run here until it ends. A run that pauses while its source cannot translate ends the wait with exit code 1.
	 *
	 * [--dry-run]
	 * : With --apply-pending, --discard-pending or --update: show what would happen without changing anything.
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
	 *     wp sitechorus sync 41
	 *     wp sitechorus sync 41 --edition=en
	 *     wp sitechorus sync 41 --edition=en --apply-pending
	 *     wp sitechorus sync 41 --edition=en --update --source=wordpress-ai --yes --wait
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the post by its ID, for example 41.' );
		}

		$id      = (int) $args[0];
		$edition = isset( $assoc_args['edition'] ) ? (string) $assoc_args['edition'] : '';
		$apply   = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'apply-pending', false );
		$discard = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'discard-pending', false );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$update  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'update', false );

		if ( (int) $apply + (int) $discard + (int) $update > 1 ) {
			WP_CLI::error( 'Use only one of --apply-pending, --discard-pending and --update.' );
		}

		if ( ( $apply || $discard || $update ) && '' === $edition ) {
			WP_CLI::error( 'Name the language of the translation with --edition.' );
		}

		if ( $update ) {
			$source = isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : null;
			$yes    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false );
			$wait   = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'wait', false );

			Output::run(
				static fn (): array => RunFlow::run(
					static fn ( bool $dry, ?string $estimate ): array => ( new PostRuns() )->update( Actor::command_line(), $id, $edition, $source, $estimate, $dry ),
					$dry_run,
					$yes,
					$wait
				),
				RunFlow::exit_code( ... )
			);
			return;
		}

		Output::run(
			static function () use ( $id, $edition, $apply, $discard, $dry_run ): array {
				if ( $apply || $discard ) {
					return ( new TranslationActions() )->handle_pending( Actor::command_line(), $id, $edition, $apply ? TranslationActions::PENDING_APPLY : TranslationActions::PENDING_DISCARD, $dry_run );
				}

				$reports = new SyncReport();

				return '' === $edition ? $reports->for_all( Actor::command_line(), $id ) : $reports->for_edition( Actor::command_line(), $id, $edition );
			}
		);
	}
}
