<?php
/**
 * The posts waiting for an automatic run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Runtime\ScheduledEvents;

/**
 * The posts waiting for an automatic run, per source and edition, each with
 * the time it was first queued, in an option that is not autoloaded. By
 * default the queue of automatic updates: the option
 * `sitechorus_auto_updates` holds the originals whose translations an
 * automatic update will bring up to date. The automatic translation of new
 * pages and posts keeps its own queue the same way
 * (`AutoTranslations::queue_store()`: `sitechorus_auto_translations`, its
 * own lock and delay filter).
 *
 * The run of a source and edition is due five minutes after the latest
 * save (`DELAY`, changed by the queue's delay filter), but never later
 * than 30 minutes after the oldest queued post (`CEILING`), so saving
 * five times in a row causes one run, and a site with constant edits still
 * gets its updates (`run_at()`). Changes happen under a named lock, so two
 * saves or a save and the run never lose a post.
 *
 * A post stays queued until its run has started, or a person has to do
 * something first. Each try (`attempt()`) first writes down when the next
 * one is due, 5, 15, 30 and 60 minutes later and then every hour, as a
 * paused run waits (`RunPause::wait()`), so a try that fails or breaks off
 * loses nothing and no other action takes the post meanwhile. The first
 * try after a day is the last (`last_tries()`). Posts that are tried again
 * have their own action, so a newly queued post neither moves nor shortens
 * their pauses, and tries are at least five minutes apart.
 *
 * The option holds only the time each post was queued. What is known of its
 * tries (`Tried`: when it was queued, when it was tried first, how often,
 * and when it is tried next) is in an option of its own (`tries_option()`),
 * so a release that knows only the first one still finds every post. The
 * tries of a post count only while it is queued with the same time, so what
 * such a release did meanwhile is not mistaken for them.
 *
 * @phpstan-type Tried array{queued:int,since:int,tries:int,next:int}
 * @phpstan-type Queue array<string,array<string,array<int,int|Tried>>>
 */
final class AutoUpdateQueue {

	public const OPTION = 'sitechorus_auto_updates';

	/**
	 * The delay filter of automatic updates.
	 */
	public const DELAY_FILTER = 'sitechorus_auto_update_delay';

	/**
	 * Seconds between the latest save and the run.
	 */
	public const DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Most seconds between the first queued original and the run.
	 */
	public const CEILING = 30 * MINUTE_IN_SECONDS;

	/**
	 * The option that holds the queue.
	 *
	 * @var string
	 */
	private string $option;

	/**
	 * Lock around the option's changes.
	 *
	 * @var NamedLock
	 */
	private NamedLock $lock;

	/**
	 * The filter that changes the delay.
	 *
	 * @var non-empty-string
	 */
	private string $delay_filter;

	/**
	 * The hook of its actions.
	 *
	 * @var string
	 */
	private string $hook;

	/**
	 * Create the queue.
	 *
	 * @param string         $option       Option that holds the queue.
	 * @param NamedLock|null $lock         Lock around its changes, `auto_update` by default.
	 * @param string         $delay_filter Filter that changes the delay.
	 * @phpstan-param non-empty-string $delay_filter
	 * @param string         $hook         Hook of its actions.
	 */
	public function __construct( string $option = self::OPTION, ?NamedLock $lock = null, string $delay_filter = self::DELAY_FILTER, string $hook = AutoUpdates::HOOK ) {
		$this->option       = $option;
		$this->lock         = $lock ?? new NamedLock( 'auto_update', 5 );
		$this->delay_filter = $delay_filter;
		$this->hook         = $hook;
	}

	/**
	 * The option that holds the queue.
	 *
	 * @return string
	 */
	public function option(): string {
		return $this->option;
	}

	/**
	 * The option that holds the tries of the queued posts.
	 *
	 * @return string
	 */
	public function tries_option(): string {
		return $this->option . '_tries';
	}

