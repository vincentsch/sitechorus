<?php
/**
 * Where a translation stands.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\Status;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\SegmentFixtures;
use SiteChorus\Tests\Support\SyncFixtures;

final class StatusTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * The classic fixture, optionally edited.
	 *
	 * @param array<string,string> $replacements Search and replace pairs.
	 * @param string               $title        Title.
	 * @return SegmentedPost
	 */
	private function classic( array $replacements = array(), string $title = 'Our allotment' ): SegmentedPost {
		return SyncFixtures::fixture( 'classic-page.html', $title, strtr( SegmentFixtures::read( 'classic-page.html' ), $replacements ) );
	}

	public function test_the_display_status_comes_first_and_outstanding_work_is_separate(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );

		$this->assertSame( SyncState::STATUS_UP_TO_DATE, SyncFixtures::state( $source, $target, $baseline )->status );
		$this->assertFalse( SyncFixtures::state( $source, $target, $baseline )->needs_update );

		$changed = $this->classic( array( 'Everyone is welcome on Saturdays.' => 'Everyone is welcome on Saturdays and Sundays.' ) );
		$state   = SyncFixtures::state( $changed, $target, $baseline );
		$this->assertSame( SyncState::STATUS_OUTDATED, $state->status );
		$this->assertTrue( $state->needs_update );
		$this->assertSame( 19, $state->words, 'The words of the changed part need translating.' );

		$draft = SyncFixtures::state( $changed, $target, $baseline, false );
		$this->assertSame( SyncState::STATUS_DRAFT, $draft->status, 'A draft stays a draft.' );
		$this->assertTrue( $draft->needs_update, 'but still has outstanding work.' );

		$unknown = SyncFixtures::state( $changed, $target, null );
		$this->assertSame( SyncState::STATUS_UNKNOWN_BASELINE, $unknown->status );
		$this->assertFalse( $unknown->needs_update );
		$this->assertSame( PartState::UNKNOWN, $unknown->parts[0]->state );
		$this->assertSame( 'title', $unknown->parts[0]->target, 'Parts are matched by key without a baseline.' );
		$this->assertSame( SyncState::STATUS_DRAFT, SyncFixtures::state( $changed, $target, null, false )->status );
		$this->assertSame( SyncState::STATUS_MISSING, ( new Status() )->compare( $changed, null, null, array(), false, 'now' )->status );
	}

	public function test_the_change_set_lists_changed_added_moved_and_removed_parts(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$changed  = $this->classic(
			array(
				'Everyone is welcome on Saturdays.' => 'Everyone is welcome on Saturdays and Sundays.',
				"\t<li>Tomatoes and peppers</li>\n\t<li>Beans, peas &amp; lentils</li>" => "\t<li>Beans, peas &amp; lentils</li>\n\t<li>Tomatoes and peppers</li>",
				"<blockquote>Gardening is a slow way to be happy.</blockquote>\n" => '',
				"\t<li>Herbs <em>(mostly basil)</em></li>\n" => "\t<li>Herbs <em>(mostly basil)</em></li>\n\t<li>Pumpkins in autumn</li>\n",
			),
			'About the allotment'
		);

		$set = SyncFixtures::state( $changed, $target, $baseline )->change_set();

		$this->assertSame( array( 'title', 'html/text/0' ), array_column( $set['changed'], 'key' ) );
		$this->assertSame( 'Our allotment', $set['changed'][0]['before'] );
		$this->assertSame( 'About the allotment', $set['changed'][0]['after'] );
		$this->assertSame( array( 'Pumpkins in autumn' ), array_column( $set['added'], 'text' ) );
		$this->assertCount( 1, $set['moved'] );
		$this->assertSame( array( 'Gardening is a slow way to be happy.' ), array_column( $set['removed'], 'before' ) );
		$this->assertSame( 'html/blockquote', $set['removed'][0]['target'], 'The translation still has the removed part.' );
	}

	public function test_a_text_written_anew_counts_once(): void {
		$page   = static fn ( string ...$texts ): SegmentedPost => SyncFixtures::post( 'Beans', implode( "\n\n", $texts ), ContentFormat::Html );
		$before = $page( '<h2>Beans</h2>', '<p>Water the soil in the morning.</p>', '<p>Store them in a paper bag.</p>', '<h2>Peas</h2>', '<p>Pick them early.</p>', '<p>Eat them raw.</p>' );
		$german = SyncFixtures::german( $before );
		$known  = SyncFixtures::baseline( $before, $german );
		$state  = static fn ( SegmentedPost $now, ?SegmentedPost $target = null ): SyncState => SyncFixtures::state( $now, $target ?? $german, $known );
		$pairs  = static fn ( SyncState $state ): array => array_map( static fn ( PartState $part ): string => (string) $part->before, $state->rewritten() );

		// Two paragraphs beside each other, each with the one it replaces.
		$now = $state( $page( '<h2>Beans</h2>', '<p>Visit us on Sundays!</p>', '<p>Our shop has moved.</p>', '<h2>Peas</h2>', '<p>Pick them early.</p>', '<p>Eat them raw.</p>' ) );
		$this->assertCount( 2, $now->removed );
		$this->assertSame( array( 'Water the soil in the morning.', 'Store them in a paper bag.' ), array_values( $pairs( $now ) ) );
		$this->assertSame( array( 'Visit us on Sundays!', 'Our shop has moved.' ), array_map( static fn ( string $key ): string => (string) $now->part( $key )?->after, array_keys( $pairs( $now ) ) ) );
		$this->assertSame( 2, $now->changed_parts() );

		// One that went and a new one in another section are two changes.
		$now = $state( $page( '<h2>Beans</h2>', '<p>Water the soil in the morning.</p>', '<h2>Peas</h2>', '<p>Pick them early.</p>', '<p>Eat them raw.</p>', '<p>Our shop has moved.</p>' ) );
		$this->assertSame( array(), $now->rewritten() );
		$this->assertSame( 2, $now->changed_parts() );

		// So are a paragraph that went and a heading in its place.
		$now = $state( $page( '<h2>Beans</h2>', '<p>Water the soil in the morning.</p>', '<h2>Our shop has moved</h2>', '<h2>Peas</h2>', '<p>Pick them early.</p>', '<p>Eat them raw.</p>' ) );
		$this->assertSame( array(), $now->rewritten() );

		// One that a person edited waits for a decision and is no pair.
		$edited = $page( '<h2>DE Beans</h2>', '<p>DE Water the soil in the morning.</p>', '<p>DE Store them in a paper bag, please.</p>', '<h2>DE Peas</h2>', '<p>DE Pick them early.</p>', '<p>DE Eat them raw.</p>' );
		$now    = $state( $page( '<h2>Beans</h2>', '<p>Water the soil in the morning.</p>', '<p>Our shop has moved.</p>', '<h2>Peas</h2>', '<p>Pick them early.</p>', '<p>Eat them raw.</p>' ), $edited );
		$this->assertSame( array(), $now->rewritten() );
		$this->assertSame( array( 1, 1 ), array( $now->open_decisions(), $now->changed_parts() ) );
	}

	public function test_parts_never_delivered_are_outstanding_until_they_arrive(): void {
		$source   = $this->classic();
		$texts    = array(
			'title'   => 'DE Our allotment',
			'html/h2' => 'DE About our allotment',
		);
		$target   = SyncFixtures::rebuilt( $source, $texts );
		$baseline = SyncFixtures::baseline( $source, $target, $texts );
		$state    = SyncFixtures::state( $source, $target, $baseline );

		$this->assertSame( SyncState::STATUS_OUTDATED, $state->status );
		$added = $state->change_set()['added'];
		$this->assertCount( count( $source->segments() ) - 2, $added );
		$this->assertTrue( $added[0]['never_delivered'] );
		$this->assertNotNull( $added[0]['target'], 'The copied text still holds the part.' );
	}

	public function test_hand_edits_lock_parts_and_become_decisions_when_their_source_changes(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = SyncFixtures::rebuilt( $target, array( 'html/text/0' => 'Wir bauen Gemüse an, mitten in der Stadt.' ) );

		$state = SyncFixtures::state( $source, $edited, $baseline );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status, 'A hand edit alone is not outdated.' );
		$this->assertSame( PartState::LOCK_EDITED, $state->part( 'html/text/0' )?->lock );
		$this->assertSame( '2026-11-07T10:00:00Z', $state->part( 'html/text/0' )?->locked_at );

		$changed = $this->classic( array( 'Everyone is welcome on Saturdays.' => 'Everyone is welcome on Sundays.' ) );
		$state   = SyncFixtures::state( $changed, $edited, $baseline, true, $state->locks );
		$this->assertSame( array(), $state->change_set()['changed'], 'The locked part is not a plain change.' );
		$conflicts = $state->conflict_list();
		$this->assertCount( 1, $conflicts );
		$this->assertSame( 'html/text/0', $conflicts[0]['key'] );
		$this->assertSame( PartState::DECISION_CHANGED, $conflicts[0]['reason'] );
		$this->assertSame( 'Wir bauen Gemüse an, mitten in der Stadt.', $conflicts[0]['translation'] );
		$this->assertSame( SyncState::STATUS_OUTDATED, $state->status );
		$this->assertSame( 0, $state->words, 'Locked parts are never translated, so they cost nothing.' );
	}

	public function test_a_deleted_part_is_removed_by_hand_and_a_decision_once_its_source_changes(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$deleted  = SyncFixtures::fixture( 'classic-page.html', 'DE Our allotment', str_replace( "<blockquote>DE Gardening is a slow way to be happy.</blockquote>\n", '', $target->content()->content ) );

		$state = SyncFixtures::state( $source, $deleted, $baseline );
		$this->assertSame( PartState::LOCK_REMOVED, $state->part( 'html/blockquote' )?->lock );
		$this->assertFalse( $state->needs_update, 'A part removed by hand is not put back.' );

		$changed = $this->classic( array( 'Gardening is a slow way to be happy.' => 'Gardening is a slow way to be truly happy.' ) );
		$this->assertSame( PartState::DECISION_REMOVED_BY_HAND, SyncFixtures::state( $changed, $deleted, $baseline )->part( 'html/blockquote' )?->decision );
	}

	public function test_a_source_part_removed_while_its_translation_is_locked_is_a_decision_with_its_before_text(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = SyncFixtures::rebuilt( $target, array( 'html/blockquote' => 'Gärtnern macht langsam glücklich.' ) );
		$removed  = $this->classic( array( "<blockquote>Gardening is a slow way to be happy.</blockquote>\n" => '' ) );

		$state     = SyncFixtures::state( $removed, $edited, $baseline );
		$conflicts = $state->conflict_list();

		$this->assertSame( array( 'removed/html/blockquote' ), array_column( $conflicts, 'key' ) );
		$this->assertSame( PartState::DECISION_REMOVED_IN_ORIGINAL, $conflicts[0]['reason'] );
		$this->assertSame( 'Gardening is a slow way to be happy.', $conflicts[0]['before'] );
		$this->assertNull( $conflicts[0]['after'] );
		$this->assertSame( array(), $state->change_set()['removed'] );
		$this->assertNotNull( $state->conflict( 'removed/html/blockquote' ) );
	}

	public function test_the_state_after_a_decision_leaves_out_only_that_decision(): void {
		$source  = $this->classic();
		$target  = SyncFixtures::german( $source );
		$part    = static fn ( string $key, string $state, ?string $decision, bool $moved = false ): PartState => new PartState( $key, 'content', 'paragraph', $state, null, $key, null === $decision ? null : PartState::LOCK_EDITED, null === $decision ? '' : '2026-11-07T10:00:00Z', 'Before', PartState::REMOVED === $state ? null : 'After', $decision, $moved );
		$state   = static fn ( array $parts, array $removed = array(), string $status = SyncState::STATUS_OUTDATED ): SyncState => new SyncState( $status, true, $parts, $removed, array(), 0, $source, $target, null, 'sha256:source', 'sha256:target' );
		$decided = $part( 'html/p', PartState::CHANGED, PartState::DECISION_CHANGED );

		// Another decision stays open.
		$two = $state( array( $decided, $part( 'html/li', PartState::CHANGED, PartState::DECISION_CHANGED ) ) )->after_decision( 'html/p' );
		$this->assertSame( SyncState::STATUS_OUTDATED, $two['status'] );
		$this->assertTrue( $two['needs_update'] );
		$this->assertSame( array( 'html/li' ), array_column( $two['conflicts'], 'key' ) );
		$this->assertSame( 1, $two['decisions'] );
		$this->assertFalse( $two['changes'] );

		// The last work left: up to date, and a draft stays a draft.
		$last = $state( array( $decided, $part( 'html/h2', PartState::UNCHANGED, null ) ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $last->after_decision( 'html/p' )['status'] );
		$this->assertFalse( $last->after_decision( 'html/p' )['needs_update'] );
		$this->assertSame( SyncState::STATUS_DRAFT, $state( array( $decided ), array(), SyncState::STATUS_DRAFT )->after_decision( 'html/p' )['status'] );

		// A removed part without a decision that had the decided part's key is still work.
		$shared = $state( array( $decided ), array( $part( 'html/p', PartState::REMOVED, null ) ) )->after_decision( 'html/p' );
		$this->assertSame( SyncState::STATUS_OUTDATED, $shared['status'] );
		$this->assertTrue( $shared['changes'] );
		$this->assertSame( array(), $shared['conflicts'] );

		// Another part that only moved in the original is still work.
		$moved = $state( array( $decided, $part( 'html/li', PartState::MOVED, null, true ) ) )->after_decision( 'html/p' );
		$this->assertSame( SyncState::STATUS_OUTDATED, $moved['status'] );
		$this->assertTrue( $moved['changes'] );
		$this->assertSame( 0, $moved['decisions'] );

		// A part the original no longer has leaves the tracking.
		$gone = $state( array(), array( $part( 'html/blockquote', PartState::REMOVED, PartState::DECISION_REMOVED_IN_ORIGINAL ) ) );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $gone->after_decision( 'removed/html/blockquote' )['status'] );

		// An unknown key settles nothing, and the state as it is reads the same.
		$this->assertSame( $two, $state( array( $decided, $part( 'html/li', PartState::CHANGED, PartState::DECISION_CHANGED ) ) )->after_decision( 'html/p' ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $last->after_decision( 'html/nope' )['status'] );
		$this->assertSame( 1, $last->after_decision( 'html/nope' )['decisions'] );
		$this->assertSame( $last->conflict_list(), $last->standing()['conflicts'] );
	}

	public function test_in_an_adapted_version_a_part_its_person_wrote_is_a_changed_part_and_waits_for_no_decision(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = SyncFixtures::rebuilt(
			$target,
			array(
				'html/blockquote' => 'Gärtnern macht langsam glücklich.',
				'html/h3'         => 'Was bei uns wächst',
			)
		);
		$changed  = $this->classic(
			array(
				"<blockquote>Gardening is a slow way to be happy.</blockquote>\n" => '',
				'What we grow' => 'What we grow this year',
			),
			'Our new allotment'
		);
		$state    = static fn ( bool $adapted ): SyncState => ( new Status() )->compare( $changed, $edited, $baseline, array(), true, '2026-11-07T10:00:00Z', $adapted );
		$keys     = array( 'html/h3', 'removed/html/blockquote' );

		// As a translation: the title changed, and two parts wait, because an update would replace them.
		$translation = $state( false );
		$this->assertSame( 2, $translation->open_decisions() );
		$this->assertSame( 1, $translation->changed_parts() );

		// As an adapted version: three parts changed. The parts keep their decision, so each can still be settled alone.
		$adapted = $state( true );
		$this->assertSame( SyncState::STATUS_OUTDATED, $adapted->status );
		$this->assertTrue( $adapted->needs_update );
		$this->assertSame( 0, $adapted->open_decisions() );
		$this->assertSame( 3, $adapted->changed_parts() );
		$this->assertSame( $keys, array_column( $adapted->conflict_list(), 'key' ) );
		$this->assertSame( PartState::LOCK_EDITED, $adapted->part( 'html/h3' )?->lock );
		$this->assertSame( $translation->change_set(), $adapted->change_set() );

		// Settling one leaves the others changed.
		$after = $adapted->after_decision( 'html/h3' );
		$this->assertSame( SyncState::STATUS_OUTDATED, $after['status'] );
		$this->assertSame( 2, $after['changed_parts'] );
		$this->assertSame( 0, $after['decisions'] );
		$this->assertTrue( $after['changes'] );
		$this->assertSame( array( 'removed/html/blockquote' ), array_column( $after['conflicts'], 'key' ) );

		$last = ( new Status() )->compare( $this->classic( array( 'What we grow' => 'What we grow this year' ) ), $edited, $baseline, array(), true, '2026-11-07T10:00:00Z', true );
		$this->assertSame( 1, $last->changed_parts() );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $last->after_decision( 'html/h3' )['status'] );
	}

	public function test_a_part_a_person_moved_in_the_translation_is_still_followed(): void {
		$source   = $this->classic();
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$content  = $target->content()->content;
		$quote    = "<blockquote>DE Gardening is a slow way to be happy.</blockquote>\n";
		$moved    = SyncFixtures::fixture( 'classic-page.html', 'DE Our allotment', str_replace( "<h3>DE What we grow</h3>\n", "<h3>DE What we grow</h3>\n" . $quote, str_replace( $quote, '', $content ) ) );

		$state = SyncFixtures::state( $source, $moved, $baseline );

		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status, 'Reordering the translation is the person\'s choice.' );
		$this->assertNull( $state->part( 'html/blockquote' )?->lock );
		$this->assertSame( 'html/blockquote', $state->part( 'html/blockquote' )?->target );
	}
}
