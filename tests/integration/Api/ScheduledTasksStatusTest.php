<?php
/**
 * WordPress's scheduled tasks off and overdue: `GET /status`
 * `site.scheduled_tasks`, the Needs attention row and Action Scheduler's
 * past-due notice on SiteChorus screens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\Ui;
use SiteChorus\Cli\StatusCommand;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Tests\Support\ApiTestCase;

/**
 * The WordPress test bootstrap defines `DISABLE_WP_CRON` for the whole
 * suite, so each test only moves WordPress's cron events, and puts them
 * back afterwards.
 */
final class ScheduledTasksStatusTest extends ApiTestCase {

	private int $admin;

	/**
	 * The cron events before the test.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $cron = array();

	public function set_up(): void {
		parent::set_up();

		$this->assertTrue( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, 'The WordPress test bootstrap turns WP-Cron off.' );
		$this->cron  = _get_cron_array();
		$this->admin = $this->admin();
		wp_set_current_user( $this->admin );
		$this->add_edition( 'de', 'German' );
	}

	public function tear_down(): void {
		_set_cron_array( $this->cron );
		$_GET = array();
		update_option( 'active_plugins', array() );
		PolylangDetector::forget();
		PolylangDetector::decide_waiting();

		parent::tear_down();
	}

	/**
	 * Every scheduled WP-Cron event moved so the oldest is due the given
	 * number of seconds ago.
	 *
	 * @param int $seconds How long ago the oldest event was due.
	 * @return int Its due time.
	 */
	private function oldest_event_due_ago( int $seconds ): int {
		$due   = time() - $seconds;
		$event = array(
			md5( serialize( array() ) ) => array(
				'schedule' => false,
				'args'     => array(),
			),
		);

		_set_cron_array(
			array(
				$due                     => array( 'wp_version_check' => $event ),
				time() + HOUR_IN_SECONDS => array( 'wp_update_plugins' => $event ),
			)
		);

		return $due;
	}

	private function status(): array {
		$response = $this->api( 'GET', '/status' );
		$this->assertSame( 200, $response->get_status() );

		return $this->data( $response );
	}

	public function test_a_stalled_site_gets_one_row_first_and_the_facts(): void {
		$due    = $this->oldest_event_due_ago( 2 * HOUR_IN_SECONDS );
		$status = $this->status();

		$this->assertSame(
			array(
				'wp_cron'       => false,
				'stalled'       => true,
				'overdue_since' => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
				'sentence'      => 'WordPress\'s scheduled tasks are off on this site, and background work is overdue. Automatic updates and translations, large runs and cleanups can wait until you turn scheduled tasks on or add a server cron job.',
			),
			$status['site']['scheduled_tasks']
		);

		$row = $status['attention'][0];
		$this->assertSame( 'scheduled_tasks_off', $row['kind'] );
		$this->assertSame( $status['site']['scheduled_tasks']['sentence'], $row['sentence'] );
		$this->assertNull( $row['object'] );
		$this->assertNull( $row['edition'] );
		$this->assertSame(
			array(
				'label' => 'How to add a server cron job',
				'url'   => Ui::DOCS_URL . 'scheduled-tasks/',
				'api'   => null,
			),
			$row['action']
		);
		$this->assertNull( $row['secondary'] ?? null );
		$this->assertSame( 'Scheduled tasks', Labels::attention_kind( $row['kind'] ) );
		$this->assertCount( 1, array_keys( array_column( $status['attention'], 'kind' ), 'scheduled_tasks_off', true ) );

		// The command line shows the same row.
		$this->assertSame( 'scheduled_tasks_off', StatusCommand::report( Actor::command_line() )['attention'][0]['kind'] );
	}

	public function test_without_the_right_to_manage_the_row_is_missing_but_the_facts_are_there(): void {
		$this->oldest_event_due_ago( 2 * HOUR_IN_SECONDS );
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$status = $this->status();

		$this->assertTrue( $status['site']['scheduled_tasks']['stalled'] );
		$this->assertNotContains( 'scheduled_tasks_off', array_column( $status['attention'], 'kind' ) );
	}

	public function test_while_waiting_for_the_import_the_row_is_missing_but_the_facts_are_there(): void {
		global $wpdb;

		$this->oldest_event_due_ago( 2 * HOUR_IN_SECONDS );
		$wpdb->insert(
			$wpdb->terms,
			array(
				'name' => 'Deutsch',
				'slug' => 'deutsch',
			)
		);
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => (int) $wpdb->insert_id,
				'taxonomy'    => 'language',
				'description' => '',
			)
		);
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		PolylangDetector::forget();
		$this->assertTrue( PolylangDetector::decide_waiting() );

		$status = $this->status();

		$this->assertSame( array(), $status['attention'] );
		$this->assertTrue( $status['site']['scheduled_tasks']['stalled'] );

		// Action Scheduler's own notice stays too, since the row is not shown.
		$_GET = array( 'page' => Screens::OVERVIEW );
		$this->assertTrue( Ui::check_pastdue_actions( true ) );
	}

	public function test_a_server_cron_job_that_runs_on_time_is_never_reported(): void {
		$this->oldest_event_due_ago( 50 * MINUTE_IN_SECONDS );
		$status = $this->status();

		$this->assertFalse( $status['site']['scheduled_tasks']['wp_cron'] );
		$this->assertFalse( $status['site']['scheduled_tasks']['stalled'] );
		$this->assertNull( $status['site']['scheduled_tasks']['overdue_since'] );
		$this->assertSame( 'WordPress\'s scheduled tasks are off, and something else runs them on time, such as a server cron job.', $status['site']['scheduled_tasks']['sentence'] );
		$this->assertNotContains( 'scheduled_tasks_off', array_column( $status['attention'], 'kind' ) );

		// Action Scheduler's notice is left as it is.
		$_GET = array( 'page' => Screens::OVERVIEW );
		$this->assertTrue( Ui::check_pastdue_actions( true ) );
	}

	public function test_action_schedulers_notice_is_off_only_on_sitechorus_screens_while_the_row_applies(): void {
		$this->oldest_event_due_ago( 2 * HOUR_IN_SECONDS );

		Ui::register_hooks();

		foreach ( array( Screens::OVERVIEW, Screens::TRANSLATIONS, Screens::JOBS ) as $page ) {
			$_GET = array( 'page' => $page );
			$this->assertFalse( apply_filters( 'action_scheduler_check_pastdue_actions', true ), $page );
		}

		// Other screens, such as Action Scheduler's own list, keep the notice.
		$_GET = array( 'page' => 'action-scheduler' );
		$this->assertTrue( apply_filters( 'action_scheduler_check_pastdue_actions', true ) );
		$_GET = array();
		$this->assertTrue( apply_filters( 'action_scheduler_check_pastdue_actions', true ) );

		// People who do not manage SiteChorus keep it everywhere.
		$_GET = array( 'page' => Screens::OVERVIEW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( apply_filters( 'action_scheduler_check_pastdue_actions', true ) );
	}
}
