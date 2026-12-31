<?php
/**
 * WooCommerce's cart, checkout, account and shop pages in other languages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\Indexability;
use SiteChorus\Seo\IndexabilityVerdict;
use SiteChorus\Seo\Integrations\PluginOutput;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\MarketsTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;
use WP_Sitemaps_Posts;

/**
 * English at the root, German at /de/, German (Austria) at /at/ with market
 * pages, and French at /fr/ without translations. The cart, checkout,
 * account, terms and shop pages have German versions. `page_id()` and
 * `shop_link()` ask as WooCommerce's `wc_get_page_id()` and
 * `wc_get_page_permalink()` do.
 */
final class WooCommerceShopPagesTest extends MarketsTestCase {

	use WooCommerceProducts;

	/**
	 * The English and the German page by WooCommerce's name for it.
	 *
	 * @var array<string,array{int,int}>
	 */
	private array $pages = array();

	public function set_up(): void {
		parent::set_up();

		self::register_woocommerce_products();
		$this->use_permalinks( '/%postname%/' );
		$this->add_edition( 'fr', 'French' );

		foreach ( array(
			'cart'      => array( 'Cart', 'Warenkorb' ),
			'checkout'  => array( 'Checkout', 'Kasse' ),
			'myaccount' => array( 'My account', 'Mein Konto' ),
			'terms'     => array( 'Terms', 'AGB' ),
			'shop'      => array( 'Shop', 'Laden' ),
		) as $page => $titles ) {
			$ids = array();

			foreach ( array( 'en', 'de' ) as $i => $edition ) {
				$ids[] = $this->post_in(
					$edition,
					array(
						'post_type'  => 'page',
						'post_title' => $titles[ $i ],
						'post_name'  => sanitize_title( $titles[ $i ] ),
					)
				);
			}

			$this->link( 'post', ...$ids );
			$this->pages[ $page ] = $ids;
			update_option( 'woocommerce_' . $page . '_page_id', $ids[0] );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own action.
		do_action( 'woocommerce_init' );
	}

	public function tear_down(): void {
		self::unregister_woocommerce_products();

		parent::tear_down();
	}

	/**
	 * The page WooCommerce gets for one of its pages.
	 *
	 * @param string $page WooCommerce's name for it.
	 * @return int
	 */
	private static function page_id( string $page ): int {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WooCommerce's own filter.
		return (int) apply_filters( 'woocommerce_get_' . $page . '_page_id', get_option( 'woocommerce_' . $page . '_page_id' ) );
	}

	/**
	 * The link WooCommerce makes to the shop.
	 *
	 * @return string
	 */
	private static function shop_link(): string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		return (string) apply_filters( 'woocommerce_get_shop_page_permalink', get_permalink( self::page_id( 'shop' ) ) );
	}

	public function test_woocommerce_gets_its_pages_in_the_visitors_language(): void {
		$this->visit( 'http://example.org/de/kasse/' );

		foreach ( $this->pages as $page => $ids ) {
			$this->assertSame( $ids[1], self::page_id( $page ), $page );
		}

		$this->assertTrue( is_page( self::page_id( 'checkout' ) ), 'WooCommerce knows that it serves the checkout.' );
		$this->assertSame( 'http://example.org/de/warenkorb/', get_permalink( self::page_id( 'cart' ) ) );

		$this->visit( 'http://example.org/checkout/' );

		foreach ( $this->pages as $page => $ids ) {
			$this->assertSame( $ids[0], self::page_id( $page ), $page );
		}
	}

	public function test_the_privacy_page_follows_as_well(): void {
		$german = $this->post_in( 'de', array( 'post_type' => 'page' ) );
		$ours   = $this->post_in( 'en', array( 'post_type' => 'page' ) );
		$this->link( 'post', $ours, $german );
		update_option( 'wp_page_for_privacy_policy', $ours );
		$this->visit( 'http://example.org/de/kasse/' );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		$this->assertSame( $german, apply_filters( 'woocommerce_privacy_policy_page_id', $ours ) );
	}

	public function test_the_stores_rest_requests_under_a_prefix_get_the_language_too(): void {
		$this->visit( 'http://example.org/de/wp-json/wc/store/v1/checkout' );
		add_filter( 'wp_is_serving_rest_request', '__return_true' );

		$this->assertSame( $this->pages['checkout'][1], self::page_id( 'checkout' ) );
	}

