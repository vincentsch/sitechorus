<?php
/**
 * The Languages screen.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\LanguageChoices;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\Menu;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\FakeAiClient;
use SiteChorus\Tests\Support\FakeUnSpar;
use SiteChorus\Tests\Support\HttpRecorder;
use WPDieException;

final class LanguagesScreenTest extends EditionsTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->set_permalink_structure( '/%postname%/' );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		LanguagesScreen::handle();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();

		parent::tear_down();
	}

	private function submit( array $fields ): ?string {
		$_POST    = $fields + array( 'sitechorus_languages_nonce' => wp_create_nonce( 'sitechorus_languages' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return LanguagesScreen::handle();
	}

	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Screens::LANGUAGES );
		ob_start();

		try {
			LanguagesScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	public function test_the_menu_puts_the_overview_first_and_keeps_the_languages_address(): void {
		global $submenu, $menu;

		set_current_screen( 'dashboard' );
		Menu::register();

		$this->assertSame( array( 'Overview', 'Languages', 'Translations', 'Strings', 'Jobs', 'Activity', 'Settings' ), array_column( $submenu[ Screens::OVERVIEW ], 0 ) );
		$this->assertSame( array( Screens::OVERVIEW, Screens::LANGUAGES, Screens::TRANSLATIONS, Screens::STRINGS, Screens::JOBS, Screens::ACTIVITY, Screens::SETTINGS ), array_column( $submenu[ Screens::OVERVIEW ], 2 ) );
		$this->assertContains( Screens::OVERVIEW, array_column( $menu, 2 ) );
		$this->assertSame( 10, has_action( 'load-toplevel_page_sitechorus', array( OverviewScreen::class, 'on_load' ) ) );
		$this->assertSame( 10, has_action( 'load-sitechorus_page_sitechorus-languages', array( LanguagesScreen::class, 'on_load' ) ) );

		// Hidden screens keep Settings highlighted.
		$_GET = array( 'page' => 'sitechorus-connect' );
		$this->assertSame( Screens::OVERVIEW, Menu::parent_file( 'admin.php' ) );
		$this->assertSame( Screens::SETTINGS, Menu::submenu_file( null ) );
	}

	/**
	 * The hidden screens, the entry each keeps highlighted and its title.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public function hidden_screens(): array {
		return array(
			'side by side' => array( Screens::COMPARE, Screens::TRANSLATIONS, 'Side by side' ),
			'what changed' => array( Screens::CHANGES, Screens::TRANSLATIONS, 'What changed' ),
			'connect'      => array( 'sitechorus-connect', Screens::SETTINGS, 'Connect a tool' ),
		);
	}

	/**
	 * The steps of WordPress's admin.php, admin-header.php and
	 * menu-header.php that choose the title and the open menu.
	 *
	 * @dataProvider hidden_screens
	 *
	 * @param string $page        Screen.
	 * @param string $highlighted The entry that stays highlighted.
	 * @param string $name        The screen's title.
	 */
	public function test_a_hidden_screen_has_a_title_and_keeps_the_menu_open( string $page, string $highlighted, string $name ): void {
		global $menu, $submenu, $parent_file, $submenu_file, $pagenow, $plugin_page, $title;

		$before      = array( $menu, $submenu, $parent_file, $submenu_file, $pagenow, $plugin_page, $title );
		$_GET        = array( 'page' => $page );
		$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The request the test builds.
		$plugin_page = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The same.
		$title       = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The same.
		$menu        = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A request builds the menu once.
		$submenu     = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The same.

		try {
			// The tests' requests are not in wp-admin, where these are hooked.
			add_filter( 'parent_file', array( Menu::class, 'parent_file' ) );
			add_filter( 'submenu_file', array( Menu::class, 'submenu_file' ) );
			Menu::register();
			do_action( 'load-' . get_plugin_page_hook( $page, 'admin.php' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's own hook, as admin.php runs it.

			$this->assertSame( $name, get_admin_page_title() );

			$parent_file  = apply_filters( 'parent_file', $parent_file ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- As menu-header.php does.
			$submenu_file = apply_filters( 'submenu_file', $submenu_file, $parent_file ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The same.
			get_admin_page_parent();

			$this->assertSame( Screens::OVERVIEW, $parent_file );
			$this->assertSame( $highlighted, $submenu_file );
		} finally {
			list( $menu, $submenu, $parent_file, $submenu_file, $pagenow, $plugin_page, $title ) = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Back as it was.
		}
	}

	public function test_adding_a_language_from_the_bundled_list(): void {
		$add = $this->render( array( 'view' => 'add' ) );

		$this->assertStringContainsString( 'data-sitechorus-dialog-body', $add );
		$this->assertStringContainsString( 'Search languages', $add );
		$this->assertStringContainsString( 'value="de"', $add );
		$this->assertMatchesRegularExpression( '/Common.*Deutsch.*All languages/s', $this->text( $add ) );
		$this->assertStringContainsString( '(Already added. Choose it to add a region.)', $add, 'English is the main language: only a region of it can be added.' );
		$this->assertStringContainsString( 'English (United Kingdom)', $add, 'The region select lists the regional variants.' );
		$this->assertStringContainsString( 'Nothing changes for visitors until you go live.', $add );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'add',
				'language'          => 'de',
				'address_mode'      => 'prefix',
				'prefix'            => '',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus-languages&notice=added&edition=de', (string) $redirect );
		$german = ( new EditionRegistry() )->get( 'de' );
		$this->assertSame( 'German', $german->name );
		$this->assertSame( 'Deutsch', $german->native_name );
		$this->assertSame( 'de_DE', $german->locale );
		$this->assertSame( 'de', $german->address->prefix );
		$this->assertSame( 'hidden', $german->state );

		$html = $this->render(
			array(
				'notice'  => 'added',
				'edition' => 'de',
			)
		);
		$this->assertStringContainsString( 'Added German. It stays hidden until you make it live.', $html );
		$this->assertStringContainsString( 'sc-pill--hidden', $html );
		$this->assertStringContainsString( 'example.org/de/', $html );
		$this->assertStringContainsString( '0 of 1', $html );
		$this->assertStringContainsString( 'lang="de" dir="ltr">Deutsch', $html );
		$this->assertStringContainsString( 'view=launch&#038;edition=de', $html );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ), 'One primary action: Go live with German.' );
		// The command line disclosure names the commands as they are.
		$this->assertStringNotContainsString( 'edition', strtolower( $this->text( (string) preg_replace( '#<details class="sc-command-line".*?</details>#s', '', $html ) ) ), 'People read "language", never "edition".' );
		$this->assertStringContainsString( 'wp sitechorus editions list', $html, 'The footer names the command.' );
		$this->assertSame( array(), HttpRecorder::urls(), 'The screen makes no external requests.' );
	}

	public function test_a_region_sets_tag_language_files_names_and_prefix(): void {
		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'add',
				'language'          => 'fr',
				'region'            => 'fr-CA',
				'address_mode'      => 'prefix',
				'from'              => 'overview',
			)
		);

		$this->assertStringContainsString( 'page=sitechorus&notice=added&edition=fr-ca', (string) $redirect, 'From the Overview it goes back there.' );
		$french = ( new EditionRegistry() )->get( 'fr-ca' );
		$this->assertSame( 'fr-CA', $french->language );
		$this->assertSame( 'fr_CA', $french->locale );
		$this->assertSame( 'French (Canada)', $french->name );
		$this->assertSame( 'fr-ca', $french->address->prefix );
	}

	public function test_a_region_of_a_language_the_site_has(): void {
		$german = array(
			'sitechorus_action' => 'add',
			'language'          => 'de',
			'address_mode'      => 'prefix',
		);
		$this->assertStringContainsString( 'edition=de', (string) $this->submit( $german ) );

		$add = $this->render( array( 'view' => 'add' ) );
		$this->assertMatchesRegularExpression( '/value="de"(?![^>]*disabled)[^>]* data-added /', $add, 'German can be chosen again, for a region.' );
		$this->assertMatchesRegularExpression( '/value="fr"(?![^>]* data-added)/', $add );

		// Without a region there is nothing to add.
		$this->assertNull( $this->submit( $german ) );
		$html = $this->render( array( 'view' => 'add' ) );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-region-error">German is already on your site. To add it for another country, choose a region, such as Austria.</p>', $html );
		$this->assertStringContainsString( '<details class="sc-more" data-sitechorus-region open>', $html );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-region"[^>]*aria-invalid="true" aria-describedby="sitechorus-region-error"/', $html );
		$this->assertStringNotContainsString( 'id="sitechorus-language-error"', $html, 'The language was fine.' );

		$redirect = $this->submit(
			array(
				'region' => 'de-AT',
				'prefix' => 'at',
			) + $german
		);
		$this->assertStringContainsString( 'notice=added&edition=de-at', (string) $redirect );
		$austria = ( new EditionRegistry() )->get( 'de-at' );
		$this->assertSame( array( 'de-AT', 'German (Austria)', 'at' ), array( $austria->language, $austria->name, $austria->address->prefix ) );

		$add = $this->render( array( 'view' => 'add' ) );
		$this->assertMatchesRegularExpression( '/<option value="de-AT"[^>]*disabled[^>]*>Austria \(already added\)</', $add );
		$this->assertMatchesRegularExpression( '/<option value="de-CH"(?![^>]*disabled)[^>]*>Switzerland</', $add );
	}

	public function test_a_language_whose_regions_are_all_on_the_site_cannot_be_chosen(): void {
		$language = null;

		foreach ( LanguageChoices::languages() as $tag => $row ) {
			if ( 1 === count( LanguageChoices::regions( $tag ) ) ) {
				$language = $row;
				break;
			}
		}

		$this->assertNotNull( $language, 'The table has a language with one region.' );
		$region = (string) array_key_first( LanguageChoices::regions( $language['tag'] ) );

		foreach ( array( '', $region ) as $chosen ) {
			$this->assertNotNull(
				$this->submit(
					array(
						'sitechorus_action' => 'add',
						'language'          => $language['tag'],
						'region'            => $chosen,
						'address_mode'      => 'prefix',
					)
				)
			);
		}

		$this->assertMatchesRegularExpression( '/value="' . $language['tag'] . '"[^>]*disabled/', $this->render( array( 'view' => 'add' ) ) );
	}

	public function test_searching_the_list_without_javascript(): void {
		$html = $this->render(
			array(
				'view' => 'add',
				'q'    => 'deutsch',
			)
		);

		$this->assertStringContainsString( 'value="de"', $html );
		$this->assertStringNotContainsString( 'value="fr"', $html );

		// From the start of a word: "eng" finds English, not Bengali.
		$html = $this->render(
			array(
				'view' => 'add',
				'q'    => 'eng',
			)
		);
		$this->assertStringContainsString( 'value="en"', $html );
		$this->assertStringNotContainsString( 'value="bn"', $html );

		$this->assertStringContainsString(
			'value="pt-BR"',
			$this->render(
				array(
					'view' => 'add',
					'q'    => 'pt-br',
				)
			)
		);

		// A country finds the languages it is a region of.
		$html = $this->render(
			array(
				'view' => 'add',
				'q'    => 'Austria',
			)
		);
		$this->assertStringContainsString( 'value="de"', $html );
		$this->assertStringNotContainsString( 'value="fr"', $html );
		$this->assertStringContainsString(
			'No language matches.',
			$this->render(
				array(
					'view' => 'add',
					'q'    => 'klingon',
				)
			)
		);
	}

	public function test_a_taken_prefix_is_marked_on_its_field(): void {
		$this->add_edition( 'de', 'German' );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'add',
				'language'          => 'fr',
				'address_mode'      => 'prefix',
				'prefix'            => 'de',
			)
		);

		$this->assertNull( $redirect );
		$this->assertFalse( ( new EditionRegistry() )->has( 'fr' ) );

		$html = $this->render();
		$this->assertStringContainsString( 'Add a language', $html );
		$this->assertStringContainsString( '<div class="notice notice-error sitechorus-notice"><p>Another language already uses this prefix.', $html, 'The notice and the marked field.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-prefix"[^>]*aria-invalid="true"/', $html );
		$this->assertStringContainsString( 'id="sitechorus-prefix-error">Another language already uses this prefix.', $html );
		$this->assertStringContainsString( 'value="de" data-sitechorus-prefix', $html, 'The submitted prefix is shown again.' );
		$this->assertMatchesRegularExpression( '/value="fr" checked/', $html, 'The chosen language stays chosen.' );
	}

	public function test_adding_without_choosing_a_language_is_refused(): void {
		$this->assertNull( $this->submit( array( 'sitechorus_action' => 'add' ) ) );

		$html = $this->render();
		$this->assertStringContainsString( 'id="sitechorus-language-error">Choose a language from the list.', $html );
		$this->assertMatchesRegularExpression( '/class="sc-langlist"[^>]*aria-invalid="true"/', $html );
	}

	public function test_a_failed_language_files_install_still_adds_the_language(): void {
		$this->assertSame( current_user_can( 'install_languages' ), str_contains( $this->render( array( 'view' => 'add' ) ), 'name="install_files"' ) );

		if ( ! current_user_can( 'install_languages' ) ) {
			$this->markTestSkipped( 'Installing languages needs a super admin on a network.' );
		}

		// WordPress.org answers, but not with the list of translations.
		$unavailable = static fn ( $response, $args, string $url ) => str_contains( $url, 'api.wordpress.org/translations' )
			? array(
				'headers'  => array(),
				'body'     => 'Service unavailable',
				'response' => array(
					'code'    => 503,
					'message' => 'Service Unavailable',
				),
				'cookies'  => array(),
				'filename' => null,
			)
			: $response;
		add_filter( 'pre_http_request', $unavailable, 2, 3 );
		delete_site_transient( 'available_translations' );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'add',
				'language'          => 'nl',
				'address_mode'      => 'prefix',
				'install_files'     => '1',
			)
		);

		$this->assertStringContainsString( 'notice=added_files_failed', (string) $redirect );
		$this->assertTrue( ( new EditionRegistry() )->has( 'nl' ) );
		$this->assertNotSame( array(), HttpRecorder::urls(), 'WordPress\'s installer asked WordPress.org, which did not answer.' );
		$this->assertSame( array(), array_filter( HttpRecorder::urls(), static fn ( string $url ): bool => ! str_contains( $url, 'wordpress.org' ) ) );

		$html = $this->render(
			array(
				'notice'  => 'added_files_failed',
				'edition' => 'nl',
			)
		);
		$this->assertStringContainsString( 'Added Dutch. It stays hidden until you make it live. WordPress\'s language files for Dutch (nl_NL) could not be installed', html_entity_decode( $html, ENT_QUOTES ) );
		$this->assertStringContainsString( 'value="install_files"', $html, 'The missing files warning offers Install again.' );

		HttpRecorder::reset();
		$this->assertStringContainsString(
			'notice=install_failed',
			(string) $this->submit(
				array(
					'sitechorus_action' => 'install_files',
					'edition'           => 'nl',
				)
			)
		);
		$this->assertStringContainsString(
			'could not be installed. WordPress.org did not answer.',
			html_entity_decode(
				$this->render(
					array(
						'notice'  => 'install_failed',
						'edition' => 'nl',
					)
				),
				ENT_QUOTES
			)
		);

		// "Install all" tries every language whose files are missing.
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'install_files',
				'edition'           => '',
			)
		);
		$this->assertStringContainsString( 'notice=install_failed', $redirect );
		$this->assertStringContainsString( 'failed=2', $redirect );
		$this->assertStringContainsString(
			'The language files for 2 languages could not be installed. WordPress.org did not answer. Try again later.',
			$this->text(
				$this->render(
					array(
						'notice' => 'install_failed',
						'failed' => '2',
					)
				)
			)
		);

		// From the Overview, the Overview tells how it went.
		$redirect = (string) $this->submit(
			array(
				'sitechorus_action' => 'install_files',
				'edition'           => '',
				'from'              => 'overview',
			)
		);
		$this->assertStringContainsString( 'page=sitechorus&notice=install_failed', $redirect );
	}

	public function test_editing_a_language_with_its_flag_and_rules(): void {
		$this->add_edition( 'de', 'German', false, array( 'native_name' => 'Deutsch' ) );

		$html = $this->render(
			array(
				'view'    => 'edit',
				'edition' => 'de',
			)
		);
		$this->assertStringContainsString( '<h1>German</h1>', $html );
		$this->assertStringContainsString( 'How German is named and where it lives.', $html );
		$this->assertStringContainsString( 'Name in German itself', $html );
		$this->assertStringContainsString( '<option value="" selected=\'selected\'>None</option>', $html );
		$this->assertStringContainsString( 'value="at"', $html );
		// Flags are named as people know them, also those that are not a country's.
		$this->assertStringContainsString( '<option value="es-ct">Catalonia</option>', $html );
		$this->assertStringContainsString( '<option value="arab">Arabic (Arab League)</option>', $html );
		$this->assertStringContainsString( '<option value="gb-wls">Wales</option>', $html );
		$this->assertStringNotContainsString( '(ES-CT)', $html );
		$this->assertStringNotContainsString( '(ARAB)', $html );
		$this->assertStringContainsString( 'Show the original, hidden from search engines', $html );
		$this->assertStringNotContainsString( 'Show the original as a market page', $html, 'Only with a market.' );
		$this->assertStringContainsString( 'Only mark as outdated', $html );
		$this->assertStringContainsString( 'What happens when an original changes and a translation source updates the translation, in a run you start or in an automatic update.', $html, 'The rules say when they apply: in every run that updates.' );
		$this->assertStringNotContainsString( 'This applies when automatic updates are turned on', $html );
		foreach ( Edition::UPDATE_RULES as $rule ) {
			$this->assertStringContainsString( esc_html( Labels::update_rule_text( $rule ) ), $html, "The {$rule} rule says what it does, in the API's words." );
			$this->assertStringNotContainsString( esc_html( Labels::update_rule_scope() ), $html, 'Only the API adds what the rule does not cover.' );
		}
		$this->assertStringContainsString( 'Austria', $html, 'The region select lists the German variants.' );
		$this->assertStringContainsString( 'Move up', $html );

		// One Save: the header's on wide screens, the bar at the bottom of the form under 783 px.
		$this->assertMatchesRegularExpression( '/<button type="submit" form="sitechorus-edit-form" class="button button-primary sc-head-action">Save<\/button>/', $html );
		$this->assertMatchesRegularExpression( '/<div class="sc-sticky-bar sc-edit-save">.*<button type="submit" class="button button-primary">Save<\/button><\/div><\/form>/s', $html );
		$this->assertMatchesRegularExpression( '/<div class="sc-stack sc-edit-language"><form [^>]*id="sitechorus-edit-form"/', $html, 'The cards after the form keep the space between cards.' );
		// With JavaScript a change brings up the "Unsaved changes" bar: hidden until then, and the last part of the page so it stays below the cards after the form.
		$this->assertMatchesRegularExpression( '/Move up.*<div class="sc-sticky-bar sc-unsaved-bar" data-sitechorus-unsaved="sitechorus-edit-form" hidden><span class="sc-grow"><strong>Unsaved changes<\/strong><\/span><button type="submit" form="sitechorus-edit-form" class="button button-primary">Save<\/button><\/div><\/div>/s', $html );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'save',
				'edition'           => 'de',
				'name'              => 'German',
				'native_name'       => 'Deutsch',
				'tag'               => 'de',
				'locale'            => 'de_DE',
				'direction'         => 'ltr',
				'flag'              => 'at',
				'address_mode'      => 'prefix',
				'prefix'            => 'deutsch',
				'content_policy'    => 'fallback',
				'update_rule'       => 'draft',
				'region'            => 'de-AT',
			)
		);

		$this->assertStringContainsString( 'notice=saved', (string) $redirect );
		$german = ( new EditionRegistry() )->get( 'de' );
		$this->assertSame( 'at', $german->flag );
		$this->assertSame( 'deutsch', $german->address->prefix );
		$this->assertSame( 'fallback', $german->content_policy );
		$this->assertSame( 'draft', $german->update_rule );
		$this->assertSame( 'de-AT', $german->language );
		$this->assertSame( 'de_AT', $german->locale );
		$this->assertSame( 'German', $german->name, 'The name stays as written.' );

		$this->submit(
			array(
				'sitechorus_action' => 'save',
				'edition'           => 'de',
				'name'              => 'German',
				'native_name'       => 'Deutsch',
				'tag'               => 'de-AT',
				'locale'            => 'de_AT',
				'flag'              => '',
				'address_mode'      => 'prefix',
				'prefix'            => 'deutsch',
				'update_rule'       => 'draft',
			)
		);
		$this->assertNull( ( new EditionRegistry() )->get( 'de' )->flag, '"None" removes the flag.' );
	}

	public function test_the_edit_page_shows_how_the_language_is_translated_and_links_to_its_notes(): void {
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language' => 'en-GB',
				'locale'   => 'en_GB',
			)
		);
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'translation_notes' => array(
					'en-gb' => array(
						'form_of_address' => 'formal',
						'instructions'    => 'Use British spelling & keep "SiteChorus".',
					),
				),
			)
		);

		$html = $this->render(
			array(
				'view'    => 'edit',
				'edition' => 'en-gb',
			)
		);
		$card = (string) strstr( (string) strstr( $html, 'id="sitechorus-notes-title"' ), 'id="sitechorus-order-title"', true );

		$this->assertNotSame( '', $card, 'The card comes after the form and before Order.' );
		$this->assertMatchesRegularExpression( '/<\/form>.*id="sitechorus-notes-title".*id="sitechorus-order-title"/s', $html );
		$this->assertStringContainsString( '>Translation notes<', $card );
		$this->assertStringContainsString( 'What SiteChorus asks every translation source for English (UK) pages:', $card );
		$this->assertStringContainsString( '<ul class="sc-settings-list sc-translator-lines" lang="en"><li>Address the reader in the formal form.</li><li>The readers live in this country or region: United Kingdom.</li>', $card );
		$this->assertStringContainsString( '<li>Instructions from the site: Use British spelling &amp; keep &quot;SiteChorus&quot;.</li>', $card, 'The site\'s words are escaped.' );
		$this->assertStringContainsString( 'href="' . esc_url( SettingsScreen::url( array( 'tab' => 'general' ) ) . '#sitechorus-notes-en-gb' ) . '"', $card );
		$this->assertStringContainsString( '>Change the translation notes for English (UK)<', $card );
		$this->assertStringNotContainsString( 'name="translation_notes', $html, 'The page shows the lines and never saves notes.' );

		$main = $this->render(
			array(
				'view'    => 'edit',
				'edition' => 'en',
			)
		);
		$this->assertStringNotContainsString( 'id="sitechorus-notes-title"', $main, 'The main language has no card.' );
	}

	public function test_a_dialog_closes_with_the_icon_button_of_the_translate_dialog(): void {
		$html = $this->render( array( 'view' => 'add' ) );

		$this->assertMatchesRegularExpression( '#<a class="sc-dialog-close" href="[^"]*page=sitechorus-languages" data-sitechorus-dialog-close><svg [^>]*aria-hidden="true" focusable="false"><path d="[^"]+"/></svg><span class="screen-reader-text">Close</span></a>#', $html );
		$this->assertStringNotContainsString( '&times;', $html, 'No underlined letter as the close button.' );
	}

	public function test_the_remove_card_is_named_by_its_disclosure_alone(): void {
		$this->add_edition( 'de', 'German' );

		$html = $this->render(
			array(
				'view'    => 'edit',
				'edition' => 'de',
			)
		);

		$this->assertStringContainsString( '<section class="sc-card sc-card--pad sc-stack" aria-labelledby="sitechorus-remove-title"><details class="sc-more" id="sitechorus-language-remove" data-sitechorus-remember="language-remove"><summary id="sitechorus-remove-title">Remove this language</summary>', $html );
		$this->assertSame( 1, substr_count( $html, '>Remove this language<' ), 'No title says the same above the disclosure.' );
	}

	public function test_the_update_card_says_whether_automatic_updates_are_on_and_with_which_sources(): void {
		$this->add_edition( 'de', 'German' );
		$card    = function (): string {
			$html = $this->render(
				array(
					'view'    => 'edit',
					'edition' => 'de',
				)
			);

			return (string) strstr( (string) strstr( $html, 'id="sitechorus-updates-title"' ), '</fieldset>', true );
		};
		$sources = esc_url( SettingsScreen::url( array( 'tab' => 'sources' ) ) );

		// Off: the way to turn them on, in Translation sources.
		$off = $card();
		$this->assertStringContainsString( '>When a translation is updated<', $off );
		$this->assertStringNotContainsString( '>Automatic updates<', $off, 'The card does not turn automatic updates on, so it is not named after them.' );
		$this->assertStringContainsString( '<p data-sitechorus-auto-update-line>Automatic updates are off. <a href="' . $sources . '">Turn them on<span class="screen-reader-text"> in Translation sources</span></a></p>', $off );

		// On with two sources that can run: both are named, in the order sources are shown, whichever was turned on first.
		$ai      = new FakeAiClient();
		$install = static function ( array $sources ) use ( $ai ): array {
			$sources[ WordPressAiSource::ID ] = new WordPressAiSource( $ai );

			return $sources;
		};
		add_filter( 'sitechorus_sources', $install );
		( new Account() )->save_key( 'abc:fx', $this->admin, null, null );
		$auto     = array(
			'on'    => true,
			'by'    => $this->admin,
			'since' => '2026-12-01T09:00:00+00:00',
		);
		$settings = ( new SettingsStore() )->get();
		( new SettingsStore() )->save( $settings->with_auto_update( 'deepl', $auto )->with_auto_update( 'wordpress-ai', $auto ) );

		try {
			$on = $card();
		} finally {
			remove_filter( 'sitechorus_sources', $install );
		}

		$this->assertMatchesRegularExpression( '#<p data-sitechorus-auto-update-line>Automatic updates: on with WordPress AI and DeepL\. <a href="' . preg_quote( $sources, '#' ) . '">Change<span class="screen-reader-text"> automatic updates</span></a></p>#', $on );

		// Under "Only mark as outdated" nothing is sent, and the line says so.
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'flag_only' ) );
		$flag = $card();
		$this->assertStringContainsString( '<p data-sitechorus-auto-update-line>Updates only mark German translations as outdated, so nothing is sent to a translation source.</p>', $flag );
		$this->assertStringNotContainsString( 'Automatic updates: on', $flag );
	}

	public function test_the_update_line_names_only_the_sources_that_can_run_and_says_which_cannot(): void {
		$this->add_edition( 'de', 'German' );
		$line    = function (): string {
			$html = $this->render(
				array(
					'view'    => 'edit',
					'edition' => 'de',
				)
			);

			return (string) strstr( (string) strstr( $html, '<p data-sitechorus-auto-update-line>' ), '</p>', true ) . '</p>';
		};
		$change  = '<a href="' . esc_url( SettingsScreen::url( array( 'tab' => 'sources' ) ) ) . '">Change<span class="screen-reader-text"> automatic updates</span></a></p>';
		$auto    = array(
			'on'    => true,
			'by'    => $this->admin,
			'since' => '2026-12-01T09:00:00+00:00',
		);
		$ai      = new FakeAiClient();
		$install = static function ( array $sources ) use ( $ai ): array {
			$sources[ WordPressAiSource::ID ] = new WordPressAiSource( $ai );

			return $sources;
		};

		// UnSpar is connected; WordPress AI runs on a WordPress 7.0 that lost its AI client.
		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		$unspar = new FakeUnSpar();
		$unspar->install();
		add_filter( 'sitechorus_sources', $install );
		$ai->available = false;
		$ai->version   = '7.0';

		try {
			( new UnSparService() )->connect_with_key( Actor::current(), $unspar->add_key(), false );
			$settings = ( new SettingsStore() )->get();
			( new SettingsStore() )->save( $settings->with_auto_update( 'wordpress-ai', $auto )->with_auto_update( 'unspar', $auto ) );

			$this->assertSame( '<p data-sitechorus-auto-update-line>Automatic updates: on with UnSpar. WordPress AI cannot run on this site. ' . $change, $line(), 'Only the source that can run is named as working.' );

			// A WordPress before 7.0 cannot run it either.
			$ai->version = '6.9';
			$this->assertSame( '<p data-sitechorus-auto-update-line>Automatic updates: on with UnSpar. WordPress AI cannot run on this site. ' . $change, $line() );

			// DeepL is on, but DeepL refused its key: it is not named as working either, and the line says why nothing goes there.
			( new Account() )->save_key( 'abc:fx', $this->admin, null, null );
			( new Account() )->mark_refused();
			( new SettingsStore() )->save( ( new SettingsStore() )->get()->with_auto_update( 'deepl', $auto ) );
			$this->assertSame( '<p data-sitechorus-auto-update-line>Automatic updates: on with UnSpar. WordPress AI cannot run on this site. DeepL is not ready, so it updates nothing. ' . $change, $line() );

			// When no source that is on can run, no translation is updated automatically.
			( new UnSparService() )->disconnect( Actor::current(), false );
			$this->assertSame( '<p data-sitechorus-auto-update-line>No translation is updated automatically. WordPress AI cannot run on this site. DeepL and UnSpar are not ready, so they update nothing. ' . $change, $line() );

			// WordPress AI that was not tested yet can still run, as Settings says: it is named.
			$ai->available = true;
			$ai->version   = null;
			$this->assertSame( '<p data-sitechorus-auto-update-line>Automatic updates: on with WordPress AI. DeepL and UnSpar are not ready, so they update nothing. ' . $change, $line() );
		} finally {
			remove_filter( 'sitechorus_sources', $install );
			$unspar->uninstall();
		}
	}

	public function test_the_import_from_polylang_is_offered_under_the_languages_while_its_data_is_there(): void {
		$this->add_edition( 'de', 'German', true );
		update_option(
			\SiteChorus\Import\Polylang\PolylangDetector::CACHE,
			array(
				'found'   => true,
				'checked' => time(),
			)
		);

		$html = $this->render();
		$this->assertStringContainsString( 'This site has Polylang data.', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/<p class="sc-muted sc-polylang-link">.*Import from Polylang<\/a><\/p>/s', $html );

		update_option(
			\SiteChorus\Import\Polylang\PolylangDetector::CACHE,
			array(
				'found'   => false,
				'checked' => time(),
			)
		);
		$this->assertStringNotContainsString( 'Import from Polylang', $this->render() );
	}

	public function test_a_refused_edit_marks_the_failing_field(): void {
		$this->add_edition( 'de', 'German', false );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'save',
					'edition'           => 'de',
					'name'              => 'German',
					'tag'               => 'de_DE',
					'locale'            => 'de_DE',
					'address_mode'      => 'prefix',
					'prefix'            => 'de',
				)
			)
		);

		$html = $this->render();
		$this->assertStringContainsString( '<h1>German</h1>', $html );
		$this->assertMatchesRegularExpression( '/id="sitechorus-tag"[^>]*aria-invalid="true"/', $html );
		$this->assertStringContainsString( 'id="sitechorus-tag-error">The language tag is not valid.', $html );
		$this->assertStringContainsString( 'value="de_DE"', $html );
		$this->assertStringContainsString( '<details class="sc-more" id="sitechorus-language-technical" data-sitechorus-remember="language-technical" open>', $html, 'The disclosure with the field opens.' );
		$this->assertStringContainsString( 'data-sitechorus-unsaved="sitechorus-edit-form" data-sitechorus-unsaved-start hidden', $html, 'The fields hold changes that are not saved yet.' );
	}

	public function test_reordering_by_drag_and_with_move_buttons(): void {
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );

		$html = $this->render();
		$this->assertStringContainsString( 'data-sitechorus-reorder="editions"', $html );
		$this->assertStringContainsString( 'data-sitechorus-reorder-form="editions"', $html );

		$_POST['editions'] = array( 'en', 'fr', 'de' );
		$this->assertStringContainsString(
			'notice=reordered',
			(string) $this->submit(
				array(
					'sitechorus_action' => 'reorder',
					'editions'          => array( 'en', 'fr', 'de' ),
				)
			)
		);
		$this->assertSame( array( 'en', 'fr', 'de' ), array_map( static fn ( $edition ): string => $edition->id, ( new EditionRegistry() )->all() ) );

		$this->submit(
			array(
				'sitechorus_action' => 'move_up',
				'edition'           => 'de',
			)
		);
		$this->assertSame( array( 'en', 'de', 'fr' ), array_map( static fn ( $edition ): string => $edition->id, ( new EditionRegistry() )->all() ) );

		$this->submit(
			array(
				'sitechorus_action' => 'move_down',
				'edition'           => 'en',
			)
		);
		$this->assertSame( array( 'de', 'en', 'fr' ), array_map( static fn ( $edition ): string => $edition->id, ( new EditionRegistry() )->all() ) );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'reorder',
					'editions'          => array( 'en' ),
				)
			)
		);
		$this->assertStringContainsString( 'List every language ID exactly once', $this->render() );
	}

	/**
	 * The Go live dialog's facts, each with whether "Change" follows it.
	 *
	 * @param string $edition Edition ID.
	 * @return array<string,bool> By sentence.
	 */
	private function go_live_facts( string $edition ): array {
		$html = $this->render(
			array(
				'view'    => 'launch',
				'edition' => $edition,
			)
		);
		$this->assertSame( 1, preg_match( '#<ul class="sc-facts">(.*?)</ul>#s', $html, $list ), $html );
		preg_match_all( '#<li>(.*?)</li>#s', $list[1], $items );

		$facts = array();
		foreach ( $items[1] as $item ) {
			$sentence                   = $this->text( (string) preg_replace( array( '#<span class="sc-muted" aria-hidden="true">&bull;</span>#', '#<a [^>]*>.*?</a>#s' ), '', $item ) );
			$facts[ trim( $sentence ) ] = str_contains( $item, '>Change<span class="screen-reader-text"> what happens when a page is not translated</span></a>' );
		}

		return $facts;
	}

	public function test_go_live_puts_change_after_the_sentence_about_what_the_content_policy_does(): void {
		$this->add_edition( 'de', 'German', false );
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		// A page and the default category missing: "Change" follows the pages and posts.
		$facts = $this->go_live_facts( 'de' );
		$this->assertTrue( $facts['Visitors will see 0 of 1 page or post in German. 1 is missing. They are left out of German pages.'] );
		$this->assertFalse( $facts['1 category or tag has no German version yet, so German pages leave it out, also in menus.'] );
		$this->assertSame( 1, array_sum( $facts ), 'One link.' );

		// Only the category missing: it follows the sentence about categories and tags.
		$german = EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $source ),
				array( 'id' => $german ),
			)
		);
		$facts = $this->go_live_facts( 'de' );
		$this->assertFalse( $facts['Visitors will see 1 of 1 page or post in German.'] );
		$this->assertTrue( $facts['1 category or tag has no German version yet, so German pages leave it out, also in menus.'] );
		$this->assertSame( 1, array_sum( $facts ), 'One link.' );

		// Nothing missing: no link.
		$category = EditionContext::creating_in( 'de', fn () => self::factory()->category->create( array( 'name' => 'Allgemein' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => (int) get_option( 'default_category' ) ),
				array( 'id' => $category ),
			)
		);
		$facts = $this->go_live_facts( 'de' );
		$this->assertArrayHasKey( 'All 2 items are translated.', $facts );
		$this->assertSame( 0, array_sum( $facts ), 'Nothing to change.' );
	}

	public function test_go_live_and_hide_confirm_with_their_facts(): void {
		$this->add_edition( 'de', 'German', false );
		$source = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$html    = $this->render(
			array(
				'view'    => 'launch',
				'edition' => 'de',
			)
		);
		$confirm = $this->text( $html );
		$this->assertStringContainsString( 'Make German live?', $confirm );
		// Nothing would be visible: an amber warning, and going live stays possible.
		$this->assertMatchesRegularExpression( '#<div class="sc-callout sc-callout--warn"><p>Visitors would find nothing in German: no page or post is published there yet\. Publish at least one translation first, or go live anyway\.</p></div>#', $html );
		$this->assertStringContainsString( '<button type="submit" class="button button-primary">Go live</button>', $html );
		$this->assertSame( 1, substr_count( $confirm, 'Visitors would find nothing' ), 'The warning is not one of the listed facts.' );
		$this->assertStringContainsString( 'German becomes visible at example.org/de/.', $confirm );
		$this->assertStringContainsString( 'Visitors will see 0 of 1 page or post in German. 1 is missing. They are left out of German pages.', $confirm );
		$this->assertStringContainsString( 'The language switcher is not on your site yet. Visitors can only reach German through links.', $confirm );
		$this->assertStringContainsString( 'Add it first', $confirm );
		$this->assertFalse( ( new EditionRegistry() )->get( 'de' )->is_live(), 'The confirmation changes nothing.' );
		unset( $source );

		$this->assertStringContainsString(
			'notice=launched',
			(string) $this->submit(
				array(
					'sitechorus_action' => 'launch',
					'edition'           => 'de',
				)
			)
		);
		$this->assertTrue( ( new EditionRegistry() )->get( 'de' )->is_live() );
		$this->assertStringContainsString(
			'German is live. Visitors can see it now.',
			$this->render(
				array(
					'notice'  => 'launched',
					'edition' => 'de',
				)
			)
		);

		$hide = $this->text(
			$this->render(
				array(
					'view'    => 'hide',
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( 'Hide German?', $hide );
		$this->assertStringContainsString( 'Visitors get a 404 on German pages until you make it live again.', $hide );

		$this->assertStringContainsString(
			'notice=hidden',
			(string) $this->submit(
				array(
					'sitechorus_action' => 'hide',
					'edition'           => 'de',
				)
			)
		);
		$this->assertFalse( ( new EditionRegistry() )->get( 'de' )->is_live() );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'hide',
					'edition'           => 'en',
				)
			),
			'The main language cannot be hidden.'
		);
		$this->assertTrue( ( new EditionRegistry() )->main()->is_live() );
	}

	public function test_the_removal_preview_counts_one_post_in_the_singular(): void {
		$this->add_edition( 'fr', 'French', false );
		EditionContext::creating_in( 'fr', fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );

		$html = $this->text(
			$this->render(
				array(
					'view'    => 'edit',
					'edition' => 'fr',
				)
			)
		);
		$this->assertStringContainsString( 'French has 1 post.', $html );
		$this->assertStringContainsString( 'Move it to English', $html );
		$this->assertStringContainsString( 'It stays on the site, unlinked, in the main language.', $html );
		$this->assertStringContainsString( 'Delete it (posts go to the trash)', $html );
	}

	public function test_removing_a_language_moves_its_content_after_the_preview(): void {
		$this->add_edition( 'fr', 'French', false );
		$english = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$page    = EditionContext::creating_in(
			'fr',
			fn () => self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
				)
			)
		);
		EditionContext::creating_in( 'fr', fn () => self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array( 'id' => $page ),
			)
		);

		$html = $this->text(
			$this->render(
				array(
					'view'    => 'edit',
					'edition' => 'fr',
				)
			)
		);
		$this->assertStringContainsString( 'French has 2 pages.', $html );
		$this->assertStringContainsString( 'Move them to English', $html );
		$this->assertStringContainsString( 'Delete them (posts go to the trash)', $html );
		$this->assertStringContainsString( 'I understand that French disappears from the site.', $html );
		$this->assertTrue( ( new EditionRegistry() )->has( 'fr' ), 'The preview changes nothing.' );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'remove',
					'edition'           => 'fr',
					'remove_mode'       => 'move',
				)
			)
		);
		$this->assertTrue( ( new EditionRegistry() )->has( 'fr' ) );
		$this->assertMatchesRegularExpression( '/id="sitechorus-confirm-remove"[^>]*aria-invalid="true"/', $this->render() );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'remove',
				'edition'           => 'fr',
				'remove_mode'       => 'move',
				'confirm_remove'    => '1',
			)
		);
		$this->assertStringContainsString( 'notice=removed_moved', (string) $redirect );
		$this->assertFalse( ( new EditionRegistry() )->has( 'fr' ) );
		$this->assertSame( 'en', $this->edition_of( new \SiteChorus\Content\ObjectRef( 'post', $page ) ) );
		$this->assertSame( 'publish', get_post_status( $page ) );

		parse_str( (string) wp_parse_url( (string) $redirect, PHP_URL_QUERY ), $query );
		$this->assertStringContainsString( 'Removed French. 2 items moved to English.', $this->render( $query ) );
	}

	public function test_removing_a_language_can_delete_its_content(): void {
		$this->add_edition( 'fr', 'French', false );
		$post = EditionContext::creating_in( 'fr', fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );

		$redirect = $this->submit(
			array(
				'sitechorus_action' => 'remove',
				'edition'           => 'fr',
				'remove_mode'       => 'delete',
				'confirm_remove'    => '1',
			)
		);

		$this->assertStringContainsString( 'notice=removed_deleted', (string) $redirect );
		$this->assertFalse( ( new EditionRegistry() )->has( 'fr' ) );
		$this->assertSame( 'trash', get_post_status( $post ) );

		parse_str( (string) wp_parse_url( (string) $redirect, PHP_URL_QUERY ), $query );
		$this->assertStringContainsString( 'Removed French. 1 posts went to the trash and 0 terms were deleted.', $this->render( $query ) );
	}

	public function test_the_remove_card_says_what_goes_with_the_language_before_the_confirmation(): void {
		$this->add_edition( 'fr', 'French' );
		$this->add_edition( 'de', 'German', false );
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'translation_notes' => array( 'fr' => array( 'form_of_address' => 'formal' ) ),
				'x_default'         => 'fr',
			)
		);
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'tomatoes.jpg',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
			)
		);
		( new MediaTextsService() )->update( Actor::system(), $image, 'fr', array( 'alt' => 'Des tomates' ) );

		$html = $this->render(
			array(
				'view'    => 'edit',
				'edition' => 'fr',
			)
		);

		$this->assertStringContainsString( '<p>Its notes for translators and its texts on 1 image are deleted with it.</p>', $html );
		$this->assertMatchesRegularExpression( '/French has no pages, posts, categories or tags of its own\. Its notes for translators and its texts on 1 image are deleted with it\. The default version for search engines goes back to English, the main language\. .*I understand that French disappears from the site\./', $this->text( $html ) );
		$this->assertTrue( ( new EditionRegistry() )->has( 'fr' ), 'The card changes nothing.' );

		$german = $this->text(
			$this->render(
				array(
					'view'    => 'edit',
					'edition' => 'de',
				)
			)
		);
		$this->assertStringContainsString( 'German has no pages, posts, categories or tags of its own. I understand that German disappears from the site.', $german, 'A language with nothing else to lose gets no such sentence.' );
	}

	public function test_the_remove_card_names_the_marks_left_untranslated_in_the_language(): void {
		$this->add_edition( 'fr', 'French' );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Imprint',
			)
		);
		$tag  = self::factory()->tag->create( array( 'name' => 'Internal' ) );

		foreach ( array( ObjectRef::post( $page ), ObjectRef::term( $tag ) ) as $ref ) {
			( new LeftUntranslated() )->set( Actor::system(), $ref, 'fr', true );
		}

		$html = $this->render(
			array(
				'view'    => 'edit',
				'edition' => 'fr',
			)
		);

		$this->assertStringContainsString( '<p>Its marks on 2 items left untranslated on purpose are deleted with it.</p>', $html );
		$this->assertSame( array( 'fr' ), LeftUntranslated::editions( ObjectRef::post( $page ) ), 'The card changes nothing.' );
	}

	public function test_the_main_language_and_fallbacks_cannot_be_removed(): void {
		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'remove',
					'edition'           => 'en',
					'remove_mode'       => 'move',
					'confirm_remove'    => '1',
				)
			)
		);
		$this->assertTrue( ( new EditionRegistry() )->has( 'en' ) );
		$this->assertStringContainsString( 'The main language cannot be deleted.', $this->render() );

		// The next request starts without that refusal.
		$_POST = array();
		LanguagesScreen::handle();

		$this->add_edition( 'de', 'German' );
		$this->add_edition(
			'de-at',
			'German (Austria)',
			false,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'fallback_edition' => 'de',
			)
		);

		$this->assertStringContainsString(
			'The main language cannot be removed.',
			$this->render(
				array(
					'view'    => 'edit',
					'edition' => 'en',
				)
			)
		);
		$this->assertStringContainsString(
			'German (Austria) falls back to this language. Change that first.',
			$this->render(
				array(
					'view'    => 'edit',
					'edition' => 'de',
				)
			)
		);

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_action' => 'remove',
					'edition'           => 'de',
					'remove_mode'       => 'move',
					'confirm_remove'    => '1',
				)
			)
		);
		$this->assertTrue( ( new EditionRegistry() )->has( 'de' ) );
		$this->assertStringContainsString( 'German is the fallback of de-at.', $this->render() );
	}

	public function test_one_language_shows_the_empty_state_and_no_warnings(): void {
		$this->set_permalink_structure( '' );

		$html = $this->text( $this->render() );

		$this->assertStringContainsString( 'Add a second language to start translating.', $html );
		$this->assertStringNotContainsString( 'plain permalinks', $html );
		$this->assertSame( 1, substr_count( $this->render(), 'button-primary' ) );

		$this->add_edition( 'de', 'German' );
		$this->assertStringContainsString( 'Your site uses plain permalinks', $this->render() );
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function test_missing_translation_files_are_explained_from_local_files(): void {
		// The test suite ships German translation files, but not Dutch ones.
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'nl', 'Dutch' );

		$html = $this->render();

		$this->assertStringContainsString( 'Language files for Dutch are not installed. WordPress, your theme and plugins show English texts there.', $html );
		// Only people who may install languages get the button; on a network that is the super admin.
		$this->assertSame( current_user_can( 'install_languages' ), str_contains( $html, 'value="install_files"' ) );
		$this->assertStringNotContainsString( 'German are not installed', $html );
		$this->assertStringNotContainsString( 'English are not installed', $html );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_missing_language_files_are_one_notice_after_the_table(): void {
		$this->add_edition( 'nl', 'Dutch', false );
		$this->add_edition( 'fr', 'French', false, array( 'locale' => 'fr_FR' ) );
		$this->add_edition( 'it', 'Italian', false, array( 'locale' => 'it_IT' ) );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertSame( 1, substr_count( $text, 'are not installed' ), 'One notice for every language.' );
		$this->assertStringContainsString( 'Language files for 3 languages are not installed. WordPress, your theme and plugins show English texts there.', $text );
		$this->assertStringContainsString( 'notice notice-warning inline', $html, 'WordPress leaves an inline notice where it is.' );

		// The screen's primary action and the table come before the notice's button.
		$notice = strpos( $html, 'sitechorus-language-files' );
		$this->assertGreaterThan( strpos( $html, '</table>' ), $notice );
		$this->assertGreaterThan( strpos( $html, 'button-primary' ), $notice );

		if ( ! current_user_can( 'install_languages' ) ) {
			$this->assertStringNotContainsString( 'value="install_files"', $html );
			return;
		}

		$this->assertSame( 1, substr_count( $html, 'value="install_files"' ) );
		$this->assertMatchesRegularExpression( '/name="edition" value="".*?class="button">Install all<span class="screen-reader-text"> Dutch, French, and Italian</s', $html );
	}

	public function test_changes_need_the_capability_and_a_valid_nonce(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		try {
			$this->submit(
				array(
					'sitechorus_action' => 'add',
					'language'          => 'de',
				)
			);
			$this->fail( 'An editor changed languages.' );
		} catch ( WPDieException $exception ) {
			$this->assertFalse( ( new EditionRegistry() )->has( 'de' ) );
		}

		try {
			$this->submit(
				array(
					'sitechorus_action' => 'install_files',
					'edition'           => 'en',
				)
			);
			$this->fail( 'An editor installed language files.' );
		} catch ( WPDieException $exception ) {
			$this->addToAssertionCount( 1 );
		}

		wp_set_current_user( $this->admin );
		$_POST    = array(
			'sitechorus_languages_nonce' => 'wrong',
			'sitechorus_action'          => 'launch',
			'edition'                    => 'en',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		try {
			LanguagesScreen::handle();
			$this->fail( 'A wrong nonce was accepted.' );
		} catch ( WPDieException $exception ) {
			$this->addToAssertionCount( 1 );
		}
	}

	public function test_translators_see_the_list_without_actions(): void {
		$this->add_edition( 'de', 'German', false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$html = $this->render();

		$this->assertStringContainsString( 'German', $html );
		$this->assertStringNotContainsString( 'Add a language', $html );
		$this->assertStringNotContainsString( 'Go live', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-reorder', $html );
		$this->assertStringNotContainsString(
			'Make German live?',
			$this->render(
				array(
					'view'    => 'launch',
					'edition' => 'de',
				)
			),
			'Dialogs need the manage capability.'
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->expectException( WPDieException::class );
		$this->render();
	}
}
