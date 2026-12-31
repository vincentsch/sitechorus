<?php
/**
 * Upgrading a site to the tables of translation runs, and to runs that can
 * pause.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\RunPause;
use SiteChorus\Privacy\DataInventory;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\Ulid;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class JobsUpgradeTest extends UpgradeTestCase {

	public function test_a_site_with_tracked_translations_gains_the_run_tables_and_keeps_everything(): void {
		global $wpdb;

		$this->start_at_schema_version( 4 );
		( new EditionService() )->create(
			Actor::system(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);

		$seed = $this->seed_existing_site();
		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $seed['posts'][0], 'de', 'draft' )['post_id'];

		// Before the upgrade there were no run tables and no upkeep.
		foreach ( array( 'jobs', 'job_items' ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_{$suffix}" );
		}
		wp_clear_scheduled_hook( ScheduledEvents::RUN_UPKEEP );

		$state   = ( new Sync() )->state( Actor::system(), $copy );
		$listing = ( new ContentCatalog() )->list( Actor::system(), array( 'kind' => 'post' ), 50 );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );

		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertContains( 'received', $this->columns( $wpdb->prefix . 'sitechorus_job_items' ) );
		$this->assertContains( 'reserved', $this->columns( $wpdb->prefix . 'sitechorus_jobs' ) );
		$this->assertContains( $wpdb->prefix . 'sitechorus_jobs', DataInventory::tables() );
		$this->assertContains( $wpdb->prefix . 'sitechorus_job_items', DataInventory::tables() );
		$this->assertContains( ScheduledEvents::RUN_UPKEEP, DataInventory::cron_hooks() );
		$this->assertSame( 'sitechorus', DataInventory::action_group() );
		$this->assertNotFalse( wp_next_scheduled( ScheduledEvents::RUN_UPKEEP ) );

		$this->assert_existing_site_intact( $seed );
		$this->assertEquals( $listing, ( new ContentCatalog() )->list( Actor::system(), array( 'kind' => 'post' ), 50 ), 'Content and links are unchanged.' );

		$after = ( new Sync() )->state( Actor::system(), $copy );
		$this->assertSame( $state->status, $after->status, 'The translation keeps its status and baseline.' );
		$this->assertSame( $state->baseline?->id, $after->baseline?->id );
	}

	public function test_runs_from_before_runs_could_pause_read_as_not_paused(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'sitechorus_jobs';
		$this->start_at_schema_version( 12 );
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN paused" );
		$this->assertNotContains( 'paused', $this->columns( $table ) );

		$seed = $this->seed_existing_site();
		$ids  = array();

		// A run in progress, a finished one and an estimate, as schema 12 stores them.
		foreach ( array( Job::RUNNING, Job::DONE, Job::ESTIMATED ) as $status ) {
			$ids[ $status ] = Ulid::generate()->to_string();
			$wpdb->insert(
				$table,
				array(
					'job_id'     => $ids[ $status ],
					'status'     => $status,
					'kind'       => 'translate',
					'source'     => 'unspar',
					'editions'   => 'de',
					'selection'  => '{}',
					'estimate'   => '{}',
					'reserved'   => 3,
					'spent'      => 1,
					'created_at' => '2026-12-01 08:00:00',
					'updated_at' => '2026-12-01 08:05:00',
				)
			);
			$this->assertSame( '', $wpdb->last_error );
		}

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertContains( 'paused', $this->columns( $table ) );
		$this->assert_existing_site_intact( $seed );

		$jobs = new JobsTable();

		foreach ( $ids as $status => $id ) {
			$job = $jobs->find( $id );
			$this->assertSame( $status, $job?->status );
			$this->assertSame( array( 3, 1 ), array( $job->reserved, $job->spent ) );
			$this->assertNull( $job->paused );
		}

		$this->assertSame( array(), $jobs->paused_by_source() );

		// The run in progress can pause now, and go on.
		$pause = RunPause::start( 'unspar', time() );
		$jobs->update( $ids[ Job::RUNNING ], array( 'paused' => $pause ) );
		$this->assertEquals( $pause, $jobs->find( $ids[ Job::RUNNING ] )?->paused );
		$this->assertSame( array( $ids[ Job::RUNNING ] ), array_map( static fn ( array $source ): string => $source['newest']->id, $jobs->paused_by_source() ) );

		$jobs->update( $ids[ Job::RUNNING ], array( 'paused' => null ) );
		$this->assertNull( $jobs->find( $ids[ Job::RUNNING ] )?->paused );
	}
}
