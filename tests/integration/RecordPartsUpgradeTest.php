<?php
/**
 * Upgrading a site to records that keep how many parts an outdated
 * translation needs.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class RecordPartsUpgradeTest extends UpgradeTestCase {

	public function test_records_from_before_have_no_count_until_they_are_compared_again(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'sitechorus_records';
		$this->start_at_schema_version( 13 );
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN changed_parts" );
		$this->assertNotContains( 'changed_parts', $this->columns( $table ) );

		$seed = $this->seed_existing_site();

		// An outdated translation and an up-to-date one, as schema 13 stores them.
		foreach ( array(
			901 => 'outdated',
			902 => 'up_to_date',
		) as $target => $status ) {
			$wpdb->insert(
				$table,
				array(
					'target_id'    => $target,
					'source_id'    => 900,
					'edition'      => 'de',
					'baseline_id'  => '01JFZ6Q7M3V4X2C8K5N9R0T1W' . ( $target - 900 ),
					'status'       => $status,
					'needs_update' => 'outdated' === $status ? 1 : 0,
					'conflicts'    => 0,
					'words'        => 'outdated' === $status ? 12 : 0,
					'created_at'   => '2026-12-01 08:00:00',
					'updated_at'   => '2026-12-01 08:05:00',
				)
			);
			$this->assertSame( '', $wpdb->last_error );
		}

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertContains( 'changed_parts', $this->columns( $table ) );
		$this->assert_existing_site_intact( $seed );

		$records = new RecordsTable();
		$record  = $records->for_target( 901 );

		$this->assertSame( array( 'outdated', true, 12 ), array( $record?->status, $record?->needs_update, $record?->words ), 'The record keeps what it had.' );
		$this->assertNull( $record?->changed_parts, 'Its parts are not known until it is compared again.' );
		$this->assertNull( $records->for_target( 902 )?->changed_parts );

		// The next comparison keeps the count.
		$records->save_state( (int) $record?->id, 'outdated', true, 0, 12, array(), 'source', 'target', 3 );
		$this->assertSame( 3, $records->for_target( 901 )?->changed_parts );
	}
}
