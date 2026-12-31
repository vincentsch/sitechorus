<?php
/**
 * Whether WordPress's scheduled tasks run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Runtime;

/**
 * One cheap read of whether WordPress's scheduled tasks (WP-Cron) run on
 * this site: the `DISABLE_WP_CRON` constant and WordPress's cron option.
 * It never reads Action Scheduler's store, never makes an HTTP request and
 * never runs WP-Cron itself.
 *
 * With WP-Cron off, something else has to run the scheduled tasks, such
 * as a server cron job. When nothing does, WordPress's own events stay
 * overdue, so the site counts as stalled once the oldest event is more
 * than an hour overdue: a server cron job every 15 or 30 minutes is never
 * reported. With WP-Cron on, events run on the next visit, so a quiet
 * site is never stalled. Action Scheduler's actions are not read: without
 * any cron the WP-Cron events are overdue too, and a jammed queue on a
 * site with a working server cron job must not get advice about cron.
 *
 * @phpstan-type State array{wp_cron:bool,stalled:bool,overdue_since:?string,sentence:string}
 */
final class ScheduledTasks {

	/**
	 * How long the oldest WP-Cron event may be overdue before the site
	 * counts as stalled, in seconds.
	 */
	public const STALLED_AFTER = 3600;

	/**
	 * Whether WP-Cron runs on visits, null to read `DISABLE_WP_CRON`.
	 *
	 * @var bool|null
	 */
	private ?bool $wp_cron;

	/**
	 * Due times of the scheduled WP-Cron events, null to read the cron option.
	 *
	 * @var list<int>|null
	 */
	private ?array $due;

	/**
	 * The current time, null for `time()`.
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Create the reader. The arguments are for tests; the site's own values
	 * are read when they are null.
	 *
	 * @param bool|null      $wp_cron Whether WP-Cron runs on visits.
	 * @param list<int>|null $due     Due times of the scheduled WP-Cron events.
	 * @param int|null       $now     The current time.
	 */
	public function __construct( ?bool $wp_cron = null, ?array $due = null, ?int $now = null ) {
		$this->wp_cron = $wp_cron;
		$this->due     = $due;
		$this->now     = $now;
	}

	/**
	 * Whether scheduled tasks run, as `GET /status` reports it in
	 * `site.scheduled_tasks`.
	 *
	 * @return State
	 */
	public function state(): array {
		$wp_cron = $this->wp_cron ?? ! ( defined( 'DISABLE_WP_CRON' ) && true === (bool) constant( 'DISABLE_WP_CRON' ) );
		$oldest  = $wp_cron ? null : $this->oldest_due();
		$stalled = null !== $oldest && $oldest < ( $this->now ?? time() ) - self::STALLED_AFTER;

		return array(
			'wp_cron'       => $wp_cron,
			'stalled'       => $stalled,
			'overdue_since' => $stalled ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $oldest ) : null,
			'sentence'      => match ( true ) {
				$stalled => self::stalled_sentence(),
				! $wp_cron => __( 'WordPress\'s scheduled tasks are off, and something else runs them on time, such as a server cron job.', 'sitechorus' ),
				default => __( 'WordPress runs scheduled tasks when the site gets visits.', 'sitechorus' ),
			},
		);
	}

	/**
	 * Whether the site's scheduled tasks are off and overdue.
	 *
	 * @return bool
	 */
	public function stalled(): bool {
		return $this->state()['stalled'];
	}

	/**
	 * What a stalled site means for the person: the sentence of the
	 * Overview's row and of `site.scheduled_tasks`.
	 *
	 * @return string
	 */
	public static function stalled_sentence(): string {
		return __( 'WordPress\'s scheduled tasks are off on this site, and background work is overdue. Automatic updates and translations, large runs and cleanups can wait until you turn scheduled tasks on or add a server cron job.', 'sitechorus' );
	}

	/**
	 * The due time of the oldest scheduled WP-Cron event, null when none is
	 * scheduled.
	 *
	 * @return int|null
	 */
	private function oldest_due(): ?int {
		$due = $this->due;

		if ( null === $due ) {
			$cron = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
			$due  = array_values( array_filter( array_keys( is_array( $cron ) ? $cron : array() ), 'is_int' ) );
		}

		return array() === $due ? null : min( $due );
	}
}
