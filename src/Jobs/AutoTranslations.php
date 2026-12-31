<?php
/**
 * Automatic translation of new pages and posts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationState;
use SiteChorus\Content\TrashedVersions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\Source;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TermParts;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Opt-in per language (`auto_translate_new` on the edition, off by
 * default): a few minutes after a page or post of the main language is
 * published, it is translated into each language that has the setting on,
 * with the source chosen there, together with its categories, tags and
 * other terms that have no version in that language yet.
 *
 * A page or post is new when its status becomes `publish` from any other
 * status (`wp_after_insert_post`, once its terms and meta are saved): in the
 * editor, through the REST API, with WP-CLI, by an import, through the
 * Polylang functions, and a scheduled post when it goes live. Scheduling a
 * post does not count, nor does a save of a published post (changes of
 * published originals are the work of automatic updates). It must be a
 * page or post of a translated post type that counts as content, in the
 * main language, and an original or unlinked (`languages_for()`).
 * SiteChorus's own copies need no rule of their own: a copy into another
 * language is in that language when it is saved, and a copy into the main
 * language is linked as a translation before the run is due.
 *
 * Publishing only queues the post (`queue_store()`, the option
 * `sitechorus_auto_translations`) and moves the one Action Scheduler action
 * of the source and edition (`sitechorus_auto_translate_new`, arguments
 * `[ source, edition ]`, group `sitechorus`) to five minutes after the
 * latest new post (filter `sitechorus_auto_translate_new_delay`), never later
 * than 30 minutes after the oldest one. Only the action contacts the source.
 *
 * When the action runs (`run()`), everything is checked again, because it
 * can change in the minutes between (`still_new()`), and one run starts
 * through `JobService::start()` with the mode `RunRequest::AUTOMATIC_NEW`
 * (it only creates translations, needs no confirmed estimate, is estimated
 * and reserved against the monthly cap, and does not start when the
 * provider reports missing credits), for the person who turned the setting
 * on (`Actor::automatic()`), whose rights are checked for every item. New
 * translations are published, capped by the original's status as every
 * translation is.
 *
 * A market language skips pages it shows as market pages, and waits a
 * minute at a time with posts that a language it shows them from is about
 * to translate (`coming_as_market_pages()`): the version made there then
 * becomes its market page.
 *
 * When the run cannot start for a reason that passes by itself
 * (`JobErrors::passes_by_itself()`), such as a source that is down, the
 * posts stay queued and are tried again with growing pauses for up to a day
 * (`AutoUpdateQueue`), checked anew each time. When a person has to do
 * something first, or after that day, the posts leave the queue (they stay
 * missing), nothing tries again by itself, and one "Needs attention" row
 * says why and names them until each has a version (`AutoUpdateProblems`,
 * shared with automatic updates and kept apart from theirs): the source is
 * not ready, the credits are missing, the monthly cap is reached
 * (`auto_translate_blocked`), or the person may no longer start runs, which
 * turns the setting of that language off (`auto_translate_stopped`).
 *
 * A post another run translates into the language waits until that run
 * ended. A post its run got no answer for is tried once more by itself when
 * nothing was charged for it (`requeue_failed()`). Whatever may have been
 * paid for before is never sent again by itself, the terms and images that
 * come along included (`JobItem::may_be_paid()`).
 *
 * @phpstan-import-type AutoTranslateNew from Edition
 * @phpstan-import-type Tried from AutoUpdateQueue
 */
final class AutoTranslations {

	public const HOOK = 'sitechorus_auto_translate_new';

	/**
	 * The queue's option.
	 */
	public const OPTION = 'sitechorus_auto_translations';

	/**
	 * The filter that changes the delay.
	 */
	public const DELAY_FILTER = 'sitechorus_auto_translate_new_delay';

	/**
	 * Seconds to wait when another start of the source holds its cap lock,
	 * and before the next run when more was queued than one run takes.
	 */
	private const AGAIN_AFTER = MINUTE_IN_SECONDS;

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
	 * Editions document storage, written directly when the setting stops by itself.
	 *
	 * @var EditionsStore
	 */
	private EditionsStore $store;

