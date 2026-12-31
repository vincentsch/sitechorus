<?php
/**
 * Rules from themes' and plugins' wpml-config.xml on a SiteChorus site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TermCopier;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Tests\Support\JobsTestCase;
use SiteChorus\Tests\Support\WpmlFixtures;

final class WpmlConfigTest extends JobsTestCase {

	use WpmlFixtures;

	public function tear_down(): void {
		foreach ( array( 'garden-shop-extras', 'garden-shop-broken' ) as $folder ) {
			$file = self::$wpml_plugins[ $folder ]['file'];

			if ( is_plugin_active( $file ) ) {
				deactivate_plugins( $file, true );
			}
		}

		self::remove_wpml_plugins();
		$this->forget_wpml_rules();
		delete_option( 'garden_shop_settings' );
		delete_option( 'garden_shop_footer' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );

		parent::tear_down();
	}

	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	/**
	 * A published post of the fixture plugin's fields.
	 *
	 * @param string $post_type Post type.
	 * @return int
	 */
	private function product( string $post_type = 'post' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'    => $post_type,
				'post_title'   => 'Tomato seeds',
				'post_content' => '<!-- wp:paragraph --><p>Sow in spring.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);

		update_post_meta( $id, 'garden_shop_subtitle', 'Sweet and early' );
		update_post_meta( $id, 'garden_shop_care', 'Water every morning' );
		update_post_meta( $id, 'garden_shop_price', '3.50' );
		update_post_meta( $id, 'garden_shop_sku', 'TS-01' );
		update_post_meta( $id, 'garden_shop_views', '120' );

		return $id;
	}

	/**
	 * The keys of a post's custom field parts.
	 *
	 * @param int $post_id Post.
	 * @return list<string>
	 */
	private function field_parts( int $post_id ): array {
		$keys = array_map( static fn ( $segment ): string => $segment->key, ( new PostSegmenter() )->segment( get_post( $post_id ) )->segments() );

		return array_values( array_filter( $keys, static fn ( string $key ): bool => str_starts_with( $key, 'meta/' ) ) );
	}

	public function test_activating_a_plugin_reads_its_file_and_deactivating_forgets_it(): void {
		$plugin = self::install_wpml_plugin( 'garden-shop-extras' );
		$this->assertFalse( get_option( FileRules::OPTION ) );

		$this->assertNull( activate_plugin( $plugin ) );

		$stored = FileRules::stored();
		$this->assertSame(
			array(
				array(
					'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
					'plugin' => 'Garden Shop Extras',
					'status' => 'read',
					'error'  => '',
				),
			),
			$stored['files']
		);
		$this->assertSame( 'translate', $stored['meta_keys']['garden_shop_subtitle']['rule'] );
		$this->assertSame( array( 'shortcodes', 'language-switcher-settings' ), array_column( $stored['ignored'], 'section' ) );
		$this->assertSame( array( 'garden_product' => 'Garden Shop Extras' ), FileRules::post_types() );
		$this->assertSame( SITECHORUS_VERSION, FileRules::defaults()['read_by'] );

		$raw = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", FileRules::OPTION ) );
		$this->assertContains( $raw, array( 'no', 'off' ), 'The whole result is not autoloaded.' );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( FileRules::ACTIVITY, $entry['action'] );
		$this->assertSame( 'settings', ActivityLog::kind_of( $entry['action'] ) );
		$this->assertSame( 1, $entry['details']['counts']['files'] );
		$this->assertSame( 5, $entry['details']['counts']['meta_keys'] );
		$this->assertSame( 4, $entry['details']['counts']['options'] );

		// Reading again without a change records nothing more.
		FileRules::refresh( Actor::system() );
		$this->assertSame( $entry['id'], ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['id'] );

		deactivate_plugins( $plugin );
		$this->assertFalse( get_option( FileRules::OPTION ), 'Without files nothing is stored.' );
		$this->assertSame( array(), FileRules::meta_keys() );
		$this->assertSame( 0, ( new ActivityLog() )->recent( Actor::system(), 1 )[0]['details']['counts']['files'] );
	}

	public function test_a_broken_file_is_named_and_never_fatal(): void {
		$this->assertNull( activate_plugin( self::install_wpml_plugin( 'garden-shop-broken' ) ) );
		$this->assertNull( activate_plugin( self::install_wpml_plugin( 'garden-shop-extras' ) ) );

		$files = FileRules::stored()['files'];
		$this->assertSame( array( 'Garden Shop Broken Add-on', 'Garden Shop Extras' ), array_column( $files, 'plugin' ) );
		$this->assertSame( array( 'broken', 'read' ), array_column( $files, 'status' ) );
		$this->assertStringContainsString( 'not valid XML', $files[0]['error'] );
		$this->assertArrayHasKey( 'garden_shop_subtitle', FileRules::meta_keys(), 'The other file still counts.' );
	}

	public function test_a_new_sitechorus_version_reads_the_files_on_the_first_admin_page(): void {
		self::install_wpml_plugin( 'garden-shop-extras' );
		update_option( 'active_plugins', array( 'garden-shop-extras/garden-shop-extras.php' ) );

		FileRules::refresh_when_new();
		$this->assertArrayHasKey( 'garden_shop_subtitle', FileRules::meta_keys(), 'Never read before: read now.' );

		update_option( FileRules::DEFAULTS_OPTION, (string) wp_json_encode( array( 'read_by' => '0.0.1' ) ) );
		update_option( FileRules::OPTION, '' );
		FileRules::forget();
		FileRules::refresh_when_new();
		$this->assertArrayHasKey( 'garden_shop_subtitle', FileRules::meta_keys(), 'Read again after an update.' );

		// A change of plugins no reading hook saw, as on another site of a network.
		update_option(
			FileRules::DEFAULTS_OPTION,
			(string) wp_json_encode(
				array(
					'read_by' => SITECHORUS_VERSION,
					'sources' => 'before',
				)
			)
		);
		update_option( FileRules::OPTION, '' );
		FileRules::forget();
		FileRules::refresh_when_new();
		$this->assertArrayHasKey( 'garden_shop_subtitle', FileRules::meta_keys() );
		$this->assertSame( FileRules::sources_fingerprint(), FileRules::defaults()['sources'] );

		// Nothing changed: nothing is read.
		update_option( FileRules::OPTION, '' );
		FileRules::forget();
		FileRules::refresh_when_new();
		$this->assertSame( array(), FileRules::stored()['files'] );
	}

	public function test_field_rules_decide_a_copy_and_a_run(): void {
		$this->store_garden_shop_rules();
		$source = $this->product();

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de' )['post_id'];
		$this->assertSame( '3.50', get_post_meta( $copy, 'garden_shop_price', true ) );
		$this->assertSame( 'TS-01', get_post_meta( $copy, 'garden_shop_sku', true ), 'copy-once copies into a new translation.' );
		$this->assertSame( '', get_post_meta( $copy, 'garden_shop_views', true ) );
		$this->assertSame( '', get_post_meta( $copy, 'garden_shop_subtitle', true ), 'Translated fields are parts, not copies.' );

		$this->assertSame( array( 'meta/garden_shop_care', 'meta/garden_shop_subtitle' ), $this->field_parts( $source ) );

		$other = $this->product();
		$job   = $this->work( $this->start_ai( array( $other ) ) );
		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job ) );

		$german = 0;
		foreach ( ( new Counterparts() )->members( ObjectRef::post( $other ) ) as $member ) {
			if ( 'de' === $member['edition'] ) {
				$german = $member['id'];
			}
		}

		$this->assertGreaterThan( 0, $german );
		$this->assertSame( 'DE Sweet and early', get_post_meta( $german, 'garden_shop_subtitle', true ) );
		$this->assertSame( 'DE Water every morning', get_post_meta( $german, 'garden_shop_care', true ) );
		$this->assertSame( '3.50', get_post_meta( $german, 'garden_shop_price', true ) );
		$this->assertSame( '', get_post_meta( $german, 'garden_shop_views', true ) );
	}

	public function test_a_persons_setting_wins_and_the_filter_still_adjusts_the_result(): void {
		$this->store_garden_shop_rules();
		$source = $this->product();

		$changed = $this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'ignored_meta_keys' => array( 'garden_shop_care' ),
					'copied_meta_keys'  => array( 'garden_shop_subtitle' ),
				)
			)
		);
		$this->assertSame( array( 'copied_meta_keys', 'ignored_meta_keys' ), $changed['fields'] );

		$this->assertSame( array(), $this->field_parts( $source ), '"Leave alone" wins over translate; copy wins over translate.' );

		$copy = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de' )['post_id'];
		$this->assertSame( 'Sweet and early', get_post_meta( $copy, 'garden_shop_subtitle', true ) );
		$this->assertSame( '', get_post_meta( $copy, 'garden_shop_care', true ) );

		$sources = $this->data( $this->api( 'GET', '/settings' ) )['rule_sources']['meta_keys'];
		$this->assertArrayNotHasKey( 'garden_shop_care', $sources, 'Only rules in effect are listed.' );
		$this->assertArrayNotHasKey( 'garden_shop_subtitle', $sources );
		$this->assertSame( 'copy', $sources['garden_shop_price']['rule'] );

		// A key in two of the person's lists is refused.
		$error = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'translatable_meta_keys' => array( 'garden_shop_care' ) ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( array( 'translatable_meta_keys[0]' ), array_column( $error['data']['details']['errors'], 'field' ) );
		$this->assertStringContainsString( 'left alone', $error['data']['details']['errors'][0]['message'] );

		$adjust = static fn ( array $keys ): array => array_merge( $keys, array( 'garden_shop_views' ) );
		add_filter( 'sitechorus_translatable_meta_keys', $adjust );
		$this->assertSame( array( 'meta/garden_shop_views' ), $this->field_parts( $source ) );
		remove_filter( 'sitechorus_translatable_meta_keys', $adjust );

		$this->assertSame( array(), ( new SettingsStore() )->get()->translatable_meta_keys, 'File rules are never written into the settings.' );
	}

	public function test_the_block_attributes_a_file_declares_are_parts(): void {
		$this->store_garden_shop_rules();
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Notice',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:garden-shop/notice {"heading":"Fresh seeds","buttonLabel":"Order now","link":"https://example.org/order","tone":"green"} /-->',
			)
		);

		$keys = array_map( static fn ( $segment ): string => $segment->key, ( new PostSegmenter() )->segment( get_post( $post ) )->segments() );

		$this->assertContains( 'blocks/0/@heading', $keys );
		$this->assertContains( 'blocks/0/@buttonLabel', $keys );
		$this->assertNotContains( 'blocks/0/@link', $keys, 'Link attributes are not text.' );
		$this->assertNotContains( 'blocks/0/@tone', $keys );
	}

	public function test_term_fields_to_copy_go_into_new_term_translations(): void {
		$this->store_garden_shop_rules();
		$term = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'Tomatoes',
			)
		);
		update_term_meta( $term, 'garden_range_colour', 'red' );
		update_term_meta( $term, 'garden_range_tagline', 'Sun-ripened' );

		$copy = (int) ( new TermCopier() )->copy( Actor::system(), $term, 'de' )['term_id'];

		$this->assertSame( 'red', get_term_meta( $copy, 'garden_range_colour', true ) );
		$this->assertSame( '', get_term_meta( $copy, 'garden_range_tagline', true ), 'Translated term fields are listed as not supported.' );
	}

	public function test_admin_texts_register_as_site_texts_and_an_over_long_one_is_listed_as_not_supported(): void {
		update_option(
			'garden_shop_settings',
			array(
				'banner_title' => 'Spring sale',
				'emails'       => array( 'thank_you' => 'Thank you for your order' ),
				'terms_text'   => str_repeat( 'Our terms. ', 120 ),
				'currency'     => 'EUR',
			)
		);
		$this->store_garden_shop_rules( array( 'garden_shop_settings/terms_text' => str_repeat( 'Our terms. ', 120 ) ) );

		$entry = TranslatableOptions::find( 'garden_shop_settings/banner_title' );
		$this->assertNotNull( $entry );
		$this->assertSame( 'garden_shop_settings/banner_title (Garden Shop Extras)', $entry['label'] );
		$this->assertNotNull( TranslatableOptions::find( 'garden_shop_settings/emails/thank_you' ) );
		$this->assertNull( TranslatableOptions::find( 'garden_shop_settings/terms_text' ) );
		$this->assertContains( 'garden_shop_settings/terms_text', array_column( FileRules::stored()['unsupported'], 'name' ) );

		$this->assertSame( 'Garden Shop Extras', $this->data( $this->api( 'GET', '/settings' ) )['rule_sources']['options']['garden_shop_settings/banner_title']['plugin'] );
	}

	public function test_a_files_type_counts_only_while_the_person_has_not_chosen_a_list(): void {
		$this->store_garden_shop_rules();
		$types = new TranslatableTypes();

		$this->assertTrue( $types->is_post_type( 'garden_product' ), 'Not public, but the file makes it translatable.' );
		$this->assertTrue( $types->is_taxonomy( 'garden_range' ) );

		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertContains( 'garden_product', $settings['translated_now']['post_types'] );
		$this->assertSame(
			array(
				'rule'   => 'translate',
				'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
				'plugin' => 'Garden Shop Extras',
			),
			$settings['rule_sources']['post_types']['garden_product']
		);
		$this->assertSame( 'Garden Shop Extras', $settings['rule_sources']['taxonomies']['garden_range']['plugin'] );

		$this->data( $this->api( 'PATCH', '/settings', array(), array( 'translatable_post_types' => array( 'post', 'page' ) ) ) );
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'garden_product' ), 'The person\'s list is used as it is.' );
		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame( array(), $settings['rule_sources']['post_types'] );
		$this->assertArrayHasKey( 'garden_range', $settings['rule_sources']['taxonomies'] );

		$this->data( $this->api( 'PATCH', '/settings', array(), array( 'translatable_post_types' => null ) ) );
		$this->assertTrue( ( new TranslatableTypes() )->is_post_type( 'garden_product' ) );
	}

	public function test_get_settings_reports_rule_sources_as_documented(): void {
		$raw   = $this->api( 'GET', '/settings' );
		$empty = $this->data( $raw );
		$this->assertSame( '{"meta_keys":{},"post_types":{},"taxonomies":{},"options":{}}', (string) wp_json_encode( $raw->get_data()['rule_sources'] ), 'Empty maps stay JSON objects.' );
		$this->assertSame(
			array(
				'meta_keys'  => array(),
				'post_types' => array(),
				'taxonomies' => array(),
				'options'    => array(),
			),
			$empty['rule_sources']
		);
		$this->assertSame( array(), $empty['ignored_meta_keys'] );

		$this->store_garden_shop_rules();
		$response = $this->api( 'GET', '/settings' );

		$sources = $this->data( $response )['rule_sources'];
		$this->assertSame( array( 'garden_shop_care', 'garden_shop_price', 'garden_shop_sku', 'garden_shop_subtitle', 'garden_shop_views' ), array_keys( $sources['meta_keys'] ) );
		$this->assertSame( 'ignore', $sources['meta_keys']['garden_shop_views']['rule'] );
		$this->assertSame( 'wp-content/plugins/garden-shop-extras/wpml-config.xml', $sources['meta_keys']['garden_shop_sku']['file'] );
	}
}
