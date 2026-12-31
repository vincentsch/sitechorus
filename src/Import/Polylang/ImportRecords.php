<?php
/**
 * Stored imports.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Storage\Ulid;

/**
 * One not-autoloaded option per import, `sitechorus_import_<id>`: status,
 * source, who started it and through which channel, the content policy
 * chosen for each language (every batch plans with it), the step and
 * position it reached, progress, counts, the report it started with, the items it
 * skipped, the SiteChorus group of each Polylang group it linked, its
 * verification and, when it failed, the step and reason. Records hold IDs,
 * counts and sentences, never translated texts or secrets.
 *
 * @phpstan-type Record array<string,mixed>
 */
final class ImportRecords {

	public const OPTION_PREFIX = 'sitechorus_import_';

	public const STATUS_QUEUED             = 'queued';
	public const STATUS_RUNNING            = 'running';
	public const STATUS_VERIFYING          = 'verifying';
	public const STATUS_DONE               = 'done';
	public const STATUS_DONE_WITH_PROBLEMS = 'done_with_problems';
	public const STATUS_FAILED             = 'failed';

	/**
	 * Statuses of an import that is still working.
	 */
	public const ACTIVE = array( self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_VERIFYING );

	/**
	 * Statuses of an import that finished.
	 */
	public const FINISHED = array( self::STATUS_DONE, self::STATUS_DONE_WITH_PROBLEMS );

	/**
	 * Every status.
	 */
	public const STATUSES = array( self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_VERIFYING, self::STATUS_DONE, self::STATUS_DONE_WITH_PROBLEMS, self::STATUS_FAILED );

	/**
	 * A new record, stored.
	 *
	 * @param array{user_id:int,channel:string,client:string,connection:string} $started_by Who started it.
	 * @param array<string,mixed>                                               $report     Report it starts with.
	 * @param int                                                               $total      Objects to work through.
	 * @param bool                                                              $polylang_active Whether Polylang was active.
	 * @param array<string,string>                                              $content_policies Content policy by Polylang's language code.
	 * @return array<string,mixed>
	 */
	public function create( array $started_by, array $report, int $total, bool $polylang_active, array $content_policies = array() ): array {
		$record = array(
			'id'               => Ulid::generate()->to_string(),
			'source'           => 'polylang',
			'status'           => self::STATUS_QUEUED,
			'started_at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'finished_at'      => null,
			'started_by'       => $started_by,
			'content_policies' => $content_policies,
			'step'             => ImportRunner::STEP_PREPARE,
			'cursor'           => 0,
			'progress'         => array(
				'done'  => 0,
				'total' => $total,
			),
			'counts'           => self::empty_counts(),
			'report'           => $report,
			'skipped'          => array(),
			'groups'           => array(),
			'verification'     => array(
				'passed'   => null,
				'problems' => array(),
			),
			'error'            => null,
			'polylang_active'  => $polylang_active,
		);

		$this->save( $record );

		return $record;
	}

	/**
	 * A stored record, or null.
	 *
	 * @param string $id Import ID.
	 * @return array<string,mixed>|null
	 */
	public function find( string $id ): ?array {
		if ( 1 !== preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $id ) ) {
			return null;
		}

		wp_cache_delete( self::OPTION_PREFIX . $id, 'options' );
		$record = get_option( self::OPTION_PREFIX . $id, null );

		return is_array( $record ) && ( $record['id'] ?? null ) === $id ? $record : null;
	}

	/**
	 * IDs of every stored record.
	 *
	 * @return list<string>
	 */
	public function ids(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lists SiteChorus's own import records, which have no index of their own.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );
		$ids   = array();

		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$id = substr( (string) $name, strlen( self::OPTION_PREFIX ) );

			if ( 1 === preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $id ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Store a record.
	 *
	 * @param array<string,mixed> $record Record.
	 */
	public function save( array $record ): void {
		update_option( self::OPTION_PREFIX . (string) $record['id'], $record, false );
	}

	/**
	 * The content policies an import was started with, by Polylang's
	 * language code.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return array<string,string>
	 */
	public static function content_policies( array $record ): array {
		$policies = array();

		foreach ( is_array( $record['content_policies'] ?? null ) ? $record['content_policies'] : array() as $code => $policy ) {
			if ( is_string( $code ) && is_string( $policy ) ) {
				$policies[ $code ] = $policy;
			}
		}

		return $policies;
	}

	/**
	 * Counts of a new import.
	 *
	 * @return array<string,int>
	 */
	public static function empty_counts(): array {
		return array(
			'editions_created'   => 0,
			'editions_updated'   => 0,
			'objects_assigned'   => 0,
			'groups_linked'      => 0,
			'objects_unchanged'  => 0,
			'objects_skipped'    => 0,
			'menu_versions'      => 0,
			'menu_locations_set' => 0,
			'site_texts'         => 0,
			'site_texts_kept'    => 0,
			'strings_imported'   => 0,
			'strings_kept'       => 0,
			'strings_skipped'    => 0,
			'media_texts'        => 0,
		);
	}
}
