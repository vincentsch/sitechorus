<?php
/**
 * Homepage settings per edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class FrontPagesTest extends RequestsTestCase {

	private int $home;
	private int $startseite;
	private int $journal;
	private int $tagebuch;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();

		$this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->post_in( 'de', array( 'post_title' => 'Roggenbrot' ) );

		$this->home       = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'home',
				'post_title' => 'Home',
			)
		);
		$this->startseite = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'startseite',
				'post_title' => 'Startseite',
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
		$this->tagebuch   = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'tagebuch',
				'post_title' => 'Tagebuch',
			)
		);
		$this->link( 'post', $this->home, $this->startseite );
		$this->link( 'post', $this->journal, $this->tagebuch );
	}

	private function use_static_front_page(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->home );
		update_option( 'page_for_posts', $this->journal );
	}

	public function test_each_edition_shows_its_own_static_front_page(): void {
		$this->use_static_front_page();

		$this->assertNull( $this->request( 'http://example.org/' ) );
		$this->assertTrue( is_front_page() );
		$this->assertSame( $this->home, get_queried_object_id() );

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertTrue( is_front_page() );
		$this->assertSame( $this->startseite, get_queried_object_id() );
		$this->assertSame( $this->startseite, (int) get_option( 'page_on_front' ) );
	}

	public function test_front_pages_link_to_their_edition_home(): void {
		$this->use_static_front_page();

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.org/de/', get_permalink( $this->startseite ) );
		$this->assertSame( 'http://example.org/', get_permalink( $this->home ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'http://example.org/de/', get_permalink( $this->startseite ) );
		$this->assertSame( 'http://example.org/', get_permalink( $this->home ) );
		$this->assertSame( 'http://example.org/de/tagebuch/', get_permalink( (int) get_option( 'page_for_posts' ) ) );
	}

	public function test_each_edition_lists_its_posts_on_its_own_posts_page(): void {
		$this->use_static_front_page();

		$this->assertNull( $this->request( 'http://example.org/de/tagebuch/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( $this->tagebuch, get_queried_object_id() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );

		$this->assertNull( $this->request( 'http://example.org/journal/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( array( 'Rye bread' ), $this->main_query_titles() );
	}

	public function test_without_a_front_page_translation_the_edition_home_shows_latest_posts(): void {
		$this->use_static_front_page();
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $this->startseite ) );

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertTrue( is_home() );
		$this->assertTrue( is_front_page() );
		$this->assertSame( 'posts', get_option( 'show_on_front' ) );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );

		$this->assertNull( $this->request( 'http://example.org/' ) );
		$this->assertSame( $this->home, get_queried_object_id() );
	}

	public function test_a_draft_front_page_translation_counts_as_missing(): void {
		$this->use_static_front_page();
		wp_update_post(
			array(
				'ID'          => $this->startseite,
				'post_status' => 'draft',
			)
		);

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );
	}

	public function test_without_a_posts_page_translation_its_address_is_a_404(): void {
		$this->use_static_front_page();
		( new TranslationGroups() )->unlink( Actor::system(), ObjectRef::post( $this->tagebuch ) );

		$this->assertNull( $this->request( 'http://example.org/de/journal/' ) );
		$this->assertTrue( is_404() );

		$this->assertNull( $this->request( 'http://example.org/journal/' ) );
		$this->assertTrue( is_home() );
		$this->assertSame( array( 'Rye bread' ), $this->main_query_titles() );
	}

	public function test_latest_posts_homepages_list_each_edition(): void {
		update_option( 'show_on_front', 'posts' );

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertTrue( is_front_page() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );

		$this->assertNull( $this->request( 'http://example.org/' ) );
		$this->assertSame( array( 'Rye bread' ), $this->main_query_titles() );
	}

	public function test_the_admin_keeps_the_stored_settings(): void {
		$this->use_static_front_page();
		$this->visit( 'http://example.org/de/' );
		set_current_screen( 'options-reading' );

		try {
			$this->assertSame( $this->home, (int) get_option( 'page_on_front' ) );
			$this->assertSame( $this->journal, (int) get_option( 'page_for_posts' ) );
		} finally {
			set_current_screen( 'front' );
		}
	}
}
