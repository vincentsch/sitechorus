<?php
/**
 * Automatic updates: translations that keep up with their originals.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\KeyedSource;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\Source;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncHooks;
use Throwable;

/**
 * Opt-in per translating source (`sources.<id>.auto_update`): when a
 * person's change of a published original leaves a translation outdated
 * (`sitechorus_translation_outdated`), the pair is queued
 * (`AutoUpdateQueue`), and one Action Scheduler action per source and
 * edition (`sitechorus_auto_update`, arguments `[ source, edition ]`, group
 * `sitechorus`) starts one update run a few minutes later.
 *
 * A translation qualifies by its origin (`_sitechorus_origin` =
 * `machine:<source>`), which hand edits never change, when that source has
 * automatic updates on and the edition's update rule is not "Only mark as
 * outdated" (`qualifying_source()`, the same rule the editor's pre-publish
 * check says in words). Only posts: runs never update terms, and theme and
 * plugin texts do not change with an original.
 *
 * The run goes through `JobService::start()` like every run, with the
 * internal mode `RunRequest::AUTOMATIC_UPDATE` (updates only, no confirmed
 * estimate needed, refused when the provider reports missing credits), for the person who
 * turned automatic updates on (`Actor::automatic()`, channel `automatic`),
 * whose rights are checked per item. Originals another run of the same
 * source and edition is working on wait until it ended, which shows whether
 * anything is left to do, and what a run made since the change may have
 * been paid for is named instead of sent again (`JobItem::may_be_paid()`).
 * An item of any run that fails because the original changed meanwhile is
 * queued again, and one of an automatic run the source gave no answer for,
 * uncharged, is once (`requeue_failed()`).
 *
 * When the run cannot start for a reason that passes by itself
 * (`JobErrors::passes_by_itself()`), such as a source that is down, the
 * pairs stay queued and are tried again with growing pauses for up to a day
 * (`AutoUpdateQueue`), checked anew each time. When a person has to do
 * something first, or after that day, they leave the queue (the
 * translations stay outdated) and one "Needs attention" row says why and
 * names them until each is in order (`AutoUpdateProblems`): the source is
 * not ready, the credits are missing, the monthly cap is reached
 * (`auto_update_blocked`), or the person may no longer start runs, which
 * turns automatic updates of that source off (`auto_update_stopped`).
 *
 * Saving a post never contacts a provider: only the scheduled action does.
 *
 * @phpstan-import-type Attention from \SiteChorus\Content\SiteStatus
 * @phpstan-import-type Tried from AutoUpdateQueue
 */
final class AutoUpdates {

	public const HOOK = 'sitechorus_auto_update';

	/**
	 * Seconds to wait when another start of the source holds its cap lock.
	 */
	private const BUSY_RETRY = MINUTE_IN_SECONDS;

	/**
	 * Queue.
	 *
	 * @var AutoUpdateQueue
	 */
	private AutoUpdateQueue $queue;

