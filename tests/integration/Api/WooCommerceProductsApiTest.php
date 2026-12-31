<?php
/**
 * WooCommerce's products in the settings, the content list and coverage of
 * the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\TranslationState;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Tests\Support\MarketsApiTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;

final class WooCommerceProductsApiTest extends MarketsApiTestCase {

	use WooCommerceProducts;

	public function tear_down(): void {
		self::unregister_woocommerce_products();

		parent::tear_down();
	}

	/**
	 * The coverage row of posts of a type in a language, or null.
	 *
	 * @param string $edition Language.
	 * @param string $type    Post type.
	 * @return array<string,mixed>|null
	 */
	private function coverage( string $edition, string $type ): ?array {
		foreach ( $this->data( $this->api( 'GET', '/coverage', array( 'by' => 'type' ) ) )['items'] as $row ) {
			if ( $edition === $row['edition'] && 'post' === $row['kind'] && $type === $row['type'] ) {
				return $row;
			}
		}

		return null;
	}

	public function test_the_settings_say_what_a_translated_product_does_not_get(): void {
		$this->assertSame(
			array(
				'post_types' => array(),
				'taxonomies' => array(),
			),
			$this->data( $this->api( 'GET', '/settings' ) )['type_notes'],
			'Nothing without WooCommerce.'
		);

		self::register_woocommerce_products();
		$settings = $this->data( $this->api( 'GET', '/settings' ) );

		$this->assertSame( array( 'product' => self::PRODUCT_NOTE ), $settings['type_notes']['post_types'] );
		$this->assertSame( array_fill_keys( self::PRODUCT_TAXONOMIES, self::PRODUCT_TERM_NOTE ), $settings['type_notes']['taxonomies'] );
		$this->assertNotContains( 'product', $settings['translated_now']['post_types'] );
		$this->assertNotContains( 'product_cat', $settings['translated_now']['taxonomies'] );

		$this->assert_error( $this->api( 'GET', '/content', array( 'post_type' => 'product' ) ), 400, 'sitechorus_invalid_filter' );
		$this->assertNull( $this->coverage( 'de', 'product' ), 'Not counted.' );

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'translatable_post_types' => array( 'post', 'page', 'product' ) ) ) );
		$this->assertSame( array( 'Would change which content is translated.', self::PRODUCT_NOTE ), $preview['summary'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'translatable_post_types' => array( 'post', 'page', 'product' ) ) ) );
		$this->assertSame( array( 'Changed which content is translated.', self::PRODUCT_NOTE ), $changed['summary'] );
		$this->assertSame( array( 'product' => self::PRODUCT_NOTE ), $changed['settings']['type_notes']['post_types'], 'The sentence stays while they are translated.' );

		self::factory()->post->create( array( 'post_type' => 'product' ) );
		$this->assertCount( 1, $this->data( $this->api( 'GET', '/content', array( 'post_type' => 'product' ) ) )['items'] );
		$this->assertSame( 1, $this->coverage( 'de', 'product' )['missing'] ?? null );
	}

	public function test_products_chosen_for_market_pages_are_missing_in_no_language(): void {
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

		$changed = $this->data(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'market_page_post_types' => array( 'page', 'product' ),
					'market_page_taxonomies' => array( 'product_cat' ),
				)
			)
		);
		MarketPages::forget();
		$this->assertSame( array( 'page', 'product' ), $changed['settings']['market_page_post_types'] );
		$this->assertSame( array( 'product_cat' ), $changed['settings']['market_page_taxonomies'] );
		$this->assertNotContains( 'product', $changed['settings']['translated_now']['post_types'], 'Shown in markets, not translated.' );
		$this->assertNotContains( self::PRODUCT_NOTE, $changed['summary'], 'Nothing is translated, so there is nothing to miss.' );

		$mug = self::factory()->post->create(
			array(
				'post_type'  => 'product',
				'post_title' => 'Mug',
				'post_name'  => 'mug',
			)
		);
		MarketPages::forget();

		$items = $this->data( $this->api( 'GET', '/content', array( 'post_type' => 'product' ) ) )['items'];
		$this->assertSame( array( $mug ), array_column( $items, 'id' ) );
		$this->assertSame( TranslationState::STATUS_MARKET_PAGE, $items[0]['translations']['en-gb']['status'] );
		$this->assertSame( 'http://example.org/uk/product/mug/', $items[0]['translations']['en-gb']['url'] );
		$this->assertSame( TranslationState::STATUS_LEFT_UNTRANSLATED, $items[0]['translations']['de']['status'] );
		$this->assertSame( LeftUntranslated::BY_TYPE, $items[0]['translations']['de']['left_untranslated_by'] );

		$german = $this->coverage( 'de', 'product' );
		$this->assertSame( 0, $german['missing'] ?? null, 'No run over everything missing makes a product page nobody can buy from.' );
		$this->assertSame( 1, $german['left_untranslated'] ?? null );
	}
}