	/**
	 * Whether a queued post was tried and waits for its next try. One whose
	 * try did not count (`put_back()`) is still a newly queued one.
	 *
	 * @param int|array $entry Entry of the queue.
	 * @phpstan-param int|Tried $entry
	 * @phpstan-assert-if-true Tried $entry
	 * @return bool
	 */
	public static function waits( int|array $entry ): bool {
		return is_array( $entry ) && $entry['tries'] > 0;
	}

	/**
	 * When the newly queued posts among some were queued.
	 *
	 * @param array<int,int|Tried> $queued Entries by post ID.
	 * @return array<int,int>
	 */
	private static function new_posts( array $queued ): array {
		return array_map( static fn ( int|array $entry ): int => is_int( $entry ) ? $entry : $entry['queued'], array_filter( $queued, static fn ( int|array $entry ): bool => ! self::waits( $entry ) ) );
	}

	/**
	 * When the run of a source and edition is due: the delay after now,
	 * but no later than the ceiling after the oldest queued original, and
	 * never before now.
	 *
	 * @param array<int,int> $queued First-queued times by post ID.
	 * @param int            $now    Now.
	 * @param int            $delay  Seconds after the latest save.
	 * @return int Unix time.
	 */
	public static function run_at( array $queued, int $now, int $delay ): int {
		$at = $now + max( 0, $delay );

		if ( array() !== $queued ) {
			$at = min( $at, min( $queued ) + self::CEILING );
		}

		return max( $now, $at );
	}

	/**
	 * The delay of a source and edition, through the queue's own filter:
	 * `sitechorus_auto_update_delay` (the seconds between an original's
	 * latest save and the automatic update of its translations) or
	 * `sitechorus_auto_translate_new_delay` (the seconds between the latest
	 * new page or post and its automatic translation). Both get the seconds
	 * (five minutes by default), the source ID and the edition ID.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @return int Seconds.
	 */
	public function delay( string $source, string $edition ): int {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- One of the two documented filters above, named by the queue's owner.
		$delay = apply_filters( $this->delay_filter, self::DELAY, $source, $edition );

		return is_numeric( $delay ) ? max( 0, (int) $delay ) : self::DELAY;
	}

	/**
	 * Queue originals for a source and edition. An original already queued
	 * keeps its first time, and one that waits for its next try keeps
	 * waiting.
	 *
	 * @param string         $source  Source ID.
	 * @param string         $edition Edition.
	 * @param array<int,int> $posts   First-queued times by post ID.
	 * @return array<int,int> What is newly queued for the pair now, not what waits for its next try.
	 */
	public function add( string $source, string $edition, array $posts ): array {
		return $this->change(
			static function ( array $queue ) use ( $source, $edition, $posts ): array {
				$pair = $queue[ $source ][ $edition ] ?? array();

				foreach ( $posts as $post_id => $time ) {
					$queued = $pair[ (int) $post_id ] ?? $time;

					$pair[ (int) $post_id ] = is_int( $queued ) ? min( $time, $queued ) : $queued;
				}

				$queue[ $source ][ $edition ] = $pair;

				return array( $queue, self::new_posts( $pair ) );
			}
		);
	}

	/**
	 * Take posts for a try: the newly queued ones, or those whose next try
	 * is due. They stay queued with the time of the try after this one.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param bool   $retry   Whether to take those that are tried again.
	 * @param int    $now     Now.
	 * @return array<int,int|Tried> The posts as they were queued, the oldest first.
	 */
	public function attempt( string $source, string $edition, bool $retry, int $now ): array {
		return $this->change(
			static function ( array $queue ) use ( $source, $edition, $retry, $now ): array {
				$taken = array();

				foreach ( $queue[ $source ][ $edition ] ?? array() as $post_id => $entry ) {
					if ( self::waits( $entry ) ? ! $retry || $entry['next'] > $now : $retry ) {
						continue;
					}

					$tried = is_int( $entry ) ? array(
						'queued' => $entry,
						'since'  => $now,
						'tries'  => 0,
						'next'   => $now,
					) : $entry;

					++$tried['tries'];
					$tried['next'] = $now + RunPause::wait( $tried['tries'] );

					$taken[ $post_id ]                        = $entry;
					$queue[ $source ][ $edition ][ $post_id ] = $tried;
				}

				uasort( $taken, static fn ( int|array $a, int|array $b ): int => ( is_int( $a ) ? $a : $a['queued'] ) <=> ( is_int( $b ) ? $b : $b['queued'] ) );

				return array( $queue, $taken );
			}
		);
	}

