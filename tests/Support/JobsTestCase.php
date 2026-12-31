<?php
/**
 * Base class for tests of translation runs.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Jobs\RunPause;
use SiteChorus\Jobs\Runner;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Sources\SourceChecks;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Storage\JobsTable;
use WP_REST_Response;

/**
 * Posts in each format, a German edition, an administrator logged in with
 * an application password, and WordPress AI backed by the fake AI client.
 * Helpers estimate and start runs over the API and work through them as
 * Action Scheduler would, one action at a time.
 */
abstract class JobsTestCase extends SegmentsApiTestCase {

	/**
	 * The fake AI client behind WordPress AI.
	 *
	 * @var FakeAiClient
	 */
	protected FakeAiClient $ai;

	/**
	 * The filter that installs it.
	 *
	 * @var \Closure
	 */
	private \Closure $install;

	public function set_up(): void {
		parent::set_up();

		$this->ai      = new FakeAiClient();
		$ai            = $this->ai;
		$this->install = static function ( array $sources ) use ( $ai ): array {
			$sources[ WordPressAiSource::ID ] = new WordPressAiSource( $ai );

			return $sources;
		};

		add_filter( 'sitechorus_sources', $this->install );
		delete_option( SourceChecks::OPTION );
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_sources', $this->install );

		parent::tear_down();
	}

