<?php
/**
 * Classic menus on pages of other editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Menus;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\VisibleTargets;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Term;

/**
 * On front-end pages of an edition other than the main one, wherever
 * WordPress resolves a menu (theme locations, the Navigation Menu widget,
 * any `wp_get_nav_menu_object()` call), the menu's version in that edition
 * is used instead. The main menu stays at its locations with its item IDs;
 * a version keeps its own item IDs.
 *
 * Every item of the menu shown (the version, or the main menu when there is
 * none) that links to a post or term links by the rule of VisibleTargets:
 * the visible member in the request edition, else the stand-in under
 * `fallback`, or the nearest member of the base language under
 * `market_pages` (a market page or market term archive then links its
 * market address), else the item is left out and its children move up to
 * the nearest remaining ancestor. A mapped item takes its target's link
 * and, when it has no title of its own, its title, because WordPress builds
 * the item from the target: the item's object ID (and a moved child's
 * parent) read as the mapped ones. Custom links stay as they are.
 *
 * One query per menu (MenuLookup) answers all of it and replaces the query
 * that loaded the editions of the menu's posts; in a language that shows
 * market pages it also gives the market rule the linked posts' and terms'
 * groups (`MarketPages::remember_group()`, `MarketTerms::remember_group()`).
 * The main edition and sites with one edition are left exactly as WordPress
 * shows them.
 *
 * @phpstan-import-type Facts from MenuLookup
 */
final class MenuRendering {

	/**
	 * Facts already read in this request, by "menu ID|edition".
	 *
	 * @var array<string,array<string,mixed>>
	 * @phpstan-var array<string,Facts>
	 */
	private static array $facts = array();

	/**
	 * Item ID => the object it links to instead.
	 *
	 * @var array<int,int>
	 */
	private static array $targets = array();

	/**
	 * Item ID => its parent item once items are left out, where it changed.
	 *
	 * @var array<int,int>
	 */
	private static array $parents = array();

	/**
	 * Item IDs left out.
	 *
	 * @var array<int,bool>
	 */
	private static array $left_out = array();

	/**
	 * Term taxonomy IDs of menus whose posts' editions are known.
	 *
	 * @var array<int,bool>
	 */
	private static array $handled = array();

