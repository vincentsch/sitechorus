<?php
/**
 * A run pauses once while its source cannot translate, instead of failing
 * every item, and goes on by itself when the source is back: runs with
 * UnSpar, whose results say that its translation service was down, and
 * with WordPress AI, whose calls fail.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\Runner;
use SiteChorus\Jobs\RunPause;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class PausedRunsTest extends UnSparRunsTestCase {

	/**
	 * The parts of a note: its title, its address and two paragraphs.
	 */
	private const PARTS = 4;

	/**
	 * Published posts of a title and two paragraphs, all different, so
	 * UnSpar remembers none of their texts.
	 *
	 * @param int    $count Posts.
	 * @param string $about What they are about.
	 * @return list<int>
	 */
	private function notes( int $count, string $about = 'beets' ): array {
		$posts = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$posts[] = self::factory()->post->create(
				array(
					'post_title'   => "Note {$i} on {$about}",
					'post_excerpt' => '',
					'post_status'  => 'publish',
					'post_content' => "<!-- wp:paragraph -->\n<p>Sow the {$about} of bed {$i} in spring.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water {$about} number {$i} twice a week.</p>\n<!-- /wp:paragraph -->",
				)
			);
		}

		return $posts;
	}

	/**
	 * UnSpar's translation service goes down, or comes back.
	 *
	 * @param bool $down Whether it is down.
	 */
	private function outage( bool $down = true ): void {
		$this->unspar->script( array( 'outage' => $down ) );
	}

	/**
	 * Start a run with UnSpar while its translation service is down, and
	 * work until it pauses.
	 *
	 * @param list<int> $posts Posts.
	 * @return string Run ID.
	 */
	private function paused_run( array $posts ): string {
		$run = $this->start_unspar( $posts )['job'];

		$this->outage();
		$this->send_and_read( $run );
		$this->assertNotNull( $this->pause_of( $run ) );

		return $run;
	}

	/**
	 * Two actions: one sends the next request, one reads its results. The
	 * first has no time for more than sending. Otherwise it would read the
	 * first results too whenever a second passes while it sends.
	 *
	 * @param string $run Run ID.
	 */
	private function send_and_read( string $run ): void {
		$this->take_action( $run );
		$this->poll_now( $run, 0.0 );
		$this->take_action( $run );
		$this->poll_now( $run );
	}

	/**
	 * A run's statuses by item.
	 *
	 * @param array<string,mixed> $job Run.
	 * @return list<string>
	 */
	private static function statuses( array $job ): array {
		return array_column( $job['items'], 'status' );
	}

	/**
	 * The rows of paused runs under Needs attention.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function paused_rows(): array {
		return array_values( array_filter( $this->data( $this->api( 'GET', '/status' ) )['attention'], static fn ( array $row ): bool => 'run_paused' === $row['kind'] ) );
	}

	/**
	 * Activity's lines about paused runs, oldest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function pause_lines(): array {
		return array_values( array_filter( array_reverse( ( new ActivityLog() )->recent( Actor::system(), 200 ) ), static fn ( array $entry ): bool => 'run_paused' === $entry['action'] ) );
	}

	public function test_a_run_of_ten_pages_pauses_after_its_first_request_and_finishes_by_itself(): void {
		$posts = $this->notes( 10 );
		$run   = $this->paused_run( $posts );
		$job   = $this->job( $run );

		$this->assertCount( 1, $this->submissions(), 'It paused after its first request.' );
		$this->assertSame( Job::RUNNING, $job['status'] );
		$this->assertSame( array_fill( 0, 10, 'waiting' ), self::statuses( $job ), 'No item failed.' );
		$this->assertSame( array_fill( 0, 10, null ), array_column( $job['items'], 'error' ) );
		$this->assertSame( 0, $job['spent'], 'The request settled without a charge and its reservation was released.' );
		$this->assertSame( array( 0, 0 ), array( (int) $this->requests_of( $run )[0]['charged'], $job['progress']['failed'] ) );

		// The pause for tools and people.
		$this->assertSame( array( 'since', 'next_try_at', 'reason', 'source', 'sentence' ), array_keys( $job['paused'] ) );
		$this->assertSame( array( 'source_unavailable', 'unspar' ), array( $job['paused']['reason'], $job['paused']['source'] ) );
		$this->assertEqualsWithDelta( 300, strtotime( $job['paused']['next_try_at'] ) - strtotime( $job['paused']['since'] ), 1 );
		$this->assertSame(
			'Paused: UnSpar cannot translate right now. SiteChorus tries again at ' . wp_date( (string) get_option( 'time_format' ), (int) strtotime( $job['paused']['next_try_at'] ) ) . ' and goes on by itself when UnSpar works again. Nothing waiting was charged.',
			$job['paused']['sentence']
		);
		$this->assertEqualsWithDelta( 300, $this->next_action_in( $run ), 5, 'The next action comes with the next try.' );

		$listed = $this->data( $this->api( 'GET', '/jobs', array( 'status' => 'running' ) ) )['items'];
		$this->assertSame( $job['paused'], $listed[0]['paused'], 'The run lists say it too.' );

		// Needs attention and Activity.
		$rows = $this->paused_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'A run into German is paused: UnSpar cannot translate right now. It goes on by itself when UnSpar works again.', $rows[0]['sentence'] );
		$this->assertSame( array( 'de', null ), array( $rows[0]['edition'], $rows[0]['object'] ) );
		$this->assertSame( array( 'Open the run', 'GET /jobs/' . $run ), array( $rows[0]['action']['label'], $rows[0]['action']['api'] ) );
		$this->assertArrayNotHasKey( 'secondary', $rows[0] );

		$lines = $this->pause_lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( 'A run into German paused because UnSpar could not translate.', $lines[0]['message'] );
		$this->assertSame( array( 'runs', 'de' ), array( $lines[0]['kind'], $lines[0]['edition'] ) );

		// UnSpar works again: the next try and the run's usual work finish all ten pages.
		$this->outage( false );
		$this->pass_time( $run );
		$job = $this->work_unspar( $run );

		$this->assertSame( Job::DONE, $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array_fill( 0, 10, 'done' ), self::statuses( $job ) );
		$this->assertNull( $job['paused'] );
		$this->assertLessThanOrEqual( $job['reserved'], $job['spent'], 'It cost no more than the confirmed estimate.' );
		$this->assertSame( array(), $this->paused_rows(), 'The row goes when the pause ends.' );
		$this->assertCount( 1, $this->pause_lines(), 'No line says that it goes on.' );

		foreach ( $posts as $post ) {
			$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		}
	}

	public function test_nothing_is_sent_before_the_next_try_whichever_action_asks(): void {
		$run  = $this->paused_run( $this->notes( 2 ) );
		$sent = count( $this->unspar->requests );

		// The hourly upkeep gives a run without a waiting action a new one that comes at once.
		as_unschedule_all_actions( Runner::HOOK, array( $run ), 'sitechorus' );
		Runner::upkeep();
		$this->assertTrue( as_next_scheduled_action( Runner::HOOK, array( $run ), 'sitechorus' ), 'An action that comes at once.' );
		as_unschedule_all_actions( Runner::HOOK, array( $run ), 'sitechorus' );

		$this->poll_now( $run );

		$this->assertCount( $sent, $this->unspar->requests, 'It asks UnSpar nothing.' );
		$this->assertSame( array( 'waiting', 'waiting' ), self::statuses( $this->job( $run ) ) );
		$this->assertEqualsWithDelta( 300, $this->next_action_in( $run ), 5, 'It leaves the next action at the time of the next try.' );
	}

	public function test_each_try_sends_one_request_and_the_waits_grow(): void {
		$run   = $this->paused_run( $this->notes( 3 ) );
		$since = $this->pause_of( $run )?->since;
		$waits = array();

		for ( $try = 2; $try <= 5; $try++ ) {
			$this->pass_time( $run );
			$sent = count( $this->submissions() );

			// More actions than a try needs: the run still sends one request.
			$this->send_and_read( $run );
			$this->send_and_read( $run );

			$pause = $this->pause_of( $run );
			$this->assertNotNull( $pause );
			$this->assertSame( $try, $pause->tries );
			$this->assertSame( $sent + 1, count( $this->submissions() ), 'One request per try.' );
			$waits[] = (int) round( $pause->seconds_left( time() ) / 60 );
		}

		$this->assertSame( array( 15, 30, 60, 60 ), $waits );
		$this->assertNotNull( $since );
		$this->assertCount( 1, $this->pause_lines(), 'The whole pause is one line in Activity.' );
		$this->assertSame( 0, $this->job( $run )['spent'] );

		$this->outage( false );
		$this->pass_time( $run );
		$this->assertSame( array( 'done', 'done', 'done' ), self::statuses( $this->work_unspar( $run ) ) );
	}

	public function test_translated_items_of_the_request_that_paused_the_run_are_applied(): void {
		$posts = $this->notes( 3 );
		$run   = $this->start_unspar( $posts )['job'];

		// UnSpar cannot translate the first post's parts, and answers one post per read.
		$this->unspar->fail_segment( '#.#', 'provider_unavailable', self::PARTS );
		$this->unspar->script( array( 'batches_per_poll' => 1 ) );

		$this->send_and_read( $run );
		$this->assertSame( array( 'waiting', 'running', 'running' ), self::statuses( $this->job( $run ) ) );
		$this->assertNotNull( $this->pause_of( $run ), 'It pauses as soon as the item comes back.' );

		$pause = $this->pause_of( $run );
		$this->poll_now( $run );
		$this->poll_now( $run );
		$job = $this->job( $run );

		$this->assertSame( array( 'waiting', 'done', 'done' ), self::statuses( $job ), (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( 1, $this->submissions(), 'The request was read to its end, and nothing new was sent.' );
		$this->assertEquals( $pause, $this->pause_of( $run ), 'What the same request still brought back changes nothing about the pause.' );
		$this->assertSame( (int) $this->requests_of( $run )[0]['charged'], $job['spent'], 'Only the translated items were charged.' );

		// The item that waited goes with the next try, within what the estimate still covers.
		$this->pass_time( $run );
		$job = $this->work_unspar( $run );

		$this->assertSame( array( 'done', 'done', 'done' ), self::statuses( $job ), (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( 2, $this->submissions() );
		$this->assertLessThanOrEqual( $job['reserved'], $job['spent'] );
	}

	public function test_results_that_waited_for_the_next_action_are_applied_while_the_run_is_paused(): void {
		$posts = $this->notes( 3 );
		$run   = $this->start_unspar( $posts )['job'];

		$this->unspar->fail_segment( '#.#', 'provider_unavailable', self::PARTS );
		$this->poll_now( $run, 0.0 );
		$this->assertNull( $this->pause_of( $run ), 'The first action only sends the request.' );

		// No time left to apply anything: the two translated posts wait with their results.
		$this->poll_now( $run, 0.0 );
		$this->assertNotNull( $this->pause_of( $run ) );
		$this->assertNotContains( 'failed', self::statuses( $this->job( $run ) ) );
		$this->assertNotContains( 'done', self::statuses( $this->job( $run ) ) );

		for ( $i = 0; $i < 4; $i++ ) {
			$this->take_action( $run );
			$this->poll_now( $run, 0.0 );
		}

		$job = $this->job( $run );
		$this->assertSame( array( 'waiting', 'done', 'done' ), self::statuses( $job ), (string) wp_json_encode( $job['items'] ) );
		$this->assertNotNull( $job['paused'] );
		$this->assertCount( 1, $this->submissions() );
		$this->assertEqualsWithDelta( 300, $this->next_action_in( $run ), 5 );
	}

	public function test_an_item_with_some_parts_translated_fails_as_before_and_does_not_pause_the_run(): void {
		$posts = $this->notes( 2 );
		$run   = $this->start_unspar( $posts )['job'];

		$this->unspar->fail_segment( '#.#', 'provider_unavailable', 1 );
		$job = $this->work_unspar( $run );

		$this->assertSame( array( 'failed', 'done' ), self::statuses( $job ) );
		$this->assertSame( 'sitechorus_source_failed', $job['items'][0]['error']['code'] );
		$this->assertNull( $job['paused'] );
		$this->assertSame( array(), $this->pause_lines() );
	}

	public function test_unspar_not_answering_when_a_request_is_sent_is_sent_again_and_does_not_pause(): void {
		$run = $this->start_unspar( $this->notes( 2 ) )['job'];

		$this->unspar->fail( '#^/api/v1/translation-jobs$#', 'timeout', 1 );
		$this->action( $run );

		$this->assertNull( $this->pause_of( $run ) );
		$this->assertSame( 'dispatching', $this->requests_of( $run )[0]['status'], 'The same request goes again.' );

		$job = $this->work_unspar( $run );
		$this->assertSame( array( 'done', 'done' ), self::statuses( $job ) );
		$this->assertCount( 1, $this->requests_of( $run ) );
	}

	public function test_a_try_that_cannot_even_ask_for_the_price_keeps_the_run_paused(): void {
		$run = $this->paused_run( $this->notes( 2 ) );

		// The items go in a request the estimate did not plan, so the try asks for its price first.
		$this->pass_time( $run );
		$this->unspar->fail( '#^/api/v1/translation-jobs/estimate$#', 503, 1 );
		$this->poll_now( $run );

		$job = $this->job( $run );
		$this->assertSame( array( 'waiting', 'waiting' ), self::statuses( $job ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 2, $this->pause_of( $run )?->tries );
		$this->assertCount( 1, $this->submissions() );

		$this->outage( false );
		$this->pass_time( $run );
		$this->assertSame( array( 'done', 'done' ), self::statuses( $this->work_unspar( $run ) ) );
	}

	public function test_a_pause_that_starts_again_after_something_was_translated_is_a_new_pause(): void {
		$run = $this->paused_run( $this->notes( 2 ) );

		// The try translates the first post; then UnSpar is down again.
		$this->pass_time( $run );
		$this->unspar->script(
			array(
				'outage'           => false,
				'batches_per_poll' => 1,
			)
		);
		$this->send_and_read( $run );
		$this->assertSame( array( 'done', 'running' ), self::statuses( $this->job( $run ) ) );
		$this->assertNull( $this->pause_of( $run ), 'Anything translated ends the pause.' );

		$this->outage();
		$this->poll_now( $run );

		$this->assertSame( 1, $this->pause_of( $run )?->tries );
		$this->assertCount( 2, $this->pause_lines(), 'One line per pause.' );
	}

	public function test_a_run_paused_for_a_day_fails_its_items_and_a_retry_works(): void {
		$posts = $this->notes( 2 );
		$run   = $this->paused_run( $posts );

		$this->pass_time( $run, DAY_IN_SECONDS );
		$this->send_and_read( $run );
		$this->poll_now( $run );

		$job = $this->job( $run );
		$this->assertSame( Job::FAILED, $job['status'] );
		$this->assertNull( $job['paused'] );
		$this->assertSame( 0, $job['spent'] );

		foreach ( $job['items'] as $item ) {
			$this->assertSame( 'failed', $item['status'] );
			$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
			$this->assertSame( 'UnSpar did not finish these items within a day. Retry failed items.', $item['error']['message'] );
			$this->assertSame( 'no', $item['error']['details']['charged'] );
		}

		$this->assertSame( array(), $this->paused_rows() );

		$this->outage( false );
		$body     = array( 'selection' => array( 'job_items_failed_of' => $run ) );
		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body ) );
		$started  = $this->data( $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $estimate['id'] ) ) );

		$this->assertSame( array( 'done', 'done' ), self::statuses( $this->work_unspar( (string) $started['job']['id'] ) ) );
	}

	public function test_a_pause_that_gives_up_while_a_post_is_at_unspar_no_longer_says_the_run_is_paused(): void {
		$run = $this->paused_run( $this->notes( 2 ) );

		// A day later the try comes back unavailable for the first post while UnSpar still has the second, and the pause gives up.
		$this->unspar->script( array( 'batches_per_poll' => 1 ) );
		$this->pass_time( $run, DAY_IN_SECONDS );
		$this->send_and_read( $run );

		$job = $this->job( $run );
		$this->assertCount( 2, $this->submissions(), 'The try went.' );
		$this->assertSame( array( 'failed', 'running' ), self::statuses( $job ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 'UnSpar did not finish these items within a day. Retry failed items.', $job['items'][0]['error']['message'] );
		$this->assertSame( Job::RUNNING, $job['status'], 'The second post is still at UnSpar.' );
		$this->assertNull( $job['paused'], 'The run waits for nothing any more.' );
		$this->assertNull( $this->pause_of( $run ) );
		$this->assertSame( array(), $this->paused_rows() );
	}

	public function test_a_try_that_ends_unclear_ends_the_pause(): void {
		// UnSpar's server takes one of these posts per request, so the estimate plans a request for each.
		$this->unspar->limit_body( 9000 );
		$posts = array( $this->post_of( 'Watering cans', 5500 ), $this->post_of( 'Rain barrels', 5500 ) );
		$run   = $this->start_unspar( $posts )['job'];
		$this->assertCount( 2, ( new JobsTable() )->find( $run )?->estimate['remote']['requests'] ?? array() );

		$this->outage();
		$this->send_and_read( $run );
		$this->assertNotNull( $this->pause_of( $run ) );
		$this->assertSame( array( 'waiting', 'waiting' ), self::statuses( $this->job( $run ) ) );

		// The try is the second planned request. It gets no answer, twice: it ends unclear, and nothing tells whether UnSpar is back.
		// Each action has time for one step only. Otherwise the last one would also send the first post and, whenever a second
		// passes, read that UnSpar is still down, and the run would rightly pause again.
		$this->pass_time( $run );
		$this->unspar->fail( '#^/api/v1/translation-jobs$#', 'timeout', 2 );

		for ( $i = 0; $i < 4; $i++ ) {
			if ( in_array( 'failed', self::statuses( $this->job( $run ) ), true ) ) {
				break;
			}

			$this->take_action( $run );
			$this->poll_now( $run, 0.0 );
		}

		$job = $this->job( $run );
		$this->assertSame( 'failed', self::statuses( $job )[1], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 'sitechorus_outcome_unclear', $job['items'][1]['error']['code'] );
		$this->assertContains( self::statuses( $job )[0], array( 'waiting', 'running' ), 'The first post goes as usual.' );
		$this->assertSame( Job::RUNNING, $job['status'] );
		$this->assertNull( $job['paused'], 'No try time in the past that says the run is paused.' );
		$this->assertNull( $this->pause_of( $run ) );
		$this->assertSame( array(), $this->paused_rows() );
	}

	/**
	 * A published post of one paragraph of so many characters.
	 *
	 * @param string $title      Title.
	 * @param int    $characters Characters.
	 * @return int
	 */
	private function post_of( string $title, int $characters ): int {
		$text = "{$title}:";

		while ( mb_strlen( $text ) < $characters ) {
			$text .= ' Gartenbewässerungsanlagenwartung';
		}

		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>" . mb_substr( $text, 0, $characters ) . "</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	public function test_a_paused_run_can_be_stopped(): void {
		$run  = $this->paused_run( $this->notes( 2 ) );
		$sent = count( $this->submissions() );

		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $run . '/cancel' )->get_status() );
		$this->assertNull( $this->job( $run )['paused'], 'A stopped run waits for nothing.' );
		$this->assertSame( array(), $this->paused_rows() );

		$job = $this->work_unspar( $run );
		$this->assertSame( Job::CANCELLED, $job['status'] );
		$this->assertSame( array( 'cancelled', 'cancelled' ), self::statuses( $job ) );
		$this->assertCount( $sent, $this->submissions() );
		$this->assertNull( ( new JobsTable() )->find( $run )?->paused );
	}

	public function test_an_automatic_update_pauses_too(): void {
		add_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		delete_option( AutoUpdateQueue::OPTION );

		try {
			$post = $this->notes( 1 )[0];
			$this->assertSame( array( 'done' ), self::statuses( $this->work_unspar( $this->start_unspar( array( $post ) )['job'] ) ) );
			$target = (int) ( new Sync() )->member_for( $post, 'de' )?->ref->id;
			wp_update_post(
				array(
					'ID'          => $target,
					'post_status' => 'publish',
				)
			);

			$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) )->get_status() );
			wp_update_post(
				array(
					'ID'         => $post,
					'post_title' => 'Note 1 on beets and carrots',
				)
			);

			$run = (string) ( new AutoUpdates() )->run( 'unspar', 'de' );
			$this->outage();
			$this->send_and_read( $run );

			$job = $this->job( $run );
			$this->assertSame( 'automatic', $job['by']['channel'] );
			$this->assertSame( array( 'waiting' ), self::statuses( $job ) );
			$this->assertSame( 'unspar', $job['paused']['source'] ?? null );

			$this->outage( false );
			$this->pass_time( $run );
			$this->assertSame( array( 'done' ), self::statuses( $this->work_unspar( $run ) ) );
			$this->assertStringContainsString( 'carrots', (string) get_post_field( 'post_title', $target ) );
		} finally {
			remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		}
	}

	public function test_a_run_with_wordpress_ai_pauses_after_an_items_third_attempt(): void {
		$run = $this->start_ai( $this->notes( 2 ) );

		// Both items are tried in turn; the first one's third attempt pauses the run.
		$this->ai->queue = array_fill( 0, 5, 'unavailable' );
		$job             = $this->work( $run, null, 6 );

		$this->assertCount( 5, $this->ai->calls );
		$this->assertSame( array( 'waiting', 'waiting' ), self::statuses( $job ) );
		$this->assertStringStartsWith( 'Paused: WordPress AI cannot translate right now.', $job['paused']['sentence'] );
		$this->assertSame( 0, $job['spent'] );

		// A try sends one item with a single attempt.
		$this->ai->queue = array( 'unavailable' );
		$this->pass_time( $run );
		$this->work( $run, null, 4 );
		$this->assertCount( 6, $this->ai->calls );
		$this->assertSame( 2, $this->pause_of( $run )?->tries );

		$this->pass_time( $run );
		$job = $this->work( $run );
		$this->assertSame( array( 'done', 'done' ), self::statuses( $job ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 8, count( $this->ai->calls ) );
	}

	public function test_a_rate_limit_fails_the_item_and_does_not_pause_the_run(): void {
		$run             = $this->start_ai( $this->notes( 1 ) );
		$this->ai->queue = array( 'rate_limit', 'rate_limit', 'rate_limit' );

		$job = $this->work( $run );
		$this->assertSame( array( 'failed' ), self::statuses( $job ) );
		$this->assertSame( 'sitechorus_rate_limited', $job['items'][0]['error']['code'] );
		$this->assertSame( array(), $this->pause_lines() );
	}

	public function test_while_the_next_try_runs_the_sentence_says_so(): void {
		$run   = $this->paused_run( $this->notes( 1 ) );
		$pause = $this->pause_of( $run );
		$this->assertInstanceOf( RunPause::class, $pause );

		$this->pass_time( $run );
		$this->assertSame(
			'Paused: UnSpar cannot translate right now. SiteChorus is trying again now and goes on by itself when UnSpar works again. Nothing waiting was charged.',
			$this->job( $run )['paused']['sentence']
		);
	}
}
