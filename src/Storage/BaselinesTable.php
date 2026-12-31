<?php
/**
 * The baselines table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Sync\Baseline;
use SiteChorus\Sync\BaselineEntry;
use SiteChorus\Sync\KnownMarkup;
use wpdb;

/**
 * `sitechorus_baselines`: what each tracked translation was made from. The
 * entries (or a pending update's plan and texts) are stored as JSON,
 * compressed when large. Each record keeps its current baseline, the
 * previous one and a pending update; older ones are removed by the daily
 * cleanup.
 */
final class BaselinesTable {

	public const SUFFIX = 'baselines';

	/**
	 * Stored data larger than this is compressed.
	 */
	public const COMPRESS_FROM = 8192;

	/**
	 * Marks compressed data.
	 */
	private const COMPRESSED = 'gz:';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
baseline_id varchar(26) NOT NULL,
record_id bigint(20) unsigned NOT NULL,
state varchar(10) NOT NULL DEFAULT '',
format varchar(20) NOT NULL DEFAULT '',
data longtext NOT NULL,
source_fingerprint varchar(80) NOT NULL DEFAULT '',
target_fingerprint varchar(80) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
created_by bigint(20) unsigned NOT NULL DEFAULT 0,
created_channel varchar(10) NOT NULL DEFAULT '',
created_source varchar(40) NOT NULL DEFAULT '',
job_item varchar(64) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY baseline_id (baseline_id),
KEY record_state (record_id,state)";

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
	 * Run a query without printing a database error into a page, for example
	 * while the table is missing because an upgrade has not run yet.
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
	 * Full table name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::SUFFIX;
	}

	/**
	 * Whether a person made any of the translations on record
	 * (`created_by`), which stays when their personal data is erased.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_creator( int $user_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own baselines table once per erasure.
		return null !== $this->quietly( fn () => $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE created_by = %d LIMIT 1', $this->name(), $user_id ) ) );
	}

	/**
	 * A baseline by ID.
	 *
	 * @param string $baseline_id Baseline ID.
	 * @return Baseline|null
	 */
	public function find( string $baseline_id ): ?Baseline {
		if ( '' === $baseline_id ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own baselines table.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE baseline_id = %s', $this->name(), $baseline_id ), ARRAY_A ) );

		return is_array( $row ) ? self::baseline( $row ) : null;
	}

	/**
	 * Baselines of records in one state, by record ID, in one query.
	 *
	 * @param int[]  $record_ids Record IDs.
	 * @param string $state      State.
	 * @phpstan-param list<int> $record_ids
	 * @return array<int,Baseline>
	 */
	public function for_records( array $record_ids, string $state ): array {
		$record_ids = array_values( array_unique( array_filter( array_map( 'intval', $record_ids ) ) ) );

		if ( array() === $record_ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own baselines table.
		$rows      = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE state = %s AND record_id IN (' . implode( ', ', array_fill( 0, count( $record_ids ), '%d' ) ) . ') ORDER BY id', $this->name(), $state, ...$record_ids ), ARRAY_A ) );
		$baselines = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$baseline                          = self::baseline( $row );
			$baselines[ $baseline->record_id ] = $baseline;
		}

		return $baselines;
	}

	/**
	 * The pending update of a record.
	 *
	 * @param int $record_id Record ID.
	 * @return Baseline|null
	 */
	public function pending( int $record_id ): ?Baseline {
		return $this->for_records( array( $record_id ), Baseline::PENDING )[ $record_id ] ?? null;
	}

	/**
	 * Whether a baseline or pending update carries a job item as its
	 * receipt: the item's work was applied.
	 *
	 * @param string $job_item Job item ULID.
	 * @return bool
	 */
	public function has_receipt( string $job_item ): bool {
		if ( '' === $job_item ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recovery of an interrupted run; must read the current table.
		$found = $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE job_item = %s LIMIT 1', $this->name(), $job_item ) );

		return null !== $found;
	}

	/**
	 * Store a new current baseline; the one it replaces becomes the previous one.
	 *
	 * @param Baseline $baseline Baseline in state `current`.
	 */
	public function add_current( Baseline $baseline ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own baselines table.
		$this->db->update(
			$this->name(),
			array( 'state' => Baseline::PREVIOUS ),
			array(
				'record_id' => $baseline->record_id,
				'state'     => Baseline::CURRENT,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);

		$this->insert( $baseline );
	}

	/**
	 * Store a pending update, replacing an older one.
	 *
	 * @param Baseline $pending Baseline in state `pending`.
	 */
	public function replace_pending( Baseline $pending ): void {
		$this->delete_pending( $pending->record_id );
		$this->insert( $pending );
	}

	/**
	 * Drop a record's pending update.
	 *
	 * @param int $record_id Record ID.
	 */
	public function delete_pending( int $record_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own baselines table.
		$this->db->delete(
			$this->name(),
			array(
				'record_id' => $record_id,
				'state'     => Baseline::PENDING,
			),
			array( '%d', '%s' )
		);
	}

	/**
	 * Drop every baseline of a record.
	 *
	 * @param int $record_id Record ID.
	 */
	public function delete_for_record( int $record_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own baselines table.
		$this->db->delete( $this->name(), array( 'record_id' => $record_id ), array( '%d' ) );
	}

	/**
	 * Remove baselines retention no longer keeps: per record, everything but
	 * the current baseline, the newest previous one and a pending update, and
	 * every baseline whose record is gone.
	 *
	 * @param string $records Full name of the records table.
	 * @return int Rows removed.
	 */
	public function prune( string $records ): int {
		$table = $this->name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily cleanup of SiteChorus's own baselines table.
		$old = (int) $this->db->query(
			(string) $this->db->prepare(
				'DELETE b FROM %i AS b INNER JOIN (SELECT record_id, MAX(id) AS keep_id FROM %i WHERE state = %s GROUP BY record_id) AS k ON k.record_id = b.record_id WHERE b.state = %s AND b.id < k.keep_id',
				$table,
				$table,
				Baseline::PREVIOUS,
				Baseline::PREVIOUS
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily cleanup of SiteChorus's own baselines table.
		$orphans = (int) $this->db->query(
			(string) $this->db->prepare( 'DELETE b FROM %i AS b LEFT JOIN %i AS r ON r.id = b.record_id WHERE r.id IS NULL', $table, $records )
		);

		return $old + $orphans;
	}

	/**
	 * Remove up to `$limit` previous baselines whose record got its current
	 * baseline before a time: the copy a newer one replaced longer ago than
	 * the site keeps old change records. Current and pending baselines stay.
	 * Call it until it removes fewer than `$limit`.
	 *
	 * @param string $before UTC time, `Y-m-d H:i:s`.
	 * @param int    $limit  Most baselines removed by this call.
	 * @return int Baselines removed.
	 */
	public function prune_replaced_before( string $before, int $limit ): int {
		$table = $this->name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily cleanup of SiteChorus's own baselines table.
		$ids = $this->db->get_col(
			$this->db->prepare(
				'SELECT b.id FROM %i AS b INNER JOIN %i AS c ON c.record_id = b.record_id AND c.state = %s WHERE b.state = %s AND c.created_at < %s ORDER BY b.id LIMIT %d',
				$table,
				$table,
				Baseline::CURRENT,
				Baseline::PREVIOUS,
				$before,
				$limit
			)
		);
		$ids = array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );

		if ( array() === $ids ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = $this->db->prepare( "DELETE FROM %i WHERE id IN ($placeholders)", array_merge( array( $table ), $ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Daily cleanup of SiteChorus's own baselines table.
		$removed = $this->db->query( (string) $sql );

		return is_int( $removed ) ? $removed : 0;
	}

	/**
	 * Insert a baseline.
	 *
	 * @param Baseline $baseline Baseline.
	 */
	private function insert( Baseline $baseline ): void {
		$data = Baseline::PENDING === $baseline->state
			? $baseline->payload
			: array(
				'entries' => array_map( static fn ( BaselineEntry $entry ): array => $entry->to_array(), $baseline->entries ),
				'markup'  => $baseline->markup?->to_array(),
			);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes SiteChorus's own baselines table.
		$this->db->insert(
			$this->name(),
			array(
				'baseline_id'        => $baseline->id,
				'record_id'          => $baseline->record_id,
				'state'              => $baseline->state,
				'format'             => $baseline->format,
				'data'               => self::pack( $data ),
				'source_fingerprint' => $baseline->source_fingerprint,
				'target_fingerprint' => $baseline->target_fingerprint,
				'created_at'         => $baseline->created_at,
				'created_by'         => $baseline->created_by,
				'created_channel'    => $baseline->channel,
				'created_source'     => $baseline->source,
				'job_item'           => $baseline->job_item,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Data as stored: JSON, compressed and base64-encoded when large.
	 *
	 * @param array<string,mixed> $data Data.
	 * @return string
	 */
	public static function pack( array $data ): string {
		$json = (string) wp_json_encode( $data );

		if ( strlen( $json ) < self::COMPRESS_FROM || ! function_exists( 'gzcompress' ) ) {
			return $json;
		}

		$compressed = gzcompress( $json, 6 );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores compressed baseline data as text, not to hide code.
		return false === $compressed ? $json : self::COMPRESSED . base64_encode( $compressed );
	}

	/**
	 * Stored data back as an array.
	 *
	 * @param string $stored Stored data.
	 * @return array<string,mixed>
	 */
	public static function unpack( string $stored ): array {
		if ( str_starts_with( $stored, self::COMPRESSED ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads compressed baseline data stored by pack().
			$binary = base64_decode( substr( $stored, strlen( self::COMPRESSED ) ), true );
			$json   = false === $binary || ! function_exists( 'gzuncompress' ) ? false : gzuncompress( $binary );
			$stored = false === $json ? '' : $json;
		}

		$data = json_decode( $stored, true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * A baseline from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return Baseline
	 */
	private static function baseline( array $row ): Baseline {
		$state   = (string) $row['state'];
		$data    = self::unpack( (string) $row['data'] );
		$entries = array();

		if ( Baseline::PENDING !== $state && is_array( $data['entries'] ?? null ) ) {
			foreach ( $data['entries'] as $entry ) {
				if ( is_array( $entry ) ) {
					$entries[] = BaselineEntry::from_array( $entry );
				}
			}
		}

		return new Baseline(
			(string) $row['baseline_id'],
			(int) $row['record_id'],
			$state,
			(string) $row['format'],
			$entries,
			(string) $row['source_fingerprint'],
			(string) $row['target_fingerprint'],
			(string) $row['created_at'],
			(int) $row['created_by'],
			(string) $row['created_channel'],
			(string) $row['created_source'],
			(string) $row['job_item'],
			Baseline::PENDING === $state ? $data : array(),
			Baseline::PENDING === $state ? null : KnownMarkup::from_array( $data['markup'] ?? null )
		);
	}
}
