<?php
/**
 * The Polylang functions' answers on the fixture site after the import,
 * against what Polylang itself answered on it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use ReflectionFunction;
use SiteChorus\Compat\Polylang\Languages;
use SiteChorus\Compat\Polylang\Layer;
use SiteChorus\Compat\Polylang\Strings;
use SiteChorus\Compat\Polylang\Translations;
use SiteChorus\Compat\Wpml\Answers as WpmlAnswers;
use SiteChorus\Compat\Wpml\Layer as WpmlLayer;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Strings\Compiler;
use SiteChorus\Switcher\MenuItem;
use SiteChorus\Tests\Support\PolylangSite;
use SiteChorus\Tests\Support\RequestsTestCase;
use SiteChorusLabPolylangSite;

/**
 * In this pass Polylang's own code is loaded (it built the fixture), so the
 * `pll_*` functions are Polylang's and SiteChorus defines none of them; the
 * tests ask the classes the functions call. The functions themselves are
 * tested where Polylang is not loaded (`PolylangFunctionsTest`).
 *
 * @group polylang
 */
final class ImportedPolylangAnswersTest extends RequestsTestCase {

	/**
	 * The fixture site's manifest.
	 *
	 * @var array<string,mixed>
	 */
	private array $site = array();

	public function set_up(): void {
		parent::set_up();

		$this->site = PolylangSite::build();
		$service    = new ImportService();
		$import     = $service->start( Actor::system(), false );
		$done       = $service->run_here( Actor::system(), (string) $import['id'] );

		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done ) );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );
	}

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		RequestContext::leave_rest( null );
		Strings::forget();
		Compiler::remove_all();
		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	public function test_nothing_is_defined_or_changed_while_polylang_is_active(): void {
		$this->assertTrue( Layer::polylang_is_active() );
		$this->assertFalse( Layer::is_active() );

		$file = wp_normalize_path( (string) ( new ReflectionFunction( 'pll_current_language' ) )->getFileName() );
		$this->assertStringContainsString( '/plugins/polylang/', $file, 'The function is Polylang\'s own.' );

		$switcher = wp_setup_nav_menu_item( get_post( (int) $this->site['menu_items']['switcher_en'] ) );
		$this->assertFalse( MenuItem::is_polylang_switcher( $switcher ), 'Polylang\'s switcher items are left to Polylang.' );
		$this->assertNotSame( 'Language switcher (from Polylang)', $switcher->type_label ?? '' );
	}

	public function test_wpmls_hooks_are_left_to_polylang_while_it_is_active(): void {
		$this->assertFalse( WpmlLayer::is_active(), 'Polylang answers WPML\'s hooks itself while both plugins run.' );
		$this->assertFalse( has_filter( 'wpml_current_language', array( WpmlAnswers::class, 'current_language' ) ) );
		$this->assertFalse( has_filter( 'wpml_object_id', array( WpmlAnswers::class, 'object_id' ) ) );
		$this->assertFalse( has_filter( 'wpml_active_languages', array( WpmlAnswers::class, 'active_languages' ) ) );

		WpmlLayer::load();
		$this->assertFalse( WpmlLayer::is_active(), 'Loading again changes nothing while Polylang is active.' );
	}

	public function test_languages_and_every_objects_translations_match_what_polylang_answered(): void {
		$view = $this->site['polylang_view'];

		// People who may see hidden languages, as Polylang lists inactive languages to its admins.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( $view['languages'], Languages::languages_list( array( 'fields' => 'slug' ) ) );
		$this->assertSame( $view['default'], Languages::default_language() );
		$this->assertSame( array_values( $this->site['languages'] ), Languages::languages_list( array( 'fields' => 'term_id' ) ), 'Polylang\'s language numbers.' );
		$this->assertSame( $view['strings'], Strings::translate_into( SiteChorusLabPolylangSite::SITE_TITLE, 'de' ) );

		foreach ( SiteChorusLabPolylangSite::STRINGS as $original => $german ) {
			$this->assertSame( $german, Strings::translate_into( $original, 'de' ) );
		}

		foreach ( $view['objects'] as $key => $polylang ) {
			[ $language, $translations ] = $polylang;
			$kind                        = str_starts_with( $key, 'term:' ) ? 'term' : 'post';
			$id                          = 'term' === $kind ? (int) $this->site['terms'][ substr( $key, 5 ) ] : (int) $this->site['posts'][ $key ];

			if ( 'post' === $kind && 'attachment' === get_post_type( $id ) ) {
				// Media files have no language in SiteChorus; their texts became the original's media texts.
				$this->assertFalse( Translations::language( $kind, $id ), $key );
				continue;
			}

			if ( false === $language ) {
				// Content without a Polylang language joined the main language.
				$this->assertSame( 'en', Translations::language( $kind, $id ), $key );
				continue;
			}

			$ours = Translations::all( $kind, $id );
			ksort( $ours );
			ksort( $translations );

			$this->assertSame( $language, Translations::language( $kind, $id ), $key );
			$this->assertSame( array_map( 'intval', $translations ), $ours, $key );
		}//end foreach
	}

	public function test_answers_on_english_and_german_pages_in_rest_and_in_the_admin(): void {
		$about_en = (int) $this->site['posts']['about_en'];
		$about_de = (int) $this->site['posts']['about_de'];

		$this->visit( $this->site['permalinks']['about_en'] );
		$this->assertSame( 'en', Languages::current() );
		$this->assertSame( 'en_US', Languages::current( 'locale' ) );
		$this->assertSame( 'English', Languages::current( 'name' ) );
		$this->assertSame( array( 'en', 'de' ), Languages::languages_list(), 'French was inactive in Polylang and is hidden now.' );
		$this->assertSame( $about_de, Translations::of( 'post', $about_en, 'de' ) );
		$this->assertSame( 0, Translations::of( 'post', $about_en, 'fr' ) );
		$this->assertSame( 'Read more', Strings::translate( 'Read more' ) );

		$this->visit( $this->site['permalinks']['about_de'] );
		$this->assertSame( 'de', Languages::current() );
		$this->assertSame( 'Deutsch', Languages::current( 'name' ), 'Polylang\'s own name of the language.' );
		$this->assertSame( 'de_DE', Languages::current( 'locale' ) );
		$this->assertSame( $about_de, Translations::of( 'post', $about_de ) );
		$this->assertSame( $about_en, Translations::of( 'post', $about_de, 'en' ) );
		$this->assertSame( $about_de, Translations::of( 'post', $about_en ) );
		$this->assertSame( home_url( '/de/' ), Languages::home_url() );
		$this->assertSame( 'http://example.org/de/', Languages::home_url( 'de' ) );
		unload_textdomain( Strings::DOMAIN, true );
		\WP_Translation_Controller::get_instance()->unload_textdomain( Strings::DOMAIN );
		$this->assertSame( 'Weiterlesen', Strings::translate( 'Read more' ), 'The imported texts, in the German page\'s compiled file.' );

		CurrentRequest::detect( WP_TESTS_DOMAIN, '/de/wp-json/wp/v2/pages' );
		RequestContext::enter_rest( null );
		$this->assertSame( 'de', Languages::current() );
		RequestContext::leave_rest( null );

		set_current_screen( 'dashboard' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-admin/' );
		$this->assertFalse( Languages::current() );
		$this->assertSame( 'en', Languages::default_language() );
		$this->assertSame( $about_de, Translations::of( 'post', $about_en, 'de' ) );
	}

	public function test_the_setup_checklist_counts_the_imported_switcher(): void {
		$steps = array_column( ( new SiteStatus() )->setup( Actor::system() )['steps'], null, 'id' );

		$this->assertTrue( $steps['switcher']['done'] );
	}
}
