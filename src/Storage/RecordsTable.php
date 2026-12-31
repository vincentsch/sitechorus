<?php
/**
 * The records table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Sync\Record;
use wpdb;

/**
 * `sitechorus_records`: one row per tracked translation, with the source it
 * tracks, its current baseline, and the cached status, outstanding work,
 * decisions, words to translate, parts that need work (`changed_parts`,
 * null for a record not compared since the count was kept) and locks, so
 * lists never compute them.
 */
final class RecordsTable {

	public const SUFFIX = 'records';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
target_id bigint(20) unsigned NOT NULL,
source_id bigint(20) unsigned NOT NULL,
edition varchar(32) NOT NULL DEFAULT '',
baseline_id varchar(26) NOT NULL DEFAULT '',
status varchar(20) NOT NULL DEFAULT '',
needs_update tinyint(1) unsigned NOT NULL DEFAULT 0,
conflicts int(10) unsigned NOT NULL DEFAULT 0,
words int(10) unsigned NOT NULL DEFAULT 0,
changed_parts int(10) unsigned NULL,
locks longtext NULL,
updated_by varchar(40) NOT NULL DEFAULT '',
source_fingerprint varchar(80) NOT NULL DEFAULT '',
target_fingerprint varchar(80) NOT NULL DEFAULT '',
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY target_id (target_id),
KEY source_id (source_id)";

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
	 * The record of a translation.
	 *
	 * @param int $target_id Translation post ID.
	 * @return Record|null
	 */
	public function for_target( int $target_id ): ?Record {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own records table; the row changes on every save.
		$row = $this->quietly( fn () => $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE target_id = %d', $this->name(), $target_id ), ARRAY_A ) );

		return is_array( $row ) ? self::record( $row ) : null;
	}

	/**
	 * Records of translations, by translation ID, in one query.
	 *
	 * @param int[] $target_ids Translation post IDs.
	 * @phpstan-param list<int> $target_ids
	 * @return array<int,Record>
	 */
	public function for_targets( array $target_ids ): array {
		$target_ids = array_values( array_unique( array_filter( array_map( 'intval', $target_ids ) ) ) );

		if ( array() === $target_ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own records table.
		$rows    = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE target_id IN (' . implode( ', ', array_fill( 0, count( $target_ids ), '%d' ) ) . ')', $this->name(), ...$target_ids ), ARRAY_A ) );
		$records = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$record                        = self::record( $row );
			$records[ $record->target_id ] = $record;
		}

		return $records;
	}

	/**
	 * Records of translations with open decisions, most recently changed first.
	 *
	 * @param int $limit Most records.
	 * @return list<Record>
	 */
	public function with_conflicts( int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own records table for the Overview.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE conflicts > 0 AND baseline_id <> %s ORDER BY updated_at DESC, id DESC LIMIT %d', $this->name(), '', $limit ), ARRAY_A ) );

		return array_map( array( self::class, 'record' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Records of the translations that track a source.
	 *
	 * @param int $source_id Source post ID.
	 * @return list<Record>
	 */
	public function tracking( int $source_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own records table.
		$rows = $this->quietly( fn () => $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE source_id = %d ORDER BY target_id', $this->name(), $source_id ), ARRAY_A ) );

		return array_map( array( self::class, 'record' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Create the record of a translation, or return the existing one.
	 *
	 * @param int    $target_id Translation post ID.
	 * @param int    $source_id Source post ID.
	 * @param string $edition   Edition ID.
	 * @return Record
	 */
	public function create( int $target_id, int $source_id, string $edition ): Record {
		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own records table; the unique key keeps one row per translation.
		$this->db->query(
			(string) $this->db->prepare(
				'INSERT IGNORE INTO %i (target_id, source_id, edition, created_at, updated_at) VALUES (%d, %d, %s, %s, %s)',
				$this->name(),
				$target_id,
				$source_id,
				$edition,
				$now,
				$now
			)
		);

		$record = $this->for_target( $target_id );

		return $record ?? new Record( 0, $target_id, $source_id, $edition, '', '', false, 0, 0, array(), '', '', '', $now, $now );
	}

	/**
	 * Store the cached state of a record.
	 *
	 * @param int              $record_id          Record ID.
	 * @param string           $status             Display status.
	 * @param bool             $needs_update       Whether work is outstanding.
	 * @param int              $conflicts          Open decisions.
	 * @param int              $words              Words that need translating.
	 * @param array<int,mixed> $locks              Locks by entry ID.
	 * @param string           $source_fingerprint Source state.
	 * @param string           $target_fingerprint Translation state.
	 * @param int|null         $changed_parts      Parts that need work (`SyncState::changed_parts()`).
	 */
	public function save_state( int $record_id, string $status, bool $needs_update, int $conflicts, int $words, array $locks, string $source_fingerprint, string $target_fingerprint, ?int $changed_parts = null ): void {
		$this->update(
			$record_id,
			array(
				'status'             => $status,
				'needs_update'       => $needs_update ? 1 : 0,
				'conflicts'          => $conflicts,
				'words'              => $words,
				'changed_parts'      => $changed_parts,
				'locks'              => array() === $locks ? null : wp_json_encode( $locks ),
				'source_fingerprint' => $source_fingerprint,
				'target_fingerprint' => $target_fingerprint,
			)
		);
	}

	/**
	 * Point a record at a new current baseline.
	 *
	 * @param int              $record_id   Record ID.
	 * @param string           $baseline_id Baseline ID.
	 * @param string           $updated_by  Translation source that wrote it.
	 * @param array<int,mixed> $locks       Locks carried to the new baseline.
	 */
	public function set_baseline( int $record_id, string $baseline_id, string $updated_by, array $locks ): void {
		$this->update(
			$record_id,
			array(
				'baseline_id'        => $baseline_id,
				'updated_by'         => $updated_by,
				'locks'              => array() === $locks ? null : wp_json_encode( $locks ),
				'source_fingerprint' => '',
				'target_fingerprint' => '',
			)
		);
	}

	/**
	 * Make a record track another source. Its baseline described the old
	 * source, so it is dropped: the translation becomes Not checked yet.
	 *
	 * @param int $record_id Record ID.
	 * @param int $source_id New source post ID.
	 */
	public function retarget( int $record_id, int $source_id ): void {
		$this->update(
			$record_id,
			array(
				'source_id'          => $source_id,
				'baseline_id'        => '',
				'needs_update'       => 0,
				'conflicts'          => 0,
				'words'              => 0,
				'changed_parts'      => null,
				'locks'              => null,
				'source_fingerprint' => '',
				'target_fingerprint' => '',
			)
		);
	}

	/**
	 * Remove a record.
	 *
	 * @param int $record_id Record ID.
	 */
	public function delete( int $record_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own records table.
		$this->db->delete( $this->name(), array( 'id' => $record_id ), array( '%d' ) );
	}

	/**
	 * Update columns of a record.
	 *
	 * @param int                 $record_id Record ID.
	 * @param array<string,mixed> $columns   Columns.
	 */
	private function update( int $record_id, array $columns ): void {
		$columns['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own records table.
		$this->db->update( $this->name(), $columns, array( 'id' => $record_id ) );
	}

	/**
	 * A record from a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return Record
	 */
	private static function record( array $row ): Record {
		$locks = is_string( $row['locks'] ?? null ) ? json_decode( $row['locks'], true ) : null;
		$clean = array();

		foreach ( is_array( $locks ) ? $locks : array() as $id => $lock ) {
			if ( is_array( $lock ) && is_string( $lock['kind'] ?? null ) ) {
				$clean[ (int) $id ] = array(
					'kind' => $lock['kind'],
					'key'  => is_string( $lock['key'] ?? null ) ? $lock['key'] : '',
					'at'   => is_string( $lock['at'] ?? null ) ? $lock['at'] : '',
				);
			}
		}

		return new Record(
			(int) $row['id'],
			(int) $row['target_id'],
			(int) $row['source_id'],
			(string) $row['edition'],
			(string) $row['baseline_id'],
			(string) $row['status'],
			(bool) (int) $row['needs_update'],
			(int) $row['conflicts'],
			(int) $row['words'],
			$clean,
			(string) $row['updated_by'],
			(string) $row['source_fingerprint'],
			(string) $row['target_fingerprint'],
			(string) $row['created_at'],
			(string) $row['updated_at'],
			is_numeric( $row['changed_parts'] ?? null ) ? (int) $row['changed_parts'] : null
		);
	}
}
