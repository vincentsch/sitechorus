<?php
/**
 * Which post types and taxonomies are WooCommerce's products.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\WooCommerce;

use SiteChorus\Content\ObjectRef;

/**
 * Tells WooCommerce's product type from a site's own type of the same name.
 *
 * WooCommerce runs the action `woocommerce_register_post_type` right before
 * it registers `product` and `product_variation`, and returns before it when
 * the site has a `product` type already. So the action ran exactly when the
 * type is WooCommerce's, and asking costs one array lookup and loads
 * nothing of WooCommerce. A request without WooCommerce never runs it.
 *
 * `Content\TranslatableTypes` leaves these types, and the taxonomies only
 * they use, out of what is translated by default: a translation is a new
 * post, and SiteChorus copies no price, stock, variations or gallery into it.
 */
final class ProductTypes {

	/**
	 * The post types WooCommerce registers after the action: products, and
	 * the variations of a product.
	 */
	public const POST_TYPES = array( 'product', 'product_variation' );

	/**
	 * The action WooCommerce runs right before it registers them.
	 */
	public const ACTION = 'woocommerce_register_post_type';

	/**
	 * Whether WooCommerce registered the product types in this request.
	 *
	 * @return bool
	 */
	public static function registered(): bool {
		return did_action( self::ACTION ) > 0;
	}

	/**
	 * WooCommerce's product types among some post types.
	 *
	 * @param string[] $post_types Post types.
	 * @phpstan-param list<string> $post_types
	 * @return list<string>
	 */
	public static function post_types_among( array $post_types ): array {
		return self::registered() ? array_values( array_intersect( $post_types, self::POST_TYPES ) ) : array();
	}

	/**
	 * The taxonomies among some that only WooCommerce's products use:
	 * product categories, tags, brands and attributes, and any other
	 * plugin's taxonomy for products. One that a translated kind of content
	 * uses as well, such as a category for products and posts, is not among
	 * them.
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @param string[] $translated Post types translated by default.
	 * @phpstan-param list<string> $translated
	 * @return list<string>
	 */
	public static function taxonomies_among( array $taxonomies, array $translated ): array {
		if ( ! self::registered() ) {
			return array();
		}

		$found = array();

		foreach ( $taxonomies as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			$used   = false === $object ? array() : (array) $object->object_type;

			if ( array() !== array_intersect( $used, self::POST_TYPES ) && array() === array_intersect( $used, $translated ) ) {
				$found[] = $taxonomy;
			}
		}

		return $found;
	}

	/**
	 * What a translated product, or a translated category, tag, brand or
	 * attribute of products, does not get, in one sentence.
	 *
	 * @param string $kind `post` or `term`.
	 * @return string
	 */
	public static function note( string $kind ): string {
		return ObjectRef::POST === $kind
			? __( 'WooCommerce products: a translation gets no price, stock, variations or gallery, so visitors cannot buy it.', 'sitechorus' )
			: __( 'WooCommerce product categories, tags, brands and attributes: a translation lists only translated products, which visitors cannot buy.', 'sitechorus' );
	}
}
