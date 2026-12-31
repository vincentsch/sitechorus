<?php
/**
 * Tracking through trash, unlinking and permanent deletion.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\BaselinesTable;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\SyncTestCase;

final class TrackingLifecycleTest extends SyncTestCase {

	/**
	 * English, German copied from it, and French copied from German, all published.
	 *
	 * @return array{en:int,de:int,fr:int}
	 */
	private function chain(): array {
		$this->add_edition( 'fr', 'French' );

		$english = $this->format_post( 'classic-page.html', 'Our allotment', 'page' );
		$german  = $this->copy( $english );
		$french  = $this->copy( $german, 'fr' );

		return array(
			'en' => $english,
			'de' => $german,
			'fr' => $french,
		);
	}

	public function test_trashing_and_restoring_keep_tracking(): void {
		$posts = $this->chain();

		wp_trash_post( $posts['de'] );
		$this->assertNotNull( $this->record( $posts['de'] ), 'Trashing the translation keeps its record.' );
		$this->assertSame( SyncState::STATUS_DRAFT, $this->record( $posts['de'] )?->status, 'A trashed translation is not published.' );

		wp_untrash_post( $posts['de'] );
		wp_publish_post( $posts['de'] );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->state( $posts['de'] )->status );

		wp_trash_post( $posts['en'] );
		$this->assertTrue( $this->record( $posts['de'] )?->has_baseline(), 'Trashing the source keeps tracking.' );
		wp_untrash_post( $posts['en'] );

		$this->edit( $posts['en'], array( 'What we grow' => 'What we grow each year' ) );
		$this->assertSame( SyncState::STATUS_OUTDATED, $this->state( $posts['de'] )->status, 'Tracking resumes after a restore.' );
	}

	public function test_an_update_written_by_sync_reaches_the_translations_made_from_it(): void {
		$posts = $this->chain();
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->record( $posts['fr'] )?->status );

		$this->translate_all( $posts['en'] );

		$this->assertSame( SyncState::STATUS_OUTDATED, $this->record( $posts['fr'] )?->status, 'French, made from German, is outdated once German is updated.' );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $this->record( $posts['de'] )?->status, 'The written translation itself is not read as edited by hand.' );
		$this->assertSame( array(), $this->state( $posts['de'] )->locks );
		$this->assertSame(
			\SiteChorus\Sync\Words::in_post( $this->segmented( $posts['de'] ) ),
			get_post_meta( $posts['de'], \SiteChorus\Sync\WordCounts::META, true )['words'],
			'The written translation\'s word count follows its new text.'
		);
	}

	public function test_unlinking_the_tracked_source_makes_the_translation_not_checked_yet(): void {
		$posts = $this->chain();

		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $posts['de'] ) );

		$this->assertNull( $this->record( $posts['de'] ), 'The unlinked translation is no longer tracked.' );
		$french = $this->record( $posts['fr'] );
		$this->assertSame( $posts['en'], $french?->source_id, 'French now tracks the original.' );
		$this->assertFalse( $french->has_baseline(), 'Its baseline described German, so it is gone.' );
		$this->assertSame( SyncState::STATUS_UNKNOWN_BASELINE, $french->status );
		$this->assertSame( SyncState::STATUS_UNKNOWN_BASELINE, $this->state( $posts['fr'] )->status );

		$this->edit( $posts['en'], array( 'What we grow' => 'What we grow each year' ) );
		$this->assertSame( SyncState::STATUS_UNKNOWN_BASELINE, $this->state( $posts['fr'] )->status, 'It is not compared with the new source.' );
	}

	public function test_permanently_deleting_the_tracked_source_or_the_translation(): void {
		global $wpdb;

		$posts    = $this->chain();
		$baseline = $this->record( $posts['fr'] )?->baseline_id;

		wp_delete_post( $posts['de'], true );

		$this->assertNull( $this->record( $posts['de'] ) );
		$this->assertSame( $posts['en'], $this->record( $posts['fr'] )?->source_id );
		$this->assertSame( SyncState::STATUS_UNKNOWN_BASELINE, $this->state( $posts['fr'] )->status );
		$this->assertNull( ( new BaselinesTable() )->find( (string) $baseline ), 'The old baselines are gone.' );

		wp_delete_post( $posts['fr'], true );

		$this->assertNull( $this->record( $posts['fr'] ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_records" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_baselines" ) );
	}

	public function test_unlinking_a_translation_stops_tracking_it(): void {
		$posts = $this->chain();

		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $posts['fr'] ) );

		$this->assertNull( $this->record( $posts['fr'] ) );
		$this->assertNotNull( $this->record( $posts['de'] ) );
	}
}
