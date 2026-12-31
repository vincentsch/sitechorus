<?php
/**
 * `wp sitechorus mark-up-to-date`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Security\Actor;
use SiteChorus\Sync\TranslationActions;
use WP_CLI;

/**
 * Accept a translation as matching its original.
 */
final class MarkUpToDateCommand {

	/**
	 * Mark the translation of a post as up to date with its original as it is now.
	 *
	 * Works for every status but missing, also for a translation not checked
	 * yet. Check the translation side by side first. When parts of the
	 * translation still have the original's text, it prints a warning that
	 * counts them and quotes one, on the dry run and when it marks, and
	 * marks all the same; `same_as_original` in the JSON lists them. With
	 * --all-not-checked instead of an ID, marks every page and post
	 * translation in the language that is not checked yet (such as the
	 * translations an import took over), one by one; translations you may
	 * not edit are skipped and counted. Prints JSON; exit codes: 0 success or
	 * dry run, 1 invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : The post the translation is made from, usually the original.
	 *
	 * --edition=<edition>
	 * : The language of the translation.
	 *
	 * [--all-not-checked]
	 * : Mark every translation in the language that is not checked yet.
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
	 *     wp sitechorus mark-up-to-date 41 --edition=en
	 *     wp sitechorus mark-up-to-date --all-not-checked --edition=de --dry-run
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'all-not-checked', false ) ) {
			if ( array() !== $args ) {
				WP_CLI::error( 'Name a post or use --all-not-checked, not both.' );
			}

			Output::run( static fn (): array => ( new TranslationActions() )->mark_all_not_checked( Actor::command_line(), $edition, $dry_run ) );
			return;
		}

		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the post by its ID, for example 41, or use --all-not-checked.' );
		}

		$id = (int) $args[0];

		Output::run(
			static function () use ( $id, $edition, $dry_run ): array {
				$report = ( new TranslationActions() )->mark_up_to_date( Actor::command_line(), $id, $edition, $dry_run );

				// A warning line, never a question: scripts run this command.
				if ( ( $report['same_as_original']['count'] ?? 0 ) > 0 && is_string( $report['summary'][0] ?? null ) ) {
					WP_CLI::warning( $report['summary'][0] );
				}

				return $report;
			}
		);
	}
}
