<?php
/**
 * `wp sitechorus menus` and `wp sitechorus site-texts` give the API's results.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\MenusCommand;
use SiteChorus\Cli\SiteTextsCommand;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;

final class MenusAndSiteTextsCommandTest extends EditionsTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function test_site_texts_are_given_as_key_and_text_and_an_empty_text_removes_one(): void {
		$this->assertSame(
			array(
				'blogdescription' => 'Gemüse = Glück',
				'blogname'        => null,
			),
			SiteTextsCommand::texts( array( 'blogdescription=Gemüse = Glück', 'blogname=' ) )
		);

		$this->add_edition( 'de', 'German' );
		$report = ( new SiteTextsService() )->update( Actor::command_line(), 'de', array( 'texts' => SiteTextsCommand::texts( array( 'blogname=Birkengarten' ) ) ), true );
		$this->assertSame( array( 'Change the Site title in German.' ), $report['summary'] );
	}

	public function test_a_text_without_an_equals_sign_is_refused(): void {
		try {
			SiteTextsCommand::texts( array( 'blogname' ) );
			$this->fail( 'A text without "=" must be refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_parameter', $error->error_code );
		}
	}

	public function test_the_menu_table_shows_versions_per_language(): void {
		$this->add_edition( 'de', 'German' );
		$menu = (int) wp_create_nav_menu( 'Main menu' );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-url'    => 'https://example.com/',
				'menu-item-title'  => 'Home',
				'menu-item-status' => 'publish',
			)
		);

		$service = new MenuVersionService();
		$version = (int) $service->translate( Actor::command_line(), $menu, 'de' )['menu']['id'];
		$rows    = MenusCommand::rows( $service->all( Actor::command_line() )['menus'] );

		$this->assertSame( 'de: ' . $version, $rows[0]['versions'] );
		$this->assertSame( (string) $menu, $rows[1]['of'] );
		$this->assertSame( 'de', $rows[1]['edition'] );
		$this->assertSame( '', $rows[0]['untranslated'], 'A main menu has no texts of another menu.' );
		$this->assertSame( '1', $rows[1]['untranslated'], 'The version still has the main menu\'s label.' );
	}

	public function test_menus_translate_prints_the_texts_still_the_same_as_in_the_main_menu(): void {
		$this->add_edition( 'de', 'German' );
		$menu = (int) wp_create_nav_menu( 'Main menu' );
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'       => 'custom',
				'menu-item-url'        => 'https://example.com/',
				'menu-item-title'      => 'Home',
				'menu-item-attr-title' => 'Back to the start',
				'menu-item-status'     => 'publish',
			)
		);
		$this->assertIsInt( $item );

		$dry = $this->run_command(
			static fn () => ( new MenusCommand() )->translate(
				array( (string) $menu ),
				array(
					'edition' => 'de',
					'dry-run' => true,
				)
			)
		);

		$this->assertSame( 1, $dry['schema_version'] );
		$this->assertSame(
			array(
				array(
					'item'  => $item,
					'field' => 'title',
					'text'  => 'Home',
				),
				array(
					'item'  => $item,
					'field' => 'attr_title',
					'text'  => 'Back to the start',
				),
			),
			$dry['items']['untranslated']
		);
		$this->assertSame( '2 texts are the same as in "Main menu": "Home" and the title attribute of "Home".', end( $dry['summary'] ) );

		$done    = $this->run_command( static fn () => ( new MenusCommand() )->translate( array( (string) $menu ), array( 'edition' => 'de' ) ) );
		$version = (int) $done['menu']['id'];
		$copy    = (int) wp_get_nav_menu_items( $version )[0]->ID;

		$this->assertSame( array( $copy, $copy ), array_column( $done['items']['untranslated'], 'item' ) );
		$this->assertSame(
			array(
				'method' => 'PUT',
				'path'   => '/menus/' . $menu . '/texts/de',
			),
			$done['next_step']['api']
		);

		$list = $this->run_command( static fn () => ( new MenusCommand() )->list_( array(), array() ) );
		$this->assertSame( array( null, 2 ), array_map( static fn ( array $listed ): ?int => is_array( $listed['untranslated'] ) ? count( $listed['untranslated'] ) : null, $list['menus'] ) );

		// The help names WordPress's own command for setting them.
		foreach ( array( 'translate', 'list_' ) as $command ) {
			$this->assertStringContainsString( '`wp menu item update <item id> --title=<label>`', (string) ( new \ReflectionMethod( MenusCommand::class, $command ) )->getDocComment(), $command );
		}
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
