<?php
/**
 * Translation runs with UnSpar: estimates at UnSpar, asynchronous
 * requests, polling, applying, settling, recovery and stopping.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\Runner;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class UnSparRunsTest extends UnSparRunsTestCase {

	/**
	 * Small posts to translate.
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

	public function test_an_estimate_asks_unspar_once_and_a_confirmed_start_asks_nothing(): void {
		$posts    = $this->posts( 3 );
		$estimate = $this->unspar_estimate( $posts );

		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'One UnSpar estimate for one request.' );
		$this->assertSame( 'credits', $estimate['unit'] );
		$this->assertSame( 'economy', $estimate['quality'] );
		$this->assertIsInt( $estimate['available'] );
		$this->assertIsInt( $estimate['free_words'] );
		$this->assertIsInt( $estimate['memory_words'] );
		$this->assertSame( 0, $estimate['credits_missing'] );
		$this->assertNull( $estimate['purchase_url'] );
		$this->assertArrayNotHasKey( 'remote', $estimate, 'The stored requests stay inside.' );
		$this->assertStringContainsString( 'Economy quality (one pass).', $estimate['sentence'] );

		$before   = count( $this->unspar->requests );
		$response = $this->api( 'POST', '/jobs', array(), self::unspar_body( $posts ) + array( 'confirm_estimate' => $estimate['id'] ) );

		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( $before, $this->unspar->requests, 'Starting a confirmed run makes no UnSpar call.' );

		$job = $this->job( (string) $this->data( $response )['job']['id'] );

		$this->assertSame( (int) $estimate['cost'], $job['reserved'], 'The run reserves the credits UnSpar priced.' );

		foreach ( $job['items'] as $item ) {
			$this->assertSame( 0, $item['reserved'], 'Items of an UnSpar run carry no money of their own.' );
		}
	}

	public function test_a_run_submits_one_request_polls_and_applies_every_page(): void {
		$posts = $this->posts( 3 );
		$run   = $this->start_unspar( $posts );

		// The first action sends the request; its items wait for UnSpar. It has no time for more, or it would read the results too
		// whenever a second passes. Action Scheduler consumes the start's own action when it runs it.
		as_unschedule_all_actions( Runner::HOOK, array( $run['job'] ), 'sitechorus' );
		$this->action( $run['job'], 0.0 );
		$job      = $this->job( $run['job'] );
		$requests = $this->requests_of( $run['job'] );

		$this->assertSame( array( 'running', 'running', 'running' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'submitted', $requests[0]['status'] );
		$this->assertSame( $run['estimate']['id'], $run['job'], 'The estimate became the run.' );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'Sent with the stored UnSpar estimate: the batches are the ones estimated, so UnSpar is not asked again.' );
		$this->assertNotSame( '', $requests[0]['estimate_id'] );
		$this->assertCount( 1, $this->submissions() );
		$this->assertNotSame( '', $this->submissions()[0]['idempotency_key'], 'Every request carries an Idempotency-Key.' );

		$poll = (int) strtotime( (string) $requests[0]['next_poll_at'] . ' UTC' );
		$this->assertLessThanOrEqual( time() + 2, $poll, 'The first poll is due a second later.' );
		$this->assertContains( as_next_scheduled_action( Runner::HOOK, array( $run['job'] ), 'sitechorus' ), array( $poll, true ), 'The action is scheduled for the first poll, or at once (true) when that second has passed.' );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( array( 'done', 'done', 'done' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 1, $this->submissions(), 'Nothing was submitted twice.' );

		foreach ( $job['items'] as $item ) {
			$translation = get_post( (int) $item['translation'] );
			$this->assertNotNull( $translation );
			$this->assertStringContainsString( '[German]', (string) $translation->post_content );
			$this->assertSame( 0, $item['spent'] );
		}

		$request = $this->requests_of( $run['job'] )[0];
		$this->assertSame( 'finished', $request['status'] );
		$this->assertNull( $request['body'], 'The stored body is deleted once the request ended.' );
		$this->assertSame( (int) $request['charged'], $job['spent'], 'The run spent what UnSpar charged.' );
		$this->assertLessThanOrEqual( $job['reserved'], $job['spent'] );
	}

	public function test_unspar_receives_the_lines_of_the_notes_as_the_batch_notes(): void {
		$this->set_notes( 'formal', 'Keep product names in English.' );

		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		as_unschedule_all_actions( Runner::HOOK, array( $run['job'] ), 'sitechorus' );
		$this->action( $run['job'] );

		$expected  = implode( ' ', $this->lines() );
		$estimated = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' )[0]['body']['batches'];
		$submitted = $this->submissions()[0]['body']['batches'];

		$this->assertStringStartsWith( 'Address the reader in the formal form. The readers live in many countries, ', $expected );
		$this->assertStringEndsWith( ' Instructions from the site: Keep product names in English.', $expected );
		$this->assertSame( array( $expected, $expected ), array_column( $estimated, 'notes' ), 'The batch\'s lines, which the WordPress AI prompt has too, joined into one text.' );
		$this->assertSame( array_column( $estimated, 'notes' ), array_column( $submitted, 'notes' ), 'The estimate and its submission carry the same notes.' );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'UnSpar accepted the submission for its estimate, so nothing was estimated again.' );
		$this->assertContains( $this->requests_of( $run['job'] )[0]['status'], array( 'submitted', 'finished' ), 'A slow action may already have polled the finished job.' );
		$this->assertStringNotContainsString( 'Address readers formally', (string) wp_json_encode( $submitted ), 'The sentence for people is never sent.' );

		// The site's choice of none and no instructions: the default lines, never null any more.
		$this->set_notes( 'default', '' );
		$this->unspar_estimate( $this->posts( 1 ) );

		$requests = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$this->assertSame( array( implode( ' ', $this->lines() ) ), array_column( end( $requests )['body']['batches'], 'notes' ) );
		$this->assertStringStartsWith( 'The readers live in many countries, ', implode( ' ', $this->lines() ) );
		$this->assertStringEndsWith( 'Write numbers, dates and times the way readers of the target language write them.', implode( ' ', $this->lines() ) );

		// Informal without instructions.
		$this->set_notes( 'informal', '' );
		$this->unspar_estimate( $this->posts( 1 ) );

		$requests = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$this->assertSame( array( implode( ' ', $this->lines() ) ), array_column( end( $requests )['body']['batches'], 'notes' ) );
		$this->assertStringStartsWith( 'Address the reader in the informal form. The readers live', implode( ' ', $this->lines() ) );

		// The longest notes reach UnSpar whole: a 60-character place and 1,000 characters of instructions.
		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => 'informal',
						'instructions'    => str_repeat( 'Keep it plain. ', 65 ) . str_repeat( 'y', 14 ) . 'Last words.',
						'readers'         => 'Österreich und Südtirol ' . str_repeat( 'x', 36 ),
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->unspar_estimate( $this->posts( 1 ) );

		$requests = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$notes    = (string) array_column( end( $requests )['body']['batches'], 'notes' )[0];
		$this->assertSame( implode( ' ', $this->lines() ), $notes, 'Nothing is cut.' );
		$this->assertStringEndsWith( 'Last words.', $notes );
		$this->assertLessThanOrEqual( 2000, mb_strlen( $notes ) );
	}

	/**
	 * German's lines, as the batches carry them.
	 *
	 * @return list<string>
	 */
	private function lines(): array {
		return TranslationNotes::lines( ( new SettingsStore() )->get()->translation_note( 'de' ), ( new EditionRegistry() )->get( 'de' ) );
	}

	/**
	 * Set German's form of address and instructions.
	 *
	 * @param string $form         Form of address.
	 * @param string $instructions Instructions.
	 */
	private function set_notes( string $form, string $instructions ): void {
		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'translation_notes' => array(
					'de' => array(
						'form_of_address' => $form,
						'instructions'    => $instructions,
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_items_waiting_for_unspar_survive_many_polls_without_counting_attempts(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'stall' => true ) );

		// Each action has time for one step only, or the first would poll too whenever a second passes.
		for ( $i = 0; $i < 8; $i++ ) {
			$this->poll_now( $run['job'], 0.0 );
		}

		$job = $this->job( $run['job'] );
		$this->assertSame( 'running', $job['status'] );
		$this->assertSame( array( 'running', 'running' ), array_column( $job['items'], 'status' ) );

		global $wpdb;
		$attempts = $wpdb->get_col( $wpdb->prepare( 'SELECT attempts FROM %i WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_items', $run['job'] ) );
		$this->assertSame( array( '1', '1' ), $attempts, 'Polls count no attempt.' );
		$this->assertSame( 7, (int) $this->requests_of( $run['job'] )[0]['polls'], 'The first action sent the request, the other seven polled it.' );

		$this->unspar->script( array( 'stall' => false ) );
		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( array( 'done', 'done' ), array_column( $job['items'], 'status' ) );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_the_first_page_is_applied_while_the_rest_is_pending(): void {
		$posts = $this->posts( 3 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'batches_per_poll' => 1 ) );

		$this->action( $run['job'], 0.0 );
		$this->poll_now( $run['job'] );

		$job = $this->job( $run['job'] );
		$this->assertSame( array( 'done', 'running', 'running' ), array_column( $job['items'], 'status' ), 'Batches come back and are applied in order.' );
		$this->assertNotNull( $job['items'][0]['translation'] );

		$job = $this->work_unspar( $run['job'] );
		$this->assertSame( array( 'done', 'done', 'done' ), array_column( $job['items'], 'status' ) );
	}

	public function test_a_run_into_two_languages(): void {
		$this->add_edition( 'fr', 'French' );

		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts, array( 'de', 'fr' ) );
		$job   = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'] );
		$this->assertCount( 4, $job['items'] );
		$this->assertCount( 1, $this->submissions(), 'Both languages go in one request.' );

		foreach ( $job['items'] as $item ) {
			$this->assertStringContainsString( 'fr' === $item['edition'] ? '[French]' : '[German]', (string) get_post_field( 'post_content', (int) $item['translation'] ) );
		}

		// One activity line per language, with its words and its share of the credits, and none per item.
		$entries  = ( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::system(), 200 );
		$finished = array_values( array_filter( $entries, static fn ( array $entry ): bool => 'run_finished' === $entry['action'] ) );
		$this->assertSame( array(), array_values( array_filter( $entries, static fn ( array $entry ): bool => 'copied' === $entry['action'] ) ) );
		$this->assertCount( 2, $finished );

		foreach ( $finished as $entry ) {
			$this->assertMatchesRegularExpression( '/^UnSpar translated 2 items into (German|French)\. [\d,]+ words, [\d,]+ credits?( \(free start\))?\.$/', $entry['message'] );
			$this->assertSame( 'credits', $entry['details']['unit'] );
		}

		$this->assertSame( $job['spent'], array_sum( array_map( static fn ( array $entry ): int => (int) $entry['details']['spent'], $finished ) ), 'The lines share what the run spent.' );
	}

	public function test_a_run_of_more_than_two_hundred_items_is_two_requests_that_cost_exactly_the_estimate(): void {
		$this->add_edition( 'fr', 'French' );

		$posts = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$posts[] = self::factory()->post->create(
				array(
					'post_title'   => 'Beet ' . $i,
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:paragraph --><p>Short note number ' . $i . ' about beets in the garden.</p><!-- /wp:paragraph -->',
				)
			);
		}

		$run = $this->start_unspar( $posts, array( 'de', 'fr' ) );

		$this->assertCount( 2, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'Two UnSpar estimates for 202 items.' );

		$job = $this->work_unspar( $run['job'], null, 200 );

		$this->assertSame( 'done', $job['status'] );
		$this->assertCount( 2, $this->submissions() );
		$this->assertCount( 2, $this->requests_of( $run['job'] ) );
		$this->assertSame( (int) $run['estimate']['cost'], $job['spent'], 'Two requests cost exactly the confirmed estimate.' );
	}

	public function test_failed_parts_are_free_and_a_retry_sends_only_them(): void {
		$post = $this->long_post( 6 );
		$run  = $this->start_unspar( array( $post ) );

		$failing = $this->key_of( $post, 'Paragraph number 3 ' );
		$this->unspar->fail_segment( '#^' . preg_quote( $failing, '#' ) . '$#', 'provider_unavailable', 1 );

		$job  = $this->work_unspar( $run['job'] );
		$item = $job['items'][0];

		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
		$this->assertSame( array( $failing ), $item['error']['details']['parts'] );
		$this->assertGreaterThan( 0, $item['parts_updated'], 'The other parts were applied.' );

		$charged = (int) $this->requests_of( $run['job'] )[0]['charged'];
		$this->assertSame( $charged, $job['spent'] );
		$this->assertLessThanOrEqual( (int) $run['estimate']['cost'], $charged );

		// "Retry failed items" sends that part again, and only that part.
		$retry_body = array( 'selection' => array( 'job_items_failed_of' => $run['job'] ) );
		$estimate   = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $retry_body ) );
		$started    = $this->api( 'POST', '/jobs', array(), $retry_body + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$retry = $this->work_unspar( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'done', $retry['status'], (string) wp_json_encode( $retry['items'] ) );

		$sent = $this->submissions();
		$last = end( $sent );
		$keys = array_column( $last['body']['batches'][0]['segments'], 'key' );
		$this->assertSame( array( $failing ), $keys, 'Only the failed part went again.' );
	}

	public function test_a_placeholder_mismatch_fails_the_part_with_its_sentence(): void {
		$post = $this->long_post( 4, 2 );
		$run  = $this->start_unspar( array( $post ) );

		$linked = $this->key_of( $post, 'Paragraph number 2 ' );
		$this->unspar->fail_segment( '#^' . preg_quote( $linked, '#' ) . '$#', 'placeholder_mismatch' );

		$job  = $this->work_unspar( $run['job'] );
		$item = $job['items'][0];

		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_placeholder_mismatch', $item['error']['code'] );
		$this->assertStringContainsString( 'A link in 1 part got lost in the translation.', $item['note'] );
		$this->assertStringNotContainsString( 'marker', $item['note'], 'Markers are the plugin\'s own bookkeeping.' );
		$this->assertSame( 'Edit by hand', $item['error']['next_step']['link']['label'] ?? 'Edit by hand' );
	}

	public function test_cancelling_mid_run_applies_what_unspar_finished_and_frees_the_rest(): void {
		$posts = $this->posts( 3 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'batches_per_poll' => 1 ) );
		$this->action( $run['job'], 0.0 );
		$this->poll_now( $run['job'] );

		$cancel = $this->api( 'POST', '/jobs/' . $run['job'] . '/cancel' );
		$this->assertSame( 200, $cancel->get_status(), (string) wp_json_encode( $cancel->get_data() ) );
		$this->assertSame( 'running', $this->data( $cancel )['job']['status'], 'The run waits for UnSpar to stop.' );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'cancelled', $job['status'] );
		$this->assertSame( 'done', $job['items'][0]['status'], 'The finished page stays.' );
		$this->assertSame( array( 'cancelled', 'cancelled' ), array( $job['items'][1]['status'], $job['items'][2]['status'] ) );
		$this->assertCount( 1, $this->unspar->requests_to( '#/cancel$#' ) );

		$request = $this->requests_of( $run['job'] )[0];
		$this->assertSame( 'cancelled', $request['status'] );
		$this->assertSame( (int) $request['charged'], $job['spent'], 'Only the finished part is charged.' );
		$this->assertLessThan( (int) $run['estimate']['cost'] + 1, $job['spent'] );
	}

	public function test_a_crash_while_dispatching_sends_the_identical_request_once_and_makes_one_job(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		// One piece of work: the submission.
		$this->action( $run['job'], 0.0 );

		// The process died after UnSpar accepted, before SiteChorus stored the answer.
		global $wpdb;
		$table = $wpdb->prefix . 'sitechorus_job_requests';
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'dispatching', reference = '', next_poll_at = NULL WHERE job_id = %s", $table, $run['job'] ) );
		foreach ( $this->job( $run['job'] )['items'] as $item ) {
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT chunks FROM %i WHERE item_id = %s', $wpdb->prefix . 'sitechorus_job_items', $item['id'] ) );
			$wpdb->update( $wpdb->prefix . 'sitechorus_job_items', array( 'chunks' => str_replace( '"submitted"', '"dispatching"', (string) $stored ) ), array( 'item_id' => $item['id'] ) );
		}

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$sent = $this->submissions();
		$this->assertCount( 2, $sent, 'Sent once more.' );
		$this->assertSame( $sent[0]['idempotency_key'], $sent[1]['idempotency_key'], 'With the same key.' );
		$this->assertSame( $sent[0]['body'], $sent[1]['body'], 'And the identical body.' );
		$this->assertCount( 1, $this->unspar->jobs(), 'UnSpar made one job.' );
	}

	public function test_a_resend_unspar_refuses_fails_the_items_as_unclear_and_keeps_the_credits_counted(): void {
		$posts = $this->posts( 1 );
		$run   = $this->start_unspar( $posts );

		$this->action( $run['job'], 0.0 );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'dispatching', reference = '', next_poll_at = NULL WHERE job_id = %s", $wpdb->prefix . 'sitechorus_job_requests', $run['job'] ) );
		$this->unspar->expire_replays();
		$this->unspar->fail( '#^/api/v1/translation-jobs$#', 409 );

		$job = $this->work_unspar( $run['job'] );

		// A 409 that is not about the estimate leaves the outcome unknown.
		$this->assertSame( 'failed', $job['items'][0]['status'] );
		$this->assertContains( $job['items'][0]['error']['code'], array( 'sitechorus_outcome_unclear', 'sitechorus_source_failed' ) );
	}

	public function test_a_crash_while_submitted_is_simply_polled(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $run['job'] );

		// Another action finds the items running with their request submitted.
		$this->poll_now( $run['job'] );
		$this->unspar->script( array( 'stall' => false ) );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'] );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_402_at_submit_fails_the_run_with_buy_credits_and_charges_nothing(): void {
		$this->unspar->set_balance( 25, 0 );

		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );
		$this->assertGreaterThan( 0, (int) $run['estimate']['cost'] );

		// The credits went elsewhere between the estimate and the start.
		$this->unspar->set_balance( 0 );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( array( 'sitechorus_insufficient_credits', 'sitechorus_insufficient_credits' ), array_column( array_column( $job['items'], 'error' ), 'code' ) );
		$this->assertSame( 'Not enough credits when this item\'s turn came.', $job['items'][0]['note'] );
		$this->assertStringContainsString( 'Buy credits', (string) $job['items'][0]['error']['next_step']['text'] );
		$this->assertSame( 0, $job['spent'] );
		$this->assertTrue( $this->unspar_item()['ready'], 'UnSpar stays ready: the next estimate shows what is missing.' );
	}

	public function test_a_price_rise_between_estimate_and_submit_fails_the_items_and_reserves_nothing(): void {
		$this->unspar->set_balance( 1000, 0 );

		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		// The estimate expired and UnSpar's price rose meanwhile.
		$this->unspar->expire_estimates();
		$this->unspar->set_rate( 'economy', 10, 1000 );
		$this->unspar->set_balance( 1000 );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_estimate_changed', $job['items'][0]['error']['code'] );
		$this->assertSame( 'The price for these items rose since the estimate. Retry failed items to see the new price.', $job['items'][0]['note'] );
		$this->assertSame( 0, $job['spent'] );
		$this->assertCount( 0, $this->unspar->jobs(), 'Nothing was reserved at UnSpar.' );
	}

	public function test_an_expired_estimate_at_the_same_price_is_estimated_again_quietly(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->expire_estimates();

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( 2, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'One fresh estimate of the request.' );
	}

	public function test_the_quality_is_part_of_the_estimate(): void {
		$posts    = $this->posts( 1 );
		$economy  = $this->unspar_estimate( $posts );
		$standard = $this->unspar_estimate( $posts, array( 'de' ), array( 'source_options' => array( 'quality' => 'standard' ) ) );

		$this->assertSame( 'standard', $standard['quality'] );
		$this->assertGreaterThanOrEqual( $economy['cost'], $standard['cost'] );
		$this->assertStringContainsString( 'Standard quality (adds a review pass).', $standard['sentence'] );

		$response = $this->api( 'POST', '/jobs', array(), self::unspar_body( $posts, array( 'de' ), array( 'source_options' => array( 'quality' => 'standard' ) ) ) + array( 'confirm_estimate' => $economy['id'] ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'sitechorus_estimate_mismatch', $this->code( $response ) );
		$this->assertSame( array( 'source_options' ), $this->data( $response )['data']['details']['mismatched'] );

		$wrong = $this->api( 'POST', '/jobs/estimate', array(), self::unspar_body( $posts, array( 'de' ), array( 'source_options' => array( 'quality' => 'premium' ) ) ) );
		$this->assertSame( 400, $wrong->get_status() );

		$ai = $this->api( 'POST', '/jobs/estimate', array(), array( 'source' => 'wordpress-ai' ) + self::unspar_body( $posts, array( 'de' ), array( 'source_options' => array( 'quality' => 'standard' ) ) ) );
		$this->assertSame( 400, $ai->get_status(), 'Sources without options refuse them.' );
		$this->assertSame( 'sitechorus_invalid_parameter', $this->code( $ai ) );
	}

	public function test_an_unsupported_language_is_refused_before_any_call(): void {
		$this->add_edition( 'fi', 'Finnish' );

		$posts    = $this->posts( 1 );
		$before   = count( $this->unspar->requests );
		$response = $this->api( 'POST', '/jobs/estimate', array(), self::unspar_body( $posts, array( 'fi' ) ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'sitechorus_unsupported_language', $this->code( $response ) );
		$this->assertSame( 'UnSpar does not translate into Finnish yet. It translates into English, German, Spanish, French, Italian, Dutch, Portuguese and Polish.', $this->data( $response )['message'] );
		$this->assertCount( $before, $this->unspar->requests );
	}

	public function test_a_part_over_the_limit_is_left_out_and_fails_its_item_while_the_rest_goes_ahead(): void {
		$long = self::factory()->post->create(
			array(
				'post_title'   => 'A long one',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>' . trim( str_repeat( 'Tomatoes need water. ', 1000 ) ) . '</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>A short paragraph.</p><!-- /wp:paragraph -->',
			)
		);
		$fine = $this->posts( 1 )[0];

		$run = $this->start_unspar( array( $long, $fine ) );

		$this->assertStringContainsString( 'longer than UnSpar accepts', $run['estimate']['sentence'] );

		$job   = $this->work_unspar( $run['job'] );
		$items = array_column( $job['items'], null, 'post' );

		$this->assertSame( 'failed', $items[ $long ]['status'] );
		$this->assertSame( 'sitechorus_part_too_long', $items[ $long ]['error']['code'] );
		$this->assertStringStartsWith( 'One part of this page is longer than UnSpar accepts. Split it in the editor, or translate it by hand.', $items[ $long ]['note'] );
		$this->assertSame( 'done', $items[ $fine ]['status'] );

		foreach ( $this->submissions()[0]['body']['batches'] as $batch ) {
			foreach ( $batch['segments'] as $segment ) {
				$this->assertLessThanOrEqual( 20000, mb_strlen( $segment['text'] ), 'No part over the limit was sent.' );
			}
		}
	}

	public function test_terms_are_translated_with_unspar(): void {
		$garden = self::factory()->category->create( array( 'name' => 'Garden' ) );

		$estimate = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array(),
				array(
					'selection' => array(
						'objects' => array(
							array(
								'kind' => 'term',
								'id'   => $garden,
							),
						),
					),
					'editions'  => array( 'de' ),
					'source'    => 'unspar',
				)
			)
		);
		$started  = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection'        => array(
					'objects' => array(
						array(
							'kind' => 'term',
							'id'   => $garden,
						),
					),
				),
				'editions'         => array( 'de' ),
				'source'           => 'unspar',
				'confirm_estimate' => $estimate['id'],
			)
		);
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$job = $this->work_unspar( (string) $this->data( $started )['job']['id'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertStringContainsString( '[German]', (string) get_term( (int) $job['items'][0]['translation'] )->name );
	}

	public function test_parts_edited_by_hand_are_never_in_a_request_and_never_overwritten(): void {
		$post = $this->long_post( 3 );
		$job  = $this->work_unspar( $this->start_unspar( array( $post ) )['job'] );

		$translation = (int) $job['items'][0]['translation'];
		$content     = (string) get_post_field( 'post_content', $translation );
		$this->assertStringContainsString( '[German] Paragraph number 2 about the garden.', $content );

		// A person corrects the second paragraph of the translation, then the original changes in its first two.
		$this->write( $translation, str_replace( '[German] Paragraph number 2 about the garden.', 'Absatz zwei, von Hand.', $content ) );
		$this->write( $post, str_replace( array( 'number 1 about', 'number 2 about' ), array( 'number 1, now changed, about', 'number 2, now changed, about' ), (string) get_post_field( 'post_content', $post ) ) );

		$update = $this->start_unspar( array( $post ) );
		$this->assertSame( 1, $update['estimate']['kept'] );

		$job  = $this->work_unspar( $update['job'] );
		$sent = $this->submissions();
		$last = end( $sent );
		$keys = array_column( $last['body']['batches'][0]['segments'], 'key' );

		$this->assertContains( $this->key_of( $post, 'number 1, now changed' ), $keys );
		$this->assertNotContains( $this->key_of( $post, 'number 2, now changed' ), $keys, 'The part edited by hand was not sent.' );
		$this->assertStringContainsString( 'Absatz zwei, von Hand.', (string) get_post_field( 'post_content', $translation ), 'Nor overwritten.' );
		$this->assertContains( $job['items'][0]['status'], array( 'done', 'kept_for_decision' ) );
	}

	public function test_update_segments_carry_the_existing_translation(): void {
		$post        = $this->long_post( 3 );
		$job         = $this->work_unspar( $this->start_unspar( array( $post ) )['job'] );
		$translation = (int) $job['items'][0]['translation'];
		$first       = $this->submissions();

		foreach ( end( $first )['body']['batches'][0]['segments'] as $segment ) {
			$this->assertArrayNotHasKey( 'existing_translation', $segment, 'A new translation has nothing to keep.' );
		}

		// The original changes a little in its first paragraph.
		$this->write( $post, str_replace( 'number 1 about', 'number 1, slightly changed, about', (string) get_post_field( 'post_content', $post ) ) );

		$update = $this->start_unspar( array( $post ) );
		$asked  = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$job    = $this->work_unspar( $update['job'] );
		$sent   = $this->submissions();
		$last   = end( $sent );
		$key    = $this->key_of( $post, 'number 1, slightly changed' );
		$parts  = array_column( $last['body']['batches'][0]['segments'], null, 'key' );

		$this->assertSame( array( $key ), array_keys( $parts ), 'Only the changed part is sent.' );
		$this->assertSame( '[German] Paragraph number 1 about the garden.', $parts[ $key ]['existing_translation'], 'With the translation it has now, so UnSpar can keep its wording.' );
		$estimated = end( $asked )['body']['batches'][0]['segments'][0];
		$this->assertSame( $parts[ $key ]['existing_translation'], $estimated['existing_translation'] ?? null, 'The estimate priced the same request.' );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertStringContainsString( 'slightly changed', (string) get_post_field( 'post_content', $translation ) );
	}

	public function test_an_update_that_needs_no_text_never_contacts_unspar(): void {
		$post = $this->posts( 1 )[0];
		$this->work_unspar( $this->start_unspar( array( $post ) )['job'] );
		$this->edit(
			$post,
			array(
				'--litres=2'             => '--litres=3',
				'garden.example/morning' => 'garden.example/evening',
			)
		);
		$sent = count( $this->submissions() );
		$paid = count( $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ) );

		$update = $this->start_unspar( array( $post ) );
		$this->assertSame( 0, $update['estimate']['cost'] );
		$this->assertSame( '1 post. None of the texts changed, so nothing has to be translated and it costs nothing.', $update['estimate']['sentence'] );

		$job = $this->work_unspar( $update['job'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertCount( $sent, $this->submissions() );
		$this->assertCount( $paid, $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ) );

		$content = (string) get_post_field( 'post_content', (int) $job['items'][0]['translation'] );
		$this->assertStringContainsString( '--litres=3', $content );
		$this->assertStringContainsString( 'garden.example/evening', $content );
	}

	public function test_translate_this_part_takes_the_quality_the_person_chose(): void {
		$post        = $this->long_post( 3 );
		$job         = $this->work_unspar( $this->start_unspar( array( $post ) )['job'] );
		$translation = (int) $job['items'][0]['translation'];
		$content     = (string) get_post_field( 'post_content', $translation );

		$this->write( $translation, str_replace( '[German] Paragraph number 2 about the garden.', 'Absatz zwei, von Hand.', $content ) );
		$this->write( $post, str_replace( 'number 2 about', 'number 2, now changed, about', (string) get_post_field( 'post_content', $post ) ) );
		$key = $this->sync_report( $post )['conflicts'][0]['key'];

		$take = static fn ( array $more ): array => $more + array(
			'edition'    => 'de',
			'key'        => $key,
			'resolution' => 'take',
			'source'     => 'unspar',
		);

		$dry = $this->api(
			'POST',
			'/content/post/' . $post . '/conflicts',
			array(),
			$take(
				array(
					'dry_run'        => true,
					'source_options' => array( 'quality' => 'standard' ),
				)
			)
		);
		$this->assertSame( 200, $dry->get_status(), (string) wp_json_encode( $dry->get_data() ) );
		$estimate = $this->data( $dry )['estimate'];
		$this->assertSame( 'standard', $estimate['quality'] );
		$asked = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$this->assertSame( 'standard', end( $asked )['body']['quality'] );

		// A source that takes no options refuses them, as POST /jobs does.
		$refused = $this->api(
			'POST',
			'/content/post/' . $post . '/conflicts',
			array(),
			$take(
				array(
					'dry_run'        => true,
					'source'         => 'wordpress-ai',
					'source_options' => array( 'quality' => 'standard' ),
				)
			)
		);
		$this->assert_error( $refused, 400, 'sitechorus_invalid_parameter' );

		// The start must name the same quality: it is part of the estimate.
		$other = $this->api( 'POST', '/content/post/' . $post . '/conflicts', array(), $take( array( 'confirm_estimate' => $estimate['id'] ) ) );
		$this->assertContains( 'source_options', $this->assert_error( $other, 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );

		$started = $this->api(
			'POST',
			'/content/post/' . $post . '/conflicts',
			array(),
			$take(
				array(
					'confirm_estimate' => $estimate['id'],
					'source_options'   => array( 'quality' => 'standard' ),
				)
			)
		);
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$done = $this->work_unspar( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done['items'] ) );
		$sent = $this->submissions();
		$this->assertSame( 'standard', end( $sent )['body']['quality'] );
		$this->assertStringContainsString( 'now changed', (string) get_post_field( 'post_content', $translation ) );
	}

	public function test_a_finished_run_says_its_words_and_credits(): void {
		$this->unspar->set_balance( 25, 0 );
		$job = $this->work_unspar( $this->start_unspar( $this->posts( 2 ) )['job'] );

		$this->assertSame( 'done', $job['status'] );
		$this->assertMatchesRegularExpression( '/^[\d,]+ words?, \d+ credits?\.$/', (string) $job['cost_sentence'] );
		$this->assertSame( Labels::amount( $job['spent'], 'credits' ), Labels::run_cost( $job ), 'A charged run keeps its credits on the Jobs screen.' );

		// Paid by the free start.
		$this->unspar->set_balance( 0, 5000 );
		$free = $this->work_unspar( $this->start_unspar( $this->posts( 1 ) )['job'] );
		$this->assertSame( 0, $free['spent'] );
		$this->assertSame( 0, $free['reserved'], 'The free start reserves nothing.' );
		$this->assertMatchesRegularExpression( '/^[\d,]+ words?, 0 credits \(free start\)\.$/', (string) $free['cost_sentence'] );
		$this->assertSame( '0 credits', Labels::run_cost( $free ) );

		// Lists leave it out.
		$this->assertNull( $this->data( $this->api( 'GET', '/jobs' ) )['items'][0]['cost_sentence'] );
	}

	public function test_a_run_with_a_failed_post_says_what_its_credits_were_charged_for(): void {
		$this->unspar->set_balance( 25, 0 );
		$started = $this->start_unspar( $this->posts( 2 ) );
		$job     = $this->work_unspar( $started['job'] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertGreaterThan( 0, $job['spent'] );
		$charged = Labels::amount( $job['spent'], 'credits' );
		$items   = new JobItemsTable();
		$item    = (string) $job['items'][0]['id'];

		// One of the two items failed as a run of two requests can fail: UnSpar refused its request and charged nothing for it.
		$fail    = function ( array $error, int $parts = 0 ) use ( $items, $item, $started ): ?string {
			$items->update(
				$item,
				array(
					'status'        => 'failed',
					'parts_updated' => $parts,
					'error'         => $error,
				)
			);

			return $this->job( $started['job'] )['cost_sentence'];
		};
		$refused = array(
			'code'    => 'sitechorus_source_failed',
			'message' => 'UnSpar refused the request.',
			'details' => array(
				'reason'  => 'refused',
				'charged' => 'no',
			),
		);
		$this->assertSame( $charged . ' charged for the post that worked. The failed post was not charged.', $fail( $refused ) );
		$this->assertSame(
			$charged . ' charged for the post that worked. The failed post was not charged.',
			$fail(
				array(
					'code'    => 'sitechorus_insufficient_credits',
					'message' => 'Not enough credits.',
				)
			),
			'A failure without the detail goes by its code.'
		);

		// A translation that came back and was turned down may have been charged, and so was a failed post with parts that worked: the line claims no more than the charge.
		$this->assertSame(
			$charged . ' charged for this run.',
			$fail(
				array(
					'code'    => 'sitechorus_invalid_answer',
					'message' => 'The answer could not be read.',
					'details' => array( 'charged' => 'yes' ),
				)
			)
		);
		$this->assertSame( $charged . ' charged for this run.', $fail( $refused, 1 ) );
	}

	public function test_a_run_unspar_did_not_charge_says_so_and_is_never_called_free(): void {
		// UnSpar waives the charge of a job whose credits expired while it ran. Its estimate used a few free words and reserved credits.
		$this->unspar->set_balance( 25, 50 );
		$this->unspar->waive_charges();
		$run    = $this->start_unspar( $this->posts( 2 ) );
		$waived = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $waived['status'] );
		$this->assertGreaterThan( 0, $waived['reserved'] );
		$this->assertSame( 0, $waived['spent'] );
		$this->assertGreaterThan( 0, (int) $waived['estimate']['free_words'], 'The estimate used free words, which used to read as a free start.' );
		$this->assertMatchesRegularExpression( '/^[\d,]+ words\. UnSpar did not charge this run\.$/', (string) $waived['cost_sentence'] );
		$this->assertSame( 'Not charged', Labels::run_cost( $waived ), 'The Jobs screen\'s Cost cell.' );

		$lines = array_values( array_filter( ( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::system(), 50 ), static fn ( array $entry ): bool => 'run_finished' === $entry['action'] ) );
		$this->assertCount( 1, $lines );
		$this->assertMatchesRegularExpression( '/^UnSpar translated 2 items into German\. [\d,]+ words\. UnSpar did not charge this run\.$/', $lines[0]['message'] );

		foreach ( array( (string) $waived['cost_sentence'], $lines[0]['message'] ) as $sentence ) {
			$this->assertStringNotContainsString( '0 credits', $sentence );
			$this->assertStringNotContainsString( 'free start', $sentence );
		}

		// The money line of the run's page stays as it is: accurate for such a run.
		$this->assertSame( $waived['reserved'], $waived['released'] );
	}

	public function test_caps_count_reserved_credits_while_a_request_runs_and_charged_credits_once_it_settles(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $run['job'] );

		$job = $this->job( $run['job'] );
		$this->assertSame( (int) $this->requests_of( $run['job'] )[0]['reserved'], $job['spent'], 'While UnSpar works, the reserved credits count.' );

		$this->unspar->script( array( 'stall' => false ) );
		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( (int) $this->requests_of( $run['job'] )[0]['charged'], $job['spent'], 'Once settled, what UnSpar charged.' );
		$this->assertSame( max( 0, $job['reserved'] - $job['spent'] ), $job['released'] );
	}

	public function test_a_settlement_interrupted_between_its_writes_counts_the_charge_once_and_the_cap_holds(): void {
		$this->unspar->set_balance( 25, 0 );
		$post    = self::factory()->post->create(
			array(
				'post_title'   => 'Pruning roses',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Cut above an outward bud.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Burn the diseased leaves at once.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$failing = $this->key_of( $post, 'Burn the diseased' );

		// At one credit a word the estimate says how many words UnSpar counts; then the
		// request reserves 2 credits and, as its failed part is free, is charged 1.
		$this->unspar->set_rate( 'economy', 1, 1 );
		$words = (int) $this->unspar_estimate( array( $post ) )['cost'];
		$this->unspar->set_rate( 'economy', 1, $words - 6 );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'monthly_cap' => 2 ) )->get_status() );

		$run = $this->start_unspar( array( $post ) );
		$this->assertSame( 2, (int) $run['estimate']['cost'] );
		$this->unspar->fail_segment( '#^' . preg_quote( $failing, '#' ) . '$#', 'provider_unavailable' );

		$job     = $this->work_unspar( $run['job'] );
		$request = $this->requests_of( $run['job'] )[0];
		$this->assertSame( array( 2, 1 ), array( (int) $request['reserved'], (int) $request['charged'] ) );
		$this->assertSame( 1, $job['spent'] );

		// The action stopped between its two writes: the run's spending had changed, the request was not settled yet.
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'sitechorus_job_requests',
			array(
				'status'  => 'submitted',
				'charged' => null,
			),
			array( 'request_id' => $request['request_id'] )
		);
		$wpdb->update(
			$wpdb->prefix . 'sitechorus_jobs',
			array(
				'status'      => 'running',
				'finished_at' => null,
			),
			array( 'job_id' => $run['job'] )
		);

		$this->poll_now( $run['job'] );

		$job     = $this->job( $run['job'] );
		$request = $this->requests_of( $run['job'] )[0];
		$this->assertNotSame( 'running', $job['status'] );
		$this->assertSame( 1, (int) $request['charged'] );
		$this->assertSame( (int) $request['charged'], $job['spent'], 'The unused reservation is released once, not twice.' );

		// The month's usage is right, so the cap refuses a run that would pass it.
		$usage = $this->data( $this->api( 'GET', '/sources/unspar' ) )['usage'];
		$this->assertSame( array( 1, 0, 2, 1 ), array( $usage['spent'], $usage['reserved'], $usage['cap'], $usage['remaining'] ) );

		$next     = self::factory()->post->create(
			array(
				'post_title'   => 'Sowing carrots',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Sow the seeds thinly in rows.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Thin them out after three weeks.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$estimate = $this->unspar_estimate( array( $next ) );
		$this->assertSame( 2, (int) $estimate['cost'] );
		$this->assert_error( $this->api( 'POST', '/jobs', array(), self::unspar_body( array( $next ) ) + array( 'confirm_estimate' => $estimate['id'] ) ), 409, 'sitechorus_spending_cap_reached' );
	}

	public function test_the_connection_ending_mid_run_fails_the_waiting_items_and_keeps_polling_later(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $run['job'] );

		// The team key was revoked in UnSpar.
		foreach ( array_keys( $this->unspar->state['keys'] ) as $key ) {
			$this->unspar->revoke_key( (string) $key );
		}

		$this->poll_now( $run['job'] );

		$job = $this->job( $run['job'] );
		$this->assertSame( 'running', $job['status'], 'The submitted request stays until the site is connected again.' );
		$this->assertSame( 'submitted', $this->requests_of( $run['job'] )[0]['status'] );
		$this->assertFalse( $this->unspar_item()['ready'] );
	}

	public function test_the_connection_ending_before_a_request_fails_its_items_with_connect_again(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		foreach ( array_keys( $this->unspar->state['keys'] ) as $key ) {
			$this->unspar->revoke_key( (string) $key );
		}

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_source_connection_ended', $job['items'][0]['error']['code'] );
		$this->assertSame( 'Connect again', $job['items'][0]['error']['next_step']['link']['label'] ?? null );
	}

	public function test_an_access_token_refreshed_during_a_run_keeps_the_run_going(): void {
		delete_option( Connection::OPTION );
		$this->unspar = new \SiteChorus\Tests\Support\FakeUnSpar();
		$this->unspar->install();

		$posts = $this->posts( 2 );
		$this->connect_with_oauth();

		$run = $this->start_unspar( $posts );
		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $run['job'] );

		$this->unspar->expire_access_tokens();
		$this->unspar->script( array( 'stall' => false ) );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'] );
		$this->assertNotEmpty( $this->unspar->requests_to( '#^/mcp/oauth/token$#' ), 'The token was refreshed.' );
	}

	public function test_a_job_that_never_finishes_is_cancelled_after_a_day_and_its_items_fail(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $run['job'] );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET submitted_at = %s, created_at = %s WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ), $run['job'] ) );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertCount( 1, $this->unspar->requests_to( '#/cancel$#' ) );
		$this->assertSame( 'UnSpar did not finish these items within a day. Retry failed items.', $job['items'][0]['note'] );
		$this->assertSame( 'sitechorus_source_failed', $job['items'][0]['error']['code'] );
	}

	public function test_disconnecting_during_a_run_stops_it_and_applies_what_unspar_finished(): void {
		$posts = $this->posts( 3 );
		$run   = $this->start_unspar( $posts );

		$this->unspar->script( array( 'batches_per_poll' => 1 ) );
		$this->action( $run['job'], 0.0 );
		$this->poll_now( $run['job'] );

		$response = $this->api( 'DELETE', '/sources/unspar/connection' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$job = $this->job( $run['job'] );
		$this->assertSame( 'cancelled', $job['status'] );
		$this->assertSame( 'done', $job['items'][0]['status'], 'What UnSpar finished is applied.' );
		$this->assertSame( array( 'cancelled', 'cancelled' ), array( $job['items'][1]['status'], $job['items'][2]['status'] ) );
		$this->assertCount( 1, $this->unspar->requests_to( '#/cancel$#' ) );
		$this->assertSame( 'cancelled', $this->requests_of( $run['job'] )[0]['status'] );
	}

	public function test_reading_a_run_never_contacts_unspar(): void {
		$posts = $this->posts( 2 );
		$run   = $this->start_unspar( $posts );

		$this->action( $run['job'] );
		$before = count( $this->unspar->requests );

		$this->job( $run['job'] );
		$this->api( 'GET', '/jobs' );
		$this->api( 'GET', '/sources' );

		$this->assertCount( $before, $this->unspar->requests );
	}

	public function test_an_estimate_with_no_credits_says_what_the_run_needs_and_why_free_words_do_not_apply(): void {
		$posts = $this->posts( 1 );

		// No credits and no free words: what the run needs, never "1 credit of your 0".
		$this->unspar->set_balance( 0, 0 );
		$none = $this->unspar_estimate( $posts );
		$this->assertSame( 0, $none['available'] );
		$this->assertGreaterThan( 0, $none['cost'] );
		$this->assertMatchesRegularExpression( '/ UnSpar counts [0-9,]+ words\. This run needs [0-9,]+ credits?\. You have none\. Economy quality \(one pass\)\.$/', $none['sentence'] );
		$this->assertStringNotContainsString( 'of your 0', $none['sentence'] );

		// Free words are left, but UnSpar applies them to Economy only: a Standard run says why it needs credits.
		$this->unspar->set_balance( 0, 3000 );
		$standard = $this->unspar_estimate( $posts, array( 'de' ), array( 'source_options' => array( 'quality' => 'standard' ) ) );
		$this->assertSame( 0, $standard['free_words'] );
		$this->assertMatchesRegularExpression( '/ UnSpar counts [0-9,]+ words\. Standard is not part of the free start, so this run needs [0-9,]+ credits?\. You have none\. Standard quality \(adds a review pass\)\.$/', $standard['sentence'] );

		// Economy uses the free words, so there is nothing to explain.
		$economy = $this->unspar_estimate( $posts );
		$this->assertGreaterThan( 0, $economy['free_words'] );
		$this->assertStringNotContainsString( 'Standard', $economy['sentence'] );
		$this->assertStringContainsString( 'Your free start covers', $economy['sentence'] );

		// With credits, the estimate reads as before.
		$this->unspar->set_balance( 25, 0 );
		$paid = $this->unspar_estimate( $posts );
		$this->assertMatchesRegularExpression( '/ UnSpar counts [0-9,]+ words: [0-9,]+ credits? of your 25\./', $paid['sentence'] );
	}

	public function test_a_free_start_for_one_of_two_posts_names_the_newest_post_and_the_other(): void {
		$this->unspar->set_balance( 0, 40 );
		$long  = self::factory()->post->create(
			array(
				'post_title'    => 'Watering in summer',
				'post_status'   => 'publish',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
				'post_content'  => '<!-- wp:paragraph --><p>' . str_repeat( 'Water the beds in the morning. ', 20 ) . '</p><!-- /wp:paragraph -->',
			)
		);
		$short = self::factory()->post->create(
			array(
				'post_title'    => 'Mulch',
				'post_status'   => 'publish',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'post_content'  => '<!-- wp:paragraph --><p>Mulch keeps the soil moist.</p><!-- /wp:paragraph -->',
			)
		);

		$estimate = $this->unspar_estimate( array( $long, $short ) );

		$this->assertIsArray( $estimate['free_run'] );
		$this->assertSame( 1, $estimate['free_run']['items'] );
		$this->assertSame( 2, $estimate['free_run']['total'] );
		$this->assertSame( array( $short ), array_column( $estimate['free_run']['selection']['objects'], 'id' ), 'The newest post.' );
		$free = (int) $estimate['free_run']['estimate']['source_words'];
		$this->assertGreaterThan( 0, $free );
		$this->assertSame(
			sprintf( '%s words. Your free start covers the newest post (%s words). The other post needs %s.', number_format_i18n( (int) $estimate['source_words'] ), number_format_i18n( $free ), Labels::amount( (int) $estimate['credits_missing'], 'credits' ) ),
			$estimate['free_run']['sentence']
		);
	}

	public function test_a_free_start_offers_the_newest_pages_the_free_words_cover(): void {
		$this->unspar->set_balance( 0, 400 );

		$posts = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$posts[] = self::factory()->post->create(
				array(
					'post_title'    => 'Note ' . $i,
					'post_status'   => 'publish',
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 5 - $i ) * DAY_IN_SECONDS ),
					'post_content'  => '<!-- wp:paragraph --><p>' . trim( str_repeat( 'garden ', 150 ) ) . ' ' . $i . '</p><!-- /wp:paragraph -->',
				)
			);
		}

		$estimate = $this->unspar_estimate( $posts );

		$this->assertGreaterThan( 0, $estimate['credits_missing'] );
		$this->assertIsString( $estimate['purchase_url'] );
		$this->assertStringContainsString( 'return_to=', $estimate['purchase_url'] );
		$this->assertIsArray( $estimate['free_run'] );
		$this->assertSame( 2, $estimate['free_run']['items'], 'Two posts of about 150 words fit 400 free words.' );
		$this->assertSame( 4, $estimate['free_run']['total'] );
		$this->assertSame( array( $posts[3], $posts[2] ), array_column( $estimate['free_run']['selection']['objects'], 'id' ), 'The newest first.' );
		$this->assertSame( 0, (int) $estimate['free_run']['estimate']['cost'] );
		$this->assertStringContainsString( 'Your free start covers 400 words', $estimate['free_run']['sentence'] );

		$started = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection'        => $estimate['free_run']['selection'],
				'editions'         => array( 'de' ),
				'source'           => 'unspar',
				'confirm_estimate' => $estimate['free_run']['estimate']['id'],
			)
		);
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );

		$job = $this->work_unspar( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 0, $job['spent'] );
	}

	public function test_a_refreshed_estimate_says_why_the_price_changed(): void {
		$this->unspar->set_balance( 25, 0 );

		$posts = $this->posts( 2 );
		$first = $this->unspar_estimate( $posts );

		$store                = new SettingsStore();
		$settings             = $store->get()->to_array();
		$settings['glossary'] = array(
			array(
				'term'         => 'tomatoes',
				'translations' => array( 'de' => 'Paradeiser' ),
				'note'         => '',
			),
		);
		$store->save( Settings::from_array( $settings ) );
		$this->unspar->set_rate( 'economy', 1, 100 );

		$second = $this->unspar_estimate( $posts, array( 'de' ), array( 'previous_estimate' => $first['id'] ) );

		$this->assertNotSame( $first['cost'], $second['cost'] );
		$this->assertSame( 'glossary', $second['price_change']['reason'] );
		$this->assertStringStartsWith( 'The price changed because the glossary or the translation notes changed. The new estimate is ', $second['price_change']['sentence'] );
	}

	public function test_a_refreshed_estimate_says_how_to_translate_changed_after_market_details_changed_the_lines(): void {
		$this->unspar->set_balance( 25, 0 );

		$posts = $this->posts( 2 );
		$first = $this->unspar_estimate( $posts );

		// Only the rate changes: the rate is the reason.
		$this->unspar->set_rate( 'economy', 1, 100 );
		$second = $this->unspar_estimate( $posts, array( 'de' ), array( 'previous_estimate' => $first['id'] ) );
		$this->assertNotSame( $first['cost'], $second['cost'] );
		$this->assertSame( 'rate', $second['price_change']['reason'] );

		// Market details give German other lines (readers in Austria, metric units) while the rate changes again: the translation notes changed first.
		$response = $this->api( 'PUT', '/editions/de/market', array(), array( 'country' => 'AT' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->unspar->set_rate( 'economy', 1, 10 );
		$third = $this->unspar_estimate( $posts, array( 'de' ), array( 'previous_estimate' => $second['id'] ) );

		$this->assertNotSame( $second['cost'], $third['cost'] );
		$this->assertSame( 'glossary', $third['price_change']['reason'] );
		$this->assertStringStartsWith( 'The price changed because the glossary or the translation notes changed. The new estimate is ', $third['price_change']['sentence'] );

		// UnSpar gets the new lines as the batches' notes.
		$requests = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$notes    = array_column( end( $requests )['body']['batches'], 'notes' );
		$this->assertSame( array( implode( ' ', $this->lines() ), implode( ' ', $this->lines() ) ), $notes );
		$this->assertStringStartsWith( 'The readers live in this country or region: Austria. The readers use metric units. Keep the original\'s measurements', (string) $notes[0] );
	}

	public function test_the_balance_read_contacts_unspar_at_most_every_two_seconds(): void {
		$first  = $this->api( 'GET', '/sources/unspar/balance' );
		$second = $this->api( 'GET', '/sources/unspar/balance' );

		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( 25, $this->data( $first )['credits'] );
		$this->assertSame( array( 'left', 'total' ), array_keys( $this->data( $first )['allowance_words'] ) );
		$this->assertSame( $this->data( $first ), $this->data( $second ) );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/whoami$#' ) );
	}

	/**
	 * Connect UnSpar by OAuth instead of the key.
	 */
	private function connect_with_oauth(): void {
		$started = $this->data( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ) );
		$params  = $this->unspar->approve( (string) $started['authorization_url'] );

		foreach ( $params as $name => $value ) {
			$_GET[ $name ] = $value;
		}

		\SiteChorus\Admin\UnSparCallbackScreen::handle();
		unset( $_GET['code'], $_GET['state'], $_GET['iss'] );

		$this->assertSame( 'connected', \SiteChorus\Admin\UnSparCallbackScreen::outcome()['outcome'] ?? null );
	}

	/**
	 * UnSpar as `GET /sources/unspar` describes it.
	 *
	 * @return array<string,mixed>
	 */
	private function unspar_item(): array {
		return $this->data( $this->api( 'GET', '/sources/unspar' ) );
	}
}
