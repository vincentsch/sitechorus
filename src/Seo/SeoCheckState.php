<?php
/**
 * What SiteChorus keeps about the SEO check.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Jobs\NamedLock;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Storage\Ulid;

/**
 * The option `sitechorus_seo_check` (not autoloaded):
 *
 * - `running`: the check that is queued or running, or that failed, or
 *   null. Its `id`, `status` (`queued`, `running` or `failed`),
 *   `started_at`, `stepped_at` (when its last step saved what it did, null
 *   before the first), the `step` it is on, `progress` (null until the
 *   first step counted the objects), `units` (the work that is left, null
 *   until the first step planned it), `found` (what it found so far) and
 *   `scheduled` (false for a check WP-CLI works through in its own process,
 *   which no background action goes on with);
 * - `last`: the last finished result (`checked_at`, `counts`, `findings`),
 *   or null before the first one finished. A new result replaces it only
 *   when its check is finished.
 *
 * A check fails when a step throws, when Action Scheduler reports that its
 * action failed, or when it goes without a step for longer than it may
 * (`is_busy()`): half an hour in the background while no action of it waits
 * or runs, two minutes for one that WP-CLI works through itself. A
 * background check whose action waits is late, not lost, however long the
 * site's scheduled tasks take: it goes on when the action runs. The first
 * read that finds a check failed this way stores it (`get()`), and a step
 * of WP-CLI's that took longer than two minutes stores it too (`step()`).
 * A stored failed check is final: an action of it that runs late finds it
 * failed and changes nothing. It stays until the next one starts, which
 * takes its place.
 *
 * Every change reads the option again from the database and writes it
 * under one short lock. A check is saved only while it is still the stored
 * one and nobody else has saved it since it was read (`saves`), so the
 * steps of a check that another one replaced stop, and two processes never
 * go on with the same check.
 *
 * @phpstan-import-type Unit from SeoCheckSteps
 * @phpstan-import-type StoredFinding from SeoCheckFindings
 * @phpstan-type Progress array{done:int,total:int}
 * @phpstan-type Counts array{error:int,warning:int,notice:int}
 * @phpstan-type Running array{id:string,status:string,started_at:string,stepped_at:string|null,step:string|null,progress:Progress|null,units:list<Unit>|null,found:list<array<string,mixed>>,scheduled:bool,saves:int}
 * @phpstan-type Last array{checked_at:string,counts:Counts,findings:list<StoredFinding>}
 * @phpstan-type State array{running:Running|null,last:Last|null}
 */
final class SeoCheckState {

	public const OPTION = 'sitechorus_seo_check';

	public const QUEUED  = 'queued';
	public const RUNNING = 'running';

	/**
	 * A check that stopped before its end. It stays until the next one
	 * starts.
	 */
	public const FAILED = 'failed';

	/**
	 * Seconds without a step after which a queued or running background
	 * check counts as failed when no action of it waits or runs: a fatal
	 * error or a lost action ended it.
	 */
	public const ABANDONED_AFTER = 1800;

	/**
	 * Seconds without a step after which a check that WP-CLI works through
	 * in its own process counts as failed: nothing else goes on with it, so
	 * an interrupted command leaves it behind.
	 */
	public const STOPPED_AFTER = 120;

	/**
	 * The stored state, as this request knows it: one option read. A check
	 * that this read finds failed by time (`is_busy()`) is stored as failed
	 * first, so it stays failed.
	 *
	 * @return State
	 */
	public static function get(): array {
		$state   = self::stored( get_option( self::OPTION, array() ) );
		$running = $state['running'];

		if ( null !== $running && self::FAILED !== $running['status'] && ! self::is_busy( $state ) && self::fail_stopped( $running['id'] ) ) {
			$state = self::stored( get_option( self::OPTION, array() ) );
		}

		return $state;
	}

