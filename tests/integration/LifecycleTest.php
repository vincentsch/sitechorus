<?php
/**
 * Activation and deactivation on a single site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Admin\PluginsScreen;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\SchemaManager;
use WP_Query;
use WP_UnitTestCase;

final class LifecycleTest extends WP_UnitTestCase {

	/**
	 * Remove what activation creates, as on a site that never had SiteChorus.
	 */
	private function forget_activation(): void {
		delete_option( SettingsStore::OPTION );
		delete_option( SchemaManager::VERSION_OPTION );
		delete_option( Capabilities::VERSION_OPTION );

		foreach ( array( 'administrator', 'editor' ) as $role ) {
			get_role( $role )->remove_cap( Capabilities::MANAGE );
			get_role( $role )->remove_cap( Capabilities::TRANSLATE );
		}
	}

	public function test_registers_lifecycle_hooks(): void {
		$basename = plugin_basename( SITECHORUS_FILE );

		$this->assertSame( 10, has_action( 'activate_' . $basename, array( Lifecycle::class, 'activate' ) ) );
		$this->assertSame( 10, has_action( 'deactivate_' . $basename, array( Lifecycle::class, 'deactivate' ) ) );
		$this->assertSame( 100, has_action( 'wp_initialize_site', array( Lifecycle::class, 'activate_new_site' ) ) );
	}

	public function test_activation_creates_settings_schema_version_and_capabilities(): void {
		$this->forget_activation();

		do_action( 'activate_' . plugin_basename( SITECHORUS_FILE ), false );

		$document = SettingsStore::decode( get_option( SettingsStore::OPTION ) );
		$this->assertSame(
			array(
				'version'  => 1,
				'settings' => array(
					'delete_data_on_uninstall'           => false,
					'translatable_post_types'            => null,
					'translatable_taxonomies'            => null,
					'glossary'                           => array(),
					'translation_notes'                  => array(),
					'translatable_meta_keys'             => array(),
					'run_paid_jobs_without_confirmation' => false,
					'sources'                            => array(),
					'bases'                              => array(),
					'bases_previous'                     => array(),
					'x_default'                          => null,
					'suggestion'                         => Settings::SUGGESTION_DEFAULTS,
					'setup'                              => Settings::SETUP_DEFAULTS,
					'copied_meta_keys'                   => array(),
					'roles'                              => null,
					'ignored_meta_keys'                  => array(),
					'untranslated_post_types'            => array(),
					'untranslated_taxonomies'            => array(),
					'keep_activity'                      => '1_year',
					'keep_old_change_records'            => '1_year',
					'indexnow'                           => false,
					'market_page_post_types'             => array(),
					'market_page_taxonomies'             => array(),
				),
			),
			$document
		);
		$this->assertSame( '1', get_option( PluginsScreen::WELCOME_OPTION ), 'The Plugins screen welcomes the person once.' );

		$schema = new SchemaManager();
		$this->assertSame( $schema->target_version(), $schema->stored_version() );
		$this->assertSame( Capabilities::VERSION, (int) get_option( Capabilities::VERSION_OPTION ) );

		$administrator = get_role( 'administrator' );
		$editor        = get_role( 'editor' );
		$this->assertTrue( $administrator->has_cap( Capabilities::MANAGE ) );
		$this->assertTrue( $administrator->has_cap( Capabilities::TRANSLATE ) );
		$this->assertFalse( $editor->has_cap( Capabilities::MANAGE ) );
		$this->assertTrue( $editor->has_cap( Capabilities::TRANSLATE ) );

		foreach ( array( 'author', 'contributor', 'subscriber' ) as $role ) {
			$this->assertFalse( get_role( $role )->has_cap( Capabilities::TRANSLATE ), $role );
			$this->assertFalse( get_role( $role )->has_cap( Capabilities::MANAGE ), $role );
		}

		$this->assertTrue( user_can( self::factory()->user->create( array( 'role' => 'editor' ) ), Capabilities::TRANSLATE ) );
	}

	public function test_reactivation_keeps_existing_settings(): void {
		( new SettingsStore() )->save( new Settings( true ) );

		Lifecycle::activate( false );

		$this->assertTrue( ( new SettingsStore() )->get()->delete_data_on_uninstall );
	}

	public function test_a_raised_capability_version_reaches_active_sites_without_reactivation(): void {
		get_role( 'editor' )->remove_cap( Capabilities::TRANSLATE );
		update_option( Capabilities::VERSION_OPTION, Capabilities::VERSION - 1 );

		Upgrader::maybe_upgrade();

		$this->assertTrue( get_role( 'editor' )->has_cap( Capabilities::TRANSLATE ) );
		$this->assertSame( Capabilities::VERSION, (int) get_option( Capabilities::VERSION_OPTION ) );
	}

	public function test_a_capability_removed_by_the_site_owner_stays_removed_on_page_loads(): void {
		Lifecycle::activate( false );
		get_role( 'editor' )->remove_cap( Capabilities::TRANSLATE );

		Upgrader::maybe_upgrade();

		$this->assertFalse( get_role( 'editor' )->has_cap( Capabilities::TRANSLATE ) );
	}

	public function test_deactivation_removes_scheduled_events_and_leaves_content_readable(): void {
		Lifecycle::activate( false );
		( new SettingsStore() )->save( new Settings( true ) );

		$category = self::factory()->category->create( array( 'name' => 'Recipes' ) );
		$post_id  = self::factory()->post->create(
			array(
				'post_title'    => 'Lemon cake',
				'post_status'   => 'publish',
				'post_category' => array( $category ),
			)
		);
		$page_id  = self::factory()->post->create(
			array(
				'post_title' => 'Contact',
				'post_type'  => 'page',
			)
		);
		update_post_meta( $post_id, 'servings', '8' );

		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'sitechorus_test_job', array(), ScheduledEvents::ACTION_GROUP );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'another_plugin_job', array(), 'another-plugin' );
		$this->assertTrue( as_has_scheduled_action( 'sitechorus_test_job' ) );

		do_action( 'deactivate_' . plugin_basename( SITECHORUS_FILE ), false );

		$this->assertFalse( as_has_scheduled_action( 'sitechorus_test_job' ), 'SiteChorus actions are removed.' );
		$this->assertTrue( as_has_scheduled_action( 'another_plugin_job' ), 'Other plugins keep their actions.' );

		$this->assertSame( 'Lemon cake', get_post( $post_id )->post_title );
		$this->assertSame( 'Contact', get_post( $page_id )->post_title );
		$this->assertSame( '8', get_post_meta( $post_id, 'servings', true ) );
		$this->assertSame( 'Recipes', get_term( $category )->name );
		$this->assertTrue( has_term( $category, 'category', $post_id ) );

		$query = new WP_Query(
			array(
				'post_type' => 'post',
				'p'         => $post_id,
			)
		);
		$this->assertSame( 1, $query->post_count );

		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_single() );
		$this->assertSame( $post_id, get_queried_object_id() );

		// Nothing else changed: settings and capabilities stay for reactivation.
		$this->assertTrue( ( new SettingsStore() )->get()->delete_data_on_uninstall );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
	}
}