	public function test_products_in_the_cart_link_to_the_visitors_language(): void {
		$mug   = self::factory()->post->create(
			array(
				'post_type' => 'product',
				'post_name' => 'mug',
			)
		);
		$links = function ( string $address ) use ( $mug ): string {
			$this->visit( 'http://example.org/' . $address );
			add_filter( 'wp_is_serving_rest_request', '__return_true' );
			$link = (string) get_permalink( $mug );
			remove_filter( 'wp_is_serving_rest_request', '__return_true' );

			return $link;
		};

		$this->assertSame( 'http://example.org/de/product/mug/', $links( 'de/wp-json/wc/store/v1/cart' ) );
		$this->assertSame( 'http://example.org/product/mug/', $links( 'wp-json/wc/store/v1/cart' ) );
	}

	public function test_a_language_without_the_page_keeps_the_main_languages(): void {
		wp_update_post(
			array(
				'ID'          => $this->pages['cart'][1],
				'post_status' => 'draft',
			)
		);
		$this->visit( 'http://example.org/de/kasse/' );
		$this->assertSame( $this->pages['cart'][0], self::page_id( 'cart' ), 'A draft is no page for visitors.' );

		$this->visit( 'http://example.org/fr/' );
		$this->assertSame( $this->pages['checkout'][0], self::page_id( 'checkout' ) );
	}

	public function test_a_market_language_gets_the_page_it_shows(): void {
		$this->visit( 'http://example.org/at/kasse/' );

		$this->assertSame( $this->pages['cart'][1], self::page_id( 'cart' ) );
		$this->assertSame( 'http://example.org/at/warenkorb/', get_permalink( self::page_id( 'cart' ) ) );
	}

	public function test_a_page_or_shop_that_woocommerce_does_not_have_stays_missing(): void {
		update_option( 'woocommerce_cart_page_id', '' );
		update_option( 'woocommerce_shop_page_id', '' );
		$this->visit( 'http://example.org/de/kasse/' );

		$this->assertSame( 0, self::page_id( 'cart' ) );
		$this->assertSame( 0, self::page_id( 'shop' ) );
		$this->assertNull( $this->request( 'http://example.org/de/laden/' ) );
	}

	public function test_the_shops_address_word_is_the_same_in_every_request(): void {
		// WooCommerce asks on `init`, before WordPress reads the address.
		unset( $GLOBALS['wp_actions']['parse_request'] );
		CurrentRequest::detect( 'example.org', '/de/shop/' );

		$this->assertSame( $this->pages['shop'][0], self::page_id( 'shop' ) );
	}

	public function test_links_to_the_shop_go_to_the_products_in_the_visitors_language(): void {
		foreach ( array(
			'checkout/'    => 'shop/',
			'de/kasse/'    => 'de/shop/',
			'at/kasse/'    => 'at/shop/',
			'fr/product/x' => 'fr/shop/',
		) as $path => $shop ) {
			$this->visit( 'http://example.org/' . $path );
			$this->assertSame( 'http://example.org/' . $shop, self::shop_link(), $path );
		}
	}

