<?php
/**
 * Large runs with UnSpar: requests within a byte budget, a request split
 * while the run is estimated when UnSpar's web server refuses it as too
 * large, pages too large even alone, and 413 answers inside a running run.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class LargeUnSparRunsTest extends UnSparRunsTestCase {

	/**
	 * What nginx accepts by default (`client_max_body_size 1m`).
	 */
	private const NGINX_DEFAULT = 1048576;

	/**
	 * The sentence of a request UnSpar's web server did not take.
	 */
	private const TOO_LARGE = 'UnSpar did not accept a request this large, so these items were not translated and nothing was charged. Retry the failed items.';

	public function set_up(): void {
		parent::set_up();

		// Enough credits for every run here and no free words, so each request is priced on its own.
		$this->unspar->set_balance( 100000, 0 );
	}

	public function test_a_run_of_about_three_megabytes_goes_in_several_requests_within_nginxs_default_and_costs_exactly_the_estimate(): void {
		$this->unspar->limit_body( self::NGINX_DEFAULT );

		$posts = array();
		for ( $i = 1; $i <= 16; $i++ ) {
			$posts[] = $this->large_post( 'Raised bed guide ' . $i, 10, 18000 );
		}

		$run       = $this->start_unspar( $posts );
		$estimates = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$bytes     = array_column( $estimates, 'bytes' );

		$this->assertGreaterThan( 3000000, array_sum( $bytes ), 'The run is about 3 MB of request bodies.' );
		$this->assertGreaterThanOrEqual( 3, count( $estimates ), 'The byte budget splits it into several requests.' );
		$this->assertLessThanOrEqual( UnSparSource::LIMITS['bytes'], max( $bytes ), 'Each request stays within the budget.' );
		$this->assertSame( array(), $this->refused_as_too_large(), 'No request was refused.' );
		$this->assertSame( 16, (int) $run['estimate']['items']['create'], 'One estimate for the whole run.' );

		$job = $this->work_unspar( $run['job'], null, 200 );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );
		$this->assertSame( array( 'done' ), array_values( array_unique( array_column( $job['items'], 'status' ) ) ) );
		$this->assertCount( count( $estimates ), $this->submissions(), 'The run sends the requests the estimate priced.' );
		$this->assertLessThanOrEqual( UnSparSource::LIMITS['bytes'], max( array_column( $this->submissions(), 'bytes' ) ) );
		$this->assertSame( array(), $this->refused_as_too_large() );
		$this->assertSame( (int) $run['estimate']['cost'], $job['spent'], 'Several requests cost exactly the confirmed estimate.' );
	}

	public function test_a_request_refused_as_too_large_is_split_until_unspar_accepts_and_the_run_sends_the_accepted_requests(): void {
		// Below the plugin's own budget, so UnSpar's server refuses the first request; two pages with their notes' lines fit.
		$this->unspar->limit_body( 17000 );

		$posts = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$posts[] = $this->large_post( 'Compost note ' . $i, 1, 5500 );
		}

		$estimate  = $this->unspar_estimate( $posts );
		$asked     = $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' );
		$refused   = $this->refused_as_too_large();
		$requests  = $this->stored_requests( (string) $estimate['id'] );
		$by_body   = array_map( static fn ( array $request ): string => (string) wp_json_encode( $request['body'] ), $asked );
		$item_sets = array_map( static fn ( array $request ): array => $request['items'], $requests );

		$this->assertCount( 3, $refused, 'The request of eight and both halves of four were too large.' );
		$this->assertCount( 7, $asked, 'Eight, then two of four, then four of two.' );
		$this->assertSame( count( $by_body ), count( array_unique( $by_body ) ), 'No body was sent twice.' );
		$this->assertCount( 4, $requests, 'The estimate stores the four accepted requests.' );
		$this->assertSame( array( 2, 2, 2, 2 ), array_map( 'count', $item_sets ) );
		$this->assertSame( 8, (int) $estimate['items']['create'], 'Every page is in the run.' );
		$this->assertSame( array(), $estimate['left_out'] );

		$before   = count( $this->unspar->requests );
		$response = $this->api( 'POST', '/jobs', array(), self::unspar_body( $posts ) + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( $before, $this->unspar->requests, 'The confirmed start asks nothing.' );

		$job  = $this->work_unspar( (string) $this->data( $response )['job']['id'], null, 100 );
		$sent = $this->submissions();

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );
		$this->assertSame( $item_sets, array_map( static fn ( array $request ): array => array_column( $request['body']['batches'], 'batch_id' ), $sent ), 'The run sends exactly the accepted requests, in order.' );
		$this->assertCount( 3, $this->refused_as_too_large(), 'No body that got 413 went again.' );
		$this->assertSame( (int) $estimate['cost'], $job['spent'] );
	}

	public function test_a_page_too_large_even_alone_is_skipped_with_its_note_and_never_sent_after_the_estimate(): void {
		$this->unspar->limit_body( 20000 );

		$small = $this->large_post( 'Seed swap', 1, 1500 );
		$big   = $this->large_post( 'Insulin pumps compared', 2, 15000 );
		$more  = array( $this->large_post( 'Mulch basics', 1, 1500 ), $this->large_post( 'Rain barrels', 1, 1500 ) );
		$posts = array_merge( array( $small, $big ), $more );
		$note  = 'The page "Insulin pumps compared" is too large for UnSpar to take in one request, so it is left out of this run. Split it into shorter pages, or translate it another way.';

		$estimate = $this->unspar_estimate( $posts );
		$left_out = array_values( array_filter( $estimate['left_out'], static fn ( array $entry ): bool => $big === (int) $entry['object']['id'] ) );

		$this->assertCount( 1, $left_out, (string) wp_json_encode( $estimate['left_out'] ) );
		$this->assertSame( 'skipped', $left_out[0]['status'] );
		$this->assertSame( $note, $left_out[0]['note'] );
		$this->assertNull( $left_out[0]['error'], 'No error, so nothing offers a retry that cannot help.' );
		$this->assertSame( 3, (int) $estimate['items']['create'], 'The other pages are estimated.' );
		$this->assertSame( 1, (int) $estimate['items']['skipped'] );
		$this->assertGreaterThan( 0, (int) $estimate['cost'] );

		$after    = count( $this->unspar->requests );
		$response = $this->api( 'POST', '/jobs', array(), self::unspar_body( $posts ) + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$job   = $this->work_unspar( (string) $this->data( $response )['job']['id'], null, 100 );
		$items = array_column( $job['items'], null, 'post' );

		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'skipped', $items[ $big ]['status'] );
		$this->assertSame( $note, $items[ $big ]['note'] );
		$this->assertNull( $items[ $big ]['error'] );

		foreach ( array_merge( array( $small ), $more ) as $post ) {
			$this->assertSame( 'done', $items[ $post ]['status'] );
		}

		foreach ( array_slice( $this->unspar->requests, $after ) as $request ) {
			$batches = is_array( $request['body']['batches'] ?? null ) ? $request['body']['batches'] : array();

			$this->assertNotContains( $big, array_map( static fn ( array $batch ): int => (int) ( $batch['object']['id'] ?? 0 ), $batches ), 'After the estimate, no request carries the page.' );
		}

		$this->assertSame( (int) $estimate['cost'], $job['spent'] );
	}

	public function test_an_estimate_whose_every_page_is_too_large_prices_nothing_and_says_so(): void {
		$this->unspar->limit_body( 3000 );

		$posts = array( $this->large_post( 'Orchard plan', 1, 4000 ), $this->large_post( 'Pond plan', 1, 4000 ) );

		$data = $this->estimate( self::unspar_body( $posts ) );

		$this->assertFalse( $data['changed'], 'Nothing would be translated.' );
		$this->assertSame( 0, (int) $data['estimate']['cost'] );
		$this->assertSame( 2, (int) $data['estimate']['items']['skipped'] );
		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $data['estimate']['left_out'], 'status' ) );
		$this->assertStringContainsString( 'Leave out "Orchard plan" in German: The page "Orchard plan" is too large for UnSpar', implode( ' ', $data['summary'] ) );
		$this->assertStringNotContainsString( 'confirm_estimate', implode( ' ', $data['summary'] ), 'There is nothing to confirm.' );
	}

	public function test_a_413_at_submission_fails_only_that_requests_items_charges_nothing_and_later_requests_go_ahead(): void {
		// Two pages with their notes' lines fit in a request.
		$this->unspar->limit_body( 17000 );

		$posts = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$posts[] = $this->large_post( 'Herb spiral ' . $i, 1, 5500 );
		}

		$run      = $this->start_unspar( $posts );
		$requests = $this->stored_requests( $run['job'] );
		$this->assertCount( 2, $requests, 'The estimate split the run into two requests.' );

		// The web server refuses the first submission; the second goes through.
		$this->unspar->limit_body( null );
		$this->unspar->fail( '#^/api/v1/translation-jobs$#', 413, 1 );

		$job   = $this->work_unspar( $run['job'], null, 100 );
		$items = array_column( $job['items'], null, 'id' );

		$this->assertSame( 'done', $job['status'], 'A run with done items is done.' );

		foreach ( $requests[0]['items'] as $item_id ) {
			$item = $items[ $item_id ];

			$this->assertSame( 'failed', $item['status'] );
			$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
			$this->assertSame( 'too_large', $item['error']['details']['reason'] );
			$this->assertSame( 413, $item['error']['details']['status'] );
			$this->assertSame( self::TOO_LARGE, $item['note'] );
			$this->assertSame( 'Retry the failed items.', $item['error']['next_step']['text'] );
			$this->assertStringNotContainsStringIgnoringCase( 'connect again', (string) $item['note'] . ' ' . (string) $item['error']['next_step']['text'] );
		}

		foreach ( $requests[1]['items'] as $item_id ) {
			$this->assertSame( 'done', $items[ $item_id ]['status'], 'The later request went ahead.' );
		}

		$jobs = $this->unspar->jobs();
		$this->assertCount( 1, $jobs, 'UnSpar holds a job for the second request only.' );
		$this->assertSame( (int) $this->requests_of( $run['job'] )[1]['charged'], $job['spent'], 'Nothing was charged for the refused request.' );
		$this->assertSame( 0, (int) $this->requests_of( $run['job'] )[0]['charged'] );
	}

	public function test_a_413_to_a_fresh_estimate_inside_a_running_run_fails_its_items_without_a_split(): void {
		$posts = array( $this->large_post( 'Leek bed', 1, 2000 ), $this->large_post( 'Onion bed', 1, 2000 ) );
		$run   = $this->start_unspar( $posts );

		// UnSpar's estimate ran out, so the submission is refused and the items wait for a fresh estimate.
		$this->unspar->expire_estimates();
		$this->poll_now( $run['job'], 0.0 );
		$this->assertCount( 1, $this->submissions() );

		$this->unspar->limit_body( 1000 );
		$before = count( $this->unspar->requests );
		$job    = $this->work_unspar( $run['job'] );
		$later  = array_slice( $this->unspar->requests, $before );

		$this->assertCount( 1, $later, 'One fresh estimate, and nothing splits.' );
		$this->assertSame( '/api/v1/translation-jobs/estimate', $later[0]['path'] );
		$this->assertCount( 1, $this->refused_as_too_large() );
		$this->assertCount( 1, $this->submissions(), 'The body that got 413 was never submitted.' );
		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 0, $job['spent'] );

		foreach ( $job['items'] as $item ) {
			$this->assertSame( 'sitechorus_source_failed', $item['error']['code'] );
			$this->assertSame( 'too_large', $item['error']['details']['reason'] );
			$this->assertSame( self::TOO_LARGE, $item['note'] );
			$this->assertSame( 'Retry the failed items.', $item['error']['next_step']['text'] );
			$this->assertStringNotContainsStringIgnoringCase( 'connect again', (string) $item['note'] );
		}
	}

	public function test_the_runners_own_grouping_of_items_the_estimate_did_not_plan_stays_within_the_byte_budget(): void {
		$this->unspar->limit_body( self::NGINX_DEFAULT );

		$posts = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$posts[] = $this->large_post( 'Greenhouse diary ' . $i, 10, 18000 );
		}

		$run = $this->start_unspar( $posts );
		$this->assertCount( 2, $this->stored_requests( $run['job'] ) );

		// Both planned requests are refused at submission (UnSpar's estimates ran out), so every item goes again in requests the runner groups itself.
		$this->unspar->expire_estimates();
		$before = count( $this->unspar->requests );

		$job   = $this->work_unspar( $run['job'], null, 200 );
		$later = array_slice( $this->unspar->requests, $before );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( array_column( $job['items'], 'error' ) ) );
		$this->assertSame( array(), $this->refused_as_too_large() );
		$this->assertGreaterThanOrEqual( 2, count( array_filter( $later, static fn ( array $request ): bool => '/api/v1/translation-jobs/estimate' === $request['path'] ) ), 'The runner estimated its own requests.' );
		$this->assertLessThanOrEqual( UnSparSource::LIMITS['bytes'], max( array_column( $later, 'bytes' ) ), 'Each stays within the byte budget.' );
		$this->assertLessThanOrEqual( (int) $run['estimate']['cost'], $job['spent'] );
	}

	/**
	 * A published post of paragraphs of so many characters each, mostly
	 * long words, so the bytes of a request grow much faster than its words.
	 *
	 * @param string $title      Title.
	 * @param int    $parts      Paragraphs.
	 * @param int    $characters Characters per paragraph.
	 * @return int
	 */
	private function large_post( string $title, int $parts, int $characters ): int {
		$content = '';

		for ( $i = 1; $i <= $parts; $i++ ) {
			$text = "{$title}, part {$i}:";

			while ( mb_strlen( $text ) < $characters ) {
				$text .= ' Gartenbewässerungsanlagenwartung';
			}

			$content .= "<!-- wp:paragraph -->\n<p>" . mb_substr( $text, 0, $characters ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}

		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
	}

	/**
	 * The requests a stored estimate (or the run it started) planned.
	 *
	 * @param string $id Estimate or run ID.
	 * @return list<array{items:list<string>}>
	 */
	private function stored_requests( string $id ): array {
		$job = ( new JobsTable() )->find( $id );

		$this->assertNotNull( $job );

		return array_values( $job->estimate['remote']['requests'] ?? array() );
	}

	/**
	 * The answers of UnSpar's web server to bodies that were too large.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function refused_as_too_large(): array {
		return array_values( array_filter( $this->unspar->api_answers, static fn ( array $answer ): bool => 413 === $answer['status'] ) );
	}
}
