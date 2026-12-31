<?php
/**
 * Upgrading a site to the link index.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class LinkIndexUpgradeTest extends UpgradeTestCase {

	public function test_posts_that_existed_before_are_indexed_in_the_background(): void {
		$this->start_at_schema_version( 10 );
		$this->set_permalink_structure( '/%postname%/' );

		$seed    = $this->seed_existing_site();
		$target  = $seed['posts'][2];
		$linking = self::factory()->post->create(
			array(
				'post_title'   => 'Linking',
				'post_status'  => 'publish',
				'post_content' => '<p><a href="' . esc_url( (string) get_permalink( $target ) ) . '">About</a></p>',
			)
		);

		// Before the update, saves listed nothing.
		delete_post_meta_by_key( LinkIndex::META );
		delete_post_meta_by_key( LinkIndex::PENDING_META );
		delete_option( LinkIndex::STATE_OPTION );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertSame( 'backfill', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertNotFalse( as_next_scheduled_action( LinkIndex::HOOK, array(), ScheduledEvents::ACTION_GROUP ), 'The first batch is scheduled.' );
		$this->assertSame( '', get_post_meta( $linking, LinkIndex::PENDING_META, true ), 'That batch marks the posts, not the update.' );
		$this->assertNull( LinkIndex::read( $linking ) );

		( new LinkIndex() )->run_to_end();

		$this->assertSame( 0, ( new LinkIndex() )->remaining() );
		$this->assertSame( 'complete', get_option( LinkIndex::STATE_OPTION ) );
		$this->assertSame( array( (string) get_permalink( $target ) => LinkIndex::entry( ObjectRef::post( $target ), 'en' ) ), LinkIndex::read( $linking )['links'] );
		$this->assertNull( LinkIndex::read( $seed['posts'][0] ), 'A post without links has no index.' );
		$this->assert_existing_site_intact( $seed );

		$this->set_permalink_structure( '' );
	}
}
