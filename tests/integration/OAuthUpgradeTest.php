<?php
/**
 * Upgrading a site to the OAuth tables.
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

final class OAuthUpgradeTest extends UpgradeTestCase {

	public function test_an_active_site_gets_the_oauth_tables_and_the_daily_cleanup(): void {
		global $wpdb;

		$this->start_at_schema_version( 2 );

		foreach ( array( 'oauth_clients', 'oauth_codes', 'oauth_connections', 'oauth_tokens' ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_{$suffix}" );
		}
		wp_clear_scheduled_hook( ScheduledEvents::PRUNE_OAUTH );

		$seed     = $this->seed_existing_site();
		$editions = ( new EditionRegistry() )->document()->to_array();
		$activity = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_activity" );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );

		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertSame(
			array( 'id', 'token_hash', 'kind', 'connection_id', 'user_id', 'client_id', 'scopes', 'created_at', 'expires_at', 'rotated_at', 'last_used_at', 'last_used_ip', 'last_used_user_agent' ),
			$this->columns( $wpdb->prefix . 'sitechorus_oauth_tokens' )
		);
		$this->assertContains( 'code_hash', $this->columns( $wpdb->prefix . 'sitechorus_oauth_codes' ) );
		$this->assertContains( 'user_code_hash', $this->columns( $wpdb->prefix . 'sitechorus_oauth_codes' ) );
		$this->assertContains( 'connection_id', $this->columns( $wpdb->prefix . 'sitechorus_oauth_connections' ) );
		$this->assertContains( 'redirect_uris', $this->columns( $wpdb->prefix . 'sitechorus_oauth_clients' ) );
		$this->assertNotFalse( wp_next_scheduled( ScheduledEvents::PRUNE_OAUTH ) );

		$this->assert_existing_site_intact( $seed );
		$this->assertSame( $editions, ( new EditionRegistry() )->document()->to_array() );
		$this->assertSame( $activity, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_activity" ) );
		$this->assertTrue( $this->table_exists( $wpdb->prefix . 'sitechorus_idempotency' ) );
	}
}
