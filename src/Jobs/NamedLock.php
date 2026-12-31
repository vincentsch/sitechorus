<?php
/**
 * A database lock of runs.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use wpdb;

/**
 * A MySQL named lock (`GET_LOCK`) for one subject of this site: a run, so
 * two background actions never work on it at once, or a source's cap, so
 * two starts never reserve past it together.
 */
final class NamedLock {

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the lock.
	 *
	 * @param string    $kind Kind of subject: `job` or `cap`.
	 * @param int       $wait Seconds to wait for a lock another request holds.
	 * @param wpdb|null $db   Database connection.
	 */
	public function __construct( private readonly string $kind, private readonly int $wait = 3, ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Take the lock of a subject.
	 *
	 * @param string $subject Job or source ID.
	 * @return bool Whether the lock was taken.
	 */
	public function acquire( string $subject ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name( $subject ), $this->wait ) );
	}

	/**
	 * Give the lock back.
	 *
	 * @param string $subject Job or source ID.
	 */
	public function release( string $subject ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		$this->db->query( (string) $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name( $subject ) ) );
	}

	/**
	 * The lock's name: the site (database and table prefix), the kind and
	 * the subject, within MySQL's 64 characters.
	 *
	 * @param string $subject Subject.
	 * @return string
	 */
	public function name( string $subject ): string {
		$site = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		return 'sitechorus_' . $this->kind . '_' . substr( md5( $site . '|' . $this->db->prefix ), 0, 12 ) . '_' . substr( md5( $subject ), 0, 20 );
	}
}
