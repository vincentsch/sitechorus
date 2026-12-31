<?php
/**
 * Schema versions, migrations and table repair.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use RuntimeException;
use Throwable;
use wpdb;

/**
 * Keeps the site's SiteChorus tables at the schema version the code expects.
 *
 * The stored version is a small autoloaded option, so checking it costs no
 * query. Migrations run one request at a time under a lock. A failed
 * migration is recorded and not retried automatically until the code's
 * target version changes or someone retries on purpose (reactivation).
 */
final class SchemaManager {

	public const VERSION_OPTION = 'sitechorus_schema_version';
	public const FAILURE_OPTION = 'sitechorus_schema_failure';
	public const TABLE_PREFIX   = 'sitechorus_';

	/**
	 * Migrations ordered by version.
	 *
	 * @var list<Migration>
	 */
	private array $migrations;

	/**
	 * Migration lock.
	 *
	 * @var SchemaLock
	 */
	private SchemaLock $lock;

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Columns of SiteChorus's tables as this request read them, by full
	 * table name. Changing a table forgets them.
	 *
	 * @var array<string,list<string>>
	 */
	private static array $columns = array();

	/**
	 * Create the schema manager.
	 *
	 * @param list<Migration>|null $migrations Migrations, the shipped list by default.
	 * @param SchemaLock|null      $lock       Migration lock.
	 * @param wpdb|null            $db         Database connection, the global one by default.
	 */
	public function __construct( ?array $migrations = null, ?SchemaLock $lock = null, ?wpdb $db = null ) {
		global $wpdb;

		$migrations = $migrations ?? Migrations::all();
		usort(
			$migrations,
			static fn ( Migration $a, Migration $b ): int => $a->version() <=> $b->version()
		);

		$this->migrations = $migrations;
		$this->db         = $db ?? $wpdb;
		$this->lock       = $lock ?? new SchemaLock( 900, $this->db );
	}

	/**
	 * Schema version the code expects.
	 *
	 * @return int
	 */
	public function target_version(): int {
		$last = end( $this->migrations );

		return false === $last ? 0 : $last->version();
	}

	/**
	 * Schema version stored for this site, or null when SiteChorus never set up its schema here.
	 *
	 * @return int|null
	 */
	public function stored_version(): ?int {
		$stored = get_option( self::VERSION_OPTION, null );

		return is_numeric( $stored ) ? (int) $stored : null;
	}

	/**
	 * Cheap check whether migrations are pending. Reads one autoloaded option.
	 *
	 * @return bool
	 */
	public function needs_upgrade(): bool {
		$stored = $this->stored_version();

		return null === $stored || $stored < $this->target_version();
	}

