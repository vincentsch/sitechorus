<?php
/**
 * What making links reads: the settings and the translatable types.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\RequestsTestCase;

/**
 * Every post and term link asks whether its type is translatable, which
 * reads the settings. A listing makes several links per post, so the
 * settings are decoded once per stored value and shared, and the default
 * types are worked out again only when the registered types, or whether
 * they are public, change.
 */
final class LinkReadsTest extends RequestsTestCase {

	public function test_the_links_of_a_loop_of_posts_share_one_reading_of_the_settings(): void {
		$this->add_german();

		$posts = array();

		for ( $i = 1; $i <= 10; $i++ ) {
			$term    = $this->term_in( 'de', 'category', array( 'slug' => 'kategorie-' . $i ) );
			$posts[] = array(
				'post' => $this->post_in(
					'de',
					array(
						'post_name'     => 'beitrag-' . $i,
						'post_category' => array( $term ),
					)
				),
				'term' => $term,
			);
		}

		$this->visit( 'http://example.org/de/' );

		$read = array();
		$spy  = static function ( $url ) use ( &$read ) {
			$read[] = ( new TranslatableTypes() )->settings();

			return $url;
		};

		add_filter( 'post_link', $spy, PHP_INT_MAX );
		add_filter( 'term_link', $spy, PHP_INT_MAX );

		foreach ( $posts as $index => $listed ) {
			$this->assertSame( 'http://example.org/de/beitrag-' . ( $index + 1 ) . '/', get_permalink( $listed['post'] ) );
			$this->assertSame( 'http://example.org/de/category/kategorie-' . ( $index + 1 ) . '/', get_term_link( $listed['term'] ) );
		}

		remove_filter( 'post_link', $spy, PHP_INT_MAX );
		remove_filter( 'term_link', $spy, PHP_INT_MAX );

		$this->assertCount( 20, $read );

		foreach ( $read as $settings ) {
			$this->assertSame( $read[0], $settings, 'Every link of the page reads the same settings, decoded once.' );
		}
	}

	public function test_settings_are_read_again_as_soon_as_they_change(): void {
		$store  = new SettingsStore();
		$before = $store->get();

		$this->assertSame( $before, $store->get() );
		$this->assertNull( $before->translatable_post_types );

		$store->save( $before->with_translatable_post_types( array( 'post', 'page' ) ) );
		$after = ( new SettingsStore() )->get();

		$this->assertNotSame( $before, $after );
		$this->assertSame( array( 'post', 'page' ), $after->translatable_post_types );
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'wp_block' ), 'The chosen list is used at once.' );

		// Settings another plugin puts in place of the stored ones, and back.
		$filtered = static fn (): string => SettingsStore::encode( Settings::defaults()->with_indexnow( true ) );
		add_filter( 'pre_option_' . SettingsStore::OPTION, $filtered );
		$this->assertTrue( $store->get()->indexnow );
		$this->assertNull( $store->get()->translatable_post_types );
		remove_filter( 'pre_option_' . SettingsStore::OPTION, $filtered );
		$this->assertSame( array( 'post', 'page' ), $store->get()->translatable_post_types );

		// An unreadable document gives the defaults.
		update_option( SettingsStore::OPTION, '{not json' );
		$this->assertEquals( Settings::defaults(), $store->get() );
	}

	public function test_default_types_follow_the_registered_types_during_the_request(): void {
		$types = new TranslatableTypes();

		$this->assertTrue( $types->is_post_type( 'post' ) );
		$this->assertFalse( $types->is_post_type( 'garden_tool' ) );
		$this->assertFalse( $types->is_taxonomy( 'garden_zone' ) );

		$tool = register_post_type( 'garden_tool', array( 'public' => true ) );
		register_taxonomy( 'garden_zone', 'post', array( 'public' => true ) );
		$zone = get_taxonomy( 'garden_zone' );

		$this->assertTrue( $types->is_post_type( 'garden_tool' ) );
		$this->assertTrue( $types->is_taxonomy( 'garden_zone' ) );
		$this->assertInstanceOf( \WP_Post_Type::class, $tool );
		$this->assertInstanceOf( \WP_Taxonomy::class, $zone );

		// Made private where they are registered, without registering them again.
		$tool->public = false;
		$zone->public = false;

		$this->assertFalse( $types->is_post_type( 'garden_tool' ), 'Made private in place.' );
		$this->assertFalse( $types->is_taxonomy( 'garden_zone' ), 'Made private in place.' );

		$tool->public = true;
		$zone->public = true;

		$this->assertTrue( $types->is_post_type( 'garden_tool' ), 'Made public again in place.' );
		$this->assertTrue( $types->is_taxonomy( 'garden_zone' ), 'Made public again in place.' );

		unregister_post_type( 'garden_tool' );
		register_post_type( 'garden_tool', array( 'public' => false ) );
		unregister_taxonomy( 'garden_zone' );

		$this->assertFalse( $types->is_post_type( 'garden_tool' ), 'Registered again, no longer public.' );
		$this->assertFalse( $types->is_taxonomy( 'garden_zone' ) );

		unregister_post_type( 'garden_tool' );

		$this->assertFalse( $types->is_post_type( 'garden_tool' ) );
		$this->assertTrue( $types->is_post_type( 'post' ) );
	}
}
