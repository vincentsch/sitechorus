<?php
/**
 * Automatic updates with WordPress AI: the setting, the queue, the run and
 * what happens when it cannot run.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ActionScheduler_Store;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\FailedItems;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\Runner;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\SourceChecks;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\JobsTestCase;

final class AutoUpdatesTest extends JobsTestCase {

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

		parent::tear_down();
	}

	/**
	 * A post translated into German with WordPress AI.
	 *
	 * @param string $title Title.
	 * @return array{0:int,1:int} The original and its translation.
	 */
	private function translated_by_ai( string $title = 'Watering tomatoes' ): array {
		$post = $this->format_post( 'blocks-post.html', $title );
		$run  = $this->work( $this->start_ai( array( $post ) ) );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );

		$target = ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->assertIsInt( $target );
		$this->assertSame( 'machine:wordpress-ai', get_post_meta( $target, GroupMeta::ORIGIN, true ) );

		return array( $post, $target );
	}

	/**
	 * Turn automatic updates of WordPress AI on over the API.
	 *
	 * @return array<string,mixed> The source as the answer shows it.
	 */
	private function turn_on(): array {
		$response = $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response )['source'];
	}

	/**
	 * The pending actions of a source and edition.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return array<int,\ActionScheduler_Action>
	 */
	private function pending( string $source = 'wordpress-ai', string $edition = 'de' ): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => AutoUpdates::HOOK,
				'args'     => array( $source, $edition ),
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 20,
			)
		);
	}

	/**
	 * Queued originals of a source and edition.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return list<int>
	 */
	private function queued( string $source = 'wordpress-ai', string $edition = 'de' ): array {
		return array_keys( ( new AutoUpdateQueue() )->all()[ $source ][ $edition ] ?? array() );
	}

	/**
	 * Run the pair's automatic update as its action would, then work through the run.
	 *
	 * @param string $source  Source.
	 * @param string $edition Edition.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function run_auto_update( string $source = 'wordpress-ai', string $edition = 'de' ): ?array {
		$job = ( new AutoUpdates() )->run( $source, $edition );

		if ( null === $job ) {
			return null;
		}

		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return $this->work( $job );
	}

	/**
	 * The "Needs attention" rows of automatic updates for the admin.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attention(): array {
		return array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $this->me ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_update' ) ) );
	}

	public function test_turning_automatic_updates_on_records_who_and_when(): void {
		$source = $this->turn_on();

		$this->assertTrue( $source['auto_update']['on'] );
		$this->assertSame( $this->me, $source['auto_update']['by']['id'] );
		$this->assertSame( 'Lena Hartmann', $source['auto_update']['by']['name'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T/', $source['auto_update']['since'] );
		$this->assertSame( 'Turned on automatic updates with WordPress AI.', $this->latest_activity( 'source_changed' ) );

		$listed = array_column( $this->data( $this->api( 'GET', '/sources' ) )['items'], null, 'id' );
		$this->assertSame( $source['auto_update'], $listed['wordpress-ai']['auto_update'] );
		// Always an object, so `auto_update.on` is a boolean for every source.
		$off = array(
			'on'    => false,
			'by'    => null,
			'since' => null,
		);
		$this->assertSame( $off, $listed['manual']['auto_update'] );
		$this->assertSame( $off, $listed['agent']['auto_update'] );
		$this->assertSame( $off, $listed['unspar']['auto_update'], 'Off by default.' );
		foreach ( $listed as $id => $item ) {
			$this->assertIsBool( $item['auto_update']['on'], $id );
		}
		$this->assertSame( $this->me, ( new SettingsStore() )->get()->auto_update( 'wordpress-ai' )['by'] ?? null );

		// Turning it on again changes nothing; turning it off removes it.
		$again = $this->data( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) ) );
		$this->assertFalse( $again['changed'] );
		$turned = $this->data( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => false ) ) );
		$this->assertTrue( $turned['changed'] );
		$this->assertSame( $off, $turned['source']['auto_update'] );
		$this->assertSame( 'Turned off automatic updates with WordPress AI.', $this->latest_activity( 'source_changed' ) );
	}

	public function test_by_hand_and_the_coding_agent_have_no_automatic_updates(): void {
		foreach ( array( 'manual', 'agent' ) as $id ) {
			$response = $this->api( 'PATCH', '/sources/' . $id, array(), array( 'auto_update' => true ) );
			$this->assert_error( $response, 400, 'sitechorus_invalid_setting' );
		}
	}

	public function test_turning_them_on_needs_the_right_to_start_runs(): void {
		// Someone who may manage SiteChorus but not translate.
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $manager )->add_cap( 'sitechorus_manage' );
		$this->login_with_application_password( $manager );

		$response = $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) );
		$error    = $this->assert_error( $response, 403, 'sitechorus_forbidden' );

		$this->assertSame( 'You can turn on automatic updates only if you may start translation runs yourself.', $error['message'] );
		$this->assertNull( ( new SettingsStore() )->get()->auto_update( 'wordpress-ai' ) );
	}

	public function test_a_changed_original_updates_its_translation_in_one_automatic_run(): void {
		[ $post, $target ] = $this->translated_by_ai();
		$this->turn_on();
		$this->ai->calls = array();
		HttpRecorder::reset();

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry all day' ) );

		$this->assertSame( array( $post ), $this->queued() );
		$this->assertCount( 1, $this->pending(), 'One action per source and edition.' );
		$this->assertSame( array(), $this->ai->calls, 'Saving sends nothing.' );

		// The editor panel says the translation updates by itself.
		$members = $this->data( $this->api( 'GET', '/content/post/' . $post ) )['members'];
		$this->assertTrue( $members['de']['auto_update_queued'] );
		$this->assertFalse( $members['en']['auto_update_queued'], 'An original is never queued.' );
		$this->assertSame( array(), HttpRecorder::urls(), 'Saving makes no outside request.' );

		$run = $this->run_auto_update();

		$this->assertNotNull( $run );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'automatic', $run['by']['channel'] );
		$this->assertSame( $this->me, $run['by']['user'] );
		$this->assertSame( 'Automatic update of "Watering tomatoes" in German with WordPress AI', $run['title'] );
		$this->assertSame(
			array(
				'objects' => array(
					array(
						'kind' => 'post',
						'id'   => $post,
					),
				),
			),
			(array) $run['selection']
		);
		$this->assertSame( 'update', $run['items'][0]['action'] );
		$this->assertSame( 'done', $run['items'][0]['status'] );
		$this->assertSame( 'run', $run['operation'], 'An automatic update never translates again.' );
		$this->assertFalse( $run['include_edited'] );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		$this->assertStringContainsString( 'keep the leaves dry all day', (string) get_post_field( 'post_content', $target ) );
		$this->assertCount( 1, $this->ai->keys_sent(), 'Only the changed part was sent.' );
		$this->assertSame( array(), $this->queued(), 'The queue is empty again.' );
		$this->assertFalse( $this->data( $this->api( 'GET', '/content/post/' . $post ) )['members']['de']['auto_update_queued'] );
	}

	public function test_an_automatic_update_fills_the_empty_texts_of_the_posts_image(): void {
		[ $post, $target ] = $this->translated_by_ai();
		$image             = self::factory()->attachment->create_object(
			'tomatoes.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Tomatoes on the vine',
			)
		);

		// Both versions show the image; its German texts are empty.
		set_post_thumbnail( $post, $image );
		set_post_thumbnail( $target, $image );
		$this->turn_on();

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry all day' ) );
		$run = $this->run_auto_update();

		$this->assertNotNull( $run );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( 'post', 'media' ), array_column( array_column( $run['items'], 'object' ), 'kind' ) );
		$this->assertSame( 'update', $run['items'][0]['action'] );

		wp_cache_delete( $image, 'post_meta' );
		$this->assertSame( 'DE Tomatoes on the vine', MediaTextsService::stored( $image )->text( 'de', MediaTexts::TITLE ) );
	}

	public function test_saving_several_times_queues_one_run_and_the_ceiling_holds(): void {
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();

		$before = time();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, please' ) );
		$this->edit( $post, array( 'keep the leaves dry, please' => 'keep the leaves very dry' ) );
		$this->edit( $post, array( 'keep the leaves very dry' => 'keep all leaves dry' ) );

		$pending = $this->pending();
		$this->assertCount( 1, $pending, 'Saving three times leaves one action.' );
		$this->assertSame( array( $post ), $this->queued() );

		$at = reset( $pending )->get_schedule()->get_date()?->getTimestamp() ?? 0;
		$this->assertGreaterThanOrEqual( $before + AutoUpdateQueue::DELAY, $at, 'Five minutes after the latest save.' );
		$this->assertLessThanOrEqual( time() + AutoUpdateQueue::DELAY, $at );

		// An original queued long ago keeps the run within 30 minutes of it.
		$queue                                = get_option( AutoUpdateQueue::OPTION );
		$queue['wordpress-ai']['de'][ $post ] = time() - 28 * MINUTE_IN_SECONDS;
		update_option( AutoUpdateQueue::OPTION, $queue, false );
		$this->edit( $post, array( 'keep all leaves dry' => 'keep all the leaves dry' ) );

		$pending = $this->pending();
		$this->assertCount( 1, $pending );
		$this->assertLessThanOrEqual( time() + 2 * MINUTE_IN_SECONDS, reset( $pending )->get_schedule()->get_date()?->getTimestamp() ?? PHP_INT_MAX );
	}

	public function test_a_translation_qualifies_by_its_origin_also_after_a_hand_edit(): void {
		[ $post, $target ] = $this->translated_by_ai();
		$this->turn_on();

		// A person corrects one part on Side by side: the last writer becomes "By hand", the origin stays.
		$part = array_column( $this->fetch_all( $post )['segments'], null, 'text' )['Patience'];
		( new TranslationActions() )->apply_segments(
			Actor::user( $this->me ),
			$post,
			'de',
			array(
				'segments'       => array(
					array(
						'key'  => $part['key'],
						'hash' => $part['hash'],
						'text' => 'Von Hand korrigiert.',
					),
				),
				'edited_by_hand' => true,
			),
			false
		);
		$this->assertSame( 'manual', ( new Sync() )->tracking()->record( $target )?->updated_by );
		$this->assertSame( 'machine:wordpress-ai', get_post_meta( $target, GroupMeta::ORIGIN, true ) );
		$this->assertSame( array(), $this->queued(), 'A hand edit of the translation queues nothing.' );

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry at noon' ) );

		$this->assertSame( array( $post ), $this->queued(), 'The corrected page still updates itself.' );

		$run = $this->run_auto_update();
		$this->assertSame( 'done', $run['status'] ?? null );
		$this->assertStringContainsString( 'Von Hand korrigiert.', (string) get_post_field( 'post_content', $target ), 'The hand edit stays.' );
	}

	public function test_a_translation_made_by_an_agent_or_by_hand_is_not_queued(): void {
		$this->turn_on();
		$post   = $this->format_post( 'blocks-post.html', 'Agent page' );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];
		$this->assertSame( 'agent', get_post_meta( $target, GroupMeta::ORIGIN, true ) );

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry today' ) );

		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->pending() );
	}

	public function test_automatic_updates_off_change_nothing(): void {
		[ $post ] = $this->translated_by_ai();

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry now' ) );

		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->pending() );
		$this->assertFalse( get_option( AutoUpdateQueue::OPTION ), 'No option is written.' );
	}

	public function test_a_draft_rule_makes_a_pending_update_and_flag_only_no_run(): void {
		[ $post, $target ] = $this->translated_by_ai();
		$this->turn_on();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry tonight' ) );
		$run = $this->run_auto_update();

		$this->assertSame( 'pending_update', $run['items'][0]['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertStringNotContainsString( 'tonight', (string) get_post_field( 'post_content', $target ), 'The published page keeps its text.' );

		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'flag_only' ) );
		$this->edit( $post, array( 'keep the leaves dry tonight' => 'keep the leaves dry at night' ) );

		$this->assertSame( array(), $this->queued(), 'Only mark as outdated queues nothing.' );
		$this->assertNull( $this->run_auto_update() );
	}

	public function test_a_deleted_translation_is_skipped_and_never_recreated(): void {
		[ $post, $target ] = $this->translated_by_ai();
		$this->turn_on();

		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, always' ) );
		wp_delete_post( $target, true );

		$run = $this->run_auto_update();

		$this->assertSame( 'skipped', $run['items'][0]['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertNull( ( new Sync() )->member_for( $post, 'de' ), 'No new translation.' );
	}

	public function test_an_update_that_finds_the_translation_in_the_trash_settles_no_earlier_failure(): void {
		[ $tomatoes, $german_tomatoes ] = $this->translated_by_ai();
		[ $roses, $german_roses ]       = $this->translated_by_ai( 'Cutting roses' );
		$this->edit( $roses, array( 'keep the leaves dry' => 'keep the leaves very dry' ) );
		wp_trash_post( $german_tomatoes );

		// Neither the new translation of the first post nor the update of the second one arrives.
		$this->ai->queue = array( 'http_error', 'http_error' );
		$failed          = $this->work( $this->start_ai( array( $tomatoes, $roses ) ) );
		$this->assertSame( array( JobItem::FAILED, JobItem::FAILED ), array_column( $failed['items'], 'status' ), (string) wp_json_encode( $failed['items'] ) );
		$this->assertSame( array( 'create', 'update' ), array_column( $failed['items'], 'action' ) );

		// Both posts change again, and the second translation goes to the trash while its update waits.
		$this->turn_on();
		$this->ai->calls = array();
		$this->edit( $tomatoes, array( 'keep the leaves dry' => 'keep the leaves dry all day' ) );
		$this->edit( $roses, array( 'keep the leaves very dry' => 'keep the leaves dry all day' ) );
		$job = (string) ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		wp_trash_post( $german_roses );
		$run = $this->work( $job );

		$this->assertSame( array( JobItem::SKIPPED, JobItem::SKIPPED ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( 'The German version is in the trash. Restore it to update it, or translate the post to make a new one.' ), array_values( array_unique( array_column( $run['items'], 'note' ) ) ) );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( array(), ( new FailedItems() )->settled( (string) $failed['id'] ), 'Nothing was translated, so both can still be retried.' );
	}

	public function test_terms_are_never_queued(): void {
		$this->turn_on();
		$term = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$run  = $this->work(
			(string) $this->start_confirmed(
				array(
					'selection' => array(
						'objects' => array(
							array(
								'kind' => 'term',
								'id'   => $term,
							),
						),
					),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id']
		);
		$this->assertSame( 'done', $run['status'] );

		wp_update_term( $term, 'category', array( 'description' => 'Everything about the garden.' ) );

		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
	}

	public function test_a_scheduled_original_publishing_queues_its_outdated_translations(): void {
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();

		// The original is scheduled and changed; nothing is announced while it is not published.
		wp_update_post(
			array(
				'ID'            => $post,
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry tomorrow' ) );
		$this->assertSame( array(), $this->queued() );

		wp_publish_post( $post );

		$this->assertSame( array( $post ), $this->queued() );
	}

	public function test_an_original_another_run_works_on_is_left_to_it(): void {
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, mostly' ) );

		// A person started an update of the same page with the same source.
		$other = $this->start_ai( array( $post ) );

		$this->assertNull( ( new AutoUpdates() )->run( 'wordpress-ai', 'de' ), 'No second run for the same pair.' );
		$this->assertSame( array( $post ), $this->queued(), 'It waits until that run ended.' );
		$this->assertSame( 'done', $this->work( $other )['status'] );

		$this->assertNull( ( new AutoUpdates() )->run( 'wordpress-ai', 'de' ) );
		$this->assertSame( array(), $this->queued() );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_an_original_that_changes_while_a_person_updates_it_is_updated_after_that(): void {
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, really' ) );
		( new AutoUpdateQueue() )->add( 'wordpress-ai', 'de', array( $post => time() - MINUTE_IN_SECONDS ) );

		// A person updates it at once, and the original changes again meanwhile.
		$other = $this->start_ai( array( $post ) );
		$this->assertNull( ( new AutoUpdates() )->run( 'wordpress-ai', 'de' ) );
		$this->ai->while_out = function () use ( $post ): void {
			$this->edit( $post, array( 'keep the leaves dry, really' => 'keep the leaves dry, truly' ) );
		};
		$this->assertSame( 'sitechorus_source_changed', $this->work( $other )['items'][0]['error']['code'] ?? null );

		$this->assertSame( array( $post ), $this->queued() );
		$this->assertSame( 'done', $this->run_auto_update()['status'] ?? null, 'What the run of the person sent does not stand in the way.' );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_an_item_that_failed_because_the_original_changed_is_queued_again(): void {
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, really' ) );

		$job = ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		// The original changes again while the run works on it.
		$this->ai->while_out = function () use ( $post ): void {
			$this->edit( $post, array( 'keep the leaves dry, really' => 'keep the leaves dry, truly' ) );
		};
		delete_option( AutoUpdateQueue::OPTION );

		$run = $this->work( $job );

		$this->assertSame( 'sitechorus_source_changed', $run['items'][0]['error']['code'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertSame( array( $post ), $this->queued(), 'The pair waits for the next automatic update.' );
		$this->assertSame( 'done', $this->run_auto_update()['status'] ?? null );
	}

	/**
	 * A published translation whose automatic update started while its
	 * original was published, and whose original the owner then moved back
	 * to draft with confidential new text, before the worker reached it.
	 *
	 * @return array{post:int,target:int,job:string,before:string}
	 */
	private function update_started_before_the_original_went_back_to_draft(): array {
		[ $post, $target ] = $this->translated_by_ai();
		$this->turn_on();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, please' ) );

		// The automatic update starts and waits for its worker.
		$job = ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$this->assertSame( 'update', $this->job( $job )['items'][0]['action'] );

		// Before the worker reaches the item, the owner unpublishes the original and writes
		// into it, no longer than the reserved share, so nothing but the rule stops the update.
		$before = (string) get_post_field( 'post_content', $target );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);
		$this->edit( $post, array( 'keep the leaves dry, please' => 'mind the secret launch date' ) );
		$this->ai->calls = array();

		return array(
			'post'   => $post,
			'target' => $target,
			'job'    => $job,
			'before' => $before,
		);
	}

	public function test_an_original_moved_back_to_draft_after_its_update_started_leaves_the_published_translation_as_it_was(): void {
		$case = $this->update_started_before_the_original_went_back_to_draft();

		$run  = $this->work( $case['job'] );
		$item = $run['items'][0];

		$this->assertSame( 'publish', get_post_status( $case['target'] ), 'The translation is still published.' );
		$this->assertSame( $case['before'], (string) get_post_field( 'post_content', $case['target'] ), 'It keeps its previous text.' );
		$this->assertStringNotContainsString( 'secret launch', (string) get_post_field( 'post_content', $case['target'] ), 'None of the draft\'s text is in it.' );
		$this->assertSame( 'skipped', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_original_not_public', $item['error']['code'] ?? null );
		$this->assertSame( 'not_published', $item['error']['details']['reason'] ?? null );
		$this->assertSame( $case['target'], $item['error']['details']['post'] ?? null );
		$this->assertSame( $case['post'], $item['error']['details']['source'] ?? null );
		$this->assertSame( 'The original is not published, so its translation was not changed.', $item['error']['message'] );
		$this->assertSame( $item['error']['message'], $item['note'] );
		$this->assertSame( 'Publish the original first, then update the translation.', $item['error']['next_step']['text'] ?? null );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent to the source.' );
		$this->assertSame( 0, $run['spent'], 'Nothing was spent.' );
		$this->assertSame( 'outdated', $this->sync_report( $case['post'] )['status'], 'The translation stays outdated.' );
	}

	public function test_an_original_published_again_updates_the_translation_it_left_outdated(): void {
		$case = $this->update_started_before_the_original_went_back_to_draft();
		$this->assertSame( 'skipped', $this->work( $case['job'] )['items'][0]['status'] );
		$this->assertSame( array(), $this->queued() );

		// Published again, the automatic update queues itself.
		wp_publish_post( $case['post'] );
		$this->assertSame( array( $case['post'] ), $this->queued() );

		$run = $this->run_auto_update();

		$this->assertSame( 'done', $run['items'][0]['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertStringContainsString( 'mind the secret launch date', (string) get_post_field( 'post_content', $case['target'] ), 'Now that the original is public, so is its text.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $case['post'] )['status'] );
	}

	public function test_a_protected_original_skips_the_update_of_an_open_translation_and_says_why(): void {
		[ $post, $target ] = $this->translated_by_ai();
		$this->turn_on();
		$before = (string) get_post_field( 'post_content', $target );

		// The original gets a password after its translation was published, and then changes.
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => 'compost heap',
			)
		);
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry for members' ) );
		$this->assertSame( array( $post ), $this->queued() );

		$run  = $this->run_auto_update();
		$item = $run['items'][0] ?? array();

		$this->assertSame( 'skipped', $item['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertSame( 'sitechorus_original_not_public', $item['error']['code'] ?? null );
		$this->assertSame( 'password', $item['error']['details']['reason'] ?? null );
		$this->assertSame( 'The original has a password and its translation does not, so the translation was not changed.', $item['note'] );
		$this->assertSame( 'Give the translation the original\'s password, then update it again.', $item['error']['next_step']['text'] ?? null );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( '', get_post_field( 'post_password', $target ), 'SiteChorus does not change the translation\'s password by itself.' );
		$this->assertStringNotContainsString( 'compost heap', (string) wp_json_encode( $run ), 'The password never appears in the run.' );

		// Once the translation has the original's password, the next update writes again.
		wp_update_post(
			array(
				'ID'            => $target,
				'post_password' => 'compost heap',
			)
		);
		$this->edit( $post, array( 'keep the leaves dry for members' => 'keep the leaves dry for all members' ) );

		$this->assertSame( 'done', $this->run_auto_update()['items'][0]['status'] ?? null );
		$this->assertStringContainsString( 'keep the leaves dry for all members', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_lost_rights_turn_automatic_updates_off_with_an_attention_row(): void {
		[ $post ] = $this->translated_by_ai();

		// Lena turned automatic updates on, and then lost the right to start runs.
		$lena     = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$store    = new SettingsStore();
		$settings = $store->get();
		$store->save(
			$settings->with_auto_update(
				'wordpress-ai',
				array(
					'on'    => true,
					'by'    => $lena,
					'since' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				)
			)
		);
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, thanks' ) );
		get_userdata( $lena )->add_cap( 'sitechorus_translate', false );

		$this->assertNull( ( new AutoUpdates() )->run( 'wordpress-ai', 'de' ) );
		$this->assertNull( ( new SettingsStore() )->get()->auto_update( 'wordpress-ai' ), 'Automatic updates turned themselves off.' );
		$this->assertSame( 'Automatic updates with WordPress AI stopped because Lena Hartmann can no longer start translation runs.', $this->latest_activity( 'auto_updates_stopped' ) );

		$rows = $this->attention();

		$this->assertCount( 2, $rows );
		$this->assertSame( 'auto_update_stopped', $rows[0]['kind'] );
		$this->assertSame( 'Automatic updates with WordPress AI stopped because Lena Hartmann can no longer start translation runs. Turn them on again in Translation sources.', $rows[0]['sentence'] );
		$this->assertSame( 'Open Translation sources', $rows[0]['action']['label'] );
		$this->assertNull( $rows[0]['secondary'] );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'], 'The translation stays outdated.' );

		// The post that waited is not forgotten.
		$this->assertSame( 'auto_update_blocked', $rows[1]['kind'] );
		$this->assertSame( '1 post in German was not updated automatically.', $rows[1]['sentence'] );
		$this->assertSame( 'Update it', $rows[1]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[1]['action']['url'] );

		// Turning them on again clears the row of the stop.
		$this->turn_on();
		$this->assertSame( array( $rows[1] ), $this->attention() );
	}

	public function test_a_source_that_is_not_ready_starts_nothing_and_says_so(): void {
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, still' ) );

		$this->ai->enabled = false;
		delete_option( SourceChecks::OPTION );

		$this->assertNull( ( new AutoUpdates() )->run( 'wordpress-ai', 'de' ) );
		$this->assertSame( array(), $this->queued(), 'The pairs leave the queue.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'auto_update_blocked', $rows[0]['kind'] );
		$this->assertStringStartsWith( '1 post in German was not updated automatically. WordPress AI is not ready.', $rows[0]['sentence'] );
		$this->assertSame( 'Update it', $rows[0]['secondary']['label'], 'One post is "it".' );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['secondary']['url'] );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'], 'The translation stays outdated.' );

		// The next automatic update that starts clears it.
		$this->ai->enabled = true;
		$this->edit( $post, array( 'keep the leaves dry, still' => 'keep the leaves dry, again' ) );
		$this->assertSame( 'done', $this->run_auto_update()['status'] ?? null );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_reached_cap_pauses_automatic_updates(): void {
		[ $post ] = $this->translated_by_ai();
		$this->turn_on();
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => 1 ) );
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, by the way' ) );

		$this->assertNull( ( new AutoUpdates() )->run( 'wordpress-ai', 'de' ) );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 post in German was not updated automatically. The run would have gone over the monthly cap of 1 word for WordPress AI.', $rows[0]['sentence'] );
		$this->assertSame( 'Change the cap', $rows[0]['action']['label'] );
		$this->assertSame( 'PATCH /sources/wordpress-ai', $rows[0]['action']['api'] );
	}

	public function test_an_api_client_cannot_start_an_automatic_run(): void {
		[ $post ] = $this->translated_by_ai();
		$this->edit( $post, array( 'keep the leaves dry' => 'keep the leaves dry, okay' ) );

		$response = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
				'automatic' => true,
			)
		);

		$this->assertNotSame( 202, $response->get_status(), 'No run starts without a confirmed estimate.' );
	}

	public function test_the_status_lists_the_attention_kinds_after_failed_runs(): void {
		$this->turn_on();
		( new AutoUpdateProblems() )->stopped( 'wordpress-ai', 'Automatic updates with WordPress AI stopped because Lena Hartmann can no longer start translation runs.' );

		$status = $this->data( $this->api( 'GET', '/status' ) );
		$kinds  = array_column( $status['attention'], 'kind' );

		$this->assertContains( 'auto_update_stopped', $kinds );
	}

	public function test_each_site_of_a_network_has_its_own_setting_and_queue(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs on a network.' );
		}

		$this->turn_on();
		$queue = new AutoUpdateQueue();
		$queue->add( 'wordpress-ai', 'de', array( 41 => time() ) );

		$other = self::factory()->blog->create();
		switch_to_blog( $other );

		try {
			$this->assertNull( ( new SettingsStore() )->get()->auto_update( 'wordpress-ai' ), 'The other site has automatic updates off.' );
			$this->assertSame( array(), ( new AutoUpdateQueue() )->all(), 'And an empty queue.' );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( array( 41 ), $this->queued() );
	}

	/**
	 * The newest activity message of an action.
	 *
	 * @param string $action Action.
	 * @return string|null
	 */
	private function latest_activity( string $action ): ?string {
		global $wpdb;

		$message = $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM %i WHERE action = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'sitechorus_activity', $action ) );

		return is_string( $message ) ? $message : null;
	}
}
