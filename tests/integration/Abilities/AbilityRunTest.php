<?php
/**
 * Running the SiteChorus abilities: each one runs its REST route.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Tests\Support\AbilitiesTestCase;

final class AbilityRunTest extends AbilitiesTestCase {

	public function test_get_status_answers_without_input_what_its_route_answers(): void {
		$route = $this->data( $this->api( 'GET', '/status' ) );

		$this->assertSame( $route, $this->answer( 'sitechorus/get-status' ) );
		$this->assertSame( $route, $this->answer( 'sitechorus/get-status', array() ) );
	}

	public function test_read_abilities_answer_what_their_routes_answer_for_the_same_person(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$job_id = $this->start_ai( array( $post ) );
		$this->work( $job_id );

		$reads = array(
			array( 'sitechorus/list-editions', array(), '/editions', array() ),
			array( 'sitechorus/get-coverage', array( 'by' => 'type' ), '/coverage', array( 'by' => 'type' ) ),
			array(
				'sitechorus/list-content',
				array(
					'edition' => 'de',
					'limit'   => 5,
				),
				'/content',
				array(
					'edition' => 'de',
					'limit'   => 5,
				),
			),
			array(
				'sitechorus/get-content',
				array(
					'kind' => 'post',
					'id'   => $post,
				),
				"/content/post/{$post}",
				array(),
			),
			array(
				'sitechorus/get-sync',
				array(
					'kind'    => 'post',
					'id'      => $post,
					'edition' => 'de',
				),
				"/content/post/{$post}/sync",
				array( 'edition' => 'de' ),
			),
			array( 'sitechorus/get-job', array( 'id' => $job_id ), "/jobs/{$job_id}", array() ),
			array( 'sitechorus/list-sources', array(), '/sources', array() ),
		);

		foreach ( $reads as list( $name, $input, $path, $query ) ) {
			$this->assertSame( $this->data( $this->api( 'GET', $path, $query ) ), $this->answer( $name, $input ), $name );
		}
	}

	public function test_an_agent_reads_which_texts_of_an_earlier_run_an_estimate_reuses(): void {
		// The first of two calls is answered, the second refused: the first one's texts stay with the failed run.
		$post            = $this->long_post( 60 );
		$this->ai->queue = array( 'text', 'http_error' );
		$failed          = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'failed', $failed['status'] );

		$run      = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$estimate = $this->answer( 'sitechorus/estimate-job', $run );
		$reused   = $estimate['reused'];

		$this->assertSame( array( 'parts', 'words', 'since', 'sentence' ), array_keys( $reused ) );
		$this->assertSame( $failed['estimate']['segments'], $reused['parts'] + $estimate['segments'], 'Every part is either reused or sent.' );
		$this->assertStringContainsString( $reused['parts'] . ' parts use texts WordPress AI sent on ', $reused['sentence'] );
		$this->assertStringEndsWith( ' ' . $reused['sentence'], $estimate['sentence'] );

		$started = $this->answer( 'sitechorus/create-job', $run + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( $reused, $started['estimate']['reused'] );
		$this->assertSame( $reused, $this->answer( 'sitechorus/get-job', array( 'id' => $started['job']['id'] ) )['estimate']['reused'] );
	}

	public function test_an_agent_reads_why_a_run_is_paused_and_when_it_goes_on(): void {
		$job_id          = $this->start_ai( array( $this->format_post( 'blocks-post.html' ) ) );
		$this->ai->queue = array( 'unavailable', 'unavailable', 'unavailable' );
		$this->work( $job_id, null, 3 );

		$run = $this->answer( 'sitechorus/get-job', array( 'id' => $job_id ) );
		$this->assertSame( $this->data( $this->api( 'GET', "/jobs/{$job_id}" ) ), $run );
		$this->assertSame( 'running', $run['status'] );
		$this->assertSame( array( 'since', 'next_try_at', 'reason', 'source', 'sentence' ), array_keys( $run['paused'] ) );
		$this->assertSame( array( 'source_unavailable', 'wordpress-ai' ), array( $run['paused']['reason'], $run['paused']['source'] ) );
		$this->assertStringStartsWith( 'Paused: WordPress AI cannot translate right now.', $run['paused']['sentence'] );

		$this->assertContains( 'run_paused', array_column( $this->answer( 'sitechorus/get-status' )['attention'], 'kind' ) );
	}

	public function test_get_segments_answers_a_long_page_a_thousand_parts_at_a_time(): void {
		$source = $this->long_post( 1100 );
		$pages  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$this->assertGreaterThan( 1000, count( $pages['segments'] ) );

		$input = array(
			'kind'    => 'post',
			'id'      => $source,
			'edition' => 'de',
		);
		$first = $this->answer( 'sitechorus/get-segments', $input );

		$this->assertCount( 1000, $first['segments'], 'At most 1,000 parts per call.' );
		$this->assertIsString( $first['next_cursor'] );
		$this->assertSame( array_keys( $pages['pages'][0] ), array_keys( $first ), 'The first page\'s fields.' );

		$rest = $this->answer( 'sitechorus/get-segments', $input + array( 'cursor' => $first['next_cursor'] ) );

		$this->assertNull( $rest['next_cursor'] );
		$this->assertSame( $first['batch_id'], $rest['batch_id'] );
		$this->assertSame( $first['source_fingerprint'], $rest['source_fingerprint'] );
		$this->assertSame( $pages['segments'], array_merge( $first['segments'], $rest['segments'] ), 'Both calls together are the route\'s document.' );

		// Without a translation, a limit is refused rather than ignored.
		$this->assertWPError( $this->run_ability( 'sitechorus/get-segments', $input + array( 'limit' => 10 ) ) );
	}

	public function test_a_fetched_document_goes_back_as_it_is_and_a_dry_run_changes_nothing(): void {
		$source   = $this->format_post( 'blocks-post.html' );
		$address  = array(
			'kind'    => 'post',
			'id'      => $source,
			'edition' => 'de',
		);
		$document = $this->answer( 'sitechorus/get-segments', $address );

		$document['segments'] = array_map(
			static fn ( array $part ): array => array( 'text' => 'DE ' . $part['text'] ) + $part,
			$document['segments']
		);

		$dry = $this->answer( 'sitechorus/apply-segments', array( 'dry_run' => true ) + $address + $document );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertNotEmpty( $dry['summary'] );
		$this->assertSame( 'missing', $this->sync_report( $source )['status'], 'A dry run changes nothing.' );

		$applied = $this->answer( 'sitechorus/apply-segments', array( 'status' => 'publish' ) + $address + $document );
		$this->assertSame( 'up_to_date', $applied['status'], (string) wp_json_encode( $applied ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );
	}

	public function test_a_write_with_the_same_idempotency_key_runs_once_and_answers_the_same(): void {
		$input = array(
			'id'       => 'fr',
			'language' => 'fr',
			'locale'   => 'fr_FR',
			'name'     => 'French',
		);

		$created = count( array_keys( $this->activity_actions(), 'edition_created', true ) );
		$preview = $this->answer( 'sitechorus/create-edition', $input + array( 'dry_run' => true ) );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertNotEmpty( $preview['summary'] );
		$this->assertNull( ( new EditionRegistry() )->find( 'fr' ), 'A dry run adds nothing.' );

		$first  = $this->answer( 'sitechorus/create-edition', $input + array( 'idempotency_key' => 'add-french' ) );
		$second = $this->answer( 'sitechorus/create-edition', $input + array( 'idempotency_key' => 'add-french' ) );

		$this->assertSame( $first, $second );
		$this->assertNotNull( ( new EditionRegistry() )->find( 'fr' ) );
		$this->assertCount( $created + 1, array_keys( $this->activity_actions(), 'edition_created', true ), 'One write.' );

		// Activity names the person, with the channel of the API.
		$entry = $this->activity_of( get_current_user_id() )[0];
		$this->assertSame( 'edition_created', $entry['action'] );
		$this->assertSame( 'api', $entry['channel'] );
		$this->assertSame( '', $entry['client'] );

		// Without the key, the same request is a second write, which the route refuses.
		$this->assert_refused( $this->run_ability( 'sitechorus/create-edition', $input ), 'sitechorus_edition_exists', 409 );
	}

	public function test_a_run_can_be_stopped_and_posts_linked_with_a_dry_run_first(): void {
		$job_id = $this->start_ai( array( $this->format_post( 'blocks-post.html' ) ) );

		$preview = $this->answer(
			'sitechorus/cancel-job',
			array(
				'id'      => $job_id,
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 'queued', $this->job( $job_id )['status'] );

		$this->answer( 'sitechorus/cancel-job', array( 'id' => $job_id ) );
		$this->assertSame( 'cancelled', $this->job( $job_id )['status'] );

		$first   = self::factory()->post->create( array( 'post_title' => 'Raised beds' ) );
		$german  = self::factory()->post->create( array( 'post_title' => 'Hochbeete' ) );
		$members = array(
			'members' => array(
				array(
					'kind' => 'post',
					'id'   => $first,
				),
				array(
					'kind'    => 'post',
					'id'      => $german,
					'edition' => 'de',
				),
			),
		);

		$this->assertTrue( $this->answer( 'sitechorus/link-translations', $members + array( 'dry_run' => true ) )['dry_run'] );
		$this->assertNotContains( $german, array_column( $this->data( $this->api( 'GET', "/content/post/{$first}" ) )['members'], 'id' ), 'A dry run links nothing.' );

		$this->assertTrue( $this->answer( 'sitechorus/link-translations', $members )['changed'] );
		$this->assertContains( $german, array_column( $this->data( $this->api( 'GET', "/content/post/{$first}" ) )['members'], 'id' ) );

		$menu     = wp_create_nav_menu( 'Main menu' );
		$switcher = $this->answer(
			'sitechorus/place-switcher',
			array(
				'placement' => 'menu',
				'menu_id'   => $menu,
				'dry_run'   => true,
			)
		);
		$this->assertTrue( $switcher['dry_run'] );
		$this->assertSame( array(), wp_get_nav_menu_items( $menu ), 'A dry run places nothing.' );
	}

	public function test_a_failure_carries_the_catalogue_code_the_request_id_and_the_next_step(): void {
		$missing = self::factory()->post->create();
		wp_delete_post( $missing, true );

		$error = $this->run_ability(
			'sitechorus/get-content',
			array(
				'kind' => 'post',
				'id'   => $missing,
			)
		);
		$data  = $this->assert_refused( $error, 'sitechorus_object_not_found', 404 );

		$route = $this->data( $this->api( 'GET', "/content/post/{$missing}" ) );
		$this->assertSame( $route['message'] . ' ' . $route['data']['next_step']['text'], $error->get_error_message() );
		$this->assertSame( $route['data']['next_step'], $data['next_step'] );
		$this->assertSame( $route['data']['details'], $data['details'] );
	}
}
