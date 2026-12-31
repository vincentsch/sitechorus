<?php
/**
 * WooCommerce's products, without WooCommerce.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Content\EditionTerms;

/**
 * Registers products, variations and their taxonomies in the order and with
 * the actions of WooCommerce's `WC_Post_Types`: the taxonomies first, then,
 * only where the site has no `product` type yet, the action
 * `woocommerce_register_post_type` and the types. `product_brand` and the
 * attribute `pa_colour` stand for brands and attributes. The types use the
 * capabilities of posts: WooCommerce gives roles its own when it is
 * installed.
 *
 * The WordPress test suite counts actions per test, so the next test starts
 * as a request without WooCommerce. Tests call
 * `unregister_woocommerce_products()` in `tear_down()`.
 */
trait WooCommerceProducts {

	/**
	 * What a translated product does not get.
	 */
	protected const PRODUCT_NOTE = 'WooCommerce products: a translation gets no price, stock, variations or gallery, so visitors cannot buy it.';

	/**
	 * What a translated product category, tag, brand or attribute does not get.
	 */
	protected const PRODUCT_TERM_NOTE = 'WooCommerce product categories, tags, brands and attributes: a translation lists only translated products, which visitors cannot buy.';

	/**
	 * The public taxonomies of the stand-in, in the order it registers them.
	 */
	protected const PRODUCT_TAXONOMIES = array( 'product_cat', 'product_tag', 'product_brand', 'pa_colour' );

	/**
	 * Register what WooCommerce registers on `init`.
	 */
	protected static function register_woocommerce_products(): void {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own actions.
		do_action( 'woocommerce_register_taxonomy' );
		register_taxonomy( 'product_type', array( 'product' ), array( 'public' => false ) );

		foreach ( array(
			'product_cat'   => 'Product categories',
			'product_tag'   => 'Product tags',
			'product_brand' => 'Brands',
			'pa_colour'     => 'Product Colour',
		) as $taxonomy => $label ) {
			register_taxonomy(
				$taxonomy,
				array( 'product' ),
				array(
					'label'        => $label,
					'public'       => true,
					'hierarchical' => 'product_cat' === $taxonomy,
					'show_in_rest' => true,
					'rewrite'      => array( 'slug' => str_replace( '_', '-', $taxonomy ) ),
				)
			);
		}

		do_action( 'woocommerce_after_register_taxonomy' );

		if ( ! post_type_exists( 'product' ) ) {
			do_action( 'woocommerce_register_post_type' );
			register_post_type(
				'product',
				array(
					'label'        => 'Products',
					'public'       => true,
					'has_archive'  => 'shop',
					'show_in_rest' => true,
					'rewrite'      => array(
						'slug'       => 'product',
						'with_front' => false,
					),
					'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields' ),
				)
			);
			register_post_type( 'product_variation', array( 'public' => false ) );
			do_action( 'woocommerce_after_register_post_type' );
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		// As on `init`, after every plugin registered its types.
		EditionTerms::attach_post_types();
	}

	/**
	 * Unregister products and their taxonomies.
	 */
	protected static function unregister_woocommerce_products(): void {
		foreach ( array( 'product_type', ...self::PRODUCT_TAXONOMIES ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}

		foreach ( array( 'product', 'product_variation' ) as $post_type ) {
			if ( post_type_exists( $post_type ) ) {
				unregister_post_type( $post_type );
			}
		}
	}

	/**
	 * End the request in which WooCommerce ran: the next one starts without
	 * its types and without having run its action.
	 */
	protected static function next_request_without_woocommerce(): void {
		self::unregister_woocommerce_products();
		unset( $GLOBALS['wp_actions']['woocommerce_register_post_type'] );
	}
}
