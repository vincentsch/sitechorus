<?php
/**
 * Site texts on the pages and feeds of each edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Options;

use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class SiteTextsFrontEndTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();

		update_option( 'blogname', 'Birch Garden' );
		update_option( 'blogdescription', 'Vegetables from our garden' );
	}

	public function tear_down(): void {
		remove_all_filters( 'sitechorus_translatable_options' );
		remove_all_filters( 'option_lab_seo_settings' );
		TranslatableOptions::forget();
		delete_option( 'lab_seo_settings' );

		parent::tear_down();
	}

	/**
	 * Set German texts.
	 *
	 * @param array<string,string|null> $texts Texts.
	 */
	private function german( array $texts ): void {
		( new SiteTextsService() )->update( Actor::system(), 'de', array( 'texts' => $texts ) );
	}

	public function test_german_pages_and_feeds_read_the_german_title_and_tagline(): void {
		$this->add_german();
		$this->german(
			array(
				'blogname'        => 'Birkengarten',
				'blogdescription' => 'Gemüse aus unserem Garten',
			)
		);

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'Birkengarten', get_bloginfo( 'name' ) );
		$this->assertSame( 'Gemüse aus unserem Garten', get_bloginfo( 'description' ) );
		$this->assertStringContainsString( 'Birkengarten', wp_get_document_title() );

		$this->visit( 'http://example.org/de/feed/' );
		$this->assertTrue( is_feed() );
		$this->assertSame( 'Birkengarten', get_bloginfo_rss( 'name' ) );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'Birch Garden', get_bloginfo( 'name' ) );
		$this->assertSame( 'Vegetables from our garden', get_bloginfo( 'description' ) );
	}

	public function test_a_text_the_edition_lacks_reads_as_the_main_one(): void {
		$this->add_german();
		$this->add_edition( 'fr', 'French', true, array( 'locale' => 'fr_FR' ) );
		$this->german( array( 'blogdescription' => 'Gemüse aus unserem Garten' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'Birch Garden', get_bloginfo( 'name' ) );

		$this->visit( 'http://example.org/fr/' );
		$this->assertSame( 'Vegetables from our garden', get_bloginfo( 'description' ) );
	}

	public function test_the_admin_and_rest_internals_read_the_real_options(): void {
		$this->add_german();
		$this->german( array( 'blogname' => 'Birkengarten' ) );

		$this->visit( 'http://example.org/de/' );

		RequestContext::enter_rest( null );
		try {
			$this->assertSame( 'Birch Garden', get_option( 'blogname' ) );
		} finally {
			RequestContext::leave_rest( null );
		}

		set_current_screen( 'options-general' );
		try {
			$this->assertSame( 'Birch Garden', get_option( 'blogname' ) );
		} finally {
			unset( $GLOBALS['current_screen'] );
		}
	}

	public function test_a_registered_text_inside_an_array_option_changes_only_its_path(): void {
		$this->add_german();
		update_option(
			'lab_seo_settings',
			array(
				'homepage_title' => 'Birch Garden: vegetables',
				'separator'      => '|',
			)
		);
		add_filter(
			'sitechorus_translatable_options',
			static function ( array $options ): array {
				$options[] = array(
					'key'   => 'lab_seo_settings/homepage_title',
					'label' => 'Home page title',
				);

				return $options;
			}
		);
		TranslatableOptions::forget();
		SiteTextFilters::register_option_filters();

		$this->german( array( 'lab_seo_settings/homepage_title' => 'Birkengarten: Gemüse' ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame(
			array(
				'homepage_title' => 'Birkengarten: Gemüse',
				'separator'      => '|',
			),
			get_option( 'lab_seo_settings' )
		);

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'Birch Garden: vegetables', get_option( 'lab_seo_settings' )['homepage_title'] );
	}

	public function test_reading_site_texts_asks_the_database_nothing(): void {
		global $wpdb;

		$this->add_german();
		$this->visit( 'http://example.org/de/' );

		$before = $wpdb->num_queries;
		$this->assertSame( 'Birch Garden', get_bloginfo( 'name' ) );
		$this->assertSame( $before, $wpdb->num_queries, 'Without site texts nothing is stored and nothing is asked.' );

		$this->german( array( 'blogname' => 'Birkengarten' ) );
		$this->visit( 'http://example.org/de/' );

		$before = $wpdb->num_queries;
		$this->assertSame( 'Birkengarten', get_bloginfo( 'name' ) );
		$this->assertSame( $before, $wpdb->num_queries, 'The site texts are autoloaded.' );
	}

	public function test_a_site_with_one_language_reads_its_options(): void {
		$this->visit( 'http://example.org/' );

		$this->assertSame( 'Birch Garden', get_bloginfo( 'name' ) );
		$this->assertFalse( get_option( 'sitechorus_site_texts' ) );
	}
}
