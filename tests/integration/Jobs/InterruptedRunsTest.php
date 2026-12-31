<?php
/**
 * Runs that are interrupted, time out, are slowed down or are stopped.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use RuntimeException;
use SiteChorus\Tests\Support\JobsTestCase;

final class InterruptedRunsTest extends JobsTestCase {

	/**
	 * Blocks posts to translate.
	 *
	 * @param int $count Posts.
	 * @return list<int>
	 */
	private function posts( int $count ): array {
		$posts = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$posts[] = $this->format_post( 'blocks-post.html', 'Watering tomatoes ' . $i );
		}

		return $posts;
	}

	/**
	 * Spent amount of a run, as stored.
	 *
	 * @param string $job_id Run ID.
	 * @return int
	 */
	private function spent( string $job_id ): int {
		return (int) $this->job( $job_id )['spent'];
	}

	public function test_a_run_stopped_between_actions_continues_where_it_stopped(): void {
		$posts  = $this->posts( 3 );
		$job_id = $this->start_ai( $posts );

		// One item per action: the budget is spent after the first.
		$this->action( $job_id, 0.0 );
		$job = $this->job( $job_id );

		$this->assertSame( 'running', $job['status'] );
		$this->assertSame( array( 'done', 'waiting', 'waiting' ), array_column( $job['items'], 'status' ) );
		$this->assertNotFalse( as_next_scheduled_action( 'sitechorus_run_job', array( $job_id ), 'sitechorus' ), 'The next action is scheduled.' );

		$job = $this->work( $job_id, 0.0 );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array( 'done', 'done', 'done' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 3, $this->ai->calls, 'Each item was sent once.' );
		$this->assertSame( $job['reserved'], $job['spent'] );
		$this->assertSame( 0, $job['released'] );
	}

	public function test_a_long_item_continues_with_its_next_chunk_in_the_next_action(): void {
		$post   = $this->long_post( 60 );
		$job_id = $this->start_ai( array( $post ) );

		// The budget is spent after the first chunk: the item waits for the next action.
		$this->action( $job_id, 0.0 );
		$item = $this->job( $job_id )['items'][0];

		$this->assertSame( 'waiting', $item['status'] );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertGreaterThan( 0, $item['spent'] );
		$this->assertLessThan( $item['reserved'], $item['spent'] );

		// A rate limit on the second chunk is still retried: the pause used no attempt.
		$this->ai->queue = array( 'rate_limit', 'rate_limit' );
		$job             = $this->work( $job_id, 0.0 );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( 4, $this->ai->calls, 'The first chunk once, the second after two refusals.' );
		$this->assertSame( $job['reserved'], $job['spent'] );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_resumed_item_never_spends_past_its_share_when_the_original_grew(): void {
		$post   = $this->long_post( 60 );
		$job_id = $this->start_ai( array( $post ) );

		$this->action( $job_id, 0.0 );
		$item = $this->job( $job_id )['items'][0];
		$this->assertSame( 'waiting', $item['status'] );

		// A few paragraphs are added before the next action: fewer words than the first chunk had.
		$this->write( $post, (string) get_post_field( 'post_content', $post ) . self::paragraphs( 61, 63 ) );

		$job  = $this->work( $job_id, 0.0 );
		$item = $job['items'][0];

		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_estimate_changed', $item['error']['code'] );
		$this->assertCount( 1, $this->ai->calls, 'Nothing more was sent.' );
		$this->assertLessThanOrEqual( $job['reserved'], $job['spent'], 'The run stays within its reservation.' );
		$this->assertSame( $item['spent'], $job['spent'] );
	}

	public function test_parts_answered_unusably_are_never_sent_again_after_a_pause(): void {
		$post   = $this->long_post( 60, 10 );
		$job_id = $this->start_ai( array( $post ) );

		// The first answer drops the link markers; the rest are fine.
		$this->ai->queue = array( 'drop_placeholders' );

		$job  = $this->work( $job_id, 0.0 );
		$item = $job['items'][0];
		$sent = $this->ai->keys_sent();

		$this->assertCount( 2, $this->ai->calls );
		$this->assertSame( array_values( array_unique( $sent ) ), $sent, 'No part was sent twice.' );
		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_placeholder_mismatch', $item['error']['code'] );
		$this->assertCount( 3, $item['error']['details']['parts'], 'The linked paragraphs of the first chunk are reported.' );
		$this->assertSame( count( $sent ) - 3, $item['parts_updated'] );
		$this->assertSame( $job['reserved'], $job['spent'], 'Each part was paid for once.' );
	}

	public function test_a_translation_created_while_the_parts_were_out_is_never_written_to(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$job_id = $this->start_ai( array( $post ) );
		$draft  = 0;

		// Someone copies the post into German while the request is out.
		$this->ai->while_out = function () use ( $post, &$draft ): void {
			$draft = $this->copy( $post, 'de', 'draft' );
		};

		$job = $this->work( $job_id );

		$this->assertSame( 'failed', $job['items'][0]['status'] );
		$this->assertSame( 'sitechorus_translation_changed', $job['items'][0]['error']['code'] );
		$this->assertGreaterThan( 0, $draft );
		$this->assertSame( 'draft', get_post_status( $draft ), 'The copy stays a draft.' );
		$this->assertStringNotContainsString( 'DE ', (string) get_post_field( 'post_content', $draft ) . get_post_field( 'post_title', $draft ), 'The copy was not written to.' );
		$this->assertSame( $draft, ( new \SiteChorus\Sync\Sync() )->member_for( $post, 'de' )->ref->id );
	}

	public function test_a_chunk_received_before_the_crash_is_applied_without_paying_again(): void {
		$post   = $this->posts( 1 )[0];
		$job_id = $this->start_ai( array( $post ) );

		// The process dies when the translation is about to be saved, after the texts arrived.
		$crash = static function (): array {
			throw new RuntimeException( 'The process died while saving.' );
		};
		add_filter( 'wp_insert_post_data', $crash, 1 );

		try {
			$this->action( $job_id );
			$this->fail( 'The save should have died.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'The process died while saving.', $error->getMessage() );
		} finally {
			remove_filter( 'wp_insert_post_data', $crash, 1 );
		}

		$item = $this->job( $job_id )['items'][0];
		$this->assertSame( 'running', $item['status'] );
		$this->assertCount( 1, $this->ai->calls );
		$spent = $this->spent( $job_id );
		$this->assertGreaterThan( 0, $spent );

		$this->assertNull( ( new \SiteChorus\Sync\Sync() )->member_for( $post, 'de' ), 'Nothing was saved.' );

		$job = $this->work( $job_id );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'done', $job['items'][0]['status'] );
		$this->assertCount( 1, $this->ai->calls, 'The received texts were applied without asking again.' );
		$this->assertSame( $spent, $this->spent( $job_id ), 'Nothing was paid twice.' );
		$this->assertSame( 1, $job['progress']['done'] );

		$target = (int) $job['items'][0]['translation'];
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		$this->assertSame( 1, substr_count( (string) get_post_field( 'post_content', $target ), 'DE A watering can' ), 'Applied once.' );
	}

	public function test_a_crash_while_a_chunk_is_sent_fails_the_item_as_unclear_and_never_sends_it_again(): void {
		$posts  = $this->posts( 2 );
		$job_id = $this->start_ai( $posts );

		$this->ai->queue = array( 'crash' );

		try {
			$this->action( $job_id );
			$this->fail( 'The call should have died.' );
		} catch ( RuntimeException $error ) {
			unset( $error );
		}

		$spent = $this->spent( $job_id );
		$this->assertGreaterThan( 0, $spent, 'A dispatched call counts as spent.' );

		$job = $this->work( $job_id );

		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array( 'failed', 'done' ), array_column( $job['items'], 'status' ) );
		$this->assertSame( 'sitechorus_outcome_unclear', $job['items'][0]['error']['code'] );
		$this->assertArrayHasKey( 'next_step', $job['items'][0]['error'] );
		$this->assertCount( 2, $this->ai->calls, 'The unclear item was not sent again; the other item was sent once.' );
		$this->assertNull( ( new \SiteChorus\Sync\Sync() )->member_for( $posts[0], 'de' ), 'Nothing was applied for it.' );
		$this->assertSame( $job['reserved'], $job['spent'], 'The unclear call stays counted.' );
	}

	public function test_a_run_stopped_between_storing_a_chunk_and_counting_it_counts_it_at_the_next_action(): void {
		$job_id = $this->start_ai( $this->posts( 2 ) );

		$this->ai->queue = array( 'crash' );

		try {
			$this->action( $job_id );
			$this->fail( 'The call should have died.' );
		} catch ( RuntimeException $error ) {
			unset( $error );
		}

		$item = $this->job( $job_id )['items'][0];
		$this->assertSame( 'running', $item['status'] );
		$this->assertGreaterThan( 0, $item['spent'], 'The chunk is stored with its amount.' );

		// As if the action had stopped after storing the chunk and before the run's spending changed.
		global $wpdb;
		$this->assertSame( (int) $item['spent'], $this->spent( $job_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET spent = spent - %d WHERE job_id = %s', $wpdb->prefix . 'sitechorus_jobs', (int) $item['spent'], $job_id ) );
		$this->assertSame( 0, $this->spent( $job_id ) );

		$this->action( $job_id );
		$job = $this->job( $job_id );

		$this->assertSame( 'sitechorus_outcome_unclear', $job['items'][0]['error']['code'] ?? null );
		$this->assertSame( array_sum( array_map( static fn ( array $entry ): int => (int) $entry['spent'], $job['items'] ) ), $job['spent'], 'The run counts every chunk its items stored.' );
		$this->assertSame( $job['reserved'], $job['spent'], 'The unclear call stays counted.' );
	}

	public function test_a_timed_out_call_is_unclear_and_not_retried(): void {
		$post   = $this->posts( 1 )[0];
		$job_id = $this->start_ai( array( $post ) );

		$this->ai->queue = array( 'timeout' );

		$job = $this->work( $job_id );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_outcome_unclear', $job['items'][0]['error']['code'] );
		$this->assertSame( 'unclear', $job['items'][0]['error']['details']['charged'] );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertSame( 60, $this->ai->calls[0]['timeout'], 'Each call has a 60-second timeout.' );
		$this->assertSame( $job['reserved'], $job['spent'] );
	}

	public function test_a_rate_limit_is_retried_with_backoff_and_an_error_answer_is_not(): void {
		$posts  = $this->posts( 2 );
		$job_id = $this->start_ai( $posts );

		$this->ai->queue = array( 'rate_limit', 'http_error' );

		$this->action( $job_id );
		$job = $this->job( $job_id );

		$this->assertSame( array( 'waiting', 'failed' ), array_column( $job['items'], 'status' ), 'The rate-limited item waits; the refused one failed.' );
		$this->assertSame( 'sitechorus_source_failed', $job['items'][1]['error']['code'] );
		$this->assertSame( 0, $job['spent'], 'Refused calls cost nothing.' );

		$job = $this->work( $job_id );
		$this->assertSame( array( 'done', 'failed' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 3, $this->ai->calls );
		$this->assertSame( (int) $job['items'][0]['reserved'], $job['spent'] );
		$this->assertSame( $job['reserved'] - $job['spent'], $job['released'], 'The unused reservation is released.' );
	}

	public function test_a_rate_limit_fails_the_item_after_three_attempts(): void {
		$job_id = $this->start_ai( $this->posts( 1 ) );

		$this->ai->queue = array( 'rate_limit', 'unavailable', 'rate_limit' );

		$job = $this->work( $job_id );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_rate_limited', $job['items'][0]['error']['code'] );
		$this->assertCount( 3, $this->ai->calls );
	}

	public function test_cancel_stops_every_item_that_has_not_started(): void {
		$posts  = $this->posts( 3 );
		$job_id = $this->start_ai( $posts );

		$this->action( $job_id, 0.0 );

		$dry = $this->data( $this->api( 'POST', '/jobs/' . $job_id . '/cancel', array( 'dry_run' => true ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( 'running', $dry['job']['status'] );

		$cancelled = $this->data( $this->api( 'POST', '/jobs/' . $job_id . '/cancel' ) );
		$this->assertSame( 'cancelled', $cancelled['job']['status'] );

		$job = $this->work( $job_id );
		$this->assertSame( 'cancelled', $job['status'] );
		$this->assertSame( array( 'done', 'cancelled', 'cancelled' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertSame( (int) $job['items'][0]['reserved'], $job['spent'] );
		$this->assertSame( $job['reserved'] - $job['spent'], $job['released'] );

		$this->assert_error( $this->api( 'POST', '/jobs/' . $job_id . '/cancel' ), 409, 'sitechorus_job_finished' );
	}

	public function test_cancel_lets_the_running_item_finish(): void {
		$job_id = $this->start_ai( $this->posts( 2 ) );
		$owner  = get_current_user_id();
		$cancel = null;

		// The person stops the run while the first item's request is out.
		$this->ai->while_out = function () use ( $job_id, $owner, &$cancel ): void {
			$cancel = ( new \SiteChorus\Jobs\JobService() )->cancel( \SiteChorus\Security\Actor::user( $owner, 'api' ), $job_id, false );
		};

		$job = $this->work( $job_id );

		$this->assertSame( 'running', $cancel['job']['status'], 'The run ends once the running item is done.' );
		$this->assertTrue( $cancel['job']['cancel_requested'] );
		$this->assertSame( 'cancelled', $job['status'] );
		$this->assertSame( array( 'done', 'cancelled' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 1, $this->ai->calls );
	}
}