	/**
	 * Whether a check is queued or running: it has not failed, and its last
	 * step is recent enough, or, in the background, an action of it still
	 * waits or runs, however late. Action Scheduler is asked only about a
	 * check that has gone without a step for half an hour.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 * @return bool
	 */
	public static function is_busy( array $state ): bool {
		$running = $state['running'];

		if ( null === $running || self::FAILED === $running['status'] ) {
			return false;
		}

		if ( ! $running['scheduled'] ) {
			return ! self::quiet_for( $running, self::STOPPED_AFTER );
		}

		return ! self::quiet_for( $running, self::ABANDONED_AFTER ) || self::has_action( $running['id'] );
	}

	/**
	 * Whether a check that WP-CLI works through stopped: it is the stored
	 * one, and failed. Its command then ends as failed, while an action of a
	 * background check that finds it failed only changes nothing.
	 *
	 * @param string $id Check ID.
	 * @return bool
	 */
	public static function stopped_in_process( string $id ): bool {
		$running = self::fresh()['running'];

		return null !== $running && $id === $running['id'] && self::FAILED === $running['status'] && ! $running['scheduled'];
	}

	/**
	 * Whether an action of a check waits or runs in Action Scheduler.
	 *
	 * @param string $id Check ID.
	 * @return bool
	 */
	private static function has_action( string $id ): bool {
		return ScheduledEvents::action_scheduler_ready() && false !== as_next_scheduled_action( SeoCheck::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP );
	}

	/**
	 * Whether the stored check failed: a step or its action reported it, or
	 * it went without a step for longer than it may.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 * @return bool
	 */
	public static function has_failed( array $state ): bool {
		return null !== $state['running'] && ! self::is_busy( $state );
	}

	/**
	 * Store a new check, unless one is queued or running already.
	 *
	 * @param bool $scheduled Whether background actions work through it.
	 * @param bool $replace   Whether it replaces the one queued or running.
	 * @return array{started:bool,running:Running} The new check, or the one that goes on.
	 */
	public static function begin( bool $scheduled, bool $replace ): array {
		return self::change(
			static function ( array $state ) use ( $scheduled, $replace ): array {
				if ( null !== $state['running'] && ! $replace && self::is_busy( $state ) ) {
					return array(
						'started' => false,
						'running' => $state['running'],
					);
				}

				$state['running'] = array(
					'id'         => Ulid::generate()->to_string(),
					'status'     => self::QUEUED,
					'started_at' => IndexNowState::iso( time() ),
					'stepped_at' => null,
					'step'       => null,
					'progress'   => null,
					'units'      => null,
					'found'      => array(),
					'scheduled'  => $scheduled,
					'saves'      => 0,
				);

				self::save( $state );

				return array(
					'started' => true,
					'running' => $state['running'],
				);
			}
		);
	}

	/**
	 * A check by its ID, read from the database, while it is the stored one
	 * and has not failed.
	 *
	 * @param string $id Check ID.
	 * @return array<string,mixed>|null
	 * @phpstan-return Running|null
	 */
	public static function running( string $id ): ?array {
		$running = self::fresh()['running'];

		return null !== $running && $id === $running['id'] && self::FAILED !== $running['status'] ? $running : null;
	}

	/**
	 * Mark a check as failed while it is the stored one and has not failed
	 * yet. What it found so far goes; the last result stays. A step that is
	 * still at work somewhere stops at its next save.
	 *
	 * @param string $id Check ID.
	 * @return bool Whether it was marked.
	 */
	public static function fail( string $id ): bool {
		return self::change(
			static function ( array $state ) use ( $id ): bool {
				$running = $state['running'];

				if ( null === $running || $id !== $running['id'] || self::FAILED === $running['status'] ) {
					return false;
				}

				self::save( self::failed( $state ) );

				return true;
			}
		);
	}

	/**
	 * Store a check as failed when it is still the stored one and, read
	 * again under the lock, still failed by time.
	 *
	 * @param string $id Check ID.
	 * @return bool Whether it was stored as failed.
	 */
	private static function fail_stopped( string $id ): bool {
		return self::change(
			static function ( array $state ) use ( $id ): bool {
				if ( null === $state['running'] || $id !== $state['running']['id'] || self::FAILED === $state['running']['status'] || self::is_busy( $state ) ) {
					return false;
				}

				self::save( self::failed( $state ) );

				return true;
			}
		);
	}

