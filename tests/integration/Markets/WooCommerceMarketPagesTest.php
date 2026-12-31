<?php
/**
 * WooCommerce's products for visitors: one product, shown in every language,
 * and at its own address in a market language that shows products.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\Selection;
use SiteChorus\Jobs\SelectionResolver;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Tests\Support\MarketsTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;

/**
 * English at the root, German at /de/, German (Austria) at /at/ and
 * English (UK) at /uk/, which shows English pages as market pages.
 */
final class WooCommerceMarketPagesTest extends MarketsTestCase {

	use WooCommerceProducts;

	public function set_up(): void {
		parent::set_up();

		self::register_woocommerce_products();
		$this->add_edition(
			'en-gb',
			'English (UK)',
			true,
			array(
				'language'         => 'en-GB',
				'locale'           => 'en_GB',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'uk',
				),
				'fallback_edition' => 'en',
				'market'           => array(
					'country'  => 'GB',
					'currency' => 'GBP',
				),
				'content_policy'   => 'market_pages',
			)
		);
		$this->use_permalinks( '/%postname%/' );
		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();
		Targets::forget();
	}

	public function tear_down(): void {
		self::unregister_woocommerce_products();
		Targets::forget();

		parent::tear_down();
	}

	/**
	 * A product with a price and a stock, as WooCommerce stores them.
	 *
	 * @return int
	 */
	private function mug(): int {
		$mug = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_title'  => 'Mug',
				'post_name'   => 'mug',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $mug, '_price', '12.50' );
		update_post_meta( $mug, '_stock', '7' );

		return $mug;
	}

	/**
	 * Where the switcher of the page served leads, by language.
	 *
	 * @return array<string,array{0:string,1:?string}>
	 */
	private static function targets(): array {
		Targets::forget();
		$targets = array();

		foreach ( Targets::current( new Options() ) as $target ) {
			$targets[ $target->edition->id ] = array( $target->kind, $target->url );
		}

		return $targets;
	}

	public function test_without_a_choice_every_language_shows_the_one_product(): void {
		$mug = $this->mug();

		foreach ( array(
			'en'    => 'http://example.org/product/mug/',
			'de'    => 'http://example.org/de/product/mug/',
			'en-gb' => 'http://example.org/uk/product/mug/',
		) as $edition => $address ) {
			$this->assertNull( $this->request( $address ), $address );
			$this->assertSame( $mug, get_queried_object_id(), $address );
			$this->assertSame( $edition, CurrentRequest::edition()->id );
			$this->assertSame( $address, get_permalink( $mug ), 'Its links stay in the language of the visitor.' );
			$this->assertSame( '12.50', get_post_meta( get_queried_object_id(), '_price', true ) );
			$this->assertSame( array( $edition ), array_map( static fn ( $version ): string => $version->edition->id, Alternates::current()->versions() ), 'No version in another language, so no hreflang.' );
		}

		$this->request( 'http://example.org/de/product/mug/' );
		$this->assertSame( array( Target::EQUIVALENT, 'http://example.org/product/mug/' ), self::targets()['en'], 'The switcher stays on the product.' );
	}

	public function test_a_market_that_shows_products_shows_the_one_product_with_its_price_and_stock(): void {
		$this->choose_types( array( 'page', 'product' ) );
		$mug = $this->mug();

		$this->assertNull( $this->request( 'http://example.org/uk/product/mug/' ), 'Served, not redirected.' );
		$this->assertSame( $mug, get_queried_object_id() );
		$this->assertSame( 'en-gb', CurrentRequest::edition()->id );
		$this->assertSame( 'http://example.org/uk/product/mug/', get_permalink( $mug ) );
		$this->assertSame( '12.50', get_post_meta( get_queried_object_id(), '_price', true ) );
		$this->assertSame( '7', get_post_meta( get_queried_object_id(), '_stock', true ) );

		$targets = self::targets();
		$this->assertSame( array( Target::CURRENT, 'http://example.org/uk/product/mug/' ), $targets['en-gb'] );
		$this->assertSame( array( Target::VERSION, 'http://example.org/product/mug/' ), $targets['en'] );
		$this->assertSame( Target::HOME, $targets['de'][0] );

		$key      = ObjectRef::post( $mug )->key();
		$versions = ( new Alternates() )->for_objects( array( ObjectRef::post( $mug ) ) )[ $key ] ?? array();
		$this->assertSame( array( 'en', 'en-gb' ), array_map( static fn ( $version ): string => $version->edition->id, $versions ), 'Search engines learn both addresses.' );

		$this->visit( 'http://example.org/uk/wp-sitemap-posts-product-1.xml' );
		$this->assertSame(
			array( 'http://example.org/uk/product/mug/' ),
			array_column( wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'product' ), 'loc' )
		);

		// German (Austria) shows pages of German only, and no run makes a German product.
		$this->assertSame( 'http://example.org/product/mug/', $this->request( 'http://example.org/at/product/mug/' )['location'] ?? null );

		$pairs = ( new SelectionResolver() )->resolve( Actor::system(), Selection::parse( array( 'all' => true ), array( 'de' ) )['selection'], array( 'de' ) )['pairs'];
		$this->assertNotContains( $mug, array_column( $pairs, 'id' ), 'Not among everything missing.' );
	}
}
