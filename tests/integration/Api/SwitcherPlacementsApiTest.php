<?php
/**
 * `GET /switcher/placements` and `POST /switcher/placements`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Switcher\PlacementService;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Post;

final class SwitcherPlacementsApiTest extends ApiTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German', true, array( 'native_name' => 'Deutsch' ) );
		$this->add_edition( 'fr', 'French', false );
		$this->admin = $this->admin();
		Placements::forget();
	}

	public function tear_down(): void {
		remove_role( 'sitechorus_test_switcher_manager' );
		switch_theme( WP_DEFAULT_THEME );
		Placements::forget();

		parent::tear_down();
	}

	public function test_header_adds_the_block_to_every_edition_and_a_second_call_changes_nothing(): void {
		switch_theme( 'twentytwentyfive' );
		// WordPress registers the theme's patterns on `init`, which ran before the switch.
		_register_theme_block_patterns();
		$german = $this->german_header();
		wp_set_current_user( $this->admin );

		$suggested = $this->data( $this->api( 'GET', '/switcher/placements' ) );
		$this->assertSame(
			array(
				'found'     => array(),
				'seen'      => null,
				'sentences' => array( 'The switcher is not on the site yet, so visitors can reach other languages only through links.' ),
				'placed'    => false,
				'suggested' => array(
					'placement' => 'header',
					'menu_id'   => null,
				),
				'theme'     => array( 'kind' => 'block' ),
			),
			$suggested
		);

		$response = $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) );
		$report   = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $report ) );
		$this->assertTrue( $report['changed'] );
		$this->assertSame( 'Added the switcher to your header. Open the Site Editor to move or style it.', $report['message'] );
		$this->assertStringContainsString( 'site-editor.php?postType=wp_template_part&postId=twentytwentyfive%2F%2Fheader', $report['links']['site_editor'] );
		$this->assertSame( array( 'en', 'de' ), array_column( $report['changes'], 'edition' ) );
		$this->assertSame( array( true, false ), array_column( $report['changes'], 'created' ) );
		$this->assertSame( $german, $report['changes'][1]['id'] );

		$english = get_post( (int) $report['changes'][0]['id'] );
		$this->assertInstanceOf( WP_Post::class, $english );
		$this->assertSame( 'header', $english->post_name );
		$this->assertTrue( has_term( 'twentytwentyfive', 'wp_theme', $english ) );
		$this->assertTrue( has_term( 'header', 'wp_template_part_area', $english ) );
		$this->assertSame( 'en', ( new \SiteChorus\Content\ObjectEditions() )->of_post( $english ) );

		foreach ( array( $english->post_content, (string) get_post_field( 'post_content', $german ) ) as $content ) {
			$this->assertSame( 1, substr_count( $content, '<!-- wp:sitechorus/switcher ' ) );
			$this->assertMatchesRegularExpression( '#<!-- wp:navigation[^>]*/-->\s*<!-- wp:sitechorus/switcher \{"fontSize":"medium"\} /-->#', $content, 'The switcher goes right after the navigation block, in the size the theme gives navigation.' );
		}

		$this->assertContains( 'switcher_placed', $this->activity_actions() );
		$placed = array_values( array_filter( ( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::system(), 20 ), static fn ( array $entry ): bool => 'switcher_placed' === $entry['action'] ) );
		$this->assertSame( 'Added the switcher to the header.', $placed[0]['message'], 'The log keeps the fact; where to move it is for the screen.' );
		$this->assertStringContainsString( 'Open the Site Editor', $report['message'] );

		$again = $this->data( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array(), $again['changes'] );

		$found = $this->data( $this->api( 'GET', '/switcher/placements' ) );
		$this->assertTrue( $found['placed'] );
		$this->assertSame( array( 'header', 'header' ), array_column( $found['found'], 'template_part' ) );
		$this->assertEqualsCanonicalizing( array( 'en', 'de' ), array_column( $found['found'], 'edition' ) );

		// The copies are listed by the language that owns them; the sentences say which languages' pages show it, hidden French too.
		$this->assertSame(
			array(
				'English and German pages show the switcher in their own copy of the header.',
				'French pages have no header of their own, so they show the English header, with the switcher.',
			),
			$found['sentences']
		);

		// A language with its own copy of the header without the switcher does not show it there.
		$this->add_edition( 'nl', 'Dutch' );
		$this->header_copy( 'nl', 'Koptekst', '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--></div><!-- /wp:group -->' );
		Placements::forget();

		$this->assertSame(
			array(
				'English and German pages show the switcher in their own copy of the header.',
				'French pages have no header of their own, so they show the English header, with the switcher.',
				'Dutch pages have their own copy of the header without the switcher, so they do not show it there. Placing the switcher in the header again adds it.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);

		// Placing it again adds it there.
		$this->assertSame( array( 'nl' ), array_column( $this->data( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) ) )['changes'], 'edition' ) );
		$this->assertSame(
			array(
				'English, German, and Dutch pages show the switcher in their own copy of the header.',
				'French pages have no header of their own, so they show the English header, with the switcher.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);
	}

	public function test_languages_without_a_copy_of_their_own_show_the_main_languages_header_or_the_themes(): void {
		switch_theme( 'twentytwentyfive' );
		_register_theme_block_patterns();
		wp_set_current_user( $this->admin );

		// Only German saved the header, with the switcher: English and French show the theme's file, which has none.
		$this->header_copy( 'de', 'Kopfzeile', '<!-- wp:group --><div class="wp-block-group"><!-- wp:navigation /--><!-- wp:sitechorus/switcher /--></div><!-- /wp:group -->' );

		$this->assertSame(
			array(
				'German pages show the switcher in their own copy of the header.',
				'English and French pages show the theme\'s header, without the switcher. Placing the switcher in the header again adds it.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);

		// English saves the header without the switcher: French shows that copy.
		$this->header_copy( 'en', 'Header', '<!-- wp:group --><div class="wp-block-group"><!-- wp:navigation /--></div><!-- /wp:group -->' );
		Placements::forget();

		$this->assertSame(
			array(
				'German pages show the switcher in their own copy of the header.',
				'English pages have their own copy of the header without the switcher, so they do not show it there. Placing the switcher in the header again adds it.',
				'French pages have no header of their own, so they show the English header, without the switcher. Placing the switcher in the header again adds it.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);
	}

	public function test_a_template_is_named_by_its_title(): void {
		switch_theme( 'twentytwentyfive' );
		wp_set_current_user( $this->admin );

		$template = (int) wp_insert_post(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_name'    => 'single',
				'post_title'   => 'Single Posts',
				'post_content' => '<!-- wp:post-content /--><!-- wp:sitechorus/switcher /-->',
			)
		);
		wp_set_post_terms( $template, array( 'twentytwentyfive' ), 'wp_theme' );

		$this->assertSame(
			array(
				'English pages show the switcher in their own copy of the template "Single Posts".',
				'German and French pages have no copy of the template "Single Posts" of their own, so they show the English copy, with the switcher.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);
	}

	public function test_nothing_found_says_so_and_place_it_myself_says_to_check_the_pages(): void {
		wp_set_current_user( $this->admin );

		$this->assertSame( array( 'The switcher is not on the site yet, so visitors can reach other languages only through links.' ), $this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences'] );

		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'setup' => array( 'switcher_placed' => true ) ) )->get_status() );
		$list = $this->data( $this->api( 'GET', '/switcher/placements' ) );

		$this->assertSame( array( 'SiteChorus finds no switcher it can see, and the site places the switcher itself, so check the pages to see where it shows.' ), $list['sentences'] );
		$this->assertFalse( $list['placed'], '`placed` keeps its value.' );
	}

	public function test_a_header_without_navigation_gets_the_block_at_the_end(): void {
		$content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--></div><!-- /wp:group -->';

		$this->assertSame( $content . '<!-- wp:sitechorus/switcher /-->', PlacementService::with_switcher( $content ) );
		$this->assertSame(
			'<!-- wp:group --><div class="wp-block-group"><!-- wp:navigation /--><!-- wp:sitechorus/switcher /--><!-- wp:site-title /--></div><!-- /wp:group -->',
			PlacementService::with_switcher( '<!-- wp:group --><div class="wp-block-group"><!-- wp:navigation /--><!-- wp:site-title /--></div><!-- /wp:group -->' )
		);
	}

	public function test_the_switcher_gets_the_navigations_spacing_when_the_header_gap_names_no_size(): void {
		switch_theme( 'twentytwentyfive' );
		_register_theme_block_patterns();

		// Twenty Twenty-Five's header asks for a block gap of "spacing|10", a size the theme does not define: no gap at all.
		$header = '<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|10"}},"layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"right"}} --><div class="wp-block-group"><!-- wp:navigation /--></div><!-- /wp:group -->';
		$placed = PlacementService::with_switcher( $header );

		$this->assertStringContainsString( '<!-- wp:navigation /--><!-- wp:sitechorus/switcher {"fontSize":"medium"} /-->', $placed );
		$this->assertStringNotContainsString( 'spacing|10', $placed, 'The gap that names no size is dropped, so the theme\'s block gap applies.' );
		$this->assertStringContainsString( '"layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"right"}', $placed );

		// The navigation's own gap is used when it has one.
		$own = str_replace( '<!-- wp:navigation /-->', '<!-- wp:navigation {"style":{"spacing":{"blockGap":"var:preset|spacing|30"}}} /-->', $header );
		$this->assertStringContainsString( '{"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},"layout"', PlacementService::with_switcher( $own ) );

		// A gap the theme defines stays as it is.
		$defined = str_replace( 'spacing|10', 'spacing|20', $header );
		$this->assertStringContainsString( '"blockGap":"var:preset|spacing|20"', PlacementService::with_switcher( $defined ) );

		// The real header of the theme.
		$part = get_block_template( 'twentytwentyfive//header', 'wp_template_part' );
		$this->assertNotNull( $part );
		$this->assertStringNotContainsString( 'spacing|10', PlacementService::with_switcher( $part->content ) );
	}

	public function test_the_switcher_gets_the_navigations_font_size(): void {
		$placed = static fn ( string $navigation ): array => parse_blocks( PlacementService::with_switcher( $navigation ) )[1]['attrs'];

		// Twenty Twenty-Five sets the page in `large` and navigation in `medium`.
		switch_theme( 'twentytwentyfive' );
		$this->assertSame( array( 'fontSize' => 'medium' ), $placed( '<!-- wp:navigation /-->' ) );

		// The size set on the navigation block itself comes first.
		$this->assertSame( array( 'fontSize' => 'small' ), $placed( '<!-- wp:navigation {"fontSize":"small"} /-->' ) );
		$this->assertSame( array( 'style' => array( 'typography' => array( 'fontSize' => '1.2em' ) ) ), $placed( '<!-- wp:navigation {"style":{"typography":{"fontSize":"1.2em"}}} /-->' ) );
		$this->assertSame( array( 'fontSize' => 'small' ), $placed( '<!-- wp:navigation {"style":{"typography":{"fontSize":"var:preset|font-size|small"}}} /-->' ) );

		// A theme that gives navigation no size: both inherit the same one.
		$sizeless = static fn (): \WP_Theme_JSON_Data => new \WP_Theme_JSON_Data( array( 'version' => 3 ), 'theme' );
		add_filter( 'wp_theme_json_data_theme', $sizeless );
		wp_clean_theme_json_cache();
		$this->assertSame( array(), $placed( '<!-- wp:navigation /-->' ) );
		remove_filter( 'wp_theme_json_data_theme', $sizeless );
		wp_clean_theme_json_cache();

		// The block shows the size, and a size a person sets on it wins like on any block.
		$this->assertStringContainsString( 'has-medium-font-size', $this->rendered_switcher( '{"fontSize":"medium"}' ) );
		$this->assertStringContainsString( 'has-large-font-size', $this->rendered_switcher( '{"fontSize":"large"}' ) );
		$this->assertMatchesRegularExpression( '/style="font-size:[^"]*3rem/', $this->rendered_switcher( '{"style":{"typography":{"fontSize":"3rem"}}}' ), 'WordPress writes it in the theme\'s fluid form.' );
		$this->assertStringNotContainsString( 'font-size', $this->rendered_switcher( '{}' ) );
	}

	public function test_a_dry_run_reports_without_saving(): void {
		switch_theme( 'twentytwentyfive' );
		wp_set_current_user( $this->admin );

		$report = $this->data(
			$this->api(
				'POST',
				'/switcher/placements',
				array(),
				array(
					'placement' => 'header',
					'dry_run'   => true,
				)
			)
		);

		$this->assertTrue( $report['dry_run'] );
		$this->assertTrue( $report['changed'] );
		$this->assertSame( array( null ), array_column( $report['changes'], 'id' ) );
		$this->assertNotEmpty( $report['summary'] );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type' => 'wp_template_part',
					'edition'   => 'all',
				)
			)
		);
	}

	public function test_header_on_a_classic_theme_is_unavailable(): void {
		wp_set_current_user( $this->admin );

		$error = $this->assert_error( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) ), 409, 'sitechorus_placement_unavailable' );

		$this->assertStringContainsString( 'sitechorus_switcher', $error['data']['next_step']['text'] );
	}

	public function test_menu_adds_the_item_to_the_primary_menu_and_its_german_version(): void {
		register_nav_menus( array( 'primary' => 'Primary' ) );
		$menu = (int) wp_create_nav_menu( 'Primary' );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-object-id' => $page,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			)
		);
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );
		$german = (int) ( new MenuVersionService() )->translate( Actor::system(), $menu, 'de' )['menu']['id'];
		wp_set_current_user( $this->admin );

		$list = $this->data( $this->api( 'GET', '/switcher/placements' ) );
		$this->assertSame(
			array(
				'placement' => 'menu',
				'menu_id'   => $menu,
			),
			$list['suggested']
		);
		$this->assertSame( array( 'kind' => 'classic' ), $list['theme'] );

		$report = $this->data( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'menu' ) ) );

		$this->assertTrue( $report['changed'] );
		$this->assertSame( array( $menu, $german ), array_column( $report['changes'], 'menu' ) );
		$this->assertSame( array( 'en', 'de' ), array_column( $report['changes'], 'edition' ) );

		foreach ( array( $menu, $german ) as $id ) {
			$items = wp_get_nav_menu_items( $id );
			$last  = end( $items );
			$this->assertTrue( MenuItem::is_switcher( $last ), 'The switcher is the last item.' );
		}

		$again = $this->data( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'menu' ) ) );
		$this->assertFalse( $again['changed'] );

		$found = $this->data( $this->api( 'GET', '/switcher/placements' ) );
		$this->assertSame( array( 'menu_item', 'menu_item' ), array_column( $found['found'], 'kind' ) );

		// The main menu shows on English pages and on French ones, which have no version; German pages show theirs.
		wp_update_term( $german, 'nav_menu', array( 'name' => 'Hauptmenü' ) );
		Placements::forget();
		$this->assertSame(
			array(
				'English pages show the switcher in the menu "Primary", and German pages in its German version, "Hauptmenü".',
				'French pages have no version of "Primary", so they show it, with the switcher.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);

		// A version without the item.
		$this->add_edition( 'nl', 'Dutch' );
		$dutch = (int) ( new MenuVersionService() )->translate( Actor::system(), $menu, 'nl' )['menu']['id'];
		wp_update_term( $dutch, 'nav_menu', array( 'name' => 'Hoofdmenu' ) );

		foreach ( wp_get_nav_menu_items( $dutch ) as $item ) {
			if ( MenuItem::is_switcher( $item ) ) {
				wp_delete_post( (int) $item->ID, true );
			}
		}
		Placements::forget();

		$this->assertSame(
			array(
				'English pages show the switcher in the menu "Primary", and German pages in its German version, "Hauptmenü".',
				'French pages have no version of "Primary", so they show it, with the switcher.',
				'Dutch pages show their own version of "Primary", "Hoofdmenu", without the switcher.',
				'Placing the switcher in the menu "Primary" again adds it there and in its versions.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);
	}

	public function test_finds_menu_items_shortcodes_and_blocks_in_posts(): void {
		$menu = (int) wp_create_nav_menu( 'Footer' );
		$item = (int) wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'   => MenuItem::TYPE,
				'menu-item-object' => MenuItem::TYPE,
				'menu-item-status' => 'publish',
			)
		);
		$post = self::factory()->post->create( array( 'post_content' => 'Read this in [sitechorus_switcher layout="links"]' ) );
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:sitechorus/switcher {"layout":"dropdown"} /-->',
			)
		);
		self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_content' => '[sitechorus_switcher]',
			)
		);
		wp_set_current_user( $this->admin );

		$found = $this->data( $this->api( 'GET', '/switcher/placements' ) )['found'];

		$this->assertContains(
			array(
				'kind' => 'menu_item',
				'menu' => $menu,
				'item' => $item,
			),
			$found
		);
		$this->assertContains(
			array(
				'kind' => 'shortcode',
				'post' => $post,
			),
			$found
		);
		$this->assertContains(
			array(
				'kind' => 'block',
				'post' => $page,
			),
			$found
		);
		$this->assertCount( 3, $found, 'Drafts do not count.' );

		// Each of them shows only where it is shown.
		$this->assertSame(
			array(
				sprintf( 'The switcher is in the content of "%s", so it shows on that page.', get_the_title( $post ) ),
				sprintf( 'The switcher is also in the content of "%s", so it shows on that page.', get_the_title( $page ) ),
				'The switcher is also in the menu "Footer", which is at no menu location of the theme, so it shows only where that menu is placed, such as in a widget.',
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);
	}

	public function test_a_navigation_menu_and_a_synced_pattern_show_it_wherever_they_are_used(): void {
		$navigation = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Header navigation',
				'post_content' => '<!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:sitechorus/switcher /-->',
			)
		);
		$pattern    = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Language links',
				'post_content' => '[sitechorus_switcher layout="links"]',
			)
		);
		wp_set_current_user( $this->admin );

		$this->assertSame(
			array(
				sprintf( 'The switcher is in the navigation menu "%s", so it shows wherever that menu is used.', get_the_title( $navigation ) ),
				sprintf( 'The switcher is also in the synced pattern "%s", so it shows wherever that pattern is used.', get_the_title( $pattern ) ),
			),
			$this->data( $this->api( 'GET', '/switcher/placements' ) )['sentences']
		);
	}

	public function test_placing_needs_manage_and_edit_theme_options(): void {
		add_role(
			'sitechorus_test_switcher_manager',
			'Manager',
			array(
				'read'                  => true,
				Capabilities::MANAGE    => true,
				Capabilities::TRANSLATE => true,
			)
		);
		$manager = self::factory()->user->create( array( 'role' => 'sitechorus_test_switcher_manager' ) );
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		switch_theme( 'twentytwentyfive' );

		wp_set_current_user( $manager );
		$this->assert_error( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) ), 403, 'sitechorus_forbidden' );
		$this->assertSame( 200, $this->api( 'GET', '/switcher/placements' )->get_status() );

		wp_set_current_user( $editor );
		$this->assert_error( $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) ), 403, 'sitechorus_forbidden' );

		get_role( 'sitechorus_test_switcher_manager' )->add_cap( 'edit_theme_options' );
		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'header' ) )->get_status() );
	}

	public function test_an_unknown_menu_is_not_found_and_a_bad_placement_is_invalid(): void {
		wp_set_current_user( $this->admin );

		$this->assert_error(
			$this->api(
				'POST',
				'/switcher/placements',
				array(),
				array(
					'placement' => 'menu',
					'menu_id'   => 999999,
				)
			),
			404,
			'sitechorus_menu_not_found'
		);
		$this->assertSame( 400, $this->api( 'POST', '/switcher/placements', array(), array( 'placement' => 'footer' ) )->get_status() );
	}

	/**
	 * The switcher block as a page of the main language shows it.
	 *
	 * @param string $attributes The block's attributes, as JSON.
	 * @return string
	 */
	private function rendered_switcher( string $attributes ): string {
		$this->go_to( home_url( '/' ) );

		return do_blocks( '<!-- wp:sitechorus/switcher ' . $attributes . ' /-->' );
	}

	/**
	 * A saved copy of the theme's header in a language.
	 *
	 * @param string $edition Edition ID.
	 * @param string $title   Title.
	 * @param string $content Block content.
	 * @return int Post ID.
	 */
	private function header_copy( string $edition, string $title, string $content ): int {
		$part = (int) EditionContext::creating_in(
			$edition,
			static fn () => wp_insert_post(
				array(
					'post_type'    => 'wp_template_part',
					'post_status'  => 'publish',
					'post_name'    => 'header',
					'post_title'   => $title,
					'post_content' => $content,
				)
			)
		);
		wp_set_post_terms( $part, array( 'twentytwentyfive' ), 'wp_theme' );
		wp_set_post_terms( $part, array( 'header' ), 'wp_template_part_area' );

		return $part;
	}

	/**
	 * The theme's header saved in German only, as a translator might have
	 * done, with a navigation block.
	 *
	 * @return int Post ID.
	 */
	private function german_header(): int {
		$part = (int) EditionContext::creating_in(
			'de',
			static fn () => wp_insert_post(
				array(
					'post_type'    => 'wp_template_part',
					'post_status'  => 'publish',
					'post_name'    => 'header',
					'post_title'   => 'Kopfzeile',
					'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--><!-- wp:navigation /--></div><!-- /wp:group -->',
				)
			)
		);
		wp_set_post_terms( $part, array( 'twentytwentyfive' ), 'wp_theme' );
		wp_set_post_terms( $part, array( 'header' ), 'wp_template_part_area' );

		return $part;
	}
}
