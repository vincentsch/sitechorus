<?php
/**
 * WP-CLI's delete commands print what they would do and what they did.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\EditionsCommand;
use SiteChorus\Cli\MenusCommand;
use SiteChorus\Cli\SourcesCommand;
use SiteChorus\Cli\UnlinkCommand;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\UnSparTestCase;
use WP_Term;

final class DeleteCommandsTest extends UnSparTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function test_editions_delete_prints_the_summary_in_both_modes(): void {
		$this->add_edition( 'de', 'German' );
		EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_title' => 'Kontakt' ) ) );

		$dry = $this->run_command( static fn () => ( new EditionsCommand() )->delete( array( 'de' ), array( 'reassign-to' => 'en' ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'Delete the language German.', 'Move 1 post or term to English.', 'English visitors will be able to see the 1 published page or post.' ), $dry['summary'] );

		$done = $this->run_command(
			static fn () => ( new EditionsCommand() )->delete(
				array( 'de' ),
				array(
					'reassign-to' => 'en',
					'apply'       => true,
				)
			)
		);
		$this->assertFalse( $done['dry_run'] );
		$this->assertSame( array( 'Deleted the language German.', 'Moved 1 post or term to English.', 'English visitors can see the 1 published page or post.' ), $done['summary'] );
	}

	public function test_editions_delete_names_the_free_slug_of_a_navigation_menu_in_both_modes(): void {
		$this->add_edition( 'de', 'German' );
		$menu = array(
			'post_type'  => 'wp_navigation',
			'post_title' => 'Main menu',
			'post_name'  => 'main-menu',
		);
		self::factory()->post->create( $menu );
		$german = EditionContext::creating_in( 'de', fn () => self::factory()->post->create( $menu ) );

		$dry = $this->run_command( static fn () => ( new EditionsCommand() )->delete( array( 'de' ), array( 'reassign-to' => 'en' ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( $german, 'main-menu-2' ), array( $dry['moved'][0]['id'], $dry['moved'][0]['new_slug'] ) );
		$this->assertSame( array( 'Delete the language German.', 'Move 1 post or term to English.', '1 of them gets a new short name, because English already uses the one it has.' ), $dry['summary'] );
		$this->assertSame( 'main-menu', get_post_field( 'post_name', $german ) );

		$done = $this->run_command(
			static fn () => ( new EditionsCommand() )->delete(
				array( 'de' ),
				array(
					'reassign-to' => 'en',
					'apply'       => true,
				)
			)
		);
		$this->assertSame( $dry['moved'], $done['moved'] );
		$this->assertSame( array( 'Deleted the language German.', 'Moved 1 post or term to English.', '1 of them got a new short name, because English already uses the one it had.' ), $done['summary'] );
		$this->assertSame( 'main-menu-2', get_post_field( 'post_name', $german ) );
	}

	public function test_unlink_prints_the_summary_in_both_modes(): void {
		$this->add_edition( 'de', 'German' );
		$english = self::factory()->post->create( array( 'post_title' => 'Contact' ) );
		$german  = self::factory()->post->create( array( 'post_title' => 'Kontakt' ) );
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

		$dry = $this->run_command( static fn () => ( new UnlinkCommand() )( array( 'post', (string) $german ), array() ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'Take "Kontakt" out of its translations. Its language stays.', 'No translations are left, so the group ends.' ), $dry['summary'] );

		$done = $this->run_command( static fn () => ( new UnlinkCommand() )( array( 'post', (string) $german ), array( 'apply' => true ) ) );
		$this->assertFalse( $done['dry_run'] );
		$this->assertSame( array( 'Took "Kontakt" out of its translations. It kept its language.', 'No translations were left, so the group ended.' ), $done['summary'] );
	}

	public function test_menus_unlink_prints_the_summary_in_both_modes(): void {
		$this->add_edition( 'de', 'German' );
		$menu = (int) wp_create_nav_menu( 'Main menu' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-url'    => 'https://example.org/',
				'menu-item-title'  => 'Home',
				'menu-item-status' => 'publish',
			)
		);
		$version = (int) ( new MenuVersionService() )->translate( Actor::command_line(), $menu, 'de' )['menu']['id'];
		wp_update_term( $version, 'nav_menu', array( 'name' => 'Hauptmenü' ) );
		$this->assertInstanceOf( WP_Term::class, get_term( $version, 'nav_menu' ) );

		$dry = $this->run_command(
			static fn () => ( new MenusCommand() )->unlink(
				array( (string) $menu ),
				array(
					'edition' => 'de',
					'dry-run' => true,
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'Unlink "Hauptmenü" from "Main menu". German pages then show "Main menu" with its links mapped, and "Hauptmenü" stays as an ordinary menu.' ), $dry['summary'] );

		$done = $this->run_command( static fn () => ( new MenusCommand() )->unlink( array( (string) $menu ), array( 'edition' => 'de' ) ) );
		$this->assertFalse( $done['dry_run'] );
		$this->assertSame( array( 'Unlinked "Hauptmenü" from "Main menu". German pages now show "Main menu" with its links mapped, and "Hauptmenü" stays as an ordinary menu.' ), $done['summary'] );
	}

	public function test_sources_unspar_disconnect_prints_the_summary_in_both_modes(): void {
		$this->connect_by_oauth();

		$dry = $this->run_command( static fn () => ( new SourcesCommand() )->unspar( array( 'disconnect' ), array( 'dry-run' => true ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'End the UnSpar connection in UnSpar and forget it on this site. Translations already in the site stay.' ), $dry['summary'] );
		$this->assertNotNull( $this->stored(), 'A dry run changes nothing.' );

		$done = $this->run_command( static fn () => ( new SourcesCommand() )->unspar( array( 'disconnect' ), array() ) );
		$this->assertFalse( $done['dry_run'] );
		$this->assertSame( array( 'Ended the UnSpar connection in UnSpar and forgot it on this site. Translations already in the site stay.' ), $done['summary'] );
		$this->assertNull( $this->stored() );

		$again = $this->run_command( static fn () => ( new SourcesCommand() )->unspar( array( 'disconnect' ), array() ) );
		$this->assertSame( array( 'UnSpar was not connected, so nothing was disconnected.' ), $again['summary'] );
	}

	/**
	 * Run a command and read the JSON it printed.
	 *
	 * @param callable $command Command.
	 * @return array<string,mixed>
	 */
	private function run_command( callable $command ): array {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return $data;
	}
}
