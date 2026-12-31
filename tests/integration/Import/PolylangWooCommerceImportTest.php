<?php
/**
 * Importing a Polylang site whose translated products are WooCommerce's.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Import;

use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Strings\Compiler;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\PolylangSite;
use SiteChorus\Tests\Support\WooCommerceProducts;

/**
 * The fixture site's products, `seeds_en` and `seeds_de`, are linked in
 * Polylang.
 *
 * @group polylang
 */
final class PolylangWooCommerceImportTest extends EditionsTestCase {

	use WooCommerceProducts;

	/**
	 * The fixture site's manifest.
	 *
	 * @var array<string,mixed>
	 */
	private array $site = array();

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		// Registered first, so the fixture uses WooCommerce's type instead of the
		// lab's, which stays registered after the other tests of this group.
		self::unregister_woocommerce_products();
		self::register_woocommerce_products();
		$this->site = PolylangSite::build();
	}

	public function tear_down(): void {
		PolylangDetector::stop_waiting();
		Compiler::remove_all();
		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );
		self::unregister_woocommerce_products();

		parent::tear_down();
	}

	public function test_products_polylang_translated_are_imported_and_stay_translated(): void {
		$this->assertFalse( ( new TranslatableTypes() )->is_post_type( 'product' ), 'Not translated by default.' );

		$service = new ImportService();
		$report  = $service->preview( Actor::system() )['report'];
		$types   = array_column( array_filter( $report['content']['types'], static fn ( array $type ): bool => 'post' === $type['kind'] ), null, 'type' );
		$this->assertSame( 1, $types['product']['groups'] ?? null );
		$this->assertContains( 'SiteChorus translates Products from now on, as Polylang did.', $report['changes'] );

		$import = $service->start( Actor::system(), false );
		$import = $service->run_here( Actor::system(), (string) $import['id'] );
		$this->assertSame( ImportRecords::STATUS_DONE, $import['status'], (string) wp_json_encode( array( $import['verification'], $import['error'] ) ) );
		$this->assertTrue( $import['verification']['passed'] );

		$stored = ( new SettingsStore() )->get();
		$this->assertContains( 'product', (array) $stored->translatable_post_types, 'The import names products in the settings.' );
		$this->assertContains( 'page', (array) $stored->translatable_post_types, 'Next to everything that is translated by default.' );
		$this->assertNull( $stored->translatable_taxonomies, 'Polylang translated no product category.' );

		$english = ObjectRef::post( (int) $this->site['posts']['seeds_en'] );
		$german  = ObjectRef::post( (int) $this->site['posts']['seeds_de'] );
		$this->assertSame( 'en', $this->edition_of( $english ) );
		$this->assertSame( 'de', $this->edition_of( $german ) );

		$members = new Members();
		$group   = $members->group_of( $members->of( $members->objects()->get( $english ) ) );
		$this->assertContains( $german->id, array_map( static fn ( $member ): int => $member->ref->id, $group ), 'Still linked as translations.' );
	}
}