	/**
	 * Create the service.
	 *
	 * @param AutoUpdateQueue|null    $queue    Queue.
	 * @param AutoUpdateProblems|null $problems Problems.
	 * @param EditionsStore|null      $store    Editions document storage.
	 */
	public function __construct( ?AutoUpdateQueue $queue = null, ?AutoUpdateProblems $problems = null, ?EditionsStore $store = null ) {
		$this->queue    = $queue ?? self::queue_store();
		$this->problems = $problems ?? new AutoUpdateProblems();
		$this->store    = $store ?? new EditionsStore();
	}

	/**
	 * The queue of new pages and posts: the option
	 * `sitechorus_auto_translations` under the lock `auto_translate`, with
	 * its own delay filter and hook.
	 *
	 * @return AutoUpdateQueue
	 */
	public static function queue_store(): AutoUpdateQueue {
		return new AutoUpdateQueue( self::OPTION, new NamedLock( 'auto_translate', 5 ), self::DELAY_FILTER, self::HOOK );
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_after_insert_post', array( self::class, 'post_saved' ), 20, 4 );
		add_action( self::HOOK, array( self::class, 'run_scheduled' ), 10, 3 );
		add_action( ScheduledEvents::RUN_UPKEEP, array( self::class, 'upkeep' ), 20, 0 );
	}

	/**
	 * `wp_after_insert_post`: queue a page or post that became published
	 * for each language that translates new pages and posts automatically.
	 * Reads nothing more when no language does, and makes no outside
	 * request.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post        The post as saved.
	 * @param mixed $update      Whether an existing post was updated.
	 * @param mixed $post_before The post before the save, null for a new one.
	 */
	public static function post_saved( mixed $post_id, mixed $post, mixed $update = false, mixed $post_before = null ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$registry = new EditionRegistry();
		$targets  = self::languages_for(
			$post,
			$post_before instanceof WP_Post ? $post_before : null,
			$registry->document(),
			static fn ( string $type ): bool => ( new TranslatableTypes() )->is_post_type( $type ),
			static function ( int $id ) use ( $registry ): ?Member {
				$item = ( new ContentObjects() )->find( ObjectRef::post( $id ) );

				return null === $item ? null : ( new Members( null, null, $registry ) )->of( $item );
			}
		);

		if ( array() === $targets ) {
			return;
		}

		$service = new self();

		foreach ( $targets as $edition => $source ) {
			$service->queue( $source, (string) $edition, array( $post->ID ) );
		}
	}

	/**
	 * The languages a save queues a post for, with their sources: none
	 * unless its status became `publish` from another status (a new post,
	 * or a draft, pending, private or scheduled one that went live), and
	 * none when no language besides the main one has the setting on, which
	 * is decided from the editions document alone, before anything else is
	 * read. Then the post must not be a revision or an autosave, must be of
	 * a translated post type that counts as content (not a template,
	 * template part, synced pattern or navigation menu), in the main
	 * language, and an original or unlinked, not a translation.
	 *
	 * @param WP_Post          $post       The post as saved.
	 * @param WP_Post|null     $before     The post before the save, null for a new one.
	 * @param EditionsDocument $document   Editions.
	 * @param callable         $translated Whether a post type is translated: `fn( string ): bool`.
	 * @phpstan-param callable(string):bool $translated
	 * @param callable         $member     The post as a member (its edition and role), null when it is gone: `fn( int ): ?Member`.
	 * @phpstan-param callable(int):?Member $member
	 * @return array<string,string> Source IDs by edition ID.
	 */
	public static function languages_for( WP_Post $post, ?WP_Post $before, EditionsDocument $document, callable $translated, callable $member ): array {
		if ( 'publish' !== $post->post_status || ( null !== $before && 'publish' === $before->post_status ) ) {
			return array();
		}

		$targets = self::targets( $document );

		// Most sites never turn it on: nothing more is read for them.
		if ( array() === $targets ) {
			return array();
		}

		// Revisions and autosaves are posts of the type `revision`.
		$type = (string) $post->post_type;

		if ( 'revision' === $type || ! TranslatableTypes::counts_as_content( $type ) || ! $translated( $type ) ) {
			return array();
		}

		$saved = $member( (int) $post->ID );

		if ( null === $saved || $saved->edition !== $document->main_edition || ( null !== $saved->group && ! $saved->is_original() ) ) {
			return array();
		}

		return $targets;
	}

