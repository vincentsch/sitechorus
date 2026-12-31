<?php
/**
 * The job items table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Security\Actor;
use wpdb;

/**
 * `sitechorus_job_items`: one row per source object and target edition of
 * a run, with its status, its captured plan, its share of the reservation,
 * its chunk states and the texts received but not applied yet. The object
 * is a post or a term (`object_kind`); `source_post` and `target_post` hold
 * the object's ID of either kind.
 *
 * @phpstan-import-type Chunk from JobItem
 * @phpstan-import-type Received from JobItem
 * @phpstan-import-type ItemError from JobItem
 */
final class JobItemsTable {

	public const SUFFIX = 'job_items';

	/**
	 * Columns and keys in dbDelta format, as the latest migration that
	 * changes the table leaves them.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
item_id varchar(26) NOT NULL,
job_id varchar(26) NOT NULL,
object_kind varchar(10) NOT NULL DEFAULT 'post',
source_post bigint(20) unsigned NOT NULL,
edition varchar(32) NOT NULL DEFAULT '',
target_post bigint(20) unsigned NOT NULL DEFAULT 0,
action varchar(10) NOT NULL DEFAULT 'none',
status varchar(20) NOT NULL DEFAULT 'waiting',
source_fingerprint varchar(80) NOT NULL DEFAULT '',
plan longtext NULL,
words int(10) unsigned NOT NULL DEFAULT 0,
segments int(10) unsigned NOT NULL DEFAULT 0,
kept int(10) unsigned NOT NULL DEFAULT 0,
reserved bigint(20) unsigned NOT NULL DEFAULT 0,
spent bigint(20) unsigned NOT NULL DEFAULT 0,
chunks longtext NULL,
received longtext NULL,
attempts int(10) unsigned NOT NULL DEFAULT 0,
not_before datetime NULL,
parts_updated int(10) unsigned NOT NULL DEFAULT 0,
parts_kept int(10) unsigned NOT NULL DEFAULT 0,
error longtext NULL,
note text NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY item_id (item_id),
KEY job_status (job_id, status),
KEY pair (object_kind, source_post, edition)";

	/**
	 * Columns of the `pair` key, in order.
	 */
	public const PAIR_COLUMNS = array( 'object_kind', 'source_post', 'edition' );

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the table access.
	 *
	 * @param wpdb|null $db Database connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::SUFFIX;
	}

	/**
	 * Store new items.
	 *
	 * @param array $items Items.
	 * @phpstan-param list<JobItem> $items
	 */
	public function insert_all( array $items ): void {
		$now = gmdate( 'Y-m-d H:i:s' );

		foreach ( $items as $item ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own job items table.
			$this->db->insert(
				$this->name(),
				array(
					'item_id'            => $item->id,
					'job_id'             => $item->job_id,
					'object_kind'        => $item->object_kind,
					'source_post'        => $item->source_post,
					'edition'            => $item->edition,
					'target_post'        => $item->target_post,
					'action'             => $item->action,
					'status'             => $item->status,
					'source_fingerprint' => $item->source_fingerprint,
					'plan'               => array() === $item->plan ? null : BaselinesTable::pack( $item->plan ),
					'words'              => $item->words,
					'segments'           => $item->segments,
					'kept'               => $item->kept,
					'reserved'           => $item->reserved,
					'spent'              => $item->spent,
					'chunks'             => array() === $item->chunks ? null : wp_json_encode( $item->chunks ),
					'received'           => array() === $item->received ? null : BaselinesTable::pack( $item->received ),
					'attempts'           => $item->attempts,
					'not_before'         => $item->not_before,
					'parts_updated'      => $item->parts_updated,
					'parts_kept'         => $item->parts_kept,
					'error'              => null === $item->error ? null : wp_json_encode( $item->error ),
					'note'               => $item->note,
					'created_at'         => $now,
					'updated_at'         => $now,
				)
			);
		}//end foreach
	}

	/**
	 * Every item of a job, in the order they were planned.
	 *
	 * @param string $job_id Job ULID.
	 * @return list<JobItem>
	 */
	public function for_job( string $job_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table; a run changes it constantly.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE job_id = %s ORDER BY id', $this->name(), $job_id ), ARRAY_A ) );

		return array_map( array( self::class, 'item' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * One item.
	 *
	 * @param string $item_id Item ULID.
	 * @return JobItem|null
	 */
	public function find( string $item_id ): ?JobItem {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE item_id = %s', $this->name(), $item_id ), ARRAY_A ) );

		return is_array( $row ) ? self::item( $row ) : null;
	}

	/**
	 * Items of a job with a status, in planned order.
	 *
	 * @param string $job_id Job ULID.
	 * @param string $status Status.
	 * @return list<JobItem>
	 */
	public function with_status( string $job_id, string $status ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE job_id = %s AND status = %s ORDER BY id', $this->name(), $job_id, $status ), ARRAY_A ) );

		return array_map( array( self::class, 'item' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Count items of a job per status.
	 *
	 * @param string $job_id Job ULID.
	 * @return array<string,int>
	 */
	public function counts( string $job_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$rows   = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE job_id = %s GROUP BY status', $this->name(), $job_id ), ARRAY_A ) );
		$counts = array_fill_keys( JobItem::STATUSES, 0 );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Items per job with one status, for several jobs in one query.
	 *
	 * @param string[] $job_ids Job ULIDs.
	 * @phpstan-param list<string> $job_ids
	 * @param string   $status  Item status.
	 * @return array<string,int> By job ID; jobs without such items are left out.
	 */
	public function count_with_status( array $job_ids, string $status ): array {
		if ( array() === $job_ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $job_ids ), '%s' ) );
		$sql          = $this->db->prepare( "SELECT job_id, COUNT(*) AS n FROM %i WHERE status = %s AND job_id IN ($placeholders) GROUP BY job_id", array_merge( array( $this->name(), $status ), $job_ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$rows   = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );
		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['job_id'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * The pairs of objects a run is working on: items waiting or running in
	 * a queued or running run, for the "Translating" chips of a list.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int[]  $ids  Source object IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<string,true> Keys `<kind>:<id>|<edition>`.
	 */
	public function in_progress_for( string $kind, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$jobs = ( new JobsTable( $this->db ) )->name();
		$sql  = $this->db->prepare( "SELECT i.source_post, i.edition FROM %i AS i INNER JOIN %i AS j ON j.job_id = i.job_id WHERE i.object_kind = %s AND i.status IN ('waiting', 'running') AND j.status IN ('queued', 'running') AND i.source_post IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->name(), $jobs, $kind, ...$ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own tables, which a run changes constantly.
		$rows  = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );
		$pairs = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pairs[ $kind . ':' . (int) $row['source_post'] . '|' . (string) $row['edition'] ] = true;
		}

		return $pairs;
	}

	/**
	 * The posts among some that a queued or running run of a source is
	 * working on in an edition: their item is waiting or running.
	 *
	 * @param string $source  Source ID.
	 * @param string $edition Edition.
	 * @param int[]  $ids     Source post IDs.
	 * @phpstan-param list<int> $ids
	 * @return list<int>
	 */
	public function busy_posts( string $source, string $edition, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$jobs = ( new JobsTable( $this->db ) )->name();
		$sql  = $this->db->prepare( "SELECT DISTINCT i.source_post FROM %i AS i INNER JOIN %i AS j ON j.job_id = i.job_id WHERE i.object_kind = 'post' AND i.edition = %s AND j.source = %s AND i.status IN ('waiting', 'running') AND j.status IN ('queued', 'running') AND i.source_post IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->name(), $jobs, $edition, $source, ...$ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own tables, which a run changes constantly.
		$rows = $this->quietly( fn () => $this->db->get_col( (string) $sql ) );

		return array_values( array_map( 'intval', is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * The failed items of a run that a later run has since translated: an
	 * item of a later run for the same object and edition ended done (or
	 * found nothing left to do). The old run no longer offers to retry them.
	 * A failed post of a run that translates again is settled only by a
	 * later run that translates it again and ended done, kept for a
	 * decision or waiting as an update, never by one that skipped it. Nor
	 * does an automatic run settle a post it skipped that has no
	 * translation, because automatic updates never create one.
	 *
	 * @param string $job_id Run ULID.
	 * @return list<string> Item ULIDs.
	 */
	public function failed_and_settled_later( string $job_id ): array {
		return $this->failed_and_settled_later_in( array( $job_id ) )[ $job_id ] ?? array();
	}

	/**
	 * The failed items of several runs that a later run settled, as
	 * `failed_and_settled_later()` finds them, with one query.
	 *
	 * @param string[] $job_ids Run ULIDs.
	 * @phpstan-param list<string> $job_ids
	 * @return array<string,list<string>> Item ULIDs by run ULID.
	 */
	public function failed_and_settled_later_in( array $job_ids ): array {
		if ( array() === $job_ids ) {
			return array();
		}

		// What a later item settles with: done, kept for a decision or a waiting update. A skip settles only when its run does not
		// translate again, because a run that translates again also skips pairs that are not in order (not checked yet, no version, terms),
		// and for a post in an automatic run only when it has a translation, because automatic updates never create one.
		$worked       = array( JobItem::DONE, JobItem::KEPT_FOR_DECISION, JobItem::PENDING_UPDATE );
		$jobs         = ( new JobsTable( $this->db ) )->name();
		$placeholders = implode( ', ', array_fill( 0, count( $job_ids ), '%s' ) );
		$sql          = $this->db->prepare(
			"SELECT f.job_id, f.item_id FROM %i AS f LEFT JOIN %i AS fj ON fj.job_id = f.job_id WHERE f.job_id IN ($placeholders) AND f.status = %s AND EXISTS (SELECT 1 FROM %i AS later LEFT JOIN %i AS lj ON lj.job_id = later.job_id WHERE later.object_kind = f.object_kind AND later.source_post = f.source_post AND later.edition = f.edition AND later.job_id > f.job_id AND ( ( f.object_kind = 'post' AND fj.operation IN (%s, %s) AND lj.operation IN (%s, %s) AND later.status IN (%s, %s, %s) ) OR ( ( f.object_kind <> 'post' OR fj.operation IS NULL OR fj.operation NOT IN (%s, %s) ) AND ( later.status IN (%s, %s, %s) OR ( later.status = %s AND ( lj.operation IS NULL OR lj.operation NOT IN (%s, %s) ) AND ( f.object_kind <> 'post' OR lj.channel IS NULL OR lj.channel <> %s OR later.target_post > 0 ) ) ) ) ))",
			array_merge( array( $this->name(), $jobs ), $job_ids, array( JobItem::FAILED, $this->name(), $jobs ), Job::AGAIN_OPERATIONS, Job::AGAIN_OPERATIONS, $worked, Job::AGAIN_OPERATIONS, $worked, array( JobItem::SKIPPED ), Job::AGAIN_OPERATIONS, array( Actor::CHANNEL_AUTOMATIC ) )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$rows  = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );
		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (string) $row['job_id'] ][] = (string) $row['item_id'];
		}

		return $found;
	}

	/**
	 * The failed items of several runs, with one query, and which of them
	 * are posts of a run that translates again, whose page was in order
	 * before the run, so being in order now settles nothing.
	 *
	 * @param string[] $job_ids Run ULIDs.
	 * @phpstan-param list<string> $job_ids
	 * @return array{items:list<JobItem>,again:array<string,true>} The items, and the item ULIDs that translate again.
	 */
	public function failed_in( array $job_ids ): array {
		if ( array() === $job_ids ) {
			return array(
				'items' => array(),
				'again' => array(),
			);
		}

		$jobs         = ( new JobsTable( $this->db ) )->name();
		$placeholders = implode( ', ', array_fill( 0, count( $job_ids ), '%s' ) );
		$sql          = $this->db->prepare( "SELECT i.*, j.operation AS job_operation FROM %i AS i LEFT JOIN %i AS j ON j.job_id = i.job_id WHERE i.job_id IN ($placeholders) AND i.status = %s ORDER BY i.id", array_merge( array( $this->name(), $jobs ), $job_ids, array( JobItem::FAILED ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job tables.
		$rows  = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );
		$items = array();
		$again = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item    = self::item( $row );
			$items[] = $item;

			if ( ObjectRef::POST === $item->object_kind && Job::translates_again( (string) ( $row['job_operation'] ?? '' ) ) ) {
				$again[ $item->id ] = true;
			}
		}

		return array(
			'items' => $items,
			'again' => $again,
		);
	}

	/**
	 * The items of several runs with a status, with one query.
	 *
	 * @param string[] $job_ids Run ULIDs.
	 * @phpstan-param list<string> $job_ids
	 * @param string   $status  Status.
	 * @return list<JobItem>
	 */
	public function with_status_in( array $job_ids, string $status ): array {
		if ( array() === $job_ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $job_ids ), '%s' ) );
		$sql          = $this->db->prepare( "SELECT * FROM %i WHERE job_id IN ($placeholders) AND status = %s ORDER BY id", array_merge( array( $this->name() ), $job_ids, array( $status ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$rows = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );

		return array_map( array( self::class, 'item' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * The notes of the failed items of some runs that failed with one
	 * code, without the items' texts: what the erasure of a person's
	 * personal data writes again.
	 *
	 * @param string[] $job_ids Run IDs.
	 * @phpstan-param list<string> $job_ids
	 * @param string   $code    Error code.
	 * @return list<array{id:string,edition:string,note:string,error:array{code:string,message:string,details:array<mixed>}}>|null Null when the database did not answer.
	 */
	public function failed_notes_in( array $job_ids, string $code ): ?array {
		if ( array() === $job_ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $job_ids ), '%s' ) );
		$sql          = $this->db->prepare( "SELECT item_id, edition, note, error FROM %i WHERE job_id IN ($placeholders) AND status = %s AND error LIKE %s ORDER BY id", array_merge( array( $this->name() ), $job_ids, array( JobItem::FAILED, '%' . $this->db->esc_like( '"' . $code . '"' ) . '%' ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$rows = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );

		if ( '' !== (string) $this->db->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$notes = array();

		foreach ( $rows as $row ) {
			$error = is_string( $row['error'] ?? null ) ? json_decode( $row['error'], true ) : null;

			if ( ! is_array( $error ) || ( $error['code'] ?? null ) !== $code ) {
				continue;
			}

			$notes[] = array(
				'id'      => (string) $row['item_id'],
				'edition' => (string) $row['edition'],
				'note'    => (string) ( $row['note'] ?? '' ),
				'error'   => array(
					'code'    => $code,
					'message' => (string) ( $error['message'] ?? '' ),
					'details' => is_array( $error['details'] ?? null ) ? $error['details'] : array(),
				),
			);
		}

		return $notes;
	}

	/**
	 * The failed item of a run for an object and edition, if there is one.
	 *
	 * @param string $job_id  Run ULID.
	 * @param string $kind    Object kind.
	 * @param int    $id      Source object ID.
	 * @param string $edition Edition.
	 * @return JobItem|null
	 */
	public function failed_pair( string $job_id, string $kind, int $id, string $edition ): ?JobItem {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE job_id = %s AND object_kind = %s AND source_post = %d AND edition = %s AND status = %s ORDER BY id LIMIT 1', $this->name(), $job_id, $kind, $id, $edition, JobItem::FAILED ), ARRAY_A ) );

		return is_array( $row ) ? self::item( $row ) : null;
	}

	/**
	 * The latest item that ended for an object and edition: the last run's
	 * word on a translation, such as the parts it could not translate.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param int    $id      Source object ID.
	 * @param string $edition Edition.
	 * @param string $before  Only items of runs before this one, empty for any.
	 * @return JobItem|null
	 */
	public function latest_ended( string $kind, int $id, string $edition, string $before = '' ): ?JobItem {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table, which a run changes constantly.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( "SELECT * FROM %i WHERE object_kind = %s AND source_post = %d AND edition = %s AND ( %s = '' OR job_id < %s ) AND status NOT IN ('waiting', 'running') ORDER BY job_id DESC, id DESC LIMIT 1", $this->name(), $kind, $id, $edition, $before, $before ), ARRAY_A ) );

		return is_array( $row ) ? self::item( $row ) : null;
	}

	/**
	 * The objects among some whose translation into an edition, with any
	 * source, failed or was stopped although something of it may have been
	 * paid for (`JobItem::may_be_paid()`), and that no run translated since.
	 *
	 * @param string         $kind    `post`, `term` or `media`.
	 * @param int[]          $ids     Source object IDs.
	 * @phpstan-param list<int> $ids
	 * @param string         $edition Edition.
	 * @param array<int,int> $since   Unix times by ID: only items made after them count.
	 * @return list<int>
	 */
	public function maybe_paid( string $kind, array $ids, string $edition, array $since = array() ): array {
		if ( array() === $ids ) {
			return array();
		}

		$sql = $this->db->prepare( "SELECT i.* FROM %i AS i LEFT JOIN %i AS later ON later.object_kind = i.object_kind AND later.source_post = i.source_post AND later.edition = i.edition AND later.job_id > i.job_id AND later.status NOT IN ('waiting', 'running', 'skipped', 'failed', 'cancelled') WHERE i.object_kind = %s AND i.edition = %s AND i.status IN ('failed', 'cancelled') AND later.id IS NULL AND i.source_post IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->name(), $this->name(), $kind, $edition, ...$ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job items table, which a run changes constantly.
		$rows = $this->quietly( fn () => $this->db->get_results( (string) $sql, ARRAY_A ) );
		$paid = array_filter( array_map( array( self::class, 'item' ), is_array( $rows ) ? $rows : array() ), static fn ( JobItem $item ): bool => $item->may_be_paid() && (int) strtotime( $item->created_at . ' UTC' ) > ( $since[ $item->source_post ] ?? 0 ) );

		return array_values( array_unique( array_map( static fn ( JobItem $item ): int => $item->source_post, $paid ) ) );
	}

	/**
	 * The parts the latest run for an object and edition could not
	 * translate: the keys its failed item stored in `error.details.parts`.
	 * Empty when the latest item that ended did not fail.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param int    $id      Source object ID.
	 * @param string $edition Edition.
	 * @return list<string>
	 */
	public function failed_parts( string $kind, int $id, string $edition ): array {
		return self::failed_parts_of( $this->latest_ended( $kind, $id, $edition ) );
	}

	/**
	 * The keys of the parts an item could not translate; empty unless it failed.
	 *
	 * @param JobItem|null $item Item.
	 * @return list<string>
	 */
	public static function failed_parts_of( ?JobItem $item ): array {
		$parts = null === $item || JobItem::FAILED !== $item->status ? null : ( $item->error['details']['parts'] ?? null );

		return is_array( $parts ) ? array_values( array_map( 'strval', $parts ) ) : array();
	}

	/**
	 * Words of the items that finished since a time: the words translation
	 * runs translated, counted as Activity counts a run's words (done, kept
	 * for a decision and pending updates, `JobItem::TRANSLATED`).
	 *
	 * @param string $since Time (UTC, MySQL format).
	 * @return int
	 */
	public function words_done_since( string $since ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sums SiteChorus's own job items table for the Overview.
		$words = $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT COALESCE(SUM(words), 0) FROM %i WHERE status IN (%s, %s, %s) AND updated_at >= %s', $this->name(), ...array_merge( JobItem::TRANSLATED, array( $since ) ) ) ) );

		return (int) $words;
	}

	/**
	 * Change columns of an item.
	 *
	 * @param string              $item_id Item ULID.
	 * @param array<string,mixed> $columns Columns; `plan`, `chunks`, `received` and `error` as arrays.
	 * @return bool Whether the database answered.
	 */
	public function update( string $item_id, array $columns ): bool {
		if ( array_key_exists( 'plan', $columns ) ) {
			$columns['plan'] = is_array( $columns['plan'] ) && array() !== $columns['plan'] ? BaselinesTable::pack( $columns['plan'] ) : null;
		}

		if ( array_key_exists( 'received', $columns ) ) {
			$columns['received'] = is_array( $columns['received'] ) && array() !== $columns['received'] ? BaselinesTable::pack( $columns['received'] ) : null;
		}

		if ( array_key_exists( 'chunks', $columns ) ) {
			$columns['chunks'] = is_array( $columns['chunks'] ) && array() !== $columns['chunks'] ? wp_json_encode( $columns['chunks'] ) : null;
		}

		if ( array_key_exists( 'error', $columns ) ) {
			$columns['error'] = is_array( $columns['error'] ) ? wp_json_encode( $columns['error'] ) : null;
		}

		$columns['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own job items table.
		return false !== $this->db->update( $this->name(), $columns, array( 'item_id' => $item_id ) );
	}

	/**
	 * Stop every item of a job that has not started.
	 *
	 * @param string $job_id Job ULID.
	 * @return int Items stopped.
	 */
	public function cancel_waiting( string $job_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own job items table in one statement.
		$changed = $this->db->query( (string) $this->db->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE job_id = %s AND status = %s', $this->name(), JobItem::CANCELLED, gmdate( 'Y-m-d H:i:s' ), $job_id, JobItem::WAITING ) );

		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Let every waiting item of a job start over: no attempt counted, no
	 * time to wait for and no note of an earlier attempt.
	 *
	 * @param string $job_id Job ULID.
	 */
	public function restart_waiting( string $job_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own job items table in one statement.
		$this->db->query( (string) $this->db->prepare( "UPDATE %i SET attempts = 0, not_before = NULL, note = '', updated_at = %s WHERE job_id = %s AND status = %s", $this->name(), gmdate( 'Y-m-d H:i:s' ), $job_id, JobItem::WAITING ) );
	}

	/**
	 * The latest texts a failed or stopped item received from a source for a
	 * source object and edition and never applied, so a later run reuses
	 * them instead of paying again.
	 *
	 * With `$fits`, the latest of those whose run's options fit, such as
	 * UnSpar's quality: texts of a lower quality never fill a run at a
	 * higher one.
	 *
	 * With `$target`, only texts that were for that translation: a new
	 * translation (0) takes only those of a failed creation, never those an
	 * update received for a version that has gone since, and an update
	 * takes only those received for the same translation.
	 *
	 * @param int           $source_post Source object ID.
	 * @param string        $edition     Edition.
	 * @param string        $jobs        Full name of the jobs table.
	 * @param string        $source      Translation source ID.
	 * @param string        $object_kind `post` or `term`.
	 * @param string|null   $job_id      Only the failed items of this run (a retry that translates again), null for any run.
	 * @param callable|null $fits        Whether the options of the run that received them fit, null for any.
	 * @phpstan-param (callable(array<string,string>): bool)|null $fits
	 * @param int|null      $target      The translation they are for, 0 for a new one; null for any.
	 * @return array<string,array{hash:string,text:string,fingerprint:string,received_at:string}>
	 */
	public function unapplied_texts( int $source_post, string $edition, string $jobs, string $source, string $object_kind = ObjectRef::POST, ?string $job_id = null, ?callable $fits = null, ?int $target = null ): array {
		// The latest few are enough: one page and language has few failed items with texts.
		$limit = null === $fits && null === $target ? 1 : 10;

		if ( null === $job_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job tables.
			$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT i.received, i.action, i.target_post, j.estimate FROM %i AS i INNER JOIN %i AS j ON j.job_id = i.job_id WHERE i.object_kind = %s AND i.source_post = %d AND i.edition = %s AND i.status IN (%s, %s) AND i.received IS NOT NULL AND j.source = %s ORDER BY i.id DESC LIMIT %d', $this->name(), $jobs, $object_kind, $source_post, $edition, JobItem::FAILED, JobItem::CANCELLED, $source, $limit ), ARRAY_A ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own job tables.
			$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT i.received, i.action, i.target_post, j.estimate FROM %i AS i INNER JOIN %i AS j ON j.job_id = i.job_id WHERE i.job_id = %s AND i.object_kind = %s AND i.source_post = %d AND i.edition = %s AND i.status = %s AND i.received IS NOT NULL AND j.source = %s ORDER BY i.id DESC LIMIT %d', $this->name(), $jobs, $job_id, $object_kind, $source_post, $edition, JobItem::FAILED, $source, $limit ), ARRAY_A ) );
		}

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( null !== $target && ( 0 === $target ? JobItem::ACTION_CREATE !== ( $row['action'] ?? '' ) : (int) ( $row['target_post'] ?? 0 ) !== $target ) ) {
				continue;
			}

			if ( null !== $fits ) {
				$estimate = json_decode( (string) ( $row['estimate'] ?? '' ), true );
				$options  = is_array( $estimate ) && is_array( $estimate['remote']['options'] ?? null ) ? array_map( 'strval', $estimate['remote']['options'] ) : array();

				if ( ! $fits( $options ) ) {
					continue;
				}
			}

			return is_string( $row['received'] ?? null ) ? self::received( BaselinesTable::unpack( $row['received'] ) ) : array();
		}

		return array();
	}

	/**
	 * Remove every item of a job.
	 *
	 * @param string $job_id Job ULID.
	 */
	public function delete_for_job( string $job_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own job items table.
		$this->db->delete( $this->name(), array( 'job_id' => $job_id ), array( '%s' ) );
	}

	/**
	 * Run a query without printing a database error into a page.
	 *
	 * @template T
	 * @param callable():T $query Query.
	 * @return T
	 */
	private function quietly( callable $query ): mixed {
		$suppressed = $this->db->suppress_errors( true );

		try {
			return $query();
		} finally {
			$this->db->suppress_errors( $suppressed );
		}
	}

	/**
	 * An item from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return JobItem
	 */
	private static function item( array $row ): JobItem {
		$chunks = is_string( $row['chunks'] ?? null ) ? json_decode( $row['chunks'], true ) : null;
		$error  = is_string( $row['error'] ?? null ) ? json_decode( $row['error'], true ) : null;
		$clean  = array();

		foreach ( is_array( $chunks ) ? $chunks : array() as $chunk ) {
			if ( is_array( $chunk ) && is_array( $chunk['keys'] ?? null ) ) {
				$rejected = array();

				foreach ( is_array( $chunk['rejected'] ?? null ) ? $chunk['rejected'] : array() as $entry ) {
					if ( is_array( $entry ) && is_string( $entry['key'] ?? null ) && is_string( $entry['hash'] ?? null ) ) {
						$rejected[] = array(
							'key'     => $entry['key'],
							'hash'    => $entry['hash'],
							'code'    => (string) ( $entry['code'] ?? '' ),
							'message' => (string) ( $entry['message'] ?? '' ),
						);
					}
				}

				$clean[] = array(
					'keys'        => array_values( array_map( 'strval', $chunk['keys'] ) ),
					'amount'      => (int) ( $chunk['amount'] ?? 0 ),
					'state'       => (string) ( $chunk['state'] ?? '' ),
					'rejected'    => $rejected,
					'request'     => (string) ( $chunk['request'] ?? '' ),
					// The instructions the request gave with the item's parts (`Sync\InstructionsFingerprint`), which its texts carry.
					'fingerprint' => (string) ( $chunk['fingerprint'] ?? '' ),
				);
			}//end if
		}//end foreach

		return new JobItem(
			(string) $row['item_id'],
			(string) $row['job_id'],
			(int) $row['source_post'],
			(string) $row['edition'],
			(int) $row['target_post'],
			(string) $row['action'],
			(string) $row['status'],
			(string) $row['source_fingerprint'],
			is_string( $row['plan'] ?? null ) ? BaselinesTable::unpack( $row['plan'] ) : array(),
			(int) $row['words'],
			(int) $row['segments'],
			(int) $row['kept'],
			(int) $row['reserved'],
			(int) $row['spent'],
			$clean,
			is_string( $row['received'] ?? null ) ? self::received( BaselinesTable::unpack( $row['received'] ) ) : array(),
			(int) $row['attempts'],
			null === $row['not_before'] ? null : (string) $row['not_before'],
			(int) $row['parts_updated'],
			(int) $row['parts_kept'],
			is_array( $error ) && is_string( $error['code'] ?? null ) ? array(
				'code'    => $error['code'],
				'message' => (string) ( $error['message'] ?? '' ),
				'details' => is_array( $error['details'] ?? null ) ? $error['details'] : array(),
			) : null,
			(string) ( $row['note'] ?? '' ),
			(string) $row['created_at'],
			(string) $row['updated_at'],
			is_string( $row['object_kind'] ?? null ) && '' !== $row['object_kind'] ? $row['object_kind'] : ObjectRef::POST
		);
	}

	/**
	 * Received texts from stored data: each with the hash of the part it
	 * translates, the text, the fingerprint of the instructions it was made
	 * with and the time it arrived (both empty for a text stored before
	 * they were kept).
	 *
	 * @param array<mixed> $data Stored data.
	 * @return array<string,array{hash:string,text:string,fingerprint:string,received_at:string}>
	 */
	private static function received( array $data ): array {
		$texts = array();

		foreach ( $data as $key => $entry ) {
			if ( is_array( $entry ) && is_string( $entry['hash'] ?? null ) && is_string( $entry['text'] ?? null ) ) {
				$texts[ (string) $key ] = array(
					'hash'        => $entry['hash'],
					'text'        => $entry['text'],
					'fingerprint' => is_string( $entry['fingerprint'] ?? null ) ? $entry['fingerprint'] : '',
					'received_at' => is_string( $entry['received_at'] ?? null ) ? $entry['received_at'] : '',
				);
			}
		}

		return $texts;
	}
}
