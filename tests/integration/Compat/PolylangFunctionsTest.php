<?php
/**
 * Polylang's public functions on a site that runs SiteChorus instead.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use ReflectionFunction;
use SiteChorus\Compat\Polylang\Layer;
use SiteChorus\Compat\Polylang\Strings;
use SiteChorus\Compat\Polylang\Writes;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Tests\Support\ImportedPolylangTestCase;
use stdClass;
use WP_Error;
use WP_REST_Request;

final class PolylangFunctionsTest extends ImportedPolylangTestCase {

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		remove_all_filters( 'wp_doing_cron' );
		RequestContext::leave_rest( null );

		parent::tear_down();
	}

	public function test_every_documented_function_is_defined_by_sitechorus_and_nothing_of_polylang_itself(): void {
		$this->assertTrue( Layer::is_active() );
		$this->assertCount( 31, Layer::functions() );

		foreach ( Layer::functions() as $function ) {
			$this->assertTrue( function_exists( $function ), $function );
			$this->assertStringEndsWith( 'src/Compat/Polylang/functions.php', (string) ( new ReflectionFunction( $function ) )->getFileName(), $function );
		}

		$this->assertFalse( function_exists( 'PLL' ), 'SEO plugins switch their Polylang code on when PLL() exists.' );
		$this->assertFalse( defined( 'POLYLANG_VERSION' ) );
		$this->assertFalse( defined( 'POLYLANG_FILE' ) );
		$this->assertSame( array(), array_values( array_filter( get_declared_classes(), static fn ( string $name ): bool => str_starts_with( $name, 'PLL_' ) || 'PLL' === $name ) ) );
		$this->assertFalse( Layer::polylang_is_active() );
	}

	public function test_the_filter_turns_the_layer_off(): void {
		add_filter( Layer::FILTER, '__return_false' );

		try {
			$this->assertFalse( Layer::is_active() );
			$this->visit( home_url( '/de/' ) );
			$this->assertStringNotContainsString( 'lang-item', $this->menu_html(), 'Polylang\'s switcher item is left to the theme again.' );
		} finally {
			remove_filter( Layer::FILTER, '__return_false' );
		}
	}

	public function test_the_current_and_default_language_on_english_and_german_pages(): void {
		$this->visit( home_url( '/about/' ) );
		$this->assertSame( 'en', pll_current_language() );
		$this->assertSame( 'en_US', pll_current_language( 'locale' ) );
		$this->assertSame( 'en', pll_default_language() );

		$this->visit( home_url( '/de/ueber-uns/' ) );
		$this->assertSame( 'de', pll_current_language() );
		$this->assertSame( 'de', pll_current_language( 'slug' ) );
		$this->assertSame( 'de_DE', pll_current_language( 'locale' ) );
		$this->assertSame( 'German', pll_current_language( 'name' ) );
		$this->assertFalse( pll_current_language( 'flag' ), 'Fields Polylang does not document are false.' );
		$this->assertFalse( pll_current_language( 'OBJECT' ) );
		$this->assertSame( 'en', pll_default_language() );
		$this->assertSame( 'en_US', pll_default_language( 'locale' ) );
	}

	public function test_the_language_is_known_before_wordpress_parses_the_request(): void {
		// Detection runs when the plugin loads; WordPress has not parsed anything yet.
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/de/samen-aufbewahren/' );

		$this->assertSame( 'de', pll_current_language() );
		$this->assertSame( home_url( '/' ), pll_home_url() );
	}

	public function test_rest_answers_in_the_request_edition_and_the_admin_and_cron_have_no_current_language(): void {
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/de/wp-json/wp/v2/posts' );
		RequestContext::enter_rest( null );
		$this->assertSame( 'de', pll_current_language() );
		RequestContext::leave_rest( null );

		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-json/wp/v2/posts' );
		RequestContext::enter_rest( null );
		$this->assertSame( 'en', pll_current_language(), 'Unprefixed REST is the main language.' );
		RequestContext::leave_rest( null );

		set_current_screen( 'dashboard' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-admin/' );
		$this->assertFalse( pll_current_language() );
		$this->assertFalse( pll_current_language( 'locale' ) );
		$this->assertSame( 'en', pll_default_language() );
		$this->assertSame( 0, pll_get_post( $this->ids['about'] ), 'Without a current language there is no default target.' );
		$this->assertSame( $this->ids['ueber_uns'], pll_get_post( $this->ids['about'], 'de' ) );
		$this->assertSame( array( 'en', 'de' ), pll_languages_list(), 'Hidden languages only for people who may see them.' );
		unset( $GLOBALS['current_screen'] );

		add_filter( 'wp_doing_cron', '__return_true' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-cron.php' );
		$this->assertFalse( pll_current_language() );
		$this->assertSame( array( 'en', 'de', 'fr' ), pll_languages_list(), 'WP-Cron sees hidden languages.' );
	}

	public function test_languages_list_fields_hidden_languages_and_empty_languages(): void {
		$this->visit( home_url( '/de/' ) );

		$this->assertSame( array( 'en', 'de' ), pll_languages_list(), 'The hidden language is not listed for visitors.' );
		$this->assertSame( array( 'en', 'de' ), pll_languages_list( array( 'fields' => 'slug' ) ) );
		$this->assertSame( array( 2, 5 ), pll_languages_list( array( 'fields' => 'term_id' ) ), 'Polylang\'s numbers the importer recorded.' );
		$this->assertSame( array( 'en_US', 'de_DE' ), pll_languages_list( array( 'fields' => 'locale' ) ) );
		$this->assertSame( array( 'English', 'German' ), pll_languages_list( array( 'fields' => 'name' ) ) );

		$objects = pll_languages_list( array( 'fields' => '' ) );
		$this->assertCount( 2, $objects );
		$this->assertInstanceOf( stdClass::class, $objects[1] );
		$this->assertSame(
			array( 'term_id', 'name', 'slug', 'locale', 'w3c', 'is_rtl', 'flag_url', 'home_url', 'is_default' ),
			array_keys( get_object_vars( $objects[1] ) )
		);
		$this->assertSame( 5, $objects[1]->term_id );
		$this->assertSame( 'de', $objects[1]->slug );
		$this->assertSame( 'de', $objects[1]->w3c );
		$this->assertSame( 0, $objects[1]->is_rtl );
		$this->assertSame( home_url( '/de/' ), $objects[1]->home_url );
		$this->assertStringEndsWith( 'assets/flags/de.svg', $objects[1]->flag_url );
		$this->assertFalse( $objects[1]->is_default );
		$this->assertTrue( $objects[0]->is_default );

		// A language created in SiteChorus has no Polylang number.
		$this->add_edition( 'it', 'Italian', true, array( 'locale' => 'it_IT' ) );
		$this->assertSame( array( 2, 5, 0 ), pll_languages_list( array( 'fields' => 'term_id' ) ) );
		$this->assertSame( array( 'en', 'de' ), pll_languages_list( array( 'hide_empty' => 1 ) ), 'Italian has no published posts.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'en', 'de', 'fr', 'it' ), pll_languages_list(), 'People who may see hidden languages get them.' );
	}

	public function test_translations_of_posts_and_terms(): void {
		$this->visit( home_url( '/de/ueber-uns/' ) );

		$this->assertSame( $this->ids['ueber_uns'], pll_get_post( $this->ids['about'] ), 'The current language by default.' );
		$this->assertSame( $this->ids['about'], pll_get_post( $this->ids['ueber_uns'], 'en' ) );
		$this->assertSame( $this->ids['about'], pll_get_post( get_post( $this->ids['ueber_uns'] ), 'en' ) );
		$this->assertSame( 0, pll_get_post( $this->ids['contact'], 'de' ) );
		$this->assertSame( 0, pll_get_post( $this->ids['about'], 'fr' ), 'The hidden language does not exist for visitors.' );
		$this->assertSame( 0, pll_get_post( $this->ids['about'], 'xx' ) );
		$this->assertSame(
			array(
				'en' => $this->ids['about'],
				'de' => $this->ids['ueber_uns'],
			),
			pll_get_post_translations( $this->ids['ueber_uns'] ),
			'The object itself, keyed by language code.'
		);
		$this->assertSame( array( 'en' => $this->ids['contact'] ), pll_get_post_translations( $this->ids['contact'] ) );
		$this->assertSame( array(), pll_get_post_translations( 999999 ) );
		$this->assertSame(
			array(
				'en' => $this->ids['compost_en'],
				'de' => $this->ids['compost_de'],
			),
			pll_get_post_translations( $this->ids['compost_en'] ),
			'Drafts are translations too, as in Polylang.'
		);
		$this->assertSame( 'de', pll_get_post_language( $this->ids['ueber_uns'] ) );
		$this->assertSame( 'de_DE', pll_get_post_language( $this->ids['ueber_uns'], 'locale' ) );
		$this->assertSame( 'German', pll_get_post_language( $this->ids['ueber_uns'], 'name' ) );
		$this->assertFalse( pll_get_post_language( $this->ids['secret_fr'] ) );
		$this->assertFalse( pll_get_post_language( 999999 ) );

		$attachment = self::factory()->attachment->create();
		$this->assertFalse( pll_get_post_language( $attachment ), 'Media files have no language in SiteChorus.' );
		$this->assertSame( array(), pll_get_post_translations( $attachment ) );

		$this->assertSame( $this->ids['garten'], pll_get_term( $this->ids['garden'] ) );
		$this->assertSame( $this->ids['garden'], pll_get_term( $this->ids['garten'], 'en' ) );
		$this->assertSame(
			array(
				'en' => $this->ids['garden'],
				'de' => $this->ids['garten'],
			),
			pll_get_term_translations( $this->ids['garten'] )
		);
		$this->assertSame( 'de', pll_get_term_language( $this->ids['garten'] ) );
		$this->assertSame( 'en_US', pll_get_term_language( $this->ids['garden'], 'locale' ) );
		$this->assertFalse( pll_get_term_language( $this->ids['jardin'] ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_keys( pll_get_term_translations( $this->ids['garden'] ) ), 'People who may see the hidden language get its members.' );
	}

	public function test_home_url_and_translated_types(): void {
		$this->visit( home_url( '/de/' ) );

		$this->assertSame( home_url( '/de/' ), pll_home_url() );
		$this->assertSame( 'http://example.org/', pll_home_url( 'en' ) );
		$this->assertSame( 'http://example.org/de/', pll_home_url( 'de' ) );
		$this->assertTrue( pll_is_translated_post_type( 'page' ) );
		$this->assertFalse( pll_is_translated_post_type( 'attachment' ) );
		$this->assertTrue( pll_is_translated_taxonomy( 'category' ) );
		$this->assertFalse( pll_is_translated_taxonomy( 'nav_menu' ) );
		$this->assertSame( 3, pll_count_posts( 'en' ) );
		$this->assertSame( 1, pll_count_posts( 'de' ), 'The German draft does not count.' );
		$this->assertSame( 1, pll_count_posts( 'de', array( 'post_type' => 'page' ) ) );
		$this->assertSame(
			1,
			pll_count_posts(
				'en',
				array(
					'year'     => 2026,
					'monthnum' => 1,
					'day'      => 3,
				)
			)
		);
		$this->assertSame( 0, pll_count_posts( 'fr' ), 'The hidden language has nothing for visitors.' );
	}

	public function test_strings_with_and_without_a_translation(): void {
		$this->visit( home_url( '/de/' ) );
		$this->unload_strings();

		$this->assertSame( 'Weiterlesen', pll__( 'Read more' ) );
		$this->assertSame( 'Opening hours', pll__( 'Opening hours' ), 'The original without a translation.' );
		$this->assertSame( 'Weiterlesen', pll_esc_html__( 'Read more' ) );
		$this->assertSame( 'Weiterlesen', pll_esc_attr__( 'Read more' ) );
		$this->assertSame( 'Read more', pll_translate_string( 'Read more', 'en' ) );
		$this->assertSame( 'Weiterlesen', pll_translate_string( 'Read more', 'de' ) );
		$this->assertSame( 'Read more', pll_translate_string( 'Read more', 'fr' ), 'The hidden language is unknown to visitors.' );
		$this->assertSame( 'Read more', pll_translate_string( 'Read more', 'xx' ) );

		ob_start();
		pll_e( 'Read more' );
		pll_esc_html_e( 'Read more' );
		pll_esc_attr_e( 'Read more' );
		$this->assertSame( 'WeiterlesenWeiterlesenWeiterlesen', ob_get_clean() );

		$this->visit( 'http://example.org/' );
		$this->unload_strings();
		$this->assertSame( 'Read more', pll__( 'Read more' ) );
		$this->assertSame( 'Weiterlesen', pll_translate_string( 'Read more', 'de' ), 'Another language\'s file is read once per request.' );
	}

	public function test_register_string_writes_only_in_the_admin(): void {
		global $wpdb;

		$hash = CatalogueString::hash( Strings::DOMAIN, '', 'Opening hours' );

		$this->visit( home_url( '/' ) );
		pll_register_string( 'opening', 'Opening hours', 'Garden Notes' );
		Strings::flush();
		$this->assertSame( array(), ( new Catalogue() )->find_by_hash( array( $hash ) ), 'The front end writes nothing.' );

		set_current_screen( 'dashboard' );
		pll_register_string( 'opening', 'Opening hours', 'Garden Notes', true );
		pll_register_string( 'read', 'Read more', 'Garden Notes' );
		Strings::flush();

		$found = ( new Catalogue() )->find_by_hash( array( $hash, CatalogueString::hash( Strings::DOMAIN, '', 'Read more' ) ) );
		$this->assertArrayHasKey( $hash, $found );
		$this->assertSame( CatalogueString::FROM_SITE, $found[ $hash ]->source_kind );
		$this->assertSame( '', $found[ $hash ]->context, 'Polylang\'s group is not a translation context, so pll__() finds the text.' );
		$this->assertSame( CatalogueString::FROM_IMPORT, array_values( array_filter( $found, static fn ( CatalogueString $entry ): bool => 'Read more' === $entry->original ) )[0]->source_kind, 'A text already in the catalogue stays as it is.' );

		// A later page load that registers the same texts makes no query beyond reading the stored list.
		pll_register_string( 'opening', 'Opening hours', 'Garden Notes' );
		$queries = $wpdb->num_queries;
		Strings::flush();
		$this->assertLessThanOrEqual( 1, $wpdb->num_queries - $queries );
	}

	public function test_switch_language_changes_the_current_language_queries_and_locale(): void {
		$this->visit( home_url( '/' ) );
		$this->assertSame( 'en', pll_current_language() );

		$this->unload_strings();
		$this->assertSame( 'Read more', pll__( 'Read more' ) );

		// The test site has no German language pack, so WordPress cannot switch
		// its own locale; the texts still follow the language.
		$this->assertTrue( pll_switch_language( 'de' ) );

		$this->assertSame( 'de', pll_current_language() );
		$this->assertSame( 'de_DE', determine_locale() );
		$this->assertSame( 'Weiterlesen', pll__( 'Read more' ), 'Texts loaded before the switch load again in the new language.' );
		$this->assertSame( 'http://example.org/de/', home_url( '/' ) );
		$this->assertSame(
			array( $this->ids['seeds_de'] ),
			get_posts(
				array(
					'fields'           => 'ids',
					'suppress_filters' => false,
					'post__in'         => array( $this->ids['seeds_en'], $this->ids['seeds_de'], $this->ids['tomatoes_en'] ),
					'edition'          => 'de',
				)
			)
		);
		$this->assertContains(
			$this->ids['seeds_de'],
			( new \WP_Query(
				array(
					'fields'   => 'ids',
					'post__in' => array( $this->ids['seeds_en'], $this->ids['seeds_de'] ),
				)
			) )->posts,
			'Later queries list German.'
		);
		$this->assertNotContains(
			$this->ids['seeds_en'],
			( new \WP_Query(
				array(
					'fields'   => 'ids',
					'post__in' => array( $this->ids['seeds_en'], $this->ids['seeds_de'] ),
				)
			) )->posts,
			'The English original has a German translation, so German lists only that.'
		);

		$this->assertFalse( pll_switch_language( 'xx' ) );
		$this->assertFalse( pll_switch_language( 'fr' ), 'Visitors cannot switch to the hidden language.' );
		$this->assertSame( 'de', pll_current_language() );
	}

	public function test_set_language_and_save_translations_create_and_change_groups_as_the_system(): void {
		$en = self::factory()->post->create( array( 'post_title' => 'Watering' ) );
		$de = self::factory()->post->create( array( 'post_title' => 'Gießen' ) );

		$this->assertTrue( pll_set_post_language( $de, 'de' ) );
		$this->assertSame( 'de', ( new ObjectEditions() )->of_post( get_post( $de ) ) );
		$this->assertTrue( pll_set_post_language( $de, 'de' ), 'Setting the same language again is fine.' );

		$saved = pll_save_post_translations(
			array(
				'en' => $en,
				'de' => $de,
			)
		);
		$this->assertSame(
			array(
				'en' => $en,
				'de' => $de,
			),
			$saved
		);
		$this->assertSame(
			array(
				'en' => $en,
				'de' => $de,
			),
			pll_get_post_translations( $en )
		);

		$meta = GroupMeta::read( ObjectRef::post( $de ) );
		$this->assertSame( GroupMeta::ORIGIN_HUMAN, $meta['origin'] );
		$state = ( new TranslationState() )->for_object( Actor::system(), ObjectRef::post( $en ) );
		$this->assertSame( TranslationState::STATUS_UNKNOWN_BASELINE, array_column( $state['translations'], 'status', 'edition' )['de'], 'Linked translations start as Not checked yet.' );

		$entries = ( new ActivityLog() )->recent( Actor::system(), 5 );
		$this->assertSame( 'linked', $entries[0]['action'] );
		$this->assertSame( Actor::CHANNEL_SYSTEM, $entries[0]['channel'] );
		$this->assertSame( 'edition_assigned', $entries[1]['action'] );

		// A third language joins the group; a term is set and linked the same way.
		$fr = self::factory()->post->create( array( 'post_title' => 'Arroser' ) );
		$this->assertIsArray(
			pll_save_post_translations(
				array(
					'en' => $en,
					'fr' => $fr,
				)
			)
		);
		$this->assertSame( 'fr', ( new ObjectEditions() )->of_post( get_post( $fr ) ), 'The key\'s language is assigned first.' );

		$tag    = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$tag_de = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$this->assertTrue( pll_set_term_language( $tag_de, 'de' ) );
		$this->assertSame(
			array(
				'en' => $tag,
				'de' => $tag_de,
			),
			pll_save_term_translations(
				array(
					'en' => $tag,
					'de' => $tag_de,
				)
			)
		);
	}

	public function test_refusals_return_false_without_an_exception_and_name_the_reason_in_the_activity_log(): void {
		$this->assertFalse( pll_set_post_language( $this->ids['ueber_uns'], 'en' ), 'A linked page keeps its language.' );
		$this->assertSame( 'de', ( new ObjectEditions() )->of_post( get_post( $this->ids['ueber_uns'] ) ) );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( Writes::REFUSED, $entry['action'] );
		$this->assertSame( 'translations', $entry['kind'] );
		$this->assertStringStartsWith( 'Code written for Polylang called pll_set_post_language() for the page "Über uns". Nothing changed: ', $entry['message'] );

		$this->assertFalse( pll_set_post_language( $this->ids['contact'], 'xx' ) );
		$this->assertFalse( pll_set_post_language( 999999, 'de' ) );
		$this->assertFalse( pll_set_term_language( $this->ids['news'], 'xx' ) );
		$this->assertFalse(
			pll_save_post_translations(
				array(
					'en' => $this->ids['contact'],
					'de' => $this->ids['seeds_de'],
				)
			),
			'Posts and pages are never translations of each other.'
		);
		$this->assertFalse(
			pll_save_post_translations(
				array(
					'en' => $this->ids['tomatoes_en'],
					'de' => $this->ids['seeds_de'],
				)
			),
			'German is taken in that group: one member per language.'
		);
		$this->assertSame( array(), pll_save_post_translations( array() ) );
		$this->assertSame( array( 'en' => $this->ids['tomatoes_en'] ), pll_get_post_translations( $this->ids['tomatoes_en'] ) );
	}

	public function test_write_functions_work_inside_a_rest_request_by_a_user_without_sitechorus_rights(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertFalse( user_can( $author, Capabilities::TRANSLATE ) );
		wp_set_current_user( $author );

		// As a mu-plugin forcing new posts into English would.
		$seen = array();
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( &$seen ): void {
				if ( 'publish' === $new_status && 'publish' !== $old_status ) {
					$seen[ $post->ID ] = pll_set_post_language( $post->ID, 'en' );
				}
			},
			10,
			3
		);

		// The REST request comes in under /de/, so new posts would be German.
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/de/wp-json/wp/v2/posts' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_body_params(
			array(
				'title'  => 'A guide',
				'status' => 'publish',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$post_id = (int) $response->get_data()['id'];
		$this->assertSame( array( $post_id => true ), $seen );
		$this->assertSame( 'en', ( new ObjectEditions() )->of_post( get_post( $post_id ) ) );
		$this->assertSame( 'en', pll_get_post_language( $post_id ) );
	}

	public function test_insert_and_update_functions_put_objects_in_their_language(): void {
		$post_id = pll_insert_post(
			array(
				'post_title'   => 'Ernte',
				'post_status'  => 'publish',
				'translations' => array( 'en' => $this->ids['tomatoes_en'] ),
			),
			'de'
		);
		$this->assertIsInt( $post_id );
		$this->assertSame( 'de', pll_get_post_language( $post_id ) );
		$this->assertSame(
			array(
				'en' => $this->ids['tomatoes_en'],
				'de' => $post_id,
			),
			pll_get_post_translations( $post_id )
		);
		$this->assertInstanceOf( WP_Error::class, pll_insert_post( array( 'post_title' => 'X' ), 'xx' ) );

		$other = self::factory()->post->create();
		$this->assertSame(
			$other,
			pll_update_post(
				array(
					'ID'         => $other,
					'post_title' => 'Changed',
					'lang'       => 'de',
				)
			)
		);
		$this->assertSame( 'de', pll_get_post_language( $other ) );
		$this->assertSame( 'Changed', get_the_title( $other ) );

		// Whether HTML is filtered stays up to the request, as for `wp_update_post()`.
		$embed    = '<iframe src="https://garden.example/map"></iframe>';
		$filtered = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		kses_remove_filters();
		wp_update_post(
			array(
				'ID'           => $other,
				'post_content' => $embed,
			)
		);
		pll_update_post(
			array(
				'ID'         => $other,
				'post_title' => 'Map',
			)
		);
		$this->assertSame( $embed, get_post_field( 'post_content', $other ) );

		if ( $filtered ) {
			kses_init_filters();
		}

		$saves = did_action( 'save_post' );
		$this->assertSame(
			$other,
			pll_update_post(
				array(
					'ID'   => $other,
					'lang' => 'en',
				)
			)
		);
		$this->assertSame( 'en', pll_get_post_language( $other ) );
		$this->assertSame( $saves, did_action( 'save_post' ), 'Another language is no new text, so the page is not saved.' );
		$GLOBALS['post'] = get_post( $other ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As on that post's page.
		$this->assertInstanceOf(
			WP_Error::class,
			pll_update_post(
				array(
					'ID'   => 0,
					'lang' => 'de',
				)
			)
		);
		unset( $GLOBALS['post'] );
		$this->assertSame( 'en', pll_get_post_language( $other ), 'Not the post of the page that is shown.' );
		$this->assertInstanceOf(
			WP_Error::class,
			pll_update_post(
				array(
					'ID'   => 999999,
					'lang' => 'en',
				)
			)
		);

		$term = pll_insert_term(
			'Gemüse',
			'category',
			'de',
			array( 'translations' => array( 'en' => $this->ids['news'] ) )
		);
		$this->assertIsArray( $term );
		$this->assertSame( 'de', pll_get_term_language( (int) $term['term_id'] ) );
		$this->assertSame( $this->ids['news'], pll_get_term( (int) $term['term_id'], 'en' ) );

		$updated = pll_update_term( (int) $term['term_id'], array( 'name' => 'Gemüsegarten' ) );
		$this->assertIsArray( $updated );
		$this->assertSame( 'Gemüsegarten', get_term( (int) $term['term_id'] )->name );
		$this->assertInstanceOf( WP_Error::class, pll_update_term( 999999, array( 'name' => 'X' ) ) );
	}
}
