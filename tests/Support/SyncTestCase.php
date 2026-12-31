<?php
/**
 * Base class for integration tests of the sync engine.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Security\Actor;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Record;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;

/**
 * Posts in each content format from the fixtures, copies, edits made the
 * way WordPress saves them (so the save hooks run), and the sync state.
 */
abstract class SyncTestCase extends EditionsTestCase {

	use FormatPosts;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		add_shortcode( 'garden_calendar', '__return_empty_string' );
		add_shortcode( 'lc_get_posts', '__return_empty_string' );
	}

	public function tear_down(): void {
		remove_shortcode( 'garden_calendar' );
		remove_shortcode( 'lc_get_posts' );

		parent::tear_down();
	}

	/**
	 * Translate every part of a translation through the segments workflow:
	 * "DE " in front of each source text.
	 *
	 * @param int    $source  Source.
	 * @param string $edition Edition.
	 * @return array<string,mixed>
	 */
	protected function translate_all( int $source, string $edition = 'de' ): array {
		$parts = array();

		foreach ( ( new PostSegmenter() )->segment( get_post( $source ), false )->segments() as $segment ) {
			$parts[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => 'DE ' . $segment->text,
			);
		}

		return ( new Sync() )->apply_parts( Actor::system(), $source, $edition, $parts );
	}

	/**
	 * The sync state of a translation.
	 *
	 * @param int $target Translation.
	 * @return SyncState
	 */
	protected function state( int $target ): SyncState {
		clean_post_cache( $target );

		return ( new Sync() )->state( Actor::system(), $target );
	}

	/**
	 * The record of a translation.
	 *
	 * @param int $target Translation.
	 * @return Record|null
	 */
	protected function record( int $target ): ?Record {
		return ( new RecordsTable() )->for_target( $target );
	}

	/**
	 * The full cycle on one format: copy and publish, translate, edit and
	 * delete parts by hand, change the original, plan and apply an update,
	 * then settle the decisions.
	 *
	 * Case keys: `fixture`, `title`, `new_title`; `hand` (key → the person's
	 * text) for one part whose original then changes and one whose original
	 * is removed; `deleted` (a unit a person deletes, and a text of it);
	 * `edits` (search → replace on the original); and the expected
	 * `changed`, `added`, `moved` (count), `removed` texts, `conflicts`
	 * (reason → before text) and `order` (two translated texts, first before second).
	 *
	 * @param array<string,mixed> $cycle Case.
	 */
	protected function run_cycle( array $cycle ): void {
		$source = $this->format_post( $cycle['fixture'], $cycle['title'] );
		$format = $this->segmented( $source )->format;
		$target = $this->copy( $source );

		// 1. A published copy is up to date and stays in its format.
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
		$this->assertSame( $format, $this->segmented( $target )->format );

		$this->translate_all( $source );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $target )->status );
		$this->assertStringContainsString( 'DE ', $this->segmented( $target )->content()->content );

		// 3. and 5. Parts edited by hand are locked, and nothing is outdated yet.
		$this->edit_parts( $target, $cycle['hand'] );
		$state = $this->state( $target );
		foreach ( array_keys( $cycle['hand'] ) as $key ) {
			$this->assertSame( PartState::LOCK_EDITED, $state->part( $key )?->lock, $key . ' is locked.' );
		}
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status );

		// 4. A deleted part is removed by hand.
		$this->delete_unit( $target, $cycle['deleted']['unit'] );
		$state = $this->state( $target );
		$this->assertSame( PartState::LOCK_REMOVED, $state->part( $cycle['deleted']['key'] )?->lock );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status, 'Deleting a part by hand is not outdated.' );

		// 2. The original changes: outdated with the exact change set.
		$this->edit( $source, $cycle['edits'], $cycle['new_title'] );
		$state = $this->state( $target );
		$set   = $state->change_set();

		$this->assertSame( SyncState::STATUS_OUTDATED, $state->status );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->record( $target )?->status, 'The record caches the status.' );
		$this->assertSame( $cycle['changed'], array_column( $set['changed'], 'after' ) );
		$this->assertSame( $cycle['added'], array_column( $set['added'], 'text' ) );
		$this->assertCount( $cycle['moved'], $set['moved'] );
		$this->assertSame( $cycle['removed'], array_column( $set['removed'], 'before' ) );
		$this->assertSame( $cycle['conflicts'], array_column( $state->conflict_list(), 'before', 'reason' ) );
		$this->assertSame( count( $cycle['conflicts'] ), $this->record( $target )?->conflicts );

		// 6. Plan and apply with made-up translations.
		$sync  = new Sync();
		$plan  = $sync->plan_update( Actor::system(), $target );
		$texts = array();
		foreach ( $plan->translate as $key ) {
			$texts[ $key ] = 'NEW ' . (string) $this->segmented( $source )->segment( $key )?->text;
		}

		$before = $this->segmented( $target )->content()->content;
		$result = $sync->apply( Actor::system(), $plan, $texts );
		$after  = $this->segmented( $target )->content()->content;

		$this->assertSame( array(), $result['missing'] );
		$this->assertSame( count( $cycle['conflicts'] ), count( $plan->parts_with( 'conflict' ) ), 'Decisions are reported.' );
		$this->assertNotSame( $before, $after );
		$this->assertSame( 'NEW ' . $cycle['new_title'], get_post_field( 'post_title', $target ) );

		foreach ( $cycle['changed'] as $text ) {
			if ( $text !== $cycle['new_title'] ) {
				$this->assertStringContainsString( 'NEW ' . $text, $after, 'The changed part was translated again.' );
			}
		}

		foreach ( $cycle['added'] as $text ) {
			$this->assertStringContainsString( 'NEW ' . $text, $after, 'The new part was inserted.' );
		}

		foreach ( $cycle['removed'] as $text ) {
			$this->assertStringNotContainsString( 'DE ' . $text, $after, 'The removed part is gone.' );
		}

		foreach ( $cycle['hand'] as $text ) {
			$this->assertStringContainsString( $text, $after, 'A locked part is untouched.' );
		}

		$this->assertStringNotContainsString( $cycle['deleted']['text'], $after, 'A part removed by hand is not put back.' );
		$this->assertLessThan( strpos( $after, $cycle['order'][1] ), strpos( $after, $cycle['order'][0] ), 'The moved part kept its translation and moved.' );
		$this->assertSame( 1, substr_count( $after, $cycle['order'][0] ) );

		$state = $this->state( $target );
		$this->assertSame( array(), array_merge( ...array_values( $state->change_set() ) ), 'Only decisions are left.' );
		$this->assertCount( count( $cycle['conflicts'] ), $state->conflicts() );

		// 7. Settle the decisions.
		foreach ( $state->conflict_list() as $conflict ) {
			( new Conflicts() )->resolve( Actor::system(), $target, $conflict['key'], Conflicts::KEEP );
		}

		$state = $this->state( $target );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->record( $target )?->status );
		$this->assertSame( $after, $this->segmented( $target )->content()->content, 'Settling by keeping changes no text.' );
	}

	/**
	 * Keys of a change set list.
	 *
	 * @param SyncState $state State.
	 * @param string    $kind  `changed`, `added`, `moved` or `removed`.
	 * @return list<string>
	 */
	protected function keys( SyncState $state, string $kind ): array {
		return array_column( $state->change_set()[ $kind ], 'key' );
	}
}
