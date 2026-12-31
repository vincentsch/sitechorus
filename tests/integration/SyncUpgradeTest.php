<?php
/**
 * Upgrading a site to the sync engine's tables.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class SyncUpgradeTest extends UpgradeTestCase {

	public function test_a_site_from_the_foundation_keeps_its_content_links_statuses_and_word_counts(): void {
		global $wpdb;

		$this->start_at_schema_version( 3 );
		( new EditionService() )->create(
			Actor::system(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);

		$seed    = $this->seed_existing_site();
		$english = $seed['posts'][0];
		$german  = self::factory()->post->create(
			array(
				'post_title'  => 'Ein Spaziergang am alten Hafen',
				'post_status' => 'publish',
			)
		);
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);
		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $seed['posts'][1], 'de', 'draft', false, false )['post_id'];

		// Before the upgrade nothing was tracked and no words were counted.
		foreach ( array( 'records', 'baselines' ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_{$suffix}" );
		}
		delete_post_meta_by_key( WordCounts::META );
		delete_option( WordCounts::STATE_OPTION );
		wp_clear_scheduled_hook( ScheduledEvents::PRUNE_BASELINES );

		$editions = ( new EditionRegistry() )->document()->to_array();
		$listing  = ( new ContentCatalog() )->list(
			Actor::system(),
			array(
				'edition' => 'de',
				'kind'    => 'post',
			),
			50
		);

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );

		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version(), 'The site moves on through every later step too.' );
		$this->assertContains( 'needs_update', $this->columns( $wpdb->prefix . 'sitechorus_records' ) );
		$this->assertContains( 'job_item', $this->columns( $wpdb->prefix . 'sitechorus_baselines' ) );
		$this->assertNotFalse( wp_next_scheduled( ScheduledEvents::PRUNE_BASELINES ) );
		$this->assert_existing_site_intact( $seed );
		$this->assertSame( $editions, ( new EditionRegistry() )->document()->to_array() );
		$this->assertEquals(
			$listing,
			( new ContentCatalog() )->list(
				Actor::system(),
				array(
					'edition' => 'de',
					'kind'    => 'post',
				),
				50
			),
			'Links and translations are unchanged.'
		);

		// Translations without a record keep the foundation's statuses.
		$detail = ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $english ) );
		$this->assertSame( 'unknown_baseline', $detail['members']->de['status'] );
		$this->assertSame( 'draft', ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $copy ) )['status'] );
		$this->assertNull( ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $german ) )['baseline'] );

		// Words are right before any post is saved, and exact after the backfill. A post counted on the spot keeps that count, stored as the backfill stores it.
		$this->assertSame( 'pending', get_option( WordCounts::STATE_OPTION ) );
		$this->assertSame( 13, $detail['words'], 'The parts (and the slug, which a new translation sends too) are counted on the spot until the backfill reaches the post.' );
		$this->assertSame(
			array(
				'words'   => 12,
				'version' => WordCounts::VERSION,
			),
			get_post_meta( $english, WordCounts::META, true ),
			'The count made for the answer is stored, so the next answer counts nothing.'
		);
		$this->assertGreaterThan( 0, ( new WordCounts() )->remaining() );

		$batches = 0;
		do {
			++$batches;
		} while ( ( new WordCounts() )->run_batch() > 0 && $batches < 10 );

		$this->assertSame( 0, ( new WordCounts() )->remaining() );
		$this->assertSame( 'done', get_option( WordCounts::STATE_OPTION ) );
		$this->assertSame(
			array(
				'words'   => 12,
				'version' => WordCounts::VERSION,
			),
			get_post_meta( $english, WordCounts::META, true )
		);
		$this->assertSame( 13, ( new ContentCatalog() )->get( Actor::system(), ObjectRef::post( $english ) )['words'] );
	}
}
