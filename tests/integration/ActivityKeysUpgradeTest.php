<?php
/**
 * Upgrading a site to an activity log the erasure of personal data reads by
 * person and by action.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class ActivityKeysUpgradeTest extends UpgradeTestCase {

	public function test_an_existing_log_gets_the_keys_and_keeps_its_entries(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'sitechorus_activity';
		$this->start_at_schema_version( 14 );
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX user_id, DROP INDEX action" );
		$this->assertNotContains( 'user_id', $this->keys( $table ) );
		$this->assertNotContains( 'action', $this->keys( $table ) );

		$seed = $this->seed_existing_site();
		$this->add_entries( $table, 12 );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertSame( 15, (int) get_option( SchemaManager::VERSION_OPTION ) );
		$this->assertContains( 'user_id', $this->keys( $table ) );
		$this->assertContains( 'action', $this->keys( $table ) );
		$this->assert_existing_site_intact( $seed );
		$this->assertSame( '12', $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 'Every entry stays.' );

		// Running the step again changes nothing.
		update_option( SchemaManager::VERSION_OPTION, 14, true );
		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertSame( 2, count( array_keys( $this->keys( $table ), 'user_id', true ) ) + count( array_keys( $this->keys( $table ), 'action', true ) ), 'Each key is there once.' );
		$this->assertSame( '12', $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
	}

	public function test_a_new_site_has_the_keys_and_the_erasure_reads_along_them(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'sitechorus_activity';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		$this->start_at_schema_version( ( new SchemaManager() )->target_version() );
		$this->assertContains( 'user_id', $this->keys( $table ) );
		$this->assertContains( 'action', $this->keys( $table ) );
		$this->add_entries( $table, 40 );

		$log = new ActivityLog();

		$this->assertContains( 'action', $this->possible_keys( static fn () => $log->with_actions_of( array( 'tool_connected', 'tool_disconnected' ), 7 ) ), 'The entries with a few actions are read along the action key.' );
		$this->assertContains( 'action', $this->possible_keys( static fn () => $log->with_actions_of( array( 'run_started' ), 7, 'stopped_for' ) ) );
		$this->assertContains( 'user_id', $this->possible_keys( static fn () => $log->has_user( 7 ) ), 'Whether a person made an entry is read along the user key.' );
		$this->assertContains( 'user_id', $this->possible_keys( static fn () => $log->forget_user( 7, 100 ) ), 'Their entries are rewritten along the user key.' );
	}

	/**
	 * Entries of a few people with a few actions.
	 *
	 * @param string $table Table name.
	 * @param int    $count How many.
	 */
	private function add_entries( string $table, int $count ): void {
		global $wpdb;

		$actions = array( 'tool_connected', 'run_started', 'copied', 'settings_changed' );

		for ( $i = 1; $i <= $count; $i++ ) {
			$wpdb->insert(
				$table,
				array(
					'activity_id' => sprintf( '01JFZ6Q7M3V4X2C8K5N9R%05d', $i ),
					'created_at'  => '2026-12-01 08:00:00',
					'action'      => $actions[ $i % count( $actions ) ],
					'user_id'     => $i % 5,
					'message'     => 'Something changed.',
				)
			);
			$this->assertSame( '', $wpdb->last_error );
		}
	}

	/**
	 * The keys of a table.
	 *
	 * @param string $table Table name.
	 * @return list<string>
	 */
	private function keys( string $table ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ) );
	}

	/**
	 * The keys MySQL could use for the statement a call sends to the
	 * activity table, as EXPLAIN names them.
	 *
	 * @param callable():mixed $call Call.
	 * @return list<string>
	 */
	private function possible_keys( callable $call ): array {
		global $wpdb;

		$table     = $wpdb->prefix . 'sitechorus_activity';
		$statement = '';
		$catch     = static function ( string $query ) use ( &$statement, $table ): string {
			if ( '' === $statement && str_contains( $query, $table ) ) {
				$statement = $query;
			}

			return $query;
		};

		add_filter( 'query', $catch );
		$wpdb->query( 'START TRANSACTION' );

		try {
			$call();
		} finally {
			$wpdb->query( 'ROLLBACK' );
			remove_filter( 'query', $catch );
		}

		$this->assertNotSame( '', $statement, 'The call read the activity table.' );
		$plan = $wpdb->get_row( 'EXPLAIN ' . $statement, ARRAY_A );

		return array_values( array_filter( explode( ',', (string) ( $plan['possible_keys'] ?? '' ) ) ) );
	}
}
