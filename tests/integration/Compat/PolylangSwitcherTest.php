<?php
/**
 * Polylang's language switcher menu items and `pll_the_languages()`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Api\RestApi;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\ImportedPolylangTestCase;
use WP_REST_Request;

final class PolylangSwitcherTest extends ImportedPolylangTestCase {

	public function test_a_polylang_switcher_item_renders_as_the_switcher_in_both_languages_and_stays_unchanged(): void {
		$item   = $this->ids['switcher'];
		$before = get_post_meta( $item );

		$this->visit( 'http://example.org/about/' );
		$html = $this->menu_html();

		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $item . '-en" class="[^"]*\blang-item lang-item-en current-lang\b[^"]*\blang-item-2 lang-item-first\b[^"]*"><a href="http://example.org/about/" hreflang="en" lang="en" aria-current="true">English</a></li>#', $html, 'As with Polylang, the current language links to the page itself.' );
		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $item . '-de" class="[^"]*\blang-item-de\b[^"]*\blang-item-5\b[^"]*"><a href="http://example.org/de/ueber-uns/" hreflang="de" lang="de">German</a></li>#', $html );
		$this->assertStringNotContainsString( '#pll_switcher', $html );
		$this->assertStringNotContainsString( 'lang-item-fr', $html, 'The hidden language stays out for visitors.' );
		$this->assertStringNotContainsString( '>Languages<', $html, 'The item\'s own title is replaced by the entries.' );
		$this->assertTrue( wp_style_is( Assets::STYLE ) );

		$this->visit( 'http://example.org/de/ueber-uns/' );
		$html = $this->menu_html();
		// WordPress prints each item's `id` once per page; the second menu of the test keeps its `menu-item-{ID}` class.
		$this->assertMatchesRegularExpression( '#<li class="[^"]*lang-item-en[^"]*lang-item-first menu-item-' . $item . '-en"><a href="http://example.org/about/" hreflang="en" lang="en">English</a></li>#', $html );
		$this->assertMatchesRegularExpression( '#<li class="[^"]*current-lang[^"]*menu-item-' . $item . '-de"><a href="http://example.org/de/ueber-uns/" hreflang="de" lang="de" aria-current="true">German</a></li>#', $html );

		// The item itself is not changed, so going back to Polylang still works.
		clean_post_cache( $item );
		$this->assertSame( $before, get_post_meta( $item ) );
		$this->assertSame( 'nav_menu_item', get_post_type( $item ) );
		$this->assertSame( 'custom', get_post_meta( $item, '_menu_item_type', true ) );
		$this->assertSame( MenuItem::POLYLANG_URL, get_post_meta( $item, '_menu_item_url', true ) );
	}

	public function test_polylang_options_map_to_the_switcher_options(): void {
		update_post_meta(
			$this->ids['switcher'],
			MenuItem::POLYLANG_META,
			array(
				'hide_if_no_translation' => 1,
				'hide_current'           => 1,
				'force_home'             => 0,
				'show_flags'             => 1,
				'show_names'             => 1,
				'dropdown'               => 0,
			)
		);

		$this->visit( 'http://example.org/contact/' );
		$this->assertStringNotContainsString( 'lang-item', $this->menu_html(), 'Without the current language and without a translation, nothing is left.' );

		$this->visit( 'http://example.org/about/' );
		$html = $this->menu_html();
		$this->assertStringNotContainsString( 'lang-item-en', $html, 'hide_current' );
		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $this->ids['switcher'] . '-de" class="[^"]*lang-item-first[^"]*"><a href="http://example.org/de/ueber-uns/" hreflang="de" lang="de"><img class="sitechorus-switcher__flag" src="[^"]+/assets/flags/de\.svg" alt="" width="16" height="12" decoding="async">German</a></li>#', $html, 'show_flags, next to the name' );

		update_post_meta(
			$this->ids['switcher'],
			MenuItem::POLYLANG_META,
			array(
				'force_home' => 1,
				'show_names' => 0,
				'show_flags' => 1,
			)
		);
		$this->visit( 'http://example.org/about/' );
		$html = $this->menu_html();
		$this->assertMatchesRegularExpression( '#<a href="http://example.org/de/" hreflang="de" lang="de"><img [^>]+>DE<span class="screen-reader-text"#', $html, 'force_home links to the home; without names a flag is never alone, so the code shows.' );

		$this->visit( 'http://example.org/contact/' );
		$this->assertMatchesRegularExpression( '#<a href="http://example.org/de/" hreflang="de" lang="de">#', $this->menu_html(), 'Without a translation the other language\'s home, as in Polylang.' );
	}

	public function test_a_dropdown_item_is_a_parent_with_polylangs_parent_class(): void {
		update_post_meta(
			$this->ids['switcher'],
			MenuItem::POLYLANG_META,
			array(
				'dropdown'   => 1,
				'show_names' => 1,
			)
		);

		$this->visit( 'http://example.org/de/ueber-uns/' );
		$html = $this->menu_html();
		$item = $this->ids['switcher'];

		$this->assertMatchesRegularExpression( '#<li id="menu-item-' . $item . '" class="[^"]*current-lang[^"]*menu-item-has-children lang-item-5 pll-parent-menu-item[^"]*"><a href="http://example.org/de/ueber-uns/">German</a>\s*<ul class="sub-menu">#', $html, 'Polylang\'s parent: the language number, no language attribute.' );
		$this->assertMatchesRegularExpression( '#<ul class="sub-menu">.*<li id="menu-item-' . $item . '-en" class="[^"]*lang-item-2 lang-item-first[^"]*"><a href="http://example.org/about/" hreflang="en" lang="en">English</a></li>.*<li id="menu-item-' . $item . '-de" class="[^"]*current-lang[^"]*lang-item-5[^"]*"><a href="http://example.org/de/ueber-uns/" hreflang="de" lang="de" aria-current="true">German</a></li>\s*</ul>#s', $html );
	}

	public function test_a_menu_version_keeps_polylangs_switcher_options(): void {
		update_post_meta( $this->ids['switcher'], MenuItem::POLYLANG_META, array( 'dropdown' => 1 ) );

		$version = ( new MenuVersionService() )->translate( Actor::system(), $this->ids['menu'], 'de' );
		$copied  = array_values( array_filter( wp_get_nav_menu_items( (int) $version['menu']['id'] ), static fn ( $item ): bool => MenuItem::POLYLANG_URL === $item->url ) );

		$this->assertCount( 1, $copied );
		$this->assertNotSame( $this->ids['switcher'], (int) $copied[0]->ID );
		$this->assertSame( array( 'dropdown' => 1 ), get_post_meta( (int) $copied[0]->ID, MenuItem::POLYLANG_META, true ) );
	}

	public function test_the_menus_screen_names_the_item_and_says_it_works_as_it_is(): void {
		$item = wp_setup_nav_menu_item( get_post( $this->ids['switcher'] ) );

		$this->assertSame( 'Language switcher (from Polylang)', $item->type_label );
		$this->assertSame( MenuItem::POLYLANG_URL, $item->url, 'Its fields stay as Polylang saved them.' );

		ob_start();
		MenuItem::fields( $this->ids['switcher'], $item );
		$fields = (string) ob_get_clean();

		$this->assertStringContainsString( 'This language switcher was added with Polylang. It keeps working as it is and shows your SiteChorus languages.', $fields );
		$this->assertStringNotContainsString( '<select', $fields );
	}

	public function test_the_finder_counts_the_item_so_nobody_is_asked_to_place_a_second_switcher(): void {
		$this->assertSame(
			array(
				array(
					'kind' => 'menu_item',
					'menu' => $this->ids['menu'],
					'item' => $this->ids['switcher'],
				),
			),
			( new Placements() )->found()
		);
		$this->assertTrue( Placements::menu_has_switcher( $this->ids['menu'] ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/switcher/placements' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['placed'] );
		$this->assertSame( $this->ids['switcher'], $response->get_data()['found'][0]['item'] );

		$steps = array_column( ( new SiteStatus() )->setup( Actor::system() )['steps'], null, 'id' );
		$this->assertTrue( $steps['switcher']['done'] );
	}

	public function test_the_languages_renders_the_entries_as_list_items(): void {
		$this->visit( 'http://example.org/de/ueber-uns/' );

		ob_start();
		$returned = pll_the_languages();
		$echoed   = (string) ob_get_clean();

		$this->assertSame( '', $returned, 'Echoed by default.' );
		$this->assertMatchesRegularExpression( '#^<li class="sitechorus-switcher__item lang-item lang-item-en lang-item-2 lang-item-first"><a class="sitechorus-switcher__link" href="http://example.org/about/" hreflang="en" lang="en">English</a></li><li class="[^"]*lang-item-de current-lang[^"]*lang-item-5"><a class="sitechorus-switcher__link" href="http://example.org/de/ueber-uns/" hreflang="de" lang="de" aria-current="true">German</a></li>$#', $echoed );

		$this->assertSame( $echoed, pll_the_languages( array( 'echo' => 0 ) ) );
		$this->assertStringNotContainsString(
			'lang-item-de',
			pll_the_languages(
				array(
					'echo'         => 0,
					'hide_current' => 1,
				)
			)
		);
		$this->assertStringContainsString(
			'>EN</a>',
			pll_the_languages(
				array(
					'echo'             => 0,
					'display_names_as' => 'slug',
				)
			)
		);
		$this->assertStringContainsString(
			'>EN</a>',
			pll_the_languages(
				array(
					'echo'        => 0,
					'show_labels' => 'codes',
				)
			),
			'Polylang 3.9\'s argument names.'
		);
		$this->assertStringContainsString(
			'<img class="sitechorus-switcher__flag"',
			pll_the_languages(
				array(
					'echo'       => 0,
					'show_flags' => 1,
				)
			)
		);
		$this->assertStringContainsString(
			'href="http://example.org/"',
			pll_the_languages(
				array(
					'echo'       => 0,
					'force_home' => 1,
				)
			)
		);
		$this->assertSame(
			$echoed,
			pll_the_languages(
				array(
					'echo'    => 0,
					'unknown' => 'ignored',
				)
			)
		);

		$dropdown = pll_the_languages(
			array(
				'echo'     => 0,
				'dropdown' => 1,
			)
		);
		$this->assertStringStartsWith( '<details class="sitechorus-switcher sitechorus-switcher--dropdown"><summary class="sitechorus-switcher__toggle" aria-label="Language: German. Change language" lang="de">German</summary><ul class="sitechorus-switcher__list">', $dropdown, 'SiteChorus\'s own dropdown, not a select.' );
		$this->assertStringContainsString( 'lang-item-first', $dropdown );
		$this->assertSame(
			$dropdown,
			pll_the_languages(
				array(
					'echo'   => 0,
					'layout' => 'select',
				)
			)
		);

		$this->visit( 'http://example.org/contact/' );
		$this->assertStringNotContainsString(
			'lang-item-de',
			pll_the_languages(
				array(
					'echo'                   => 0,
					'hide_if_no_translation' => 1,
				)
			)
		);
		$this->assertStringContainsString( 'href="http://example.org/de/"', pll_the_languages( array( 'echo' => 0 ) ) );
	}

	public function test_what_it_echoes_is_what_it_returns_in_every_layout(): void {
		$this->visit( 'http://example.org/de/ueber-uns/' );

		$layouts = array(
			array(),
			array( 'show_flags' => 1 ),
			array(
				'show_flags' => 1,
				'show_names' => 0,
			),
			array(
				'dropdown'   => 1,
				'show_flags' => 1,
			),
			array(
				'display_names_as' => 'slug',
				'hide_current'     => 1,
			),
		);

		// What `wp_kses()` lets through where it echoes is the markup as built: flags, current language and labels.
		foreach ( $layouts as $args ) {
			ob_start();
			pll_the_languages( array( 'echo' => 1 ) + $args );
			$echoed = (string) ob_get_clean();

			$this->assertNotSame( '', $echoed );
			$this->assertSame( pll_the_languages( array( 'echo' => 0 ) + $args ), $echoed, (string) wp_json_encode( $args ) );
		}
	}

	public function test_hide_if_empty_leaves_out_languages_without_posts(): void {
		$this->add_edition( 'it', 'Italian', true, array( 'locale' => 'it_IT' ) );
		$this->visit( 'http://example.org/about/' );

		$this->assertStringNotContainsString( 'lang-item-it', pll_the_languages( array( 'echo' => 0 ) ), 'Polylang hides empty languages by default.' );
		$this->assertStringContainsString(
			'lang-item-it',
			pll_the_languages(
				array(
					'echo'          => 0,
					'hide_if_empty' => 0,
				)
			)
		);
	}

	public function test_raw_returns_the_documented_entries(): void {
		$this->visit( 'http://example.org/de/ueber-uns/' );

		$raw = pll_the_languages( array( 'raw' => 1 ) );

		$this->assertSame( array( 'en', 'de' ), array_keys( $raw ) );
		$this->assertSame(
			array(
				'id'               => 2,
				'order'            => 0,
				'slug'             => 'en',
				'locale'           => 'en_US',
				'is_rtl'           => false,
				'direction'        => 'ltr',
				'name'             => 'English',
				'label'            => 'English',
				'url'              => 'http://example.org/about/',
				'flag'             => $raw['en']['flag'],
				'is_current'       => false,
				'current_lang'     => false,
				'has_translations' => true,
				'no_translation'   => false,
				'is_empty'         => false,
				'item_classes'     => array( 'sitechorus-switcher__item', 'lang-item', 'lang-item-en', 'lang-item-2', 'lang-item-first' ),
				'classes'          => array( 'sitechorus-switcher__item', 'lang-item', 'lang-item-en', 'lang-item-2', 'lang-item-first' ),
				'link_classes'     => array(),
			),
			$raw['en']
		);
		$this->assertStringEndsWith( 'assets/flags/gb.svg', $raw['en']['flag'] );
		$this->assertTrue( $raw['de']['current_lang'] );
		$this->assertSame( 'http://example.org/de/ueber-uns/', $raw['de']['url'] );

		$this->visit( 'http://example.org/contact/' );
		$raw = pll_the_languages( array( 'raw' => 1 ) );
		$this->assertTrue( $raw['de']['no_translation'] );
		$this->assertSame( 'http://example.org/de/', $raw['de']['url'] );

		set_current_screen( 'dashboard' );

		try {
			$this->assertSame( array(), pll_the_languages( array( 'raw' => 1 ) ), 'Nothing in the admin, as in Polylang.' );
			$this->assertSame( '', pll_the_languages( array( 'echo' => 0 ) ) );
		} finally {
			unset( $GLOBALS['current_screen'] );
		}
	}
}
