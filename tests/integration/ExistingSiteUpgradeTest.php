<?php
/**
 * Upgrade harness test: an upgrade from an earlier schema keeps existing content and settings.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\ProbeMigration;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class ExistingSiteUpgradeTest extends UpgradeTestCase {

	public function test_an_upgrade_adds_tables_and_keeps_existing_content_and_settings(): void {
		global $wpdb;

		$migrations = array(
			new ProbeMigration( 1, array( 'notes' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n PRIMARY KEY  (id)" ) ),
			new ProbeMigration( 2, array( 'marks' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n PRIMARY KEY  (id)" ) ),
		);

		$this->start_at_schema_version( 1, $migrations );
		$seed = $this->seed_existing_site();
		$wpdb->insert( $wpdb->prefix . 'sitechorus_notes', array( 'id' => 7 ) );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade( new SchemaManager( $migrations ) ) );

		$this->assertTrue( $this->table_exists( $wpdb->prefix . 'sitechorus_marks' ) );
		$this->assertSame( '7', $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}sitechorus_notes" ) );
		$this->assertSame( 1, $migrations[0]->setup_runs, 'The earlier migration does not run again.' );
		$this->assert_existing_site_intact( $seed );
	}
}
