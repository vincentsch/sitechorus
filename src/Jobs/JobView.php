<?php
/**
 * Runs as data for the API and WP-CLI.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Security\Policy;
use SiteChorus\Sources\ManualSource;
use SiteChorus\Sources\Registry;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Strings\Catalogue;

/**
 * Describes runs and their items. A post the reader may not read shows no
 * title, no ID, no link and no message about it, wherever a run names it:
 * its items, the items its estimate leaves out, and its selection. Such an
 * item still counts, with its language and status. Items of runs from
 * before terms could be translated read as posts.
 *
 * A run is titled by what it translates: a run of one page, post or term
 * by its title in quotes ("\"Herb spiral\" into French with WordPress AI"),
 * other runs by counts that name pages, categories and tags where the
 * estimate tells them apart ("9 posts and 13 categories into German by
 * hand"). People never read the word "term".
 */
final class JobView {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Sources.
	 *
	 * @var Registry
	 */
	private Registry $sources;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Job items, for the title of a run of one object.
	 *
	 * @var JobItemsTable
	 */
	private JobItemsTable $items;

	/**
	 * Create the view.
	 *
	 * @param EditionRegistry|null $editions Editions.
	 * @param Registry|null        $sources  Sources.
	 * @param Policy|null          $policy   Permission policy.
	 * @param JobItemsTable|null   $items    Job items.
	 */
	public function __construct( ?EditionRegistry $editions = null, ?Registry $sources = null, ?Policy $policy = null, ?JobItemsTable $items = null ) {
		$this->editions = $editions ?? new EditionRegistry();
		$this->sources  = $sources ?? new Registry();
		$this->policy   = $policy ?? new Policy();
		$this->items    = $items ?? new JobItemsTable();
	}

	/**
	 * A run.
	 *
	 * @param Job                $job    Run.
	 * @param array<string,int>  $counts Items per status.
	 * @param list<JobItem>|null $items  Items to list, null to leave them out.
	 * @param Actor|null         $actor  Who reads, for the titles of the run and its items; null shows them.
	 * @return array<string,mixed>
	 */
	public function job( Job $job, array $counts, ?array $items = null, ?Actor $actor = null ): array {
		$estimated = Job::ESTIMATED === $job->status;
		$total     = $estimated ? self::planned_items( $job ) : array_sum( $counts );
		$done      = $estimated ? 0 : $total - ( $counts[ JobItem::WAITING ] ?? 0 ) - ( $counts[ JobItem::RUNNING ] ?? 0 );
		$failed    = (int) ( $counts[ JobItem::FAILED ] ?? 0 );

		$title    = $this->title( $job, $total, $actor, $items );
		$progress = array(
			'done'   => $done,
			'total'  => $total,
			'failed' => $failed,
		);
		$worked   = self::work_progress(
			array(
				'progress' => $progress,
				'counts'   => $counts,
				'estimate' => $job->estimate,
			)
		);

		$data = array(
			'id'               => $job->id,
			'kind'             => $job->kind,
			// Both operations that translate again show as `again`, told apart by `include_edited`.
			'operation'        => $job->is_again() ? Job::OPERATION_AGAIN : $job->operation,
			'include_edited'   => Job::OPERATION_AGAIN_ALL === $job->operation,
			'key'              => '' === $job->part_key ? null : $job->part_key,
			'status'           => $job->status,
			'title'            => $title,
			'source'           => $job->source,
			'editions'         => $job->editions,
			'creation_status'  => $job->creation_status,
			'selection'        => (object) $this->selection( $job->selection, $actor ),
			'progress'         => $progress,
			'summary'          => $estimated ? __( 'Not started: this is an estimate. Confirm it to start the run.', 'sitechorus' ) : self::summary( $worked['done'] - $worked['failed'], $worked['total'], $worked['failed'] ),
			'paused'           => $this->pause( $job ),
			'counts'           => (object) array_filter( $counts ),
			'estimate'         => $this->estimate( $job, $actor, $title ),
			'unit'             => $job->unit,
			'paid'             => $job->paid,
			'reserved'         => $job->reserved,
			'spent'            => $job->spent,
			'released'         => $job->is_finished() ? max( 0, $job->reserved - $job->spent ) : 0,
			'cost'             => $job->cost,
			'cancel_requested' => $job->cancel_requested,
			'by'               => array(
				'user'       => $job->user_id > 0 ? $job->user_id : null,
				'channel'    => $job->channel,
				'client'     => '' === $job->client ? null : $job->client,
				'connection' => '' === $job->connection ? null : $job->connection,
				'automatic'  => $job->automatic(),
			),
			'error_code'       => '' === $job->error_code ? null : $job->error_code,
			'created_at'       => self::time( $job->created_at ),
			'started_at'       => self::time( $job->started_at ),
			'finished_at'      => self::time( $job->finished_at ),
			'expires_at'       => $estimated ? self::time( $job->expires_at ) : null,
			'confirm'          => $estimated ? self::confirmation( $job ) : null,
		);

		$data['cost_sentence'] = null === $items ? null : self::cost_sentence( $job, $items );

		if ( null !== $items ) {
			$posts = array_filter( $items, static fn ( JobItem $item ): bool => ! $item->is_term() && ! $item->is_string() );
			_prime_post_caches( array_values( array_unique( array_filter( array_merge( array_column( $posts, 'source_post' ), array_column( $posts, 'target_post' ) ) ) ) ), false, false );

			$data['items'] = array_map( fn ( JobItem $item ): array => $this->item( $item, $actor ), $items );
		}

		return $data;
	}

	/**
	 * A run's selection as the reader sees it: without the posts and images
	 * it names that they may not read. How to confirm an estimate
	 * (`confirm`) repeats the whole request, and only to the person who
	 * made it.
	 *
	 * @param array<string,mixed> $selection Stored selection.
	 * @param Actor|null          $reader    Who reads; null shows everything.
	 * @return array<string,mixed>
	 */
	private function selection( array $selection, ?Actor $reader ): array {
		$ids     = is_array( $selection[ Selection::IDS ] ?? null ) ? $selection[ Selection::IDS ] : array();
		$media   = is_array( $selection[ Selection::MEDIA ][ Selection::IDS ] ?? null ) ? $selection[ Selection::MEDIA ][ Selection::IDS ] : array();
		$objects = is_array( $selection[ Selection::OBJECTS ] ?? null ) ? $selection[ Selection::OBJECTS ] : array();
		$check   = null === $reader ? array() : self::unpublished( array_map( 'intval', array_values( array_merge( $ids, $media, array_column( $objects, 'id' ) ) ) ) );

		if ( array() === $check ) {
			return $selection;
		}

		$shown = fn ( string $kind, int $id ): bool => ! in_array( $id, $check, true ) || ! $this->is_hidden( new ObjectRef( $kind, $id ), $reader );

		if ( array() !== $ids ) {
			$selection[ Selection::IDS ] = array_values( array_filter( $ids, static fn ( int $id ): bool => $shown( ObjectRef::POST, $id ) ) );
		}

		if ( array() !== $media ) {
			$selection[ Selection::MEDIA ] = array( Selection::IDS => array_values( array_filter( $media, static fn ( int $id ): bool => $shown( JobItem::KIND_MEDIA, $id ) ) ) );
		}

		if ( array() !== $objects ) {
			$selection[ Selection::OBJECTS ] = array_values( array_filter( $objects, static fn ( array $named ): bool => $shown( (string) $named['kind'], (int) $named['id'] ) ) );
		}

		return $selection;
	}