	public function test_the_shop_page_links_to_the_products_in_its_language(): void {
		list( $ours, $german ) = $this->pages['shop'];

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'http://example.org/shop/', get_permalink( $ours ) );
		$this->assertSame( 'http://example.org/de/shop/', get_permalink( $german ), 'As in the language switcher of the English shop.' );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'http://example.org/de/shop/', get_permalink( $german ) );

		$this->visit( 'http://example.org/at/' );
		$this->assertSame( 'http://example.org/at/shop/', get_permalink( $german ) );
	}

	public function test_search_engines_find_the_shop_once_while_products_are_not_translated(): void {
		// An empty shop is in no language's search results (`no_own_content`).
		self::factory()->post->create( array( 'post_type' => 'product' ) );
		$german   = get_post( $this->pages['shop'][1] );
		$pages_of = function ( string $home ): array {
			$this->visit( $home );

			return array_column( ( new WP_Sitemaps_Posts() )->get_url_list( 1, 'page' ), 'loc' );
		};
		$reason   = static fn (): ?string => ( new Indexability() )->of_post( $german, EditionUrls::current()->edition( 'de' ) )->reason;

		$this->assertContains( 'http://example.org/shop/', $pages_of( 'http://example.org/' ) );
		$this->assertNotContains( 'http://example.org/de/shop/', $pages_of( 'http://example.org/de/' ) );
		$this->assertContains( 'http://example.org/de/kasse/', $pages_of( 'http://example.org/de/' ) );
		$this->assertNotContains( 'http://example.org/at/shop/', $pages_of( 'http://example.org/at/' ) );
		$this->assertStringContainsString( '.ID <> ' . $german->ID, PluginOutput::posts_where( 'page' ), 'The same for the SEO plugins that write their own SQL.' );
		$this->assertSame( IndexabilityVerdict::SHARED_CONTENT, $reason() );

		foreach ( array( 'de/shop/', 'de/laden/' ) as $path ) {
			$this->visit( 'http://example.org/' . $path );
			$this->assertSame( IndexabilityVerdict::SHARED_CONTENT, Alternates::current()->verdict->reason, $path );
			$this->assertSame( 'http://example.org/shop/', Alternates::current()->canonical(), $path );
		}

		( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'post', 'page', 'product' ) ) );

		$this->assertContains( 'http://example.org/de/shop/', $pages_of( 'http://example.org/de/' ), 'A shop with German products is a German page.' );
		$this->assertNull( $reason() );
	}

	public function test_the_shop_pages_own_address_leads_to_the_products(): void {
		$this->assertSame(
			array(
				'location' => 'http://example.org/de/shop/?utm_source=a',
				'status'   => 302,
			),
			$this->request( 'http://example.org/de/laden/?utm_source=a' )
		);
		$this->assertSame( 'http://example.org/at/shop/', $this->request( 'http://example.org/at/laden/' )['location'] ?? '' );

		$this->assertNull( $this->request( 'http://example.org/de/shop/' ) );
		$this->assertTrue( is_post_type_archive( 'product' ) );
		$this->assertNull( $this->request( 'http://example.org/de/warenkorb/' ) );
	}

	public function test_a_shop_page_at_the_products_translated_address_is_not_sent_around(): void {
		( new SettingsService() )->update(
			Actor::system(),
			array(
				'translatable_post_types' => array( 'post', 'page', 'product' ),
				'bases'                   => array( 'de' => array( 'post_types' => array( 'product' => 'laden' ) ) ),
			)
		);
		$this->use_permalinks( '/%postname%/' );

		$this->assertNull( $this->request( 'http://example.org/de/laden/' ) );
		$this->assertTrue( is_post_type_archive( 'product' ) );
		$this->assertSame( 'http://example.org/de/laden/', self::shop_link() );
	}

	public function test_a_shop_on_the_front_page_stays_there(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->pages['shop'][0] );

		$this->assertNull( $this->request( 'http://example.org/de/' ) );
		$this->assertSame( $this->pages['shop'][1], self::page_id( 'shop' ) );
		$this->assertSame( (int) get_option( 'page_on_front' ), self::page_id( 'shop' ), 'WooCommerce recognises its shop by this.' );
		$this->assertSame( 'http://example.org/de/', self::shop_link() );
	}

	public function test_one_query_loads_all_the_pages(): void {
		$asks = function ( string $url ): int {
			global $wpdb;

			$this->visit( $url );
			array_map( static fn ( string $page ): mixed => get_option( 'woocommerce_' . $page . '_page_id' ), array_keys( $this->pages ) );
			array_map( static fn ( string $page ): mixed => get_option( $page ), array( 'wp_page_for_privacy_policy', 'woocommerce_refund_returns_page_id' ) );
			$before = $wpdb->num_queries;
			array_map( self::page_id( ... ), array_keys( $this->pages ) );
			array_map( self::page_id( ... ), array_keys( $this->pages ) );

			return $wpdb->num_queries - $before;
		};

		$this->assertSame( 0, $asks( 'http://example.org/product/mug/' ) );
		$this->assertSame( 1, $asks( 'http://example.org/de/product/mug/' ) );

		$link = function ( string $page ): int {
			global $wpdb;

			$this->visit( 'http://example.org/product/mug/' );
			$before = $wpdb->num_queries;
			get_permalink( $this->pages[ $page ][0] );

			return $wpdb->num_queries - $before;
		};

		$this->assertSame( $link( 'terms' ), $link( 'shop' ), 'In the main language the shop page is a page like any other.' );
	}
}