	/**
	 * Problems for "Needs attention".
	 *
	 * @var AutoUpdateProblems
	 */
	private AutoUpdateProblems $problems;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Create the service.
	 *
	 * @param AutoUpdateQueue|null    $queue    Queue.
	 * @param AutoUpdateProblems|null $problems Problems.
	 * @param SettingsStore|null      $settings Settings.
	 */
	public function __construct( ?AutoUpdateQueue $queue = null, ?AutoUpdateProblems $problems = null, ?SettingsStore $settings = null ) {
		$this->queue    = $queue ?? new AutoUpdateQueue();
		$this->problems = $problems ?? new AutoUpdateProblems();
		$this->settings = $settings ?? new SettingsStore();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( SyncHooks::OUTDATED, array( self::class, 'translation_outdated' ), 10, 3 );
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 3 );
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 20, 0 );
	}

	/**
	 * Whether a source offers automatic updates: it translates in runs.
	 * By hand and the coding agent do not.
	 *
	 * @param Source $source Source.
	 * @return bool
	 */
	public static function offered( Source $source ): bool {
		return $source->capabilities()->runnable && ManualSource::ID !== $source->id();
	}

	/**
	 * The source that updates a translation automatically: the source in
	 * its origin (`machine:<source>`), when that source has automatic
	 * updates on and the edition's update rule is not "Only mark as
	 * outdated"; null otherwise.
	 *
	 * @param string       $origin  The translation's origin.
	 * @param Edition|null $edition The translation's edition.
	 * @param Settings     $settings Settings.
	 * @return string|null
	 */
	public static function updating_source( string $origin, ?Edition $edition, Settings $settings ): ?string {
		if ( null === $edition || Edition::UPDATE_FLAG_ONLY === $edition->update_rule || ! str_starts_with( $origin, GroupMeta::MACHINE_PREFIX ) ) {
			return null;
		}

		$source = substr( $origin, strlen( GroupMeta::MACHINE_PREFIX ) );

		return '' !== $source && null !== $settings->auto_update( $source ) ? $source : null;
	}

	/**
	 * The source that updates a translation post automatically, or null.
	 * Nothing updates an adapted version by itself, whatever made it.
	 *
	 * @param int                  $translation Translation post ID.
	 * @param string               $edition     Its edition.
	 * @param Settings|null        $settings    Settings.
	 * @param EditionRegistry|null $editions    Editions.
	 * @return string|null
	 */
	public static function qualifying_source( int $translation, string $edition, ?Settings $settings = null, ?EditionRegistry $editions = null ): ?string {
		if ( GroupMeta::is_adaptation( ObjectRef::post( $translation ) ) ) {
			return null;
		}

		$origin = get_post_meta( $translation, GroupMeta::ORIGIN, true );

		return self::updating_source( is_string( $origin ) ? $origin : '', ( $editions ?? new EditionRegistry() )->find( $edition ), $settings ?? ( new SettingsStore() )->get() );
	}

	/**
	 * `sitechorus_translation_outdated`: queue the pair when the
	 * translation qualifies. Makes no outside request.
	 *
	 * @param mixed $translation The translation's post ID.
	 * @param mixed $original    The original's post ID.
	 * @param mixed $edition     The edition.
	 */
	public static function translation_outdated( mixed $translation, mixed $original, mixed $edition ): void {
		if ( ! is_numeric( $translation ) || ! is_numeric( $original ) || ! is_string( $edition ) || '' === $edition ) {
			return;
		}

		$settings = ( new SettingsStore() )->get();

		// Most sites never turn automatic updates on: nothing more is read for them.
		if ( array() === $settings->auto_update_sources() ) {
			return;
		}

		$source = self::qualifying_source( (int) $translation, $edition, $settings );

		if ( null === $source ) {
			return;
		}

		( new self( null, null, null ) )->queue( $source, $edition, array( (int) $original ) );
	}

	/**
	 * Queue originals of a source and edition and move the pair's one
	 * action to when it is due. Those that wait for their next try already
	 * keep their time.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Original post IDs.
	 * @phpstan-param list<int> $posts
	 */
	public function queue( string $source, string $edition, array $posts ): void {
		$now    = time();
		$queued = $this->queue->add( $source, $edition, array_fill_keys( $posts, $now ) );

		if ( array() !== $queued ) {
			$this->queue->schedule( $source, $edition, AutoUpdateQueue::run_at( $queued, $now, $this->queue->delay( $source, $edition ) ) );
		}
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $source  Source ID.
	 * @param mixed $edition Edition.
	 * @param mixed $retry   `retry` for the originals that are tried again.
	 */
	public static function run_scheduled( mixed $source, mixed $edition, mixed $retry = '' ): void {
		if ( is_string( $source ) && '' !== $source && is_string( $edition ) && '' !== $edition ) {
			( new self() )->run( $source, $edition, 'retry' === $retry );
		}
	}

	/**
	 * Start the automatic update of a source and edition with what is newly
	 * queued, or with what is tried again now, or say on "Needs attention"
	 * why it cannot run.
	 *
	 * @param string $source_id Source ID.
	 * @param string $edition   Edition.
	 * @param bool   $retry     Whether to take the originals that are tried again.
	 * @return string|null The run's ID (the last one's when it needed two), null when none was started.
	 * @throws Throwable What broke a part off, once the other parts are through.
	 */
	public function run( string $source_id, string $edition, bool $retry = false ): ?string {
		$now    = time();
		$queued = $this->queue->attempt( $source_id, $edition, $retry, $now );
		$last   = AutoUpdateQueue::last_tries( $queued, $now );
		$busy   = ( new JobItemsTable() )->busy_posts( $source_id, $edition, $last );
		$run    = null;
		$broken = null;

		// The last try: they are named and leave the queue before anything else, so whatever breaks off neither loses nor keeps them. That the source could not translate is not said of those another run works on.
		$this->problems->blocked( $source_id, $edition, $busy, AutoUpdateProblems::CAUSE_EARLIER, '' );
		$this->problems->blocked( $source_id, $edition, array_values( array_diff( $last, $busy ) ), AutoUpdateProblems::CAUSE_GAVE_UP, '' );
		$this->queue->remove( $source_id, $edition, $last );

		foreach ( AutoUpdateQueue::parts( $queued ) as $part ) {
			try {
				$run = $this->start( $source_id, $edition, $part ) ?? $run;
			} catch ( Throwable $error ) {
				$broken ??= $error;
			}
		}

		$this->queue->schedule_next_try( $source_id, $edition );

		if ( null !== $broken ) {
			throw $broken;
		}

		return $run;
	}

	/**
	 * Start one run with queued originals.
	 *
	 * @param string $source_id Source ID.
	 * @param string $edition   Edition.
	 * @param array  $queued    The originals as they were queued.
	 * @phpstan-param array<int,int|Tried> $queued
	 * @return string|null The run's ID, null when none was started.
	 */
	private function start( string $source_id, string $edition, array $queued ): ?string {
		$settings = $this->settings->get();
		$auto     = $settings->auto_update( $source_id );
		$source   = ( new Registry() )->find( $source_id );
		$target   = ( new EditionRegistry() )->find( $edition );

		// Turned off, removed, or "Only mark as outdated" meanwhile: the translations stay outdated.
		if ( null === $auto || null === $source || ! self::offered( $source ) || null === $target || Edition::UPDATE_FLAG_ONLY === $target->update_rule ) {
			$this->drop( $source_id, $edition, array_keys( $queued ) );
			return null;
		}

		if ( ! self::may_start_runs( $auto['by'] ) ) {
			$this->stop( $source, $auto['by'] );
			return null;
		}

		$items = new JobItemsTable();
		$busy  = array_flip( $items->busy_posts( $source_id, $edition, array_keys( $queued ) ) );

		if ( array() !== $busy ) {
			// Another run works on them: only its end shows whether they are up to date. They stay queued and named until then.
			$this->queue->put_back( $source_id, $edition, array_intersect_key( $queued, $busy ), time() + AutoUpdateQueue::DELAY );
			$queued = array_diff_key( $queued, $busy );
		}

		$posts = $this->still_qualifying( $source_id, $edition, array_keys( $queued ), $settings );
		$this->drop( $source_id, $edition, array_values( array_diff( array_keys( $queued ), $posts ) ) );

		// What a run made since the change may have been paid for is never sent again by itself: it is named instead.
		$paid = $items->maybe_paid( ObjectRef::POST, $posts, $edition, array_map( static fn ( int|array $entry ): int => is_int( $entry ) ? $entry : $entry['queued'], $queued ) );
		$this->problems->blocked( $source_id, $edition, $paid, AutoUpdateProblems::CAUSE_EARLIER, '' );
		$this->queue->remove( $source_id, $edition, $paid );
		$posts = array_values( array_diff( $posts, $paid ) );

		if ( array() === $posts ) {
			return null;
		}

		if ( count( $posts ) > SelectionResolver::MAX_ITEMS ) {
			// More than one run takes: the rest waits for the next run, a minute later.
			$rest  = array_slice( $posts, SelectionResolver::MAX_ITEMS );
			$posts = array_slice( $posts, 0, SelectionResolver::MAX_ITEMS );
			$this->queue->put_back( $source_id, $edition, array_intersect_key( $queued, array_flip( $rest ) ), time() + self::BUSY_RETRY );
		}

		$request = new RunRequest(
			Selection::objects( array_map( array( ObjectRef::class, 'post' ), $posts ) ),
			array( $edition ),
			$source_id,
			null,
			null,
			Job::OPERATION_RUN,
			'',
			array(),
			null,
			RunRequest::AUTOMATIC_UPDATE
		);

		try {
			$started = ( new JobService() )->start( Actor::automatic( $auto['by'] ), $request, false );
		} catch ( ServiceError $error ) {
			return $this->not_started( $source, $edition, $posts, $queued, $auto['by'], $error );
		}

		$this->queue->remove( $source_id, $edition, $posts );
		$this->problems->settle( AutoUpdateProblems::UPDATES, $source_id, $edition, $posts );

		$job = $started['job'] ?? null;

		return is_array( $job ) && is_string( $job['id'] ?? null ) ? $job['id'] : null;
	}

	/**
	 * Take originals that need no automatic update any more out of the
	 * queue, and out of the row that names them after their last try.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param list<int> $posts
	 */
	private function drop( string $source, string $edition, array $posts ): void {
		$this->queue->remove( $source, $edition, $posts );
		$this->problems->forget( AutoUpdateProblems::UPDATES, $source, $edition, $posts );
	}

	/**
	 * The queued originals that still have work for this source: those
	 * whose translation still comes from it and is still outdated. An
	 * original whose translation was deleted stays: the run skips it, and
	 * never creates it. One that can have no translation there any more,
	 * such as a post that was moved to that language itself, leaves the
	 * queue without holding up the others.
	 *
	 * @param string   $source   Source ID.
	 * @param string   $edition  Edition.
	 * @param array    $posts    Original post IDs.
	 * @phpstan-param list<int> $posts
	 * @param Settings $settings Settings.
	 * @return list<int>
	 */
	private function still_qualifying( string $source, string $edition, array $posts, Settings $settings ): array {
		$editions = new EditionRegistry();
		$records  = new RecordsTable();
		$sync     = new Sync();
		$kept     = array();

		foreach ( $posts as $post_id ) {
			$post = get_post( $post_id );

			if ( null === $post || 'publish' !== $post->post_status ) {
				continue;
			}

			try {
				$member = $sync->member_for( $post_id, $edition );
				$record = null === $member ? null : $records->for_target( $member->ref->id );

				if ( null === $member || ( null !== $record && $record->has_baseline() && $record->needs_update && self::qualifying_source( $member->ref->id, $edition, $settings, $editions ) === $source ) ) {
					$kept[] = $post_id;
				}
			} catch ( ServiceError $error ) {
				// It cannot have a translation there.
				continue;
			}
		}

		return $kept;
	}

	/**
	 * The run could not start: say why, unless it passes by itself. Then
	 * the originals stay queued.
	 *
	 * @param Source       $source  Source.
	 * @param string       $edition Edition.
	 * @param array        $posts   Originals the run was for.
	 * @phpstan-param list<int> $posts
	 * @param array        $queued  The originals as they were queued.
	 * @phpstan-param array<int,int|Tried> $queued
	 * @param int          $by      The person it ran for.
	 * @param ServiceError $error   Why.
	 * @return null
	 */
	private function not_started( Source $source, string $edition, array $posts, array $queued, int $by, ServiceError $error ): mixed {
		if ( 'sitechorus_forbidden' === $error->error_code ) {
			$this->stop( $source, $by );
			return null;
		}

		if ( 'sitechorus_run_busy' === $error->error_code ) {
			// Another start of the source holds its cap lock: the same originals go again in a minute.
			$this->queue->put_back( $source->id(), $edition, array_intersect_key( $queued, array_flip( $posts ) ), time() + self::BUSY_RETRY );
			return null;
		}

		if ( JobErrors::passes_by_itself( $error ) ) {
			// Their next try is planned already; it comes later when the source asked for more time.
			$this->queue->postpone( $source->id(), $edition, $posts, time() + RunPause::wait( 1, (int) ( $error->details['retry_after'] ?? 0 ) ) );
			return null;
		}

		switch ( $error->error_code ) {
			case 'sitechorus_source_unavailable':
				$this->problems->blocked( $source->id(), $edition, $posts, AutoUpdateProblems::CAUSE_NOT_READY, self::not_ready_sentence( $source, $error ) );
				break;

			case 'sitechorus_insufficient_credits':
				$this->problems->blocked( $source->id(), $edition, $posts, AutoUpdateProblems::CAUSE_CREDITS, self::credits_sentence( $source, (int) ( $error->details['credits_missing'] ?? 0 ) ), array( 'purchase_url' => is_string( $error->details['purchase_url'] ?? null ) ? $error->details['purchase_url'] : null ) );
				break;

			case 'sitechorus_spending_cap_reached':
				$this->problems->blocked( $source->id(), $edition, $posts, AutoUpdateProblems::CAUSE_CAP, '', array( 'cap' => (int) ( $error->details['cap'] ?? 0 ) ) );
				break;

			default:
				$this->problems->blocked( $source->id(), $edition, $posts, AutoUpdateProblems::CAUSE_OTHER, $error->getMessage() );
		}//end switch

		$this->queue->remove( $source->id(), $edition, $posts );

		return null;
	}

	/**
	 * Whether a person may still start runs.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function may_start_runs( int $user_id ): bool {
		return false !== get_userdata( $user_id ) && user_can( $user_id, Capabilities::TRANSLATE );
	}

	/**
	 * Turn automatic updates of a source off because the person they ran
	 * for may no longer start runs, and say so in the activity log and on
	 * "Needs attention", which goes on naming what waited.
	 *
	 * @param Source $source Source.
	 * @param int    $by     The person.
	 */
	private function stop( Source $source, int $by ): void {
		$settings = $this->settings->get();
		$this->settings->save( $settings->with_auto_update( $source->id(), null ) );

		$this->problems->settle( AutoUpdateProblems::UPDATES, $source->id(), null );

		foreach ( $this->queue->all()[ $source->id() ] ?? array() as $edition => $queued ) {
			$this->problems->blocked( $source->id(), (string) $edition, array_keys( $queued ), AutoUpdateProblems::CAUSE_EARLIER, '' );
		}

		$this->forget( $source->id() );

		$user     = get_userdata( $by );
		$sentence = self::stopped_sentence( $source->label(), false === $user ? '' : $user->display_name );

		( new ActivityLog() )->record(
			Actor::system(),
			'auto_updates_stopped',
			$sentence,
			null,
			'',
			'',
			array(
				'source' => $source->id(),
				'user'   => $by,
			)
		);

		$this->problems->stopped( $source->id(), $sentence );
	}

	/**
	 * "Automatic updates with UnSpar stopped because Lena Hartmann can no
	 * longer start translation runs."
	 *
	 * @param string $label Source name.
	 * @param string $name  The person's name, empty when they no longer exist.
	 * @return string
	 */
	public static function stopped_sentence( string $label, string $name ): string {
		return '' === $name
			/* translators: %s: Source name, such as "UnSpar". */
			? sprintf( __( 'Automatic updates with %s stopped because the person who turned them on no longer exists.', 'sitechorus' ), $label )
			/* translators: 1: Source name, such as "UnSpar", 2: Person's name. */
			: sprintf( __( 'Automatic updates with %1$s stopped because %2$s can no longer start translation runs.', 'sitechorus' ), $label, $name );
	}

	/**
	 * The stop sentence once the personal data of the person who turned
	 * automatic updates on is erased: "Automatic updates with UnSpar stopped
	 * because the person who turned them on can no longer start translation
	 * runs."
	 *
	 * @param string $label Source name.
	 * @return string
	 */
	public static function erased_stopped_sentence( string $label ): string {
		/* translators: %s: Source name, such as "UnSpar". */
		return sprintf( __( 'Automatic updates with %s stopped because the person who turned them on can no longer start translation runs.', 'sitechorus' ), $label );
	}

	/**
	 * Why the source is not ready: for a source that takes a key, its
	 * state in a sentence ("DeepL no longer accepts the saved key."), else
	 * the source's next step.
	 *
	 * @param Source       $source Source.
	 * @param ServiceError $error  The refusal.
	 * @return string
	 */
	public static function not_ready_sentence( Source $source, ServiceError $error ): string {
		if ( $source instanceof KeyedSource ) {
			$sentence = $source->problem_sentence();

			if ( '' !== $sentence ) {
				return $sentence;
			}
		}

		$next = is_array( $error->details['next_step'] ?? null ) && is_string( $error->details['next_step']['text'] ?? null ) ? $error->details['next_step']['text'] : '';

		/* translators: %s: Source name. */
		return trim( sprintf( __( '%s is not ready.', 'sitechorus' ), $source->label() ) . ' ' . $next );
	}

	/**
	 * "Birkenhof needs 2 more UnSpar credits.": the team's name on its own,
	 * never next to the word "team", as UnSpar names personal teams "Lena's
	 * Team".
	 *
	 * @param Source $source  Source.
	 * @param int    $missing Credits missing.
	 * @return string
	 */
	public static function credits_sentence( Source $source, int $missing ): string {
		$team = $source instanceof UnSparSource ? ( $source->details()['team'] ?? null ) : null;

		return is_string( $team ) && '' !== $team
			/* translators: 1: UnSpar team name, 2: Number of credits. */
			? sprintf( _n( '%1$s needs %2$s more UnSpar credit.', '%1$s needs %2$s more UnSpar credits.', $missing, 'sitechorus' ), $team, number_format_i18n( $missing ) )
			/* translators: %s: Number of credits. */
			: sprintf( _n( '%s more credit is needed.', '%s more credits are needed.', $missing, 'sitechorus' ), number_format_i18n( $missing ) );
	}

	/**
	 * Whether an automatic run that ended tries a failed post again by
	 * itself: the source gave no answer for it and charged nothing, no one
	 * stopped the run, and the run was not that second try already, which
	 * the latest earlier item of the post and language says.
	 *
	 * @param Job     $job  The run.
	 * @param JobItem $item Its item.
	 * @param string  $kind Which kind of automatic run: `update` or `new`.
	 * @return bool
	 */
	public static function tries_once_more( Job $job, JobItem $item, string $kind ): bool {
		return $kind === $job->automatic()
			&& ! $job->cancel_requested
			&& ObjectRef::POST === $item->object_kind
			&& $item->failed_unanswered()
			&& true !== ( new JobItemsTable() )->latest_ended( ObjectRef::POST, $item->source_post, $item->edition, $job->id )?->failed_unanswered();
	}

	/**
	 * When an item failed because its original changed while the run
	 * worked on it, queue the pair again: the next automatic update
	 * brings it up to date. So does an automatic update once with an item
	 * the source gave no answer for (`tries_once_more()`).
	 *
	 * @param Job   $job   The run that ended.
	 * @param array $items Its items.
	 * @phpstan-param list<JobItem> $items
	 */
	public function requeue_failed( Job $job, array $items ): void {
		$settings = $this->settings->get();

		if ( null === $settings->auto_update( $job->source ) ) {
			return;
		}

		$editions = new EditionRegistry();
		$pairs    = array();

		foreach ( $items as $item ) {
			if ( JobItem::FAILED !== $item->status || $item->is_term() || $item->is_string() || $item->target_post < 1 ) {
				continue;
			}

			if ( 'sitechorus_source_changed' !== ( $item->error['code'] ?? null ) && ! self::tries_once_more( $job, $item, RunRequest::AUTOMATIC_UPDATE ) ) {
				continue;
			}

			if ( self::qualifying_source( $item->target_post, $item->edition, $settings, $editions ) === $job->source ) {
				$pairs[ $item->edition ][] = $item->source_post;
			}
		}

		foreach ( $pairs as $edition => $posts ) {
			// Queued anew, also one that waited for this run to end: what the run sent does not keep it from being updated.
			$this->queue->remove( $job->source, (string) $edition, $posts );
			$this->queue( $job->source, (string) $edition, $posts );
		}
	}

	/**
	 * Automatic updates of a source were turned on or off: what the
	 * attention rows said about it no longer holds. Turning them off drops
	 * its rows, queue and actions; turning them on keeps naming the posts
	 * that need an update still.
	 *
	 * @param string $source Source ID.
	 * @param bool   $on     Whether they are on now.
	 */
	public function source_switched( string $source, bool $on ): void {
		// Only the rows of automatic updates: the automatic translations of the source keep theirs.
		if ( $on ) {
			$this->problems->settle( AutoUpdateProblems::UPDATES, $source, null );
			return;
		}

		$this->problems->clear( AutoUpdateProblems::UPDATES, $source );
		$this->forget( $source );
	}

	/**
	 * Drop a source's queue and its waiting actions.
	 *
	 * @param string $source Source ID.
	 */
	private function forget( string $source ): void {
		foreach ( $this->queue->forget_source( $source ) as $edition ) {
			$this->queue->unschedule( $source, $edition );
		}
	}

	/**
	 * Hourly upkeep: queued originals without a waiting action get one, and
	 * the problems of both automatic features forget the posts that are in
	 * order.
	 */
	public static function upkeep(): void {
		( new AutoUpdateQueue() )->upkeep();
		( new AutoUpdateProblems() )->prune();
	}

	/**
	 * The "Needs attention" rows of automatic updates and of automatic
	 * translations, which share their store, in the order of
	 * `AutoUpdateProblems::rows()`, for people who may start runs. They
	 * name only posts the reader may read.
	 *
	 * @param Actor $actor Who reads.
	 * @return list<Attention>
	 */
	public function attention( Actor $actor ): array {
		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			return array();
		}

		return $this->problems->rows( $actor );
	}

	/**
	 * A source's name for sentences, as the admin names it.
	 *
	 * @param string $source Source ID.
	 * @return string
	 */
	public static function source_name( string $source ): string {
		$name = Labels::source( $source );

		return '' === $name ? ( ( new Registry() )->find( $source )?->label() ?? $source ) : $name;
	}

	/**
	 * UnSpar's purchase page when an estimate named none.
	 *
	 * @return string
	 */
	public static function purchase_page(): string {
		return ( new UnSparService() )->address()->url( '/credits/purchase' );
	}
}