	/**
	 * What ends the main edition for new objects (`EditionContext`) while
	 * WordPress is turning a classic menu into a navigation post, else null.
	 *
	 * @var int|null
	 */
	private static ?int $converting = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_get_nav_menu_object', array( self::class, 'menu' ), 5, 1 );
		add_filter( 'get_post_metadata', array( self::class, 'item_meta' ), 10, 3 );
		add_filter( 'wp_get_nav_menu_items', array( self::class, 'items' ), 10, 1 );
		add_filter( 'wp_navigation_should_create_fallback', array( self::class, 'start_conversion' ), PHP_INT_MAX, 1 );
		add_filter( 'block_core_navigation_render_fallback', array( self::class, 'end_conversion' ), 0, 1 );
		// The block editor's route asks for the same navigation post without rendering a block.
		add_filter( 'rest_request_after_callbacks', array( self::class, 'end_conversion' ), 0, 1 );
	}

	/**
	 * The edition whose menus are mapped in this request, or null.
	 *
	 * @return Edition|null
	 */
	public static function edition(): ?Edition {
		if ( null !== self::$converting || ! RequestContext::is_front() || ! IndexTable::is_ready() ) {
			return null;
		}

		$document = EditionUrls::current()->document();

		if ( count( $document->all() ) < 2 ) {
			return null;
		}

		$edition = CurrentRequest::edition();

		return $document->is_main( $edition->id ) ? null : $edition;
	}

	/**
	 * Show a menu's version in the request edition, and work out where its
	 * items link to.
	 *
	 * @param mixed $menu Menu term, or false.
	 * @return mixed
	 */
	public static function menu( mixed $menu ): mixed {
		if ( ! $menu instanceof WP_Term || MenuVersions::TAXONOMY !== $menu->taxonomy ) {
			return $menu;
		}

		$edition = self::edition();

		return null === $edition ? $menu : self::resolve( $menu, $edition, true );
	}

	/**
	 * The menu to show for a menu in an edition.
	 *
	 * @param WP_Term $menu    Menu.
	 * @param Edition $edition Request edition.
	 * @param bool    $follow  Whether a version of another edition may lead to its main menu.
	 * @return WP_Term
	 */
	private static function resolve( WP_Term $menu, Edition $edition, bool $follow ): WP_Term {
		$facts = self::facts_of( $menu, $edition->id );
		$shown = $menu;

		if ( null !== $facts['version'] ) {
			wp_cache_add( $facts['version']['term_id'], (object) $facts['version'], 'terms' );
			$version = get_term( $facts['version']['term_id'], MenuVersions::TAXONOMY );

			if ( $version instanceof WP_Term ) {
				$shown = $version;

				// The version is asked for again when its items load; it is the edition's own.
				self::$facts[ $version->term_id . '|' . $edition->id ] = array(
					'version' => null,
					'own'     => MenuVersions::of_value( (int) $menu->term_id, $edition->id ),
				) + $facts;
			}
		} elseif ( $follow && null !== $facts['own'] && $facts['own']['edition'] !== $edition->id ) {
			// A version of another edition: show what its main menu shows here.
			$main = get_term( $facts['own']['menu'], MenuVersions::TAXONOMY );

			if ( $main instanceof WP_Term ) {
				return self::resolve( $main, $edition, false );
			}
		}//end if

		self::map_items( $facts, $edition );
		self::$handled[ (int) $shown->term_taxonomy_id ] = true;

		return $shown;
	}

	/**
	 * The facts of a menu in an edition, once per request.
	 *
	 * @param WP_Term $menu    Menu.
	 * @param string  $edition Edition ID.
	 * @return array<string,mixed>
	 * @phpstan-return Facts
	 */
	private static function facts_of( WP_Term $menu, string $edition ): array {
		$key = $menu->term_id . '|' . $edition;

		if ( ! isset( self::$facts[ $key ] ) ) {
			self::$facts[ $key ] = ( new MenuLookup() )->facts( $menu, $edition );
		}

		return self::$facts[ $key ];
	}

	/**
	 * Decide each item's target.
	 *
	 * @param array<string,mixed> $facts   Facts of the menu shown.
	 * @phpstan-param Facts $facts
	 * @param Edition             $edition Request edition.
	 */
	private static function map_items( array $facts, Edition $edition ): void {
		$document = EditionUrls::current()->document();
		$hidden   = RequestContext::hides_hidden_editions();
		$editions = VisibleTargets::editions_for( $edition, $document, $hidden );
		$types    = new TranslatableTypes();
		$left_out = array();
		$terms    = array();
		$market   = MarketPages::uses_market_pages( $edition, $document );

		( new EditionTerms() )->remember_post_editions( $facts['post_editions'] );

		foreach ( $facts['items'] as $item => $link ) {
			$members = $link['members'];

			if ( ! $link['indexed'] ) {
				// Not indexed: a type without editions keeps its link; a
				// translatable post without an edition yet is the main edition's.
				if ( ObjectRef::POST !== $link['kind'] || ! $types->is_post_type( $link['type'] ) ) {
					continue;
				}

				$members = array_map(
					static fn ( array $member ): array => array( 'edition' => $document->main()->id ) + $member,
					$members
				);
			}

			// The market rule reads these groups when it makes the links.
			if ( $market && $link['indexed'] && ObjectRef::POST === $link['kind'] ) {
				MarketPages::remember_group( $members );
			} elseif ( $market && $link['indexed'] ) {
				MarketTerms::remember_group( $members, $link['type'], $edition, $hidden );
			}

			$target = VisibleTargets::choose( $members, $editions );

			if ( $market && ObjectRef::TERM === $link['kind'] ) {
				$terms[] = (int) $target;
			}

			if ( null === $target ) {
				$left_out[ $item ] = true;
			} elseif ( $target !== $link['object'] ) {
				self::$targets[ $item ] = $target;
			}
		}//end foreach

		// What these groups do not answer is asked for all of them together.
		MarketTerms::note_ids( $terms );

		self::$left_out += $left_out;

		foreach ( MenuTree::without( $facts['parents'], $left_out ) as $item => $parent ) {
			if ( $parent !== $facts['parents'][ $item ] ) {
				self::$parents[ $item ] = $parent;
			}
		}
	}

	/**
	 * A mapped menu item's object ID reads as its target's, so WordPress
	 * builds the item (link, title, current-page classes) from the target;
	 * an item whose parent is left out reads its nearest remaining ancestor
	 * as its parent.
	 *
	 * @param mixed $value     Value so far, null to read the stored one.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 * @return mixed
	 */
	public static function item_meta( mixed $value, mixed $object_id, mixed $meta_key ): mixed {
		if ( null !== $value || ! is_numeric( $object_id ) ) {
			return $value;
		}

		$mapped = match ( $meta_key ) {
			'_menu_item_object_id' => self::$targets[ (int) $object_id ] ?? null,
			'_menu_item_menu_item_parent' => self::$parents[ (int) $object_id ] ?? null,
			default => null,
		};

		return null === $mapped || null === self::edition() ? $value : array( (string) $mapped );
	}

	/**
	 * Leave out the items no visitor may follow. Their children already
	 * hang from the nearest remaining ancestor (item_meta()).
	 *
	 * @param mixed $items Menu items.
	 * @return mixed
	 */
	public static function items( mixed $items ): mixed {
		if ( ! is_array( $items ) || array() === self::$left_out || null === self::edition() ) {
			return $items;
		}

		return array_filter(
			$items,
			static fn ( mixed $item ): bool => ! $item instanceof WP_Post || ! isset( self::$left_out[ (int) $item->ID ] )
		);
	}

	/**
	 * WordPress may turn the classic menu into a navigation post while it
	 * renders a navigation block without one, or answers the block editor's
	 * request for it. It is made from the main menu, in the main edition, so
	 * every edition shares it; its links are then mapped as for any
	 * navigation without a translation.
	 *
	 * The edition served does not decide this alone: a new post gets the
	 * edition the address names, also where another one is served (the 404
	 * a visitor gets under a hidden edition's address) and in core REST.
	 * A post made in the hidden edition would stay unseen, so every such
	 * request would make one more.
	 *
	 * @param mixed $create Whether WordPress may create it.
	 * @return mixed
	 */
	public static function start_conversion( mixed $create ): mixed {
		$registry = new EditionRegistry();
		$main     = $registry->main()->id;

		if ( null === self::$converting && ( null !== self::edition() || EditionContext::for_new_object( $registry ) !== $main ) ) {
			self::$converting = EditionContext::enter_creating( $main );
		}

		return $create;
	}

	/**
	 * The navigation fallback is ready, or the REST request that asked for
	 * it is answered: menus are mapped again.
	 *
	 * @param mixed $value Fallback blocks, or the REST response.
	 * @return mixed
	 */
	public static function end_conversion( mixed $value ): mixed {
		if ( null !== self::$converting ) {
			EditionContext::leave_creating( self::$converting );
			self::$converting = null;
		}

		return $value;
	}

	/**
	 * Whether the editions of a menu's posts are already known.
	 *
	 * @param int $menu_term_taxonomy_id Term taxonomy ID of the menu.
	 * @return bool
	 */
	public static function handled( int $menu_term_taxonomy_id ): bool {
		return isset( self::$handled[ $menu_term_taxonomy_id ] );
	}

	/**
	 * Forget what this request worked out.
	 */
	public static function forget(): void {
		self::$facts    = array();
		self::$targets  = array();
		self::$parents  = array();
		self::$left_out = array();
		self::$handled  = array();
	}
}
