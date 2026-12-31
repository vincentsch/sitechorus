<?php
/**
 * What a run with DeepL does when DeepL refuses, limits, fails once or
 * answers unclearly: each failure in one plain sentence with its next step,
 * the retryable ones retried by the runner's waits, and an unclear outcome
 * never sent again by itself. While DeepL is down the run pauses
 * (`DeepLPausedRunsTest`).
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeDeepL;

final class DeepLFailuresTest extends DeepLTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->save_key();
	}

	/**
	 * A published post of two plain paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function post( string $title = 'Herb spiral' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Water the beds in the morning.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Mulch keeps the soil moist.</p>\n<!-- /wp:paragraph -->",
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * Start a run of posts with DeepL, script the fake, and work the run
	 * with every wait passed at once.
	 *
	 * @param list<int>     $posts  Posts.
	 * @param callable|null $script Changes to the fake after the start.
	 * @return array<string,mixed> The run.
	 */
	private function run_failing( array $posts, ?callable $script = null ): array {
		$job = $this->start_deepl( $posts );

		if ( null !== $script ) {
			$script( $this->deepl );
		}

		$this->deepl->requests = array();

		return $this->work( $job );
	}

	public function test_a_key_deepl_no_longer_accepts_fails_the_items_and_later_runs_before_they_start(): void {
		$run = $this->run_failing(
			array( $this->post( 'Herb spiral' ), $this->post( 'Raised beds' ) ),
			static fn ( FakeDeepL $deepl ) => $deepl->revoke_key( FakeDeepL::FREE_KEY )
		);

		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( array( 'POST /v2/translate' ), $this->calls(), 'The refused key is not sent again for the next item.' );
		$this->assertSame( 0, $run['spent'] );

		foreach ( $run['items'] as $item ) {
			$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
			$this->assertSame( 'DeepL no longer accepts the saved key.', $item['error']['message'] );
			$this->assertSame( 'refused', $item['error']['details']['reason'] );
			$this->assertSame( 'no', $item['error']['details']['charged'] );
			$this->assertSame( 'Check the settings of DeepL before you retry.', $item['error']['next_step']['text'] );
			$this->assertSame( 'Open DeepL settings', $item['error']['next_step']['link']['label'] );
			$this->assertStringContainsString( 'tab=sources', $item['error']['next_step']['link']['url'] );
			$this->assertStringNotContainsString( 'Authorization failure', (string) wp_json_encode( $item ), 'DeepL\'s own text stays out.' );
		}

		$this->assertSame( 'key_refused', $this->data( $this->api( 'GET', '/sources/deepl' ) )['reason'] );

		$error = $this->assert_error( $this->api( 'POST', '/jobs', array(), self::deepl_body( array( $this->post() ) ) + array( 'dry_run' => true ) ), 409, 'sitechorus_source_unavailable' );
		$this->assertSame( 'key_refused', $error['data']['details']['reason'] );
	}

	public function test_a_used_up_plan_fails_each_item_once_with_the_plan_as_next_step(): void {
		$run = $this->run_failing(
			array( $this->post( 'Herb spiral' ), $this->post( 'Raised beds' ) ),
			static fn ( FakeDeepL $deepl ) => $deepl->set_usage( FakeDeepL::FREE_KEY, 500000, 500000 )
		);

		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( array( 'POST /v2/translate', 'POST /v2/translate' ), $this->calls(), 'Each item fails on its own, never retried.' );
		$this->assertSame( 0, $run['spent'] );

		foreach ( $run['items'] as $item ) {
			$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
			$this->assertSame( 'Your DeepL plan has no characters left.', $item['error']['message'] );
			$this->assertSame( 'quota_exceeded', $item['error']['details']['reason'] );
			$this->assertSame( 'Retry the failed items when your plan has characters again, or change your plan in your DeepL account.', $item['error']['next_step']['text'] );
			$this->assertSame( 'Open Translation sources', $item['error']['next_step']['link']['label'] );
		}

		$this->assertTrue( $this->data( $this->api( 'GET', '/sources/deepl' ) )['ready'], 'The key still works.' );
	}

	public function test_rate_limits_an_unavailable_service_and_a_refused_connection_are_retried(): void {
		foreach ( array( 429, 529, 503, 'refused' ) as $failure ) {
			$run = $this->run_failing( array( $this->post() ), static fn ( FakeDeepL $deepl ) => $deepl->fail( '#^/v2/translate$#', $failure ) );

			$this->assertSame( 'done', $run['status'], $failure . ': ' . wp_json_encode( $run['items'] ) );
			$this->assertCount( 2, $this->translations(), $failure . ': retried once after the wait.' );
			$this->assertSame( $run['reserved'], $run['spent'], $failure . ': the failed call counted nothing.' );
		}

		// Three times in a row: the item fails and says to wait.
		$run  = $this->run_failing( array( $this->post() ), static fn ( FakeDeepL $deepl ) => $deepl->fail( '#^/v2/translate$#', 429, 3 ) );
		$item = $run['items'][0];

		$this->assertSame( 'failed', $run['status'] );
		$this->assertCount( 3, $this->translations() );
		$this->assertSame( 'sitechorus_rate_limited', $item['error']['code'] );
		$this->assertSame( 'DeepL asked to slow down, so nothing was translated.', $item['error']['message'] );
		$this->assertSame( 'no', $item['error']['details']['charged'] );
		$this->assertSame( 'Wait a few minutes before you retry; the provider limits how many requests it takes.', $item['error']['next_step']['text'] );
		$this->assertSame( 0, $run['spent'] );
	}

	public function test_an_unclear_outcome_stays_counted_and_is_never_sent_again_by_itself(): void {
		$cases = array(
			504       => 'DeepL did not answer in time. The texts may have been translated and counted against your DeepL plan, so they are not sent again.',
			'timeout' => 'The connection to DeepL timed out or broke after the texts were sent. They may have been translated and counted against your DeepL plan, so they are not sent again.',
		);

		foreach ( $cases as $failure => $sentence ) {
			$post = $this->post();
			$run  = $this->run_failing( array( $post ), static fn ( FakeDeepL $deepl ) => $deepl->fail( '#^/v2/translate$#', $failure ) );
			$item = $run['items'][0];

			$this->assertSame( 'failed', $run['status'] );
			$this->assertCount( 1, $this->translations(), $failure . ': never sent again by itself.' );
			$this->assertSame( 'sitechorus_outcome_unclear', $item['error']['code'] );
			$this->assertSame( $sentence, $item['error']['message'] );
			$this->assertSame( 'unclear', $item['error']['details']['charged'] );
			$this->assertSame( 'Check the translation, then retry the item as a new run if it is still needed.', $item['error']['next_step']['text'] );
			$this->assertSame( $run['reserved'], $run['spent'], $failure . ': what may have been counted stays counted.' );

			// The person retries the item: a new run sends it again.
			$this->deepl->requests = array();
			$retry                 = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => (string) $run['id'] ) ) );
			$this->assertSame( 'done', $this->work( (string) $retry['job']['id'] )['status'] );
			$this->assertCount( 1, $this->translations() );
			$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		}
	}

	public function test_an_answer_that_cannot_be_read_is_counted_and_fails_the_item(): void {
		foreach ( array( 'malformed', 'short' ) as $failure ) {
			$run  = $this->run_failing( array( $this->post() ), static fn ( FakeDeepL $deepl ) => $deepl->fail( '#^/v2/translate$#', $failure ) );
			$item = $run['items'][0];

			$this->assertSame( 'failed', $run['status'], $failure );
			$this->assertCount( 1, $this->translations(), $failure );
			$this->assertSame( 'sitechorus_invalid_answer', $item['error']['code'], $failure );
			$this->assertSame( 'DeepL answered in a form SiteChorus could not read, so nothing was applied.', $item['error']['message'] );
			$this->assertSame( 'yes', $item['error']['details']['charged'] );
			$this->assertSame( $run['reserved'], $run['spent'], $failure . ': DeepL counted the characters.' );
		}
	}

	public function test_a_request_deepl_finds_too_large_fails_its_items_with_too_large(): void {
		$run  = $this->run_failing( array( $this->post() ), static fn ( FakeDeepL $deepl ) => $deepl->fail( '#^/v2/translate$#', 413 ) );
		$item = $run['items'][0];

		$this->assertSame( 'failed', $run['status'] );
		$this->assertCount( 1, $this->translations() );
		$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
		$this->assertSame( 'DeepL did not accept a request this large, so nothing was translated.', $item['error']['message'] );
		$this->assertSame( 'too_large', $item['error']['details']['reason'] );
		$this->assertSame( 413, $item['error']['details']['status'] );
		$this->assertSame( 0, $run['spent'] );
	}
}
