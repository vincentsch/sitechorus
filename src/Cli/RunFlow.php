<?php
/**
 * Estimate, confirm and start a run from WP-CLI.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Jobs\JobService;
use SiteChorus\Jobs\JobView;
use SiteChorus\Jobs\Runner;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * The flow every run command shares: estimate first; for a paid source
 * with something to translate ask for confirmation unless `--yes`; start
 * the run with that estimate; with `--wait`, work through the run in this
 * process and show progress until it ends. Progress and questions go to
 * STDERR, so STDOUT stays one JSON document.
 *
 * A run that pauses ends the wait: its source cannot translate, and a
 * pause may last a day. The command prints the run as it is then, says on
 * STDERR how the run goes on and how to follow it, and exits 1
 * (`exit_code()`), the code of a run that has not finished.
 */
final class RunFlow {

	/**
	 * Run the flow.
	 *
	 * @param callable $start   Starts the run: receives the dry-run flag and the estimate ID.
	 * @phpstan-param callable(bool, ?string): array<string,mixed> $start
	 * @param bool     $dry_run Only estimate.
	 * @param bool     $yes     Start a paid run without asking.
	 * @param bool     $wait    Work through the run here until it ends or pauses.
	 * @return array<string,mixed>
	 */
	public static function run( callable $start, bool $dry_run, bool $yes, bool $wait ): array {
		$preview  = $start( true, null );
		$estimate = is_array( $preview['estimate'] ?? null ) ? $preview['estimate'] : array();

		if ( $dry_run || false === ( $preview['changed'] ?? true ) || ! isset( $preview['estimate'] ) ) {
			return $preview;
		}

		// Nothing is asked about a run that sends nothing.
		if ( true === ( $estimate['paid'] ?? false ) && 0 !== ( $estimate['segments'] ?? null ) && ! $yes ) {
			self::say( (string) ( $estimate['sentence'] ?? '' ) );
			WP_CLI::confirm( 'Start the run?' );
		}

		$result = $start( false, is_string( $estimate['id'] ?? null ) ? $estimate['id'] : null );
		$job    = is_array( $result['job'] ?? null ) ? $result['job'] : null;

		if ( $wait && null !== $job && is_string( $job['id'] ?? null ) ) {
			$result['job'] = self::wait( $job['id'] );
		}

		return $result;
	}

	/**
	 * Work through a run in this process until it ends or pauses, showing
	 * progress. At a pause, STDERR gets the run's pause sentence, how the
	 * run goes on and how to follow it, and the wait returns the run as it
	 * is then (`running`, with `paused`).
	 *
	 * @param string $job_id Run ID.
	 * @return array<string,mixed> The run with its items.
	 */
	public static function wait( string $job_id ): array {
		$service = new JobService();
		$runner  = new Runner();
		$job     = $service->get( Actor::command_line(), $job_id );
		$shown   = '';

		while ( in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
			$runner->run( $job_id );
			$job = $service->get( Actor::command_line(), $job_id );

			$paused   = is_array( $job['paused'] ?? null ) ? $job['paused'] : null;
			$progress = JobView::work_progress( $job );
			$line     = sprintf( '%d of %d done.', $progress['done'], $progress['total'] ) . ( null === $paused ? '' : ' ' . (string) $paused['sentence'] );
			if ( $line !== $shown ) {
				self::say( $line );
				$shown = $line;
			}

			if ( null !== $paused ) {
				self::say( self::after_pause( $job_id ) );
				break;
			}

			if ( in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
				// Items waiting for a retry after a refused call.
				sleep( 2 );
			}
		}//end while

		return $job;
	}

	/**
	 * The exit code of a run command once it printed its answer: 1 when it
	 * stopped waiting for a run that paused (the code of a run that has not
	 * finished), also when only one of its runs into several languages did;
	 * 0 otherwise.
	 *
	 * @param array<string,mixed> $result The answer: one run's, or `runs` with one per language.
	 * @return int
	 */
	public static function exit_code( array $result ): int {
		$answers = is_array( $result['runs'] ?? null ) ? $result['runs'] : array( $result );

		foreach ( $answers as $answer ) {
			if ( is_array( $answer ) && is_array( $answer['job'] ?? null ) && is_array( $answer['job']['paused'] ?? null ) ) {
				return Output::EXIT_NOT_FINISHED;
			}
		}

		return 0;
	}

	/**
	 * What the terminal says when the wait ends at a pause: how the run
	 * goes on, and how to follow it. Without Action Scheduler nothing
	 * drives the run until it works: the hourly upkeep then gives the run
	 * its next action.
	 *
	 * @param string $job_id Run ID.
	 * @return string
	 */
	private static function after_pause( string $job_id ): string {
		$goes_on = ScheduledEvents::action_scheduler_ready()
			? 'Stopped waiting while the run is paused. It goes on by itself in the background.'
			: 'Stopped waiting while the run is paused. It goes on only once WordPress\'s background tasks work on this site.';

		return $goes_on . ' Follow it with: wp sitechorus jobs show ' . $job_id;
	}

	/**
	 * A line for the person at the terminal, on STDERR.
	 *
	 * @param string $line Line.
	 */
	public static function say( string $line ): void {
		if ( '' !== $line && defined( 'STDERR' ) ) {
			fwrite( STDERR, $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Progress for the terminal; STDOUT holds the JSON document.
		}
	}
}
