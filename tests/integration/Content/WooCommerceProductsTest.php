<?php
/**
 * WooCommerce's products are translated only where a person chose it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Compat\WooCommerce\ProductTypes;
use SiteChorus\Compat\Wpml\ConfigReader;
use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;

final class WooCommerceProductsTest extends EditionsTestCase {

	use WooCommerceProducts;

	public function tear_down(): void {
		self::unregister_woocommerce_products();

		foreach ( array( 'season', 'product_season' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}

		delete_option( FileRules::OPTION );
		delete_option( FileRules::DEFAULTS_OPTION );
		FileRules::forget();

		parent::tear_down();
	}

	/**
	 * Register a site's own `product` type, as a theme or the lab does.
	 */
	private static function register_own_products(): void {
		register_post_type(
			'product',
			array(
				'label'  => 'Products',
				'public' => true,
			)
		);
	}

	/**
	 * Change the settings.
	 *
	 * @param array<string,mixed> $changes Changes.
	 * @param bool                $dry_run Dry run.
	 * @return array<string,mixed>
	 */
	private static function change( array $changes, bool $dry_run = false ): array {
		return ( new SettingsService() )->update( Actor::command_line(), $changes, $dry_run );
	}

	/**
	 * Two products of a site's own type, linked as translations of each
	 * other, on a site whose background assignment is done.
	 *
	 * @return array{int,int} The English and the German one.
	 */
	private function own_products_translated(): array {
		self::register_own_products();
		$this->add_edition( 'de', 'German' );
		( new Backfill() )->start_for_new_types();

		$english = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$german  = self::factory()->post->create( array( 'post_type' => 'product' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $german ), 'de' );
		( new TranslationGroups() )->link( Actor::system(), ObjectRef::POST, array( array( 'id' => $english ), array( 'id' => $german ) ) );

		return array( $english, $german );
	}

	public function test_woocommerces_products_and_their_taxonomies_are_not_translated_by_default(): void {
		$this->assertSame( array(), TranslatableTypes::product_post_types() );
		$this->assertSame(
			array(
				'post_types' => array(),
				'taxonomies' => array(),
			),
			TranslatableTypes::notes(),
			'Nothing to say without WooCommerce.'
		);

		self::register_woocommerce_products();
		$types = new TranslatableTypes();

		$this->assertFalse( $types->is_post_type( 'product' ) );
		$this->assertFalse( $types->is_post_type( 'product_variation' ) );
		$this->assertTrue( $types->is_post_type( 'page' ) );
		$this->assertSame( array( 'category', 'post_tag' ), array_values( array_intersect( $types->taxonomies(), array( 'category', 'post_tag', ...self::PRODUCT_TAXONOMIES ) ) ) );
		$this->assertSame( array( 'product' ), TranslatableTypes::product_post_types() );
		$this->assertSame( self::PRODUCT_TAXONOMIES, TranslatableTypes::product_taxonomies() );
		$this->assertSame(
			array(
				'post_types' => array( 'product' => self::PRODUCT_NOTE ),
				'taxonomies' => array_fill_keys( self::PRODUCT_TAXONOMIES, self::PRODUCT_TERM_NOTE ),
			),
			TranslatableTypes::notes()
		);

		$product = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$range   = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$this->assertNull( $this->stored_edition( ObjectRef::post( $product ) ), 'A product has no language.' );
		$this->assertNull( $this->stored_edition( ObjectRef::term( $range ) ) );
		$this->assertNull( $this->index_row( ObjectRef::post( $product ) ) );
		$this->assertNotContains( 'post:product', ( new Backfill() )->start_for_new_types() );
	}

	public function test_a_sites_own_product_type_is_translated_as_before(): void {
		self::register_own_products();
		// WooCommerce leaves a type alone that is there already.
		self::register_woocommerce_products();

		$types = new TranslatableTypes();
		$this->assertFalse( ProductTypes::registered() );
		$this->assertTrue( $types->is_post_type( 'product' ) );
		$this->assertTrue( $types->is_taxonomy( 'product_cat' ) );
		$this->assertSame( array(), TranslatableTypes::product_post_types() );
	}

	public function test_the_default_lists_follow_woocommerce_being_switched_on_and_off(): void {
		$types = new TranslatableTypes();

		self::register_woocommerce_products();
		$this->assertFalse( $types->is_post_type( 'product' ) );
		$this->assertFalse( $types->is_taxonomy( 'product_cat' ) );

		self::next_request_without_woocommerce();
		self::register_own_products();
		register_taxonomy( 'product_cat', array( 'product' ), array( 'public' => true ) );
		$this->assertTrue( $types->is_post_type( 'product' ), 'The same name, but no longer WooCommerce\'s.' );
		$this->assertTrue( $types->is_taxonomy( 'product_cat' ) );

		self::next_request_without_woocommerce();
		self::register_woocommerce_products();
		$this->assertFalse( $types->is_post_type( 'product' ) );
		$this->assertFalse( $types->is_taxonomy( 'product_cat' ) );
	}

	public function test_a_taxonomy_that_posts_use_too_stays_translated(): void {
		self::register_woocommerce_products();
		register_taxonomy( 'season', array( 'product', 'post' ), array( 'public' => true ) );
		register_taxonomy( 'product_season', array( 'product' ), array( 'public' => true ) );

		$types = new TranslatableTypes();
		$this->assertTrue( $types->is_taxonomy( 'season' ) );
		$this->assertFalse( $types->is_taxonomy( 'product_season' ), 'Another plugin\'s taxonomy for products only.' );

		register_taxonomy_for_object_type( 'product_season', 'page' );
		$this->assertTrue( $types->is_taxonomy( 'product_season' ), 'Pages use it now.' );
	}

	public function test_a_file_that_declares_products_does_not_turn_them_on(): void {
		self::register_woocommerce_products();
		FileRules::save(
			ConfigReader::merge(
				array(
					array(
						'file'   => 'wp-content/plugins/garden-shop-extras/wpml-config.xml',
						'plugin' => 'Garden Shop Extras',
					) + ConfigReader::parse( '<wpml-config><custom-types><custom-type translate="1">product</custom-type><custom-type translate="1">product_variation</custom-type></custom-types><taxonomies><taxonomy translate="1">product_cat</taxonomy></taxonomies></wpml-config>' ),
				),
				static fn (): ?string => null
			)
		);

		$types = new TranslatableTypes();
		$this->assertArrayHasKey( 'product', FileRules::post_types(), 'The file declares it.' );
		$this->assertFalse( $types->is_post_type( 'product' ) );
		$this->assertFalse( $types->is_post_type( 'product_variation' ) );
		$this->assertFalse( $types->is_taxonomy( 'product_cat' ) );

		$sources = ( new SettingsService() )->get( Actor::command_line() )['rule_sources'];
		$this->assertArrayNotHasKey( 'product', (array) ( (array) $sources )['post_types'], 'A rule without effect is not listed.' );
		$this->assertArrayNotHasKey( 'product_cat', (array) ( (array) $sources )['taxonomies'] );
	}

	public function test_a_person_turns_products_on_and_reads_once_what_a_translation_does_not_get(): void {
		self::register_woocommerce_products();
		$product = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$changes = array(
			'translatable_post_types' => array( 'post', 'page', 'product' ),
			'translatable_taxonomies' => array( 'category', 'post_tag', 'product_cat', 'product_tag' ),
		);

		$this->assertSame(
			array( 'Would change which content, categories and tags are translated.', self::PRODUCT_NOTE, self::PRODUCT_TERM_NOTE ),
			self::change( $changes, true )['summary'],
			'One sentence for products, one for all their taxonomies.'
		);
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'product' ), 'A dry run changes nothing.' );

		$answer = self::change( $changes );
		$this->assertSame( array( 'Changed which content, categories and tags are translated.', self::PRODUCT_NOTE, self::PRODUCT_TERM_NOTE ), $answer['summary'] );
		$this->assertContains( 'product', $answer['settings']['translated_now']['post_types'] );
		$this->assertTrue( ( new TranslatableTypes() )->is_taxonomy( 'product_cat' ) );
		$this->assertFalse( ( new TranslatableTypes() )->is_taxonomy( 'pa_colour' ) );

		$backfill = new Backfill();
		while ( array() !== $backfill->pending() ) {
			$backfill->run_batch();
		}
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $product ) ), 'Existing products belong to the main language.' );

		$this->assertSame( array( 'Changed which content is translated.' ), self::change( array( 'translatable_post_types' => array( 'page', 'product' ) ) )['summary'], 'Products were on already.' );
		$this->assertSame( array( 'Changed which content is translated.' ), self::change( array( 'translatable_post_types' => null ) )['summary'] );
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'product' ), 'The default list leaves them out again.' );
	}

	public function test_a_list_a_person_chose_before_woocommerce_stays(): void {
		self::change( array( 'translatable_post_types' => array( 'post', 'product' ) ) );
		self::register_woocommerce_products();

		$this->assertTrue( ( new TranslatableTypes() )->is_post_type( 'product' ) );
	}

	public function test_products_that_have_translations_stay_translated_when_the_default_leaves_them_out(): void {
		list( $english, $german ) = $this->own_products_translated();

		self::next_request_without_woocommerce();
		self::register_woocommerce_products();
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'product' ) );

		Backfill::check_on_admin();

		$this->assertTrue( ( new TranslatableTypes() )->is_post_type( 'product' ) );
		$this->assertFalse( ( new TranslatableTypes() )->is_taxonomy( 'product_cat' ), 'No translated product category to keep.' );
		$this->assertNull( ( new SettingsStore() )->get()->translatable_taxonomies );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $german ) ) );
		$this->assertContains( $english, array_map( 'intval', array_column( ( new ContentCatalog() )->list( Actor::system(), array( 'post_type' => 'product' ), 10 )['items'], 'id' ) ) );
		$this->assertContains( 'settings_changed', $this->activity_actions(), 'Activity says that the list changed.' );

		// A person who turns them off after that is not overruled.
		self::change( array( 'translatable_post_types' => null ) );
		Backfill::check_on_admin();
		$this->assertNull( ( new SettingsStore() )->get()->translatable_post_types );
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'product' ) );
	}

	public function test_products_without_translations_are_left_out_without_a_change_of_the_settings(): void {
		self::register_own_products();
		( new Backfill() )->start_for_new_types();
		self::factory()->post->create( array( 'post_type' => 'product' ) );

		self::next_request_without_woocommerce();
		self::register_woocommerce_products();
		Backfill::check_on_admin();

		$this->assertNull( ( new SettingsStore() )->get()->translatable_post_types );
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'product' ) );
		$this->assertNotContains( 'post:product', get_option( Backfill::STATE_OPTION )['covered'] );
	}

	public function test_the_content_list_says_that_products_are_not_translated(): void {
		self::register_woocommerce_products();
		$this->expectException( ServiceError::class );
		$this->expectExceptionMessage( 'Posts of the type "product" are not translated.' );

		( new ContentCatalog() )->list( Actor::system(), array( 'post_type' => 'product' ), 10 );
	}
}
