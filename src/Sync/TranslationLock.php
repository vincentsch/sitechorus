<?php
/**
 * A database lock per translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use wpdb;

/**
 * Serialises writes to one translation with a MySQL named lock, named after
 * the site and the translation's ID, so two updates of the same
 * translation never run at once. A competing writer waits a few seconds at
 * most and then gives up.
 */
final class TranslationLock {

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the lock.
	 *
	 * @param wpdb|null $db   Database connection.
	 * @param int       $wait Seconds to wait for a lock another request holds.
	 */
	public function __construct( ?wpdb $db = null, private readonly int $wait = 3 ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Take the lock of a translation.
	 *
	 * @param int $target_id Translation post ID.
	 * @return bool Whether the lock was taken.
	 */
	public function acquire( int $target_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name( $target_id ), $this->wait ) );
	}

	/**
	 * Give the lock back.
	 *
	 * @param int $target_id Translation post ID.
	 */
	public function release( int $target_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		$this->db->query( (string) $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name( $target_id ) ) );
	}

	/**
	 * The lock's name: the site (database and table prefix) and the
	 * translation, within MySQL's 64 characters.
	 *
	 * @param int $target_id Translation post ID.
	 * @return string
	 */
	public function name( int $target_id ): string {
		$site = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		return 'sitechorus_sync_' . substr( md5( $site . '|' . $this->db->prefix ), 0, 16 ) . '_' . $target_id;
	}
}
