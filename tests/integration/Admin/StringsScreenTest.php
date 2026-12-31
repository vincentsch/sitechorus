<?php
/**
 * SiteChorus → Strings.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\Screens;
use SiteChorus\Admin\StringsScreen;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Security\Capabilities;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\Scanner;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\StringsFixtures;

final class StringsScreenTest extends EditionsTestCase {

	use StringsFixtures;

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		update_option( 'blogname', 'Birch Garden' );
		update_option( 'blogdescription', 'Vegetables from our garden' );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		StringsScreen::handle();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		delete_option( SiteTexts::OPTION );
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * Render the screen.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Screens::STRINGS );
		ob_start();

		try {
			StringsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Submit the page's one Save.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return string|null Redirect.
	 */
	private function submit( array $fields ): ?string {
		$_POST    = $fields + array( StringsScreen::NONCE_FIELD => wp_create_nonce( StringsScreen::NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		return StringsScreen::handle();
	}

	/**
	 * Readable text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * The catalogue ID of a text without context.
	 *
	 * @param string $original Original.
	 * @return int
	 */
	private function id_of( string $original ): int {
		foreach ( ( new Catalogue() )->page( 'de', 'all', '', $original, array(), 50 ) as $row ) {
			if ( $row['string']->original === $original && '' === $row['string']->context ) {
				return $row['string']->id;
			}
		}

		$this->fail( "No text \"{$original}\"." );
	}

	public function test_a_site_with_one_language_is_asked_to_add_one(): void {
		$this->assertStringContainsString( 'Add a language first.', $this->text( $this->render() ) );
	}

	public function test_never_scanned_shows_the_empty_state_with_the_scan(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'No texts yet. Scan your theme and plugins to collect the texts they show.', $text );
		$this->assertStringContainsString( 'Texts from your theme and plugins, translated per language. Content lives under Translations.', $text );
		$this->assertMatchesRegularExpression( '/<a class="button button-primary sc-head-action" href="[^"]*action=scan[^"]*_wpnonce=/', $html );
		$this->assertStringContainsString( 'Your site', $text );

		// The card saves before the first scan: its fields and Save belong to the page's form.
		$this->assertMatchesRegularExpression( '/<form id="sitechorus-strings-save" method="post"[^>]*>.*name="' . StringsScreen::NONCE_FIELD . '"/s', $html );
		$this->assertStringContainsString( 'name="site_texts[de][blogdescription]" value="" placeholder="Vegetables from our garden" form="sitechorus-strings-save"', $html );
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button" form="sitechorus-strings-save" name="save" value="site">Save<\/button>/', $html );

		$redirect = (string) $this->submit(
			array(
				'edition'        => 'de',
				'site_texts'     => array( 'de' => array( 'blogdescription' => 'Gemüse aus unserem Garten' ) ),
				'site_texts_was' => array( 'de' => array( 'blogdescription' => '' ) ),
			)
		);
		$this->assertStringContainsString( 'notice=saved', $redirect );
		$this->assertStringContainsString( 'count=1', $redirect );
		$this->assertSame( 'Gemüse aus unserem Garten', SiteTexts::stored()->text( 'de', 'blogdescription' ) );
	}

	public function test_the_card_saves_when_no_text_matches_and_a_stale_language_falls_back(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		$this->scan_now();

		$empty = $this->render(
			array(
				'edition' => 'de',
				'search'  => 'nothing matches this',
			)
		);
		$this->assertStringContainsString( 'No texts match.', $this->text( $empty ) );
		$this->assertStringContainsString( '<form id="sitechorus-strings-save"', $empty );

		// A bookmarked address with a language the site no longer has shows the first other language.
		$stale = $this->render( array( 'edition' => 'xx' ) );
		$this->assertStringNotContainsString( 'There is no language with the ID', $this->text( $stale ) );
		$this->assertStringContainsString( 'Translation into German', $this->text( $stale ) );
		$this->assertStringContainsString( 'Read more', $this->text( $stale ) );
		$this->assertMatchesRegularExpression( '/<form id="sitechorus-strings-save" method="post" action="[^"]*edition=de/', $stale );
	}

	public function test_scanning_shows_its_progress_then_the_texts(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();

		$_GET     = array(
			'page'     => Screens::STRINGS,
			'action'   => 'scan',
			'_wpnonce' => wp_create_nonce( StringsScreen::SCAN_NONCE ),
		);
		$_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$redirect = (string) StringsScreen::scan();
		$this->assertStringContainsString( 'notice=scan_started', $redirect );

		$running = $this->render();
		$this->assertStringContainsString( 'data-sitechorus-strings-scan', $running );
		$this->assertStringContainsString( 'Reading texts from Birkenhof theme…', $this->text( $running ) );

		( new Scanner() )->step();
		$done = $this->render( array( 'edition' => 'de' ) );
		$text = $this->text( $done );

		$this->assertMatchesRegularExpression( '/Found \d+ texts\./', $text );
		$this->assertStringContainsString( 'Read more', $text );
		$this->assertMatchesRegularExpression( '/Untranslated \d+ Translated 0 All \d+/', $text );
		$this->assertStringContainsString( 'Birkenhof (theme)', $text, 'The From select names the theme.' );
		$this->assertStringContainsString( 'Texts you added', $text );
		$this->assertStringContainsString( '<code class="sc-tag">%s</code>', $done, 'Placeholders show as tags.' );
		$this->assertMatchesRegularExpression( '/<textarea id="sitechorus-string-\d+" name="strings\[\d+\]" rows="1" form="sitechorus-strings-save" lang="de" dir="ltr"/', $done );
		$this->assertStringContainsString( 'Translate checked with…', $text );
		$this->assertStringContainsString( 'wp sitechorus strings list --edition=de --status=untranslated', $text );
	}

	public function test_the_list_shows_the_texts_visitors_see_with_all_texts_one_click_away(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		$this->scan_now();

		$html = $this->render( array( 'edition' => 'de' ) );
		$text = $this->text( $html );

		$this->assertMatchesRegularExpression( '/<nav class="sc-chips" aria-label="Texts by where they show"><a href="[^"]*" aria-current="true">Shown to visitors <b>\d+<\/b><\/a><a href="([^"]*shown=all[^"]*)">All texts <b>\d+<\/b><\/a><\/nav>/', $html );
		$this->assertStringContainsString( 'Read more', $text );
		$this->assertStringContainsString( 'Designed with %s', $text, 'The footer template part uses its pattern.' );
		$this->assertStringNotContainsString( 'Fresh from the field', $text, 'No template uses the harvest pattern.' );
		$this->assertStringNotContainsString( 'Color name', $text, 'Palette names show only in the editors.' );

		// The status chips keep the choice, and so does the filter form.
		$all = $this->render(
			array(
				'edition' => 'de',
				'shown'   => 'all',
			)
		);
		$this->assertStringContainsString( 'Fresh from the field', $this->text( $all ) );
		$this->assertStringContainsString( 'Moss', $this->text( $all ) );
		$this->assertMatchesRegularExpression( '/href="[^"]*status=untranslated[^"]*shown=all[^"]*">Untranslated/', $all );
		$this->assertStringContainsString( '<input type="hidden" name="shown" value="all" />', $all );

		// One check column header checks the page; Untranslated is grey like Missing, not dashed.
		$this->assertStringContainsString( '<input type="checkbox" id="sitechorus-strings-select-page" data-sitechorus-select-page /><label class="screen-reader-text" for="sitechorus-strings-select-page">Select all on this page</label>', $html );
		$this->assertStringContainsString( '<span class="sc-chip sc-chip--idle">Untranslated</span>', $html );
		$this->assertStringNotContainsString( 'sc-chip--dashed', $html );
	}

	public function test_a_site_text_without_a_readable_label_is_named_by_its_text(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		update_option( 'lwptoc_general', array( 'labelHide' => 'Hide' ) );
		$register = static function ( mixed $options ): array {
			$options   = is_array( $options ) ? $options : array();
			$options[] = array( 'key' => 'lwptoc_general/labelHide' );

			return $options;
		};
		add_filter( 'sitechorus_translatable_options', $register );

		try {
			$html = $this->render( array( 'edition' => 'de' ) );
		} finally {
			remove_filter( 'sitechorus_translatable_options', $register );
			delete_option( 'lwptoc_general' );
		}

		$this->assertMatchesRegularExpression( '/<label class="sc-label" for="sitechorus-site-text-de-[^"]*">Hide<span class="sc-field-key sc-small sc-muted">lwptoc_general\/labelHide<\/span><\/label>/', $html );
		$this->assertMatchesRegularExpression( '/<label class="sc-label" for="sitechorus-site-text-de-blogname">Site title<\/label>/', $html, 'Readable labels stay as they are.' );
	}

	public function test_the_page_saves_changed_translations_and_site_texts_without_javascript(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		$this->scan_now();

		$read_more = $this->id_of( 'Read more' );
		$designed  = $this->id_of( 'Designed with %s' );
		$opening   = $this->id_of( 'Opening hours' );

		$redirect = (string) $this->submit(
			array(
				'edition'        => 'de',
				'strings'        => array(
					$read_more => 'Weiterlesen',
					$designed  => 'Gestaltet mit %s',
					$opening   => '',
				),
				'strings_was'    => array(
					$read_more => '',
					$designed  => '',
					$opening   => '',
				),
				'site_texts'     => array(
					'de' => array(
						'blogname'        => '',
						'blogdescription' => 'Gemüse aus unserem Garten',
					),
				),
				'site_texts_was' => array(
					'de' => array(
						'blogname'        => '',
						'blogdescription' => '',
					),
				),
			)
		);

		$this->assertStringContainsString( 'notice=saved', $redirect );
		$this->assertStringContainsString( 'count=3', $redirect, 'Two texts and the tagline; unchanged fields are left alone.' );
		$this->assertSame( 'Gemüse aus unserem Garten', SiteTexts::stored()->text( 'de', 'blogdescription' ) );
		$this->assertSame( 'Weiterlesen', \WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Read more' ) );

		$_GET = array(
			'notice' => 'saved',
			'count'  => '3',
		);
		$html = $this->render(
			array(
				'edition' => 'de',
				'notice'  => 'saved',
				'count'   => '3',
				'status'  => 'translated',
			)
		);
		$this->assertStringContainsString( 'Saved 3 texts.', $this->text( $html ) );
		$this->assertStringContainsString( '>Weiterlesen</textarea>', $html );
		$this->assertStringContainsString( 'value="Gemüse aus unserem Garten"', $html );
		$this->assertStringContainsString( 'placeholder="Birch Garden"', $html, 'The main values are the placeholders.' );

		// A refused text is shown again with its sentence; the others are saved.
		$redirect = $this->submit(
			array(
				'edition'     => 'de',
				'strings'     => array(
					$designed  => 'Gestaltet mit WordPress',
					$read_more => 'Mehr',
				),
				'strings_was' => array(
					$designed  => 'Gestaltet mit %s',
					$read_more => 'Weiterlesen',
				),
			)
		);
		$this->assertNull( $redirect );
		$html = $this->render( array( 'edition' => 'de' ) );
		$this->assertStringContainsString( 'Keep %s; WordPress fills it in.', $this->text( $html ) );
		$this->assertStringContainsString( '>Gestaltet mit WordPress</textarea>', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertSame( 'Mehr', \WP_Translation_File::create( Compiler::file( 'de', 'birkenhof' ) )->translate( 'Read more' ) );
	}

	public function test_site_texts_are_read_only_for_people_who_only_translate(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertTrue( user_can( $translator, Capabilities::TRANSLATE ) );
		$this->assertFalse( user_can( $translator, Capabilities::MANAGE ) );
		wp_set_current_user( $translator );

		$html = $this->render();
		$this->assertStringContainsString( 'Ask an administrator to change these.', $this->text( $html ) );
		$this->assertMatchesRegularExpression( '/id="sitechorus-site-text-de-blogname" value="" placeholder="Birch Garden" readonly/', $html );
		$this->assertStringNotContainsString( 'name="site_texts[de][blogname]"', $html );
		$this->assertStringNotContainsString( 'action=scan', $html, 'Only people who manage scan.' );

		// A crafted save of site texts changes nothing for them.
		$this->submit(
			array(
				'edition'        => 'de',
				'site_texts'     => array( 'de' => array( 'blogname' => 'Birkengarten' ) ),
				'site_texts_was' => array( 'de' => array( 'blogname' => '' ) ),
			)
		);
		$this->assertNull( SiteTexts::stored()->text( 'de', 'blogname' ) );
	}

	public function test_translate_checked_leads_to_the_translate_page_with_the_texts(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );

		$_GET = array(
			'page'    => Screens::STRINGS,
			'bulk'    => 'translate',
			'edition' => 'de',
			'rows'    => array( '12', '13' ),
		);
		$this->assertStringContainsString( 'view=translate&strings=12%2C13&editions=de&from=strings', (string) StringsScreen::bulk_redirect() );

		$_GET['rows'] = array();
		$this->assertStringContainsString( 'notice=none_checked', (string) StringsScreen::bulk_redirect() );
	}

	public function test_a_folder_that_cannot_be_written_is_explained(): void {
		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		Compiler::remove_all();
		wp_mkdir_p( dirname( Compiler::directory() ) );
		file_put_contents( Compiler::directory(), 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Blocks the folder for the test.

		$this->assertStringContainsString( 'Translations cannot reach your site yet. Let the web server write to the folder', $this->text( $this->render() ) );
	}
}