	/**
	 * The state with its check failed: what it found so far goes; the last
	 * result stays.
	 *
	 * @param array $state State with a check.
	 * @phpstan-param State $state
	 * @return State
	 */
	private static function failed( array $state ): array {
		$running = $state['running'];

		if ( null === $running ) {
			return $state;
		}

		++$running['saves'];
		$running['status'] = self::FAILED;
		$running['units']  = null;
		$running['found']  = array();
		$state['running']  = $running;

		return $state;
	}

	/**
	 * Save what a step did. A step of a check WP-CLI works through that
	 * comes more than two minutes after the one before is not saved: the
	 * check is stored as failed, as a read would find it.
	 *
	 * @param array $running The check as the step leaves it.
	 * @phpstan-param Running $running
	 * @return array<string,mixed>|null The check as saved, null when another check, or another process, took over, or the check failed.
	 * @phpstan-return Running|null
	 */
	public static function step( array $running ): ?array {
		return self::change(
			static function ( array $state ) use ( $running ): ?array {
				if ( null === $state['running'] || ! self::is_current( $state, $running ) ) {
					return null;
				}

				if ( self::is_overdue( $state['running'] ) ) {
					self::save( self::failed( $state ) );

					return null;
				}

				++$running['saves'];
				$running['stepped_at'] = IndexNowState::iso( time() );
				$state['running']      = $running;

				self::save( $state );

				return $running;
			}
		);
	}

	/**
	 * Replace the last result with a finished check's. As for a step, a
	 * check WP-CLI works through that finishes more than two minutes after
	 * its last save is stored as failed instead.
	 *
	 * @param array $running  The check that is finished.
	 * @phpstan-param Running $running
	 * @param array $findings Its findings.
	 * @phpstan-param list<StoredFinding> $findings
	 * @return bool Whether it was stored; false when another check, or another process, took over, or the check failed.
	 */
	public static function finish( array $running, array $findings ): bool {
		return self::change(
			static function ( array $state ) use ( $running, $findings ): bool {
				if ( null === $state['running'] || ! self::is_current( $state, $running ) ) {
					return false;
				}

				if ( self::is_overdue( $state['running'] ) ) {
					self::save( self::failed( $state ) );

					return false;
				}

				self::save(
					array(
						'running' => null,
						'last'    => array(
							'checked_at' => IndexNowState::iso( time() ),
							'counts'     => SeoCheckFindings::counts( $findings ),
							'findings'   => $findings,
						),
					)
				);

				return true;
			}
		);
	}

	/**
	 * Whether a check that WP-CLI works through went more than two minutes
	 * without a save: what its process would save now comes too late, as a
	 * read finds it failed already.
	 *
	 * @param array $running Check.
	 * @phpstan-param Running $running
	 * @return bool
	 */
	private static function is_overdue( array $running ): bool {
		return ! $running['scheduled'] && self::quiet_for( $running, self::STOPPED_AFTER );
	}

	/**
	 * Whether a check's last step, or its start before the first, is at
	 * least so many seconds ago.
	 *
	 * @param array $running Check.
	 * @phpstan-param Running $running
	 * @param int   $seconds Seconds.
	 * @return bool
	 */
	private static function quiet_for( array $running, int $seconds ): bool {
		return (int) IndexNowState::time( $running['stepped_at'] ?? $running['started_at'] ) <= time() - $seconds;
	}

	/**
	 * Whether a check is the stored one, unchanged since it was read.
	 *
	 * @param array $state   Stored state.
	 * @phpstan-param State $state
	 * @param array $running Check.
	 * @phpstan-param Running $running
	 * @return bool
	 */
	private static function is_current( array $state, array $running ): bool {
		return null !== $state['running'] && $running['id'] === $state['running']['id'] && $running['saves'] === $state['running']['saves'];
	}

