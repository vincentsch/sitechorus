<?php
/**
 * Schema step: run items for every kind of object, and site-building content per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use RuntimeException;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\OwnCounts;
use wpdb;

/**
 * Gives job items an object kind (`object_kind`, `post` for every existing
 * row), so a run can hold posts and terms with the same numeric ID, and
 * makes the `pair` key `(object_kind, source_post, edition)`.
 *
 * WordPress's dbDelta adds the column but never changes an existing key, so
 * the setup replaces the old `pair` key itself, checking its columns first:
 * it is safe to run again. Tables recreated later get the final shape from
 * `JobItemsTable::DEFINITION`.
 *
 * It also starts assigning the post types that became translatable by
 * default (templates, template parts, synced patterns and navigation
 * menus) to the main edition in the background.
 */
final class ContentKindsMigration implements Migration {

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the migration.
	 *
	 * @param wpdb|null $db Database connection, the global one by default.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 6;
	}

	/**
	 * Tables this migration changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			JobItemsTable::SUFFIX => JobItemsTable::DEFINITION,
		);
	}

	/**
	 * Replace the `pair` key, start the edition backfill of the new types
	 * and count the terms' own posts (objects without an edition count as
	 * the main edition's, so the backfill does not change the counts).
	 *
	 * @throws RuntimeException When the key could not be changed.
	 */
	public function setup(): void {
		$this->replace_pair_key();
		( new Backfill() )->start_for_new_types();
		( new OwnCounts() )->rebuild();
	}

	/**
	 * Make the `pair` key cover the object kind, when it does not yet.
	 *
	 * @throws RuntimeException When the key still has other columns afterwards.
	 */
	private function replace_pair_key(): void {
		$table   = ( new JobItemsTable( $this->db ) )->name();
		$current = $this->pair_columns( $table );

		if ( JobItemsTable::PAIR_COLUMNS === $current ) {
			return;
		}

		$suppressed = $this->db->suppress_errors( true );
		$error      = '';

		try {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Changes SiteChorus's own table during a migration; one statement, so the key is never missing.
			if ( array() === $current ) {
				$this->db->query( (string) $this->db->prepare( 'ALTER TABLE %i ADD INDEX pair (object_kind, source_post, edition)', $table ) );
			} else {
				$this->db->query( (string) $this->db->prepare( 'ALTER TABLE %i DROP INDEX pair, ADD INDEX pair (object_kind, source_post, edition)', $table ) );
			}
			// phpcs:enable
			$error = $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppressed );
		}

		if ( JobItemsTable::PAIR_COLUMNS !== $this->pair_columns( $table ) ) {
			throw new RuntimeException( sprintf( 'The pair key of %s could not be changed: %s', esc_html( $table ), esc_html( $error ) ) );
		}
	}

	/**
	 * Columns of the `pair` key, in order; empty when there is no such key.
	 *
	 * @param string $table Full table name.
	 * @return list<string>
	 */
	private function pair_columns( string $table ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspects SiteChorus's own table during a migration.
		$rows    = $this->db->get_results( $this->db->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'pair' ), ARRAY_A );
		$columns = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$columns[ (int) $row['Seq_in_index'] ] = strtolower( (string) $row['Column_name'] );
		}

		ksort( $columns );

		return array_values( $columns );
	}
}
