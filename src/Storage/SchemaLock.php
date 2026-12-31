<?php
/**
 * Lock that lets one request at a time run migrations.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use wpdb;

/**
 * An option row inserted atomically acts as the lock, so two requests can
 * never both hold it. A lock older than its time limit counts as abandoned
 * (for example after a fatal error) and can be taken over.
 */
final class SchemaLock {

	public const OPTION = 'sitechorus_schema_lock';

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Seconds after which a held lock counts as abandoned.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Value written by this instance while it holds the lock.
	 *
	 * @var string|null
	 */
	private ?string $held = null;

	/**
	 * Create the lock.
	 *
	 * @param int       $timeout Seconds after which a lock counts as abandoned.
	 * @param wpdb|null $db      Database connection, the global one by default.
	 */
	public function __construct( int $timeout = 900, ?wpdb $db = null ) {
		global $wpdb;

		$this->timeout = $timeout;
		$this->db      = $db ?? $wpdb;
	}

	/**
	 * Try to take the lock without waiting.
	 *
	 * @return bool Whether this instance now holds the lock.
	 */
	public function acquire(): bool {
		if ( null !== $this->held ) {
			return true;
		}

		$now   = time();
		$value = $now . '|' . bin2hex( random_bytes( 8 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- An atomic insert is the lock; the options API cannot express it.
		$inserted = $this->db->query(
			$this->db->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$this->db->options,
				self::OPTION,
				$value,
				'off'
			)
		);

		if ( 1 === $inserted ) {
			$this->held = $value;
			return true;
		}

		$current = $this->current_value();

		if ( null === $current || (int) strtok( $current, '|' ) > $now - $this->timeout ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the lock row; only one request can win it.
		$taken = $this->db->query(
			$this->db->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
				$this->db->options,
				$value,
				self::OPTION,
				$current
			)
		);

		if ( 1 === $taken ) {
			$this->held = $value;
			return true;
		}

		return false;
	}

	/**
	 * Give the lock back if this instance holds it.
	 */
	public function release(): void {
		if ( null === $this->held ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes only the row this instance wrote.
		$this->db->query(
			$this->db->prepare(
				'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
				$this->db->options,
				self::OPTION,
				$this->held
			)
		);

		$this->held = null;
	}

	/**
	 * Whether any request holds the lock right now.
	 *
	 * @return bool
	 */
	public function is_held(): bool {
		return null !== $this->current_value();
	}

	/**
	 * Read the lock row directly, bypassing the options cache.
	 *
	 * @return string|null
	 */
	private function current_value(): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock must be read fresh from the database.
		$value = $this->db->get_var(
			$this->db->prepare(
				'SELECT option_value FROM %i WHERE option_name = %s',
				$this->db->options,
				self::OPTION
			)
		);

		return is_string( $value ) ? $value : null;
	}
}
