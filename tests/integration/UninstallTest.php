<?php
/**
 * Uninstall on a single site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\PolylangRecord;
use SiteChorus\Privacy\DataInventory;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Runtime\Uninstaller;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Strings\Compiler;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\SchemaTestCase;

/**
 * @group ms-excluded
 */
final class UninstallTest extends SchemaTestCase {

	/**
	 * Content that is not SiteChorus's and must survive uninstall.
	 *
	 * @var array{post:int,term:int}
	 */
	private array $own_content;

	public function set_up(): void {
		parent::set_up();

		global $wpdb;

		Lifecycle::activate( false );

		foreach ( DataInventory::TAXONOMIES as $taxonomy ) {
			register_taxonomy( $taxonomy, array( 'post' ), array( 'public' => false ) );
		}

		$post_id = self::factory()->post->create( array( 'post_title' => 'Spring garden' ) );
		$term_id = self::factory()->category->create( array( 'name' => 'Gardening' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		update_post_meta( $post_id, '_sitechorus_group', '01ARYZ6S41TSV4RRFFQ69G5FAV' );
		update_post_meta( $post_id, 'mood', 'sunny' );
		update_term_meta( $term_id, '_sitechorus_group', '01ARYZ6S41TSV4RRFFQ69G5FAW' );
		update_user_meta( $user_id, '_sitechorus_admin_language', 'de' );
		get_user_by( 'id', $user_id )->add_cap( 'sitechorus_translate_de' );
		get_role( 'editor' )->add_cap( 'sitechorus_translate_fr' );

		$edition = wp_insert_term( 'English', 'sitechorus_edition', array( 'slug' => 'en' ) );
		wp_set_object_terms( $post_id, array( (int) $edition['term_id'] ), 'sitechorus_edition' );
		$term_edition = wp_insert_term( 'English', 'sitechorus_term_edition', array( 'slug' => 'en' ) );
		$taxonomy_id  = (int) get_term( $term_id )->term_taxonomy_id;
		wp_set_object_terms( $taxonomy_id, array( (int) $term_edition['term_id'] ), 'sitechorus_term_edition' );

		set_transient( 'sitechorus_coverage', array( 'en' => 1 ) );
		update_option( 'sitechorus_editions', '{"version":1,"editions":[]}' );
		// What an import from Polylang leaves: its record and the Polylang record.
		update_option( ImportRecords::OPTION_PREFIX . '01JD5A7K3Q8R2M4N6P8S0T2V4W', array( 'id' => '01JD5A7K3Q8R2M4N6P8S0T2V4W' ), false );
		update_option( PolylangRecord::OPTION, array( 'import_id' => '01JD5A7K3Q8R2M4N6P8S0T2V4W' ), false );
		// The record of image versions, autoloaded.
		update_option( \SiteChorus\Media\MediaVersions::OPTION, '{"version":1,"files":{"12":"2026/11/logo.png"},"editions":{"de":{"12":13}}}', true );
		// What a theme that prints the language switcher leaves: the record of the last page that asked for it.
		update_option(
			Placements::SEEN,
			array(
				'theme' => get_stylesheet(),
				'how'   => 'template_function',
				'url'   => 'http://example.org/',
				'at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			true
		);

		// What IndexNow keeps: its key and clock, what waits to be sent, and the waiting send.
		update_option( IndexNowState::OPTION, array( 'key' => str_repeat( 'a1', 16 ) ), false );
		update_option( IndexNowQueue::OPTION, array( 'posts' => array( $post_id ) ), false );
		as_schedule_single_action( time() + 300, IndexNow::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		$wpdb->query( "CREATE TABLE {$wpdb->prefix}sitechorus_probe (id bigint(20) NOT NULL, PRIMARY KEY  (id))" );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'sitechorus_test_job', array(), ScheduledEvents::ACTION_GROUP );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'another_plugin_job', array(), 'another-plugin' );

		$this->own_content = array(
			'post' => $post_id,
			'term' => $term_id,
		);
	}

	/**
	 * Everything of SiteChorus still stored on the site.
	 *
	 * @return array<string,list<string>>
	 */
	private function remaining_sitechorus_data(): array {
		global $wpdb;

		$like = '%sitechorus%';

		$roles_with_caps = array();
		foreach ( wp_roles()->roles as $name => $role ) {
			foreach ( array_keys( $role['capabilities'] ) as $capability ) {
				if ( str_starts_with( (string) $capability, 'sitechorus_' ) ) {
					$roles_with_caps[] = $name . ':' . $capability;
				}
			}
		}

		return array(
			'options'       => $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ),
			// This site's tables only: other network sites a reused test database holds keep theirs.
			'tables'        => $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'sitechorus_' ) . '%' ) ),
			'post meta'     => $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like ) ),
			'term meta'     => $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $like ) ),
			'user meta'     => $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_value LIKE %s", $like, $like ) ),
			'terms'         => $wpdb->get_col( $wpdb->prepare( "SELECT taxonomy FROM {$wpdb->term_taxonomy} WHERE taxonomy LIKE %s", $like ) ),
			'actions'       => $wpdb->get_col( $wpdb->prepare( "SELECT hook FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE %s", $like ) ),
			'action groups' => $wpdb->get_col( $wpdb->prepare( "SELECT slug FROM {$wpdb->prefix}actionscheduler_groups WHERE slug LIKE %s", $like ) ),
			'role caps'     => $roles_with_caps,
			'cron'          => array_values( array_filter( array_merge( ...array_map( 'array_keys', array_values( _get_cron_array() ) ) ), static fn ( string $hook ): bool => str_contains( $hook, 'sitechorus' ) ) ),
		);
	}

	private function count_other_plugin_actions(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = %s", 'another_plugin_job' ) );
	}

	public function test_uninstall_keeps_all_data_by_default(): void {
		$this->assertFalse( ( new SettingsStore() )->get()->delete_data_on_uninstall );
		$before = $this->remaining_sitechorus_data();

		Uninstaller::uninstall();

		$this->assertSame( $before, $this->remaining_sitechorus_data() );
		foreach ( $before as $kind => $items ) {
			$this->assertNotEmpty( $items, "The test seeds {$kind}." );
		}
	}

	public function test_uninstall_with_the_setting_on_leaves_nothing_behind(): void {
		global $wpdb;

		( new SettingsStore() )->save( new Settings( true ) );
		$other_actions = $this->count_other_plugin_actions();
		$this->assertGreaterThan( 0, $other_actions );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( SITECHORUS_FILE ) );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertSame(
			array(
				'options'       => array(),
				'tables'        => array(),
				'post meta'     => array(),
				'term meta'     => array(),
				'user meta'     => array(),
				'terms'         => array(),
				'actions'       => array(),
				'action groups' => array(),
				'role caps'     => array(),
				'cron'          => array(),
			),
			$this->remaining_sitechorus_data()
		);

		// The site's own content stays.
		$this->assertSame( 'Spring garden', get_post( $this->own_content['post'] )->post_title );
		$this->assertSame( 'sunny', get_post_meta( $this->own_content['post'], 'mood', true ) );
		$this->assertSame( 'Gardening', get_term( $this->own_content['term'] )->name );
		$this->assertSame( $other_actions, $this->count_other_plugin_actions(), 'Other plugins keep their actions.' );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'manage_options' ) );
	}

	public function test_uninstall_removes_language_files_only_from_the_sites_own_places(): void {
		( new SettingsStore() )->save( new Settings( true ) );

		$contents = "<?php\nreturn array();\n";
		$own      = WP_LANG_DIR . '/sitechorus/de/birkenhof.l10n.php';
		$other    = WP_LANG_DIR . '/sitechorus/de/garden-shop.l10n.php';

		foreach ( array( $own, $other ) as $file ) {
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, $contents );
		}

		try {
			// A site whose files moved into its own folder leaves the shared place alone, even
			// for the names its list has: there they are another site's files that did not move yet.
			update_option( Compiler::FILES_OPTION, array( 'de' => array( 'birkenhof' ) ), true );
			Uninstaller::uninstall_site();
			$this->assertSame( $contents, file_get_contents( $own ) );

			// A site updated while SiteChorus was not active never moved its files: still at
			// schema 9, its list names them in the shared place, and uninstalling removes those.
			( new SettingsStore() )->save( new Settings( true ) );
			update_option( SchemaManager::VERSION_OPTION, 9, true );
			update_option( Compiler::FILES_OPTION, array( 'de' => array( 'birkenhof' ) ), true );
			Uninstaller::uninstall_site();

			$this->assertFileDoesNotExist( $own );
			$this->assertSame( $contents, file_get_contents( $other ), 'A file the list does not name stays.' );
			$this->assertFalse( get_option( Compiler::FILES_OPTION ) );
		} finally {
			foreach ( array( $own, $other ) as $file ) {
				wp_delete_file( $file );
			}

			rmdir( dirname( $own ) );
			rmdir( WP_LANG_DIR . '/sitechorus' );
		}
	}
}
