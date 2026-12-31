<?php
/**
 * How long SiteChorus keeps activity and old change records.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use DateTimeImmutable;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Storage\OAuthClientsTable;

/**
 * The daily cleanup of what the site keeps only for a while: Activity
 * entries older than "Keep activity for" (`keep_activity`), except the
 * records of who erased personal data and who changed rights
 * (`ActivityLog::KEPT`), which stay, and each
 * translation's previous baseline once a newer one replaced it longer ago
 * than "Keep old change records for" (`keep_old_change_records`), counted
 * from when the current baseline was made. Current and pending baselines
 * always stay; `forever` deletes nothing.
 *
 * Three things the site never needs again go with them, whatever the
 * settings: where a tool registered from (its IP address and browser or
 * tool, `ToolRegistration`) once no login uses the tool any more, the
 * "left untranslated" marks of languages that are no longer in the
 * editions document (`LeftUntranslated::forget_other_editions()`), which
 * reads the languages from the database before each page of marks, so a
 * language added while the cleanup runs keeps its marks (a document that
 * cannot be read deletes no mark), and the totals of an erasure whose
 * last page is more than a day old (`PersonalDataEraser::forget_old_totals()`),
 * also on a site of a network that the person had left before they were
 * deleted.
 *
 * It runs with the daily `sitechorus_prune_baselines` event and deletes in
 * batches of `BATCH`, for about `TIME_LIMIT` seconds a day; each step runs
 * at least one batch, and what is left goes the next day.
 */
final class Retention {

	/**
	 * Most rows one statement deletes.
	 */
	public const BATCH = 5000;

	/**
	 * Most marks of languages that are gone one page reads. Each is deleted
	 * on its own, as WordPress's meta functions do, so a page stays well
	 * inside the time limit.
	 */
	public const MARKS_PAGE = 500;

	/**
	 * Seconds after which a daily run starts no further batch.
	 */
	public const TIME_LIMIT = 20;

	/**
	 * How far back each choice keeps records, as `DateTimeImmutable::modify()`
	 * reads it. `forever` has none.
	 */
	private const PERIODS = array(
		'90_days'  => '-90 days',
		'3_months' => '-3 months',
		'1_year'   => '-1 year',
		'2_years'  => '-2 years',
	);

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Baselines.
	 *
	 * @var BaselinesTable
	 */
	private BaselinesTable $baselines;

	/**
	 * Registered tools.
	 *
	 * @var OAuthClientsTable
	 */
	private OAuthClientsTable $clients;

	/**
	 * Create the cleanup.
	 *
	 * @param SettingsStore|null     $settings  Settings.
	 * @param ActivityLog|null       $activity  Activity log.
	 * @param BaselinesTable|null    $baselines Baselines.
	 * @param OAuthClientsTable|null $clients   Registered tools.
	 */
	public function __construct( ?SettingsStore $settings = null, ?ActivityLog $activity = null, ?BaselinesTable $baselines = null, ?OAuthClientsTable $clients = null ) {
		$this->settings  = $settings ?? new SettingsStore();
		$this->activity  = $activity ?? new ActivityLog();
		$this->baselines = $baselines ?? new BaselinesTable();
		$this->clients   = $clients ?? new OAuthClientsTable();
	}

	/**
	 * WP-Cron callback of the daily cleanup.
	 */
	public static function run_daily(): void {
		( new self() )->apply();
	}

	/**
	 * Delete what the settings no longer keep, and what the site never needs
	 * again.
	 *
	 * @param int|null $now The time to count from; null for now.
	 * @return array{activity:int,change_records:int,tool_registrations:int,left_untranslated:int,erasure_totals:int} Activity entries and previous baselines deleted, tools that forgot where they registered from, marks of languages that are gone deleted, and totals of erasures that stopped half-way deleted.
	 */
	public function apply( ?int $now = null ): array {
		$now      = $now ?? time();
		$settings = $this->settings->get();
		$deadline = microtime( true ) + self::TIME_LIMIT;

		return array(
			'activity'           => self::in_batches( self::cutoff( $settings->keep_activity, $now ), $deadline, fn ( string $before ): int => $this->activity->delete_older_than( $before, self::BATCH ) ),
			'change_records'     => self::in_batches( self::cutoff( $settings->keep_old_change_records, $now ), $deadline, fn ( string $before ): int => $this->baselines->prune_replaced_before( $before, self::BATCH ) ),
			'tool_registrations' => self::in_batches( '', $deadline, fn (): int => $this->clients->forget_unused_origins( self::BATCH ) ),
			'left_untranslated'  => LeftUntranslated::forget_other_editions( $deadline, self::MARKS_PAGE ),
			'erasure_totals'     => PersonalDataEraser::forget_old_totals( $now ),
		);
	}

	/**
	 * The time before which records are deleted, null when they are kept
	 * forever.
	 *
	 * @param string $keep A choice of `keep_activity` or `keep_old_change_records`.
	 * @param int    $now  The time to count from.
	 * @return string|null UTC time, `Y-m-d H:i:s`.
	 */
	public static function cutoff( string $keep, int $now ): ?string {
		if ( ! isset( self::PERIODS[ $keep ] ) ) {
			return null;
		}

		return ( new DateTimeImmutable( '@' . $now ) )->modify( self::PERIODS[ $keep ] )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Delete in batches until a batch is not full or the time is up.
	 *
	 * @param string|null $before   Cutoff, or an empty string for a step without one; null deletes nothing.
	 * @param float       $deadline When to start no further batch.
	 * @param callable    $delete   Deletes one batch before a time and says how many.
	 * @phpstan-param callable(string):int $delete
	 * @return int Rows deleted.
	 */
	private static function in_batches( ?string $before, float $deadline, callable $delete ): int {
		if ( null === $before ) {
			return 0;
		}

		$total = 0;

		do {
			$deleted = $delete( $before );
			$total  += $deleted;
		} while ( self::BATCH === $deleted && microtime( true ) < $deadline );

		return $total;
	}
}
