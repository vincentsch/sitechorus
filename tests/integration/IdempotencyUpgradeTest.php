<?php
/**
 * Upgrading a site from the editions schema to the idempotency table.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class IdempotencyUpgradeTest extends UpgradeTestCase {

	public function test_an_active_site_gets_the_idempotency_table_and_the_daily_cleanup(): void {
		global $wpdb;

		$this->start_at_schema_version( 1 );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_idempotency" );
		wp_clear_scheduled_hook( ScheduledEvents::PRUNE_IDEMPOTENCY_KEYS );

		$seed     = $this->seed_existing_site();
		$editions = ( new EditionRegistry() )->document()->to_array();
		$activity = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_activity" );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );

		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertTrue( $this->table_exists( $wpdb->prefix . 'sitechorus_idempotency' ) );
		$this->assertSame(
			array( 'id', 'key_hash', 'user_id', 'connection_id', 'method', 'route', 'fingerprint', 'state', 'status_code', 'response', 'created_at', 'completed_at' ),
			$this->columns( $wpdb->prefix . 'sitechorus_idempotency' )
		);
		$this->assertNotFalse( wp_next_scheduled( ScheduledEvents::PRUNE_IDEMPOTENCY_KEYS ) );

		$this->assert_existing_site_intact( $seed );
		$this->assertSame( $editions, ( new EditionRegistry() )->document()->to_array() );
		$this->assertSame( $activity, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_activity" ) );
		$this->assertTrue( $this->table_exists( $wpdb->prefix . 'sitechorus_index' ) );
	}
}
