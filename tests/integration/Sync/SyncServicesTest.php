<?php
/**
 * Baselines advancing part by part, decisions, marking as up to date and permissions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Baseline;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncHooks;
use SiteChorus\Sync\SyncState;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\SyncTestCase;

final class SyncServicesTest extends SyncTestCase {

	/**
	 * A published post with a title and four paragraphs: five parts.
	 *
	 * @return int
	 */
	private function five_parts(): int {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Planting garlic',
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<p>Plant the cloves in October.</p>\n<p>Put them five centimetres deep.</p>\n<p>Water them once.</p>\n<p>Harvest in July.</p>",
			)
		);
	}

	/**
	 * Parts to send for keys of a source, with "DE " in front.
	 *
	 * @param int          $source Source.
	 * @param list<string> $keys   Keys.
	 * @return list<array{key:string,hash:string,text:string}>
	 */
	private function parts( int $source, array $keys ): array {
		$segmented = $this->segmented( $source );
		$parts     = array();

		foreach ( $keys as $key ) {
			$segment = $segmented->segment( $key );
			$this->assertNotNull( $segment, $key );
			$parts[] = array(
				'key'  => $key,
				'hash' => $segment->hash,
				'text' => 'DE ' . $segment->text,
			);
		}

		return $parts;
	}

	public function test_a_translation_created_from_two_of_five_parts_waits_for_the_other_three(): void {
		$source = $this->five_parts();
		$sync   = new Sync();

		$first  = $sync->apply_parts( Actor::system(), $source, 'de', $this->parts( $source, array( 'title', 'html/p/0' ) ) );
		$target = $first['post_id'];

		$this->assertTrue( $first['created'] );
		$this->assertSame( array( 'title', 'html/p/0' ), $first['applied'] );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( 'agent', GroupMeta::read( \SiteChorus\Content\ObjectRef::post( $target ) )['origin'] );
		$this->assertSame( $source, GroupMeta::read( \SiteChorus\Content\ObjectRef::post( $target ) )['source_id'] );

		$state = $this->state( $target );
		$added = $state->change_set()['added'];
		$this->assertSame( SyncState::STATUS_DRAFT, $state->status );
		$this->assertTrue( $state->needs_update );
		$this->assertSame( array( 'html/p/1', 'html/p/2', 'html/p/3' ), array_column( $added, 'key' ) );
		$this->assertTrue( $added[0]['never_delivered'] );
		$this->assertSame( 'DE Planting garlic', get_the_title( $target ) );

		$rest = $sync->apply_parts( Actor::system(), $source, 'de', $this->parts( $source, array( 'html/p/1', 'html/p/2', 'html/p/3' ) ), array( 'status' => 'publish' ) );

		$this->assertFalse( $rest['created'] );
		$this->assertSame( $target, $rest['post_id'] );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
		$this->assertStringContainsString( '<p>DE Harvest in July.</p>', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_an_update_of_one_changed_part_leaves_the_other_outstanding(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source );
		$this->translate_all( $source );

		$this->edit(
			$source,
			array(
				'in October.'      => 'in late October.',
				'Water them once.' => 'Water them once, then wait.',
			)
		);

		$state = $this->state( $target );
		$this->assertSame( array( 'html/p/0', 'html/p/2' ), $this->keys( $state, 'changed' ) );

		$result = ( new Sync() )->apply_parts( Actor::system(), $source, 'de', $this->parts( $source, array( 'html/p/0' ) ) );

		$this->assertSame( array( 'html/p/0' ), $result['applied'] );
		$state = $this->state( $target );
		$this->assertSame( SyncState::STATUS_OUTDATED, $state->status );
		$this->assertSame( array( 'html/p/2' ), $this->keys( $state, 'changed' ), 'The part not sent keeps its old accepted version.' );
		$this->assertSame( 'Water them once.', $state->change_set()['changed'][0]['before'] );
	}

	public function test_parts_sent_for_a_locked_part_or_with_a_stale_target_hash_are_not_applied(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source );
		$this->translate_all( $source );
		$this->edit_parts( $target, array( 'html/p/1' => 'Fünf Zentimeter tief.' ) );

		$parts                   = $this->parts( $source, array( 'html/p/1', 'html/p/2' ) );
		$parts[1]['target_hash'] = SegmentHash::of( 'something else' );

		$result = ( new Sync() )->apply_parts( Actor::system(), $source, 'de', $parts );

		$this->assertSame( array(), $result['applied'] );
		$this->assertSame( 'sitechorus_segment_locked', $result['skipped'][0]['code'] );
		$this->assertSame( 'Fünf Zentimeter tief.', $result['skipped'][0]['text'] );
		$this->assertSame( 'sitechorus_target_changed', $result['rejected'][0]['code'] );

		$by_hand = ( new Sync() )->apply_parts( Actor::system(), $source, 'de', array( $parts[0] ), array( 'edited_by_hand' => true ) );
		$this->assertSame( array( 'html/p/1' ), $by_hand['applied'] );
		$this->assertSame( PartState::LOCK_EDITED, $this->state( $target )->part( 'html/p/1' )?->lock, 'A person\'s own text stays locked.' );
	}

	public function test_settling_one_decision_leaves_the_other_open_and_each_resolution_works(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source );
		$this->translate_all( $source );
		$this->edit_parts(
			$target,
			array(
				'html/p/0' => 'Im Oktober pflanzen.',
				'html/p/1' => 'Fünf Zentimeter tief.',
				'html/p/2' => 'Einmal gießen.',
			)
		);
		$this->edit(
			$source,
			array(
				'in October.'               => 'in late October.',
				'five centimetres'          => 'six centimetres',
				"\n<p>Water them once.</p>" => '',
			)
		);

		$state = $this->state( $target );
		$this->assertSame( array( 'html/p/0', 'html/p/1', 'removed/html/p/2' ), array_column( $state->conflict_list(), 'key' ) );
		$this->assertSame( 3, $this->record( $target )?->conflicts );

		$conflicts = new Conflicts();
		$expected  = $state->after_decision( 'html/p/0' );
		$after     = $conflicts->resolve( Actor::system(), $target, 'html/p/0', Conflicts::KEEP );

		$this->assertSame( array( 'html/p/1', 'removed/html/p/2' ), array_column( $after->conflict_list(), 'key' ), 'The other decisions stay open.' );
		$this->assert_predicted( $expected, $after );
		$this->assertSame( PartState::LOCK_EDITED, $after->part( 'html/p/0' )?->lock, 'The kept part is still the person\'s.' );
		$this->assertStringContainsString( 'Im Oktober pflanzen.', (string) get_post_field( 'post_content', $target ) );

		try {
			$conflicts->resolve( Actor::system(), $target, 'html/p/1', Conflicts::TAKE );
			$this->fail( 'A take without a source was allowed.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_source_unavailable', $error->error_code );
		}

		try {
			$conflicts->resolve( Actor::system(), $target, 'removed/html/p/2', Conflicts::TEXT, 'Text' );
			$this->fail( 'A text for a part removed from the original was allowed.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_resolution_unavailable', $error->error_code );
		}

		$expected = $this->state( $target )->after_decision( 'html/p/1' );
		$after    = $conflicts->resolve( Actor::system(), $target, 'html/p/1', Conflicts::TEXT, 'Sechs Zentimeter tief.' );
		$this->assertSame( array( 'removed/html/p/2' ), array_column( $after->conflict_list(), 'key' ) );
		$this->assert_predicted( $expected, $after );
		$this->assertSame( PartState::LOCK_EDITED, $after->part( 'html/p/1' )?->lock );
		$this->assertStringContainsString( '<p>Sechs Zentimeter tief.</p>', (string) get_post_field( 'post_content', $target ) );

		$expected = $this->state( $target )->after_decision( 'removed/html/p/2' );
		$after    = $conflicts->resolve( Actor::system(), $target, 'removed/html/p/2', Conflicts::TAKE );
		$this->assertSame( array(), $after->conflict_list() );
		$this->assert_predicted( $expected, $after );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $expected['status'], 'The last decision with nothing else left: up to date.' );
		$this->assertStringNotContainsString( 'Einmal gießen.', (string) get_post_field( 'post_content', $target ), 'Taking the removal removes the unit.' );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $after->status );

		try {
			$conflicts->resolve( Actor::system(), $target, 'html/p/1', Conflicts::KEEP );
			$this->fail( 'A settled decision was found again.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_conflict_not_found', $error->error_code );
		}

		$activity = $this->activity_actions();
		$this->assertSame( 3, count( array_keys( $activity, 'decision_settled', true ) ) );
		$this->assertNoTextsInActivity( array( 'Sechs Zentimeter', 'Im Oktober', 'six centimetres' ) );
	}

	public function test_a_take_replaces_exactly_the_authorized_part_once_its_text_arrives(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source );
		$this->translate_all( $source );
		$this->edit_parts(
			$target,
			array(
				'html/p/0' => 'Im Oktober pflanzen.',
				'html/p/1' => 'Fünf Zentimeter tief.',
			)
		);
		$this->edit(
			$source,
			array(
				'in October.'      => 'in late October.',
				'five centimetres' => 'six centimetres',
				'Harvest in July.' => 'Harvest in early July.',
			)
		);

		$plan = ( new Conflicts() )->plan_take( Actor::system(), $target, 'html/p/0' );
		$this->assertSame( array( 'html/p/0' ), $plan->translate );

		// A take without its text changes nothing.
		$empty = ( new Sync() )->apply( Actor::system(), $plan, array() );
		$this->assertSame( array( 'html/p/0' ), $empty['missing'] );
		$this->assertSame( PartState::LOCK_EDITED, $this->state( $target )->part( 'html/p/0' )?->lock );
		$this->assertStringContainsString( 'Im Oktober pflanzen.', (string) get_post_field( 'post_content', $target ) );

		( new Sync() )->apply( Actor::system(), $plan, array( 'html/p/0' => 'Ende Oktober pflanzen.' ) );
		$state   = $this->state( $target );
		$content = (string) get_post_field( 'post_content', $target );

		$this->assertStringContainsString( '<p>Ende Oktober pflanzen.</p>', $content );
		$this->assertNull( $state->part( 'html/p/0' )?->lock, 'The new translation ends the lock.' );
		$this->assertStringContainsString( 'Fünf Zentimeter tief.', $content, 'The other locked part is untouched.' );
		$this->assertSame( array( 'html/p/1' ), array_column( $state->conflict_list(), 'key' ) );
		$this->assertSame( array( 'html/p/3' ), $this->keys( $state, 'changed' ), 'A take translates nothing else.' );

		// The same take again is stale.
		try {
			( new Sync() )->apply( Actor::system(), $plan, array( 'html/p/0' => 'Noch einmal.' ) );
			$this->fail( 'A stale take was applied.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_translation_changed', $error->error_code );
		}
	}

	public function test_mark_as_up_to_date_acknowledges_every_part_and_also_starts_tracking(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source );
		$this->translate_all( $source );
		$this->delete_unit( $target, 'html/p/3' );
		$this->edit( $source, array( 'in October.' => 'in late October.' ) );

		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $target )->status );

		$state = ( new Sync() )->mark_up_to_date( Actor::system(), $target );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status );
		$this->assertSame( PartState::LOCK_REMOVED, $state->part( 'html/p/3' )?->lock, 'A part without a counterpart counts as left out.' );
		$this->assertContains( 'marked_up_to_date', $this->activity_actions() );

		// A translation linked by hand starts without a baseline.
		$this->add_edition( 'fr', 'French' );
		$french = self::factory()->post->create(
			array(
				'post_title'   => 'Planter l\'ail',
				'post_status'  => 'publish',
				'post_content' => '<p>En octobre.</p>',
			)
		);
		( new \SiteChorus\Content\TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $source ),
				array(
					'id'      => $french,
					'edition' => 'fr',
				),
			)
		);

		$this->assertSame( SyncState::STATUS_UNKNOWN_BASELINE, $this->state( $french )->status );
		$this->assertNull( $this->record( $french ) );

		try {
			( new Sync() )->plan_update( Actor::system(), $french );
			$this->fail( 'A translation without a baseline was planned.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_baseline_unknown', $error->error_code );
		}

		$state = ( new Sync() )->mark_up_to_date( Actor::system(), $french );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status );
		$this->assertNotNull( $this->record( $french )?->baseline_id );

		$this->edit( $source, array( 'Harvest in July.' => 'Harvest in June.' ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $french )->status, 'From now on it is tracked.' );
	}

	public function test_permissions_follow_the_policy(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source, 'de', 'draft' );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		get_userdata( $editor )->add_cap( Capabilities::TRANSLATE );
		$nobody = self::factory()->user->create( array( 'role' => 'author' ) );

		$sync = new Sync();

		foreach ( array( 'state', 'mark_up_to_date' ) as $method ) {
			try {
				$sync->$method( Actor::user( $author, Actor::CHANNEL_API ), $target );
				$this->fail( 'An author read or changed someone else\'s draft translation.' );
			} catch ( ServiceError $error ) {
				$this->assertContains( $error->error_code, array( 'sitechorus_forbidden', 'sitechorus_forbidden_objects' ) );
			}
		}

		try {
			$sync->state( Actor::user( $nobody ), $target );
			$this->fail( 'A user without the translate capability read the sync state.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden', $error->error_code );
		}

		$this->assertSame( SyncState::STATUS_DRAFT, $sync->state( Actor::user( $editor ), $target )->status );

		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		get_userdata( $contributor )->add_cap( Capabilities::TRANSLATE );

		$draft = $sync->apply_parts( Actor::system(), $source, 'de', array() );
		$this->assertSame( $target, $draft['post_id'], 'Parts are applied to the existing translation.' );

		wp_update_post(
			array(
				'ID'          => $target,
				'post_author' => $contributor,
			)
		);

		try {
			$sync->apply_parts( Actor::user( $contributor ), $source, 'de', $this->parts( $source, array( 'title' ) ), array( 'status' => 'publish' ) );
			$this->fail( 'A contributor published a translation.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden', $error->error_code );
			$this->assertSame( 'draft', get_post_status( $target ) );
		}

		$saved = $sync->apply_parts( Actor::user( $contributor ), $source, 'de', $this->parts( $source, array( 'title' ) ) );
		$this->assertSame( array( 'title' ), $saved['applied'], 'Saving as a draft is allowed.' );
	}

	public function test_saving_a_post_counts_its_words_and_touches_no_records_without_translations(): void {
		global $wpdb;

		$post = $this->five_parts();
		$this->assertSame(
			array(
				'words'   => 18,
				'version' => WordCounts::VERSION,
			),
			get_post_meta( $post, WordCounts::META, true )
		);

		$queries = $wpdb->num_queries;
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Planting garlic in autumn',
			)
		);
		$this->assertSame( 20, get_post_meta( $post, WordCounts::META, true )['words'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_records" ) );
		$this->assertLessThan( 60, $wpdb->num_queries - $queries );
	}

	public function test_retention_keeps_the_current_the_previous_and_the_pending_baseline(): void {
		global $wpdb;

		$source = $this->five_parts();
		$target = $this->copy( $source );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->translate_all( $source );
		}

		$record = $this->record( $target );
		$table  = ( new BaselinesTable() )->name();
		$this->assertSame( 4, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE record_id = %d', $table, $record->id ) ) );

		( new BaselinesTable() )->replace_pending( new Baseline( '01JD0000000000000000000009', $record->id, Baseline::PENDING, '', array(), '', '', gmdate( 'Y-m-d H:i:s' ), 0, 'system', 'manual', '', array( 'plan' => array() ) ) );

		do_action( \SiteChorus\Runtime\ScheduledEvents::PRUNE_BASELINES );

		$states = $wpdb->get_col( $wpdb->prepare( 'SELECT state FROM %i WHERE record_id = %d ORDER BY id', $table, $record->id ) );
		$this->assertSame( array( Baseline::PREVIOUS, Baseline::CURRENT, Baseline::PENDING ), $states );
		$this->assertSame( $record->baseline_id, ( new BaselinesTable() )->for_records( array( $record->id ), Baseline::CURRENT )[ $record->id ]->id );
	}

	public function test_writes_of_the_sync_engine_do_not_recompute_on_the_save_hook(): void {
		$source = $this->five_parts();
		$target = $this->copy( $source );
		$before = $this->record( $target );

		SyncHooks::without_tracking(
			$target,
			static fn () => wp_update_post(
				array(
					'ID'         => $target,
					'post_title' => 'Knoblauch',
				)
			)
		);

		$this->assertSame( $before?->target_fingerprint, $this->record( $target )?->target_fingerprint );

		wp_update_post(
			array(
				'ID'         => $target,
				'post_title' => 'Knoblauch pflanzen',
			)
		);

		$this->assertNotSame( $before?->target_fingerprint, $this->record( $target )?->target_fingerprint, 'A person\'s save is recomputed.' );
	}

	/**
	 * The activity log has none of the texts.
	 *
	 * @param list<string> $texts Texts.
	 */
	private function assertNoTextsInActivity( array $texts ): void {
		global $wpdb;

		$rows = (string) wp_json_encode( $wpdb->get_results( "SELECT message, details FROM {$wpdb->prefix}sitechorus_activity", ARRAY_A ) );

		foreach ( $texts as $text ) {
			$this->assertStringNotContainsString( $text, $rows );
		}
	}

	/**
	 * Where a decision's dry run said the translation would stand is where
	 * settling it left the translation.
	 *
	 * @param array<string,mixed> $expected `SyncState::after_decision()` before settling.
	 * @param SyncState           $after    The state settling returned.
	 */
	private function assert_predicted( array $expected, SyncState $after ): void {
		$this->assertSame( $after->status, $expected['status'], 'status' );
		$this->assertSame( $after->needs_update, $expected['needs_update'], 'needs_update' );
		$this->assertSame( array_column( $after->conflict_list(), 'key' ), array_column( $expected['conflicts'], 'key' ), 'conflicts' );
	}
}
