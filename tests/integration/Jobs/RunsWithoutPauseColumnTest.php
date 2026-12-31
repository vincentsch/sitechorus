<?php
/**
 * A site whose runs table has no `paused` column yet, because the upgrade
 * that adds it failed or still waits: a run whose source is down fails its
 * items after the usual retries, as before runs could pause, and ends with
 * the time it finished. That holds for a source that answers at once
 * (DeepL) and for one whose results come later (UnSpar).
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ReflectionProperty;
use SiteChorus\Jobs\Job;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeUnSpar;
use SiteChorus\Tests\Support\UnSparContract;

final class RunsWithoutPauseColumnTest extends DeepLTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->save_key();

		// The runs table as it was before the column came: a temporary table of the same name stands in for it during the test.
		global $wpdb;

		$table      = ( new JobsTable() )->name();
		$definition = implode( "\n", array_filter( explode( "\n", JobsTable::DEFINITION ), static fn ( string $line ): bool => ! str_starts_with( $line, 'paused ' ) ) );
		$wpdb->query( "CREATE TEMPORARY TABLE {$table} (\n{$definition}\n) {$wpdb->get_charset_collate()}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table and definition.
		self::forget_columns();
	}

	public function tear_down(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', ( new JobsTable() )->name() ) );
		self::forget_columns();

		parent::tear_down();
	}

	/**
	 * Let the next check read the table's columns again.
	 */
	private static function forget_columns(): void {
		( new ReflectionProperty( SchemaManager::class, 'columns' ) )->setValue( null, array() );
	}

	/**
	 * A published post of a title and a paragraph.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function note( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Cut the herbs of {$title} before they flower.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	public function test_a_source_that_is_down_fails_the_items_after_the_usual_retries_and_the_run_finishes(): void {
		global $wpdb;

		$this->assertNotContains( 'paused', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', ( new JobsTable() )->name() ) ) );
		$this->assertFalse( ( new JobsTable() )->can_pause() );

		$run = $this->start_deepl( array( $this->note( 'Bed 1' ), $this->note( 'Bed 2' ) ) );
		$this->deepl->go_down( 503 );
		$this->deepl->requests = array();
		$job                   = $this->work( $run );

		$this->assertSame( Job::FAILED, $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array( 'failed', 'failed' ), array_column( $job['items'], 'status' ) );
		$this->assertSame( array( 'sitechorus_source_failed', 'sitechorus_source_failed' ), array_column( array_column( $job['items'], 'error' ), 'code' ) );
		$this->assertStringNotContainsString( 'within a day', (string) $job['items'][0]['error']['message'], 'The source\'s own error, not that of a pause that gave up.' );
		$this->assertCount( 6, $this->translations(), 'Three attempts per item, as a 503 is tried.' );
		$this->assertNull( $job['paused'] );
		$this->assertNotNull( $job['finished_at'], 'It ends with the time it finished.' );
		$this->assertNotNull( ( new JobsTable() )->find( $run )?->finished_at );
	}

	public function test_a_unspar_run_whose_parts_all_come_back_unavailable_fails_its_items_and_finishes(): void {
		global $wpdb;

		// UnSpar connected on an HTTPS site, as in every run with UnSpar.
		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		$_SERVER['HTTPS'] = 'on';
		delete_option( Connection::OPTION );
		delete_transient( UnSparService::BALANCE_TRANSIENT );
		$unspar = new FakeUnSpar();
		$unspar->install();

		try {
			( new UnSparService() )->connect_with_key( Actor::current(), $unspar->add_key(), false );
			$unspar->api_answers = array();

			$run = (string) $this->start_confirmed(
				array(
					'selection' => array( 'ids' => array( $this->note( 'Bed 1' ), $this->note( 'Bed 2' ) ) ),
					'editions'  => array( 'de' ),
					'source'    => 'unspar',
				)
			)['job']['id'];

			// UnSpar's translation service is down: every part of every item comes back `provider_unavailable`.
			$unspar->script( array( 'outage' => true ) );
			$job     = $this->job( $run );
			$actions = 60;

			// Every poll due at once, as in every run with UnSpar.
			while ( in_array( $job['status'], array( 'queued', 'running' ), true ) && $actions-- > 0 ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_poll_at = NULL WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', $run ) );
				$this->action( $run );
				$this->clear_retry_waits( $run );
				$job = $this->job( $run );
			}

			$submissions = array_filter( $unspar->requests_to( '#^/api/v1/translation-jobs$#' ), static fn ( array $request ): bool => 'POST' === $request['method'] );
			$problems    = array();

			foreach ( $unspar->api_answers as $answer ) {
				$problems = array_merge( $problems, UnSparContract::problems( $answer['method'], $answer['path'], $answer['status'], $answer['body'] ) );
			}
		} finally {
			$unspar->uninstall();
			unset( $_SERVER['HTTPS'] );
		}

		$this->assertSame( Job::FAILED, $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array( 'failed', 'failed' ), array_column( $job['items'], 'status' ), 'Not put back to wait for a pause that cannot be stored.' );
		$this->assertSame( array( 'sitechorus_source_failed', 'sitechorus_source_failed' ), array_column( array_column( $job['items'], 'error' ), 'code' ) );
		$this->assertCount( 1, $submissions, 'Both items went in one request, and nothing was sent again.' );
		$this->assertNull( $job['paused'] );
		$this->assertNotNull( $job['finished_at'], 'It ends with the time it finished.' );
		$this->assertSame( array(), array_filter( ( new ActivityLog() )->recent( Actor::system(), 200 ), static fn ( array $entry ): bool => 'run_paused' === $entry['action'] ), 'No line says the run paused.' );
		$this->assertSame( array(), $problems, 'Every answer of the fake UnSpar matches UnSpar\'s OpenAPI document.' );
	}

	public function test_a_source_that_fails_at_once_is_called_once_per_item(): void {
		$run = $this->start_deepl( array( $this->note( 'Bed 1' ), $this->note( 'Bed 2' ) ) );
		$this->deepl->go_down( 500 );
		$this->deepl->requests = array();
		$job                   = $this->work( $run );

		$this->assertSame( Job::FAILED, $job['status'] );
		$this->assertCount( 2, $this->translations(), 'One call per item, and none after the run ended.' );
		$this->assertNotNull( $job['finished_at'] );
	}
}