	/**
	 * A dry run of a run start, which stores the estimate of a paid source.
	 *
	 * @param array<string,mixed> $body Body.
	 * @return array<string,mixed>
	 */
	protected function estimate( array $body ): array {
		$response = $this->api( 'POST', '/jobs', array(), $body + array( 'dry_run' => true ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Estimate, then start with the estimate.
	 *
	 * @param array<string,mixed> $body Body.
	 * @return array<string,mixed> The start's answer.
	 */
	protected function start_confirmed( array $body ): array {
		$estimate = $this->estimate( $body );
		$response = $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $estimate['estimate']['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Start a run with WordPress AI for posts and editions, confirmed.
	 *
	 * @param list<int>    $ids      Posts.
	 * @param list<string> $editions Editions.
	 * @param array<string,mixed> $more More fields.
	 * @return string Run ID.
	 */
	protected function start_ai( array $ids, array $editions = array( 'de' ), array $more = array() ): string {
		return (string) $this->start_confirmed(
			array(
				'selection' => array( 'ids' => $ids ),
				'editions'  => $editions,
				'source'    => 'wordpress-ai',
			) + $more
		)['job']['id'];
	}

	/**
	 * Work through a run as Action Scheduler would: one action after the
	 * other, until it ends.
	 *
	 * @param string     $job_id  Run ID.
	 * @param float|null $budget  Seconds per action.
	 * @param int        $actions Most actions.
	 * @return array<string,mixed> The run as `GET /jobs/{id}` shows it.
	 */
	protected function work( string $job_id, ?float $budget = null, int $actions = 50 ): array {
		$job = $this->job( $job_id );

		while ( in_array( $job['status'], array( 'queued', 'running' ), true ) && $actions-- > 0 ) {
			$this->action( $job_id, $budget );
			$this->clear_retry_waits( $job_id );
			$job = $this->job( $job_id );
		}

		return $job;
	}

	/**
	 * Work through a run as Action Scheduler's async request does on a live
	 * site: each action through its callback, in a request that has no
	 * logged-in user and is neither WP-Cron nor WP-CLI. The tests' own
	 * requests stay the administrator's.
	 *
	 * @param string $job_id  Run ID.
	 * @param int    $actions Most actions.
	 * @return array<string,mixed> The run as `GET /jobs/{id}` shows it.
	 */
	protected function work_unattended( string $job_id, int $actions = 50 ): array {
		$job = $this->job( $job_id );

		while ( in_array( $job['status'], array( 'queued', 'running' ), true ) && $actions-- > 0 ) {
			$user = get_current_user_id();
			wp_set_current_user( 0 );

			try {
				Runner::run_scheduled( $job_id );
			} finally {
				wp_set_current_user( $user );
			}

			$this->clear_retry_waits( $job_id );
			$job = $this->job( $job_id );
		}

		return $job;
	}

	/**
	 * An administrator who may post any HTML: on a network, a super admin.
	 *
	 * @return int
	 */
	protected function unrestricted_admin(): int {
		$user = $this->admin();

		if ( is_multisite() ) {
			grant_super_admin( $user );
		}

		return $user;
	}

	/**
	 * An administrator of the site who may not post unfiltered HTML: on a
	 * network every site administrator, on a single site one whose right
	 * WordPress takes away (as `DISALLOW_UNFILTERED_HTML` does).
	 *
	 * @return int
	 */
	protected function restricted_admin(): int {
		$user = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);

		add_filter(
			'map_meta_cap',
			static fn ( array $caps, string $cap, int $user_id ): array => 'unfiltered_html' === $cap && $user_id === $user ? array( 'do_not_allow' ) : $caps,
			10,
			3
		);

		$this->assertFalse( user_can( $user, 'unfiltered_html' ) );

		return $user;
	}

	/**
	 * One action of the runner.
	 *
	 * @param string     $job_id Run ID.
	 * @param float|null $budget Seconds per action.
	 */
	protected function action( string $job_id, ?float $budget = null ): void {
		( new Runner( null, null, null, null, null, $budget ) )->run( $job_id );
	}

	/**
	 * Take a run's waiting action out of the queue, as Action Scheduler
	 * does when it runs it, so `next_action_in()` tells the one the run
	 * schedules next.
	 *
	 * @param string $job_id Run ID.
	 */
	protected function take_action( string $job_id ): void {
		as_unschedule_all_actions( Runner::HOOK, array( $job_id ), ScheduledEvents::ACTION_GROUP );
	}

	/**
	 * A run as `GET /jobs/{id}` shows it.
	 *
	 * @param string $job_id Run ID.
	 * @return array<string,mixed>
	 */
	protected function job( string $job_id ): array {
		$response = $this->api( 'GET', '/jobs/' . $job_id );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Let items waiting for a retry go now, as if the backoff had passed.
	 *
	 * @param string $job_id Run ID.
	 */
	protected function clear_retry_waits( string $job_id ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET not_before = NULL WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_items', $job_id ) );
	}

	/**
	 * Let time pass for a paused run: its pause, its requests and its next
	 * action move into the past together.
	 *
	 * @param string   $job_id  Run ID.
	 * @param int|null $seconds Seconds, null for just until the next try.
	 */
	protected function pass_time( string $job_id, ?int $seconds = null ): void {
		global $wpdb;

		$pause = $this->pause_of( $job_id );
		$this->assertNotNull( $pause, 'The run is paused.' );

		$seconds ??= $pause->seconds_left( time() ) + 1;
		$earlier   = static fn ( string $time ): string => gmdate( 'Y-m-d H:i:s', (int) strtotime( $time . ' UTC' ) - $seconds );

		( new JobsTable() )->update( $job_id, array( 'paused' => new RunPause( $earlier( $pause->since ), $earlier( $pause->next_try_at ), $pause->reason, $pause->source, $pause->tries ) ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = DATE_SUB( created_at, INTERVAL %d SECOND ) WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', $seconds, $job_id ) );
	}

	/**
	 * A run's pause as it is stored.
	 *
	 * @param string $job_id Run ID.
	 * @return RunPause|null
	 */
	protected function pause_of( string $job_id ): ?RunPause {
		return ( new JobsTable() )->find( $job_id )?->paused;
	}

	/**
	 * The seconds until a run's next action, null when none is scheduled.
	 *
	 * @param string $job_id Run ID.
	 * @return int|null
	 */
	protected function next_action_in( string $job_id ): ?int {
		$next = as_next_scheduled_action( Runner::HOOK, array( $job_id ), ScheduledEvents::ACTION_GROUP );

		return is_int( $next ) ? $next - time() : null;
	}

	/**
	 * The whole loop on one format, as the API drives it:
	 *
	 * 1. an agent creates the German translation and publishes it;
	 * 2. the original changes (changed, moved, added and removed parts, and
	 *    a new title);
	 * 3. two German parts are edited by hand (one whose original then
	 *    changes, one whose original is removed);
	 * 4. an update run with WordPress AI translates only the changed and new
	 *    parts, moves the moved one, removes the removed one, and keeps the
	 *    hand edits as decisions;
	 * 5. `take` settles one decision with a one-part run, `keep` the other;
	 * 6. the published translation ends up to date.
	 *
	 * Case keys as in the sync cycle: `fixture`, `title`, `new_title`,
	 * `hand`, `edits`, `changed`, `added`, `removed`, `conflicts`, `order`.
	 *
	 * @param array<string,mixed> $loop Case.
	 * @return int The translation.
	 */
	protected function run_scenario( array $loop ): int {
		$source = $this->format_post( $loop['fixture'], $loop['title'] );

		// 1. The agent's translation, published.
		$created = $this->translate_over_api( $source );
		$target  = (int) $created['translation']['id'];
		$this->assertSame( 'up_to_date', $created['status'] );
		$this->assertSame( 'publish', get_post_status( $target ) );

		// 3. Hand edits (before the original changes, so they are the person's own text).
		$this->edit_parts( $target, $loop['hand'] );

		// 2. The original changes.
		$this->edit( $source, $loop['edits'], $loop['new_title'] );
		$report = $this->sync_report( $source );
		$this->assertSame( 'outdated', $report['status'] );
		$this->assertCount( count( $loop['conflicts'] ), $report['conflicts'] );

		// 4. An update now with WordPress AI: the last update came from the agent, so the source is named.
		$required = $this->api( 'POST', '/content/post/' . $source . '/sync', array(), array( 'edition' => 'de' ) );
		$this->assert_error( $required, 400, 'sitechorus_source_required' );

		$body = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$dry  = $this->data( $this->api( 'POST', '/content/post/' . $source . '/sync', array(), $body + array( 'dry_run' => true ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertNull( $dry['job'] );
		$this->assertSame( count( $loop['changed'] ) + count( $loop['added'] ), $dry['estimate']['segments'] );
		$this->assertSame( count( $loop['conflicts'] ), $dry['estimate']['kept'], 'Parts edited by hand are kept and not counted.' );
		$this->assertStringContainsString( 'edited by hand', $dry['estimate']['sentence'] );
		$this->assertSame( array(), $this->ai->calls, 'An estimate sends nothing.' );

		$started = $this->api( 'POST', '/content/post/' . $source . '/sync', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$run  = $this->work( (string) $this->data( $started )['job']['id'] );
		$item = $run['items'][0];

		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( 'kept_for_decision', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( count( $loop['changed'] ) + count( $loop['added'] ), $item['parts_updated'] );
		$this->assertSame( count( $loop['conflicts'] ), $item['parts_kept'] );

		$sent = array();
		foreach ( $this->ai->calls as $call ) {
			foreach ( json_decode( $call['prompt'], true )['parts'] as $part ) {
				$sent[] = $part['text'];
			}
		}
		$expected = array_merge( $loop['changed'], $loop['added'] );
		sort( $sent );
		sort( $expected );
		$this->assertSame( $expected, $sent, 'Only the changed and new parts were sent.' );

		$text = $this->segmented( $target )->content()->content . (string) get_post_field( 'post_title', $target );
		foreach ( $loop['hand'] as $hand_text ) {
			$this->assertStringContainsString( $hand_text, $text, 'The text edited by hand stays.' );
		}
		foreach ( $loop['removed'] as $removed ) {
			$this->assertStringNotContainsString( 'DE ' . $removed, $text, 'The removed part is gone.' );
		}
		$this->assertLessThan( strpos( $text, $loop['order'][1] ), strpos( $text, $loop['order'][0] ), 'The moved part kept its translation and moved.' );
		$this->assertSame( 'DE ' . $loop['new_title'], get_post_field( 'post_title', $target ) );

		$report = $this->sync_report( $source );
		$this->assertSame( 'outdated', $report['status'] );
		$reasons = array_column( $report['conflicts'], 'key', 'reason' );
		$this->assertSame( array_keys( $loop['conflicts'] ), array_keys( $reasons ) );

		// 5. Take a new translation of the changed part; keep the part the original removed.
		$take            = array(
			'edition'    => 'de',
			'key'        => $reasons['changed'],
			'resolution' => 'take',
			'source'     => 'wordpress-ai',
		);
		$this->ai->calls = array();
		$dry             = $this->data( $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take + array( 'dry_run' => true ) ) );
		$this->assertSame( 1, $dry['estimate']['segments'], 'A take is a one-part run.' );

		$took = $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $took->get_status(), (string) wp_json_encode( $took->get_data() ) );
		$this->assertSame( 'take', $this->data( $took )['job']['operation'] );
		$take_run = $this->work( (string) $this->data( $took )['job']['id'] );
		$this->assertSame( 'done', $take_run['status'] );
		$this->assertCount( 1, $this->ai->keys_sent() );
		$this->assertSame( array( $reasons['changed'] ), $this->ai->keys_sent() );

		$kept = $this->api(
			'POST',
			'/content/post/' . $source . '/conflicts',
			array(),
			array(
				'edition'    => 'de',
				'key'        => $reasons['removed_in_original'],
				'resolution' => 'keep',
			)
		);
		$this->assertSame( 200, $kept->get_status(), (string) wp_json_encode( $kept->get_data() ) );

		// 6. Up to date and still published.
		$report = $this->sync_report( $source );
		$this->assertSame( 'up_to_date', $report['status'], (string) wp_json_encode( $report ) );
		$this->assertSame( array(), $report['conflicts'] );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$text = $this->segmented( $target )->content()->content;
		$this->assertCount( 1, array_filter( $loop['hand'], static fn ( string $hand_text ): bool => str_contains( $text, $hand_text ) ), 'The taken part has a new translation; the kept one stays.' );

		return $target;
	}

	/**
	 * A blocks post with as many paragraphs as given, beyond one call's size.
	 *
	 * @param int $paragraphs   Paragraphs.
	 * @param int $linked_every Every so many paragraphs has a link (a marker), 0 for none.
	 * @return int
	 */
	protected function long_post( int $paragraphs, int $linked_every = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => 'A long post',
				'post_content' => self::paragraphs( 1, $paragraphs, $linked_every ),
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * Block paragraphs.
	 *
	 * @param int $from         First number.
	 * @param int $to           Last number.
	 * @param int $linked_every Every so many paragraphs has a link, 0 for none.
	 * @return string
	 */
	protected static function paragraphs( int $from, int $to, int $linked_every = 0 ): string {
		$content = '';

		for ( $i = $from; $i <= $to; $i++ ) {
			$text     = $linked_every > 0 && 0 === $i % $linked_every
				? "Paragraph number {$i} about the <a href=\"https://garden.example/{$i}\">garden</a>."
				: "Paragraph number {$i} about the garden.";
			$content .= "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->\n\n";
		}

		return $content;
	}

	/**
	 * The key of a post's part whose text contains a phrase.
	 *
	 * @param int    $post_id Post.
	 * @param string $phrase  Phrase.
	 * @return string
	 */
	protected function key_of( int $post_id, string $phrase ): string {
		foreach ( $this->segmented( $post_id )->segments() as $segment ) {
			if ( str_contains( $segment->text, $phrase ) ) {
				return $segment->key;
			}
		}

		$this->fail( 'No part contains "' . $phrase . '".' );
	}

	/**
	 * The error code of a response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return string
	 */
	protected function code( WP_REST_Response $response ): string {
		$data = $this->data( $response );

		return (string) ( $data['code'] ?? '' );
	}
}
