<?php
/**
 * Compiled translations on the pages of each edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Strings;

use SiteChorus\Security\Actor;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\StringsService;
use SiteChorus\Tests\Support\RequestsTestCase;
use SiteChorus\Tests\Support\StringsFixtures;

// The fixture theme's and the site's own text domains are what is tested here.
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch

final class StringsFrontEndTest extends RequestsTestCase {

	use StringsFixtures;

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
		$this->use_birkenhof();
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	/**
	 * Translate a text into an edition as the command line does.
	 *
	 * @param string $original Original.
	 * @param string $domain   Text domain.
	 * @param string $text     Translation.
	 * @param string $edition  Edition ID.
	 */
	private function translate( string $original, string $domain, string $text, string $edition = 'de' ): void {
		foreach ( ( new Catalogue() )->page( $edition, 'all', $domain, $original, array(), 50 ) as $row ) {
			if ( $row['string']->original === $original && '' === $row['string']->context ) {
				( new StringsService() )->set( Actor::command_line(), $row['string']->id, $edition, array( 'text' => $text ) );
				return;
			}
		}

		$this->fail( "No text \"{$original}\" in {$domain}." );
	}

	/**
	 * Forget every loaded translation of the test's domains.
	 */
	private function unload(): void {
		foreach ( array( 'birkenhof', 'sitechorus-site' ) as $domain ) {
			unload_textdomain( $domain, true );
			\WP_Translation_Controller::get_instance()->unload_textdomain( $domain );
		}
	}

	public function test_an_edit_wins_over_the_language_pack_on_german_pages_only(): void {
		$this->install_german_pack(
			array(
				'Read more'     => 'Mehr lesen',
				'Opening hours' => 'Öffnungszeiten',
			)
		);
		$this->scan_now();
		$this->translate( 'Read more', 'birkenhof', 'Weiterlesen' );

		$this->visit( 'http://example.org/de/' );
		$this->unload();
		$this->assertSame( 'de_DE', determine_locale() );

		// Classic loading, as load_theme_textdomain() does: the edit comes first.
		load_textdomain( 'birkenhof', WP_LANG_DIR . '/themes/birkenhof-de_DE.mo', 'de_DE' );
		$this->assertSame( 'Weiterlesen', __( 'Read more', 'birkenhof' ) );
		$this->assertSame( 'Öffnungszeiten', __( 'Opening hours', 'birkenhof' ), 'The language pack still translates what the person left alone.' );

		// The English pages keep the original.
		$this->visit( 'http://example.org/' );
		$this->unload();
		$this->assertSame( 'Read more', __( 'Read more', 'birkenhof' ) );
	}

	public function test_a_domain_without_a_language_pack_is_loaded_just_in_time(): void {
		$this->scan_now();
		$this->translate( 'Opening hours', 'sitechorus-site', 'Öffnungszeiten' );
		$this->translate( 'Designed with %s', 'birkenhof', 'Gestaltet mit %s' );

		$this->visit( 'http://example.org/de/' );
		$this->unload();

		$this->assertSame( 'Öffnungszeiten', __( 'Opening hours', 'sitechorus-site' ) );
		/* translators: %s: WordPress. */
		$this->assertSame( 'Gestaltet mit WordPress', sprintf( esc_html__( 'Designed with %s', 'birkenhof' ), 'WordPress' ) );
		$this->assertSame( 'Read more', __( 'Read more', 'birkenhof' ), 'Untranslated texts stay as they are.' );
	}

	public function test_a_theme_that_loads_its_own_folder_without_the_language_still_gets_the_texts(): void {
		$this->scan_now();
		$this->translate( 'Read more', 'birkenhof', 'Weiterlesen' );

		$this->visit( 'http://example.org/de/' );
		$this->unload();

		// As the theme's after_setup_theme would: its own folder has no German file.
		$this->assertTrue( load_theme_textdomain( 'birkenhof', get_template_directory() . '/languages' ) );
		$this->assertSame( 'Weiterlesen', __( 'Read more', 'birkenhof' ) );
	}

	public function test_the_main_edition_applies_its_own_texts_and_the_admin_does_not(): void {
		$this->scan_now();
		$this->translate( 'Read more', 'birkenhof', 'Continue reading', 'en' );

		$this->visit( 'http://example.org/' );
		$this->unload();
		$this->assertSame( 'Continue reading', __( 'Read more', 'birkenhof' ), 'The main edition, in the site\'s locale, applies its own texts.' );

		set_current_screen( 'dashboard' );

		try {
			$this->unload();
			$this->assertSame( 'Read more', __( 'Read more', 'birkenhof' ), 'The admin keeps each person\'s language.' );
		} finally {
			unset( $GLOBALS['current_screen'] );
		}
	}

	public function test_the_list_of_files_comes_from_the_autoloaded_options_without_a_query(): void {
		$this->scan_now();
		$this->translate( 'Read more', 'birkenhof', 'Weiterlesen' );

		$this->assertSame( array( 'de' => array( 'birkenhof' ) ), Compiler::listed() );

		global $wpdb;
		$this->visit( 'http://example.org/de/' );
		$this->unload();
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		$this->assertSame( 'Weiterlesen', __( 'Read more', 'birkenhof' ) );
		$this->assertSame( 'Opening hours', __( 'Opening hours', 'sitechorus-site' ), 'A domain without a file loads nothing.' );
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
