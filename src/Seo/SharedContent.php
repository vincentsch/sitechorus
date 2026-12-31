<?php
/**
 * Content every language shows as it is.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Compat\WooCommerce\ShopPages;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Routing\BaseLinks;
use SiteChorus\Routing\EditionUrls;

/**
 * Posts and terms of a type that is not translated have no language, so
 * every language serves the same one at an address of its own:
 * `/product/mug/` and `/de/product/mug/` are one product with one text. For
 * search engines those are copies, so its address in the main language
 * stands for all of them: the others name it as their canonical address and
 * are in no sitemap, and none of them has language links. Visitors notice
 * nothing.
 *
 * Shared are the single pages of such a post type, the archives that list
 * only such posts (WooCommerce's shop with a translated title as well,
 * `archive_page()`), and the archives of a taxonomy that is not translated
 * and that only such post types use. Not shared:
 *
 * - images and other attachments, whose title, caption and description are
 *   translated;
 * - a taxonomy a translated post type uses: its archives list each
 *   language's own posts;
 * - products shown as market pages: the type then has languages
 *   (`TranslatableTypes::only_for_markets()`), and each market address is a
 *   page of its own;
 * - pages from the site's own rewrite rules (`Routing\OwnRoutes`), whose
 *   addresses the site gives for each language.
 *
 * Answers from the settings and the registered types alone, without a
 * query (the shop page's translation aside). The language a post kept from when its type was translated does
 * not count, as everywhere else in SiteChorus.
 */
final class SharedContent {

	/**
	 * Whether every language shows the posts of a type as they are.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_post_type( string $post_type ): bool {
		return 'attachment' !== $post_type && post_type_exists( $post_type ) && ! ( new TranslatableTypes() )->is_post_type( $post_type );
	}

	/**
	 * Whether every language shows the posts of all these types as they are.
	 *
	 * @param string[] $post_types Post types.
	 * @phpstan-param list<string> $post_types
	 * @return bool
	 */
	public static function are_post_types( array $post_types ): bool {
		foreach ( $post_types as $post_type ) {
			if ( ! self::is_post_type( $post_type ) ) {
				return false;
			}
		}

		return array() !== $post_types;
	}

	/**
	 * Whether every language shows the archives of a taxonomy as they are.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function is_taxonomy( string $taxonomy ): bool {
		$registered = get_taxonomy( $taxonomy );

		return false !== $registered && ! ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) && self::are_post_types( array_values( array_map( 'strval', (array) $registered->object_type ) ) );
	}

	/**
	 * The page of a language that is no page of its own for search engines,
	 * because it only gives an archive every language shares its title and
	 * introduction: WooCommerce's shop page, while products are not
	 * translated. 0 for none.
	 *
	 * @param string $edition Language ID.
	 * @return int
	 */
	public static function archive_page( string $edition ): int {
		$page = ShopPages::shop_page_in( $edition );

		return $page > 0 && self::is_post_type( 'product' ) ? $page : 0;
	}

	/**
	 * Whether search engines list the content every language shares at
	 * another address than this language's.
	 *
	 * @param Edition $edition The language that shows it.
	 * @return bool
	 */
	public static function is_listed_elsewhere( Edition $edition ): bool {
		return ! EditionUrls::current()->document()->is_main( $edition->id );
	}

	/**
	 * Where search engines list it: the same address in the main language.
	 *
	 * @param string $url Its address in any language, with its page number.
	 * @return string
	 */
	public static function address( string $url ): string {
		return BaseLinks::same_address_in( $url, EditionUrls::current()->document()->main() );
	}
}