	/**
	 * The languages besides the main one that translate new pages and posts
	 * automatically, with their sources.
	 *
	 * @param EditionsDocument $document Editions.
	 * @return array<string,string> Source IDs by edition ID.
	 */
	public static function targets( EditionsDocument $document ): array {
		$targets = array();

		foreach ( $document->all() as $edition ) {
			if ( null !== $edition->auto_translate_new && ! $document->is_main( $edition->id ) ) {
				$targets[ $edition->id ] = $edition->auto_translate_new['source'];
			}
		}

		return $targets;
	}

	/**
	 * Queue posts for a source and edition and move the pair's one action
	 * to when it is due. Those that wait for their next try already keep
	 * their time.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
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
	 * @param mixed $retry   `retry` for the posts that are tried again.
	 */
	public static function run_scheduled( mixed $source, mixed $edition, mixed $retry = '' ): void {
		if ( is_string( $source ) && '' !== $source && is_string( $edition ) && '' !== $edition ) {
			( new self() )->run( $source, $edition, 'retry' === $retry );
		}
	}

	/**
	 * The posts among some that a waiting or running item of any run
	 * translates into an edition.
	 *
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param list<int> $posts
	 * @return list<int>
	 */
	private static function busy( string $edition, array $posts ): array {
		$busy = ( new JobItemsTable() )->in_progress_for( ObjectRef::POST, $posts );

		return array_values( array_filter( $posts, static fn ( int $id ): bool => isset( $busy[ ObjectRef::POST . ':' . $id . '|' . $edition ] ) ) );
	}

