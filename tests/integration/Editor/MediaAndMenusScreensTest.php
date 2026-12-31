<?php
/**
 * Media texts on the attachment screen and menu versions on Appearance →
 * Menus.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Editor;

use SiteChorus\Editor\EditorForms;
use SiteChorus\Editor\MediaScreen;
use SiteChorus\Editor\MenuVersionsSection;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaVersions;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Tests\Support\EditorScreensTestCase;

final class MediaAndMenusScreensTest extends EditorScreensTestCase {

	use \SiteChorus\Tests\Support\ImageFixtures;

	public function tear_down(): void {
		unset( $GLOBALS['nav_menu_selected_id'] );

		parent::tear_down();
	}

	/**
	 * An image.
	 *
	 * @return int
	 */
	private function image(): int {
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'tomatoes.jpg',
				'post_title'     => 'tomatoes',
				'post_excerpt'   => 'In a raised bed',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'Tomato plants' );

		return $image;
	}

	public function test_the_attachment_screen_lists_each_other_language_with_the_main_texts_as_placeholders(): void {
		$image = $this->image();
		update_post_meta( $image, MediaTexts::META, array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ) );

		$html = $this->capture( static fn () => MediaScreen::render( get_post( $image ) ) );

		$this->assertStringContainsString( '<legend class="sc-label">German</legend>', $html );
		$this->assertStringContainsString( '<legend class="sc-label">French</legend>', $html );
		$this->assertMatchesRegularExpression( '/name="sitechorus_media_texts\[de\]\[alt\]" value="Tomatenpflanzen" maxlength="1000" placeholder="Tomato plants"/', $html );
		$this->assertMatchesRegularExpression( '/name="sitechorus_media_texts\[de\]\[caption\]"[^>]*placeholder="In a raised bed"><\/textarea>/', $html );
		$this->assertStringNotContainsString( '[en]', $html, 'The main language\'s texts are the file\'s own fields.' );
		$this->assertStringContainsString( 'lang="fr"', $html );
	}

	public function test_saving_the_attachment_saves_the_texts_after_its_nonce(): void {
		$image = $this->image();

		$_POST = array(
			MediaScreen::FIELD => array(
				'de' => array(
					'alt'         => 'Tomatenpflanzen',
					'caption'     => 'Im Hochbeet',
					'title'       => '',
					'description' => '',
				),
			),
		);
		MediaScreen::save( $image );
		$this->assertSame( '', get_post_meta( $image, MediaTexts::META, true ), 'Without the nonce nothing is saved.' );

		$_POST[ MediaScreen::NONCE ] = wp_create_nonce( MediaScreen::NONCE . '|' . $image );
		MediaScreen::save( $image );

		$this->assertSame(
			array(
				'de' => array(
					'alt'     => 'Tomatenpflanzen',
					'caption' => 'Im Hochbeet',
				),
			),
			get_post_meta( $image, MediaTexts::META, true )
		);
		$this->assertContains( 'media_texts_updated', $this->activity_actions() );

		// Emptied fields show the main language's text again.
		$_POST[ MediaScreen::FIELD ]['de']['caption'] = '';
		MediaScreen::save( $image );
		$this->assertSame( array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ), get_post_meta( $image, MediaTexts::META, true ) );

		// A text that is too long is refused and shown on the next screen.
		$_POST[ MediaScreen::FIELD ]['de']['alt'] = str_repeat( 'a', 1001 );
		MediaScreen::save( $image );
		$this->assertStringContainsString( 'longer than 1000 characters', $this->notice() );
		$this->assertSame( array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ), get_post_meta( $image, MediaTexts::META, true ) );
	}

	public function test_people_who_may_not_translate_save_nothing(): void {
		$image = $this->image();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$_POST = array(
			MediaScreen::NONCE => wp_create_nonce( MediaScreen::NONCE . '|' . $image ),
			MediaScreen::FIELD => array( 'de' => array( 'alt' => 'Tomatenpflanzen' ) ),
		);
		MediaScreen::save( $image );

		$this->assertSame( '', get_post_meta( $image, MediaTexts::META, true ) );
	}

	public function test_an_images_languages_offer_an_image_for_their_pages(): void {
		$logo    = $this->image_with_sizes( 'logo', 600, 200, array( 'title' => 'Logo' ) );
		$logo_de = $this->image_with_sizes( 'logo-de', 600, 200, array( 'title' => 'Logo "Deutsch"' ) );
		( new MediaVersionsService() )->set( Actor::system(), $logo, 'de', $logo_de );

		$html = $this->capture( static fn () => MediaScreen::render( get_post( $logo ) ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Image for German pages', $text );
		$this->assertStringContainsString( 'Logo "Deutsch"', $text );
		$this->assertStringContainsString( '<strong>Logo &quot;Deutsch&quot;</strong>', $html, 'The title is escaped.' );
		$this->assertMatchesRegularExpression( '/<input type="number" min="1" step="1" class="small-text" id="sitechorus-media-version-de" name="sitechorus_media_versions\[de\]" value="' . $logo_de . '"/', $html );
		$this->assertStringContainsString( 'ID of the image to show', $text );
		$this->assertStringContainsString( 'German pages show the image you choose here wherever this one appears, with this image\'s texts.', $text );
		$this->assertStringContainsString( 'data-sitechorus-media-version-actions hidden', $html, 'The media library buttons need JavaScript.' );
		$this->assertMatchesRegularExpression( '/Image for French pages.*The same image/s', $text );
		$this->assertStringContainsString( 'name="sitechorus_media_versions[fr]" value=""', $html );

		$version = $this->text( $this->capture( static fn () => MediaScreen::render( get_post( $logo_de ) ) ) );
		$this->assertStringContainsString( 'German pages show this image instead of "Logo". Open that image', $version );
		$this->assertStringNotContainsString( 'ID of the image to show', $version, 'A version has no versions of its own.' );

		$pdf = self::factory()->attachment->create_object(
			array(
				'file'           => 'menu.pdf',
				'post_status'    => 'inherit',
				'post_mime_type' => 'application/pdf',
			)
		);
		$this->assertStringNotContainsString( 'Image for', $this->text( $this->capture( static fn () => MediaScreen::render( get_post( $pdf ) ) ) ) );
	}

	public function test_saving_the_image_sets_and_removes_its_versions_after_its_nonce(): void {
		$logo    = $this->image_with_sizes( 'logo', 600, 200, array( 'title' => 'Logo' ) );
		$logo_de = $this->image_with_sizes( 'logo-de', 600, 200 );

		$_POST = array(
			MediaScreen::VERSIONS => array(
				'de' => (string) $logo_de,
				'fr' => '',
			),
		);
		MediaScreen::save( $logo );
		$this->assertTrue( MediaVersions::stored()->is_empty(), 'Without the nonce nothing is saved.' );

		$_POST[ MediaScreen::NONCE ] = wp_create_nonce( MediaScreen::NONCE . '|' . $logo );
		MediaScreen::save( $logo );
		$this->assertSame( $logo_de, MediaVersions::stored()->version_of( $logo, 'de' ) );
		$this->assertContains( 'media_version_changed', $this->activity_actions() );

		// The same image is refused and shown on the next screen.
		$_POST[ MediaScreen::VERSIONS ]['fr'] = (string) $logo;
		MediaScreen::save( $logo );
		$this->assertStringContainsString( 'must be another image', $this->notice() );
		$this->assertNull( MediaVersions::stored()->version_of( $logo, 'fr' ) );

		$_POST[ MediaScreen::VERSIONS ] = array( 'de' => '' );
		MediaScreen::save( $logo );
		$this->assertTrue( MediaVersions::stored()->is_empty(), 'An empty field shows the image itself again.' );
	}

	public function test_people_who_may_not_change_the_image_save_no_version(): void {
		$logo    = $this->image_with_sizes( 'logo', 600, 200 );
		$logo_de = $this->image_with_sizes( 'logo-de', 600, 200 );

		$translator = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $translator )->add_cap( Capabilities::TRANSLATE );
		wp_set_current_user( $translator );

		$_POST = array(
			MediaScreen::NONCE    => wp_create_nonce( MediaScreen::NONCE . '|' . $logo ),
			MediaScreen::VERSIONS => array( 'de' => (string) $logo_de ),
		);
		MediaScreen::save( $logo );

		$this->assertTrue( MediaVersions::stored()->is_empty(), 'Someone else\'s image.' );
	}

	/**
	 * A menu with a page that has a German version and one that has none.
	 *
	 * @return array{menu:int,about:int,club:int}
	 */
	private function menu(): array {
		$about = $this->post( 'About', array( 'post_type' => 'page' ) );
		$this->copy( $about );
		$club = $this->post( 'The garden club', array( 'post_type' => 'page' ) );
		$menu = wp_create_nav_menu( 'Main' );

		foreach ( array( $about, $club ) as $page ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'post_type',
					'menu-item-object'    => 'page',
					'menu-item-object-id' => $page,
					'menu-item-status'    => 'publish',
				)
			);
		}

		return array(
			'menu'  => (int) $menu,
			'about' => $about,
			'club'  => $club,
		);
	}

	public function test_the_menu_box_makes_a_version_and_reports_what_it_left_off(): void {
		$fixture = $this->menu();

		$GLOBALS['nav_menu_selected_id'] = $fixture['menu']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$html                            = $this->capture(
			static function (): void {
				MenuVersionsSection::render();
				EditorForms::print_forms();
			}
		);
		$text                            = $this->text( $html );

		$this->assertStringContainsString( 'Languages Versions of "Main" in your other languages.', $text );
		$this->assertStringContainsString( 'German No version yet. Make the German version', $text );
		$this->assertStringContainsString( 'French (Hidden) No version yet. Make the French version', $text );
		$this->assertMatchesRegularExpression( '/<form id="sitechorus-form-menu-version-term-' . $fixture['menu'] . '-de" method="post" action="[^"]*admin-post\.php" hidden>/', $html );

		$back = $this->submit( array( MenuVersionsSection::class, 'handle_translate' ), MenuVersionsSection::TRANSLATE, 'term', $fixture['menu'], array( 'edition' => 'de' ) );

		$this->assertStringContainsString( 'post.php', $back, 'It goes back where the form came from.' );
		$this->assertSame( 'Made the German version. Its links point to the translations. 1 item was left off because its page has no German version yet: "The garden club".', $this->notice() );

		$version = ( new MenuVersions() )->versions( $fixture['menu'] )['de'] ?? null;
		$this->assertIsInt( $version );

		$text = $this->text( $this->capture( array( MenuVersionsSection::class, 'render' ) ) );
		$this->assertStringContainsString( 'German Main (German) · Edit', $text );
		$this->assertStringContainsString( 'Unlink the German version? Both menus stay.', $text );

		$this->submit( array( MenuVersionsSection::class, 'handle_unlink' ), MenuVersionsSection::UNLINK, 'term', $fixture['menu'], array( 'edition' => 'de' ) );
		$this->assertSame( 'Unlinked. Both menus stay as they are.', $this->notice() );
		$this->assertArrayNotHasKey( 'de', ( new MenuVersions() )->versions( $fixture['menu'] ) );
		$this->assertInstanceOf( \WP_Term::class, get_term( $version ) );
	}

	public function test_a_menu_form_whose_address_to_go_back_to_is_not_text_still_makes_the_version_and_goes_to_the_menus(): void {
		$fixture = $this->menu();

		$back = $this->submit(
			array( MenuVersionsSection::class, 'handle_translate' ),
			MenuVersionsSection::TRANSLATE,
			'term',
			$fixture['menu'],
			array(
				'edition' => 'de',
				'back'    => array( 'x' ),
			)
		);

		$this->assertSame( admin_url( 'nav-menus.php' ), $back );
		$this->assertIsInt( ( new MenuVersions() )->versions( $fixture['menu'] )['de'] ?? null );
		$this->assertStringStartsWith( 'Made the German version.', $this->notice() );
	}

	public function test_a_version_names_its_menu_and_people_without_menu_rights_see_nothing(): void {
		$fixture = $this->menu();
		$this->submit( array( MenuVersionsSection::class, 'handle_translate' ), MenuVersionsSection::TRANSLATE, 'term', $fixture['menu'], array( 'edition' => 'de' ) );
		$version = ( new MenuVersions() )->versions( $fixture['menu'] )['de'];

		$GLOBALS['nav_menu_selected_id'] = $version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$this->assertStringContainsString( 'This is the German version of "Main". Edit the main menu', $this->text( $this->capture( array( MenuVersionsSection::class, 'render' ) ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( '', $this->capture( array( MenuVersionsSection::class, 'render' ) ) );
	}

	public function test_a_version_lists_the_texts_that_are_still_the_same_as_in_the_main_menu(): void {
		$fixture = $this->menu();

		foreach ( array(
			array(
				'menu-item-type'        => 'custom',
				'menu-item-url'         => 'https://example.com/shop/',
				'menu-item-title'       => 'Seeds & <b>tools</b>',
				'menu-item-description' => 'Everything for the beds',
			),
			array(
				'menu-item-type'   => MenuItem::TYPE,
				'menu-item-object' => MenuItem::TYPE,
				'menu-item-title'  => 'Language switcher',
			),
		) as $args ) {
			wp_update_nav_menu_item( $fixture['menu'], 0, $args + array( 'menu-item-status' => 'publish' ) );
		}

		$this->submit( array( MenuVersionsSection::class, 'handle_translate' ), MenuVersionsSection::TRANSLATE, 'term', $fixture['menu'], array( 'edition' => 'de' ) );
		$this->assertSame( 'Made the German version. Its links point to the translations. 1 item was left off because its page has no German version yet: "The garden club". 2 texts were copied as they are. Edit the German version to change them.', $this->notice(), 'The switcher\'s label and the page without a label of its own are not counted.' );

		$version = ( new MenuVersions() )->versions( $fixture['menu'] )['de'];

		$GLOBALS['nav_menu_selected_id'] = $version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$html                            = $this->capture( array( MenuVersionsSection::class, 'render' ) );

		$this->assertStringContainsString( 'This is the German version of "Main". Edit the main menu These texts are the same as in "Main": "Seeds & tools" the description of "Seeds & tools" Change them in this menu if they need a version in German. Unlink', $this->text( $html ) );
		$this->assertStringContainsString( '<li>&quot;Seeds &amp; tools&quot;</li>', $html, 'Texts are escaped.' );
		$this->assertStringNotContainsString( '<b>', $html );

		// Once the texts are changed in the version, nothing is listed.
		foreach ( wp_get_nav_menu_items( $version ) as $item ) {
			if ( 'custom' === $item->type ) {
				wp_update_post(
					array(
						'ID'           => $item->ID,
						'post_title'   => 'Saatgut & Werkzeug',
						'post_content' => 'Alles für die Beete',
					)
				);
			}
		}

		$text = $this->text( $this->capture( array( MenuVersionsSection::class, 'render' ) ) );
		$this->assertStringContainsString( 'This is the German version of "Main". Edit the main menu Unlink', $text );
		$this->assertStringNotContainsString( 'the same as in', $text );

		// The main menu's own screen lists no texts.
		$GLOBALS['nav_menu_selected_id'] = $fixture['menu']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Sets up the screen as WordPress does.
		$this->assertStringNotContainsString( 'the same as in', $this->text( $this->capture( array( MenuVersionsSection::class, 'render' ) ) ) );
	}
}
