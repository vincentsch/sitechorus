<?php
/**
 * The switcher as a classic menu item.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Switcher\VisitorTexts;
use SiteChorus\Tests\Integration\Seo\SearchEngineTestCase;

final class MenuItemTest extends SearchEngineTestCase {

	private int $menu;

	private int $item;

	public function set_up(): void {
		parent::set_up();

		register_nav_menus( array( 'primary' => 'Primary' ) );
		$this->menu = (int) wp_create_nav_menu( 'Primary' );
		wp_update_nav_menu_item(
			$this->menu,
			0,
			array(
				'menu-item-object-id' => $this->ids['about'],
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		$this->item = (int) wp_update_nav_menu_item(
			$this->menu,
			0,
			array(
				'menu-item-type'   => MenuItem::TYPE,
				'menu-item-object' => MenuItem::TYPE,
				'menu-item-title'  => 'Language switcher',
				'menu-item-status' => 'publish',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $this->menu ) );
	}

	public function tear_down(): void {
		wp_dequeue_style( Assets::STYLE );
		delete_option( VisitorTexts::OPTION );
		VisitorTexts::forget();

		parent::tear_down();
	}

	public function test_a_new_item_gets_the_default_options(): void {
		$this->assertSame( MenuItem::TYPE, get_post_meta( $this->item, '_menu_item_type', true ) );
		$this->assertSame( 'list', MenuItem::options( $this->item )->layout );
		$this->assertSame( array( 'layout', 'names', 'flags', 'current', 'missing' ), array_keys( get_post_meta( $this->item, MenuItem::META, true ) ) );
	}

	public function test_an_item_added_from_the_menus_screen_becomes_a_switcher(): void {
		$added = (int) wp_update_nav_menu_item(
			$this->menu,
			0,
			array(
				'menu-item-type'      => 'custom',
				'menu-item-object-id' => -1,
				'menu-item-title'     => 'Language switcher',
				'menu-item-url'       => MenuItem::PLACEHOLDER_URL,
				'menu-item-status'    => 'publish',
			)
		);

		$this->assertSame( MenuItem::TYPE, get_post_meta( $added, '_menu_item_type', true ) );
		$this->assertSame( '', get_post_meta( $added, '_menu_item_url', true ) );

		$item = wp_setup_nav_menu_item( get_post( $added ) );
		$this->assertSame( 'Language switcher', $item->type_label );
	}

	public function test_list_expands_into_one_menu_item_per_language_with_polylang_classes(): void {
		$this->visit( home_url( '/de/ueber-uns/' ) );

		$html = $this->menu_html();

		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $this->item . '-en" class="[^"]*sitechorus-switcher__item lang-item lang-item-en[^"]*"><a href="' . preg_quote( get_permalink( $this->ids['about'] ), '#' ) . '" hreflang="en" lang="en">English</a></li>#', $html );
		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $this->item . '-de" class="[^"]*lang-item-de current-lang[^"]*"><a lang="de" aria-current="true">German</a></li>#', $html );
		$this->assertStringNotContainsString( '<nav class="sitechorus-switcher', $html, 'The menu\'s own wrapper is used.' );
		$this->assertStringNotContainsString( 'lang-item-fr', $html );
		$this->assertTrue( wp_style_is( Assets::STYLE ) );
		$this->assertFalse( wp_script_is( Assets::DROPDOWN ), 'The theme opens submenus; the switcher\'s own script is not used in menus.' );
	}

	public function test_dropdown_becomes_a_parent_item_with_the_languages_as_children(): void {
		update_post_meta( $this->item, MenuItem::META, array( 'layout' => 'dropdown' ) );
		$this->visit( home_url( '/de/ueber-uns/' ) );

		$html = $this->menu_html();

		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $this->item . '" class="[^"]*lang-item-de current-lang[^"]*menu-item-has-children[^"]*"><a href="[^"]*/de/ueber-uns/" lang="de">German</a>\s*<ul class="sub-menu">#', $html );
		$this->assertMatchesRegularExpression( '#<ul class="sub-menu">.*<li id="menu-item-' . $this->item . '-en" class="[^"]*lang-item-en[^"]*"><a href="[^"]*/about/" hreflang="en" lang="en">English</a></li>.*<li id="menu-item-' . $this->item . '-de" class="[^"]*current-lang[^"]*"><a lang="de" aria-current="true">German</a></li>\s*</ul>#s', $html );
	}

	public function test_a_menu_version_keeps_the_switcher_with_its_options(): void {
		update_post_meta(
			$this->item,
			MenuItem::META,
			array(
				'layout' => 'dropdown',
				'flags'  => 'on',
			)
		);

		$version = ( new MenuVersionService() )->translate( Actor::system(), $this->menu, 'de' );
		$items   = wp_get_nav_menu_items( (int) $version['menu']['id'] );
		$copied  = array_values( array_filter( $items, array( MenuItem::class, 'is_switcher' ) ) );

		$this->assertCount( 1, $copied );
		$this->assertSame( 'dropdown', MenuItem::options( (int) $copied[0]->ID )->layout );
		$this->assertSame( 'on', MenuItem::options( (int) $copied[0]->ID )->flags );
	}

	/**
	 * The primary menu as the theme would render it.
	 *
	 * @return string
	 */
	private function menu_html(): string {
		return (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'container'      => false,
				'fallback_cb'    => false,
			)
		);
	}
}
