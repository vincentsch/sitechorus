<?php
/**
 * Front page and posts page of a language that shows originals for missing
 * translations.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Content\PageFacts;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Post;

final class FallbackPagesTest extends RequestsTestCase {

	private int $home;
	private int $journal;
	private int $startseite;

	public function set_up(): void {
		parent::set_up();
		$this->add_german( true, array( 'content_policy' => 'fallback' ) );

		$this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->post_in( 'de', array( 'post_title' => 'Roggenbrot' ) );

		$this->home       = $this->post_in(
			'en',
			array(
				'post_type'    => 'page',
				'post_name'    => 'home',
				'post_title'   => 'Home',
				'post_content' => 'Welcome to the bakery.',
			)
		);
		$this->journal    = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'journal',
				'post_title' => 'Journal',
			)
		);
		$this->startseite = $this->post_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'startseite',
				'post_title'  => 'Startseite',
				'post_status' => 'draft',
			)
		);
		$this->link( 'post', $this->home, $this->startseite );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->home );
		update_option( 'page_for_posts', $this->journal );
	}

	/**
	 * The page content as the theme renders it in the main loop.
	 */
	private function rendered_content(): string {
		global $wp_query;

		rewind_posts();
		$this->assertTrue( have_posts() );
		the_post();

		try {
			return (string) apply_filters( 'the_content', get_the_content() );
		} finally {
			$wp_query->in_the_loop = false;
			wp_reset_postdata();
		}
	}

	public function test_the_edition_home_shows_the_original_front_page_in_place(): void {
		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertTrue( is_front_page() );
		$this->assertTrue( is_page() );
		$this->assertSame( $this->home, get_queried_object_id() );
		$this->assertSame( 'http://example.org/', get_permalink( $this->home ), 'The original keeps its own address.' );
		$this->assertTrue( PageFacts::current()->stand_in );
		$this->assertNull( PageFacts::current()->own_content );

		$this->assertNull( $this->request( 'http://example.org/' ) );
		$this->assertSame( $this->home, get_queried_object_id() );
		$this->assertFalse( PageFacts::current()->stand_in );
	}

	public function test_the_stand_in_carries_a_notice_in_the_visitors_language(): void {
		$this->visit( 'http://example.org/de/' );
		$content = $this->rendered_content();

		$this->assertStringStartsWith( '<p class="sitechorus-fallback-notice" lang="de" dir="ltr">This page is not available in German yet. You are reading the English version.</p>', $content );
		$this->assertStringContainsString( '<div class="sitechorus-fallback-content" lang="en" dir="ltr">', $content );
		$this->assertStringContainsString( 'Welcome to the bakery.', $content );
		$this->assertSame( 1, substr_count( $content . $this->rendered_content(), 'sitechorus-fallback-notice' ), 'The notice appears once.' );

		$this->visit( 'http://example.org/' );
		$this->assertStringNotContainsString( 'sitechorus-fallback', $this->rendered_content() );
	}

	public function test_themes_can_change_or_remove_the_notice(): void {
		$seen = array();
		add_filter(
			'sitechorus_fallback_notice',
			static function ( string $html, Edition $edition, WP_Post $original ) use ( &$seen ): string {
				$seen = array( $edition->id, $original->ID, str_contains( $html, 'lang="de"' ) );

				return '';
			},
			10,
			3
		);

		$this->visit( 'http://example.org/de/' );
		$content = $this->rendered_content();

		$this->assertSame( array( 'de', $this->home, true ), $seen );
		$this->assertStringStartsWith( '<div class="sitechorus-fallback-content" lang="en" dir="ltr">', $content );
	}

	public function test_a_published_translation_replaces_the_stand_in(): void {
		wp_publish_post( $this->startseite );

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertSame( $this->startseite, get_queried_object_id() );
		$this->assertFalse( PageFacts::current()->stand_in );
		$this->assertStringNotContainsString( 'sitechorus-fallback', $this->rendered_content() );
	}

	public function test_the_posts_page_stands_in_under_the_edition_address(): void {
		$this->assertNull( $this->request( 'http://example.org/de/journal/' ) );
		$this->assertFalse( is_404() );
		$this->assertTrue( is_home() );
		$this->assertSame( $this->journal, get_queried_object_id() );
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $this->main_query_titles() );
		$this->assertTrue( PageFacts::current()->stand_in );
		$this->assertTrue( PageFacts::current()->own_content );
		$this->assertSame( 'http://example.org/de/journal/', get_post_type_archive_link( 'post' ) );
		$this->assertSame( 'http://example.org/journal/', get_permalink( $this->journal ) );

		$this->assertNull( $this->request( 'http://example.org/journal/' ) );
		$this->assertSame( array( 'Rye bread' ), $this->main_query_titles() );
		$this->assertFalse( PageFacts::current()->stand_in );
		$this->assertSame( 'http://example.org/journal/', get_post_type_archive_link( 'post' ) );
	}

	public function test_hide_keeps_latest_posts_and_a_missing_posts_page(): void {
		( new EditionService() )->update( Actor::system(), 'de', array( 'content_policy' => 'hide' ) );

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );
		$this->assertFalse( PageFacts::current()->stand_in );

		$this->assertNull( $this->request( 'http://example.org/de/journal/' ) );
		$this->assertTrue( is_404() );
	}
}
