<?php
/**
 * Classic menus on the pages of each edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Menus;

use SiteChorus\Menus\MenuVersions;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Nav_Menu_Widget;

final class MenuRenderingTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();

		register_nav_menus( array( 'primary' => 'Primary' ) );
	}

	public function tear_down(): void {
		unregister_nav_menu( 'primary' );
		remove_theme_mod( 'nav_menu_locations' );

		parent::tear_down();
	}

	/**
	 * A menu item.
	 *
	 * @param int                 $menu   Menu ID.
	 * @param int                 $post   Linked post ID, or 0 for a custom link.
	 * @param array<string,mixed> $args   More item fields.
	 * @return int
	 */
	private function item( int $menu, int $post, array $args = array() ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			$args + ( $post > 0 ? array(
				'menu-item-object-id' => $post,
				'menu-item-object'    => get_post_type( $post ),
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			) : array(
				'menu-item-type'   => 'custom',
				'menu-item-url'    => 'https://example.com/shop/',
				'menu-item-title'  => 'Shop',
				'menu-item-status' => 'publish',
			) )
		);

		$this->assertIsInt( $item );

		return $item;
	}

	/**
	 * A page in an edition.
	 *
	 * @param string $edition Edition ID.
	 * @param string $title   Title.
	 * @param string $status  Status.
	 * @return int
	 */
	private function page( string $edition, string $title, string $status = 'publish' ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => $status,
			)
		);
	}

	/**
	 * The menu at the primary location as WordPress renders it.
	 *
	 * @return string
	 */
	private function primary(): string {
		return (string) wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'echo'           => false,
				'fallback_cb'    => false,
			)
		);
	}

	/**
	 * Every link of rendered menu markup: address => label.
	 *
	 * @param string $html Markup.
	 * @return array<string,string>
	 */
	private static function links( string $html ): array {
		preg_match_all( '#<a[^>]*href="([^"]*)"[^>]*>(.*?)</a>#s', $html, $matches, PREG_SET_ORDER );

		$links = array();
		foreach ( $matches as $match ) {
			$links[ html_entity_decode( $match[1] ) ] = trim( wp_strip_all_tags( $match[2] ) );
		}

		return $links;
	}

	/**
	 * IDs of the rendered items, in order, with their parent: item ID => parent item ID.
	 *
	 * @param string $location Theme location.
	 * @return array<int,int>
	 */
	private function tree( string $location = 'primary' ): array {
		$locations = get_nav_menu_locations();
		$items     = wp_get_nav_menu_items( $locations[ $location ] );
		$tree      = array();

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$tree[ (int) $item->db_id ] = (int) $item->menu_item_parent;
		}

		return $tree;
	}

	public function test_german_pages_show_the_german_version_and_the_main_menu_keeps_its_items(): void {
		$this->add_german();
		$about = $this->page( 'en', 'About' );
		$ueber = $this->page( 'de', 'Über uns' );
		$this->link( 'post', $about, $ueber );
		$main   = (int) wp_create_nav_menu( 'Main menu' );
		$item   = $this->item( $main, $about );
		$custom = $this->item( $main, 0 );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		$version = ( new MenuVersionService() )->translate( Actor::system(), $main, 'de' )['menu']['id'];

		$this->visit( 'http://example.org/' );
		$english = $this->primary();
		$this->assertSame(
			array(
				get_permalink( $about )     => 'About',
				'https://example.com/shop/' => 'Shop',
			),
			self::links( $english )
		);
		$this->assertStringContainsString( 'menu-item-' . $item, $english, 'The main menu keeps its item IDs.' );

		$this->visit( 'http://example.org/de/' );
		$german = $this->primary();
		$this->assertSame(
			array(
				'http://example.org/de/uber-uns/' => 'Über uns',
				'https://example.com/shop/'       => 'Shop',
			),
			self::links( $german )
		);
		$this->assertStringNotContainsString( 'menu-item-' . $item . '"', $german, 'The version keeps its own item IDs.' );
		$this->assertStringNotContainsString( 'menu-item-' . $custom . '"', $german );
		$this->assertSame( $version, wp_get_nav_menu_object( $main )->term_id );

		// The Navigation Menu widget names the main menu; German pages show the version.
		ob_start();
		the_widget( WP_Nav_Menu_Widget::class, array( 'nav_menu' => $main ) );
		$widget = (string) ob_get_clean();
		$this->assertSame( self::links( $german ), self::links( $widget ) );
	}

	public function test_a_menu_without_a_version_links_to_visible_translations_and_falls_back_to_originals(): void {
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );
		$about   = $this->page( 'en', 'About' );
		$ueber   = $this->page( 'de', 'Über uns' );
		$pricing = $this->page( 'en', 'Pricing' );
		$preise  = $this->page( 'de', 'Preise', 'draft' );
		$english = $this->page( 'en', 'Only in English' );
		$this->link( 'post', $about, $ueber );
		$this->link( 'post', $pricing, $preise );
		$main       = (int) wp_create_nav_menu( 'Main menu' );
		$about_item = $this->item( $main, $about );
		$this->item( $main, $pricing );
		$this->item( $main, $english, array( 'menu-item-title' => 'Our story' ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		$this->visit( 'http://example.org/de/' );
		$html = $this->primary();

		$this->assertSame(
			array(
				get_permalink( $ueber )   => 'Über uns',
				get_permalink( $pricing ) => 'Pricing',
				get_permalink( $english ) => 'Our story',
			),
			self::links( $html ),
			'The German page, the English original of a German draft, and a custom title kept.'
		);
		$this->assertStringContainsString( 'menu-item-' . $about_item, $html, 'The main menu keeps its item IDs.' );
		$this->assertStringNotContainsString( 'Preise', $html, 'A German draft is never linked.' );
	}

	public function test_under_hide_untranslated_items_are_left_out_and_their_children_move_up_in_order(): void {
		$this->add_german();
		$home     = $this->page( 'en', 'Home' );
		$start    = $this->page( 'de', 'Start' );
		$services = $this->page( 'en', 'Services' );
		$design   = $this->page( 'en', 'Design' );
		$gestalt  = $this->page( 'de', 'Gestaltung' );
		$hosting  = $this->page( 'en', 'Hosting' );
		$betrieb  = $this->page( 'de', 'Betrieb' );
		$contact  = $this->page( 'en', 'Contact' );
		$kontakt  = $this->page( 'de', 'Kontakt' );
		$this->link( 'post', $home, $start );
		$this->link( 'post', $design, $gestalt );
		$this->link( 'post', $hosting, $betrieb );
		$this->link( 'post', $contact, $kontakt );

		$main         = (int) wp_create_nav_menu( 'Main menu' );
		$home_item    = $this->item( $main, $home );
		$service_item = $this->item( $main, $services, array( 'menu-item-parent-id' => $home_item ) );
		$design_item  = $this->item( $main, $design, array( 'menu-item-parent-id' => $service_item ) );
		$hosting_item = $this->item( $main, $hosting, array( 'menu-item-parent-id' => $service_item ) );
		$contact_item = $this->item( $main, $contact, array( 'menu-item-parent-id' => $home_item ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		$this->visit( 'http://example.org/de/' );

		$this->assertSame(
			array(
				$home_item    => 0,
				$design_item  => $home_item,
				$hosting_item => $home_item,
				$contact_item => $home_item,
			),
			$this->tree(),
			'The untranslated parent is left out; its children hang from its parent, in their order.'
		);
		$this->assertSame(
			array( 'Start', 'Gestaltung', 'Betrieb', 'Kontakt' ),
			array_values( self::links( $this->primary() ) )
		);

		$this->visit( 'http://example.org/' );
		$this->assertSame(
			array(
				$home_item    => 0,
				$service_item => $home_item,
				$design_item  => $service_item,
				$hosting_item => $service_item,
				$contact_item => $home_item,
			),
			$this->tree(),
			'English pages show the menu as it is.'
		);
	}

	public function test_a_left_out_top_level_item_hands_its_children_to_the_top_level(): void {
		$this->add_german();
		$services = $this->page( 'en', 'Services' );
		$design   = $this->page( 'en', 'Design' );
		$gestalt  = $this->page( 'de', 'Gestaltung' );
		$this->link( 'post', $design, $gestalt );

		$main         = (int) wp_create_nav_menu( 'Main menu' );
		$service_item = $this->item( $main, $services );
		$design_item  = $this->item( $main, $design, array( 'menu-item-parent-id' => $service_item ) );
		$custom       = $this->item( $main, 0, array( 'menu-item-parent-id' => $service_item ) );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		$this->visit( 'http://example.org/de/' );

		$this->assertSame(
			array(
				$design_item => 0,
				$custom      => 0,
			),
			$this->tree()
		);
	}

	public function test_a_version_with_a_draft_falls_back_or_leaves_the_item_out(): void {
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );
		$about = $this->page( 'en', 'About' );
		$draft = $this->page( 'de', 'Über uns (Entwurf)', 'draft' );
		$this->link( 'post', $about, $draft );
		$main = (int) wp_create_nav_menu( 'Main menu' );
		$this->item( $main, $about );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		( new MenuVersionService() )->translate( Actor::system(), $main, 'de' );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( get_permalink( $about ) => 'About' ), self::links( $this->primary() ), 'The version points to the draft; visitors get the English original.' );

		( new \SiteChorus\Editions\EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => 'hide' ) );
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array(), self::links( $this->primary() ), 'Under hide the item is left out.' );
	}

	public function test_deleting_menus_removes_their_links(): void {
		$this->add_german();
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );
		$main = (int) wp_create_nav_menu( 'Main menu' );
		$this->item( $main, 0 );
		$service  = new MenuVersionService();
		$german   = (int) $service->translate( Actor::system(), $main, 'de' )['menu']['id'];
		$french   = (int) $service->translate( Actor::system(), $main, 'fr' )['menu']['id'];
		$versions = new MenuVersions();

		$this->assertSame(
			array(
				'de' => $german,
				'fr' => $french,
			),
			$versions->versions( $main )
		);

		wp_delete_nav_menu( $german );
		$this->assertSame( array( 'fr' => $french ), $versions->versions( $main ) );

		wp_delete_nav_menu( $main );
		$this->assertNull( $versions->of( $french ), 'The French menu stays as an ordinary menu.' );
		$this->assertInstanceOf( \WP_Term::class, get_term( $french, 'nav_menu' ) );
	}

	public function test_one_query_per_menu_then_none(): void {
		$this->add_german();
		$about = $this->page( 'en', 'About' );
		$ueber = $this->page( 'de', 'Über uns' );
		$team  = $this->page( 'en', 'Team' );
		$this->link( 'post', $about, $ueber );
		$main = (int) wp_create_nav_menu( 'Main menu' );
		$this->item( $main, $about );
		$this->item( $main, $team );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		// English pages: WordPress's own queries and the one for the editions of the menu's posts.
		$this->visit( 'http://example.org/' );
		$english = $this->queries_of_primary();
		$again   = $this->queries_of_primary();

		$this->visit( 'http://example.org/de/' );
		$this->assertLessThanOrEqual( $english, $this->queries_of_primary(), 'German pages ask no more than English ones: one query replaces the one for the editions of the menu\'s posts.' );
		$this->assertLessThanOrEqual( $again, $this->queries_of_primary(), 'A menu shown again asks nothing more than WordPress does.' );
	}

	/**
	 * Queries made while the primary menu renders.
	 *
	 * @return int
	 */
	private function queries_of_primary(): int {
		global $wpdb;

		$before = $wpdb->num_queries;
		$this->primary();

		return $wpdb->num_queries - $before;
	}

	public function test_a_site_with_one_language_is_left_alone(): void {
		$about = $this->page( 'en', 'About' );
		$main  = (int) wp_create_nav_menu( 'Main menu' );
		$this->item( $main, $about );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $main ) );

		$this->visit( 'http://example.org/' );

		$this->assertSame( array( get_permalink( $about ) => 'About' ), self::links( $this->primary() ) );
		$this->assertSame( array(), get_term_meta( $main ) );
	}
}
