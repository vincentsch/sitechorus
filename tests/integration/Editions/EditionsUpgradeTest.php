<?php
/**
 * Upgrading a site that already runs SiteChorus without editions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editions;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentHooks;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class EditionsUpgradeTest extends UpgradeTestCase {

	public function test_the_upgrade_creates_the_main_edition_and_assigns_existing_content_in_the_background(): void {
		global $wpdb;

		// A site on the schema before editions existed: no editions, no index, no language on any post or term.
		$this->start_at_schema_version( 0 );
		delete_option( EditionsStore::OPTION );
		delete_option( Backfill::STATE_OPTION );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sitechorus_index, {$wpdb->prefix}sitechorus_activity" );

		remove_action( 'wp_insert_post', array( ContentHooks::class, 'post_saved' ), 10 );
		remove_action( 'created_term', array( ContentHooks::class, 'term_created' ), 10 );

		try {
			$seed = $this->seed_existing_site();
		} finally {
			ContentHooks::register_hooks();
		}

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );

		// The main edition is the site's language, at the root, live.
		$main = ( new EditionRegistry() )->main();
		$this->assertSame( 'en', $main->id );
		$this->assertSame( 'en_US', $main->locale );
		$this->assertEquals( EditionAddress::root(), $main->address );
		$this->assertTrue( $main->is_live() );
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertTrue( $this->table_exists( $wpdb->prefix . 'sitechorus_index' ) );
		$this->assertTrue( $this->table_exists( $wpdb->prefix . 'sitechorus_activity' ) );

		$this->assert_existing_site_intact( $seed );

		$objects = array_merge(
			array_map( array( ObjectRef::class, 'post' ), $seed['posts'] ),
			array_map( array( ObjectRef::class, 'term' ), $seed['terms'] )
		);

		// Until the background work reaches them, existing objects count as the main edition.
		$backfill = new Backfill();
		$this->assertGreaterThanOrEqual( count( $objects ), $backfill->remaining() );
		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );
		foreach ( $objects as $ref ) {
			$this->assertSame( 'en', $this->edition_of( $ref ) );
			$this->assertNull( ( new IndexTable() )->find( $ref ) );
		}

		$runs = 0;
		while ( array() !== $backfill->pending() && $runs < 20 ) {
			$backfill->run_batch();
			++$runs;
		}

		$this->assertSame( 0, $backfill->remaining() );
		foreach ( $objects as $ref ) {
			$this->assertSame( 'en', $this->stored( $ref ), "{$ref->key()} is assigned." );
			$this->assertSame( 'en', ( new IndexTable() )->find( $ref )['edition'] ?? null );
		}

		$this->assert_existing_site_intact( $seed );
	}

	public function test_an_existing_editions_document_is_kept(): void {
		$this->start_at_schema_version( 0 );
		update_option( EditionsStore::OPTION, '{"version":1,"main_edition":"de","editions":[{"id":"de","language":"de","locale":"de_DE","name":"German","native_name":"Deutsch","direction":"ltr","address":{"mode":"root"},"state":"live","order":0}]}' );

		Upgrader::maybe_upgrade();

		$this->assertSame( 'de', ( new EditionRegistry() )->main()->id );
	}

	private function edition_of( ObjectRef $ref ): string {
		return ( new \SiteChorus\Content\Members() )->edition_of( ( new \SiteChorus\Content\ContentObjects() )->get( $ref ) );
	}

	private function stored( ObjectRef $ref ): ?string {
		return ( new \SiteChorus\Content\EditionTerms() )->edition_of( ( new \SiteChorus\Content\ContentObjects() )->get( $ref ) );
	}
}
