<?php
/**
 * Upgrading a site with runs to the string catalogue, and its language
 * files into the site's own folder.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Runtime\Upgrader;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\SchemaManager;
use SiteChorus\Storage\Ulid;
use SiteChorus\Storage\UpgradeStatus;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\StringsService;
use SiteChorus\Editions\EditionService;
use SiteChorus\Tests\Support\UpgradeTestCase;
use WP_Translation_Controller;
use WP_Translation_File;

// The text domains of the fictional theme and site are what is tested here.
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

final class StringsUpgradeTest extends UpgradeTestCase {

	/**
	 * Files a test put outside the site's folder, to remove afterwards.
	 *
	 * @var list<string>
	 */
	private array $placed = array();

	public function tear_down(): void {
		if ( file_exists( Compiler::directory() ) && ! is_dir( Compiler::directory() ) ) {
			unlink( Compiler::directory() );
		}

		foreach ( array_reverse( $this->placed ) as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				rmdir( $path );
			}
		}

		$this->placed = array();
		Compiler::remove_all();

		foreach ( array( 'birkenhof', 'sitechorus-site' ) as $domain ) {
			unload_textdomain( $domain, true );
			WP_Translation_Controller::get_instance()->unload_textdomain( $domain );
		}

		$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		$this->set_permalink_structure( '' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
		EditionContext::set_request( null );

		parent::tear_down();
	}

	/**
	 * Where schema 9 wrote the files: the folder every site shared, or the
	 * site's `site-<ID>` folder on a network.
	 */
	private static function old_place(): string {
		return WP_LANG_DIR . '/sitechorus' . ( is_multisite() ? '/site-' . get_current_blog_id() : '' );
	}

	/**
	 * Put a file outside the site's folder, with the folders it needs.
	 *
	 * @param string $path     File.
	 * @param string $contents Contents.
	 */
	private function place( string $path, string $contents ): void {
		$missing = array();
		$folder  = dirname( $path );

		while ( ! is_dir( $folder ) ) {
			$missing[] = $folder;
			$folder    = dirname( $folder );
		}

		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $contents );
		array_push( $this->placed, ...array_reverse( $missing ) );
		$this->placed[] = $path;
	}

	/**
	 * A site at schema 9 with German and Dutch translations whose files are
	 * where schema 9 wrote them, named by the site's list.
	 *
	 * @return array<string,string> The old files' contents by path.
	 */
	private function seed_files_at_the_old_place(): array {
		$this->start_at_schema_version( 9 );

		$editions = new EditionService();
		$names    = array(
			'de' => 'German',
			'nl' => 'Dutch',
		);

		foreach ( $names as $id => $name ) {
			$editions->create(
				Actor::system(),
				array(
					'id'       => $id,
					'language' => $id,
					'locale'   => $id . '_' . strtoupper( $id ),
					'name'     => $name,
				)
			);
			$editions->launch( Actor::system(), $id );
		}

		$catalogue = new Catalogue();
		$seen      = gmdate( 'Y-m-d H:i:s' );
		$theme     = $catalogue->record( array( new FoundText( 'birkenhof', 'Read more' ) ), CatalogueString::FROM_THEME, 'birkenhof', $seen );
		$site      = $catalogue->record( array( new FoundText( 'sitechorus-site', 'Opening hours' ) ), CatalogueString::FROM_SITE, 'site', $seen );
		$strings   = new StringsService();

		$strings->set( Actor::command_line(), array_values( $theme )[0], 'de', array( 'text' => 'Weiterlesen' ) );
		$strings->set( Actor::command_line(), array_values( $site )[0], 'de', array( 'text' => 'Öffnungszeiten' ) );
		$strings->set( Actor::command_line(), array_values( $theme )[0], 'nl', array( 'text' => 'Lees verder' ) );
		$this->assertSame(
			array(
				'de' => array( 'birkenhof', 'sitechorus-site' ),
				'nl' => array( 'birkenhof' ),
			),
			Compiler::listed()
		);

		// Schema 9 wrote the same files, in the place every site shared.
		$old = array();

		foreach ( Compiler::listed() as $edition => $domains ) {
			foreach ( $domains as $domain ) {
				$path = self::old_place() . '/' . $edition . '/' . $domain . '.l10n.php';
				$this->place( $path, (string) file_get_contents( Compiler::file( $edition, $domain ) ) );
				$old[ $path ] = (string) file_get_contents( $path );
				unlink( Compiler::file( $edition, $domain ) );
			}

			rmdir( Compiler::directory() . '/' . $edition );
		}

		rmdir( Compiler::directory() );

		return $old;
	}

	/**
	 * A German page of the site, as a visitor opens it.
	 */
	private function visit_german_home(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$_SERVER['HTTP_HOST'] = WP_TESTS_DOMAIN;
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/de/' );
		$this->go_to( 'http://' . WP_TESTS_DOMAIN . '/de/' );

		foreach ( array( 'birkenhof', 'sitechorus-site' ) as $domain ) {
			unload_textdomain( $domain, true );
			WP_Translation_Controller::get_instance()->unload_textdomain( $domain );
		}
	}

	public function test_a_site_at_schema_6_gets_the_catalogue_and_keeps_everything(): void {
		global $wpdb;

		$strings      = $wpdb->prefix . 'sitechorus_strings';
		$translations = $wpdb->prefix . 'sitechorus_string_translations';

		$wpdb->query( "DROP TABLE IF EXISTS {$strings}, {$translations}" );
		$this->start_at_schema_version( 6 );
		$seed = $this->seed_existing_site();

		$this->assertFalse( $this->table_exists( $strings ) );
		$this->assertFalse( $this->table_exists( $translations ) );

		// A run item of a post, as schema 6 stores it.
		$item = new JobItem( Ulid::generate()->to_string(), Ulid::generate()->to_string(), $seed['posts'][0], 'de', 0, JobItem::ACTION_CREATE, JobItem::DONE, '', array(), 3, 1, 0, 0, 0, array(), array(), 1, null, 1, 0, null );
		( new JobItemsTable() )->insert_all( array( $item ) );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertTrue( $this->table_exists( $strings ) );
		$this->assertTrue( $this->table_exists( $translations ) );
		$this->assert_existing_site_intact( $seed );

		// Existing run items stay posts; text items share the table without a new column.
		$this->assertSame( 'post', ( new JobItemsTable() )->find( $item->id )?->object_kind );
		$text_item = new JobItem( Ulid::generate()->to_string(), $item->job_id, 12, 'de', 0, JobItem::ACTION_CREATE, JobItem::WAITING, '', array(), 2, 1, 0, 0, 0, array(), array(), 0, null, 0, 0, null, '', '', '', JobItem::KIND_STRING );
		( new JobItemsTable() )->insert_all( array( $text_item ) );
		$this->assertTrue( ( new JobItemsTable() )->find( $text_item->id )?->is_string() );

		// The catalogue is unique per domain, context and original, and keeps import translations apart.
		( new EditionService() )->create(
			Actor::system(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);
		$catalogue = new Catalogue();
		$ids       = $catalogue->record(
			array(
				new FoundText( 'harbour', 'Read more' ),
				new FoundText( 'harbour', 'Read more', 'button' ),
			),
			CatalogueString::FROM_IMPORT,
			'polylang',
			gmdate( 'Y-m-d H:i:s' )
		);
		$again     = $catalogue->record( array( new FoundText( 'harbour', 'Read more' ) ), CatalogueString::FROM_THEME, 'harbour', gmdate( 'Y-m-d H:i:s' ) );

		$this->assertCount( 2, array_unique( $ids ) );
		$this->assertSame( $ids[ ( new FoundText( 'harbour', 'Read more' ) )->hash() ], array_values( $again )[0] );
		$this->assertSame( 2, $catalogue->count() );

		$changed = ( new StringsService() )->set( Actor::command_line(), array_values( $ids )[0], 'de', array( 'text' => 'Weiterlesen' ) );
		$this->assertSame( 'person', $changed['string']['translation']['origin'] );
		$this->assertSame( 1, $catalogue->counts( 'de', '', '', array() )['untranslated'], 'One of two is translated.' );

		// Reading a missing table never prints an error.
		$wpdb->query( "DROP TABLE {$strings}" );
		$this->assertNull( $catalogue->find( 1 ) );
		$this->assertSame( 0, $catalogue->count() );
	}

	public function test_a_site_at_schema_8_keeps_its_texts_shown_until_the_next_scan(): void {
		global $wpdb;

		$strings = $wpdb->prefix . 'sitechorus_strings';
		$this->start_at_schema_version( 8 );
		$wpdb->query( "ALTER TABLE {$strings} DROP COLUMN shown_to_visitors" );
		$now  = gmdate( 'Y-m-d H:i:s' );
		$hash = CatalogueString::hash( 'harbour', 'Color name', 'Harbour blue' );
		$wpdb->insert(
			$strings,
			array(
				'domain'      => 'harbour',
				'context'     => 'Color name',
				'original'    => 'Harbour blue',
				'hash'        => $hash,
				'source_kind' => 'theme',
				'source_slug' => 'harbour',
				'first_seen'  => $now,
				'last_seen'   => $now,
			)
		);

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertContains( 'shown_to_visitors', $wpdb->get_col( "SHOW COLUMNS FROM {$strings}" ) );

		// The text from before stays in the default list until a scan decides.
		$catalogue = new Catalogue();
		$this->assertTrue( $catalogue->find_by_hash( array( $hash ) )[ $hash ]->shown_to_visitors );

		$catalogue->record( array( ( new FoundText( 'harbour', 'Harbour blue', 'Color name' ) )->not_shown() ), CatalogueString::FROM_THEME, 'harbour', $now );
		$this->assertFalse( $catalogue->find_by_hash( array( $hash ) )[ $hash ]->shown_to_visitors );
	}

	public function test_a_site_at_schema_9_gets_its_language_files_in_its_own_folder(): void {
		$old  = $this->seed_files_at_the_old_place();
		$seed = $this->seed_existing_site();

		$this->assertFileDoesNotExist( Compiler::file( 'de', 'birkenhof' ) );
		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assert_existing_site_intact( $seed );

		// Each file is in the site's folder with the same contents, and the old one is gone.
		foreach ( array( 'de/birkenhof', 'de/sitechorus-site', 'nl/birkenhof' ) as $name ) {
			list( $edition, $domain ) = explode( '/', $name );

			$this->assertSame( $old[ self::old_place() . '/' . $name . '.l10n.php' ], file_get_contents( Compiler::file( $edition, $domain ) ), "{$name} keeps its contents." );
			$this->assertFileDoesNotExist( self::old_place() . '/' . $name . '.l10n.php' );
		}

		$this->assertSame( WP_LANG_DIR . '/sitechorus/wptests/de/birkenhof.l10n.php', Compiler::file( 'de', 'birkenhof' ) );
		$this->assertSame(
			array(
				'de' => array( 'birkenhof', 'sitechorus-site' ),
				'nl' => array( 'birkenhof' ),
			),
			Compiler::listed()
		);
		$this->assertFalse( Compiler::is_pending() );

		// The folders the move left empty are gone; the `sitechorus` folder holds the site's folder.
		$this->assertDirectoryDoesNotExist( self::old_place() . '/de' );
		$this->assertDirectoryDoesNotExist( self::old_place() . '/nl' );
		$this->assertDirectoryExists( WP_LANG_DIR . '/sitechorus' );

		if ( is_multisite() ) {
			$this->assertDirectoryDoesNotExist( self::old_place() );
		}

		// German pages show the translations without anyone opening Strings.
		$this->visit_german_home();
		$this->assertSame( 'de_DE', determine_locale() );
		$this->assertSame( 'Weiterlesen', __( 'Read more', 'birkenhof' ) );
		$this->assertSame( 'Öffnungszeiten', __( 'Opening hours', 'sitechorus-site' ) );
	}

	public function test_the_move_leaves_every_file_the_sites_list_does_not_name(): void {
		$old = $this->seed_files_at_the_old_place();

		// Files of other sites of the same code root: in the old place, and in a site's own folder.
		$others = array(
			self::old_place() . '/de/garden-shop.l10n.php',
			self::old_place() . '/fr/birkenhof.l10n.php',
			self::old_place() . '/notes.txt',
			WP_LANG_DIR . '/sitechorus/www_example_net/de/birkenhof.l10n.php',
		);

		foreach ( $others as $path ) {
			$this->place( $path, "<?php\nreturn array();\n" );
		}

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertNull( ( new SchemaManager() )->failure() );

		foreach ( array_keys( $old ) as $path ) {
			$this->assertFileDoesNotExist( $path, 'A file the list names moved.' );
		}

		foreach ( $others as $path ) {
			$this->assertSame( "<?php\nreturn array();\n", file_get_contents( $path ), 'A file the list does not name stays as it was.' );
		}

		// A folder that still holds a file stays; the one the move left empty is gone.
		$this->assertDirectoryExists( self::old_place() . '/de' );
		$this->assertDirectoryDoesNotExist( self::old_place() . '/nl' );
		$this->assertSame( 'Weiterlesen', WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Read more' ) );
	}

	public function test_files_stay_in_the_old_place_while_the_folder_cannot_be_written(): void {
		$old = $this->seed_files_at_the_old_place();

		// A file where the site's folder should be: nothing can be written there.
		file_put_contents( Compiler::directory(), 'not a folder' );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version(), 'The update never waits for the folder.' );
		$this->assertNull( ( new SchemaManager() )->failure() );
		$this->assertTrue( Compiler::is_pending() );

		foreach ( $old as $path => $contents ) {
			$this->assertSame( $contents, file_get_contents( $path ), 'The old files stay.' );
		}

		// Once the folder can be written, the waiting files are written as before.
		unlink( Compiler::directory() );
		( new StringsService() )->list( Actor::command_line(), array( 'edition' => 'de' ) );

		$this->assertFalse( Compiler::is_pending() );
		$this->assertSame( $old[ self::old_place() . '/de/birkenhof.l10n.php' ], file_get_contents( Compiler::file( 'de', 'birkenhof' ) ) );
	}

	public function test_a_site_without_language_files_gets_no_folder(): void {
		$this->start_at_schema_version( 9 );

		$this->assertSame( UpgradeStatus::Upgraded, Upgrader::maybe_upgrade() );
		$this->assertSame( ( new SchemaManager() )->target_version(), ( new SchemaManager() )->stored_version() );
		$this->assertDirectoryDoesNotExist( Compiler::directory() );
		$this->assertFalse( Compiler::is_pending() );
	}
}
