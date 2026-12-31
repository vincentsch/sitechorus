<?php
/**
 * "Show in languages": the block and the shortcode per request language,
 * on pages, feeds and REST, and the front-end admin bar node.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\ShowInLanguages;
use SiteChorus\Editor\AdminBar;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Admin_Bar;
use WP_REST_Request;

final class ShowInLanguagesTest extends RequestsTestCase {

	/**
	 * A footer that shows in German and Austrian German only.
	 */
	private const BLOCK = '<!-- wp:sitechorus/show-in {"editions":["de","de-at","xx"]} --><!-- wp:paragraph --><p>Impressum</p><!-- /wp:paragraph --><!-- /wp:sitechorus/show-in -->';

	public function set_up(): void {
		parent::set_up();
		$this->use_permalinks( '/%postname%/' );
		$this->add_german();
	}

	public function test_the_block_is_registered_with_its_editor_script(): void {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( ShowInLanguages::BLOCK );

		$this->assertNotNull( $type );
		$this->assertSame(
			array(
				'type'    => 'array',
				'items'   => array( 'type' => 'string' ),
				'default' => array(),
			),
			$type->attributes['editions']
		);
		$this->assertSame( array(), $type->view_script_handles, 'No script on the front end.' );
		$this->assertSame( array(), $type->style_handles );
	}

	public function test_the_block_and_the_shortcode_render_only_in_the_chosen_languages(): void {
		$shortcode = '[sitechorus_show editions="de, de-at"]Impressum [sitechorus_switcher layout="links"][/sitechorus_show]';

		// The paragraph renders; newer WordPress versions add a class to it.
		$this->visit( home_url( '/de/' ) );
		$this->assertMatchesRegularExpression( '#<p(?: class="wp-block-paragraph")?>Impressum</p>#', do_blocks( self::BLOCK ) );
		$this->assertStringStartsWith( 'Impressum ', do_shortcode( $shortcode ) );
		$this->assertStringNotContainsString( '[sitechorus_switcher', do_shortcode( $shortcode ), 'Shortcodes inside run.' );

		// Links follow the page's language, so the English home is named as it is.
		$this->visit( 'http://example.org/' );
		$this->assertSame( '', trim( do_blocks( self::BLOCK ) ) );
		$this->assertSame( '', do_shortcode( $shortcode ) );
		$this->assertStringContainsString( 'English only', do_shortcode( '[sitechorus_show editions="en"]English only[/sitechorus_show]' ) );
	}

	public function test_hidden_texts_are_what_the_page_does_not_show(): void {
		$content = '<!-- wp:paragraph --><p>Three people.</p><!-- /wp:paragraph -->' . self::BLOCK . 'Before [sitechorus_show editions="en"]English   only[/sitechorus_show] after';

		$this->visit( 'http://example.org/' );
		$this->assertSame( array( 'Impressum' ), ShowInLanguages::hidden_texts( $content ) );

		$this->visit( home_url( '/de/' ) );
		$this->assertSame( array( 'English only' ), ShowInLanguages::hidden_texts( $content ), 'Whitespace collapsed, as plain text.' );
		$this->assertSame( array(), ShowInLanguages::hidden_texts( '<p>No blocks here.</p>' ) );
	}

	public function test_an_empty_list_or_unknown_ids_show_nothing(): void {
		$this->visit( home_url( '/de/' ) );

		$this->assertSame( '', trim( do_blocks( '<!-- wp:sitechorus/show-in --><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --><!-- /wp:sitechorus/show-in -->' ) ) );
		$this->assertSame( '', trim( do_blocks( '<!-- wp:sitechorus/show-in {"editions":["xx"]} --><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --><!-- /wp:sitechorus/show-in -->' ) ) );
		$this->assertSame( '', do_shortcode( '[sitechorus_show]x[/sitechorus_show]' ) );
	}

	public function test_it_adds_no_query(): void {
		global $wpdb;

		$this->visit( home_url( '/de/' ) );
		do_blocks( self::BLOCK );

		$before = $wpdb->num_queries;
		do_blocks( self::BLOCK );
		do_shortcode( '[sitechorus_show editions="de"]x[/sitechorus_show]' );

		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_feeds_and_rest_follow_the_request_language(): void {
		$post = $this->post_in( 'de', array( 'post_content' => self::BLOCK . '<!-- wp:paragraph --><p>Brot</p><!-- /wp:paragraph -->' ) );

		$this->visit( home_url( '/de/feed/' ) );
		$this->assertTrue( is_feed() );
		$this->assertStringContainsString( 'Impressum', apply_filters( 'the_content', get_post_field( 'post_content', $post ) ) );

		CurrentRequest::detect( 'example.org', '/de/wp-json/wp/v2/posts/' . $post );
		$german = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ) )->get_data();
		$this->assertStringContainsString( 'Impressum', $german['content']['rendered'] );

		CurrentRequest::detect( 'example.org', '/wp-json/wp/v2/posts/' . $post );
		$english = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ) )->get_data();
		$this->assertStringNotContainsString( 'Impressum', $english['content']['rendered'] );
		$this->assertStringContainsString( 'Brot', $english['content']['rendered'] );
	}

	public function test_the_admin_bar_lists_the_page_languages_for_translators_only(): void {
		global $wpdb;

		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';

		$english = $this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$german  = $this->post_in( 'de', array( 'post_title' => 'Roggenbrot' ) );
		$this->link( 'post', $english, $german );
		$this->add_hidden_french();

		$this->visit( get_permalink( $english ) );

		// Visitors: no node and no query.
		$bar    = new WP_Admin_Bar();
		$before = $wpdb->num_queries;
		AdminBar::add( $bar );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertNull( $bar->get_node( AdminBar::NODE ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		AdminBar::add( $bar );
		$this->assertNull( $bar->get_node( AdminBar::NODE ), 'People without the capability never get it.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		AdminBar::add( $bar );

		// The words, and the code that replaces them on narrow screens.
		$this->assertSame( '<span class="sitechorus-ab-icon" aria-hidden="true"></span><span class="sitechorus-ab-name">Languages: English</span><span class="sitechorus-ab-code" aria-hidden="true">EN</span>', $bar->get_node( AdminBar::NODE )->title );
		$this->assertSame( 'English · This page', $bar->get_node( AdminBar::NODE . '-current' )->title );
		$this->assertSame( 'German · Not checked yet', $bar->get_node( AdminBar::NODE . '-de' )->title );
		$this->assertSame( get_permalink( $german ), $bar->get_node( AdminBar::NODE . '-de' )->href );
		$this->assertSame( 'French (Hidden) · Missing · Translate…', $bar->get_node( AdminBar::NODE . '-fr' )->title );
		$this->assertStringContainsString( 'view=translate', (string) $bar->get_node( AdminBar::NODE . '-fr' )->href );

		// Left in English on purpose: named so, and translating it is still offered.
		( new LeftUntranslated() )->set( Actor::command_line(), ObjectRef::post( $english ), 'fr', true );
		$bar = new WP_Admin_Bar();
		AdminBar::add( $bar );
		$this->assertSame( 'French (Hidden) · Left in English on purpose · Translate…', $bar->get_node( AdminBar::NODE . '-fr' )->title );
		$this->assertStringContainsString( 'view=translate', (string) $bar->get_node( AdminBar::NODE . '-fr' )->href );
	}
}
