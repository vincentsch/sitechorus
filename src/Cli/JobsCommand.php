<?php
/**
 * `wp sitechorus jobs`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Jobs\Selection;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Translation runs: list them, show one, stop one, retry its failed items.
 *
 * Prints JSON; exit codes: 0 success or dry run, 1 invalid arguments,
 * 2 refused, 3 not found.
 */
final class JobsCommand {

	/**
	 * List translation runs, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only runs with this status.
	 * ---
	 * options:
	 *   - queued
	 *   - running
	 *   - done
	 *   - cancelled
	 *   - failed
	 * ---
	 *
	 * [--limit=<limit>]
	 * : Most runs.
	 * ---
	 * default: 50
	 * ---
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
	 *     wp sitechorus jobs list --status=running
	 *
	 * @subcommand list
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$status = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : null;
		$limit  = (int) ( $assoc_args['limit'] ?? 50 );

		Output::run(
			static function () use ( $status, $limit ): array {
				$page = ( new JobService() )->list( Actor::command_line(), $status, $limit, null );

				return array( 'items' => $page['items'] );
			}
		);
	}

	/**
	 * Show a run with its items: what each item translates (its kind and ID),
	 * status, note and error.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Run ID.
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
	 *     wp sitechorus jobs show 01JD5A7K3Q8R2M4N6P8S0T2V4W
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function show( array $args, array $assoc_args ): void {
		unset( $assoc_args );

		$id = self::job_id( $args[0] ?? '' );

		Output::run( static fn (): array => ( new JobService() )->get( Actor::command_line(), $id ) );
	}

	/**
	 * Stop a run: items that have not started stop; the running item finishes.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Run ID.
	 *
	 * [--dry-run]
	 * : Show what would stop without changing anything.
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
	 *     wp sitechorus jobs cancel 01JD5A7K3Q8R2M4N6P8S0T2V4W
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function cancel( array $args, array $assoc_args ): void {
		$id      = self::job_id( $args[0] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new JobService() )->cancel( Actor::command_line(), $id, $dry_run ) );
	}

	/**
	 * Remove a run's row from Needs attention, for everyone. The run, its
	 * items and Retry stay.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Run ID.
	 *
	 * [--dry-run]
	 * : Show what would change without changing anything.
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
	 *     wp sitechorus jobs dismiss 01JD5A7K3Q8R2M4N6P8S0T2V4W
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function dismiss( array $args, array $assoc_args ): void {
		$id      = self::job_id( $args[0] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new JobService() )->dismiss( Actor::command_line(), $id, $dry_run ) );
	}

	/**
	 * Start a new run for exactly the failed items of a run, with its source.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Run ID.
	 *
	 * [--source=<source>]
	 * : Another translation source.
	 *
	 * [--dry-run]
	 * : Show the estimate without starting anything.
	 *
	 * [--yes]
	 * : Start a paid run without asking.
	 *
	 * [--wait]
	 * : Work through the run here and show progress until it ends. A run that pauses while its source cannot translate ends the wait with exit code 1.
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
	 *     wp sitechorus jobs retry 01JD5A7K3Q8R2M4N6P8S0T2V4W --yes --wait
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function retry( array $args, array $assoc_args ): void {
		$id      = self::job_id( $args[0] ?? '' );
		$source  = isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : '';
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$yes     = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false );
		$wait    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'wait', false );

		Output::run(
			static fn (): array => RunFlow::run(
				static fn ( bool $dry, ?string $estimate ): array => ( new JobService() )->start( Actor::command_line(), new RunRequest( Selection::failed_of( $id ), array(), $source, null, $estimate ), $dry ),
				$dry_run,
				$yes,
				$wait
			),
			RunFlow::exit_code( ... )
		);
	}

	/**
	 * A run ID argument.
	 *
	 * @param string $arg Argument.
	 * @return string
	 */
	private static function job_id( string $arg ): string {
		if ( 1 !== preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $arg ) ) {
			WP_CLI::error( 'Name the run by its ID, for example 01JD5A7K3Q8R2M4N6P8S0T2V4W.' );
		}

		return $arg;
	}
}
