<?php
/**
 * The whole UnSpar scenario with the fake UnSpar: connect, translate every
 * post into a new language, turn on automatic updates, correct a part by
 * hand, change the original, and see one automatic run send only the
 * changed part; plus what an automatic update does when UnSpar cannot run.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ActionScheduler_Store;
use SiteChorus\Admin\UnSparCallbackScreen;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Runner;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class UnSparAutoUpdatesTest extends UnSparRunsTestCase {

	/**
	 * The administrator logged in, named Lena Hartmann.
	 *
	 * @var int
	 */
	private int $me;

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();

		add_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		delete_option( AutoUpdateQueue::OPTION );
		delete_option( AutoUpdateProblems::OPTION );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		wp_update_user(
			array(
				'ID'           => $this->me,
				'display_name' => 'Lena Hartmann',
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		unset( $_GET['code'], $_GET['state'], $_GET['iss'], $_GET['error'] );

		parent::tear_down();
	}

	/**
	 * A published post of three paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function three_paragraphs( string $title ): int {
		$content = '';

		foreach ( array( 'Water the beds in the morning.', 'Mulch keeps the soil moist.', 'Harvest the herbs before they flower.' ) as $text ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
		}

		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * Connect UnSpar by OAuth as the card does: start, approve at the fake
	 * UnSpar, come back to the callback screen.
	 */
	private function connect_by_oauth(): void {
		$started = $this->data( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ) );

		foreach ( $this->unspar->approve( (string) $started['authorization_url'] ) as $name => $value ) {
			$_GET[ $name ] = $value;
		}

		UnSparCallbackScreen::handle();
		$outcome = (array) UnSparCallbackScreen::outcome();

		$this->assertSame( 'connected', $outcome['outcome'] ?? null, (string) ( $outcome['message'] ?? '' ) );
	}

	/**
	 * Run the automatic update of a pair as its action would, then work
	 * through the run with every poll due at once.
	 *
	 * @param string $edition Edition.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function automatic_run( string $edition ): ?array {
		$job = ( new AutoUpdates() )->run( 'unspar', $edition );

		if ( null === $job ) {
			return null;
		}

		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return $this->work_unspar( $job );
	}

	/**
	 * Pending actions of UnSpar's automatic update into an edition.
	 *
	 * @param string $edition Edition.
	 * @return int
	 */
	private function pending( string $edition ): int {
		return count(
			as_get_scheduled_actions(
				array(
					'hook'   => AutoUpdates::HOOK,
					'args'   => array( 'unspar', $edition ),
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);
	}

	/**
	 * Rows of automatic updates on "Needs attention".
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attention(): array {
		return array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $this->me ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_update' ) ) );
	}

	public function test_the_project_scenario_from_connecting_to_an_automatic_update(): void {
		// 1. A bilingual site with the fake UnSpar, not connected.
		delete_option( Connection::OPTION );
		$posts = array(
			$this->three_paragraphs( 'Herb spiral' ),
			$this->three_paragraphs( 'Raised beds' ),
			$this->three_paragraphs( 'Compost' ),
		);
		$item  = $this->data( $this->api( 'GET', '/sources/unspar' ) );
		$this->assertFalse( $item['ready'] );
		$this->assertSame( 'not_connected', $item['reason'] );

		// 2. Connect UnSpar, and the card's facts.
		$this->connect_by_oauth();
		$item = $this->data( $this->api( 'GET', '/sources/unspar' ) );
		$this->assertTrue( $item['ready'] );
		$this->assertSame( 'Birkenhof', $item['team'] );
		$this->assertSame( 25, $item['credits'] );
		$this->assertSame( 'Lena Hartmann', $item['connection']['approved_by']['name'] );
		$this->assertFalse( $item['auto_update']['on'] );

		// 3. A new hidden language, Spanish; every post into it with UnSpar, free words first.
		$this->add_edition( 'es', 'Spanish', false );
		$this->unspar->set_balance( 25, 20 );
		$run = $this->start_unspar( $posts, array( 'es' ) );

		$this->assertSame( 20, $run['estimate']['free_words'], 'The free words are used first.' );
		$this->assertGreaterThan( 0, $run['estimate']['cost'] );

		$job = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( (int) $run['estimate']['cost'], $job['spent'], 'The credits charged equal the confirmed estimate.' );
		$this->assertSame( 25 - (int) $run['estimate']['cost'], $this->unspar->team()['credits'] );

		$sync = new Sync();
		foreach ( $posts as $post ) {
			$member = $sync->member_for( $post, 'es' );
			$this->assertNotNull( $member, 'Every post has a Spanish version.' );
			$this->assertSame( 'machine:unspar', get_post_meta( $member->ref->id, GroupMeta::ORIGIN, true ) );
			$this->assertSame( 'up_to_date', $this->sync_report( $post, 'es' )['status'] );
		}

		// 4. Automatic updates with UnSpar.
		$turned = $this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) ) );
		$this->assertSame( 'Lena Hartmann', $turned['source']['auto_update']['by']['name'] );

		// 5. A person corrects one paragraph of the Spanish herb spiral on Side by side.
		$post      = $posts[0];
		$target    = (int) $sync->member_for( $post, 'es' )?->ref->id;
		$segments  = array_column( $this->fetch_all( $post, 'es' )['segments'], null, 'text' );
		$untouched = $segments['Water the beds in the morning.'];
		$corrected = $segments['Mulch keeps the soil moist.'];
		( new TranslationActions() )->apply_segments(
			Actor::user( $this->me ),
			$post,
			'es',
			array(
				'segments'       => array(
					array(
						'key'  => $corrected['key'],
						'hash' => $corrected['hash'],
						'text' => 'El acolchado mantiene la tierra húmeda.',
					),
				),
				'edited_by_hand' => true,
			),
			false
		);
		$this->assertSame( 'machine:unspar', get_post_meta( $target, GroupMeta::ORIGIN, true ), 'The origin stays, so it keeps qualifying.' );
		$this->assertSame( 'manual', $sync->tracking()->record( $target )?->updated_by );

		// 6. The English original changes: a paragraph not edited in Spanish, and the one that was.
		$before = count( $this->submissions() );
		HttpRecorder::reset();
		$this->write(
			$post,
			strtr(
				(string) get_post_field( 'post_content', $post ),
				array(
					'Water the beds in the morning.' => 'Water the beds early in the morning.',
					'Mulch keeps the soil moist.'    => 'Mulch keeps the soil moist for days.',
				)
			)
		);
		$this->assertSame( array(), HttpRecorder::urls(), 'Saving makes no outside request.' );
		$this->assertCount( $before, $this->submissions() );
		$this->assertSame( 1, $this->pending( 'es' ) );

		// 7. After the delay, one automatic run sends exactly the changed paragraph that was not edited by hand.
		$auto = $this->automatic_run( 'es' );

		$this->assertNotNull( $auto );
		$this->assertSame( 'done', $auto['status'], (string) wp_json_encode( $auto['items'] ) );
		$this->assertSame( 'automatic', $auto['by']['channel'] );
		$this->assertSame( 'Automatic update of "Herb spiral" in Spanish with UnSpar', $auto['title'] );

		$sent = array_slice( $this->submissions(), $before );
		$this->assertCount( 1, $sent, 'One UnSpar job.' );
		$this->assertCount( 1, $sent[0]['body']['batches'], 'One batch.' );
		$this->assertSame( array( $untouched['key'] ), array_column( $sent[0]['body']['batches'][0]['segments'], 'key' ), 'Only the changed paragraph not edited by hand.' );
		$this->assertSame( array( 'Water the beds early in the morning.' ), array_column( $sent[0]['body']['batches'][0]['segments'], 'text' ) );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'El acolchado mantiene la tierra húmeda.', $content, 'The hand-edited paragraph is unchanged.' );
		$this->assertStringContainsString( 'Water the beds early in the morning.', $content, 'The fake translated the changed paragraph.' );

		$report = $this->sync_report( $post, 'es' );
		$this->assertSame( array( $corrected['key'] ), array_column( $report['conflicts'], 'key' ), 'The hand-edited paragraph is a decision on What changed.' );

		// 8. Two saves inside the delay window cause one run.
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		$before = count( $this->submissions() );
		$second = $posts[1];
		$text   = (string) get_post_field( 'post_content', $second );
		$this->write( $second, str_replace( 'Harvest the herbs', 'Harvest all herbs', $text ) );
		$this->write( $second, str_replace( 'Harvest the herbs', 'Harvest the young herbs', $text ) );
		$this->assertSame( 1, $this->pending( 'es' ), 'One action for both saves.' );
		$this->assertSame( array( $second ), array_keys( ( new AutoUpdateQueue() )->all()['unspar']['es'] ) );

		$auto = $this->automatic_run( 'es' );
		$this->assertSame( 'done', $auto['status'] ?? null );
		$this->assertCount( $before + 1, $this->submissions(), 'One run, one UnSpar job.' );
		$this->assertNull( ( new AutoUpdates() )->run( 'unspar', 'es' ), 'Nothing is left for a second run.' );

		// 9. Disconnect.
		$this->assertSame( 200, $this->api( 'DELETE', '/sources/unspar/connection' )->get_status() );
		$this->assertFalse( $this->data( $this->api( 'GET', '/sources/unspar' ) )['ready'] );
	}

	/**
	 * A post translated into German with UnSpar and published, with
	 * automatic updates on, changed so that its automatic update started;
	 * the test works the run's actions.
	 *
	 * @return array{post:int,target:int,job:string,before:string}
	 */
	private function automatic_update_started(): array {
		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( array( $post ) )['job'] )['status'] );
		$target = (int) ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) );
		$this->write( $post, str_replace( 'in the morning', 'at dawn', (string) get_post_field( 'post_content', $post ) ) );

		$job = ( new AutoUpdates() )->run( 'unspar', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return array(
			'post'   => $post,
			'target' => $target,
			'job'    => $job,
			'before' => (string) get_post_field( 'post_content', $target ),
		);
	}

	/**
	 * The owner moves the original back to draft and writes confidential text into it.
	 *
	 * @param int $post The original.
	 */
	private function back_to_draft_with_new_text( int $post ): void {
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);
		$this->write( $post, str_replace( 'Mulch keeps the soil moist.', 'Our secret seed list is ready.', (string) get_post_field( 'post_content', $post ) ) );
	}

	public function test_an_original_back_in_draft_before_the_request_is_built_sends_unspar_nothing(): void {
		$case    = $this->automatic_update_started();
		$sent    = count( $this->submissions() );
		$credits = $this->unspar->team()['credits'];
		$this->back_to_draft_with_new_text( $case['post'] );

		$run  = $this->work_unspar( $case['job'] );
		$item = $run['items'][0];

		$this->assertSame( 'skipped', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_original_not_public', $item['error']['code'] ?? null );
		$this->assertSame( 'not_published', $item['error']['details']['reason'] ?? null );
		$this->assertSame( 'The original is not published, so its translation was not changed.', $item['note'] );
		$this->assertCount( $sent, $this->submissions(), 'No request was sent.' );
		$this->assertSame( array(), $this->requests_of( $case['job'] ), 'Nothing was reserved at UnSpar.' );
		$this->assertSame( $credits, $this->unspar->team()['credits'] );
		$this->assertSame( 0, $run['spent'] );
		$this->assertSame( 'publish', get_post_status( $case['target'] ) );
		$this->assertSame( $case['before'], (string) get_post_field( 'post_content', $case['target'] ) );
	}

	public function test_texts_that_come_back_after_the_original_went_back_to_draft_are_not_written(): void {
		$case = $this->automatic_update_started();

		// The request goes out and waits at UnSpar.
		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $case['job'] );
		$this->assertSame( 'submitted', $this->requests_of( $case['job'] )[0]['status'] ?? null );
		$this->assertSame( 'running', $this->job( $case['job'] )['items'][0]['status'] );

		$this->back_to_draft_with_new_text( $case['post'] );
		$this->unspar->script( array( 'stall' => false ) );

		$run  = $this->work_unspar( $case['job'] );
		$item = $run['items'][0];

		$this->assertSame( 'skipped', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_original_not_public', $item['error']['code'] ?? null );
		$this->assertSame( 'not_published', $item['error']['details']['reason'] ?? null );
		$this->assertSame( $case['before'], (string) get_post_field( 'post_content', $case['target'] ), 'The texts that came back were not written.' );
		$this->assertSame( 'publish', get_post_status( $case['target'] ) );

		// They stay on the item, as they do today; later runs do not reuse texts of a skipped item.
		global $wpdb;
		$this->assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SELECT received FROM %i WHERE item_id = %s', $wpdb->prefix . 'sitechorus_job_items', $item['id'] ) ) );
		$request = $this->requests_of( $case['job'] )[0];
		$this->assertSame( 'finished', $request['status'] );
		$this->assertSame( (int) $request['charged'], $run['spent'], 'What UnSpar charged for the work stays counted.' );
	}

	public function test_a_site_that_never_connected_unspar_sends_it_nothing(): void {
		delete_option( Connection::OPTION );
		$this->unspar->requests = array();
		HttpRecorder::reset();

		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->data( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) ) );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$this->write( $post, str_replace( 'in the morning', 'at dawn', (string) get_post_field( 'post_content', $post ) ) );

		$job = ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job );
		$this->assertSame( 'done', $this->work( $job )['status'] );
		$this->api( 'GET', '/sources' );
		$this->api( 'GET', '/status' );

		$this->assertSame( array(), $this->unspar->requests, 'No UnSpar request.' );
		$this->assertSame( array(), array_filter( HttpRecorder::urls(), static fn ( string $url ): bool => str_contains( $url, 'unspar' ) ) );
	}

	public function test_missing_credits_start_nothing_and_ask_to_buy_credits(): void {
		// UnSpar names personal teams "<name>'s Team"; the sentence names it on its own.
		$this->unspar->state['team']['name'] = "Vincent's Team";
		$connection                          = new Connection();
		$connection->store_facts( array( 'team' => "Vincent's Team" ) + (array) $connection->facts() );
		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( array( $post ) )['job'] )['status'] );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) );

		$this->unspar->set_balance( 0, 0 );
		$before = count( $this->submissions() );
		$this->write( $post, str_replace( 'in the morning', 'at dawn', (string) get_post_field( 'post_content', $post ) ) );

		$this->assertNull( ( new AutoUpdates() )->run( 'unspar', 'de' ) );
		$this->assertCount( $before, $this->submissions(), 'Nothing was sent to UnSpar.' );
		$this->assertNotEmpty( $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'The estimate was still asked for.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'auto_update_blocked', $rows[0]['kind'] );
		$this->assertMatchesRegularExpression( '/^1 post in German was not updated automatically\. Vincent\'s Team needs \d+ more UnSpar credits?\.$/', $rows[0]['sentence'] );
		$this->assertSame( 'Buy credits', $rows[0]['action']['label'] );
		$this->assertStringStartsWith( 'https://app.unspar.com/credits/purchase', $rows[0]['action']['url'] );
		$this->assertSame( 'Update it', $rows[0]['secondary']['label'], 'One post is "it".' );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'] );
	}

	public function test_an_ended_connection_starts_nothing_and_asks_to_connect_again(): void {
		delete_option( Connection::OPTION );
		$this->connect_by_oauth();
		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( array( $post ) )['job'] )['status'] );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) );
		$this->write( $post, str_replace( 'in the morning', 'at dawn', (string) get_post_field( 'post_content', $post ) ) );

		( new Connection() )->end( Connection::ENDED_EXPIRED );
		$this->unspar->requests = array();

		$this->assertNull( ( new AutoUpdates() )->run( 'unspar', 'de' ) );
		$this->assertSame( array(), $this->unspar->requests, 'An ended connection is never used.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 post in German was not updated automatically. The UnSpar connection ended because it was not used for 30 days.', $rows[0]['sentence'] );
		$this->assertSame( 'Connect again', $rows[0]['action']['label'] );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all(), 'The pairs leave the queue.' );
	}

	public function test_a_reached_cap_pauses_automatic_updates_with_unspar(): void {
		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( array( $post ) )['job'] )['status'] );
		$this->unspar->set_balance( 25, 0 );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'monthly_cap' => 0 ) );
		$this->write( $post, str_replace( 'in the morning', 'at dawn', (string) get_post_field( 'post_content', $post ) ) );

		$this->assertNull( ( new AutoUpdates() )->run( 'unspar', 'de' ) );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 post in German was not updated automatically. The run would have gone over the monthly cap of 0 credits for UnSpar.', $rows[0]['sentence'] );
		$this->assertSame( 'Change the cap', $rows[0]['action']['label'] );
	}
}
