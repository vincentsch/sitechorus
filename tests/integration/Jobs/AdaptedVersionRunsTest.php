<?php
/**
 * Runs and automatic updates leave adapted versions to a person, and posts
 * kept only in their own language out of everything that is not asked for
 * by name.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\JobsTestCase;

final class AdaptedVersionRunsTest extends JobsTestCase {

	private const NOTE = 'German has an adapted version of this page, so runs leave it to you. Check What changed, or make it a translation.';

	public function set_up(): void {
		parent::set_up();

		add_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		delete_option( AutoUpdateQueue::OPTION );
		as_unschedule_all_actions( AutoUpdates::HOOK );

		// WordPress's default category would be work for a run over everything.
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de', true );
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		as_unschedule_all_actions( AutoUpdates::HOOK );

		parent::tear_down();
	}

	/**
	 * A published post of three paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function original( string $title = 'Coffee grinders' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_name'    => sanitize_title( $title ),
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>We tested ten grinders.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>The best one costs 90 euros.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Clean it once a week.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * A post translated by WordPress AI whose version is an adapted one
	 * now, with one paragraph edited by hand, and whose original changed.
	 *
	 * @param string $title Title.
	 * @return array{0:int,1:int} The original and the adapted version.
	 */
	private function outdated_adapted_version( string $title = 'Coffee grinders' ): array {
		$post   = $this->original( $title );
		$run    = $this->work( $this->start_ai( array( $post ) ) );
		$target = (int) $run['items'][0]['translation'];

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->set_role( $target, 'adaptation' );
		$this->change( $target, 'DE The best one costs 90 euros.', 'In Deutschland kostet sie 99 Euro.' );
		$this->change( $post, 'Clean it once a week.', 'Clean it twice a week.' );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'] );
		$this->ai->calls = array();
		HttpRecorder::reset();

		return array( $post, $target );
	}

	/**
	 * Change a version's role over the API.
	 *
	 * @param int         $id   Post ID.
	 * @param string|null $role Role.
	 */
	private function set_role( int $id, ?string $role ): void {
		$response = $this->api( 'POST', "/content/post/{$id}/role", array(), array( 'role' => $role ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Change a post's text as its author would.
	 *
	 * @param int    $id   Post ID.
	 * @param string $from Text to replace.
	 * @param string $to   New text.
	 */
	private function change( int $id, string $from, string $to ): void {
		$content = (string) get_post_field( 'post_content', $id );
		$this->assertStringContainsString( $from, $content );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => str_replace( $from, $to, $content ),
				)
			)
		);
	}

	/**
	 * Check that an adapted version was left alone: nothing sent, nothing
	 * reserved, its text as it was.
	 *
	 * @param int                 $target The adapted version.
	 * @param string              $before Its content before.
	 * @param array<string,mixed> $run    The run.
	 */
	private function assert_left_alone( int $target, string $before, array $run ): void {
		$this->assertSame( array( 'left_outdated' ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( self::NOTE, $run['items'][0]['note'] );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
		$this->assertSame( array(), HttpRecorder::urls() );
		$this->assertSame( 0, $run['spent'] );
		$this->assertSame( 0, $run['reserved'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
	}

	/**
	 * The selections a run can name an outdated adapted version with.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function selections(): array {
		return array(
			'by ID'                     => array( 'ids' ),
			'by a filter'               => array( 'filter' ),
			'everything'                => array( 'all' ),
			'translate again'           => array( 'again' ),
			'again, with parts by hand' => array( 'again_all' ),
		);
	}

	/**
	 * @dataProvider selections
	 * @param string $by How the run names it.
	 */
	public function test_every_run_lists_it_as_left_to_the_person_and_sends_nothing( string $by ): void {
		[ $post, $target ] = $this->outdated_adapted_version();
		$before            = (string) get_post_field( 'post_content', $target );
		$body              = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);

		if ( 'filter' === $by ) {
			$body['selection'] = array( 'filter' => array( 'status' => 'outdated' ) );
		} elseif ( 'all' === $by ) {
			$body['selection'] = array( 'all' => true );
		} elseif ( str_starts_with( $by, 'again' ) ) {
			$body += array(
				'again'          => true,
				'include_edited' => 'again_all' === $by,
			);
		}

		$dry = $this->estimate( $body );
		$this->assertSame( 0, $dry['estimate']['words'] );
		$this->assertSame( 1, $dry['estimate']['items']['left_outdated'] );
		$this->assertSame(
			array(
				array(
					'object'  => array(
						'kind' => 'post',
						'id'   => $post,
					),
					'title'   => 'Coffee grinders',
					'edition' => 'de',
					'status'  => 'left_outdated',
					'note'    => self::NOTE,
					'error'   => null,
				),
			),
			$dry['estimate']['left_out']
		);
		$this->assertContains( '1 adapted version is left to you.', $dry['summary'] );
		$this->assertSame( 1, $dry['estimate']['adapted_left_out'] );
		$this->assertContains( 'Leave out "Coffee grinders" in German: ' . self::NOTE, $dry['summary'] );

		$this->assert_left_alone( $target, $before, $this->work( (string) $this->start_confirmed( $body )['job']['id'] ) );
		$this->assertSame( 'outdated', $this->sync_report( $post )['status'], 'It still needs attention.' );
	}

	/**
	 * German (Austria)'s version of an English page is made from the German
	 * translation, and a run names the English page.
	 *
	 * @dataProvider selections
	 * @param string $by How the run names it.
	 */
	public function test_one_made_from_a_translation_is_left_to_the_person_by_a_run_from_the_original( string $by ): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
			)
		);
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de-at', true );

		$post   = $this->original();
		$german = (int) $this->work( $this->start_ai( array( $post ) ) )['items'][0]['translation'];
		$copy   = $this->data(
			$this->api(
				'POST',
				"/content/post/{$post}/translations",
				array(),
				array(
					'edition' => 'de-at',
					'role'    => 'adaptation',
					'status'  => 'publish',
				)
			)
		);
		$target = (int) $copy['post_id'];
		$body   = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de-at' ),
			'source'    => 'wordpress-ai',
		);
		$note   = str_replace( 'German', 'German (Austria)', self::NOTE );

		$this->assertSame( $german, $copy['source_id'] );
		$this->assertSame( 'Already up to date.', $this->estimate( $body )['estimate']['left_out'][0]['note'] );

		$this->change( $target, 'DE The best one costs 90 euros.', 'In Österreich kostet sie 95 Euro.' );
		$this->change( $german, 'DE Clean it once a week.', 'Reinigen Sie sie zweimal pro Woche.' );
		$this->ai->calls = array();
		HttpRecorder::reset();
		$before = (string) get_post_field( 'post_content', $target );

		if ( 'filter' === $by ) {
			$body['selection'] = array( 'filter' => array( 'status' => 'outdated' ) );
		} elseif ( 'all' === $by ) {
			$body['selection'] = array( 'all' => true );
		} elseif ( str_starts_with( $by, 'again' ) ) {
			$body += array(
				'again'          => true,
				'include_edited' => 'again_all' === $by,
			);
		}

		$dry = $this->estimate( $body );
		$this->assertSame( array( array( $post, 'left_outdated', $note, null ) ), array_map( static fn ( array $item ): array => array( $item['object']['id'], $item['status'], $item['note'], $item['error'] ), $dry['estimate']['left_out'] ) );
		$this->assertSame( 1, $dry['estimate']['adapted_left_out'] );
		$this->assertContains( '1 adapted version is left to you.', $dry['summary'] );

		$run = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$this->assertSame( array( array( 'left_outdated', $note ) ), array_map( static fn ( array $item ): array => array( $item['status'], $item['note'] ), $run['items'] ) );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
		$this->assertSame( array( 0, 0 ), array( $run['spent'], $run['reserved'] ) );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
	}

	public function test_update_now_starts_no_run_and_says_why_without_asking_for_a_source(): void {
		[ $post, $target ] = $this->outdated_adapted_version();
		$before            = (string) get_post_field( 'post_content', $target );

		foreach ( array( array(), array( 'source' => 'wordpress-ai' ) ) as $more ) {
			$response = $this->api( 'POST', "/content/post/{$post}/sync", array(), array( 'edition' => 'de' ) + $more );
			$answer   = $this->data( $response );

			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $answer ) );
			$this->assertFalse( $answer['changed'] );
			$this->assertNull( $answer['job'] );
			$this->assertSame( self::NOTE, $answer['note'] );
		}

		$this->assertSame( 'wordpress-ai', RunChoices::of( get_current_user_id() )['source'], 'No run, so no choice of a source for next time.' );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
	}

	public function test_an_up_to_date_one_is_up_to_date_for_a_run_and_left_alone_by_translate_again(): void {
		$post   = $this->original();
		$target = (int) $this->work( $this->start_ai( array( $post ) ) )['items'][0]['translation'];
		$this->set_role( $target, 'adaptation' );
		$this->ai->calls = array();

		$body = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$dry  = $this->estimate( $body );
		$this->assertSame( 'Already up to date.', $dry['estimate']['left_out'][0]['note'] );
		$this->assertNotContains( '1 adapted version is left to you.', $dry['summary'] );
		$this->assertSame( 0, $dry['estimate']['adapted_left_out'] );

		$dry = $this->estimate( $body + array( 'again' => true ) );
		$this->assertSame( self::NOTE, $dry['estimate']['left_out'][0]['note'] );
		$this->assertContains( '1 adapted version is left to you.', $dry['summary'] );
		$this->assertSame( 1, $dry['estimate']['adapted_left_out'] );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_a_copy_without_a_check_is_left_to_the_person_too(): void {
		$post   = $this->original();
		$target = $this->original( 'Kaffeemühlen' );
		( new EditionAssignments() )->set( ( new ContentObjects() )->get( ObjectRef::post( $target ) ), ( new EditionRegistry() )->get( 'de' ) );
		( new TranslationGroups() )->link( Actor::system(), ObjectRef::POST, array( array( 'id' => $post ), array( 'id' => $target ) ) );
		$this->set_role( $target, 'adaptation' );
		$this->assertSame( 'unknown_baseline', $this->sync_report( $post )['status'] );

		$dry = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 'left_outdated', $dry['estimate']['left_out'][0]['status'] );
		$this->assertSame( self::NOTE, $dry['estimate']['left_out'][0]['note'] );
		$this->assertNull( $dry['estimate']['left_out'][0]['error'] );
	}

	public function test_a_retry_of_a_failed_item_leaves_it_to_the_person(): void {
		$post   = $this->original();
		$target = (int) $this->work( $this->start_ai( array( $post ) ) )['items'][0]['translation'];
		$this->change( $post, 'Clean it once a week.', 'Clean it twice a week.' );

		$this->ai->queue = array( 'http_error' );
		$failed          = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'failed', $failed['status'] );

		$this->set_role( $target, 'adaptation' );
		$before          = (string) get_post_field( 'post_content', $target );
		$this->ai->calls = array();

		$body = array( 'selection' => array( 'job_items_failed_of' => $failed['id'] ) );
		$dry  = $this->estimate( $body );
		$this->assertSame( self::NOTE, $dry['estimate']['left_out'][0]['note'] );
		$this->assert_left_alone( $target, $before, $this->work( (string) $this->start_confirmed( $body )['job']['id'] ) );
	}

	public function test_a_role_changed_after_planning_or_while_the_texts_were_on_their_way_is_respected(): void {
		$post   = $this->original();
		$target = (int) $this->work( $this->start_ai( array( $post ) ) )['items'][0]['translation'];
		$this->change( $post, 'Clean it once a week.', 'Clean it twice a week.' );
		$before          = (string) get_post_field( 'post_content', $target );
		$this->ai->calls = array();

		// Between the start and the first action.
		$job = $this->start_ai( array( $post ) );
		$this->set_role( $target, 'adaptation' );
		$run = $this->work( $job );
		$this->assertSame( array( 'left_outdated' ), array_column( $run['items'], 'status' ) );
		$this->assertSame( self::NOTE, $run['items'][0]['note'] );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( 0, $run['spent'] );
		$this->assertSame( $run['reserved'], $run['released'], 'What was reserved is free again.' );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );

		// While the source is translating.
		$this->set_role( $target, 'translation' );
		$this->ai->while_out = function () use ( $target ): void {
			$this->set_role( $target, 'adaptation' );
		};
		$run                 = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertSame( array( 'left_outdated' ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( self::NOTE, $run['items'][0]['note'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
	}

	public function test_one_part_can_be_translated_by_request_and_the_coding_agent_writes_it_as_any_translation(): void {
		[ $post, $target ] = $this->outdated_adapted_version();

		// The person asked for this one part: a paragraph edited by hand whose original changed too.
		$this->change( $post, 'The best one costs 90 euros.', 'The best one costs 95 euros.' );
		$conflict = $this->sync_report( $post )['conflicts'][0];
		$body     = array(
			'edition'    => 'de',
			'key'        => $conflict['key'],
			'resolution' => 'take',
			'source'     => 'wordpress-ai',
		);
		$dry      = $this->data( $this->api( 'POST', "/content/post/{$post}/conflicts", array(), $body + array( 'dry_run' => true ) ) );
		$this->assertSame( 1, $dry['estimate']['segments'] );
		$started = $this->api( 'POST', "/content/post/{$post}/conflicts", array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$run = $this->work( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertStringContainsString( 'DE The best one costs 95 euros.', (string) get_post_field( 'post_content', $target ) );
		$this->assertStringNotContainsString( 'DE Clean it twice a week.', (string) get_post_field( 'post_content', $target ), 'Only the part asked for.' );

		// The agent fetches what changed and sends it back.
		$changed = $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) );
		$sent    = $this->put_parts(
			$post,
			array(
				'batch_id'           => $changed['pages'][0]['batch_id'],
				'source_fingerprint' => $changed['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $changed['segments'] ),
			)
		);
		$this->assertSame( 200, $sent->get_status(), (string) wp_json_encode( $sent->get_data() ) );
		$this->assertStringContainsString( 'DE Clean it twice a week.', (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		$this->assertSame( 'adaptation', get_post_meta( $target, GroupMeta::ROLE, true ) );
	}

	public function test_parts_a_person_wrote_wait_for_a_decision_only_while_it_is_a_translation(): void {
		[ $post, $target ] = $this->outdated_adapted_version();
		$this->change( $post, 'The best one costs 90 euros.', 'The best one costs 95 euros.' );

		$stands = function () use ( $post ): array {
			$member = $this->data( $this->api( 'GET', "/content/post/{$post}" ) )['members']['de'];

			return array(
				$member['status'],
				$member['needs_update'],
				$member['conflicts'],
				$member['changed_parts'],
				$this->coverage()['conflicts'],
				count(
					$this->data(
						$this->api(
							'GET',
							'/content',
							array(
								'edition'   => 'de',
								'conflicts' => 'true',
							)
						)
					)['items']
				),
			);
		};

		// Nothing would overwrite the person's paragraph, so both parts are parts that changed.
		$this->assertSame( array( 'outdated', true, 0, 2, 0, 0 ), $stands() );
		$report = $this->sync_report( $post );
		$this->assertCount( 1, $report['change_set']['changed'] );
		$this->assertSame( array( 'changed' ), array_column( $report['conflicts'], 'reason' ), 'The part itself says why it was kept.' );
		$page = $this->fetch_all( $post, 'de', array( 'only' => 'conflicts' ) );
		$this->assertSame( array( $report['conflicts'][0]['key'] ), array_column( $page['segments'], 'key' ) );
		$this->assertSame( 0, $page['pages'][0]['translation']['conflicts'] );

		// The same page as a translation waits for the person, and back.
		$this->set_role( $target, 'translation' );
		$this->assertSame( array( 'outdated', true, 1, 1, 1, 1 ), $stands() );
		$this->set_role( $target, 'adaptation' );
		$this->assertSame( array( 'outdated', true, 0, 2, 0, 0 ), $stands() );

		// Settling the part says what is true of an adapted version.
		$keep = array(
			'edition'    => 'de',
			'key'        => $report['conflicts'][0]['key'],
			'resolution' => 'keep',
		);
		$dry  = $this->data( $this->api( 'POST', "/content/post/{$post}/conflicts", array(), $keep + array( 'dry_run' => true ) ) );
		$real = $this->data( $this->api( 'POST', "/content/post/{$post}/conflicts", array(), $keep ) );
		$next = 'Nothing updates an adapted version automatically. When the original changes this part again, it shows as outdated again.';

		foreach ( array( $dry, $real ) as $answer ) {
			$member = ( (array) $answer['translation']['members'] )['de'];

			$this->assertSame( 'outdated', $answer['status'] );
			$this->assertSame( array(), $answer['conflicts'] );
			$this->assertSame( $next, $answer['next_change'] );
			$this->assertStringContainsString( 'because other parts of the original changed too.', $answer['summary'][1] );
			$this->assertSame( array( 0, 1 ), array( $member['conflicts'], $member['changed_parts'] ) );
		}

		$this->assertSame( array( 'outdated', true, 0, 1, 0, 0 ), $stands() );
	}

	public function test_one_part_of_several_the_person_wrote_is_translated_and_the_rest_waits_for_nothing(): void {
		[ $post, $target ] = $this->outdated_adapted_version();
		$this->change( $target, 'DE We tested ten grinders.', 'Wir haben in Wien getestet.' );
		$this->change( $post, 'The best one costs 90 euros.', 'The best one costs 95 euros.' );
		$this->change( $post, 'We tested ten grinders.', 'We tested twelve grinders.' );

		$conflicts = $this->sync_report( $post )['conflicts'];
		$this->assertCount( 2, $conflicts );
		$body    = array(
			'edition'    => 'de',
			'key'        => $conflicts[0]['key'],
			'resolution' => 'take',
			'source'     => 'wordpress-ai',
		);
		$dry     = $this->data( $this->api( 'POST', "/content/post/{$post}/conflicts", array(), $body + array( 'dry_run' => true ) ) );
		$started = $this->api( 'POST', "/content/post/{$post}/conflicts", array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$run     = $this->work( (string) $this->data( $started )['job']['id'] );

		$this->assertSame( array( array( 'done', 1, 0 ) ), array_map( static fn ( array $item ): array => array( $item['status'], $item['parts_updated'], $item['parts_kept'] ), $run['items'] ), (string) wp_json_encode( $run['items'] ) );
		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'DE We tested twelve grinders.', $content );
		$this->assertStringContainsString( 'In Deutschland kostet sie 99 Euro.', $content );
	}

	public function test_made_a_translation_again_the_next_run_updates_it_and_parts_edited_by_hand_stay_locked(): void {
		[ $post, $target ] = $this->outdated_adapted_version();

		$this->set_role( $target, 'translation' );
		$this->assertSame( array( PartState::LOCK_EDITED ), $this->locks( $target ) );

		$run = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'DE Clean it twice a week.', $content );
		$this->assertStringContainsString( 'In Deutschland kostet sie 99 Euro.', $content, 'The part edited by hand is still locked.' );
		$this->assertSame( array( PartState::LOCK_EDITED ), $this->locks( $target ) );

		$this->set_role( $target, 'adaptation' );
		$this->assertSame( array( PartState::LOCK_EDITED ), $this->locks( $target ) );
	}

	/**
	 * The locks of a version's parts, without the unlocked ones.
	 *
	 * @param int $target Post ID.
	 * @return list<string>
	 */
	private function locks( int $target ): array {
		return array_values( array_filter( array_map( static fn ( PartState $part ): ?string => $part->lock, ( new Sync() )->state( Actor::system(), $target )->parts ) ) );
	}

	public function test_automatic_updates_never_write_one_whoever_made_it(): void {
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) )->get_status() );

		[ $post, $target ] = $this->outdated_adapted_version();
		$this->assertSame( 'machine:wordpress-ai', get_post_meta( $target, GroupMeta::ORIGIN, true ), 'A machine made it.' );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all()['wordpress-ai']['de'] ?? array(), 'Its original changed, and nothing is queued.' );
		$this->assertFalse( $this->data( $this->api( 'GET', "/content/post/{$post}" ) )['members']['de']['auto_update_queued'] );

		// Queued while it was a translation, adapted before the run: nothing starts.
		$this->set_role( $target, 'translation' );
		$this->change( $post, 'We tested ten grinders.', 'We tested twelve grinders.' );
		$this->assertSame( array( $post ), array_keys( ( new AutoUpdateQueue() )->all()['wordpress-ai']['de'] ?? array() ) );
		$this->set_role( $target, 'adaptation' );
		$before = (string) get_post_field( 'post_content', $target );
		$job    = ( new AutoUpdates() )->run( 'wordpress-ai', 'de' );

		if ( null !== $job ) {
			$this->assertSame( array( 'left_outdated' ), array_column( $this->work( $job )['items'], 'status' ) );
		}

		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
	}

	public function test_coverage_counts_it_as_outdated_without_work_for_a_run_and_needs_attention_lists_it(): void {
		[ $post ] = $this->outdated_adapted_version();

		$row = $this->coverage();
		$this->assertSame( 1, $row['outdated'] );
		$this->assertSame( 0, $row['needs_update'] );
		$this->assertSame( 0, $row['words_outdated'] );
		$this->assertSame( 0, $row['words_to_translate'] );
		$this->assertContains( '1 German page is outdated.', array_column( ( new SiteStatus() )->attention( Actor::user( get_current_user_id() ) ), 'sentence' ) );

		// The same page as a translation is work for a run.
		$target = ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->set_role( (int) $target, 'translation' );
		$row = $this->coverage();
		$this->assertSame( 1, $row['outdated'] );
		$this->assertSame( 1, $row['needs_update'] );
		$this->assertGreaterThan( 0, $row['words_to_translate'] );
	}

	/**
	 * The coverage row of German pages and posts.
	 *
	 * @return array<string,mixed>
	 */
	private function coverage(): array {
		$rows = array_values( array_filter( $this->data( $this->api( 'GET', '/coverage' ) )['items'], static fn ( array $row ): bool => 'de' === $row['edition'] && 'post' === $row['kind'] ) );
		$this->assertCount( 1, $rows );

		return $rows[0];
	}

	public function test_an_offer_to_translate_again_counts_none(): void {
		[ , $target ] = $this->outdated_adapted_version();
		$notes        = static fn ( string $readers ): array => array( 'translation_notes' => array( 'de' => array( 'readers' => $readers ) ) );

		( new SettingsService() )->update( Actor::system(), $notes( 'Austria' ) );
		$this->assertSame( array(), TranslateAgainOffers::all(), 'The only German version is an adapted one.' );

		$this->set_role( $target, 'translation' );
		( new SettingsService() )->update( Actor::system(), $notes( 'Switzerland' ) );
		$this->assertSame( array( 'de' ), array_keys( TranslateAgainOffers::all() ) );
		$this->assertSame( 1, TranslateAgainOffers::facts( 'de' )['pages'] );

		$this->set_role( $target, 'adaptation' );
		$this->assertSame( 0, TranslateAgainOffers::facts( 'de' )['pages'] ?? 0 );
	}

	public function test_a_post_kept_only_in_its_language_is_taken_only_by_name_and_the_run_says_that_this_ended(): void {
		$only  = $this->original( 'Imprint' );
		$other = $this->original( 'Coffee' );
		$this->set_role( $only, 'market_only' );

		foreach ( array(
			array( 'all' => true ),
			array( 'filter' => array( 'status' => 'missing' ) ),
			array(
				'filter' => array(
					'post_type' => 'post',
					'status'    => 'left_untranslated',
				),
			),
			array( 'filter' => array( 'post_type' => 'post' ) ),
		) as $selection ) {
			$response = $this->api(
				'POST',
				'/jobs',
				array(),
				array(
					'selection' => $selection,
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
					'dry_run'   => true,
				)
			);
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$estimate = $this->data( $response )['estimate'];
			$this->assertSame( 'left_untranslated' === ( $selection['filter']['status'] ?? '' ) ? 0 : 1, $estimate['items']['create'] ?? 0, (string) wp_json_encode( $selection ) );
		}

		$run = $this->work( $this->start_ai( array( $only, $other ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$notes = array_column( $run['items'], 'note', 'post' );
		$this->assertStringContainsString( 'It was only in English; now it has versions.', (string) $notes[ $only ] );
		$this->assertStringNotContainsString( 'It was only in', (string) $notes[ $other ] );
		$this->assertSame( 'original', get_post_meta( $only, GroupMeta::ROLE, true ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $only )['status'] );
	}

	public function test_automatic_translation_leaves_a_post_kept_only_in_its_language_alone(): void {
		$post = $this->original( 'Imprint' );
		$this->assertSame( array( 'de' ), $this->missing_in( $post ) );

		$this->set_role( $post, 'market_only' );
		$this->assertSame( array(), $this->missing_in( $post ) );
	}

	/**
	 * Languages a post is missing in, as its detail view says.
	 *
	 * @param int $id Post ID.
	 * @return list<string>
	 */
	private function missing_in( int $id ): array {
		$members = $this->data( $this->api( 'GET', "/content/post/{$id}" ) )['members'];

		return array_keys( array_filter( $members, static fn ( array $member ): bool => 'missing' === $member['status'] ) );
	}
}