	/**
	 * Apply every pending migration in order, each followed by its setup.
	 * Each migration creates or changes its tables to their latest
	 * definition, so a table a later migration changes is never first
	 * created in an older shape.
	 *
	 * @param bool $retry_after_failure Run even if an earlier attempt failed (activation does this).
	 * @return UpgradeStatus
	 */
	public function upgrade( bool $retry_after_failure = false ): UpgradeStatus {
		if ( ! $this->needs_upgrade() ) {
			return UpgradeStatus::Current;
		}

		if ( ! $retry_after_failure && $this->is_paused_by_failure() ) {
			return UpgradeStatus::Paused;
		}

		if ( ! $this->lock->acquire() ) {
			return UpgradeStatus::Locked;
		}

		try {
			return $this->apply_pending();
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * The recorded failure of the last attempt, if any.
	 *
	 * @return array{target:int,version:int,message:string,failed_at:int}|null
	 */
	public function failure(): ?array {
		$failure = get_option( self::FAILURE_OPTION, null );

		if ( ! is_array( $failure ) || ! isset( $failure['target'], $failure['version'], $failure['message'], $failure['failed_at'] ) ) {
			return null;
		}

		return array(
			'target'    => (int) $failure['target'],
			'version'   => (int) $failure['version'],
			'message'   => (string) $failure['message'],
			'failed_at' => (int) $failure['failed_at'],
		);
	}

	/**
	 * Recreate tables of already applied migrations that have gone missing.
	 *
	 * @return list<string> Full names of the tables that were recreated.
	 */
	public function repair(): array {
		$stored = $this->stored_version();

		if ( null === $stored ) {
			return array();
		}

		$expected = $this->table_definitions( $stored );

		if ( array() === $expected ) {
			return array();
		}

		$missing = array_diff_key( $expected, array_flip( $this->existing_suffixes() ) );

		if ( array() === $missing || ! $this->lock->acquire() ) {
			return array();
		}

		try {
			$this->create_tables( $missing );
		} catch ( Throwable $error ) {
			return array();
		} finally {
			$this->lock->release();
		}

		return array_values(
			array_map( fn ( string $suffix ): string => $this->table_name( $suffix ), array_keys( $missing ) )
		);
	}

	/**
	 * Full table names of every table any migration creates, for uninstall.
	 *
	 * @return list<string>
	 */
	public function all_table_names(): array {
		return array_values(
			array_map(
				fn ( string $suffix ): string => $this->table_name( $suffix ),
				array_keys( $this->table_definitions( PHP_INT_MAX ) )
			)
		);
	}

	/**
	 * Whether a SiteChorus table has a column, read once per request and
	 * table. A column a migration adds is missing until that migration has
	 * run, for example while an upgrade that failed waits to be tried
	 * again, or while another request still holds the upgrade's lock.
	 *
	 * @param string $suffix Table name suffix, for example `jobs`.
	 * @param string $column Column.
	 * @return bool
	 */
	public function has_column( string $suffix, string $column ): bool {
		$table = $this->table_name( $suffix );

		if ( ! isset( self::$columns[ $table ] ) ) {
			$suppressed = $this->db->suppress_errors( true );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once per request; a missing table must not end up in the page.
			self::$columns[ $table ] = array_values( array_map( 'strtolower', array_map( 'strval', $this->db->get_col( $this->db->prepare( 'SHOW COLUMNS FROM %i', $table ) ) ) ) );

			$this->db->suppress_errors( $suppressed );
		}

		return in_array( strtolower( $column ), self::$columns[ $table ], true );
	}

	/**
	 * Full name of a SiteChorus table for the current site.
	 *
	 * @param string $suffix Table name suffix, for example `index`.
	 * @return string
	 */
	public function table_name( string $suffix ): string {
		return $this->db->prefix . self::TABLE_PREFIX . $suffix;
	}

	/**
	 * Run pending migrations. The caller holds the lock.
	 *
	 * @return UpgradeStatus
	 */
	private function apply_pending(): UpgradeStatus {
		// Another request may have finished the upgrade while this one waited.
		$stored = $this->fresh_stored_version();

		if ( null !== $stored && $stored >= $this->target_version() ) {
			$this->remember_version( $stored );
			return UpgradeStatus::Current;
		}

		// A table changed by a later migration goes straight to its latest
		// definition: a later definition repeats the whole table, and an older
		// one would make dbDelta try to add keys the table already has in
		// their newer form.
		$latest = $this->table_definitions( $this->target_version() );

		foreach ( $this->migrations as $migration ) {
			if ( null !== $stored && $migration->version() <= $stored ) {
				continue;
			}

			try {
				$this->create_tables( array_intersect_key( $latest, $migration->tables() ) );
				$migration->setup();
			} catch ( Throwable $error ) {
				$this->record_failure( $migration->version(), $error );
				return UpgradeStatus::Failed;
			}

			$stored = $migration->version();
			$this->remember_version( $stored );
		}

		$this->remember_version( $this->target_version() );
		delete_option( self::FAILURE_OPTION );

		return UpgradeStatus::Upgraded;
	}

	/**
	 * Whether a failure recorded for the current target pauses automatic retries.
	 *
	 * @return bool
	 */
	private function is_paused_by_failure(): bool {
		$failure = $this->failure();

		return null !== $failure && $failure['target'] === $this->target_version();
	}

	/**
	 * Create or change tables with dbDelta and check that each one matches its definition afterwards.
	 *
	 * The dbDelta() result says what it meant to do, not whether it worked, so a denied
	 * or failed CREATE or ALTER is only visible in the resulting table.
	 *
	 * @param array<string,string> $tables Table suffix to dbDelta column definitions.
	 * @throws RuntimeException When a table, column or index is missing after dbDelta.
	 */
	private function create_tables( array $tables ): void {
		if ( array() === $tables ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $this->db->get_charset_collate();

		// Migrations can run during any request; a database error must not end up in the page.
		$suppressed = $this->db->suppress_errors( true );

		try {
			foreach ( $tables as $suffix => $definition ) {
				$table = $this->table_name( $suffix );
				dbDelta( "CREATE TABLE {$table} (\n" . trim( $definition ) . "\n) {$collate};" );
				$error = $this->db->last_error;

				if ( ! $this->table_exists( $table ) ) {
					throw new RuntimeException( sprintf( 'Table %s could not be created: %s', esc_html( $table ), esc_html( $error ) ) );
				}

				$missing = $this->missing_parts( $table, $definition );

				if ( array() !== $missing ) {
					throw new RuntimeException( sprintf( 'Table %s could not be changed; missing %s: %s', esc_html( $table ), esc_html( implode( ', ', $missing ) ), esc_html( $error ) ) );
				}
			}
		} finally {
			$this->db->suppress_errors( $suppressed );
			// The tables changed: read their columns again.
			self::$columns = array();
		}//end try
	}

	/**
	 * Columns and indexes of a definition that the table does not have.
	 *
	 * @param string $table      Full table name.
	 * @param string $definition dbDelta definition, one column or index per line.
	 * @return list<string> Missing parts, as `column x` or `index y`.
	 */
	private function missing_parts( string $table, string $definition ): array {
		$expected = self::parse_definition( $definition );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifies the result of dbDelta during a migration.
		$columns = array_map( 'strtolower', array_map( 'strval', $this->db->get_col( $this->db->prepare( 'SHOW COLUMNS FROM %i', $table ) ) ) );
		$indexes = array_map( 'strtolower', array_map( 'strval', $this->db->get_col( $this->db->prepare( 'SHOW INDEX FROM %i', $table ), 2 ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$missing = array();

		foreach ( array_diff( $expected['columns'], $columns ) as $column ) {
			$missing[] = 'column ' . $column;
		}

		foreach ( array_diff( $expected['indexes'], $indexes ) as $index ) {
			$missing[] = 'index ' . $index;
		}

		return $missing;
	}

	/**
	 * Column and index names in a dbDelta definition.
	 *
	 * @param string $definition dbDelta definition, one column or index per line.
	 * @return array{columns:list<string>,indexes:list<string>}
	 */
	private static function parse_definition( string $definition ): array {
		$columns = array();
		$indexes = array();

		$lines = preg_split( '/\R/', $definition );

		foreach ( false === $lines ? array() : $lines as $line ) {
			$line = trim( rtrim( trim( $line ), ',' ) );

			if ( '' === $line ) {
				continue;
			}

			if ( 1 === preg_match( '/^PRIMARY\s+KEY\b/i', $line ) ) {
				$indexes[] = 'primary';
			} elseif ( 1 === preg_match( '/^(?:UNIQUE|FULLTEXT|SPATIAL)?\s*(?:KEY|INDEX)\s+`?(\w+)`?/i', $line, $match ) ) {
				$indexes[] = strtolower( $match[1] );
			} elseif ( 1 === preg_match( '/^`?(\w+)`?\s/', $line, $match ) ) {
				$columns[] = strtolower( $match[1] );
			}
		}

		return array(
			'columns' => $columns,
			'indexes' => $indexes,
		);
	}

	/**
	 * Latest definition of each table created by migrations up to a version.
	 *
	 * @param int $up_to_version Highest migration version to include.
	 * @return array<string,string>
	 */
	private function table_definitions( int $up_to_version ): array {
		$tables = array();

		foreach ( $this->migrations as $migration ) {
			if ( $migration->version() > $up_to_version ) {
				break;
			}

			foreach ( $migration->tables() as $suffix => $definition ) {
				$tables[ $suffix ] = $definition;
			}
		}

		return $tables;
	}

	/**
	 * Suffixes of SiteChorus tables that exist for the current site.
	 *
	 * @return list<string>
	 */
	private function existing_suffixes(): array {
		$prefix = $this->db->prefix . self::TABLE_PREFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table inspection for repair, admin requests only.
		$tables = $this->db->get_col( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $prefix ) . '%' ) );

		return array_values(
			array_map(
				static fn ( $table ): string => substr( (string) $table, strlen( $prefix ) ),
				$tables
			)
		);
	}

	/**
	 * Whether a table exists. Asks for its columns, as dbDelta does, so the
	 * check also sees temporary tables (the WordPress test suite creates those).
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private function table_exists( string $table ): bool {
		$suppressed = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifies the result of dbDelta during a migration.
		$columns = $this->db->get_col( $this->db->prepare( 'SHOW COLUMNS FROM %i', $table ) );

		$this->db->suppress_errors( $suppressed );

		return array() !== $columns;
	}

	/**
	 * Read the stored version from the database, bypassing the options cache.
	 *
	 * @return int|null
	 */
	private function fresh_stored_version(): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must see writes from a request that held the lock before this one.
		$stored = $this->db->get_var(
			$this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, self::VERSION_OPTION )
		);

		return is_numeric( $stored ) ? (int) $stored : null;
	}

	/**
	 * Store a schema version.
	 *
	 * @param int $version Schema version.
	 */
	private function remember_version( int $version ): void {
		update_option( self::VERSION_OPTION, $version, true );
	}

	/**
	 * Record a failed migration so it is visible and not retried on every request.
	 *
	 * @param int       $version Version of the failed migration.
	 * @param Throwable $error   What went wrong.
	 */
	private function record_failure( int $version, Throwable $error ): void {
		update_option(
			self::FAILURE_OPTION,
			array(
				'target'    => $this->target_version(),
				'version'   => $version,
				'message'   => substr( get_class( $error ) . ': ' . $error->getMessage(), 0, 500 ),
				'failed_at' => time(),
			),
			false
		);
	}
}
