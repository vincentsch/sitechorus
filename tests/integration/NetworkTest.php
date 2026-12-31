<?php
/**
 * Network activation, sites added later, and uninstall on a network.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Editions\EditionService;
use SiteChorus\Runtime\Lifecycle;
use SiteChorus\Runtime\Uninstaller;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\StringsService;
use WP_Translation_File;
use WP_UnitTestCase;

/**
 * @group ms-required
 */
final class NetworkTest extends WP_UnitTestCase {

	/**
	 * Sites a test wrote language files for.
	 *
	 * @var list<int>
	 */
	private array $sites_with_files = array();

	public function tear_down(): void {
		foreach ( $this->sites_with_files as $site_id ) {
			switch_to_blog( $site_id );
			Compiler::remove_all();
			restore_current_blog();
		}

		$this->sites_with_files = array();
		delete_site_option( 'active_sitewide_plugins' );
		parent::tear_down();
	}

	/**
	 * Translate a theme's "Read more" into German on a site, which writes
	 * the site's language file.
	 *
	 * @param int    $site_id Site ID.
	 * @param string $text    Translation.
	 */
	private function translate_read_more_on( int $site_id, string $text ): void {
		switch_to_blog( $site_id );
		$this->sites_with_files[] = $site_id;

		( new EditionService() )->create(
			Actor::system(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);
		$ids = ( new Catalogue() )->record( array( new FoundText( 'birkenhof', 'Read more' ) ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) );
		( new StringsService() )->set( Actor::command_line(), array_values( $ids )[0], 'de', array( 'text' => $text ) );

		restore_current_blog();
	}

	/**
	 * Whether SiteChorus is set up on a site.
	 *
	 * @param int $site_id Site ID.
	 */
	private function is_set_up_on( int $site_id ): bool {
		switch_to_blog( $site_id );

		$set_up = null !== SettingsStore::decode( get_option( SettingsStore::OPTION ) )
			&& null !== ( new SchemaManager() )->stored_version()
			&& get_role( 'administrator' )->has_cap( Capabilities::MANAGE )
			&& get_role( 'editor' )->has_cap( Capabilities::TRANSLATE );

		restore_current_blog();

		return $set_up;
	}

	/**
	 * Remove what activation creates on a site.
	 *
	 * @param int $site_id Site ID.
	 */
	private function forget_activation_on( int $site_id ): void {
		switch_to_blog( $site_id );
		delete_option( SettingsStore::OPTION );
		delete_option( SchemaManager::VERSION_OPTION );
		get_role( 'administrator' )->remove_cap( Capabilities::MANAGE );
		restore_current_blog();
	}

	public function test_network_activation_sets_up_every_site_on_its_own(): void {
		$sites = array( get_current_blog_id(), self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $site_id ) {
			$this->forget_activation_on( $site_id );
		}

		Lifecycle::activate( true );

		foreach ( $sites as $site_id ) {
			$this->assertTrue( $this->is_set_up_on( $site_id ), "Site {$site_id} was not set up." );
		}
	}

	public function test_activation_on_one_site_leaves_other_sites_alone(): void {
		$other = self::factory()->blog->create();
		$this->forget_activation_on( $other );

		Lifecycle::activate( false );

		$this->assertTrue( $this->is_set_up_on( get_current_blog_id() ) );
		$this->assertFalse( $this->is_set_up_on( $other ) );
	}

	public function test_a_site_added_after_network_activation_is_set_up_when_created(): void {
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( SITECHORUS_FILE ) => time() ) );

		$site_id = self::factory()->blog->create();

