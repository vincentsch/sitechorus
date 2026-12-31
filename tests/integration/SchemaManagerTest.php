<?php
/**
 * Schema manager tests against a real database.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use RuntimeException;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\SchemaLock;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\ProbeMigration;
use SiteChorus\Tests\Support\SchemaTestCase;

final class SchemaManagerTest extends SchemaTestCase {

	private const PROBE_TABLE = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n public_id char(26) NOT NULL,\n PRIMARY KEY  (id),\n UNIQUE KEY public_id (public_id)";

	public function set_up(): void {
		parent::set_up();
		delete_option( SchemaManager::VERSION_OPTION );
		delete_option( SchemaManager::FAILURE_OPTION );
	}

	private function probe_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'sitechorus_probe';
	}

	public function test_fresh_upgrade_creates_tables_with_dbdelta_and_stores_the_version(): void {
		$schema = new SchemaManager( array( new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE ) ) ) );

		$this->assertTrue( $schema->needs_upgrade() );
		$this->assertSame( UpgradeStatus::Upgraded, $schema->upgrade() );

		$this->assertTrue( $this->table_exists( $this->probe_table() ) );
		$this->assertSame( 1, $schema->stored_version() );
		$this->assertFalse( $schema->needs_upgrade() );
		$this->assertSame( UpgradeStatus::Current, $schema->upgrade() );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", SchemaManager::VERSION_OPTION ) );
		$this->assertContains( $autoload, array( 'on', 'yes' ), 'The version check must not cost a query.' );
		$this->assertFalse( ( new SchemaLock() )->is_held(), 'The lock is released after the upgrade.' );
	}

	public function test_applies_pending_migrations_in_order_each_followed_by_its_setup(): void {
		$order  = array();
		$first  = new ProbeMigration(
			1,
			array( 'probe' => self::PROBE_TABLE ),
			function () use ( &$order ): void {
				$order[] = 1;
			}
		);
		$second = new ProbeMigration(
			2,
			array( 'probe' => self::PROBE_TABLE . ",\n label varchar(100) NOT NULL DEFAULT ''" ),
			function () use ( &$order ): void {
				$this->assertTrue( in_array( 'label', $this->columns( $this->probe_table() ), true ), 'Setup runs after its tables exist.' );
				$order[] = 2;
			}
		);

		$schema = new SchemaManager( array( $second, $first ) );

		$this->assertSame( 2, $schema->target_version() );
		$this->assertSame( UpgradeStatus::Upgraded, $schema->upgrade() );
		$this->assertSame( array( 1, 2 ), $order );
		$this->assertSame( 2, $schema->stored_version() );
	}

	public function test_the_lock_keeps_a_concurrent_run_from_applying_the_same_migration(): void {
		$concurrent = null;
		$migration  = new ProbeMigration(
			1,
			array( 'probe' => self::PROBE_TABLE ),
			function ( ProbeMigration $migration ) use ( &$concurrent ): void {
				// A second request arrives while this one is still migrating.
				$concurrent = ( new SchemaManager( array( $migration ) ) )->upgrade();
			}
		);

		$this->assertSame( UpgradeStatus::Upgraded, ( new SchemaManager( array( $migration ) ) )->upgrade() );

		$this->assertSame( UpgradeStatus::Locked, $concurrent );
		$this->assertSame( 1, $migration->setup_runs );
		$this->assertSame( 1, ( new SchemaManager( array( $migration ) ) )->stored_version() );
	}

	public function test_a_request_that_waited_for_the_lock_does_not_repeat_finished_work(): void {
		global $wpdb;

		$migration = new ProbeMigration( 1 );
		$schema    = new SchemaManager( array( $migration ) );

		// This request's option cache still says "not installed"...
		$this->assertTrue( $schema->needs_upgrade() );
		// ...while another request finished the upgrade in the database.
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => SchemaManager::VERSION_OPTION,
				'option_value' => '1',
				'autoload'     => 'on',
			)
		);

		$this->assertSame( UpgradeStatus::Current, $schema->upgrade() );
		$this->assertSame( 0, $migration->setup_runs );
	}

	public function test_a_held_lock_blocks_and_an_abandoned_lock_is_taken_over(): void {
		global $wpdb;

		$migration = new ProbeMigration( 1 );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => SchemaLock::OPTION,
				'option_value' => time() . '|other-request',
				'autoload'     => 'off',
			)
		);

		$this->assertSame( UpgradeStatus::Locked, ( new SchemaManager( array( $migration ) ) )->upgrade() );
		$this->assertSame( 0, $migration->setup_runs );

		$wpdb->update( $wpdb->options, array( 'option_value' => ( time() - 3600 ) . '|crashed-request' ), array( 'option_name' => SchemaLock::OPTION ) );

		$this->assertSame( UpgradeStatus::Upgraded, ( new SchemaManager( array( $migration ) ) )->upgrade() );
		$this->assertSame( 1, $migration->setup_runs );
		$this->assertFalse( ( new SchemaLock() )->is_held() );
	}

	public function test_a_failing_migration_is_flagged_and_not_retried_on_every_request(): void {
		$working = new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE ) );
		$broken  = new ProbeMigration(
			2,
			array(),
			static function (): void {
				throw new RuntimeException( 'Backfill could not finish.' );
			}
		);
		$schema  = new SchemaManager( array( $working, $broken ) );

		$this->assertSame( UpgradeStatus::Failed, $schema->upgrade() );
		$this->assertSame( 1, $schema->stored_version(), 'Work before the failure is kept.' );

		$failure = $schema->failure();
		$this->assertNotNull( $failure );
		$this->assertSame( 2, $failure['version'] );
		$this->assertSame( 2, $failure['target'] );
		$this->assertStringContainsString( 'Backfill could not finish.', $failure['message'] );
		$this->assertFalse( ( new SchemaLock() )->is_held() );

		// Later page loads see the flag and do not try again.
		for ( $request = 0; $request < 3; $request++ ) {
			$this->assertSame( UpgradeStatus::Paused, Upgrader::maybe_upgrade( $schema ) );
		}
		$this->assertSame( 1, $broken->setup_runs );

		// Administrators are told what to do.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Upgrader::render_failure_notice( $schema );
		$notice = (string) ob_get_clean();
		$this->assertSame( 1, substr_count( $notice, 'notice-error' ) );
		$this->assertStringContainsString( 'deactivate SiteChorus and activate it again', $notice );
		$this->assertStringNotContainsString( 'Backfill could not finish', $notice, 'Raw errors are never shown.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		Upgrader::render_failure_notice( $schema );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_reactivation_retries_a_failed_migration_and_clears_the_flag(): void {
		$attempts = 0;
		$flaky    = new ProbeMigration(
			1,
			array( 'probe' => self::PROBE_TABLE ),
			static function () use ( &$attempts ): void {
				if ( 1 === ++$attempts ) {
					throw new RuntimeException( 'First try fails.' );
				}
			}
		);
		$schema   = new SchemaManager( array( $flaky ) );

		$this->assertSame( UpgradeStatus::Failed, $schema->upgrade() );
		$this->assertSame( UpgradeStatus::Paused, $schema->upgrade() );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::install( $schema ) );
		$this->assertNull( $schema->failure() );
		$this->assertSame( 1, $schema->stored_version() );
		$this->assertSame( 2, $attempts );
	}

	public function test_a_release_with_a_new_target_tries_again_after_a_failure(): void {
		$broken = new ProbeMigration(
			1,
			array(),
			static function (): void {
				throw new RuntimeException( 'Broken in the old release.' );
			}
		);
		$this->assertSame( UpgradeStatus::Failed, ( new SchemaManager( array( $broken ) ) )->upgrade() );

		$fixed = new SchemaManager( array( new ProbeMigration( 1 ), new ProbeMigration( 2 ) ) );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade( $fixed ) );
		$this->assertSame( 2, $fixed->stored_version() );
		$this->assertNull( $fixed->failure() );
	}

	public function test_an_already_active_site_picks_up_a_new_migration_through_the_version_check(): void {
		$first = new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE ) );
		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::install( new SchemaManager( array( $first ) ) ) );

		// A later release adds a migration; the site is not reactivated.
		$second = new ProbeMigration( 2, array( 'probe' => self::PROBE_TABLE . ",\n label varchar(100) NOT NULL DEFAULT ''" ) );
		$schema = new SchemaManager( array( $first, $second ) );

		$this->assertTrue( $schema->needs_upgrade() );
		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade( $schema ) );

		$this->assertSame( 1, $first->setup_runs );
		$this->assertSame( 1, $second->setup_runs );
		$this->assertContains( 'label', $this->columns( $this->probe_table() ) );
		$this->assertSame( UpgradeStatus::Current, Upgrader::maybe_upgrade( $schema ) );
	}

	public function test_the_version_check_runs_on_every_request_and_repair_on_admin_loads(): void {
		$this->assertSame( 20, has_action( 'init', array( Upgrader::class, 'check_versions' ) ) );
		$this->assertSame( 10, has_action( 'admin_init', array( Upgrader::class, 'repair' ) ) );
		$this->assertSame( 10, has_action( 'admin_notices', array( Upgrader::class, 'render_failure_notice' ) ) );
	}

	public function test_steps_run_together_create_a_table_in_its_latest_shape_and_run_again_without_changes(): void {
		$first   = new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE . ",\n KEY pair (public_id)" ) );
		$second  = new ProbeMigration( 2, array( 'probe' => self::PROBE_TABLE . ",\n kind varchar(10) NOT NULL DEFAULT 'post',\n KEY pair (kind, public_id)" ) );
		$altered = array();
		$watch   = function ( string $query ) use ( &$altered ): string {
			if ( 1 === preg_match( '/^\s*ALTER\s+TABLE\s+`?' . preg_quote( $this->probe_table(), '/' ) . '\b/i', $query ) ) {
				$altered[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $watch );

		try {
			$this->assertSame( UpgradeStatus::Upgraded, ( new SchemaManager( array( $first, $second ) ) )->upgrade() );
			$this->assertContains( 'kind', $this->columns( $this->probe_table() ) );
			$this->assertSame( array(), $altered, 'The table is created in its latest shape.' );

			delete_option( SchemaManager::VERSION_OPTION );
			$this->assertSame( UpgradeStatus::Upgraded, ( new SchemaManager( array( $first, $second ) ) )->upgrade() );
			$this->assertSame( array(), $altered, 'Running every step again changes nothing.' );
		} finally {
			remove_filter( 'query', $watch );
		}
	}

	public function test_repair_recreates_a_missing_table(): void {
		global $wpdb;

		$schema = new SchemaManager( array( new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE ) ) ) );
		$schema->upgrade();

		$this->assertSame( array(), $schema->repair(), 'Nothing to repair while the table exists.' );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->probe_table() ) );

		$this->assertSame( array( $this->probe_table() ), $schema->repair() );
		$this->assertTrue( $this->table_exists( $this->probe_table() ) );
	}

	public function test_a_table_that_cannot_be_created_fails_the_migration(): void {
		$schema = new SchemaManager( array( new ProbeMigration( 1, array( 'probe' => 'id bigint(20) NOT NULL, PRIMARY KEY  (missing_column)' ) ) ) );

		$this->assertSame( UpgradeStatus::Failed, $schema->upgrade() );
		$this->assertNull( $schema->stored_version() );
		$this->assertStringContainsString( $this->probe_table(), (string) $schema->failure()['message'] );
	}

	/**
	 * Make every ALTER of the probe table fail the way a missing ALTER privilege does.
	 */
	private function deny_probe_alterations(): callable {
		$deny = function ( string $query ): string {
			if ( 1 === preg_match( '/^\s*ALTER\s+TABLE\s+`?' . preg_quote( $this->probe_table(), '/' ) . '\b/i', $query ) ) {
				return 'ALTER TABLE ' . $this->probe_table() . ' ADD COLUMN';
			}

			return $query;
		};

		add_filter( 'query', $deny );

		return $deny;
	}

	/**
	 * @dataProvider denied_alterations
	 */
	public function test_a_failed_table_alteration_fails_the_migration_and_keeps_the_version( string $added, string $missing ): void {
		$first  = new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE ) );
		$second = new ProbeMigration( 2, array( 'probe' => self::PROBE_TABLE . $added ) );
		$this->assertSame( UpgradeStatus::Upgraded, ( new SchemaManager( array( $first ) ) )->upgrade() );

		$deny   = $this->deny_probe_alterations();
		$schema = new SchemaManager( array( $first, $second ) );
		$status = $schema->upgrade();
		remove_filter( 'query', $deny );

		$this->assertSame( UpgradeStatus::Failed, $status );
		$this->assertSame( 1, $schema->stored_version(), 'The version does not advance past a failed alteration.' );
		$this->assertSame( 0, $second->setup_runs, 'Setup does not run on an incomplete table.' );

		$failure = $schema->failure();
		$this->assertNotNull( $failure );
		$this->assertSame( 2, $failure['version'] );
		$this->assertStringContainsString( $missing, $failure['message'] );
		$this->assertSame( UpgradeStatus::Paused, Upgrader::maybe_upgrade( $schema ) );

		// Once the database allows the change, reactivation completes the migration.
		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::install( $schema ) );
		$this->assertSame( 2, $schema->stored_version() );
		$this->assertSame( 1, $second->setup_runs );
		$this->assertNull( $schema->failure() );
	}

	/**
	 * @return array<string,array{string,string}>
	 */
	public static function denied_alterations(): array {
		return array(
			'new column' => array( ",\n label varchar(100) NOT NULL DEFAULT ''", 'column label' ),
			'new index'  => array( ",\n KEY created_order (id, public_id)", 'index created_order' ),
		);
	}

	public function test_lists_every_table_any_migration_creates(): void {
		global $wpdb;

		$schema = new SchemaManager(
			array(
				new ProbeMigration( 1, array( 'probe' => self::PROBE_TABLE ) ),
				new ProbeMigration( 2, array( 'other' => 'id bigint(20) NOT NULL, PRIMARY KEY  (id)' ) ),
			)
		);

		$this->assertSame( array( $wpdb->prefix . 'sitechorus_probe', $wpdb->prefix . 'sitechorus_other' ), $schema->all_table_names() );
	}
}
