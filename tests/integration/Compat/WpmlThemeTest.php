<?php
/**
 * A theme written for WPML on a SiteChorus site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Compat\Wpml\Strings;
use SiteChorus\Security\Actor;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\StringsService;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Translation_Controller;

/**
 * The fixture child theme of Twenty Twenty-One (`tests/fixtures/wpml-theme`)
 * asks WPML's hooks and `icl_object_id()` what its templates need, as
 * themes and page builders do, and prints the answers as data attributes.
 */
final class WpmlThemeTest extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * The fixture theme's folder.
	 *
	 * @return string
	 */
	private static function theme_dir(): string {
		return dirname( __DIR__, 2 ) . '/fixtures/wpml-theme';
	}

	public function set_up(): void {
		parent::set_up();

		// The theme's functions, without switching the site's theme.
		require_once self::theme_dir() . '/functions.php';

		$this->add_german();
		$this->ids['about']     = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'about',
				'post_title' => 'About',
			)
		);
		$this->ids['ueber_uns'] = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'ueber-uns',
				'post_title' => 'Über uns',
			)
		);
		$this->ids['contact']   = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'contact',
				'post_title' => 'Contact',
			)
		);
		$this->link( 'post', $this->ids['about'], $this->ids['ueber_uns'] );
		update_option( 'potting_shed_linked_page', $this->ids['about'] );

		// The theme registers its texts on an admin page; one is translated.
		set_current_screen( 'dashboard' );
		foreach ( potting_shed_texts() as $name => $text ) {
			do_action( 'wpml_register_single_string', 'Potting Shed', $name, $text );
		}
		Strings::flush();
		unset( $GLOBALS['current_screen'] );

		$hash = CatalogueString::hash( Strings::DOMAIN, 'Potting Shed', 'Opening hours' );
		$id   = ( new Catalogue() )->find_by_hash( array( $hash ) )[ $hash ]->id;
		( new StringsService() )->set( Actor::system(), $id, 'de', array( 'text' => 'Öffnungszeiten' ) );
	}

	public function tear_down(): void {
		Strings::forget();
		Compiler::remove_all();
		$this->unload_strings();

		// Undo every locale a German page switched to.
		$restored = restore_previous_locale();
		while ( false !== $restored ) {
			$restored = restore_previous_locale();
		}

		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	/**
	 * Forget the loaded texts of the `wpml` domain, as a new request would.
	 */
	private function unload_strings(): void {
		unload_textdomain( Strings::DOMAIN, true );
		WP_Translation_Controller::get_instance()->unload_textdomain( Strings::DOMAIN );
	}

	/**
	 * What the theme printed on the current page.
	 *
	 * @return array<string,mixed>
	 */
	private function answers(): array {
		ob_start();
		load_template( self::theme_dir() . '/template-parts/language-answers.php', false );
		$html = (string) ob_get_clean();

		$this->assertStringStartsWith( '<div id="potting-shed-languages" hidden', $html );
		preg_match_all( '/\sdata-([a-z-]+)="([^"]*)"/', $html, $found, PREG_SET_ORDER );

		$answers = array();

		foreach ( $found as $match ) {
			$value                = html_entity_decode( $match[2], ENT_QUOTES );
			$decoded              = json_decode( $value, true );
			$answers[ $match[1] ] = null === $decoded && 'null' !== $value ? $value : $decoded;
		}

		return $answers;
	}

	public function test_the_theme_is_a_child_of_the_pinned_classic_theme(): void {
		$headers = get_file_data( self::theme_dir() . '/style.css', array( 'template' => 'Template' ) );

		$this->assertSame( 'twentytwentyone', $headers['template'] );
		$this->assertTrue( function_exists( 'potting_shed_linked_page_url' ) );
	}

	public function test_a_german_page_gets_german_answers_and_links(): void {
		$this->visit( 'http://example.org/de/ueber-uns/' );
		$this->unload_strings();

		$answers = $this->answers();

		$this->assertSame( 'de', $answers['current'] );
		$this->assertSame( 'en', $answers['default'] );
		$this->assertSame(
			array(
				'de' => 'http://example.org/de/ueber-uns/',
				'en' => 'http://example.org/about/',
			),
			$answers['languages']
		);
		$this->assertSame( array(), $answers['missing'] );
		$this->assertSame(
			array(
				'de' => $this->ids['ueber_uns'],
				'en' => $this->ids['about'],
			),
			$answers['translations']
		);
		$this->assertSame(
			array(
				'element_id'           => $this->ids['ueber_uns'],
				'language_code'        => 'de',
				'source_language_code' => 'en',
				'trid'                 => $this->ids['about'],
			),
			$answers['details']
		);
		$this->assertSame( $this->ids['about'], $answers['other-version'] );
		$this->assertSame( 'http://example.org/de/ueber-uns/', $answers['linked-page'], 'A builder\'s link to the English page points to the German one.' );
		$this->assertSame( array( 'Öffnungszeiten', 'Visit us' ), $answers['strings'] );
	}

	public function test_an_english_page_and_a_page_without_a_translation(): void {
		$this->visit( 'http://example.org/contact/' );

		$answers = $this->answers();

		$this->assertSame( 'en', $answers['current'] );
		$this->assertSame( array( 'de' ), $answers['missing'] );
		$this->assertSame( 'http://example.org/de/', $answers['languages']['de'] );
		$this->assertSame(
			array(
				'de' => null,
				'en' => $this->ids['contact'],
			),
			$answers['translations']
		);
		$this->assertSame( $this->ids['contact'], $answers['other-version'], 'icl_object_id() falls back to the original as asked.' );
		$this->assertSame( $this->ids['contact'], $answers['details']['trid'] );
		$this->assertSame( 'http://example.org/about/', $answers['linked-page'] );
		$this->assertSame( array( 'Opening hours', 'Visit us' ), $answers['strings'] );
	}
}
