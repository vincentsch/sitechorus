<?php
/**
 * The switcher naming each entry by the title of the version it links to.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Options\SiteTexts;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Switcher;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Integration\Seo\SearchEngineTestCase;

final class TitleNamesTest extends SearchEngineTestCase {

	public function set_up(): void {
		parent::set_up();

		update_option( 'blogname', 'Garden Diary' );
		wp_dequeue_style( Assets::STYLE );
	}

	public function tear_down(): void {
		delete_option( SiteTexts::OPTION );
		SiteTexts::forget();
		wp_dequeue_style( Assets::STYLE );

		parent::tear_down();
	}

	public function test_a_post_links_its_other_version_by_that_versions_title(): void {
		$this->visit( get_permalink( $this->ids['post_en_1'] ) );

		$this->assertSame(
			'<nav class="sitechorus-switcher sitechorus-switcher--list" aria-label="Language"><ul class="sitechorus-switcher__list">'
				. '<li class="sitechorus-switcher__item lang-item lang-item-de"><a class="sitechorus-switcher__link" href="' . get_permalink( $this->ids['post_de_1'] ) . '" hreflang="de" lang="de">Tomaten 1<span class="screen-reader-text"> (German)</span></a></li>'
				. '</ul></nav>',
			self::other_version()
		);
	}

	public function test_a_page_and_the_way_back_name_the_version_in_its_own_language(): void {
		$this->visit( get_permalink( $this->ids['about'] ) );
		$this->assertStringContainsString( 'hreflang="de" lang="de">Über uns<span class="screen-reader-text"> (German)</span></a>', self::other_version() );

		$this->visit( get_permalink( $this->ids['ueber_uns'] ) );
		$this->assertStringContainsString( '" hreflang="en" lang="en">About<span class="screen-reader-text"> (English)</span></a>', self::other_version() );
		$this->assertStringContainsString( 'href="' . get_permalink( $this->ids['about'] ) . '"', self::other_version() );
	}

	public function test_the_static_front_page_and_the_posts_page_are_named_by_their_pages(): void {
		$this->visit( home_url( '/' ) );
		$this->assertStringContainsString( '<a class="sitechorus-switcher__link" href="' . home_url( '/de/' ) . '" hreflang="de" lang="de">Startseite<span class="screen-reader-text"> (German)</span></a>', self::other_version() );

		$this->visit( home_url( '/de/' ) );
		$this->assertStringContainsString( 'hreflang="en" lang="en">Home<span class="screen-reader-text"> (English)</span></a>', self::other_version() );

		$this->visit( get_permalink( $this->ids['blog'] ) );
		$this->assertStringContainsString( 'hreflang="de" lang="de">Tagebuch<span class="screen-reader-text"> (German)</span></a>', self::other_version() );
	}

	public function test_a_home_listing_posts_is_named_by_the_site_title_in_that_language(): void {
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );

		$this->visit( home_url( '/' ) );
		$this->assertStringContainsString( 'hreflang="de" lang="de">Garden Diary<span class="screen-reader-text"> (German)</span></a>', self::other_version(), 'Without its own site text a language shows the site title.' );

		update_option( SiteTexts::OPTION, ( new SiteTexts( array( 'de' => array( 'blogname' => 'Gartentagebuch' ) ) ) )->to_option() );
		SiteTexts::forget();

		$this->visit( home_url( '/' ) );
		$this->assertStringContainsString( '<a class="sitechorus-switcher__link" href="' . home_url( '/de/' ) . '" hreflang="de" lang="de">Gartentagebuch<span class="screen-reader-text"> (German)</span></a>', self::other_version() );

		$this->visit( home_url( '/de/' ) );
		$this->assertStringContainsString( 'hreflang="en" lang="en">Garden Diary<span class="screen-reader-text"> (English)</span></a>', self::other_version(), 'The main language shows the site title as stored.' );
	}

	public function test_a_term_archive_is_named_by_the_terms_name_in_that_language(): void {
		$this->visit( get_term_link( $this->ids['garden'] ) );

		$this->assertStringContainsString( '<a class="sitechorus-switcher__link" href="' . get_term_link( $this->ids['garten'] ) . '" hreflang="de" lang="de">Garten<span class="screen-reader-text"> (German)</span></a>', self::other_version() );
	}

	public function test_other_archives_and_pages_without_a_version_show_the_languages_name(): void {
		$this->visit( home_url( '/2026/01/' ) );
		$this->assertTrue( is_month() );
		$this->assertStringContainsString( 'hreflang="de" lang="de">German</a>', self::other_version(), 'A date archive has no title of its own.' );
		$this->assertStringNotContainsString( 'screen-reader-text', self::other_version() );

		$this->visit( get_permalink( $this->ids['pickles'] ) );
		$this->assertSame( '', self::other_version(), 'With missing: hide a page without a version shows nothing, as the snippet did.' );

		$home = Switcher::render( new Options( names: 'title', current: 'hide' ) );
		$this->assertStringContainsString( 'href="' . home_url( '/de/' ) . '" hreflang="de" lang="de">German<span class="screen-reader-text" lang="en"> (home page)</span></a>', $home, 'A home linked for want of a version is named by its language.' );
	}

	public function test_the_current_entry_shows_the_pages_own_title_when_it_is_shown(): void {
		$this->visit( get_permalink( $this->ids['post_de_2'] ) );

		$html = Switcher::render( new Options( names: 'title' ) );

		$this->assertStringContainsString( '<span class="sitechorus-switcher__link" lang="de" aria-current="true">Tomaten 2<span class="screen-reader-text"> (German)</span></span>', $html );
		$this->assertStringContainsString( 'hreflang="en" lang="en">Tomatoes 2<span class="screen-reader-text"> (English)</span></a>', $html );
	}

	public function test_titles_are_plain_text_and_escaped(): void {
		wp_update_post(
			array(
				'ID'         => $this->ids['post_de_3'],
				'post_title' => 'Tomaten & <em>Bohnen</em>',
			)
		);
		$this->visit( get_permalink( $this->ids['post_en_3'] ) );

		$this->assertStringContainsString( 'lang="de">Tomaten &amp; Bohnen<span class="screen-reader-text">', self::other_version() );
	}

	public function test_targets_carry_titles_only_for_switchers_named_by_title(): void {
		$this->visit( get_permalink( $this->ids['post_en_1'] ) );

		$native = Targets::current( new Options() );
		$titled = Targets::current( new Options( names: 'title' ) );

		$this->assertNull( $native[1]->title );
		$this->assertSame( Target::VERSION, $titled[1]->kind );
		$this->assertSame( 'Tomaten 1', $titled[1]->title );
		$this->assertSame( 'Tomatoes 1', $titled[0]->title );
	}

	public function test_titles_add_no_query_to_a_page_with_a_switcher(): void {
		$this->visit( get_permalink( $this->ids['ueber_uns'] ) );
		Switcher::render( new Options() );

		$before = get_num_queries();
		$html   = self::other_version();

		$this->assertStringContainsString( '>About<', $html );
		$this->assertSame( $before, get_num_queries(), 'The versions\' posts are in WordPress\'s caches already.' );

		$this->visit( get_term_link( $this->ids['garten'] ) );
		Switcher::render( new Options() );

		$before = get_num_queries();
		$this->assertStringContainsString( '>Garden<', self::other_version() );
		$this->assertSame( $before, get_num_queries(), 'So are the versions\' terms.' );
	}

	public function test_block_shortcode_and_template_function_accept_the_title_names(): void {
		$this->visit( get_permalink( $this->ids['about'] ) );

		$function  = sitechorus_switcher(
			array(
				'names'   => 'title',
				'current' => 'hide',
				'missing' => 'hide',
			)
		);
		$shortcode = do_shortcode( '[sitechorus_switcher names="title" current="hide" missing="hide"]' );
		$block     = do_blocks( '<!-- wp:sitechorus/switcher {"names":"title","current":"hide","missing":"hide"} /-->' );

		$this->assertStringContainsString( '>Über uns<span class="screen-reader-text"> (German)</span>', $function );
		$this->assertSame( $function, $shortcode );
		$this->assertSame( str_replace( 'class="sitechorus-switcher sitechorus-switcher--list"', 'class="sitechorus-switcher sitechorus-switcher--list wp-block-sitechorus-switcher"', $function ), trim( $block ) );
		$this->assertTrue( Options::is_valid( array( 'names' => 'title' ) ) );
	}

	/**
	 * The link to this page in the other language, named by that version's title.
	 *
	 * @return string
	 */
	private static function other_version(): string {
		return Switcher::render( new Options( names: 'title', current: 'hide', missing: 'hide' ) );
	}
}