	/**
	 * Start the automatic translation of a source and edition with what is
	 * newly queued, or with what is tried again now, or say on "Needs
	 * attention" why it cannot run.
	 *
	 * @param string $source_id Source ID.
	 * @param string $edition   Edition.
	 * @param bool   $retry     Whether to take the posts that are tried again.
	 * @return string|null The run's ID (the last one's when it needed two), null when none was started.
	 * @throws Throwable What broke a part off, once the other parts are through.
	 */
	public function run( string $source_id, string $edition, bool $retry = false ): ?string {
		$now    = time();
		$queued = $this->queue->attempt( $source_id, $edition, $retry, $now );
		$last   = AutoUpdateQueue::last_tries( $queued, $now );
		$busy   = self::busy( $edition, $last );
		$run    = null;
		$broken = null;

		// The last try: they are named and leave the queue before anything else, so whatever breaks off neither loses nor keeps them. That the source could not translate is not said of those another run works on.
		$this->problems->translation_blocked( $source_id, $edition, $busy, AutoUpdateProblems::CAUSE_EARLIER, '' );
		$this->problems->translation_blocked( $source_id, $edition, array_values( array_diff( $last, $busy ) ), AutoUpdateProblems::CAUSE_GAVE_UP, '' );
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
	 * Start one run with queued posts.
	 *
	 * @param string $source_id Source ID.
	 * @param string $edition   Edition.
	 * @param array  $queued    The posts as they were queued, the oldest first, so a run that cannot take them all leaves the newest for the next one.
	 * @phpstan-param array<int,int|Tried> $queued
	 * @return string|null The run's ID, null when none was started.
	 */
	private function start( string $source_id, string $edition, array $queued ): ?string {
		$document = ( new EditionRegistry( $this->store ) )->document();
		$target   = $document->find( $edition );
		$auto     = $target?->auto_translate_new;
		$source   = ( new Registry() )->find( $source_id );

		// Turned off, another source chosen, or the source or the language gone meanwhile: the posts leave the queue.
		if ( null === $target || null === $auto || $source_id !== $auto['source'] || $document->is_main( $edition ) || null === $source || ! AutoUpdates::offered( $source ) ) {
			$this->drop( $source_id, $edition, array_keys( $queued ) );
			return null;
		}

		if ( ! AutoUpdates::may_start_runs( $auto['by'] ) ) {
			$this->stop( $target, $source_id, $auto['by'] );
			return null;
		}

		$busy = array_intersect_key( $queued, array_flip( self::busy( $edition, array_keys( $queued ) ) ) );

		if ( array() !== $busy ) {
			// Another run works on them: only its end shows whether they are translated. They stay queued and named until then.
			$this->queue->put_back( $source_id, $edition, $busy, time() + AutoUpdateQueue::DELAY );
			$queued = array_diff_key( $queued, $busy );
		}

		$posts   = $this->still_new( $edition, array_keys( $queued ) );
		$waiting = $this->coming_as_market_pages( $document, $target, $posts );

		$this->drop( $source_id, $edition, array_values( array_diff( array_keys( $queued ), $posts ) ) );

		if ( array() !== $waiting ) {
			// The language it shows market pages from is about to translate them: they wait a minute, or until a minute after its next try.
			$this->queue->put_back( $source_id, $edition, array_intersect_key( $queued, $waiting ), max( time(), min( $waiting ) ) + self::AGAIN_AFTER );
			$posts = array_values( array_diff( $posts, array_keys( $waiting ) ) );
		}

		// What may have been paid for already, such as in a run someone started before it was published, is never sent again by itself: it is named instead.
		$paid = ( new JobItemsTable() )->maybe_paid( ObjectRef::POST, $posts, $edition );
		$this->problems->translation_blocked( $source_id, $edition, $paid, AutoUpdateProblems::CAUSE_EARLIER, '' );
		$this->queue->remove( $source_id, $edition, $paid );
		$posts = array_values( array_diff( $posts, $paid ) );

		if ( array() === $posts ) {
			return null;
		}

		[ $objects, $taken, $rest ] = self::within_limit( $posts, $this->new_terms( $edition, $posts ) );

		if ( array() !== $rest ) {
			// More than one run takes: the rest waits for the next run, a minute later.
			$this->queue->put_back( $source_id, $edition, array_intersect_key( $queued, array_flip( $rest ) ), time() + self::AGAIN_AFTER );
		}

		$request = new RunRequest(
			Selection::objects( $objects ),
			array( $edition ),
			$source_id,
			'publish',
			null,
			Job::OPERATION_RUN,
			'',
			array(),
			null,
			RunRequest::AUTOMATIC_NEW
		);

		try {
			$started = ( new JobService() )->start( Actor::automatic( $auto['by'] ), $request, false );
		} catch ( ServiceError $error ) {
			return $this->not_started( $source, $target, $taken, $queued, $auto['by'], $error );
		}

		$this->queue->remove( $source_id, $edition, $taken );
		$this->problems->settle( AutoUpdateProblems::TRANSLATIONS, null, $edition, $taken );

		$job = $started['job'] ?? null;

		return is_array( $job ) && is_string( $job['id'] ?? null ) ? $job['id'] : null;
	}

	/**
	 * Take posts that need no automatic translation any more out of the
	 * queue, and out of the row that names them after their last try.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param list<int> $posts
	 */
	private function drop( string $source, string $edition, array $posts ): void {
		$this->queue->remove( $source, $edition, $posts );
		$this->problems->forget( AutoUpdateProblems::TRANSLATIONS, $source, $edition, $posts );
	}

	/**
	 * The queued posts that are still new pages and posts for the edition:
	 * they still exist and are published, are still of a translated post
	 * type that counts as content, still in the main language and an
	 * original or unlinked, have no version in the edition (a person or
	 * another run made none meanwhile), are not left untranslated on
	 * purpose there (a run that names a post translates it even when it is
	 * marked) nor shown there as a market page. The others leave the queue
	 * quietly: each reason means that someone decided otherwise.
	 *
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs, oldest first.
	 * @phpstan-param list<int> $posts
	 * @return list<int>
	 */
	private function still_new( string $edition, array $posts ): array {
		$registry = new EditionRegistry( $this->store );
		$main     = $registry->main()->id;
		$types    = new TranslatableTypes();
		$settings = ( new SettingsStore() )->get();
		$members  = new Members( null, null, $registry );
		$objects  = new ContentObjects();
		$sync     = new Sync();
		$kept     = array();
		$market   = $registry->document()->find( $edition );
		$market   = null !== $market && MarketPages::uses_market_pages( $market, $registry->document() ) ? $market : null;
		$pages    = new MarketPages();

		foreach ( $posts as $post_id ) {
			$post = get_post( $post_id );
			$item = $objects->find( ObjectRef::post( $post_id ) );

			if ( ! $post instanceof WP_Post || null === $item || 'publish' !== $post->post_status ) {
				continue;
			}

			if ( ! TranslatableTypes::counts_as_content( $post->post_type ) || ! $types->is_post_type( $post->post_type ) ) {
				continue;
			}

			$member = $members->of( $item );

			if ( $main !== $member->edition || ( null !== $member->group && ! $member->is_original() ) ) {
				continue;
			}

			if ( null !== LeftUntranslated::by( ObjectRef::post( $post_id ), $post->post_type, $edition, $settings ) ) {
				continue;
			}

			// A market language that shows it as a market page needs no version of its own.
			if ( null !== $market && TranslationState::STATUS_MARKET_PAGE === $pages->standing( $post, $market, $registry->document() ) ) {
				continue;
			}

			try {
				$version = $sync->member_for_creation( $post_id, $edition );

				// A version in the trash does not count: the new translation takes its place.
				if ( null !== $version && ! TrashedVersions::in_trash( $version ) ) {
					continue;
				}
			} catch ( ServiceError $error ) {
				// It cannot have a version there.
				continue;
			}

			$kept[] = $post_id;
		}//end foreach

		return $kept;
	}

	/**
	 * The posts among some that a market language waits with: a language
	 * it shows market pages from is about to translate them, as they are
	 * queued there for automatic translation (with any source) or waiting
	 * or running in a run into it. Once that version is published, the
	 * market language shows it as a market page and needs none of its own;
	 * when none comes, its next run translates the post itself. Reads
	 * nothing for other languages. A post that language tries again later
	 * comes with the time of its next try.
	 *
	 * @param EditionsDocument $document Editions.
	 * @param Edition          $market   The language of the run.
	 * @param array            $posts    Posts still new for it.
	 * @phpstan-param list<int> $posts
	 * @return array<int,int> When the other language tries it next by post ID, 0 for soon.
	 */
	private function coming_as_market_pages( EditionsDocument $document, Edition $market, array $posts ): array {
		if ( array() === $posts || ! MarketPages::uses_market_pages( $market, $document ) ) {
			return array();
		}

		$languages = MarketPages::stand_ins( $market, $document, true );

		if ( array() === $languages ) {
			return array();
		}

		$busy    = ( new JobItemsTable() )->in_progress_for( ObjectRef::POST, $posts );
		$queue   = $this->queue->all();
		$waiting = array();

		foreach ( $posts as $post_id ) {
			foreach ( $languages as $language ) {
				$queued = array_filter( array_map( static fn ( array $pairs ): int|array|null => $pairs[ $language ][ $post_id ] ?? null, $queue ) );

				if ( array() !== $queued || isset( $busy[ ObjectRef::POST . ':' . $post_id . '|' . $language ] ) ) {
					$next                = reset( $queued );
					$waiting[ $post_id ] = is_array( $next ) ? $next['next'] : 0;
					break;
				}
			}
		}

		return $waiting;
	}

	/**
	 * The new terms of each post: its categories, tags and other terms of
	 * translated taxonomies that have no version in the edition yet, are
	 * not left untranslated there, and are not being made into it already
	 * by a waiting or running item of another run (an earlier automatic
	 * translation of a post with the same new tag, or a person's run), nor
	 * may have been paid for in one that failed, so no term is sent twice.
	 * The run makes them before the posts, so the new translations carry
	 * them from the start. A term left out keeps waiting for its version
	 * (`WaitingTerms`), which the other run or a retry of it makes.
	 *
	 * @param string $edition Edition.
	 * @param array  $posts   Post IDs.
	 * @phpstan-param list<int> $posts
	 * @return array<int,list<int>> Term IDs by post ID.
	 */
	private function new_terms( string $edition, array $posts ): array {
		$registry = new EditionRegistry( $this->store );
		$types    = new TranslatableTypes();
		$settings = ( new SettingsStore() )->get();
		$parts    = new TermParts( $registry );
		$checked  = array();
		$found    = array();

		foreach ( $posts as $post_id ) {
			$taxonomies        = array_values( array_filter( get_object_taxonomies( (string) get_post_type( $post_id ) ), array( $types, 'is_taxonomy' ) ) );
			$terms             = array() === $taxonomies ? array() : wp_get_object_terms( $post_id, $taxonomies );
			$found[ $post_id ] = array();

			if ( $terms instanceof WP_Error ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( ! $term instanceof WP_Term ) {
					continue;
				}

				if ( ! isset( $checked[ $term->term_id ] ) ) {
					$checked[ $term->term_id ] = self::needs_version( $parts, $term, $edition, $settings );
				}

				if ( $checked[ $term->term_id ] ) {
					$found[ $post_id ][] = $term->term_id;
				}
			}
		}//end foreach

		$needed = array_keys( array_filter( $checked ) );
		$items  = new JobItemsTable();
		$busy   = $items->in_progress_for( ObjectRef::TERM, $needed );
		$paid   = $items->maybe_paid( ObjectRef::TERM, $needed, $edition );

		foreach ( $found as $post_id => $ids ) {
			$found[ $post_id ] = array_values( array_filter( array_diff( $ids, $paid ), static fn ( int $id ): bool => ! isset( $busy[ ObjectRef::TERM . ':' . $id . '|' . $edition ] ) ) );
		}

		return $found;
	}

	/**
	 * Whether a term of a new post needs a version in the edition: it has
	 * none and is not left untranslated there, by itself or its kind. That
	 * a market language leaves terms out by itself says nothing about the
	 * terms of a post it gets a version of.
	 *
	 * @param TermParts $parts    Term parts.
	 * @param WP_Term   $term     Term.
	 * @param string    $edition  Edition.
	 * @param Settings  $settings Settings.
	 * @return bool
	 */
	private static function needs_version( TermParts $parts, WP_Term $term, string $edition, Settings $settings ): bool {
		if ( null !== LeftUntranslated::by_item_or_type( ObjectRef::term( $term->term_id ), $term->taxonomy, $edition, $settings ) ) {
			return false;
		}

		try {
			return null === $parts->member_for( $term->term_id, $edition );
		} catch ( ServiceError $error ) {
			// In that language itself, or not a term that can have a version there.
			return false;
		}
	}

	/**
	 * The objects of one run, at most `SelectionResolver::MAX_ITEMS` posts
	 * and terms together: the posts in their order (the oldest first) with
	 * their new terms, until the next post and its terms would pass the
	 * limit. The first post always goes, with as many of its terms as fit.
	 *
	 * @param array $posts Post IDs, oldest first.
	 * @phpstan-param list<int> $posts
	 * @param array $terms New term IDs by post ID.
	 * @phpstan-param array<int,list<int>> $terms
	 * @return array{0:list<ObjectRef>,1:list<int>,2:list<int>} The objects, the posts they take and the posts left for the next run.
	 */
	public static function within_limit( array $posts, array $terms ): array {
		$taken    = array();
		$included = array();
		$rest     = array();

		foreach ( $posts as $post_id ) {
			$added = array_values( array_diff( $terms[ $post_id ] ?? array(), $included ) );

			if ( array() !== $rest || ( array() !== $taken && count( $taken ) + count( $included ) + 1 + count( $added ) > SelectionResolver::MAX_ITEMS ) ) {
				$rest[] = $post_id;
				continue;
			}

			$taken[]  = $post_id;
			$included = array_merge( $included, array_slice( $added, 0, max( 0, SelectionResolver::MAX_ITEMS - count( $taken ) - count( $included ) ) ) );
		}

		return array(
			array_merge( array_map( array( ObjectRef::class, 'post' ), $taken ), array_map( array( ObjectRef::class, 'term' ), $included ) ),
			$taken,
			$rest,
		);
	}

	/**
	 * The run could not start: say why, unless it passes by itself. Then
	 * the posts stay queued.
	 *
	 * @param Source       $source  Source.
	 * @param Edition      $edition Edition.
	 * @param array        $posts   Posts the run was for.
	 * @phpstan-param list<int> $posts
	 * @param array        $queued  The posts as they were queued.
	 * @phpstan-param array<int,int|Tried> $queued
	 * @param int          $by      The person it ran for.
	 * @param ServiceError $error   Why.
	 * @return null
	 */
	private function not_started( Source $source, Edition $edition, array $posts, array $queued, int $by, ServiceError $error ): mixed {
		if ( 'sitechorus_forbidden' === $error->error_code ) {
			$this->stop( $edition, $source->id(), $by );
			return null;
		}

		if ( 'sitechorus_run_busy' === $error->error_code ) {
			// Another start of the source holds its cap lock: the same posts go again in a minute.
			$this->queue->put_back( $source->id(), $edition->id, array_intersect_key( $queued, array_flip( $posts ) ), time() + self::AGAIN_AFTER );
			return null;
		}

		if ( JobErrors::passes_by_itself( $error ) ) {
			// Their next try is planned already; it comes later when the source asked for more time.
			$this->queue->postpone( $source->id(), $edition->id, $posts, time() + RunPause::wait( 1, (int) ( $error->details['retry_after'] ?? 0 ) ) );
			return null;
		}

		switch ( $error->error_code ) {
			case 'sitechorus_source_unavailable':
				$this->problems->translation_blocked( $source->id(), $edition->id, $posts, AutoUpdateProblems::CAUSE_NOT_READY, AutoUpdates::not_ready_sentence( $source, $error ) );
				break;

			case 'sitechorus_insufficient_credits':
				$this->problems->translation_blocked( $source->id(), $edition->id, $posts, AutoUpdateProblems::CAUSE_CREDITS, AutoUpdates::credits_sentence( $source, (int) ( $error->details['credits_missing'] ?? 0 ) ), array( 'purchase_url' => is_string( $error->details['purchase_url'] ?? null ) ? $error->details['purchase_url'] : null ) );
				break;

			case 'sitechorus_spending_cap_reached':
				$this->problems->translation_blocked( $source->id(), $edition->id, $posts, AutoUpdateProblems::CAUSE_CAP, '', array( 'cap' => (int) ( $error->details['cap'] ?? 0 ) ) );
				break;

			default:
				$this->problems->translation_blocked( $source->id(), $edition->id, $posts, AutoUpdateProblems::CAUSE_OTHER, $error->getMessage() );
		}//end switch

		$this->queue->remove( $source->id(), $edition->id, $posts );

		return null;
	}

	/**
	 * Turn the setting of a language off because the person it ran for may
	 * no longer start runs, and say so once: the edition is saved without
	 * it directly, so the activity log has only this entry and none that
	 * looks like a person's change of the language. "Needs attention" goes
	 * on naming what waited.
	 *
	 * @param Edition $edition The language.
	 * @param string  $source  Its source.
	 * @param int     $by      The person.
	 */
	private function stop( Edition $edition, string $source, int $by ): void {
		$document = ( new EditionRegistry( $this->store ) )->document();
		$current  = $document->find( $edition->id );

		if ( null !== $current && null !== $current->auto_translate_new ) {
			$this->store->save( $document->with( $current->with( array( 'auto_translate_new' => null ) ) ) );
		}

		$this->problems->settle( AutoUpdateProblems::TRANSLATIONS, null, $edition->id );
		$this->problems->translation_blocked( $source, $edition->id, array_keys( $this->queue->all()[ $source ][ $edition->id ] ?? array() ), AutoUpdateProblems::CAUSE_EARLIER, '' );
		$this->forget( $source, $edition->id );

		$user     = get_userdata( $by );
		$sentence = self::stopped_sentence( $edition->name, false === $user ? '' : $user->display_name );

		( new ActivityLog() )->record(
			Actor::system(),
			'auto_translate_stopped',
			$sentence,
			null,
			$edition->id,
			'',
			array(
				'source' => $source,
				'user'   => $by,
			)
		);

		$this->problems->translation_stopped( $edition->id, $source, $sentence );
	}

	/**
	 * "Automatic translation into English stopped because Lena Hartmann
	 * can no longer start translation runs."
	 *
	 * @param string $language Language name.
	 * @param string $name     The person's name, empty when they no longer exist.
	 * @return string
	 */
	public static function stopped_sentence( string $language, string $name ): string {
		return '' === $name
			/* translators: %s: Language name, such as "English". */
			? sprintf( __( 'Automatic translation into %s stopped because the person who turned it on no longer exists.', 'sitechorus' ), $language )
			/* translators: 1: Language name, such as "English", 2: Person's name. */
			: sprintf( __( 'Automatic translation into %1$s stopped because %2$s can no longer start translation runs.', 'sitechorus' ), $language, $name );
	}

	/**
	 * The stop sentence once the personal data of the person who turned the
	 * automatic translation on is erased: "Automatic translation into
	 * English stopped because the person who turned it on can no longer
	 * start translation runs."
	 *
	 * @param string $language Language name.
	 * @return string
	 */
	public static function erased_stopped_sentence( string $language ): string {
		/* translators: %s: Language name, such as "English". */
		return sprintf( __( 'Automatic translation into %s stopped because the person who turned it on can no longer start translation runs.', 'sitechorus' ), $language );
	}

	/**
	 * A language's setting was turned on, off or to another source: what
	 * "Needs attention" said about its automatic translation no longer
	 * holds. Turning it off drops its rows and what waited; another source
	 * takes over what waited, and the rows go on naming the posts without a
	 * version.
	 *
	 * @param string      $edition Edition.
	 * @param string|null $from    The source before, null when it was off.
	 * @param string|null $to      The source after, null when it is off.
	 */
	public function setting_changed( string $edition, ?string $from, ?string $to ): void {
		$waiting = null !== $from && $from !== $to ? $this->forget( $from, $edition ) : array();

		if ( null === $to ) {
			$this->problems->clear( AutoUpdateProblems::TRANSLATIONS, null, $edition );
			return;
		}

		$this->problems->settle( AutoUpdateProblems::TRANSLATIONS, null, $edition );

		if ( array() !== $waiting ) {
			$this->queue( $to, $edition, $waiting );
		}
	}

	/**
	 * A run ended with failed items: queue the posts of an automatic
	 * translation the source gave no answer for once more
	 * (`AutoUpdates::tries_once_more()`), while the language still
	 * translates new posts with that source.
	 *
	 * @param Job   $job   The run that ended.
	 * @param array $items Its items.
	 * @phpstan-param list<JobItem> $items
	 */
	public function requeue_failed( Job $job, array $items ): void {
		$targets = self::targets( ( new EditionRegistry( $this->store ) )->document() );
		$again   = array();

		foreach ( $items as $item ) {
			if ( ( $targets[ $item->edition ] ?? null ) === $job->source && AutoUpdates::tries_once_more( $job, $item, RunRequest::AUTOMATIC_NEW ) ) {
				$again[ $item->edition ][] = $item->source_post;
			}
		}

		foreach ( $again as $edition => $posts ) {
			$this->queue( $job->source, (string) $edition, $posts );
		}
	}

	/**
	 * Drop the queue of a source and edition and its waiting actions.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @return list<int> The posts it had queued.
	 */
	private function forget( string $source, string $edition ): array {
		$posts = array_keys( $this->queue->take( $source, $edition ) );
		$this->queue->unschedule( $source, $edition );

		return $posts;
	}

	/**
	 * Hourly upkeep: queued posts without a waiting action get one.
	 */
	public static function upkeep(): void {
		self::queue_store()->upkeep();
	}
}