	/**
	 * The posts of a try, by the run that takes them: newly queued ones go
	 * together. Those that are tried again go in two halves, divided
	 * differently each time, so one post the source cannot take does not
	 * hold back the others, and a source that is down is asked twice at
	 * most.
	 *
	 * @param array<int,int|Tried> $taken Posts as `attempt()` returned them.
	 * @return list<array<int,int|Tried>>
	 */
	public static function parts( array $taken ): array {
		if ( array() === $taken ) {
			return array();
		}

		$tries = array_map( static fn ( int|array $entry ): int => is_int( $entry ) ? 0 : $entry['tries'], $taken );

		if ( 1 === count( $taken ) || 0 === max( $tries ) ) {
			return array( $taken );
		}

		uksort( $taken, static fn ( int $a, int $b ): int => strcmp( md5( $a . ':' . $tries[ $a ] ), md5( $b . ':' . $tries[ $b ] ) ) );

		return array_chunk( $taken, max( 1, (int) ceil( count( $taken ) / 2 ) ), true );
	}

	/**
	 * The posts among some whose try is the last: they were tried first a
	 * day ago or longer.
	 *
	 * @param array<int,int|Tried> $queued The posts as they were queued.
	 * @param int                  $now    Now.
	 * @return list<int>
	 */
	public static function last_tries( array $queued, int $now ): array {
		return array_keys( array_filter( $queued, static fn ( int|array $entry ): bool => is_array( $entry ) && $now - $entry['since'] >= RunPause::LONGEST ) );
	}

	/**
	 * Put posts back after a try that does not count, and try them at
	 * another time. Their day goes on, and a post that left the queue
	 * meanwhile, as at its last try, does not come back.
	 *
	 * @param string               $source  Source ID.
	 * @param string               $edition Edition.
	 * @param array<int,int|Tried> $queued  The posts as they were queued.
	 * @param int                  $at      Unix time.
	 */
	public function put_back( string $source, string $edition, array $queued, int $at ): void {
		$new = $this->change(
			static function ( array $queue ) use ( $source, $edition, $queued, $at ): array {
				$back = array();

				foreach ( $queued as $post_id => $entry ) {
					$tried = $queue[ $source ][ $edition ][ $post_id ] ?? null;

					if ( is_array( $tried ) ) {
						$back[ $post_id ] = array(
							'queued' => $tried['queued'],
							'since'  => $tried['since'],
							'tries'  => is_int( $entry ) ? 0 : $entry['tries'],
							'next'   => $at,
						);

						$queue[ $source ][ $edition ][ $post_id ] = $back[ $post_id ];
					}
				}

				return array( $queue, self::new_posts( $back ) );
			}
		);

		if ( array() !== $new ) {
			$this->schedule( $source, $edition, $at );
		}
	}

	/**
	 * Try posts again no earlier than a time the source named.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param list<int> $posts
	 * @param int    $at      Unix time.
	 */
	public function postpone( string $source, string $edition, array $posts, int $at ): void {
		$this->change(
			static function ( array $queue ) use ( $source, $edition, $posts, $at ): array {
				foreach ( $posts as $post_id ) {
					$entry = $queue[ $source ][ $edition ][ $post_id ] ?? null;

					if ( is_array( $entry ) ) {
						$queue[ $source ][ $edition ][ $post_id ] = array( 'next' => max( $at, $entry['next'] ) ) + $entry;
					}
				}

				return array( $queue, null );
			}
		);
	}

	/**
	 * Take posts out of the queue: their run started, a person has to do
	 * something first, or they need no run any more.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param array<int> $posts
	 */
	public function remove( string $source, string $edition, array $posts ): void {
		if ( array() === $posts ) {
			return;
		}

		$this->change(
			static function ( array $queue ) use ( $source, $edition, $posts ): array {
				$queue[ $source ][ $edition ] = array_diff_key( $queue[ $source ][ $edition ] ?? array(), array_flip( $posts ) );

				return array( $queue, null );
			}
		);
	}

