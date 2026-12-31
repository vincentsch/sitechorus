<?php
/**
 * `GET /menus`, `POST /menus/{id}/translations`, `DELETE /menus/{id}/translations/{edition}`
 * and `PUT /menus/{id}/texts/{edition}`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Compat\Polylang\Layer as PolylangLayer;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Tests\Support\ApiTestCase;

final class MenusApiTest extends ApiTestCase {

	private int $admin;

	private int $menu;

	/**
	 * Fixture IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German', true, array( 'native_name' => 'Deutsch' ) );
		$this->add_edition( 'fr', 'French', false );
		$this->admin = $this->admin();

		register_nav_menus( array( 'primary' => 'Primary' ) );

		$this->ids['home']    = $this->page( 'en', 'Home' );
		$this->ids['start']   = $this->page( 'de', 'Start' );
		$this->ids['pricing'] = $this->page( 'en', 'Pricing' );
		$this->ids['plans']   = $this->page( 'en', 'Plans' );
		$this->ids['tarife']  = $this->page( 'de', 'Tarife', 'draft' );
		$this->ids['garden']  = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Garden',
			)
		);
		$this->ids['garten']  = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Garten',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $this->ids['garten'] ), 'de' );
		$this->link( 'post', $this->ids['home'], $this->ids['start'] );
		$this->link( 'post', $this->ids['plans'], $this->ids['tarife'] );
		$this->link( 'term', $this->ids['garden'], $this->ids['garten'] );

		$this->menu                = (int) wp_create_nav_menu( 'Main menu' );
		$this->ids['home_item']    = $this->item( array( 'menu-item-object-id' => $this->ids['home'] ) );
		$this->ids['pricing_item'] = $this->item( array( 'menu-item-object-id' => $this->ids['pricing'] ) );
		$this->ids['plans_item']   = $this->item(
			array(
				'menu-item-object-id' => $this->ids['plans'],
				'menu-item-parent-id' => $this->ids['pricing_item'],
				'menu-item-title'     => 'Our plans',
			)
		);
		$this->ids['garden_item']  = $this->item(
			array(
				'menu-item-object-id' => $this->ids['garden'],
				'menu-item-object'    => 'category',
				'menu-item-type'      => 'taxonomy',
			)
		);
		$this->ids['shop_item']    = $this->item(
			array(
				'menu-item-type'  => 'custom',
				'menu-item-url'   => 'https://example.com/shop/',
				'menu-item-title' => 'Shop',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $this->menu ) );

		add_role( 'sitechorus_test_menu_translator', 'Translator', get_role( 'author' )->capabilities + array( Capabilities::TRANSLATE => true ) );
	}

	public function tear_down(): void {
		remove_role( 'sitechorus_test_menu_translator' );
		unregister_nav_menu( 'primary' );
		remove_theme_mod( 'nav_menu_locations' );

		parent::tear_down();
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
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => $status,
			)
		);

		if ( 'en' !== $edition ) {
			( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $id ), $edition );
		}

		return $id;
	}

	/**
	 * Link objects.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    ...$ids Object IDs.
	 */
	private function link( string $kind, int ...$ids ): void {
		( new TranslationGroups() )->link( Actor::system(), $kind, array_map( static fn ( int $id ): array => array( 'id' => $id ), $ids ) );
	}

	/**
	 * An item of the main menu, a page by default.
	 *
	 * @param array<string,mixed> $args Item fields.
	 * @return int
	 */
	private function item( array $args ): int {
		$item = wp_update_nav_menu_item(
			$this->menu,
			0,
			$args + array(
				'menu-item-object' => 'page',
				'menu-item-type'   => 'post_type',
				'menu-item-status' => 'publish',
			)
		);
		$this->assertIsInt( $item );

		return $item;
	}

	/**
	 * Make the German version.
	 *
	 * @param array<string,mixed> $query Query.
	 * @return \WP_REST_Response
	 */
	private function translate( array $query = array() ): \WP_REST_Response {
		return $this->api( 'POST', '/menus/' . $this->menu . '/translations', $query, array( 'edition' => 'de' ) );
	}

	/**
	 * Set texts of the German version.
	 *
	 * @param array<string,mixed>  $body    Body.
	 * @param array<string,mixed>  $query   Query.
	 * @param array<string,string> $headers Headers.
	 * @param int|null             $id      The menu the request names, the main menu by default.
	 * @return \WP_REST_Response
	 */
	private function set_texts( array $body, array $query = array(), array $headers = array(), ?int $id = null ): \WP_REST_Response {
		return $this->api( 'PUT', '/menus/' . ( $id ?? $this->menu ) . '/texts/de', $query, $body, $headers );
	}

	/**
	 * The version's items by the name of the main menu's item each was
	 * copied from: in the same order, without the item left off.
	 *
	 * @param int $version Version menu ID.
	 * @return array<string,int>
	 */
	private function copies( int $version ): array {
		$names  = array_flip( array_filter( $this->ids, static fn ( string $name ): bool => str_ends_with( $name, '_item' ), ARRAY_FILTER_USE_KEY ) );
		$copied = array();

		foreach ( wp_get_nav_menu_items( $this->menu ) as $item ) {
			$name = $names[ (int) $item->ID ] ?? null;

			if ( null !== $name && 'pricing_item' !== $name ) {
				$copied[] = $name;
			}
		}

		$items = array_map( static fn ( $item ): int => (int) $item->ID, wp_get_nav_menu_items( $version ) );
		$this->assertCount( count( $copied ), $items );

		return array_combine( $copied, $items );
	}

	/**
	 * Untranslated texts as `[ item, field, text ]`.
	 *
	 * @param array<int,array<string,mixed>> $texts Texts as the API lists them.
	 * @return list<array{0:mixed,1:mixed,2:mixed}>
	 */
	private function texts( array $texts ): array {
		return array_map( static fn ( array $text ): array => array( $text['item'], $text['field'], $text['text'] ), array_values( $texts ) );
	}

	/**
	 * A menu item's stored fields.
	 *
	 * @param int $item Menu item ID.
	 * @return array<string,mixed>
	 */
	private function fields( int $item ): array {
		clean_post_cache( $item );
		$post = get_post( $item );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return array(
			'title'       => $post->post_title,
			'description' => $post->post_content,
			'attr_title'  => $post->post_excerpt,
			'type'        => get_post_meta( $item, '_menu_item_type', true ),
			'object'      => get_post_meta( $item, '_menu_item_object', true ),
			'object_id'   => (int) get_post_meta( $item, '_menu_item_object_id', true ),
			'url'         => get_post_meta( $item, '_menu_item_url', true ),
			'target'      => get_post_meta( $item, '_menu_item_target', true ),
			'classes'     => get_post_meta( $item, '_menu_item_classes', true ),
			'xfn'         => get_post_meta( $item, '_menu_item_xfn', true ),
			'parent'      => (int) get_post_meta( $item, '_menu_item_menu_item_parent', true ),
			'position'    => (int) $post->menu_order,
			'status'      => $post->post_status,
			'menus'       => wp_get_object_terms( $item, 'nav_menu', array( 'fields' => 'ids' ) ),
		);
	}

	/**
	 * Add a custom link with texts of its own, a language switcher and a
	 * switcher link from Polylang to the main menu.
	 */
	private function add_texts_and_switchers(): void {
		$this->ids['help_item']     = $this->item(
			array(
				'menu-item-type'        => 'custom',
				'menu-item-url'         => 'https://example.com/help/',
				'menu-item-title'       => 'Help',
				'menu-item-description' => 'Answers to common questions',
				'menu-item-attr-title'  => 'Help and contact',
			)
		);
		$this->ids['switcher_item'] = $this->item(
			array(
				'menu-item-type'   => MenuItem::TYPE,
				'menu-item-object' => MenuItem::TYPE,
				'menu-item-title'  => 'Language switcher',
			)
		);
		$this->ids['polylang_item'] = $this->item(
			array(
				'menu-item-type'  => 'custom',
				'menu-item-url'   => MenuItem::POLYLANG_URL,
				'menu-item-title' => 'Languages',
			)
		);
	}

	/**
	 * Add a custom link under "Shop" with a target, classes and a
	 * relationship to the main menu.
	 */
	private function add_link_under_shop(): void {
		$this->ids['visit_item'] = $this->item(
			array(
				'menu-item-type'        => 'custom',
				'menu-item-url'         => 'https://example.com/visit/',
				'menu-item-title'       => 'Book a visit',
				'menu-item-description' => 'Come and see the garden',
				'menu-item-attr-title'  => 'Opens the booking page',
				'menu-item-target'      => '_blank',
				'menu-item-classes'     => 'menu-cta highlight',
				'menu-item-xfn'         => 'nofollow',
				'menu-item-parent-id'   => $this->ids['shop_item'],
			)
		);
	}

	public function test_making_a_version_maps_items_leaves_off_untranslated_ones_and_moves_their_children(): void {
		$this->login_with_application_password( $this->admin );

		$response = $this->translate();
		$data     = $this->data( $response );
		$version  = (int) $data['menu']['id'];
		$copies   = $this->copies( $version );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'action'    => 'translate_menu',
				'dry_run'   => false,
				'changed'   => true,
				'menu'      => array(
					'id'      => $version,
					'name'    => 'Main menu (Deutsch)',
					'edition' => 'de',
					'of'      => $this->menu,
				),
				'items'     => array(
					'copied'       => 4,
					'mapped'       => 3,
					'custom'       => 1,
					'left_off'     => array(
						array(
							'item'           => $this->ids['pricing_item'],
							'object'         => array(
								'kind' => 'post',
								'id'   => $this->ids['pricing'],
							),
							'title'          => 'Pricing',
							'children_moved' => 1,
						),
					),
					'untranslated' => array(
						array(
							'item'  => $copies['plans_item'],
							'field' => 'title',
							'text'  => 'Our plans',
						),
						array(
							'item'  => $copies['shop_item'],
							'field' => 'title',
							'text'  => 'Shop',
						),
					),
				),
				'next_step' => array(
					'text' => '2 texts of "Main menu (Deutsch)" are still the same as in "Main menu". Change them under Appearance → Menus if they need a version in German, or with the command (one --set per text), replacing <text> with the German text.',
					'cli'  => 'sitechorus menus texts set ' . $this->menu . ' --edition de --set ' . $copies['plans_item'] . '.title=<text>',
					'api'  => array(
						'method' => 'PUT',
						'path'   => '/menus/' . $this->menu . '/texts/de',
					),
				),
			),
			$data,
			'The page items without a label of their own are not listed: WordPress stored a single space as their description.'
		);
		$this->assertSame( ' ', get_post( $copies['home_item'] )->post_content );

		$items = wp_get_nav_menu_items( $version );
		$this->assertSame(
			array(
				array( 'post_type', $this->ids['start'], 0, '' ),
				array( 'post_type', $this->ids['tarife'], 0, 'Our plans' ),
				array( 'taxonomy', $this->ids['garten'], 0, '' ),
				array( 'custom', 0, 0, 'Shop' ),
			),
			array_map( static fn ( $item ): array => array( $item->type, 'custom' === $item->type ? 0 : (int) $item->object_id, (int) $item->menu_item_parent, $item->post_title ), $items ),
			'Drafts are linked so they can be published later; the moved child is at the top level; custom titles stay.'
		);
		$this->assertSame( 'https://example.com/shop/', $items[3]->url );
		$this->assertSame( 5, count( wp_get_nav_menu_items( $this->menu ) ), 'The main menu is untouched.' );
		$this->assertSame( array( 'de' => $version ), ( new MenuVersions() )->versions( $this->menu ) );
		$this->assertSame( 'menu_translated', ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['action'] );
	}

	public function test_the_list_shows_locations_editions_and_versions(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$copies  = $this->copies( $version );

		$this->assertSame(
			array(
				'menus' => array(
					array(
						'id'           => $this->menu,
						'name'         => 'Main menu',
						'items'        => 5,
						'locations'    => array( 'primary' ),
						'edition'      => 'en',
						'of'           => null,
						'versions'     => array(
							'de' => $version,
							'fr' => null,
						),
						'untranslated' => null,
					),
					array(
						'id'           => $version,
						'name'         => 'Main menu (Deutsch)',
						'items'        => 4,
						'locations'    => array(),
						'edition'      => 'de',
						'of'           => $this->menu,
						'versions'     => null,
						'untranslated' => array(
							array(
								'item'  => $copies['plans_item'],
								'field' => 'title',
								'text'  => 'Our plans',
							),
							array(
								'item'  => $copies['shop_item'],
								'field' => 'title',
								'text'  => 'Shop',
							),
						),
					),
				),
			),
			$this->data( $this->api( 'GET', '/menus' ) )
		);
	}

	public function test_a_dry_run_reports_the_same_and_creates_nothing(): void {
		$this->login_with_application_password( $this->admin );
		$terms = wp_count_terms( array( 'taxonomy' => 'nav_menu' ) );

		$response = $this->translate( array( 'dry_run' => true ) );
		$data     = $this->data( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['dry_run'] );
		$this->assertNull( $data['menu']['id'] );
		$this->assertSame( 1, count( $data['items']['left_off'] ) );
		$this->assertSame( array( 'Make the German version of "Main menu" with 4 items.', 'Leave out "Pricing": it has no German version yet.', '2 texts are the same as in "Main menu": "Our plans" and "Shop".' ), $data['summary'] );
		$this->assertSame( array( array( $this->ids['plans_item'], 'title', 'Our plans' ), array( $this->ids['shop_item'], 'title', 'Shop' ) ), $this->texts( $data['items']['untranslated'] ), 'The items the texts come from.' );
		$this->assertSame( $terms, wp_count_terms( array( 'taxonomy' => 'nav_menu' ) ) );
		$this->assertSame( array(), ( new MenuVersions() )->versions( $this->menu ) );
	}

	public function test_items_left_off_are_named_as_plain_text(): void {
		$this->login_with_application_password( $this->admin );

		// Menus show a page's title with curly quotes and entities, and WordPress stores "&" in a term name as "&amp;".
		wp_update_post(
			array(
				'ID'         => $this->ids['pricing'],
				'post_title' => 'It\'s a "notebook" & more',
			)
		);
		$tips = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Tips & Tricks',
			)
		);
		$this->item(
			array(
				'menu-item-object-id' => $tips,
				'menu-item-object'    => 'category',
				'menu-item-type'      => 'taxonomy',
			)
		);
		$this->assertSame( 'Tips &amp; Tricks', get_term( $tips )->name );

		$titles = array( 'It\'s a "notebook" & more', 'Tips & Tricks' );
		$dry    = $this->data( $this->translate( array( 'dry_run' => true ) ) );
		$this->assertSame( $titles, array_column( $dry['items']['left_off'], 'title' ) );
		$this->assertContains( 'Leave out "It\'s a "notebook" & more": it has no German version yet.', $dry['summary'] );
		$this->assertContains( 'Leave out "Tips & Tricks": it has no German version yet.', $dry['summary'] );

		$made = $this->data( $this->translate() );
		$this->assertSame( $titles, array_column( $made['items']['left_off'], 'title' ) );
		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'menu_translated', $entry['action'] );
		$this->assertSame( $titles, array_column( $entry['details']['left_off'], 'title' ), 'Activity keeps them as the answer names them.' );
	}

	public function test_a_second_version_in_the_same_edition_is_refused_with_a_next_step(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];

		$error = $this->assert_error( $this->translate(), 409, 'sitechorus_menu_version_exists' );

		$this->assertSame( $version, $error['data']['details']['menu'] );
		$this->assertSame(
			array(
				'method' => 'DELETE',
				'path'   => '/menus/' . $this->menu . '/translations/de',
			),
			$error['data']['next_step']['api']
		);
		$this->assertStringContainsString( (string) $version, $error['data']['next_step']['text'] );
	}

	public function test_unlinking_keeps_both_menus(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];

		$dry  = $this->data( $this->api( 'DELETE', '/menus/' . $this->menu . '/translations/de', array( 'dry_run' => 'true' ) ) );
		$data = $this->data( $this->api( 'DELETE', '/menus/' . $this->menu . '/translations/de' ) );
		$name = get_term( $version, 'nav_menu' )->name;
		$main = get_term( $this->menu, 'nav_menu' )->name;

		$this->assertSame( array( sprintf( 'Unlink "%1$s" from "%2$s". German pages then show "%2$s" with its links mapped, and "%1$s" stays as an ordinary menu.', $name, $main ) ), $dry['summary'] );
		$this->assertSame( array( sprintf( 'Unlinked "%1$s" from "%2$s". German pages now show "%2$s" with its links mapped, and "%1$s" stays as an ordinary menu.', $name, $main ) ), $data['summary'], 'The real call says what it did.' );
		$this->assertSame( 'unlink_menu', $data['action'] );
		$this->assertNull( $data['menu']['versions']['de'] );
		$this->assertSame( 'en', $data['version']['edition'] );
		$this->assertNull( $data['version']['of'] );
		$this->assertSame( array(), ( new MenuVersions() )->versions( $this->menu ) );
		$this->assertNull( ( new MenuVersions() )->of( $version ) );
		$this->assertInstanceOf( \WP_Term::class, get_term( $version, 'nav_menu' ) );

		$this->assert_error( $this->api( 'DELETE', '/menus/' . $this->menu . '/translations/de' ), 404, 'sitechorus_menu_version_not_found' );
	}

	public function test_refusals(): void {
		$this->login_with_application_password( $this->admin );

		$this->assert_error( $this->api( 'POST', '/menus/999999/translations', array(), array( 'edition' => 'de' ) ), 404, 'sitechorus_menu_not_found' );
		$this->assert_error( $this->api( 'POST', '/menus/' . $this->menu . '/translations', array(), array( 'edition' => 'en' ) ), 409, 'sitechorus_main_edition_menu' );
		$this->assert_error( $this->api( 'POST', '/menus/' . $this->menu . '/translations', array(), array( 'edition' => 'nl' ) ), 404, 'sitechorus_edition_not_found' );

		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$this->assert_error( $this->api( 'POST', '/menus/' . $version . '/translations', array(), array( 'edition' => 'fr' ) ), 409, 'sitechorus_menu_is_version' );
	}

	public function test_making_versions_needs_the_right_to_change_menus(): void {
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_menu_translator' ) );
		$this->login_with_application_password( $translator );

		$this->assertSame( 200, $this->api( 'GET', '/menus' )->get_status(), 'Translators may read menus.' );
		$this->assert_error( $this->translate(), 403, 'sitechorus_forbidden' );

		get_role( 'sitechorus_test_menu_translator' )->add_cap( 'edit_theme_options' );
		$this->assertSame( 201, $this->translate()->get_status() );
	}

	public function test_making_a_version_lists_labels_descriptions_and_title_attributes_but_no_switcher(): void {
		$this->login_with_application_password( $this->admin );
		$this->add_texts_and_switchers();
		$this->assertTrue( PolylangLayer::is_active(), 'Links to #pll_switcher render as switchers while the Polylang layer is active.' );

		$dry = $this->data( $this->translate( array( 'dry_run' => true ) ) );

		$this->assertSame(
			array(
				array( $this->ids['plans_item'], 'title', 'Our plans' ),
				array( $this->ids['shop_item'], 'title', 'Shop' ),
				array( $this->ids['help_item'], 'title', 'Help' ),
				array( $this->ids['help_item'], 'description', 'Answers to common questions' ),
				array( $this->ids['help_item'], 'attr_title', 'Help and contact' ),
			),
			$this->texts( $dry['items']['untranslated'] ),
			'The dry run names the main menu\'s items, since the version has none yet.'
		);
		$this->assertSame(
			array(
				'Make the German version of "Main menu" with 7 items.',
				'Leave out "Pricing": it has no German version yet.',
				'5 texts are the same as in "Main menu": "Our plans", "Shop", "Help", the description of "Help", and the title attribute of "Help".',
			),
			$dry['summary']
		);
		$this->assertSame(
			array(
				'text' => '5 texts of "Main menu (Deutsch)" would be the same as in "Main menu". Once the menu is made, change them under Appearance → Menus if they need a version in German, or with the command (one --set per text), replacing <item>.<field> with an item and field of "Main menu (Deutsch)" and <text> with the German text.',
				'cli'  => 'sitechorus menus texts set ' . $this->menu . ' --edition de --set <item>.<field>=<text>',
				'api'  => array(
					'method' => 'PUT',
					'path'   => '/menus/' . $this->menu . '/texts/de',
				),
			),
			$dry['next_step'],
			'A dry run makes no items, so the command has a placeholder for the item and field; WP-CLI has no command for menu texts.'
		);

		$data   = $this->data( $this->translate() );
		$copies = $this->copies( (int) $data['menu']['id'] );

		$this->assertSame(
			array(
				array( $copies['plans_item'], 'title', 'Our plans' ),
				array( $copies['shop_item'], 'title', 'Shop' ),
				array( $copies['help_item'], 'title', 'Help' ),
				array( $copies['help_item'], 'description', 'Answers to common questions' ),
				array( $copies['help_item'], 'attr_title', 'Help and contact' ),
			),
			$this->texts( $data['items']['untranslated'] ),
			'The real call names the version\'s items; neither switcher is listed.'
		);
		$this->assertSame( '5 texts of "Main menu (Deutsch)" are still the same as in "Main menu". Change them under Appearance → Menus if they need a version in German, or with the command (one --set per text), replacing <text> with the German text.', $data['next_step']['text'] );
		$this->assertSame( 'sitechorus menus texts set ' . $this->menu . ' --edition de --set ' . $copies['plans_item'] . '.title=<text>', $data['next_step']['cli'], 'The real call names the item and field of the first listed text.' );
		$this->assertArrayNotHasKey( 'wp_cli', $data['next_step'] );
		$this->assertSame( '/menus/' . $this->menu . '/texts/de', $data['next_step']['api']['path'] );
		$this->assertArrayNotHasKey( 'summary', $data, 'The real call answers without a summary, as before.' );
		$this->assertSame( MenuItem::TYPE, get_post_meta( $copies['switcher_item'], '_menu_item_type', true ) );
		$this->assertSame( MenuItem::POLYLANG_URL, get_post_meta( $copies['polylang_item'], '_menu_item_url', true ) );
	}

	public function test_a_menu_without_texts_of_its_own_lists_none_and_has_no_next_step(): void {
		$this->login_with_application_password( $this->admin );
		$footer = (int) wp_create_nav_menu( 'Footer' );

		foreach ( array(
			array(
				'menu-item-object-id' => $this->ids['home'],
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
			),
			array(
				'menu-item-object-id' => $this->ids['garden'],
				'menu-item-object'    => 'category',
				'menu-item-type'      => 'taxonomy',
			),
			array(
				'menu-item-type'   => MenuItem::TYPE,
				'menu-item-object' => MenuItem::TYPE,
				'menu-item-title'  => 'Language switcher',
			),
		) as $args ) {
			$this->assertIsInt( wp_update_nav_menu_item( $footer, 0, $args + array( 'menu-item-status' => 'publish' ) ) );
		}

		$stored = array_map( static fn ( $item ): array => array( $item->post_title, $item->post_content ), wp_get_nav_menu_items( $footer ) );
		$this->assertSame( array( array( '', ' ' ), array( '', ' ' ), array( 'Language switcher', '' ) ), $stored, 'WordPress stores a single space as the description of items without a label of their own.' );

		$dry  = $this->data( $this->api( 'POST', '/menus/' . $footer . '/translations', array( 'dry_run' => true ), array( 'edition' => 'de' ) ) );
		$real = $this->data( $this->api( 'POST', '/menus/' . $footer . '/translations', array(), array( 'edition' => 'de' ) ) );

		foreach ( array(
			'dry run'   => $dry,
			'real call' => $real,
		) as $mode => $data ) {
			$this->assertSame( array(), $data['items']['untranslated'], $mode );
			$this->assertNull( $data['next_step'], $mode );
		}

		$this->assertSame( array( 'Make the German version of "Footer" with 3 items.' ), $dry['summary'] );
		$this->assertSame( array(), array_column( $this->data( $this->api( 'GET', '/menus' ) )['menus'], 'untranslated', 'id' )[ $real['menu']['id'] ] );
	}

	public function test_the_list_answers_null_for_a_main_menu_and_drops_a_text_changed_in_the_version(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$copies  = $this->copies( $version );

		// A person changes the label under Appearance → Menus.
		wp_update_post(
			array(
				'ID'         => $copies['shop_item'],
				'post_title' => 'Laden',
			)
		);

		$menus = array_column( $this->data( $this->api( 'GET', '/menus' ) )['menus'], null, 'id' );

		$this->assertNull( $menus[ $this->menu ]['untranslated'] );
		$this->assertSame( array( array( $copies['plans_item'], 'title', 'Our plans' ) ), $this->texts( $menus[ $version ]['untranslated'] ) );
	}

	public function test_setting_texts_changes_only_the_texts_sent(): void {
		$this->login_with_application_password( $this->admin );
		$this->add_link_under_shop();
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$copies  = $this->copies( $version );
		$texts   = array_flip( array( 'title', 'description', 'attr_title' ) );
		$before  = array(
			'visit' => $this->fields( $copies['visit_item'] ),
			'plans' => $this->fields( $copies['plans_item'] ),
		);
		$body    = array(
			'items' => array(
				array(
					'item'        => $copies['visit_item'],
					'title'       => 'Besuch buchen',
					'description' => 'Komm und sieh dir den Garten an',
					'attr_title'  => 'Öffnet die Buchungsseite',
				),
				array(
					'item'  => $copies['plans_item'],
					'title' => 'Unsere Tarife',
				),
			),
		);

		$dry = $this->data( $this->set_texts( $body, array( 'dry_run' => true ) ) );

		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 'Change 4 texts of the German version of "Main menu".' ), $dry['summary'] );
		$this->assertSame( array( array( $copies['shop_item'], 'title', 'Shop' ) ), $this->texts( $dry['menu']['untranslated'] ), 'The dry run shows the version as it would be.' );
		$this->assertSame( $before['visit'], $this->fields( $copies['visit_item'] ), 'A dry run changes nothing.' );
		$this->assertSame( $before['plans'], $this->fields( $copies['plans_item'] ) );
		$this->assertNotContains( 'menu_texts_updated', array_column( ( new ActivityLog() )->recent( Actor::system(), 5 ), 'action' ) );

		$data = $this->data( $this->set_texts( $body ) );

		$this->assertSame( 'update_menu_texts', $data['action'] );
		$this->assertFalse( $data['dry_run'] );
		$this->assertTrue( $data['changed'] );
		$this->assertSame( array( 'Changed 4 texts of the German version of "Main menu".' ), $data['summary'], 'The real call says what it did.' );
		$this->assertSame( $version, $data['menu']['id'] );
		$this->assertSame( $this->menu, $data['menu']['of'] );
		$this->assertSame( array( array( $copies['shop_item'], 'title', 'Shop' ) ), $this->texts( $data['menu']['untranslated'] ) );

		$visit = $this->fields( $copies['visit_item'] );
		$this->assertSame( array( 'Besuch buchen', 'Komm und sieh dir den Garten an', 'Öffnet die Buchungsseite' ), array( $visit['title'], $visit['description'], $visit['attr_title'] ) );
		$this->assertSame( array_diff_key( $before['visit'], $texts ), array_diff_key( $visit, $texts ), 'Its address, target, classes, relationship, parent and position stay.' );
		$this->assertSame( array( 'custom', 'https://example.com/visit/', '_blank', array( 'menu-cta', 'highlight' ), 'nofollow', $copies['shop_item'] ), array( $visit['type'], $visit['url'], $visit['target'], $visit['classes'], $visit['xfn'], $visit['parent'] ) );

		$plans = $this->fields( $copies['plans_item'] );
		$this->assertSame( 'Unsere Tarife', $plans['title'] );
		$this->assertSame( array( 'post_type', 'page', $this->ids['tarife'] ), array( $plans['type'], $plans['object'], $plans['object_id'] ), 'The page item still points to its page.' );
		$this->assertSame( array_diff_key( $before['plans'], array( 'title' => true ) ), array_diff_key( $plans, array( 'title' => true ) ) );
		$this->assertSame( array( 'Start', 'Unsere Tarife', 'Garten', 'Shop', 'Besuch buchen' ), array_map( static fn ( $item ): string => $item->title, wp_get_nav_menu_items( $version ) ), 'The order is kept.' );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'menu_texts_updated', $entry['action'] );
		$this->assertSame( 'translations', $entry['kind'] );
		$this->assertSame( 'Changed 4 texts of the German version of the menu "Main menu".', $entry['message'] );
		$this->assertSame(
			array(
				'kind' => 'term',
				'id'   => $version,
			),
			$entry['object']
		);
		$this->assertSame( 'de', $entry['edition'] );
		$this->assertSame(
			array(
				'of'    => $this->menu,
				'items' => array(
					array(
						'item'   => $copies['visit_item'],
						'fields' => array( 'title', 'description', 'attr_title' ),
					),
					array(
						'item'   => $copies['plans_item'],
						'fields' => array( 'title' ),
					),
				),
			),
			$entry['details']
		);

		// The same texts again change nothing.
		$again = $this->data( $this->set_texts( $body ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );
	}

	public function test_an_empty_label_makes_a_page_item_show_its_page_title(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$copies  = $this->copies( $version );

		$data = $this->data(
			$this->set_texts(
				array(
					'items' => array(
						array(
							'item'  => $copies['plans_item'],
							'title' => '',
						),
					),
				),
				array(),
				array(),
				$version
			)
		);

		$this->assertSame( array( 'Changed 1 text of the German version of "Main menu".' ), $data['summary'], 'The version names its main menu too.' );
		$this->assertSame( '', get_post( $copies['plans_item'] )->post_title );
		$this->assertSame( 'Tarife', wp_setup_nav_menu_item( get_post( $copies['plans_item'] ) )->title, 'The item shows its page\'s title.' );
		$this->assertSame( (string) $this->ids['tarife'], get_post_meta( $copies['plans_item'], '_menu_item_object_id', true ) );
		$this->assertSame( array( array( $copies['shop_item'], 'title', 'Shop' ) ), $this->texts( $data['menu']['untranslated'] ) );
	}

	public function test_other_items_and_an_empty_custom_link_label_are_refused_and_nothing_changes(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$copies  = $this->copies( $version );
		$footer  = (int) wp_create_nav_menu( 'Footer' );
		$stray   = wp_update_nav_menu_item(
			$footer,
			0,
			array(
				'menu-item-type'   => 'custom',
				'menu-item-url'    => 'https://example.com/imprint/',
				'menu-item-title'  => 'Imprint',
				'menu-item-status' => 'publish',
			)
		);
		$this->assertIsInt( $stray );
		$before = array_map( array( $this, 'fields' ), $copies );

		$error  = $this->assert_error(
			$this->set_texts(
				array(
					'items' => array(
						array(
							'item'  => $copies['plans_item'],
							'title' => 'Unsere Tarife',
						),
						array(
							'item'  => $stray,
							'title' => 'Impressum',
						),
						array(
							'item'  => $this->ids['shop_item'],
							'title' => 'Laden',
						),
						array(
							'item'  => $copies['shop_item'],
							'title' => '  ',
						),
						array(
							'item'        => $copies['home_item'],
							'description' => 42,
							'colour'      => 'red',
						),
						array(
							'item'  => $copies['plans_item'],
							'title' => 'Tarife',
						),
					),
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$not_in = 'Item %d is not in "Main menu (Deutsch)", the German version of "Main menu". Send only the IDs of its items.';

		$this->assertSame(
			array(
				array( 'items[1].item', sprintf( $not_in, $stray ) ),
				array( 'items[2].item', sprintf( $not_in, $this->ids['shop_item'] ) ),
				array( 'items[3].title', sprintf( 'Item %d is a custom link, so it needs a label. Send a "title" that is not empty.', $copies['shop_item'] ) ),
				array( 'items[4].colour', sprintf( 'Menu items have no text called "colour" (item %d). Send "title", "description" or "attr_title".', $copies['home_item'] ) ),
				array( 'items[4].description', sprintf( 'Send "description" of item %d as text, or leave it out to keep it as it is.', $copies['home_item'] ) ),
				array( 'items[5].item', sprintf( 'Item %d is sent twice. Send each item once, with all the texts to change.', $copies['plans_item'] ) ),
			),
			array_map( static fn ( array $problem ): array => array( $problem['field'], $problem['message'] ), $error['data']['details']['errors'] ),
			'Each problem names its item.'
		);
		$this->assertSame( sprintf( $not_in, $stray ), $error['message'] );
		$this->assertSame( $before, array_map( array( $this, 'fields' ), $copies ), 'Nothing changed, not even the item that was valid.' );
		$this->assertSame( 'Imprint', get_post( $stray )->post_title );
		$this->assertNotContains( 'menu_texts_updated', array_column( ( new ActivityLog() )->recent( Actor::system(), 5 ), 'action' ) );

		// The shape of the request.
		$error = $this->assert_error( $this->set_texts( array( 'texts' => array( 'Shop' => 'Laden' ) ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertSame( array( 'texts', 'items' ), array_column( $error['data']['details']['errors'], 'field' ) );

		$many  = array_fill(
			0,
			201,
			array(
				'item'  => $copies['shop_item'],
				'title' => 'Laden',
			)
		);
		$error = $this->assert_error( $this->set_texts( array( 'items' => $many ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertSame( 'Send at most 200 menu items at a time.', $error['message'] );
		$this->assertSame( 'items', $error['data']['details']['errors'][0]['field'] );
	}

	public function test_missing_menus_languages_and_versions_answer_as_unlinking_does(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$body    = array(
			'items' => array(
				array(
					'item'  => $this->copies( $version )['shop_item'],
					'title' => 'Laden',
				),
			),
		);

		$this->assert_error( $this->api( 'PUT', '/menus/999999/texts/de', array(), $body ), 404, 'sitechorus_menu_not_found' );
		$this->assert_error( $this->api( 'PUT', '/menus/' . $this->menu . '/texts/nl', array(), $body ), 404, 'sitechorus_edition_not_found' );
		$this->assert_error( $this->api( 'PUT', '/menus/' . $this->menu . '/texts/fr', array(), $body ), 404, 'sitechorus_menu_version_not_found' );
		$this->assert_error( $this->api( 'PUT', '/menus/' . $this->menu . '/texts/en', array(), $body ), 404, 'sitechorus_menu_version_not_found' );
		$this->assertSame( 'Shop', get_post( $this->copies( $version )['shop_item'] )->post_title );
	}

	public function test_a_replay_with_the_same_key_answers_the_same(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$copies  = $this->copies( $version );
		$body    = array(
			'items' => array(
				array(
					'item'  => $copies['shop_item'],
					'title' => 'Laden',
				),
			),
		);
		$headers = array( 'Idempotency-Key' => 'menu-texts-1' );

		$first = $this->set_texts( $body, array(), $headers );
		$again = $this->set_texts( $body, array(), $headers );

		$this->assertTrue( $this->data( $first )['changed'] );
		$this->assertSame( $this->data( $first ), $this->data( $again ) );
		$this->assertSame( 'true', $again->get_headers()['Idempotent-Replayed'] ?? null );
		$this->assertCount( 1, array_keys( array_column( ( new ActivityLog() )->recent( Actor::system(), 10 ), 'action' ), 'menu_texts_updated', true ), 'One Activity line.' );
	}

	public function test_setting_texts_needs_the_right_to_change_menus(): void {
		$this->login_with_application_password( $this->admin );
		$version = (int) $this->data( $this->translate() )['menu']['id'];
		$shop    = $this->copies( $version )['shop_item'];
		$body    = array(
			'items' => array(
				array(
					'item'  => $shop,
					'title' => 'Laden',
				),
			),
		);

		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'sitechorus_test_menu_translator' ) ) );
		$this->assert_error( $this->set_texts( $body ), 403, 'sitechorus_forbidden' );
		$this->assertSame( 'Shop', get_post( $shop )->post_title );

		get_role( 'sitechorus_test_menu_translator' )->add_cap( 'edit_theme_options' );
		$this->assertSame( 200, $this->set_texts( $body )->get_status() );
		clean_post_cache( $shop );
		$this->assertSame( 'Laden', get_post( $shop )->post_title );
	}
}
