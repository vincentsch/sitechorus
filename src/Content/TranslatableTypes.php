<?php
/**
 * Which post types and taxonomies are split per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Compat\WooCommerce\ProductTypes;
use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;

/**
 * Reads the translatable post types and taxonomies from the settings. The
 * default is every public post type and taxonomy, plus the site-building
 * post types (templates, template parts, synced patterns and navigation
 * menus), which are not public, plus the types and taxonomies a theme's or
 * plugin's `wpml-config.xml` declares translatable (`Compat\Wpml\FileRules`).
 * A list the person chose is used as it is. Attachments are never split
 * per edition.
 *
 * WooCommerce's products and the taxonomies only they use are left out of
 * the default, also when a file declares them (`Compat\WooCommerce\ProductTypes`):
 * a translated product has no price and cannot be bought. A list that names
 * them translates them. Named for market pages only, they have an edition,
 * which market pages need, and stay in their own language everywhere else
 * (`only_for_markets()`): a market page shows the one product, with its
 * price and stock.
 */
final class TranslatableTypes {

	/**
	 * Post types that can never be translatable.
	 */
	public const EXCLUDED_POST_TYPES = array( 'attachment', 'revision', 'nav_menu_item' );

	/**
	 * Post types a block theme builds the site from. Translatable by default
	 * although they are not public.
	 */
	public const SITE_BUILDING_POST_TYPES = array( 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation' );

	/**
	 * Post types WordPress finds by theme and slug: their slug is an
	 * identifier, never translated.
	 */
	public const TEMPLATE_POST_TYPES = array( 'wp_template', 'wp_template_part' );

	/**
	 * Taxonomies that can never be translatable: SiteChorus's own, post
	 * formats, which are a fixed list rather than content, and the theme and
	 * area of templates, which are identifiers.
	 */
	public const EXCLUDED_TAXONOMIES = array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY, 'post_format', 'nav_menu', 'link_category', 'wp_theme', 'wp_template_part_area' );

	/**
	 * The default lists as last worked out (`post_types`, `taxonomies`),
	 * each with what it was worked out from: every registered post type or
	 * taxonomy with whether it is public, the ones the files declare, and
	 * whether WooCommerce registered its products (for taxonomies then also
	 * which post types use each). Registering or removing a type, or making
	 * it public or not, changes that, so the default list is worked out
	 * again then. Links ask for it once per post or term they make.
	 * `products` holds what WooCommerce's products keep out of the list.
	 *
	 * @var array<string,array{from:array<mixed>,types:list<string>,products:list<string>}>
	 */
	private static array $defaults = array();

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $store;

	/**
	 * Settings to use instead of the stored ones.
	 *
	 * @var Settings|null
	 */
	private ?Settings $settings;

	/**
	 * Create the reader.
	 *
	 * @param SettingsStore|null $store    Settings storage.
	 * @param Settings|null      $settings Settings to use instead of the stored ones.
	 */
	public function __construct( ?SettingsStore $store = null, ?Settings $settings = null ) {
		$this->store    = $store ?? new SettingsStore();
		$this->settings = $settings;
	}

	/**
	 * The settings this reader uses.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings ?? $this->store->get();
	}

	/**
	 * Translatable post types: those of the setting, and WooCommerce's
	 * products while only market pages show them.
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		return array_merge( $this->listed_post_types(), $this->only_for_markets( ObjectRef::POST ) );
	}

	/**
	 * The post types of the setting: the person's list, or the default one.
	 *
	 * @return list<string>
	 */
	public function listed_post_types(): array {
		return array_values( array_diff( $this->settings()->translatable_post_types ?? self::default_post_types(), self::EXCLUDED_POST_TYPES ) );
	}