		$this->assertTrue( $this->is_set_up_on( $site_id ) );
	}

	public function test_a_new_site_is_left_alone_when_not_network_activated(): void {
		$site_id = self::factory()->blog->create();

		$this->assertFalse( $this->is_set_up_on( $site_id ) );
	}

	public function test_network_deactivation_keeps_every_site_set_up(): void {
		$site_id = self::factory()->blog->create();
		Lifecycle::activate( true );

		Lifecycle::deactivate( true );

		$this->assertTrue( $this->is_set_up_on( get_current_blog_id() ) );
		$this->assertTrue( $this->is_set_up_on( $site_id ) );
	}

	public function test_uninstall_removes_data_only_on_sites_that_chose_it(): void {
		global $wpdb;

		$keeper  = get_current_blog_id();
		$deleter = self::factory()->blog->create();
		$user_id = self::factory()->user->create();
		Lifecycle::activate( true );

		update_user_meta( $user_id, '_sitechorus_admin_language', 'de' );
		update_site_option( 'sitechorus_network_note', 'kept until every site agrees' );

		switch_to_blog( $deleter );
		( new SettingsStore() )->save( new Settings( true ) );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_sitechorus_group', '01ARYZ6S41TSV4RRFFQ69G5FAV' );
		restore_current_blog();

		Uninstaller::uninstall();

		$this->assertTrue( $this->is_set_up_on( $keeper ), 'A site that keeps its data is untouched.' );

		switch_to_blog( $deleter );
		$this->assertFalse( get_option( SettingsStore::OPTION ) );
		$this->assertFalse( get_option( SchemaManager::VERSION_OPTION ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( Capabilities::MANAGE ) );
		$this->assertSame( '', get_post_meta( $post_id, '_sitechorus_group', true ) );
		$this->assertNotNull( get_post( $post_id ) );
		restore_current_blog();

		$this->assertSame( 'de', get_user_meta( $user_id, '_sitechorus_admin_language', true ), 'Shared user data stays while one site keeps its data.' );
		$this->assertSame( 'kept until every site agrees', get_site_option( 'sitechorus_network_note' ) );

		( new SettingsStore() )->save( new Settings( true ) );
		Uninstaller::uninstall();

		wp_cache_delete( $user_id, 'user_meta' );
		$this->assertSame( '', get_user_meta( $user_id, '_sitechorus_admin_language', true ) );
		$this->assertFalse( get_site_option( 'sitechorus_network_note' ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", '\_sitechorus\_%' ) ) );
	}

	public function test_each_site_keeps_its_language_files_in_its_own_folder(): void {
		$keeper  = get_current_blog_id();
		$deleter = self::factory()->blog->create();
		Lifecycle::activate( true );

		$this->translate_read_more_on( $keeper, 'Weiterlesen' );
		$this->translate_read_more_on( $deleter, 'Mehr lesen' );

		// Each folder is named after the site's table prefix, `wptests_` and `wptests_<ID>_` in the test suite.
		$files = array(
			$keeper  => WP_LANG_DIR . '/sitechorus/wptests/de/birkenhof.l10n.php',
			$deleter => WP_LANG_DIR . '/sitechorus/wptests_' . $deleter . '/de/birkenhof.l10n.php',
		);

		$this->assertSame( 'Weiterlesen', WP_Translation_File::create( $files[ $keeper ] )->translate( 'Read more' ) );
		$this->assertSame( 'Mehr lesen', WP_Translation_File::create( $files[ $deleter ] )->translate( 'Read more' ) );

		switch_to_blog( $deleter );
		$this->assertSame( $files[ $deleter ], Compiler::file( 'de', 'birkenhof' ) );
		( new SettingsStore() )->save( new Settings( true ) );
		restore_current_blog();

		Uninstaller::uninstall();

		// Uninstalling one site removes its folder and leaves the others' files.
		$this->assertDirectoryDoesNotExist( dirname( $files[ $deleter ], 2 ) );
		$this->assertSame( 'Weiterlesen', WP_Translation_File::create( $files[ $keeper ] )->translate( 'Read more' ) );
		$this->assertSame( array( 'de' => array( 'birkenhof' ) ), Compiler::listed() );
	}
}
