<?php
/**
 * Translating existing translations again: every part anew with today's
 * notes and glossary, as an update in which every part counts as changed.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\ItemPlanner;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\Registry;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

final class TranslateAgainTest extends JobsTestCase {

	/**
	 * A small published post translated into German by a run, up to date.
	 *
	 * @param string $title Title.
	 * @return array{0:int,1:int} The original and its translation.
	 */
	private function translated_post( string $title = 'Mulching beds' ): array {
		$post = self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_name'    => sanitize_title( $title ),
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Read the <a href=\"https://garden.example/mulch\">mulch guide</a> first.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water the beds in the morning.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Spread straw thinly.</p>\n<!-- /wp:paragraph -->",
			)
		);

		$run = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );

		$target = (int) $run['items'][0]['translation'];
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
		$this->ai->calls = array();

		return array( $post, $target );
	}

	/**
	 * The body of a run that translates posts again with WordPress AI.
	 *
	 * @param list<int>           $ids      Posts.
	 * @param bool                $included Whether parts edited by hand are included.
	 * @param array<string,mixed> $more     More fields.
	 * @return array<string,mixed>
	 */
	private static function again( array $ids, bool $included = false, array $more = array() ): array {
		return array(
			'selection'      => array( 'ids' => $ids ),
			'editions'       => array( 'de' ),
			'source'         => 'wordpress-ai',
			'again'          => true,
			'include_edited' => $included,
		) + $more;
	}

	/**
	 * A person edits the translation in WordPress.
	 *
	 * @param int    $target Translation.
	 * @param string $search Text to replace.
	 * @param string $text   New text.
	 */
	private function edit_by_hand( int $target, string $search, string $text ): void {
		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( $search, $content );
		wp_update_post(
			array(
				'ID'           => $target,
				'post_content' => str_replace( $search, $text, $content ),
			)
		);
	}

	/**
	 * The locks of a translation's parts, by source key.
	 *
	 * @param int $target Translation.
	 * @return array<string,string|null>
	 */
	private function locks( int $target ): array {
		$locks = array();

		foreach ( ( new Sync() )->state( Actor::system(), $target )->parts as $part ) {
			$locks[ $part->key ] = $part->lock;
		}

		return $locks;
	}

	/**
	 * The source key of a part whose text holds a phrase.
	 *
	 * @param int    $target Translation.
	 * @param string $phrase Phrase of the original.
	 * @return string
	 */
	private function key_with( int $target, string $phrase ): string {
		foreach ( ( new Sync() )->state( Actor::system(), $target )->parts as $part ) {
			if ( str_contains( (string) $part->after, $phrase ) ) {
				return $part->key;
			}
		}

		$this->fail( 'No part holds "' . $phrase . '".' );
	}

	/**
	 * The Needs attention rows of runs.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function run_rows(): array {
		$rows = ( new SiteStatus() )->attention( Actor::user( $this->admin() ) );

		return array_values( array_filter( $rows, static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'run' ) ) );
	}

	public function test_an_up_to_date_post_is_translated_again_part_by_part_without_its_current_text_and_keeps_its_address(): void {
		[ $post, $target ] = $this->translated_post();
		$slug              = (string) get_post_field( 'post_name', $target );
		$edited            = $this->key_with( $target, 'Spread straw thinly.' );

		$this->edit_by_hand( $target, 'DE Spread straw thinly.', 'Stroh dünn verteilen, von Hand.' );
		$this->assertSame( PartState::LOCK_EDITED, $this->locks( $target )[ $edited ] );

		// The batch of the again item: every part but the one edited by hand, none with the current translation.
		$planned = ( new ItemPlanner() )->plan( Actor::user( $this->admin() ), ( new Registry() )->get( 'wordpress-ai' ), $post, 'de', 'publish', Job::OPERATION_AGAIN );
		$this->assertSame( JobItem::ACTION_UPDATE, $planned->action );
		$this->assertNotNull( $planned->batch );
		$this->assertNotContains( $edited, $planned->batch->keys() );
		$this->assertContains( 'title', $planned->batch->keys() );
		$this->assertNotContains( 'slug', $planned->batch->keys(), 'Addresses never change.' );
		$this->assertSame( array( null ), array_values( array_unique( array_column( $planned->batch->document['segments'], 'existing_translation' ) ) ) );
		$this->assertSame( 1, $planned->edited_by_hand );

		$this->ai->prefix = 'NEU ';
		$estimate         = $this->estimate( self::again( array( $post ) ) );

		$this->assertSame( 'again', $estimate['estimate']['operation'] );
		$this->assertFalse( $estimate['estimate']['include_edited'] );
		$this->assertSame( 1, $estimate['estimate']['edited_by_hand'] );
		$this->assertSame( 1, $estimate['estimate']['existing'] );
		$this->assertSame( 0, $estimate['estimate']['kept'], 'kept keeps its meaning: no decision is open.' );
		$this->assertStringEndsWith( '1 part you edited by hand stays as it is.', $estimate['estimate']['sentence'] );
		$this->assertStringNotContainsString( 'kept and not counted', $estimate['estimate']['sentence'] );
		$this->assertSame( 'Translate again: "Mulching beds" into German with WordPress AI', $estimate['estimate']['title'] );
		$this->assertContains( 'Translate 1 post into German again; it keeps its address and publication state.', $estimate['summary'] );

		$response = $this->api( 'POST', '/jobs', array(), self::again( array( $post ) ) + array( 'confirm_estimate' => $estimate['estimate']['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$run = $this->work( (string) $this->data( $response )['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'again', $run['operation'] );
		$this->assertFalse( $run['include_edited'] );
		$this->assertSame( 'update', $run['items'][0]['action'] );
		$this->assertNotContains( $edited, $this->ai->keys_sent() );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'NEU Water the beds in the morning.', $content, 'An up-to-date part is translated again.' );
		$this->assertStringContainsString( 'Stroh dünn verteilen, von Hand.', $content, 'The part edited by hand stays.' );
		$this->assertSame( 'NEU Mulching beds', get_the_title( $target ) );
		$this->assertSame( $slug, (string) get_post_field( 'post_name', $target ), 'The address stays.' );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( PartState::LOCK_EDITED, $this->locks( $target )[ $edited ] );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		$entries  = ( new \SiteChorus\Storage\ActivityLog() )->page( Actor::system(), 20, 0, array( 'kind' => 'runs' ) )['entries'];
		$finished = array_values( array_filter( $entries, static fn ( array $entry ): bool => 'run_finished' === $entry['action'] ) );
		$this->assertStringStartsWith( 'WordPress AI translated "Mulching beds" into German again.', (string) $finished[0]['message'], 'The newest line is the run that translated again.' );
	}

	public function test_parts_edited_by_hand_are_translated_and_unlocked_when_included_and_parts_removed_by_hand_stay_removed(): void {
		[ $post, $target ] = $this->translated_post();
		$edited            = $this->key_with( $target, 'Spread straw thinly.' );
		$removed           = $this->key_with( $target, 'Water the beds in the morning.' );

		$this->edit_by_hand( $target, 'DE Spread straw thinly.', 'DE Spread straw thinly, von Hand.' );
		$this->edit_by_hand( $target, "<!-- wp:paragraph -->\n<p>DE Water the beds in the morning.</p>\n<!-- /wp:paragraph -->\n\n", '' );
		$this->assertSame( PartState::LOCK_EDITED, $this->locks( $target )[ $edited ] );
		$this->assertSame( PartState::LOCK_REMOVED, $this->locks( $target )[ $removed ] );

		$this->ai->prefix = 'NEU ';
		$started          = $this->start_confirmed( self::again( array( $post ), true ) );
		$this->assertSame( 1, $started['estimate']['edited_by_hand'] );
		$this->assertStringEndsWith( '1 part you edited by hand is translated again too.', $started['estimate']['sentence'] );
		$this->assertTrue( $started['job']['include_edited'] );

		// Worked as Action Scheduler's async request does, without a logged-in user.
		$run = $this->work_unattended( (string) $started['job']['id'] );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'NEU Spread straw thinly.', $content, 'The part edited by hand is translated again.' );
		$this->assertStringNotContainsString( 'von Hand', $content );
		$this->assertStringNotContainsString( 'Water the beds', $content, 'A part removed by hand never comes back.' );
		$this->assertNull( $this->locks( $target )[ $edited ], 'Its lock is gone, so later updates translate it.' );
		$this->assertSame( PartState::LOCK_REMOVED, $this->locks( $target )[ $removed ] );
	}

	public function test_an_update_that_waits_on_what_changed_unlocks_the_parts_once_it_is_applied(): void {
		[ $post, $target ] = $this->translated_post();
		$edited            = $this->key_with( $target, 'Spread straw thinly.' );
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );

		$this->edit_by_hand( $target, 'DE Spread straw thinly.', 'Stroh dünn verteilen, von Hand.' );

		$this->ai->prefix = 'NEU ';
		$run              = $this->work( (string) $this->start_confirmed( self::again( array( $post ), true ) )['job']['id'] );

		$this->assertSame( 'pending_update', $run['items'][0]['status'], 'The draft rule keeps the new texts as the update waiting on What changed.' );
		$this->assertStringContainsString( 'von Hand', (string) get_post_field( 'post_content', $target ), 'The published translation is unchanged meanwhile.' );
		$this->assertSame( PartState::LOCK_EDITED, $this->locks( $target )[ $edited ] );

		( new Sync() )->apply_pending( Actor::user( $this->admin() ), $target );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( 'NEU Spread straw thinly.', $content );
		$this->assertNull( $this->locks( $target )[ $edited ], 'The stored plan remembers what it unlocked.' );
	}

	public function test_what_cannot_be_translated_again_is_skipped_with_its_note(): void {
		// Not checked yet: linked by hand, without a baseline.
		$linked = self::factory()->post->create(
			array(
				'post_title'  => 'Sowing beans',
				'post_status' => 'publish',
			)
		);
		$german = self::factory()->post->create(
			array(
				'post_title'  => 'Bohnen säen',
				'post_status' => 'publish',
			)
		);
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $linked ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		// No German version at all.
		$missing = self::factory()->post->create(
			array(
				'post_title'  => 'Pruning roses',
				'post_status' => 'publish',
			)
		);

		// Every part edited by hand.
		$tiny = self::factory()->post->create(
			array(
				'post_title'   => 'Straw',
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Spread it thinly.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$run  = $this->work( $this->start_ai( array( $tiny ) ) );
		$own  = (int) $run['items'][0]['translation'];
		$this->edit_by_hand( $own, 'DE Spread it thinly.', 'Dünn verteilen.' );
		wp_update_post(
			array(
				'ID'         => $own,
				'post_title' => 'Stroh',
			)
		);

		// A term with a German translation.
		$term   = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$copied = $this->start_confirmed(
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
		);
		$this->work( (string) $copied['job']['id'] );
		$this->ai->calls = array();

		$estimate = $this->estimate(
			array(
				'selection'      => array(
					'objects' => array(
						array(
							'kind' => 'post',
							'id'   => $linked,
						),
						array(
							'kind' => 'post',
							'id'   => $missing,
						),
						array(
							'kind' => 'post',
							'id'   => $tiny,
						),
						array(
							'kind' => 'term',
							'id'   => $term,
						),
					),
				),
				'editions'       => array( 'de' ),
				'source'         => 'wordpress-ai',
				'again'          => true,
				'include_edited' => false,
			)
		)['estimate'];

		$notes = array();

		foreach ( $estimate['left_out'] as $entry ) {
			$notes[ $entry['object']['kind'] . ':' . $entry['object']['id'] ] = array( $entry['status'], $entry['note'] );
		}

		$this->assertSame( 0, (int) $estimate['items']['update'] );
		$this->assertSame( 4, (int) $estimate['items']['skipped'] );
		$this->assertSame( 0, (int) $estimate['items']['failed'], 'Nothing fails, so a run over an imported site raises no Needs attention row.' );
		$this->assertSame( array( 'skipped', 'SiteChorus has not compared this translation with its original yet, so it cannot tell which parts were edited by hand. Check it side by side first. Marking it as up to date counts every current text as not edited by hand, so translating it again then replaces them all.' ), $notes[ 'post:' . $linked ] );
		$this->assertSame( array( 'skipped', 'There is no German version to translate again. Translate it first.' ), $notes[ 'post:' . $missing ] );
		$this->assertSame( array( 'skipped', 'Every part of this translation was edited by hand, so nothing was translated again.' ), $notes[ 'post:' . $tiny ] );
		$this->assertSame( 'skipped', $notes[ 'term:' . $term ][0] );
		$this->assertStringStartsWith( 'Terms are not updated by runs.', $notes[ 'term:' . $term ][1] );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
	}

	public function test_a_filter_takes_only_the_posts_that_have_a_version(): void {
		[ $post ] = $this->translated_post();
		$missing  = self::factory()->post->create(
			array(
				'post_title'  => 'Pruning roses',
				'post_status' => 'publish',
			)
		);
		self::factory()->category->create( array( 'name' => 'Roses' ) );

		$estimate = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'any',
					),
				),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
				'again'     => true,
			)
		)['estimate'];

		$this->assertSame( 1, (int) $estimate['items']['total'], (string) wp_json_encode( $estimate ) );
		$this->assertSame( 1, (int) $estimate['items']['update'] );
		$this->assertSame( 0, (int) $estimate['terms'], 'Terms are not taken.' );
		$this->assertSame( 1, (int) $estimate['existing'] );
		$this->assertNotContains( $missing, array_map( static fn ( array $entry ): int => (int) $entry['object']['id'], $estimate['left_out'] ), 'A post without a version is not part of the run at all.' );

		// The same filter without again creates the missing post and finds the version that exists.
		$normal = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'any',
					),
				),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( 'run', $normal['operation'] );
		$this->assertGreaterThanOrEqual( 1, (int) $normal['existing'], 'So the dialog can offer translating again.' );
		$this->assertGreaterThan( 0, (int) $normal['items']['create'] );
		$this->assertContains( $post, array_map( static fn ( array $entry ): int => (int) $entry['object']['id'], $normal['left_out'] ), 'Up to date, so a normal run leaves it out.' );
	}

	public function test_the_update_rules_apply_as_for_every_update(): void {
		[ $post, $target ] = $this->translated_post();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'flag_only' ) );

		$started = $this->start_confirmed( self::again( array( $post ) ) );
		$this->assertSame( 0, $started['reserved'] );

		$item = $this->job( (string) $started['job']['id'] )['items'][0];
		$this->assertSame( 'left_outdated', $item['status'] );
		$this->assertSame( 'German only marks pages as outdated, so runs write nothing into them. Change "When a translation is updated" on the language\'s page to translate them again.', $item['note'] );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertStringContainsString( 'DE Water the beds', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_a_normal_estimate_never_confirms_a_run_that_translates_again_and_the_reverse(): void {
		[ $post ] = $this->translated_post();
		$normal   = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);

		$refused = $this->api( 'POST', '/jobs', array(), self::again( array( $post ) ) + array( 'confirm_estimate' => $normal['estimate']['id'] ) );
		$error   = $this->assert_error( $refused, 409, 'sitechorus_estimate_mismatch' );
		$this->assertContains( 'operation', $error['data']['details']['mismatched'] );

		$again   = $this->estimate( self::again( array( $post ) ) );
		$refused = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection'        => array( 'ids' => array( $post ) ),
				'editions'         => array( 'de' ),
				'source'           => 'wordpress-ai',
				'confirm_estimate' => $again['estimate']['id'],
			)
		);
		$this->assert_error( $refused, 409, 'sitechorus_estimate_mismatch' );

		$included = $this->api( 'POST', '/jobs', array(), self::again( array( $post ), true ) + array( 'confirm_estimate' => $again['estimate']['id'] ) );
		$this->assert_error( $included, 409, 'sitechorus_estimate_mismatch' );
	}

	public function test_requests_that_cannot_translate_again_are_refused_before_anything_is_planned(): void {
		[ $post ] = $this->translated_post();

		$manual = $this->api( 'POST', '/jobs', array(), array( 'source' => 'manual' ) + self::again( array( $post ) ) );
		$error  = $this->assert_error( $manual, 409, 'sitechorus_again_unsupported' );
		$this->assertSame( 'By hand copies pages, so it cannot translate them again. Choose a source that translates.', $error['message'] );
		$this->assertContains( 'wordpress-ai', $error['data']['details']['sources'] );
		$this->assertNotContains( 'manual', $error['data']['details']['sources'] );

		$this->assert_error( $this->api( 'POST', '/jobs/estimate', array(), array( 'source' => 'manual' ) + self::again( array( $post ) ) ), 409, 'sitechorus_again_unsupported' );

		$this->assert_error(
			$this->api(
				'POST',
				'/jobs',
				array(),
				array(
					'selection'      => array( 'ids' => array( $post ) ),
					'editions'       => array( 'de' ),
					'source'         => 'wordpress-ai',
					'include_edited' => true,
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);

		foreach ( array(
			array( 'media' => array( 'ids' => array( 12 ) ) ),
			array( 'strings' => array( 'ids' => array( 3 ) ) ),
			array(
				'objects' => array(
					array(
						'kind' => 'media',
						'id'   => 12,
					),
				),
			),
		) as $selection ) {
			$refused = $this->api(
				'POST',
				'/jobs',
				array(),
				array(
					'selection' => $selection,
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
					'again'     => true,
				)
			);
			$this->assertSame( 'Translate again works on pages and posts.', $this->assert_error( $refused, 400, 'sitechorus_invalid_parameter' )['message'], (string) wp_json_encode( $selection ) );
		}

		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_a_failed_item_is_retried_as_translating_again_reusing_only_its_runs_texts_and_keeps_its_row_until_then(): void {
		[ $post, $target ] = $this->translated_post();

		// The original's linked paragraph loses its markers in the answer, so that item fails with the other texts received.
		$this->ai->prefix = 'NEU ';
		$this->ai->queue  = array( 'drop_placeholders' );
		$failed_run       = $this->work( (string) $this->start_confirmed( self::again( array( $post ) ) )['job']['id'] );

		$this->assertSame( 'failed', $failed_run['items'][0]['status'], (string) wp_json_encode( $failed_run['items'] ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'], 'Its page was in order before the run, and is still.' );

		// The row stays, although the page is in order: only translating it again settles it.
		$this->assertCount( 1, $this->run_rows() );

		// A later run that only skipped the pair settles nothing.
		$skipping = $this->start_confirmed(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->work( (string) $skipping['job']['id'] );
		$this->assertCount( 1, $this->run_rows() );

		// The retry translates again, whatever it is sent with, and reuses the texts its run received.
		$this->ai->calls = array();
		$retry           = array(
			'selection'      => array( 'job_items_failed_of' => (string) $failed_run['id'] ),
			'again'          => false,
			'include_edited' => true,
		);
		$estimate        = $this->estimate( $retry );

		$this->assertSame( 'again', $estimate['estimate']['operation'] );
		$this->assertFalse( $estimate['estimate']['include_edited'], 'The retry keeps the retried run\'s treatment of hand edits.' );
		$this->assertSame( 1, (int) $estimate['estimate']['segments'], 'Only the part that failed is sent again; the texts the run received are reused.' );

		$response = $this->api( 'POST', '/jobs', array(), $retry + array( 'confirm_estimate' => $estimate['estimate']['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$done = $this->work( (string) $this->data( $response )['job']['id'] );

		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( 'again', $done['operation'] );
		$this->assertCount( 1, $this->ai->keys_sent() );
		$this->assertStringContainsString( 'NEU Water the beds in the morning.', (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( array(), $this->run_rows(), 'A later run that translated it again settled it.' );
	}

	public function test_a_refused_text_is_never_kept_for_the_retry_when_another_part_is_left_out(): void {
		[ $post, $target ] = $this->translated_post();

		// The original gets a search block, whose settings are texts written as they come. The run adds the block with all its texts, or not at all.
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => get_post_field( 'post_content', $post ) . "\n\n<!-- wp:search {\"label\":\"Search the garden\",\"placeholder\":\"Find herbs\",\"buttonText\":\"Search\"} /-->",
			)
		);

		// The source answers the label with a script address, which is refused, so the block's other texts are left out.
		$this->ai->answer_part = static fn ( string $text ): string => 'Search the garden' === $text ? 'javascript:alert(1)' : 'NEU ' . $text;
		$failed                = $this->work( (string) $this->start_confirmed( self::again( array( $post ) ) )['job']['id'] );

		$this->assertSame( 'failed', $failed['items'][0]['status'], (string) wp_json_encode( $failed['items'] ) );
		$this->assertSame( 'sitechorus_parts_not_applied', $failed['items'][0]['error']['code'], (string) wp_json_encode( $failed['items'][0] ) );
		$this->assertStringNotContainsString( 'wp:search', (string) get_post_field( 'post_content', $target ), 'The block is not added without its label.' );
		$this->assertStringContainsString( 'NEU Water the beds in the morning.', (string) get_post_field( 'post_content', $target ) );

		// The retry reuses the texts that are usable and asks the source again for the refused one.
		$this->ai->answer_part = static fn ( string $text ): string => 'NEU ' . $text;
		$this->ai->calls       = array();
		$retry                 = array( 'selection' => array( 'job_items_failed_of' => (string) $failed['id'] ) );
		$estimate              = $this->estimate( $retry );
		$this->assertSame( 1, (int) $estimate['estimate']['segments'], 'Only the refused part is priced; it is not taken from the texts the run kept.' );

		$response = $this->api( 'POST', '/jobs', array(), $retry + array( 'confirm_estimate' => $estimate['estimate']['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$done = $this->work( (string) $this->data( $response )['job']['id'] );

		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertCount( 1, $this->ai->keys_sent(), 'Only the refused part is sent again.' );
		$this->assertStringContainsString( '"label":"NEU Search the garden"', (string) get_post_field( 'post_content', $target ) );
		$this->assertStringContainsString( '"placeholder":"NEU Find herbs"', (string) get_post_field( 'post_content', $target ), 'The kept text of the part left out is applied.' );
	}

	public function test_texts_another_run_received_are_never_reused_at_the_estimate_or_in_the_run(): void {
		[ $post ] = $this->translated_post();

		// A normal update fails after receiving texts for the parts that kept their markers.
		$this->edit(
			$post,
			array(
				'mulch guide'    => 'straw guide',
				'in the morning' => 'early in the morning',
			)
		);
		$this->ai->queue = array( 'drop_placeholders' );
		$update          = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'failed', $update['items'][0]['status'], (string) wp_json_encode( $update['items'] ) );

		// A normal run would reuse them.
		$normal = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( 1, (int) $normal['segments'], 'Only the part that failed.' );

		// Translating again sends every part, because those texts may follow older notes.
		$this->ai->calls = array();
		$started         = $this->start_confirmed( self::again( array( $post ) ) );
		$this->assertSame( 4, (int) $started['estimate']['segments'], 'The title and the three paragraphs.' );

		$this->work( (string) $started['job']['id'] );
		$this->assertCount( 4, $this->ai->keys_sent(), 'The run sends what the estimate priced.' );
	}

	public function test_a_failed_item_of_a_run_that_translated_again_goes_with_dismiss(): void {
		[ $post ] = $this->translated_post();

		$this->ai->queue = array( 'drop_placeholders' );
		$run             = $this->work( (string) $this->start_confirmed( self::again( array( $post ) ) )['job']['id'] );
		$this->assertCount( 1, $this->run_rows() );

		$this->assertTrue( $this->data( $this->api( 'POST', '/jobs/' . $run['id'] . '/dismiss' ) )['changed'] );
		$this->assertSame( array(), $this->run_rows() );
	}

	public function test_a_pair_a_run_skips_while_translating_again_keeps_an_earlier_failure_open(): void {
		// A post linked by hand to its German version, which SiteChorus has not checked yet: a normal run fails the pair.
		$linked = self::factory()->post->create(
			array(
				'post_title'  => 'Sowing beans',
				'post_status' => 'publish',
			)
		);
		$german = self::factory()->post->create(
			array(
				'post_title'  => 'Bohnen säen',
				'post_status' => 'publish',
			)
		);
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $linked ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);
		$unchecked = $this->work(
			(string) $this->start_confirmed(
				array(
					'selection' => array( 'ids' => array( $linked ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['job']['id']
		);
		$this->assertSame( 'sitechorus_baseline_unknown', $unchecked['items'][0]['error']['code'] ?? null );

		// A post whose German version could not be made: it has none.
		$missing         = self::factory()->post->create(
			array(
				'post_title'   => 'Pruning roses',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Cut above an outward bud.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$this->ai->queue = array( 'http_error' );
		$creation        = $this->work( $this->start_ai( array( $missing ) ) );
		$this->assertSame( 'failed', $creation['items'][0]['status'] );
		$this->ai->queue = array();
		$this->assertCount( 2, $this->run_rows(), 'Each run with a failed item has its row.' );

		// Translating both again skips them both, because neither pair is in order.
		$again = $this->work( (string) $this->start_confirmed( self::again( array( $linked, $missing ) ) )['job']['id'] );
		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $again['items'], 'status' ), (string) wp_json_encode( $again['items'] ) );

		// Those skips settle nothing: both rows stay, and the failed creation can still be retried from its run.
		$this->assertCount( 2, $this->run_rows(), 'A pair skipped while translating again is still not in order.' );
		$retry = $this->estimate( array( 'selection' => array( 'job_items_failed_of' => (string) $creation['id'] ) ) );
		$this->assertSame( 1, (int) $retry['estimate']['items']['total'], 'The retry still offers the failed creation.' );
	}
}