	/**
	 * Read the state from the database and change it, one change at a time.
	 * On a database without named locks the change goes on without one: at
	 * worst a check is worked through twice.
	 *
	 * @template T
	 * @param callable $change The change, which saves the state itself.
	 * @phpstan-param callable(State):T $change
	 * @return mixed What the change answered.
	 * @phpstan-return T
	 */
	private static function change( callable $change ): mixed {
		$lock  = new NamedLock( 'seo_check' );
		$taken = $lock->acquire( self::OPTION );

		try {
			return $change( self::fresh() );
		} finally {
			if ( $taken ) {
				$lock->release( self::OPTION );
			}
		}
	}

	/**
	 * The state as the database holds it now.
	 *
	 * @return State
	 */
	private static function fresh(): array {
		return self::stored( IndexNowState::fresh( self::OPTION ) );
	}

	/**
	 * Store the state.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * The state as stored; what cannot be read counts as not there.
	 *
	 * @param mixed $value Stored value.
	 * @return State
	 */
	private static function stored( mixed $value ): array {
		$value   = is_array( $value ) ? $value : array();
		$running = $value['running'] ?? null;
		$last    = $value['last'] ?? null;

		return array(
			'running' => is_array( $running ) ? self::stored_running( $running ) : null,
			'last'    => is_array( $last ) && is_string( $last['checked_at'] ?? null ) && is_array( $last['findings'] ?? null ) ? self::stored_last( $last['checked_at'], $last['findings'] ) : null,
		);
	}

	/**
	 * A stored check, or null when it cannot be read.
	 *
	 * @param array<mixed> $value Stored check.
	 * @return Running|null
	 */
	private static function stored_running( array $value ): ?array {
		if ( ! is_string( $value['id'] ?? null ) || ! is_string( $value['started_at'] ?? null ) ) {
			return null;
		}

		$progress = is_array( $value['progress'] ?? null ) ? $value['progress'] : null;
		$units    = null;

		foreach ( is_array( $value['units'] ?? null ) ? $value['units'] : array() as $unit ) {
			if ( is_array( $unit ) && is_string( $unit['step'] ?? null ) ) {
				$units[] = array(
					'step'    => $unit['step'],
					'of'      => is_string( $unit['of'] ?? null ) ? $unit['of'] : '',
					'edition' => is_string( $unit['edition'] ?? null ) ? $unit['edition'] : '',
					'after'   => (int) ( $unit['after'] ?? 0 ),
					'objects' => (int) ( $unit['objects'] ?? 0 ),
				);
			}
		}

		return array(
			'id'         => $value['id'],
			'status'     => in_array( $value['status'] ?? null, array( self::RUNNING, self::FAILED ), true ) ? (string) $value['status'] : self::QUEUED,
			'started_at' => $value['started_at'],
			'stepped_at' => is_string( $value['stepped_at'] ?? null ) ? $value['stepped_at'] : null,
			'step'       => is_string( $value['step'] ?? null ) ? $value['step'] : null,
			'progress'   => null === $progress ? null : array(
				'done'  => (int) ( $progress['done'] ?? 0 ),
				'total' => (int) ( $progress['total'] ?? 0 ),
			),
			'units'      => is_array( $value['units'] ?? null ) ? $units ?? array() : null,
			'found'      => array_values( array_filter( is_array( $value['found'] ?? null ) ? $value['found'] : array(), 'is_array' ) ),
			'scheduled'  => false !== ( $value['scheduled'] ?? true ),
			'saves'      => (int) ( $value['saves'] ?? 0 ),
		);
	}

	/**
	 * The stored last result, without findings that cannot be read.
	 *
	 * @param string       $checked_at When it was finished.
	 * @param array<mixed> $stored     Stored findings.
	 * @return Last
	 */
	private static function stored_last( string $checked_at, array $stored ): array {
		$findings = array();

		foreach ( $stored as $finding ) {
			$finding = is_array( $finding ) ? SeoCheckFindings::stored( $finding ) : null;

			if ( null !== $finding ) {
				$findings[] = $finding;
			}
		}

		return array(
			'checked_at' => $checked_at,
			'counts'     => SeoCheckFindings::counts( $findings ),
			'findings'   => $findings,
		);
	}
}