	/**
	 * The posts among some that are not published. Only these can be hidden
	 * from a reader, so a list of runs loads no other post it names.
	 *
	 * @param int[] $ids Posts and images.
	 * @phpstan-param list<int> $ids
	 * @return list<int>
	 */
	private static function unpublished( array $ids ): array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		$list = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IDs of a selection against their status in one query; the list holds one placeholder per ID.
		return array_map( 'intval', array_values( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status <> 'publish' AND ID IN ({$list})", $wpdb->posts, ...$ids ) ) ) );
	}

	/**
	 * The pause of a run whose source is down, with its sentence for
	 * people: "Paused: UnSpar cannot translate right now. SiteChorus tries
	 * again at 14:20 and goes on by itself when UnSpar works again. Nothing
	 * waiting was charged." Null while a run is not paused, also once
	 * someone stopped it or it ended.
	 *
	 * @param Job $job Run.
	 * @return array{since:string|null,next_try_at:string|null,reason:string,source:string,sentence:string}|null
	 */
	private function pause( Job $job ): ?array {
		$pause = $job->paused;

		if ( null === $pause || $job->cancel_requested || $job->is_finished() ) {
			return null;
		}

		$label = $this->sources->find( $pause->source )?->label() ?? $pause->source;
		$next  = self::time( $pause->next_try_at );

		if ( $pause->seconds_left( time() ) <= 0 ) {
			$sentence = sprintf(
				/* translators: %1$s: Source name, such as "UnSpar". */
				__( 'Paused: %1$s cannot translate right now. SiteChorus is trying again now and goes on by itself when %1$s works again. Nothing waiting was charged.', 'sitechorus' ),
				$label
			);
		} elseif ( wp_date( 'Y-m-d', (int) strtotime( (string) $next ) ) !== wp_date( 'Y-m-d' ) ) {
			// A wait is never longer than a day, so a try that is not today is tomorrow's.
			$sentence = sprintf(
				/* translators: 1: Source name, such as "UnSpar", 2: Time of day, such as "09:00". */
				__( 'Paused: %1$s cannot translate right now. SiteChorus tries again tomorrow at %2$s and goes on by itself when %1$s works again. Nothing waiting was charged.', 'sitechorus' ),
				$label,
				Labels::time_of_day( $next )
			);
		} else {
			$sentence = sprintf(
				/* translators: 1: Source name, such as "UnSpar", 2: Time of day, such as "14:20". */
				__( 'Paused: %1$s cannot translate right now. SiteChorus tries again at %2$s and goes on by itself when %1$s works again. Nothing waiting was charged.', 'sitechorus' ),
				$label,
				Labels::time_of_day( $next )
			);
		}//end if

		return array(
			'since'       => self::time( $pause->since ),
			'next_try_at' => $next,
			'reason'      => $pause->reason,
			'source'      => $pause->source,
			'sentence'    => $sentence,
		);
	}

	/**
	 * What a finished run's work came to, in the words of its Activity
	 * line: "4,310 words, 3 credits.", "310 words, 0 credits (free start)."
	 * or "4,310 words. UnSpar did not charge this run."; null while it runs,
	 * for By hand, and when nothing was done. A run with failed items that
	 * was charged credits says what for (`charged_for()`).
	 *
	 * @param Job       $job   Run.
	 * @param JobItem[] $items Its items.
	 * @phpstan-param list<JobItem> $items
	 * @return string|null
	 */
	private static function cost_sentence( Job $job, array $items ): ?string {
		if ( ! $job->is_finished() || Job::ESTIMATED === $job->status || ManualSource::ID === $job->source ) {
			return null;
		}

		$done   = array_values( array_filter( $items, static fn ( JobItem $item ): bool => $item->was_translated() ) );
		$failed = array_values( array_filter( $items, static fn ( JobItem $item ): bool => JobItem::FAILED === $item->status ) );

		if ( array() === $done ) {
			return null;
		}

		if ( array() !== $failed && $job->paid && 'credits' === $job->unit && $job->spent > 0 ) {
			return self::charged_for( $job, $done, $failed );
		}

		return RunActivity::cost( $job, RunActivity::words_of( $items ), $job->spent ) . '.';
	}

	/**
	 * What a run with failed items was charged, as the source reported it.
	 * The source reports one charge for the whole run, so the sentence
	 * gives it to the items that worked only when the source charged
	 * nothing for any failed item (`charged_nothing()`), and then says so:
	 * "1 credit charged for the post that worked. The failed post was not
	 * charged." Otherwise it claims no more than the charge: "3 credits
	 * charged for this run."
	 *
	 * @param Job       $job    Run, paid in credits.
	 * @param JobItem[] $done   Items that worked.
	 * @phpstan-param list<JobItem> $done
	 * @param JobItem[] $failed Items that failed.
	 * @phpstan-param list<JobItem> $failed
	 * @return string
	 */
	private static function charged_for( Job $job, array $done, array $failed ): string {
		$cost = Labels::amount( $job->spent, $job->unit );

		foreach ( $failed as $item ) {
			if ( ! self::charged_nothing( $item ) ) {
				/* translators: %s: Cost, such as "3 credits". */
				return sprintf( __( '%s charged for this run.', 'sitechorus' ), $cost );
			}
		}

		$done   = self::named_items( $done );
		$failed = self::named_items( $failed );
		$worked = 1 === count( $done ) ? match ( self::items_word( $done ) ) {
			/* translators: %s: Cost, such as "1 credit". */
			'page'  => sprintf( __( '%s charged for the page that worked.', 'sitechorus' ), $cost ),
			/* translators: %s: Cost, such as "1 credit". */
			'post'  => sprintf( __( '%s charged for the post that worked.', 'sitechorus' ), $cost ),
			/* translators: %s: Cost, such as "1 credit". */
			default => sprintf( __( '%s charged for the item that worked.', 'sitechorus' ), $cost ),
		} : match ( self::items_word( $done ) ) {
			/* translators: 1: Cost, such as "3 credits", 2: Number of pages. */
			'page'  => sprintf( _n( '%1$s charged for the %2$s page that worked.', '%1$s charged for the %2$s pages that worked.', count( $done ), 'sitechorus' ), $cost, number_format_i18n( count( $done ) ) ),
			/* translators: 1: Cost, such as "3 credits", 2: Number of posts. */
			'post'  => sprintf( _n( '%1$s charged for the %2$s post that worked.', '%1$s charged for the %2$s posts that worked.', count( $done ), 'sitechorus' ), $cost, number_format_i18n( count( $done ) ) ),
			/* translators: 1: Cost, such as "3 credits", 2: Number of items. */
			default => sprintf( _n( '%1$s charged for the %2$s item that worked.', '%1$s charged for the %2$s items that worked.', count( $done ), 'sitechorus' ), $cost, number_format_i18n( count( $done ) ) ),
		};
		$spared = 1 === count( $failed ) ? match ( self::items_word( $failed ) ) {
			'page'  => __( 'The failed page was not charged.', 'sitechorus' ),
			'post'  => __( 'The failed post was not charged.', 'sitechorus' ),
			default => __( 'The failed item was not charged.', 'sitechorus' ),
		} : match ( self::items_word( $failed ) ) {
			/* translators: %s: Number of pages. */
			'page'  => sprintf( _n( 'The %s failed page was not charged.', 'The %s failed pages were not charged.', count( $failed ), 'sitechorus' ), number_format_i18n( count( $failed ) ) ),
			/* translators: %s: Number of posts. */
			'post'  => sprintf( _n( 'The %s failed post was not charged.', 'The %s failed posts were not charged.', count( $failed ), 'sitechorus' ), number_format_i18n( count( $failed ) ) ),
			/* translators: %s: Number of items. */
			default => sprintf( _n( 'The %s failed item was not charged.', 'The %s failed items were not charged.', count( $failed ), 'sitechorus' ), number_format_i18n( count( $failed ) ) ),
		};

		return $worked . ' ' . $spared;
	}

	/**
	 * Whether the source charged nothing for a failed item: none of its
	 * parts was written (a part that worked was charged), and its failure
	 * says so. A failure the source reported records whether it was
	 * charged (`details.charged`: `no`, `unclear` or `yes`); other failures
	 * go by their code (`JobItem::NOT_CHARGED`).
	 *
	 * @param JobItem $item Failed item.
	 * @return bool
	 */
	private static function charged_nothing( JobItem $item ): bool {
		if ( $item->parts_updated + $item->parts_kept > 0 ) {
			return false;
		}

		$details = is_array( $item->error['details'] ?? null ) ? $item->error['details'] : array();

		return is_string( $details['charged'] ?? null )
			? SourceFailure::CHARGED_NO === $details['charged']
			: in_array( (string) ( $item->error['code'] ?? '' ), JobItem::NOT_CHARGED, true );
	}

	/**
	 * The items a sentence counts: the images that came along with the
	 * pages and posts are left out, as the count of a selection leaves
	 * them out, unless the items are images only.
	 *
	 * @param JobItem[] $items Items.
	 * @phpstan-param list<JobItem> $items
	 * @return list<JobItem>
	 */
	private static function named_items( array $items ): array {
		$named = array_values( array_filter( $items, static fn ( JobItem $item ): bool => JobItem::KIND_MEDIA !== $item->object_kind ) );

		return array() === $named ? $items : $named;
	}

	/**
	 * The word for a run's items in a sentence: `page` when every one is a
	 * page, `post` when every one is a post of another type, else `item`.
	 *
	 * @param JobItem[] $items Items.
	 * @phpstan-param list<JobItem> $items
	 * @return string
	 */
	private static function items_word( array $items ): string {
		$words = array();

		foreach ( $items as $item ) {
			$words[] = ObjectRef::POST === $item->object_kind ? ( 'page' === get_post_type( $item->source_post ) ? 'page' : 'post' ) : 'item';
		}

		$words = array_values( array_unique( $words ) );

		return 1 === count( $words ) ? $words[0] : 'item';
	}

	/**
	 * The items a stored estimate would run: its planned pairs.
	 *
	 * @param Job $job Estimate.
	 * @return int
	 */
	private static function planned_items( Job $job ): int {
		$items = $job->estimate['items'] ?? array();

		return is_array( $items ) && is_int( $items['total'] ?? null ) ? $items['total'] : 0;
	}

	/**
	 * How to start the run a stored estimate describes: the request to send
	 * again with `confirm_estimate`, as the estimate was made for it. A run
	 * goes to `POST /jobs`; a new translation of one decided part goes to
	 * the decisions route it came from.
	 *
	 * @param Job $job Estimate.
	 * @return array{confirm_estimate:string,method:string,path:string,body:array<string,mixed>}
	 */
	public static function confirmation( Job $job ): array {
		$options = $job->estimate['remote']['options'] ?? array();
		$options = is_array( $options ) ? array_map( 'strval', $options ) : array();

		if ( Job::OPERATION_TAKE === $job->operation ) {
			$named = $job->selection[ Selection::IDS ] ?? array();
			$post  = is_array( $named ) && is_int( reset( $named ) ) ? (int) reset( $named ) : 0;

			return array(
				'confirm_estimate' => $job->id,
				'method'           => 'POST',
				'path'             => '/content/post/' . $post . '/conflicts',
				'body'             => array(
					'edition'          => (string) ( $job->editions[0] ?? '' ),
					'key'              => $job->part_key,
					'resolution'       => 'take',
					'source'           => $job->source,
					'confirm_estimate' => $job->id,
				),
			);
		}

		$body = array( 'selection' => self::selection_body( $job->selection ) );

		// A retry of failed items keeps their languages and takes none.
		if ( ! array_key_exists( Selection::FAILED_OF, $job->selection ) ) {
			$body['editions'] = $job->editions;
		}

		$body += array(
			'source' => $job->source,
			'status' => $job->creation_status,
		);

		if ( array() !== $options ) {
			$body['source_options'] = (object) $options;
		}

		// A run that translates again is started with the same flags; a retry takes them from the run it retries.
		if ( $job->is_again() && ! array_key_exists( Selection::FAILED_OF, $job->selection ) ) {
			$body['again']          = true;
			$body['include_edited'] = Job::OPERATION_AGAIN_ALL === $job->operation;
		}

		$body['confirm_estimate'] = $job->id;

		return array(
			'confirm_estimate' => $job->id,
			'method'           => 'POST',
			'path'             => '/jobs',
			'body'             => $body,
		);
	}

	/**
	 * A stored selection as a request sends it: its filters stay objects,
	 * also when they are empty.
	 *
	 * @param array<string,mixed> $selection Stored selection.
	 * @return object
	 */
	private static function selection_body( array $selection ): object {
		if ( array_key_exists( Selection::FILTER, $selection ) ) {
			$selection[ Selection::FILTER ] = (object) (array) $selection[ Selection::FILTER ];
		}

		if ( is_array( $selection[ Selection::STRINGS ] ?? null ) && array_key_exists( Selection::FILTER, $selection[ Selection::STRINGS ] ) ) {
			$selection[ Selection::STRINGS ][ Selection::FILTER ] = (object) (array) $selection[ Selection::STRINGS ][ Selection::FILTER ];
		}

		return (object) $selection;
	}

	/**
	 * How far a run got with the items it works on, for the sentences and
	 * bars people read (`runProgress()` in logic.js): its `progress`
	 * without the items it left as they are from the start, such as pages
	 * that are up to date, so the numbers are those the Translate dialog
	 * named before the run started. Items a person stopped before they
	 * started are not done. A run without work keeps its numbers.
	 *
	 * @param array<string,mixed> $run The run as data, with its `progress`, `counts` and `estimate`.
	 * @return array{done:int,total:int,failed:int} `done` with the failed items, as `progress` has it.
	 */
	public static function work_progress( array $run ): array {
		$progress = (array) ( $run['progress'] ?? array() );
		$counts   = (array) ( $run['counts'] ?? array() );
		$estimate = (array) ( $run['estimate'] ?? array() );
		$planned  = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();
		$work     = self::count_of( $planned, JobItem::ACTION_CREATE ) + self::count_of( $planned, JobItem::ACTION_UPDATE );
		$left     = $work < 1 ? 0 : self::count_of( $planned, JobItem::SKIPPED ) + self::count_of( $planned, JobItem::LEFT_OUTDATED ) + self::count_of( $planned, JobItem::KEPT_FOR_DECISION );
		$total    = max( 0, self::count_of( $progress, 'total' ) - $left );
		$failed   = min( $total, self::count_of( $progress, 'failed' ) );

		return array(
			'done'   => max( $failed, min( $total, self::count_of( $progress, 'done' ) - $left - self::count_of( $counts, JobItem::CANCELLED ) ) ),
			'total'  => $total,
			'failed' => $failed,
		);
	}

	/**
	 * How far a run got, in one sentence: "2 of 2 done." or, when items
	 * failed, "1 of 2 done, 1 failed." A run that finished with failed items
	 * is `done`, so this sentence is where the failure shows.
	 *
	 * @param int $done   Items finished without failing.
	 * @param int $total  Items.
	 * @param int $failed Items that failed.
	 * @return string
	 */
	public static function summary( int $done, int $total, int $failed ): string {
		if ( $failed > 0 ) {
			/* translators: 1: Items done, 2: Items, 3: Items that failed. */
			return sprintf( __( '%1$s of %2$s done, %3$s failed.', 'sitechorus' ), number_format_i18n( $done ), number_format_i18n( $total ), number_format_i18n( $failed ) );
		}

		/* translators: 1: Items done, 2: Items. */
		return sprintf( __( '%1$s of %2$s done.', 'sitechorus' ), number_format_i18n( $done ), number_format_i18n( $total ) );
	}

	/**
	 * The stored estimate of a run, with its ID. Estimates stored before
	 * terms could be translated count no terms. Its `title` names a post or
	 * term only when the reader may read it, as the run's title does.
	 *
	 * @param Job         $job    Run or estimate.
	 * @param Actor|null  $reader Who reads; null only for text written at run time, which names the object without checking.
	 * @param string|null $title  The run's title when it is already made for this reader.
	 * @return array<string,mixed>
	 */
	public function estimate( Job $job, ?Actor $reader, ?string $title = null ): array {
		$estimate = $job->estimate;

		if ( ! array_key_exists( 'terms', $estimate ) && array_key_exists( 'posts', $estimate ) ) {
			$position = (int) array_search( 'posts', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'terms' => 0 ) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before runs took theme and plugin texts count none.
		if ( ! array_key_exists( 'strings', $estimate ) && array_key_exists( 'terms', $estimate ) ) {
			$position = (int) array_search( 'terms', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'strings' => 0 ) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before filters left unpublished originals out left none out.
		// Estimates stored before images were part of runs counted none.
		if ( ! array_key_exists( 'media', $estimate ) && array_key_exists( 'strings', $estimate ) ) {
			$position = (int) array_search( 'strings', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'media' => 0 ) + array_slice( $estimate, $position, null, true );
		}

		if ( ! array_key_exists( 'media_items', $estimate ) && array_key_exists( 'media', $estimate ) ) {
			$position = (int) array_search( 'media', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'media_items' => 0 ) + array_slice( $estimate, $position, null, true );
		}

		if ( ! array_key_exists( 'unpublished_left_out', $estimate ) && array_key_exists( 'skipped_unsupported', $estimate ) ) {
			$position = (int) array_search( 'skipped_unsupported', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'unpublished_left_out' => 0 ) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before there were adapted versions left none to a person.
		if ( ! array_key_exists( 'adapted_left_out', $estimate ) && array_key_exists( 'unpublished_left_out', $estimate ) ) {
			$position = (int) array_search( 'unpublished_left_out', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'adapted_left_out' => 0 ) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before runs counted the translations made from another translation name none.
		if ( ! array_key_exists( 'indirect_left_out', $estimate ) && array_key_exists( 'adapted_left_out', $estimate ) ) {
			$position = (int) array_search( 'adapted_left_out', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'indirect_left_out' => null ) + array_slice( $estimate, $position, null, true );
		}

		$estimate['indirect_left_out'] = $this->indirect( $estimate['indirect_left_out'] ?? null, $reader );

		// Estimates stored before runs counted the items with work read their work items, in one language.
		if ( ! array_key_exists( 'work_objects', $estimate ) && array_key_exists( 'items', $estimate ) ) {
			$items    = (array) $estimate['items'];
			$position = (int) array_search( 'items', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array(
				'work_objects'  => (int) ( $items[ JobItem::ACTION_CREATE ] ?? 0 ) + (int) ( $items[ JobItem::ACTION_UPDATE ] ?? 0 ),
				'work_editions' => array() === $job->editions ? 1 : count( $job->editions ),
			) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before runs told pages, categories and tags apart have no breakdown.
		foreach ( array( 'post_types', 'taxonomies' ) as $breakdown ) {
			$estimate[ $breakdown ] = (object) self::tally( $estimate[ $breakdown ] ?? null );
		}

		// Estimates stored before they listed what they leave out list nothing.
		if ( ! array_key_exists( 'left_out', $estimate ) ) {
			$after    = array_key_exists( 'indirect_left_out', $estimate ) ? 'indirect_left_out' : 'skipped_unsupported';
			$position = array_key_exists( $after, $estimate ) ? (int) array_search( $after, array_keys( $estimate ), true ) + 1 : count( $estimate );
			$estimate = array_slice( $estimate, 0, $position, true ) + array(
				'left_out'      => array(),
				'left_out_more' => 0,
			) + array_slice( $estimate, $position, null, true );
		}

		$estimate['left_out']      = array_map( fn ( mixed $entry ): array => $this->left_out_entry( is_array( $entry ) ? $entry : array(), $reader ), is_array( $estimate['left_out'] ) ? array_values( $estimate['left_out'] ) : array() );
		$estimate['left_out_more'] = (int) ( $estimate['left_out_more'] ?? 0 );

		// Estimates stored before runs could translate again count no parts edited by hand and no versions.
		if ( ! array_key_exists( 'edited_by_hand', $estimate ) && array_key_exists( 'kept', $estimate ) ) {
			$position = (int) array_search( 'kept', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array(
				'edited_by_hand' => 0,
				'existing'       => 0,
			) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before they named what the coverage counts leave out say nothing about it.
		if ( ! array_key_exists( 'outside_coverage', $estimate ) ) {
			$position = (int) array_search( 'left_out_more', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'outside_coverage' => null ) + array_slice( $estimate, $position, null, true );
		}

		// Estimates stored before they named reused texts name none.
		if ( ! array_key_exists( 'reused', $estimate ) ) {
			$position = (int) array_search( 'outside_coverage', array_keys( $estimate ), true ) + 1;
			$estimate = array_slice( $estimate, 0, $position, true ) + array( 'reused' => null ) + array_slice( $estimate, $position, null, true );
		}

		return array(
			'id'             => $job->id,
			'title'          => $title ?? $this->title( $job, (int) ( $estimate['items']['total'] ?? 0 ), $reader ),
			// What the run would do, so a tool that asked to translate again can tell an older site's normal run.
			'operation'      => $job->is_again() ? Job::OPERATION_AGAIN : $job->operation,
			'include_edited' => Job::OPERATION_AGAIN_ALL === $job->operation,
		) + self::public_estimate( $estimate ) + array(
			'note'       => self::nothing_to_do( $estimate ),
			'expires_at' => self::time( $job->expires_at ),
		);
	}

	/**
	 * What a start answers when nothing matches its selection.
	 *
	 * @return string
	 */
	public static function nothing_matches(): string {
		return __( 'Nothing matches the selection, so no run was started.', 'sitechorus' );
	}

	/**
	 * Why an estimate's run would translate nothing, in the words a start
	 * with nothing to do answers (`JobService::nothing_to_do()`): that
	 * nothing matches the selection, or, for an estimate of one item that
	 * it leaves out, that item's reason, as a run of that one post or term
	 * says it ("Already up to date."), or, when every item was made from
	 * another translation, that sentence. Null when the run has work, or
	 * leaves out several items for other reasons, which `left_out` names
	 * one by one.
	 *
	 * @param array<string,mixed> $estimate Estimate, with `left_out` as the reader sees it.
	 * @return string|null
	 */
	private static function nothing_to_do( array $estimate ): ?string {
		$items = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();
		$total = (int) ( $items['total'] ?? 0 );

		if ( 0 === $total ) {
			return self::nothing_matches();
		}

		if ( $total > 1 && IndirectTranslations::only( $estimate ) ) {
			return $estimate['indirect_left_out']['sentence'];
		}

		$left_out = is_array( $estimate['left_out'] ?? null ) ? $estimate['left_out'] : array();

		if ( 1 !== $total || 1 !== count( $left_out ) || ! is_array( $left_out[0] ) ) {
			return null;
		}

		$reason = $left_out[0]['note'] ?? ( is_array( $left_out[0]['error'] ?? null ) ? $left_out[0]['error']['message'] : null );

		return is_string( $reason ) && '' !== $reason ? $reason : null;
	}

	/**
	 * The translations an estimate leaves out because they were made from
	 * another translation, with the titles and IDs the reader may see, what
	 * to do in a sentence and the link to do it. The counts hold for every
	 * reader, as those of the other items do.
	 *
	 * @param mixed      $stored What the estimate stores (`IndirectTranslations::stored()`).
	 * @param Actor|null $reader Who reads; null names the objects without checking.
	 * @return array<string,mixed>|null
	 */
	private function indirect( mixed $stored, ?Actor $reader ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$items     = array();
		$originals = array();

		foreach ( ( new IndexTable() )->originals( array_column( $stored['items'], 'translation' ) ) as $translation => $original ) {
			if ( ! $this->is_hidden( ObjectRef::post( $original ), $reader ) ) {
				$originals[ $translation ] = $original;
			}
		}

		foreach ( $stored['items'] as $item ) {
			$ref     = new ObjectRef( $item['object']['kind'], $item['object']['id'] );
			$items[] = array(
				'object'         => $this->named( $ref, $reader ),
				'title'          => $this->title_of( $ref, $reader ),
				'edition'        => $item['edition'],
				'translation'    => null === $this->title_of( ObjectRef::post( $item['translation'] ), $reader ) ? null : $item['translation'],
				'source'         => null === $this->title_of( ObjectRef::post( $item['source'] ), $reader ) ? null : $item['source'],
				'source_edition' => $item['source_edition'],
			);
		}

		return array(
			'count'    => $stored['count'],
			// Estimates stored before this was counted named each version of a page.
			'selected' => $stored['selected'] ?? $stored['count'],
			'groups'   => $stored['groups'],
			'items'    => $items,
			'more'     => $stored['more'],
			'sentence' => IndirectTranslations::sentence( $stored['count'], $stored['groups'], $stored['next'] ),
			'link'     => IndirectTranslations::link( $items, $stored['count'], $originals ),
		);
	}

	/**
	 * An item an estimate leaves out, with the title the reader may see:
	 * the post's title or the term's name as plain text, as the other lists
	 * of objects in answers give it, so the summary can quote it; null for
	 * an object the reader may not read or that is gone, and the text itself
	 * for a theme or plugin text. The ID, the note and the error follow the
	 * same rights (`named()`, `remarks()`).
	 *
	 * @param array<string,mixed> $entry  Stored entry.
	 * @param Actor|null          $reader Who reads; null names the object without checking.
	 * @return array{object:array{kind:string,id:int|null},title:string|null,edition:string,status:string,note:string|null,error:array{code:string,message:string}|null}
	 */
	private function left_out_entry( array $entry, ?Actor $reader ): array {
		$object = is_array( $entry['object'] ?? null ) ? $entry['object'] : array();
		$ref    = new ObjectRef( (string) ( $object['kind'] ?? ObjectRef::POST ), (int) ( $object['id'] ?? 0 ) );
		$said   = $this->remarks( is_string( $entry['note'] ?? null ) ? $entry['note'] : '', is_array( $entry['error'] ?? null ) ? $entry['error'] : null, $ref, $reader );

		return array(
			'object'  => $this->named( $ref, $reader ),
			'title'   => $this->title_of( $ref, $reader ),
			'edition' => (string) ( $entry['edition'] ?? '' ),
			'status'  => (string) ( $entry['status'] ?? '' ),
			'note'    => $said['note'],
			'error'   => null === $said['error'] ? null : array(
				'code'    => (string) ( $said['error']['code'] ?? '' ),
				'message' => (string) ( $said['error']['message'] ?? '' ),
			),
		);
	}

	/**
	 * Whether an object is one the reader may not read. One that is gone
	 * hides nothing.
	 *
	 * @param ObjectRef  $ref    Post, term, image or text.
	 * @param Actor|null $reader Who reads; null skips the check.
	 * @return bool
	 */
	private function is_hidden( ObjectRef $ref, ?Actor $reader ): bool {
		if ( null === $reader || $ref->id < 1 || JobItem::KIND_STRING === $ref->kind ) {
			return false;
		}

		if ( JobItem::KIND_MEDIA === $ref->kind ) {
			return get_post( $ref->id ) instanceof \WP_Post && ! $reader->can( 'read_post', $ref->id );
		}

		$object = ( new ContentObjects() )->find( $ref );

		return null !== $object && ! $this->policy->can_read( $reader, $object );
	}

	/**
	 * An object by its kind and ID, the ID null when the reader may not
	 * read it.
	 *
	 * @param ObjectRef  $ref    Object.
	 * @param Actor|null $reader Who reads.
	 * @return array{kind:string,id:int|null}
	 */
	private function named( ObjectRef $ref, ?Actor $reader ): array {
		return array(
			'kind' => $ref->kind,
			'id'   => $this->is_hidden( $ref, $reader ) ? null : $ref->id,
		);
	}

	/**
	 * The note and the error of an item as the reader may see them. About
	 * an object they may not read there is no note, and an error keeps only
	 * its code. An error about another one names no post they may not see
	 * (`ErrorForReader`).
	 *
	 * @param string                   $note   Stored note.
	 * @param array<string,mixed>|null $error  Stored error.
	 * @param ObjectRef                $ref    The item's object.
	 * @param Actor|null               $reader Who reads.
	 * @return array{note:string|null,error:array<string,mixed>|null}
	 */
	private function remarks( string $note, ?array $error, ObjectRef $ref, ?Actor $reader ): array {
		if ( $this->is_hidden( $ref, $reader ) ) {
			return array(
				'note'  => null,
				'error' => null === $error ? null : ErrorForReader::about_hidden( (string) ( $error['code'] ?? '' ) ),
			);
		}

		if ( null !== $error && null !== $reader && ObjectRef::TERM !== $ref->kind ) {
			$shown = ErrorForReader::stored( $error, $reader );
			// Some notes repeat the message.
			$note  = $shown['message'] !== $error['message'] && $note === $error['message'] ? '' : $note;
			$error = $shown;
		}

		return array(
			'note'  => '' === $note ? null : $note,
			'error' => $error,
		);
	}

	/**
	 * An estimate as the API shows it: the characters and the plan's
	 * allowance of a source that counts characters (`characters`,
	 * `allowance`), the fields of a source that prices at its provider
	 * (`source_words`, `available`, `free_words`, `memory_words`,
	 * `credits_missing`, `purchase_url`, `quality`, `free_run`,
	 * `price_change`), null for every other source, and never the stored
	 * requests the runner submits, nor the kind of an automatic run, which
	 * the run shows as `by.automatic`.
	 *
	 * @param array<string,mixed> $estimate Stored estimate.
	 * @return array<string,mixed>
	 */
	public static function public_estimate( array $estimate ): array {
		unset( $estimate['remote'], $estimate['automatic'] );

		foreach ( array( 'characters', 'allowance', 'source_words', 'available', 'free_words', 'memory_words', 'credits_missing', 'purchase_url', 'quality', 'free_run', 'price_change' ) as $field ) {
			if ( ! array_key_exists( $field, $estimate ) ) {
				$estimate[ $field ] = null;
			}
		}

		return $estimate;
	}

	/**
	 * An item.
	 *
	 * @param JobItem    $item  Item.
	 * @param Actor|null $actor Who reads.
	 * @return array<string,mixed>
	 */
	public function item( JobItem $item, ?Actor $actor ): array {
		$ref    = $item->object();
		$object = $this->named( $ref, $actor );
		$said   = $this->remarks( $item->note, $item->error, $ref, $actor );
		$target = $this->named( new ObjectRef( $item->is_term() ? ObjectRef::TERM : ObjectRef::POST, $item->target_post ), $actor );

		return array(
			'id'            => $item->id,
			'object'        => $object,
			'post'          => $ref->is_post() ? $object['id'] : null,
			'title'         => $this->title_of( $ref, $actor ),
			'edition'       => $item->edition,
			'translation'   => $item->target_post > 0 ? $target['id'] : null,
			'action'        => $item->action,
			'status'        => $item->status,
			'note'          => $said['note'],
			'error'         => null === $said['error'] ? null : array( 'details' => (object) $said['error']['details'] ) + $said['error'],
			'words'         => $item->words,
			'segments'      => $item->segments,
			'kept'          => $item->kept,
			'parts_updated' => $item->parts_updated,
			'parts_kept'    => $item->parts_kept,
			'reserved'      => $item->reserved,
			'spent'         => $item->spent,
		);
	}

	/**
	 * The title of an item's object for a reader: a post's title, a term's
	 * name or an image's title, null when the reader may not read it or it
	 * is gone, and a theme or plugin text itself (shortened). Always plain
	 * text (`Labels::plain_title()`: no tags, no HTML entities), never
	 * WordPress's display title, whose filters turn an apostrophe into
	 * `&#8217;`: the API, the abilities, WP-CLI and Activity give it as it
	 * is, and screens escape it where they print it.
	 *
	 * @param ObjectRef  $ref    Post, term or text (`string`).
	 * @param Actor|null $reader Who reads; null skips the check.
	 * @return string|null
	 */
	private function title_of( ObjectRef $ref, ?Actor $reader ): ?string {
		if ( JobItem::KIND_STRING === $ref->kind ) {
			return self::string_text( $ref->id );
		}

		if ( JobItem::KIND_MEDIA === $ref->kind ) {
			// An image item's title is the attachment's title, for readers who may read it.
			$attachment = get_post( $ref->id );

			if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type || ( null !== $reader && ! $reader->can( 'read_post', $ref->id ) ) ) {
				return null;
			}

			return Labels::plain_title( ObjectRef::post( $ref->id ) );
		}

		$object = ( new ContentObjects() )->find( $ref );

		if ( null === $object || ( null !== $reader && ! $this->policy->can_read( $reader, $object ) ) ) {
			return null;
		}

		return Labels::plain_title( $object );
	}

	/**
	 * A sentence naming the run: "\"Herb spiral\" into French with WordPress
	 * AI" for a run of one page, post or term the reader may read, else
	 * counts such as "9 posts and 13 categories into German by hand", with
	 * the images that come along ("3 posts and 2 images", `run_phrase()`).
	 * The counts come from the run's estimate; runs whose estimate has none
	 * count their items as posts.
	 *
	 * @param Job                $job    Run.
	 * @param int                $total  Items, the count of runs whose estimate counts nothing.
	 * @param Actor|null         $reader Who reads; null names the object without checking (activity written at run time).
	 * @param list<JobItem>|null $items  The run's items when they are already read.
	 * @return string
	 */
	public function title( Job $job, int $total = 0, ?Actor $reader = null, ?array $items = null ): string {
		$names = array();

		foreach ( $job->editions as $id ) {
			$names[] = $this->editions->find( $id )->name ?? $id;
		}

		$languages = array() === $names ? '' : wp_sprintf_l( '%l', $names );
		$label     = $this->sources->find( $job->source )?->label() ?? $job->source;
		$manual    = ManualSource::ID === $job->source;

		if ( Job::OPERATION_TAKE === $job->operation ) {
			/* translators: 1: Language names, such as "German and French", 2: Source name. */
			return sprintf( __( 'A new translation of one part into %1$s with %2$s', 'sitechorus' ), $languages, $label );
		}

		$estimate  = $job->estimate;
		$posts     = is_int( $estimate['posts'] ?? null ) ? $estimate['posts'] : $total;
		$terms     = is_int( $estimate['terms'] ?? null ) ? $estimate['terms'] : 0;
		$strings   = is_int( $estimate['strings'] ?? null ) ? $estimate['strings'] : 0;
		$planned   = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();
		$automatic = $job->automatic();
		// A run that only updates existing translations, so Jobs tells it from the run that made them. Filling the texts of images makes no translation.
		$update = (int) ( $planned[ JobItem::ACTION_UPDATE ] ?? 0 ) > 0 && (int) ( $planned[ JobItem::ACTION_CREATE ] ?? 0 ) <= ( is_int( $estimate['media_items'] ?? null ) ? $estimate['media_items'] : 0 );

		if ( $strings > 0 ) {
			$texts = self::worked_of( $estimate, $strings );

			/* translators: %s: Number of texts. */
			$what = sprintf( _n( '%s theme or plugin text', '%s theme or plugin texts', $texts, 'sitechorus' ), number_format_i18n( $texts ) );
		} else {
			// A single page or post names the run also when its images come along.
			$single = 1 === $posts + $terms ? $this->single_title( $job, $reader, $items ) : null;
			$what   = self::run_phrase(
				array(
					'posts' => $posts,
					'terms' => $terms,
				) + $estimate,
				RunRequest::AUTOMATIC_NEW === $automatic
			);

			if ( null !== $single && $job->is_again() ) {
				/* translators: 1: Title of a page or post, 2: Language names, such as "English", 3: Source name. */
				return sprintf( __( 'Translate again: "%1$s" into %2$s with %3$s', 'sitechorus' ), $single, $languages, $label );
			}

			if ( null !== $single && RunRequest::AUTOMATIC_NEW === $automatic ) {
				/* translators: 1: Title of a page or post, 2: Language names, such as "English", 3: Source name. */
				return sprintf( __( 'Automatic translation of "%1$s" into %2$s with %3$s', 'sitechorus' ), $single, $languages, $label );
			}

			if ( null !== $single && null !== $automatic ) {
				/* translators: 1: Title of a page or post, 2: Language names, such as "German", 3: Source name. */
				return sprintf( __( 'Automatic update of "%1$s" in %2$s with %3$s', 'sitechorus' ), $single, $languages, $label );
			}

			if ( null !== $single && $update ) {
				return $manual
					/* translators: 1: Title of a page, post, category or tag, 2: Language names, such as "German and French". */
					? sprintf( __( 'Update of "%1$s" in %2$s', 'sitechorus' ), $single, $languages )
					/* translators: 1: Title of a page, post, category or tag, 2: Language names, such as "German and French", 3: Source name. */
					: sprintf( __( 'Update of "%1$s" in %2$s with %3$s', 'sitechorus' ), $single, $languages, $label );
			}

			if ( null !== $single ) {
				return $manual
					/* translators: 1: Title of a page, post, category or tag, 2: Language names, such as "German and French". */
					? sprintf( __( '"%1$s" into %2$s by hand', 'sitechorus' ), $single, $languages )
					/* translators: 1: Title of a page, post, category or tag, 2: Language names, such as "German and French", 3: Source name. */
					: sprintf( __( '"%1$s" into %2$s with %3$s', 'sitechorus' ), $single, $languages, $label );
			}
		}//end if

		if ( $job->is_again() ) {
			/* translators: 1: What the run translates again, such as "26 posts", 2: Language names, such as "English", 3: Source name. */
			return sprintf( __( 'Translate again: %1$s into %2$s with %3$s', 'sitechorus' ), $what, $languages, $label );
		}

		if ( RunRequest::AUTOMATIC_NEW === $automatic && ! $manual ) {
			/* translators: 1: What the run translates, such as "3 new posts" or "1 new post and 1 tag", 2: Language names, such as "English", 3: Source name. */
			return sprintf( __( 'Automatic translation of %1$s into %2$s with %3$s', 'sitechorus' ), $what, $languages, $label );
		}

		if ( null !== $automatic && ! $manual ) {
			/* translators: 1: What the run updates, such as "3 pages", 2: Language names, such as "German", 3: Source name. */
			return sprintf( __( 'Automatic update of %1$s in %2$s with %3$s', 'sitechorus' ), $what, $languages, $label );
		}

		if ( $update ) {
			return $manual
				/* translators: 1: What the run updates, such as "3 pages", 2: Language names, such as "German and French". */
				? sprintf( __( 'Update of %1$s in %2$s', 'sitechorus' ), $what, $languages )
				/* translators: 1: What the run updates, such as "3 pages", 2: Language names, such as "German and French", 3: Source name. */
				: sprintf( __( 'Update of %1$s in %2$s with %3$s', 'sitechorus' ), $what, $languages, $label );
		}

		if ( $manual ) {
			/* translators: 1: What the run translates, such as "12 posts", 2: Language names, such as "German and French". */
			return sprintf( __( '%1$s into %2$s by hand', 'sitechorus' ), $what, $languages );
		}

		/* translators: 1: What the run translates, such as "12 posts", 2: Language names, such as "German and French", 3: Source name. */
		return sprintf( __( '%1$s into %2$s with %3$s', 'sitechorus' ), $what, $languages, $label );
	}

	/**
	 * What was selected, counted in the words of its own types: "22 posts",
	 * "3 pages", "2 categories", "1 tag". A selection of two types names
	 * both ("20 posts and 2 pages", "9 posts and 13 categories"); three
	 * types or more are "items" ("24 items"), because a longer list does
	 * not fit a sentence or a button. Pages and posts are told apart when
	 * the breakdown counts every one and has no other post type; otherwise
	 * they are posts. Terms are categories or tags when every one is a
	 * category or a tag, and otherwise "categories and tags". With
	 * `$fresh`, the posts are new pages and posts of an automatic
	 * translation: "3 new posts", "1 new page and 1 tag".
	 *
	 * Images count only when the run holds nothing else (images selected
	 * on their own: "2 images"). The images a run takes along with its
	 * pages and posts are not what the person selected, so they are named
	 * in a sentence of their own (`images_sentence()`).
	 *
	 * @param int               $posts      Posts.
	 * @param int               $terms      Terms.
	 * @param array<string,int> $post_types Posts per post type, empty when not known.
	 * @param array<string,int> $taxonomies Terms per taxonomy, empty when not known.
	 * @param bool              $fresh      Whether the posts are new pages and posts.
	 * @param int               $images     Images in the run, counted only when it holds no post or term.
	 * @return string
	 */
	public static function count_phrase( int $posts, int $terms, array $post_types = array(), array $taxonomies = array(), bool $fresh = false, int $images = 0 ): string {
		$groups = self::count_groups( $posts, $terms, $post_types, $taxonomies, $images );

		if ( array() === $groups ) {
			return self::word_phrase( 'post', 0, $fresh );
		}

		if ( 1 === count( $groups ) ) {
			return self::word_phrase( $groups[0][0], $groups[0][1], $fresh );
		}

		if ( 2 === count( $groups ) ) {
			/* translators: 1: Posts, such as "20 posts", 2: Pages, categories or tags, such as "2 pages". */
			return sprintf( __( '%1$s and %2$s', 'sitechorus' ), self::word_phrase( $groups[0][0], $groups[0][1], $fresh ), self::word_phrase( $groups[1][0], $groups[1][1], $fresh ) );
		}

		return self::word_phrase( 'item', array_sum( array_column( $groups, 1 ) ) );
	}

	/**
	 * What a run works on, for its button: the number in the word of the
	 * selection's one type ("22 posts", "3 pages"), or "items" when the
	 * selection holds two types or more ("22 items"), the way
	 * `count_phrase()` counts it, in the words that follow a verb
	 * (`object_phrase()`). When the selected pages and posts are up to date
	 * and only the images they use have texts to fill, the run works on
	 * those images, and the phrase names them ("2 images").
	 *
	 * @param int               $count      The posts, terms and images selected on their own that the run works on (`work_objects`).
	 * @param int               $posts      Posts in the selection.
	 * @param int               $terms      Terms in the selection.
	 * @param array<string,int> $post_types Posts per post type, empty when not known.
	 * @param array<string,int> $taxonomies Terms per taxonomy, empty when not known.
	 * @param int               $images     Images in the run.
	 * @return string
	 */
	public static function work_phrase( int $count, int $posts, int $terms, array $post_types = array(), array $taxonomies = array(), int $images = 0 ): string {
		if ( $count < 1 && $images > 0 ) {
			return self::object_phrase( 'image', $images );
		}

		return self::object_phrase( self::one_word( self::count_groups( $posts, $terms, $post_types, $taxonomies, $images ), $count ), $count );
	}

	/**
	 * The word for a number of the groups of `count_groups()`: the one
	 * group's word, and `item` for two groups or more, or when the number
	 * is higher than the groups hold (posts, and images selected on their
	 * own beside them).
	 *
	 * @param list<array{0:string,1:int}> $groups Groups.
	 * @param int                         $count  Number.
	 * @return string
	 */
	private static function one_word( array $groups, int $count ): string {
		return 1 === count( $groups ) && $count <= $groups[0][1] ? $groups[0][0] : 'item';
	}

	/**
	 * How many of the selected things a run works on: `work_objects`, or
	 * the selected number when nothing has work, or when the estimate was
	 * stored before runs counted that.
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @param int                 $selected Things selected.
	 * @return int
	 */
	public static function worked_of( array $estimate, int $selected ): int {
		$worked = self::count_of( $estimate, 'work_objects' );

		return $worked > 0 ? $worked : $selected;
	}

	/**
	 * What a run works on, for the sentences that name it before, while and
	 * after it runs, with the number of its button (`work_phrase()`): the
	 * selection in the words of its types ("5 posts and 2 pages") when all
	 * of it has work. When some of it has none, only the number with work
	 * counts, in the word of the selection's one type ("1 post") or as
	 * "items" ("6 items"); `left_as_is_sentence()` names the others. When
	 * only the images the selected pages and posts use have work, they are
	 * the run ("2 images").
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @param bool                $fresh    Whether the posts are new pages and posts.
	 * @return string
	 */
	public static function selection_phrase( array $estimate, bool $fresh = false ): string {
		$groups   = self::estimate_groups( $estimate );
		$selected = array_sum( array_column( $groups, 1 ) );

		if ( self::only_images_along( $estimate ) ) {
			return self::word_phrase( 'image', self::images_with_work( $estimate ) );
		}

		$worked = self::worked_of( $estimate, $selected );

		return $worked === $selected
			? self::count_phrase( self::count_of( $estimate, 'posts' ), self::count_of( $estimate, 'terms' ), self::tally( $estimate['post_types'] ?? null ), self::tally( $estimate['taxonomies'] ?? null ), $fresh, self::count_of( $estimate, 'media' ) )
			: self::word_phrase( self::one_word( $groups, $worked ), $worked, $fresh );
	}

	/**
	 * What a run works on, for its title: `selection_phrase()` and the
	 * images that come along ("3 posts and 2 images", "7 items and 2
	 * images"), which its progress counts too.
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @param bool                $fresh    Whether the posts are new pages and posts.
	 * @return string
	 */
	public static function run_phrase( array $estimate, bool $fresh = false ): string {
		$what  = self::selection_phrase( $estimate, $fresh );
		$along = self::images_along( $estimate );

		if ( $along < 1 || self::only_images_along( $estimate ) ) {
			return $what;
		}

		$groups = self::estimate_groups( $estimate );
		$worked = self::worked_of( $estimate, array_sum( array_column( $groups, 1 ) ) );

		/* translators: 1: Posts, such as "20 posts", 2: Pages, categories or tags, such as "2 pages". */
		return sprintf( __( '%1$s and %2$s', 'sitechorus' ), self::word_phrase( self::one_word( $groups, $worked ), $worked, $fresh ), self::word_phrase( 'image', $along ) );
	}

	/**
	 * "1 other item is left as it is.", under the sentence that names what
	 * a run works on, when more was selected than has work: pages that are
	 * up to date, that wait for a person, or whose every part was edited by
	 * hand. Empty when all of it has work or none has, when one thing was
	 * selected, and for adapted versions, which have a sentence of their
	 * own.
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @return string
	 */
	public static function left_as_is_sentence( array $estimate ): string {
		$items    = is_array( $estimate['items'] ?? null ) ? $estimate['items'] : array();
		$strings  = self::count_of( $estimate, 'strings' );
		$selected = $strings > 0 ? $strings : array_sum( array_column( self::estimate_groups( $estimate ), 1 ) );

		if ( $selected < 2 || ! is_int( $estimate['work_objects'] ?? null ) || self::count_of( $items, JobItem::ACTION_CREATE ) + self::count_of( $items, JobItem::ACTION_UPDATE ) < 1 ) {
			return '';
		}

		$left = $selected - $estimate['work_objects'] - self::count_of( $estimate, 'adapted_left_out' );

		return $left < 1
			? ''
			/* translators: %s: Number of items that were selected and have nothing to translate. */
			: sprintf( _n( '%s other item is left as it is.', '%s other items are left as they are.', $left, 'sitechorus' ), number_format_i18n( $left ) );
	}

	/**
	 * The groups of an estimate's selection (`count_groups()`).
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @return list<array{0:string,1:int}>
	 */
	private static function estimate_groups( array $estimate ): array {
		return self::count_groups( self::count_of( $estimate, 'posts' ), self::count_of( $estimate, 'terms' ), self::tally( $estimate['post_types'] ?? null ), self::tally( $estimate['taxonomies'] ?? null ), self::count_of( $estimate, 'media' ) );
	}

	/**
	 * The images whose texts an estimate's run fills. `media_items` counts
	 * them once per language and `media` counts also those with nothing to
	 * fill, so it is the smaller of the two.
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @return int
	 */
	public static function images_with_work( array $estimate ): int {
		$images = self::count_of( $estimate, 'media' );

		return is_int( $estimate['media_items'] ?? null ) ? min( $images, $estimate['media_items'] ) : $images;
	}

	/**
	 * The images an estimate's run takes along with its pages and posts;
	 * none when the images are what was selected.
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @return int
	 */
	private static function images_along( array $estimate ): int {
		$selected = self::count_of( $estimate, 'posts' ) + self::count_of( $estimate, 'terms' );

		// More objects with work than pages, posts and terms: the others are images selected on their own.
		return $selected < 1 ? 0 : max( 0, self::images_with_work( $estimate ) - max( 0, self::count_of( $estimate, 'work_objects' ) - $selected ) );
	}

	/**
	 * Whether several pages and posts were selected, none of them has
	 * work, and the run fills the texts of the images they use.
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @return bool
	 */
	private static function only_images_along( array $estimate ): bool {
		return 0 === ( $estimate['work_objects'] ?? null ) && self::count_of( $estimate, 'posts' ) + self::count_of( $estimate, 'terms' ) > 1 && self::images_with_work( $estimate ) > 0;
	}

	/**
	 * The images a run takes along with the pages and posts that use them,
	 * in a sentence of their own after the count of what was selected:
	 * "Also the texts of 1 image it uses." for one page or post, "Also the
	 * texts of 2 images these posts use." for several. Only sources that
	 * translate image texts take images along, so the count of what was
	 * selected never changes with the source. Empty when no image comes
	 * along, or when the images are what was selected.
	 *
	 * @param int               $posts      Posts in the selection.
	 * @param int               $terms      Terms in the selection.
	 * @param array<string,int> $post_types Posts per post type, empty when not known.
	 * @param int               $images     Images in the run.
	 * @return string
	 */
	public static function images_sentence( int $posts, int $terms, array $post_types, int $images ): string {
		if ( $images < 1 || $posts + $terms < 1 ) {
			return '';
		}

		$number = number_format_i18n( $images );

		if ( 1 === $posts + $terms ) {
			/* translators: %s: Number of images. */
			return sprintf( _n( 'Also the texts of %s image it uses.', 'Also the texts of %s images it uses.', $images, 'sitechorus' ), $number );
		}

		$groups = 0 === $terms ? self::count_groups( $posts, 0, $post_types, array(), 0 ) : array();
		$word   = 1 === count( $groups ) ? $groups[0][0] : '';

		return match ( $word ) {
			/* translators: %s: Number of images. */
			'page'  => sprintf( _n( 'Also the texts of %s image these pages use.', 'Also the texts of %s images these pages use.', $images, 'sitechorus' ), $number ),
			/* translators: %s: Number of images. */
			'post'  => sprintf( _n( 'Also the texts of %s image these posts use.', 'Also the texts of %s images these posts use.', $images, 'sitechorus' ), $number ),
			/* translators: %s: Number of images. */
			default => sprintf( _n( 'Also the texts of %s image they use.', 'Also the texts of %s images they use.', $images, 'sitechorus' ), $number ),
		};
	}

	/**
	 * The images an estimate's run takes along with its pages and posts,
	 * in the words of `images_sentence()`. Empty when those images are all
	 * the run does: the sentence before names them then
	 * (`selection_phrase()`).
	 *
	 * @param array<string,mixed> $estimate Estimate, as built or stored.
	 * @return string
	 */
	public static function estimate_images_sentence( array $estimate ): string {
		return self::only_images_along( $estimate ) ? '' : self::images_sentence( self::count_of( $estimate, 'posts' ), self::count_of( $estimate, 'terms' ), self::tally( $estimate['post_types'] ?? null ), self::images_along( $estimate ) );
	}

	/**
	 * A count of an estimate, 0 when it has none.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 * @param string              $key      Its key.
	 * @return int
	 */
	private static function count_of( array $estimate, string $key ): int {
		return is_numeric( $estimate[ $key ] ?? null ) ? max( 0, (int) $estimate[ $key ] ) : 0;
	}

	/**
	 * The groups `count_phrase()` names, each a word and its number: pages
	 * and posts apart only when the breakdown counts every post and has no
	 * other type, categories and tags apart only when every term is one;
	 * images only when there is nothing else.
	 *
	 * @param int               $posts      Posts.
	 * @param int               $terms      Terms.
	 * @param array<string,int> $post_types Posts per post type, empty when not known.
	 * @param array<string,int> $taxonomies Terms per taxonomy, empty when not known.
	 * @param int               $images     Images.
	 * @return list<array{0:string,1:int}>
	 */
	private static function count_groups( int $posts, int $terms, array $post_types, array $taxonomies, int $images ): array {
		$groups     = array();
		$post_types = self::tally( $post_types );
		$taxonomies = self::tally( $taxonomies );

		if ( $posts > 0 ) {
			$types = array_sum( $post_types ) === $posts ? array_keys( $post_types ) : array();

			if ( array( 'page' ) === $types ) {
				$groups[] = array( 'page', $posts );
			} elseif ( array( 'page', 'post' ) === $types ) {
				$groups[] = array( 'post', $post_types['post'] );
				$groups[] = array( 'page', $post_types['page'] );
			} else {
				$groups[] = array( 'post', $posts );
			}
		}

		if ( $terms > 0 ) {
			$groups = array_merge(
				$groups,
				match ( array_sum( $taxonomies ) === $terms ? array_keys( $taxonomies ) : array() ) {
					array( 'category' ) => array( array( 'category', $terms ) ),
					array( 'post_tag' ) => array( array( 'post_tag', $terms ) ),
					array( 'category', 'post_tag' ) => array( array( 'category', $taxonomies['category'] ), array( 'post_tag', $taxonomies['post_tag'] ) ),
					default => array( array( 'term', $terms ) ),
				}
			);
		}

		if ( array() === $groups && $images > 0 ) {
			$groups[] = array( 'image', $images );
		}

		return $groups;
	}

	/**
	 * A number in the word of a group of `count_groups()`: "22 posts",
	 * "1 category or tag", "3 new pages".
	 *
	 * @param string $word  `post`, `page`, `category`, `post_tag`, `term`, `image` or `item`.
	 * @param int    $count Number.
	 * @param bool   $fresh Whether pages and posts are new ones.
	 * @return string
	 */
	private static function word_phrase( string $word, int $count, bool $fresh = false ): string {
		$number = number_format_i18n( $count );

		return match ( true ) {
			/* translators: %s: Number of new pages. */
			$fresh && 'page' === $word => sprintf( _n( '%s new page', '%s new pages', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of new posts. */
			$fresh && 'post' === $word => sprintf( _n( '%s new post', '%s new posts', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of pages. */
			'page' === $word           => sprintf( _n( '%s page', '%s pages', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of posts. */
			'post' === $word           => sprintf( _n( '%s post', '%s posts', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of categories. */
			'category' === $word       => sprintf( _n( '%s category', '%s categories', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of tags. */
			'post_tag' === $word       => sprintf( _n( '%s tag', '%s tags', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of categories and tags. */
			'term' === $word           => sprintf( _n( '%s category or tag', '%s categories and tags', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of images. */
			'image' === $word          => sprintf( _n( '%s image', '%s images', $count, 'sitechorus' ), $number ),
			/* translators: %s: Number of items. */
			default                    => sprintf( _n( '%s item', '%s items', $count, 'sitechorus' ), $number ),
		};
	}

	/**
	 * A number in the word of a group as the object of a verb, for a
	 * button: "Translate 22 posts", "Copy 3 pages". Its entries are apart
	 * from those of the counts in headings and sentences (`word_phrase()`),
	 * so a language with cases can use the form the verb takes ("Перевести
	 * 1 страницу" on the button, "1 страница" in the heading), as
	 * `objectPhrase()` in the Translate dialog does.
	 *
	 * @param string $word  `post`, `page`, `category`, `post_tag`, `term`, `image` or `item`.
	 * @param int    $count Number.
	 * @return string
	 */
	private static function object_phrase( string $word, int $count ): string {
		$number = number_format_i18n( $count );

		return match ( $word ) {
			/* translators: %s: Number of pages. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			'page'     => sprintf( _nx( '%s page', '%s pages', $count, 'object of a verb', 'sitechorus' ), $number ),
			/* translators: %s: Number of posts. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			'post'     => sprintf( _nx( '%s post', '%s posts', $count, 'object of a verb', 'sitechorus' ), $number ),
			/* translators: %s: Number of categories. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			'category' => sprintf( _nx( '%s category', '%s categories', $count, 'object of a verb', 'sitechorus' ), $number ),
			/* translators: %s: Number of tags. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			'post_tag' => sprintf( _nx( '%s tag', '%s tags', $count, 'object of a verb', 'sitechorus' ), $number ),
			/* translators: %s: Number of categories and tags. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			'term'     => sprintf( _nx( '%s category or tag', '%s categories and tags', $count, 'object of a verb', 'sitechorus' ), $number ),
			/* translators: %s: Number of images. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			'image'    => sprintf( _nx( '%s image', '%s images', $count, 'object of a verb', 'sitechorus' ), $number ),
			/* translators: %s: Number of items. Follows a verb, such as "Translate %s", so a language with cases can use the form that verb takes. */
			default    => sprintf( _nx( '%s item', '%s items', $count, 'object of a verb', 'sitechorus' ), $number ),
		};
	}

	/**
	 * Counts per post type or taxonomy, from an estimate's breakdown as
	 * stored (an array) or as built (an object); empty when unknown.
	 *
	 * @param mixed $value Breakdown.
	 * @return array<string,int>
	 */
	public static function tally( mixed $value ): array {
		$tally = array();

		foreach ( is_object( $value ) ? get_object_vars( $value ) : ( is_array( $value ) ? $value : array() ) as $name => $count ) {
			if ( is_string( $name ) && '' !== $name && is_int( $count ) && $count > 0 ) {
				$tally[ $name ] = $count;
			}
		}

		ksort( $tally );

		return $tally;
	}

	/**
	 * The title of the one page, post or term a run translates, or null
	 * when the reader may not read it, it is gone or it has no title.
	 *
	 * @param Job                $job    Run of one object.
	 * @param Actor|null         $reader Who reads; null skips the check.
	 * @param list<JobItem>|null $items  The run's items when they are already read.
	 * @return string|null
	 */
	private function single_title( Job $job, ?Actor $reader, ?array $items ): ?string {
		$ref    = $this->single_object( $job, $items );
		$object = null === $ref ? null : ( new ContentObjects() )->find( $ref );

		if ( null === $ref || null === $object || ( null !== $reader && ! $this->policy->can_read( $reader, $object ) ) ) {
			return null;
		}

		$title = (string) Labels::plain_title( $object );

		return '' === $title ? null : $title;
	}

	/**
	 * The one object of a run of one object: from a selection that names
	 * exactly one, else from its first item (one read, only for such runs).
	 *
	 * @param Job                $job   Run.
	 * @param list<JobItem>|null $items The run's items when they are already read.
	 * @return ObjectRef|null
	 */
	private function single_object( Job $job, ?array $items ): ?ObjectRef {
		$named = $job->selection[ Selection::OBJECTS ] ?? ( $job->selection[ Selection::IDS ] ?? null );

		if ( is_array( $named ) && 1 === count( $named ) ) {
			$first = reset( $named );

			if ( is_int( $first ) ) {
				return ObjectRef::post( $first );
			}

			if ( is_array( $first ) && is_string( $first['kind'] ?? null ) && in_array( $first['kind'], ObjectRef::KINDS, true ) && is_int( $first['id'] ?? null ) ) {
				return new ObjectRef( $first['kind'], $first['id'] );
			}
		}

		if ( null === $items ) {
			$items = Job::ESTIMATED === $job->status ? array() : $this->items->for_job( $job->id );
		}

		foreach ( $items as $item ) {
			if ( ! $item->is_string() && ! $item->is_media() ) {
				return $item->object();
			}
		}

		return null;
	}

	/**
	 * A theme or plugin text, shortened, or null when it is gone.
	 *
	 * @param int $id Catalogue ID.
	 * @return string|null
	 */
	private static function string_text( int $id ): ?string {
		$string = ( new Catalogue() )->find( $id );

		return null === $string ? null : wp_html_excerpt( $string->original, 80, '…' );
	}

	/**
	 * A stored time in ISO 8601 UTC.
	 *
	 * @param string|null $time Time (UTC, MySQL format).
	 * @return string|null
	 */
	public static function time( ?string $time ): ?string {
		if ( null === $time || '' === $time || str_starts_with( $time, '0000' ) ) {
			return null;
		}

		return str_replace( ' ', 'T', $time ) . 'Z';
	}
}