	/**
	 * WooCommerce's product types, or the taxonomies of its products, that
	 * the settings name for market pages but not as translated. They have an
	 * edition, as market pages need one, and are kept in it: no other
	 * language misses them (`LeftUntranslated::kept_types()`), so no run
	 * translates them.
	 *
	 * @param string $kind `post` or `term`.
	 * @return list<string>
	 */
	public function only_for_markets( string $kind ): array {
		if ( ! ProductTypes::registered() ) {
			return array();
		}

		$settings = $this->settings();
		$post     = ObjectRef::POST === $kind;
		$shown    = $post ? $settings->market_page_post_types : $settings->market_page_taxonomies;

		if ( array() === $shown ) {
			return array();
		}

		$products = $post ? self::product_post_types() : self::product_taxonomies();
		$listed   = $post ? $settings->translatable_post_types : $settings->translatable_taxonomies;

		return array_values( array_diff( array_intersect( $shown, $products ), $listed ?? array() ) );
	}

	/**
	 * The default translatable post types: every public post type, the
	 * registered site-building post types and the registered types the
	 * themes' and plugins' files declare translatable, without WooCommerce's
	 * products.
	 *
	 * @return list<string>
	 */
	public static function default_post_types(): array {
		return self::post_type_defaults()['types'];
	}

	/**
	 * WooCommerce's product types: translatable, but not by default.
	 *
	 * @return list<string>
	 */
	public static function product_post_types(): array {
		return self::post_type_defaults()['products'];
	}

	/**
	 * The default post types and WooCommerce's, worked out together.
	 *
	 * @return array{from:array<mixed>,types:list<string>,products:list<string>}
	 */
	private static function post_type_defaults(): array {
		global $wp_post_types;

		$declared = FileRules::post_types();
		$from     = array( is_array( $wp_post_types ) ? array_column( $wp_post_types, 'public', 'name' ) : array(), $declared, ProductTypes::registered() );

		if ( isset( self::$defaults['post_types'] ) && self::$defaults['post_types']['from'] === $from ) {
			return self::$defaults['post_types'];
		}

		$types = array_values( get_post_types( array( 'public' => true ) ) );

		foreach ( array_merge( self::SITE_BUILDING_POST_TYPES, array_map( 'strval', array_keys( $declared ) ) ) as $type ) {
			if ( post_type_exists( $type ) && ! in_array( $type, $types, true ) && ! in_array( $type, self::EXCLUDED_POST_TYPES, true ) ) {
				$types[] = $type;
			}
		}

		$products = ProductTypes::post_types_among( $types );

		self::$defaults['post_types'] = array(
			'from'     => $from,
			'types'    => array_values( array_diff( $types, $products ) ),
			'products' => $products,
		);

		return self::$defaults['post_types'];
	}

	/**
	 * The default translatable taxonomies: every public taxonomy and the
	 * registered taxonomies the themes' and plugins' files declare
	 * translatable, without those only WooCommerce's products use.
	 *
	 * @return list<string>
	 */
	public static function default_taxonomies(): array {
		return self::taxonomy_defaults()['types'];
	}

	/**
	 * The taxonomies only WooCommerce's products use, such as product
	 * categories, tags, brands and attributes: translatable, but not by
	 * default.
	 *
	 * @return list<string>
	 */
	public static function product_taxonomies(): array {
		return self::taxonomy_defaults()['products'];
	}

	/**
	 * The default taxonomies and those of WooCommerce's products, worked
	 * out together.
	 *
	 * @return array{from:array<mixed>,types:list<string>,products:list<string>}
	 */
	private static function taxonomy_defaults(): array {
		global $wp_taxonomies;

		$declared   = FileRules::taxonomies();
		$registered = is_array( $wp_taxonomies ) ? $wp_taxonomies : array();
		// Which post types use a taxonomy matters only next to WooCommerce's products.
		$translated = ProductTypes::registered() ? array_values( array_diff( self::default_post_types(), self::EXCLUDED_POST_TYPES ) ) : null;
		$from       = array( array_column( $registered, 'public', 'name' ), $declared, $translated, null === $translated ? array() : array_column( $registered, 'object_type', 'name' ) );

		if ( isset( self::$defaults['taxonomies'] ) && self::$defaults['taxonomies']['from'] === $from ) {
			return self::$defaults['taxonomies'];
		}

		$taxonomies = array_values( get_taxonomies( array( 'public' => true ) ) );

		foreach ( array_map( 'strval', array_keys( $declared ) ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) && ! in_array( $taxonomy, $taxonomies, true ) && ! in_array( $taxonomy, self::EXCLUDED_TAXONOMIES, true ) ) {
				$taxonomies[] = $taxonomy;
			}
		}

