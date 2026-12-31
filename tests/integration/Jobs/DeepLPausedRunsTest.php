<?php
/**
 * A run with DeepL pauses while DeepL is down: after an item's third
 * attempt when DeepL asks to try again (503), after its first when it does
 * not (500). It tries again with one item and a single attempt, and goes on
 * by itself when DeepL answers.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Jobs\Job;
use SiteChorus\Tests\Support\DeepLTestCase;

final class DeepLPausedRunsTest extends DeepLTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->save_key();
	}

	/**
	 * Published posts of a title and two paragraphs.
	 *
	 * @param int $count Posts.
	 * @return list<int>
	 */
	private function notes( int $count ): array {
		$posts = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$posts[] = self::factory()->post->create(
				array(
					'post_title'   => "Note {$i} on herbs",
					'post_excerpt' => '',
					'post_status'  => 'publish',
					'post_content' => "<!-- wp:paragraph -->\n<p>Cut the herbs of bed {$i} before they flower.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Dry bunch number {$i} in the shade.</p>\n<!-- /wp:paragraph -->",
				)
			);
		}

		return $posts;
	}

	/**
	 * Start a run while DeepL is down and work until it pauses.
	 *
	 * @param list<int> $posts       Posts.
	 * @param int       $status      What DeepL answers.
	 * @param int|null  $retry_after Seconds DeepL asks to wait.
	 * @return string Run ID.
	 */
	private function paused_run( array $posts, int $status, ?int $retry_after = null ): string {
		$run = $this->start_deepl( $posts );

		$this->deepl->go_down( $status, $retry_after );
		$this->deepl->requests = array();
		$this->work_a_while( $run );
		$this->assertNotNull( $this->pause_of( $run ), 'The run paused.' );

		return $run;
	}

	/**
	 * Work through some actions, with every retry due at once, until the
	 * run pauses or ends.
	 *
	 * @param string $run Run ID.
	 */
	private function work_a_while( string $run ): void {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->take_action( $run );
			$this->action( $run );

			if ( ( $this->pause_of( $run )?->seconds_left( time() ) ?? 0 ) > 0 || Job::RUNNING !== $this->job( $run )['status'] ) {
				return;
			}

			$this->clear_retry_waits( $run );
		}
	}

	public function test_a_run_pauses_after_the_third_attempt_at_an_unavailable_deepl(): void {
		$run = $this->paused_run( $this->notes( 1 ), 503 );
		$job = $this->job( $run );

		$this->assertCount( 3, $this->translations() );
		$this->assertSame( 'running', $job['status'] );
		$this->assertSame( array( 'waiting' ), array_column( $job['items'], 'status' ) );
		$this->assertNull( $job['items'][0]['error'] );
		$this->assertSame( 0, $job['spent'] );
		$this->assertSame( array( 'source_unavailable', 'deepl' ), array( $job['paused']['reason'], $job['paused']['source'] ) );
		$this->assertStringStartsWith( 'Paused: DeepL cannot translate right now. SiteChorus tries again at ', $job['paused']['sentence'] );
		$this->assertEqualsWithDelta( 300, $this->next_action_in( $run ), 5 );
	}

	public function test_a_run_pauses_after_one_attempt_at_a_deepl_that_fails(): void {
		$run = $this->paused_run( $this->notes( 3 ), 500 );

		$this->assertCount( 1, $this->translations(), 'The first failure pauses the run; the other items are not tried.' );
		$this->assertSame( array( 'waiting', 'waiting', 'waiting' ), array_column( $this->job( $run )['items'], 'status' ) );
	}

	public function test_a_try_sends_one_item_once_and_the_run_finishes_when_deepl_is_back(): void {
		$run = $this->paused_run( $this->notes( 3 ), 503 );

		$this->pass_time( $run );
		$this->deepl->requests = array();
		$this->work_a_while( $run );

		$this->assertCount( 1, $this->translations(), 'One item with a single attempt, though 503 is usually tried three times.' );
		$this->assertSame( 2, $this->pause_of( $run )?->tries );
		$this->assertEqualsWithDelta( 900, $this->next_action_in( $run ), 5 );

		$this->deepl->come_back();
		$this->pass_time( $run );
		$job = $this->work( $run );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertNull( $job['paused'] );
		$this->assertSame( $job['reserved'], $job['spent'], 'The failed calls counted nothing.' );
		$this->assertSame( array( 'run_paused' ), array_values( array_intersect( $this->activity_actions(), array( 'run_paused' ) ) ), 'One line in Activity for the whole pause.' );
	}

	public function test_it_waits_at_least_as_long_as_deepl_asks(): void {
		$run = $this->paused_run( $this->notes( 1 ), 503, 2 * HOUR_IN_SECONDS );

		$this->assertEqualsWithDelta( 2 * HOUR_IN_SECONDS, $this->pause_of( $run )?->seconds_left( time() ), 2 );

		$this->pass_time( $run );
		$this->deepl->go_down( 503, 60 );
		$this->work_a_while( $run );

		$this->assertEqualsWithDelta( 900, $this->pause_of( $run )?->seconds_left( time() ), 2, 'A shorter time never shortens the wait.' );
	}

	public function test_a_run_paused_for_a_day_fails_and_a_retry_works(): void {
		$run = $this->paused_run( $this->notes( 2 ), 500 );

		$this->pass_time( $run, DAY_IN_SECONDS );
		$this->deepl->requests = array();
		$job                   = $this->work( $run );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertCount( 1, $this->translations(), 'The last try was one item.' );
		$this->assertSame( array_fill( 0, 2, 'DeepL did not finish these items within a day. Retry failed items.' ), array_column( array_column( $job['items'], 'error' ), 'message' ) );
		$this->assertSame( 'no_answer', $job['items'][0]['error']['details']['reason'] );
		$this->assertSame( 0, $job['spent'] );

		$this->deepl->come_back();
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $run ) ) );
		$this->assertSame( 'done', $this->work( (string) $retry['job']['id'] )['status'] );
	}

	public function test_an_item_deepl_translated_in_part_fails_as_before(): void {
		// Two requests for one long post; DeepL goes down after the first.
		$run = $this->start_deepl( array( $this->long_post( 60 ) ) );

		$this->action( $run, 0.0 );
		$this->assertCount( 1, $this->translations() );

		$this->deepl->go_down( 500 );
		$job = $this->work( $run );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'DeepL did not answer.', $job['items'][0]['error']['message'] );
		$this->assertNotContains( 'run_paused', $this->activity_actions() );
	}

	public function test_an_unclear_answer_to_a_try_is_never_sent_again(): void {
		$run = $this->paused_run( $this->notes( 1 ), 500 );

		$this->deepl->come_back();
		$this->deepl->fail( '#^/v2/translate$#', 'timeout' );
		$this->pass_time( $run );
		$this->deepl->requests = array();
		$job                   = $this->work( $run );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_outcome_unclear', $job['items'][0]['error']['code'] );
		$this->assertCount( 1, $this->translations() );
		$this->assertSame( $job['reserved'], $job['spent'], 'What may have been counted stays counted.' );
	}

	public function test_a_glossary_deepl_cannot_make_pauses_the_run_before_anything_is_translated(): void {
		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'glossary' => array(
					array(
						'term'         => 'Raised bed',
						'translations' => array( 'de' => 'Hochbeet' ),
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );

		$run = $this->start_deepl( $this->notes( 1 ) );
		$this->deepl->fail( '#^/v3/glossaries$#', 503, 3 );
		$this->deepl->requests = array();
		$this->work_a_while( $run );

		$this->assertNotNull( $this->pause_of( $run ) );
		$this->assertSame( array(), $this->translations(), 'Nothing was translated without the glossary.' );
		$this->assertSame( 0, $this->job( $run )['spent'] );

		$this->pass_time( $run );
		$this->assertSame( 'done', $this->work( $run )['status'] );
	}
}
