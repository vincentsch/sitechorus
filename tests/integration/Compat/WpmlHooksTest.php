<?php
/**
 * WPML's language hooks on a site that runs SiteChorus instead.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use ReflectionFunction;
use SiteChorus\Compat\Wpml\Layer;
use SiteChorus\Compat\Wpml\Strings;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\Compiler;
use SiteChorus\Strings\StringsService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Translation_Controller;

final class WpmlHooksTest extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
		$this->add_hidden_french();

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
		$this->ids['a_propos']  = $this->post_in(
			'fr',
			array(
				'post_type'  => 'page',
				'post_name'  => 'a-propos',
				'post_title' => 'À propos',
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
		$this->link( 'post', $this->ids['about'], $this->ids['ueber_uns'], $this->ids['a_propos'] );

		$this->ids['garden'] = $this->term_in(
			'en',
			'category',
			array(
				'name' => 'Garden',
				'slug' => 'garden',
			)
		);
		$this->ids['garten'] = $this->term_in(
			'de',
			'category',
			array(
				'name' => 'Garten',
				'slug' => 'garten',
			)
		);
		$this->link( 'term', $this->ids['garden'], $this->ids['garten'] );
	}

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		remove_all_filters( 'wp_doing_cron' );
		Strings::forget();
		Compiler::remove_all();
		unload_textdomain( Strings::DOMAIN, true );
		WP_Translation_Controller::get_instance()->unload_textdomain( Strings::DOMAIN );

		// Undo every locale a German page switched to.
		$restored = restore_previous_locale();
		while ( false !== $restored ) {
			$restored = restore_previous_locale();
		}

		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	public function test_the_hooks_are_answered_and_nothing_of_wpml_itself_is_defined(): void {
		$this->assertTrue( Layer::is_active() );
		$this->assertContains( 'wpml_permalink', Layer::hooks() );

		foreach ( Layer::hooks() as $hook ) {
			$this->assertTrue( has_filter( $hook ), $hook );
		}

		$this->assertTrue( function_exists( 'icl_object_id' ) );
		$this->assertStringEndsWith( 'src/Compat/Wpml/functions.php', (string) ( new ReflectionFunction( 'icl_object_id' ) )->getFileName() );
		$this->assertFalse( defined( 'ICL_LANGUAGE_CODE' ), 'Plugins switch their WPML integration on when they see it.' );
		$this->assertFalse( defined( 'ICL_SITEPRESS_VERSION' ) );
		$this->assertFalse( class_exists( 'SitePress', false ) );
	}

	public function test_english_and_german_pages_answer_their_own_language(): void {
		$this->visit( 'http://example.org/about/' );
		$this->assertSame( 'en', apply_filters( 'wpml_current_language', null ) );
		$this->assertSame( 'en', apply_filters( 'wpml_default_language', null ) );
		$this->assertSame( $this->ids['about'], apply_filters( 'wpml_object_id', $this->ids['ueber_uns'], 'page' ) );
		$this->assertSame( $this->ids['garden'], apply_filters( 'wpml_object_id', $this->ids['garten'], 'category' ) );

		$this->visit( 'http://example.org/de/ueber-uns/' );
		$this->assertSame( 'de', apply_filters( 'wpml_current_language', null ) );
		$this->assertSame( 'en', apply_filters( 'wpml_default_language', null ) );
		$this->assertSame( $this->ids['ueber_uns'], apply_filters( 'wpml_object_id', $this->ids['about'], 'page' ), 'The current language by default.' );
		$this->assertSame( $this->ids['ueber_uns'], apply_filters( 'wpml_object_id', (string) $this->ids['about'], 'post', false, 'de' ), '"post" stands for any post type.' );
		$this->assertSame( $this->ids['about'], apply_filters( 'wpml_object_id', $this->ids['ueber_uns'], 'page', false, 'en' ) );
		$this->assertSame( $this->ids['garten'], apply_filters( 'wpml_object_id', $this->ids['garden'], 'category' ) );
		$this->assertSame( $this->ids['ueber_uns'], icl_object_id( $this->ids['about'], 'page' ) );
		$this->assertSame( $this->ids['about'], icl_object_id( $this->ids['ueber_uns'], 'page', false, 'en' ) );
	}

	public function test_wpml_permalink_answers_as_sitechorus_url(): void {
		$about     = (string) get_permalink( $this->ids['about'] );
		$ueber_uns = (string) get_permalink( $this->ids['ueber_uns'] );

		$this->visit( $about );
		$this->assertSame( $ueber_uns, apply_filters( 'wpml_permalink', $about, 'de' ) );
		$this->assertSame( sitechorus_url( $about, 'de' ), apply_filters( 'wpml_permalink', $about, 'de', true ) );
		$this->assertSame( (string) get_term_link( $this->ids['garten'] ), apply_filters( 'wpml_permalink', (string) get_term_link( $this->ids['garden'] ), 'de' ) );

		// The current language by default.
		$this->visit( $ueber_uns );
		$this->assertSame( $ueber_uns, apply_filters( 'wpml_permalink', $about, null ) );

		// Unchanged: a language the site does not have, a page without a version, another site.
		$this->assertSame( $about, apply_filters( 'wpml_permalink', $about, 'xx' ) );
		$contact = (string) get_permalink( $this->ids['contact'] );
		$this->assertSame( $contact, apply_filters( 'wpml_permalink', $contact, 'de' ) );
		$this->assertSame( 'https://elsewhere.example/about/', apply_filters( 'wpml_permalink', 'https://elsewhere.example/about/', 'de' ) );
	}

	public function test_a_missing_translation_returns_null_or_the_original_as_asked(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertNull( apply_filters( 'wpml_object_id', $this->ids['contact'], 'page' ) );
		$this->assertNull( apply_filters( 'wpml_object_id', $this->ids['contact'], 'page', false ) );
		$this->assertSame( $this->ids['contact'], apply_filters( 'wpml_object_id', $this->ids['contact'], 'page', true ) );
		$this->assertNull( icl_object_id( $this->ids['contact'], 'page' ) );
		$this->assertSame( $this->ids['contact'], icl_object_id( $this->ids['contact'], 'page', true ) );

		// The hidden language does not exist for visitors.
		$this->assertNull( apply_filters( 'wpml_object_id', $this->ids['about'], 'page', false, 'fr' ) );
		$this->assertSame( $this->ids['about'], apply_filters( 'wpml_object_id', $this->ids['about'], 'page', true, 'fr' ) );
		$this->assertNull( apply_filters( 'wpml_object_id', $this->ids['about'], 'page', false, 'xx' ) );

		// Objects that do not exist, and types that are not translatable.
		$this->assertNull( apply_filters( 'wpml_object_id', 999999, 'page', true ) );
		$this->assertNull( apply_filters( 'wpml_object_id', $this->ids['about'], 'no_such_type', true ) );
		$attachment = self::factory()->attachment->create();
		$this->assertSame( $attachment, apply_filters( 'wpml_object_id', $attachment, 'attachment' ), 'Media files are the same in every language.' );
	}

	public function test_the_admin_has_the_main_language_and_sees_hidden_languages(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-admin/' );

		$this->assertSame( 'en', apply_filters( 'wpml_current_language', null ), 'As WPML\'s default admin language.' );
		$this->assertSame( $this->ids['about'], apply_filters( 'wpml_object_id', $this->ids['ueber_uns'], 'page' ) );
		$this->assertSame( $this->ids['a_propos'], apply_filters( 'wpml_object_id', $this->ids['about'], 'page', false, 'fr' ) );

		$languages = apply_filters( 'wpml_active_languages', null );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_keys( $languages ) );
		$this->assertSame( 'http://example.org/de/', $languages['de']['url'], 'In the admin every language links to its home.' );
		$this->assertSame( 1, $languages['en']['active'] );
		$this->assertSame( 0, $languages['de']['missing'] );

		add_filter( 'wp_doing_cron', '__return_true' );
		unset( $GLOBALS['current_screen'] );
		wp_set_current_user( 0 );
		$this->assertSame( 'en', apply_filters( 'wpml_current_language', null ) );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_keys( apply_filters( 'wpml_active_languages', null ) ), 'WP-Cron sees hidden languages.' );
	}

	public function test_active_languages_on_a_page_with_and_without_a_translation(): void {
		$this->visit( 'http://example.org/de/ueber-uns/' );

		$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		$this->assertSame( array( 'en', 'de' ), array_keys( $languages ), 'The hidden language is left out for visitors.' );
		$this->assertSame(
			array( 'id', 'active', 'native_name', 'translated_name', 'language_code', 'code', 'default_locale', 'url', 'country_flag_url', 'missing' ),
			array_keys( $languages['de'] )
		);
		$this->assertSame( 2, $languages['de']['id'] );
		$this->assertSame( 1, $languages['de']['active'] );
		$this->assertSame( 0, $languages['en']['active'] );
		$this->assertSame( 'German', $languages['de']['translated_name'] );
		$this->assertSame( 'de_DE', $languages['de']['default_locale'] );
		$this->assertSame( 'http://example.org/de/ueber-uns/', $languages['de']['url'] );
		$this->assertSame( 'http://example.org/about/', $languages['en']['url'] );
		$this->assertSame( 0, $languages['en']['missing'] );
		$this->assertStringEndsWith( '.svg', $languages['de']['country_flag_url'] );

		$this->assertSame( array( 'de', 'en' ), array_keys( apply_filters( 'wpml_active_languages', null, 'orderby=code' ) ) );
		$this->assertSame( array( 'en', 'de' ), array_keys( apply_filters( 'wpml_active_languages', null, 'orderby=code&order=desc' ) ) );
		$this->assertSame( array( 'de', 'en' ), array_keys( apply_filters( 'wpml_active_languages', null, 'orderby=id&order=desc' ) ) );

		$this->visit( 'http://example.org/contact/' );
		$languages = apply_filters( 'wpml_active_languages', null, 'skip_missing=0' );
		$this->assertSame( 1, $languages['de']['missing'] );
		$this->assertSame( 'http://example.org/de/', $languages['de']['url'], 'A language without a version links to its home.' );
		$this->assertSame( array( 'en' ), array_keys( apply_filters( 'wpml_active_languages', null, 'skip_missing=1' ) ) );
		$this->assertSame( 'http://example.org/?lang=de', apply_filters( 'wpml_active_languages', null, 'link_empty_to=http://example.org/?lang={%lang}' )['de']['url'] );

		// People who may see hidden languages get them too.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		RequestContext::forget_user();
		$this->visit( 'http://example.org/about/' );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_keys( apply_filters( 'wpml_active_languages', null ) ) );
		wp_set_current_user( 0 );
		RequestContext::forget_user();
	}

	public function test_language_details_share_the_originals_id_as_trid_across_the_group(): void {
		$this->visit( 'http://example.org/' );

		foreach ( array(
			'about'     => 'en',
			'ueber_uns' => 'de',
		) as $page => $language ) {
			$details = apply_filters(
				'wpml_element_language_details',
				null,
				array(
					'element_id'   => $this->ids[ $page ],
					'element_type' => 'page',
				)
			);

			$this->assertSame( $this->ids[ $page ], $details->element_id );
			$this->assertSame( $language, $details->language_code );
			$this->assertSame( $this->ids['about'], $details->trid, 'Every member shares the original\'s ID.' );
		}

		$this->assertNull(
			apply_filters(
				'wpml_element_language_details',
				null,
				array(
					'element_id'   => $this->ids['about'],
					'element_type' => 'post_page',
				)
			)->source_language_code,
			'The original has no source language.'
		);
		$this->assertSame(
			'en',
			apply_filters(
				'wpml_element_language_details',
				null,
				array(
					'element_id'   => $this->ids['ueber_uns'],
					'element_type' => 'post_page',
				)
			)->source_language_code
		);

		$alone = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => $this->ids['contact'],
				'element_type' => 'page',
			)
		);
		$this->assertSame( $this->ids['contact'], $alone->trid, 'An object without a group has its own ID.' );
		$this->assertNull( $alone->source_language_code );

		$term = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => $this->ids['garten'],
				'element_type' => 'tax_category',
			)
		);
		$this->assertSame( 'de', $term->language_code );
		$this->assertSame( $this->ids['garden'], $term->trid );
		$this->assertSame( 'en', $term->source_language_code );

		$this->assertNull(
			apply_filters(
				'wpml_element_language_details',
				null,
				array(
					'element_id'   => $this->ids['a_propos'],
					'element_type' => 'page',
				)
			),
			'Visitors do not see the hidden language.'
		);
		$this->assertSame( 'unchanged', apply_filters( 'wpml_element_language_details', 'unchanged', 'not an array' ) );
	}

	public function test_strings_are_registered_only_in_the_admin_and_translated_through_the_compiled_file(): void {
		$hash = CatalogueString::hash( Strings::DOMAIN, 'Potting Shed', 'Opening hours' );

		// A front-end request writes nothing.
		$this->visit( 'http://example.org/' );
		do_action( 'wpml_register_single_string', 'Potting Shed', 'opening-hours', 'Opening hours' );
		Strings::flush();
		$this->assertArrayNotHasKey( $hash, ( new Catalogue() )->find_by_hash( array( $hash ) ) );

		// An admin page adds it once, with WPML's context.
		set_current_screen( 'dashboard' );
		do_action( 'wpml_register_single_string', 'Potting Shed', 'opening-hours', 'Opening hours' );
		Strings::flush();
		$found = ( new Catalogue() )->find_by_hash( array( $hash ) );
		$this->assertArrayHasKey( $hash, $found );
		$this->assertSame( 'Potting Shed', $found[ $hash ]->context );
		$this->assertSame( CatalogueString::FROM_SITE, $found[ $hash ]->source_kind );
		$this->assertSame( array( $hash ), get_option( Strings::REGISTERED_OPTION ) );
		unset( $GLOBALS['current_screen'] );

		( new StringsService() )->set( Actor::system(), $found[ $hash ]->id, 'de', array( 'text' => 'Öffnungszeiten' ) );
		Strings::forget();

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'Öffnungszeiten', apply_filters( 'wpml_translate_single_string', 'Opening hours', 'Potting Shed', 'opening-hours' ) );
		$this->assertSame( 'Opening hours', apply_filters( 'wpml_translate_single_string', 'Opening hours', 'Other context', 'opening-hours' ), 'Texts are found by context and original.' );
		$this->assertSame( 'Opening hours', apply_filters( 'wpml_translate_single_string', 'Opening hours', 'Potting Shed', 'opening-hours', 'en' ) );

		// A new request loads the text domain again, for its own language.
		$this->visit( 'http://example.org/' );
		unload_textdomain( Strings::DOMAIN, true );
		WP_Translation_Controller::get_instance()->unload_textdomain( Strings::DOMAIN );
		$this->assertSame( 'Opening hours', apply_filters( 'wpml_translate_single_string', 'Opening hours', 'Potting Shed', 'opening-hours' ) );
		$this->assertSame( 'Öffnungszeiten', apply_filters( 'wpml_translate_single_string', 'Opening hours', 'Potting Shed', 'opening-hours', 'de' ), 'Another language reads its compiled file.' );
	}
}