	/**
	 * Take what is queued for a source and edition, leaving nothing.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @return array<int,int|Tried> The posts as they were queued.
	 */
	public function take( string $source, string $edition ): array {
		return $this->change(
			static function ( array $queue ) use ( $source, $edition ): array {
				$pair = $queue[ $source ][ $edition ] ?? array();
				unset( $queue[ $source ][ $edition ] );

				return array( $queue, $pair );
			}
		);
	}

	/**
	 * Drop everything queued for a source.
	 *
	 * @param string $source Source ID.
	 * @return list<string> The editions it had queued.
	 */
	public function forget_source( string $source ): array {
		return $this->change(
			static function ( array $queue ) use ( $source ): array {
				$editions = array_map( 'strval', array_keys( $queue[ $source ] ?? array() ) );
				unset( $queue[ $source ] );

				return array( $queue, $editions );
			}
		);
	}

	/**
	 * Schedule the one action of a source and edition at a time, replacing
	 * the one that waits: the action of newly queued posts (arguments
	 * `[ source, edition ]`) or that of posts that are tried again
	 * (`[ source, edition, 'retry' ]`). Waits for Action Scheduler when it
	 * is not ready on this site yet (the hourly upkeep schedules it then).
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param int    $at      Unix time.
	 * @param bool   $retry   Whether it is the action of posts that are tried again.
	 */
	public function schedule( string $source, string $edition, int $at, bool $retry = false ): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		$args = self::args( $source, $edition, $retry );