		$taxonomies = array_values( array_diff( $taxonomies, self::EXCLUDED_TAXONOMIES ) );
		$products   = null === $translated ? array() : ProductTypes::taxonomies_among( $taxonomies, $translated );

		self::$defaults['taxonomies'] = array(
			'from'     => $from,
			'types'    => array_values( array_diff( $taxonomies, $products ) ),
			'products' => $products,
		);

		return self::$defaults['taxonomies'];
	}

	/**
	 * What a translation does not get, for the types that are not translated
	 * by default: a sentence by post type and by taxonomy, whether they are
	 * translated now or not. Empty without WooCommerce.
	 *
	 * @return array{post_types:array<string,string>,taxonomies:array<string,string>}
	 */
	public static function notes(): array {
		return array(
			'post_types' => array_fill_keys( self::product_post_types(), ProductTypes::note( ObjectRef::POST ) ),
			'taxonomies' => array_fill_keys( self::product_taxonomies(), ProductTypes::note( ObjectRef::TERM ) ),
		);
	}

	/**
	 * Whether items of a translatable post type count as content: in
	 * coverage, the setup checklist, the go-live facts and a run's
	 * selection by filter without a post type. Site parts (templates,
	 * template parts, synced patterns and navigation menus) stay
	 * translatable and listed, but are translated where they are used and
	 * never counted. Taxonomies always count.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function counts_as_content( string $post_type ): bool {
		return ! in_array( $post_type, self::SITE_BUILDING_POST_TYPES, true );
	}

	/**
	 * Whether a post type's slug is an identifier that is never translated.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function has_fixed_slug( string $post_type ): bool {
		return in_array( $post_type, self::TEMPLATE_POST_TYPES, true );
	}

	/**
	 * Translatable taxonomies: those of the setting, and those of
	 * WooCommerce's products while only market pages show their archives.
	 *
	 * @return list<string>
	 */
	public function taxonomies(): array {
		return array_merge( $this->listed_taxonomies(), $this->only_for_markets( ObjectRef::TERM ) );
	}

	/**
	 * The taxonomies of the setting: the person's list, or the default one.
	 *
	 * @return list<string>
	 */
	public function listed_taxonomies(): array {
		return array_values( array_diff( $this->settings()->translatable_taxonomies ?? self::default_taxonomies(), self::EXCLUDED_TAXONOMIES ) );
	}

	/**
	 * Whether a post type is translatable.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public function is_post_type( string $post_type ): bool {
		return in_array( $post_type, $this->post_types(), true );
	}

	/**
	 * Whether a taxonomy is translatable.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public function is_taxonomy( string $taxonomy ): bool {
		return in_array( $taxonomy, $this->taxonomies(), true );
	}

	/**
	 * Whether an object's type is translatable.
	 *
	 * @param ContentObject $item Object.
	 * @return bool
	 */
	public function includes( ContentObject $item ): bool {
		return $item->ref->is_post() ? $this->is_post_type( $item->type ) : $this->is_taxonomy( $item->type );
	}

	/**
	 * Every translatable type as `post:<post type>` and `term:<taxonomy>`.
	 *
	 * @return list<string>
	 */
	public function keys(): array {
		return array_merge(
			array_map( static fn ( string $type ): string => ObjectRef::POST . ':' . $type, $this->post_types() ),
			array_map( static fn ( string $taxonomy ): string => ObjectRef::TERM . ':' . $taxonomy, $this->taxonomies() )
		);
	}
}
