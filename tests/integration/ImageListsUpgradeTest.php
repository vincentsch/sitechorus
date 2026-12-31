<?php
/**
 * Posts that existed before images were listed get their lists in the
 * background after the update.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Media\MediaReferences;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\UpgradeTestCase;

final class ImageListsUpgradeTest extends UpgradeTestCase {

	public function test_the_update_starts_the_background_count_again_for_the_lists_of_images(): void {
		$this->start_at_schema_version( 11 );

		$image = self::factory()->attachment->create_object(
			'harbour.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Harbour',
			)
		);
		$seed  = $this->seed_existing_site();
		set_post_thumbnail( $seed['posts'][0], $image );

		// Counted before images were listed: the background count was done.
		delete_post_meta_by_key( MediaReferences::META );
		update_option( WordCounts::STATE_OPTION, 'done', false );
		$words = get_post_meta( $seed['posts'][0], WordCounts::META, true );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertSame( 'pending', get_option( WordCounts::STATE_OPTION ) );
		$this->assertGreaterThan( 0, ( new WordCounts() )->remaining() );

		while ( ( new WordCounts() )->remaining() > 0 ) {
			( new WordCounts() )->run_batch();
		}

		$this->assertSame( 'done', get_option( WordCounts::STATE_OPTION ) );
		$this->assertSame( array( $image ), MediaReferences::from_meta( get_post_meta( $seed['posts'][0], MediaReferences::META, true ) ) );
		$this->assertSame( array(), MediaReferences::from_meta( get_post_meta( $seed['posts'][1], MediaReferences::META, true ) ), 'A post without images gets an empty list.' );
		$this->assertEquals( $words, get_post_meta( $seed['posts'][0], WordCounts::META, true ), 'The word count stays as it was.' );
	}
}