		as_unschedule_action( $this->hook, $args, ScheduledEvents::ACTION_GROUP );
		as_schedule_single_action( $at, $this->hook, $args, ScheduledEvents::ACTION_GROUP );
	}

	/**
	 * After a try: schedule the next try of the posts that wait for one, at
	 * least five minutes from now. An action that comes earlier stays.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 */
	public function schedule_next_try( string $source, string $edition ): void {
		$tried = array_filter( $this->all()[ $source ][ $edition ] ?? array(), static fn ( int|array $entry ): bool => self::waits( $entry ) );

		if ( array() === $tried || ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		$at      = max( time() + RunPause::wait( 1 ), min( array_column( $tried, 'next' ) ) );
		$planned = as_next_scheduled_action( $this->hook, self::args( $source, $edition, true ), ScheduledEvents::ACTION_GROUP );

		if ( ! is_int( $planned ) || $planned > $at ) {
			$this->schedule( $source, $edition, $at, true );
		}
	}

	/**
	 * Drop the waiting actions of a source and edition.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 */
	public function unschedule( string $source, string $edition ): void {
		if ( ScheduledEvents::action_scheduler_ready() ) {
			as_unschedule_all_actions( $this->hook, self::args( $source, $edition, false ), ScheduledEvents::ACTION_GROUP );
			as_unschedule_all_actions( $this->hook, self::args( $source, $edition, true ), ScheduledEvents::ACTION_GROUP );
		}
	}

	/**
	 * Hourly upkeep: queued posts without a waiting action (it was lost, or
	 * Action Scheduler was not ready when they were queued) get one.
	 */
	public function upkeep(): void {
		if ( ! ScheduledEvents::action_scheduler_ready() ) {
			return;
		}

		$now = time();

		foreach ( $this->all() as $source => $editions ) {
			foreach ( $editions as $edition => $queued ) {
				$new = self::new_posts( $queued );

				if ( array() !== $new && false === as_next_scheduled_action( $this->hook, self::args( $source, $edition, false ), ScheduledEvents::ACTION_GROUP ) ) {
					$this->schedule( $source, $edition, self::run_at( $new, $now, 0 ) );
				}

				$tried = array_filter( $queued, static fn ( int|array $entry ): bool => self::waits( $entry ) );

				if ( array() !== $tried && false === as_next_scheduled_action( $this->hook, self::args( $source, $edition, true ), ScheduledEvents::ACTION_GROUP ) ) {
					$this->schedule( $source, $edition, max( $now, min( array_column( $tried, 'next' ) ) ), true );
				}
			}
		}
	}

	/**
	 * The arguments of an action.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param bool   $retry   Whether it is the action of posts that are tried again.
	 * @return list<string>
	 */
	private static function args( string $source, string $edition, bool $retry ): array {
		return $retry ? array( $source, $edition, 'retry' ) : array( $source, $edition );
	}

	/**
	 * Every queued source and edition.
	 *
	 * @return Queue
	 */
	public function all(): array {
		wp_cache_delete( $this->option, 'options' );
		wp_cache_delete( $this->tries_option(), 'options' );

		return self::stored( get_option( $this->option, array() ), get_option( $this->tries_option(), array() ) );
	}

	/**
	 * Change the stored queue under the lock. Without the lock (the
	 * database did not answer in time) the change is made anyway: losing
	 * nothing of a save matters more than a rare race.
	 *
	 * @template T
	 * @param callable $change Returns the new queue and the result.
	 * @phpstan-param callable(Queue):array{0:Queue,1:T} $change
	 * @return T
	 */
	private function change( callable $change ): mixed {
		$locked = $this->lock->acquire( 'queue' );

		try {
			[ $queue, $result ] = $change( $this->all() );

			$pairs = static fn ( callable $of ): array => array_filter( array_map( static fn ( array $editions ): array => array_filter( array_map( $of, $editions ) ), $queue ) );

			self::store( $this->option, $pairs( static fn ( array $posts ): array => array_map( static fn ( int|array $entry ): int => is_int( $entry ) ? $entry : $entry['queued'], $posts ) ) );
			self::store( $this->tries_option(), $pairs( static fn ( array $posts ): array => array_filter( $posts, 'is_array' ) ) );

			return $result;
		} finally {
			if ( $locked ) {
				$this->lock->release( 'queue' );
			}
		}
	}

	/**
	 * Store an option of the queue, or remove it when it holds nothing.
	 *
	 * @param string              $option Option.
	 * @param array<string,mixed> $value  What it holds.
	 */
	private static function store( string $option, array $value ): void {
		if ( array() === $value ) {
			delete_option( $option );
		} else {
			update_option( $option, $value, false );
		}
	}

	/**
	 * The queue as stored, with the tries of its posts; malformed entries
	 * are left out.
	 *
	 * @param mixed $value Stored times by source, edition and post.
	 * @param mixed $tries Stored tries by source, edition and post.
	 * @return Queue
	 */
	private static function stored( mixed $value, mixed $tries ): array {
		$queue = array();

		foreach ( is_array( $value ) ? $value : array() as $source => $editions ) {
			foreach ( is_array( $editions ) ? $editions : array() as $edition => $posts ) {
				foreach ( is_array( $posts ) ? $posts : array() as $post_id => $time ) {
					if ( is_numeric( $post_id ) && (int) $post_id > 0 && is_int( $time ) ) {
						$queue[ (string) $source ][ (string) $edition ][ (int) $post_id ] = self::tried( is_array( $tries ) ? $tries[ $source ][ $edition ][ $post_id ] ?? null : null, $time ) ?? $time;
					}
				}
			}
		}

		return $queue;
	}

	/**
	 * The stored tries of a queued post, null when it has none, they are
	 * malformed, or they are of an earlier time it was queued.
	 *
	 * @param mixed $entry  Stored entry.
	 * @param int   $queued When the post was queued.
	 * @return Tried|null
	 */
	private static function tried( mixed $entry, int $queued ): ?array {
		return is_array( $entry ) && ( $entry['queued'] ?? null ) === $queued && is_int( $entry['since'] ?? null ) && is_int( $entry['tries'] ?? null ) && is_int( $entry['next'] ?? null )
			? array(
				'queued' => $queued,
				'since'  => $entry['since'],
				'tries'  => $entry['tries'],
				'next'   => $entry['next'],
			)
			: null;
	}
}
