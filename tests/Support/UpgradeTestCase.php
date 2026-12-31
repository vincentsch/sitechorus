<?php
/**
 * Base class for upgrade tests of shipped migrations.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\Migration;
use SiteChorus\Storage\Migrations;
use SiteChorus\Storage\SchemaManager;

/**
 * Every migration ships with a test built on this class: put a site at the
 * previous schema version, add existing content and settings, run the
 * upgrade, then check the new tables exist and nothing existing was lost.
 */
abstract class UpgradeTestCase extends SchemaTestCase {

	/**
	 * Put the site at a schema version using the shipped migrations up to it.
	 *
	 * @param int                  $version    Schema version to start from.
	 * @param list<Migration>|null $migrations Migrations, the shipped list by default.
	 */
	protected function start_at_schema_version( int $version, ?array $migrations = null ): void {
		$earlier = array_values(
			array_filter(
				$migrations ?? Migrations::all(),
				static fn ( Migration $migration ): bool => $migration->version() <= $version
			)
		);

		delete_option( SchemaManager::VERSION_OPTION );
		( new SchemaManager( $earlier ) )->upgrade( true );
		update_option( SchemaManager::VERSION_OPTION, $version, true );
	}

	/**
	 * Create content and settings an existing site would have.
	 *
	 * @return array{posts:list<int>,terms:list<int>,user:int,settings:Settings}
	 */
	protected function seed_existing_site(): array {
		$category = self::factory()->category->create( array( 'name' => 'Field notes' ) );
		$tag      = self::factory()->tag->create( array( 'name' => 'Harbour' ) );
		$user     = self::factory()->user->create( array( 'role' => 'editor' ) );

		$posts = array(
			self::factory()->post->create(
				array(
					'post_title'    => 'A walk along the old harbour',
					'post_status'   => 'publish',
					'post_author'   => $user,
					'post_category' => array( $category ),
					'tags_input'    => array( 'Harbour' ),
				)
			),
			self::factory()->post->create(
				array(
					'post_title'  => 'Draft about lighthouses',
					'post_status' => 'draft',
				)
			),
			self::factory()->post->create(
				array(
					'post_title' => 'About this site',
					'post_type'  => 'page',
				)
			),
		);

		update_post_meta( $posts[0], 'reading_time', '4' );

		$settings = Settings::defaults()->with_delete_data_on_uninstall( true );
		( new SettingsStore() )->save( $settings );

		return array(
			'posts'    => $posts,
			'terms'    => array( $category, $tag ),
			'user'     => $user,
			'settings' => $settings,
		);
	}

	/**
	 * Check that the seeded content and settings survived the upgrade.
	 *
	 * @param array{posts:list<int>,terms:list<int>,user:int,settings:Settings} $seed Seeded data.
	 */
	protected function assert_existing_site_intact( array $seed ): void {
		clean_post_cache( $seed['posts'][0] );

		foreach ( $seed['posts'] as $post_id ) {
			$this->assertNotNull( get_post( $post_id ), "Post {$post_id} was lost." );
		}

		$this->assertSame( 'A walk along the old harbour', get_the_title( $seed['posts'][0] ) );
		$this->assertSame( '4', get_post_meta( $seed['posts'][0], 'reading_time', true ) );
		$this->assertTrue( has_term( $seed['terms'][0], 'category', $seed['posts'][0] ) );
		$this->assertTrue( has_term( $seed['terms'][1], 'post_tag', $seed['posts'][0] ) );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'id', $seed['user'] ) );
		$this->assertEquals( $seed['settings'], ( new SettingsStore() )->get() );
	}
}
