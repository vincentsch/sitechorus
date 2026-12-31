<?php
/**
 * Static front page and posts page per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Storage\IndexTable;
use WP_Post;

/**
 * On the front end, WordPress's `page_on_front` and `page_for_posts` become
 * the request edition's translation of the stored pages, so each edition's
 * home shows its own front page and its posts page lists its own posts.
 *
 * Without a published translation of the front page, an edition whose
 * content policy is `fallback` shows the page of its fallback edition (else
 * of the main edition) at its home, in place: the page keeps its own
 * address, and the edition's home shows it with a notice
 * (`FallbackNotice`). The posts page likewise: the stand-in posts page
 * answers under the edition's prefix or domain with its own slug
 * (`/de/journal/`) and lists the edition's listing, and the edition's posts
 * archive link points there.
 *
 * An edition that shows market pages does the same with a front page or
 * posts page that is a market page there (`Markets\MarketPages`), as a page
 * of its own: without the notice, and for search engines to index.
 *
 * Otherwise the edition's home shows its latest posts (`show_on_front`
 * reads as `posts`) and without a posts page translation there is no posts
 * page in that edition, its address there is a 404. The original page never
 * stands in for a missing one.
 */
final class FrontPages {

	/**
	 * Translations already looked up: "page ID|edition" => page ID or 0.
	 *
	 * @var array<string,int>
	 */
	private static array $memo = array();

	/**
	 * Whether option reads should return the stored values.
	 *
	 * @var bool
	 */
	private static bool $reading_stored = false;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'option_page_on_front', array( self::class, 'filter_page_on_front' ), 10, 1 );
		add_filter( 'option_page_for_posts', array( self::class, 'filter_page_for_posts' ), 10, 1 );
		add_filter( 'option_show_on_front', array( self::class, 'filter_show_on_front' ), 10, 1 );
		add_filter( 'post_type_archive_link', array( self::class, 'posts_archive_link' ), 30, 2 );
	}

	/**
	 * `page_on_front` in the request edition.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	public static function filter_page_on_front( mixed $value ): mixed {
		if ( ! self::maps_options() ) {
			return $value;
		}

		return self::shown_page( (int) $value, CurrentRequest::edition()->id );
	}

	/**
	 * `page_for_posts` in the request edition.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	public static function filter_page_for_posts( mixed $value ): mixed {
		if ( ! self::maps_options() ) {
			return $value;
		}

		return self::shown_page( (int) $value, CurrentRequest::edition()->id );
	}

	/**
	 * `show_on_front` in the request edition: latest posts when the edition
	 * has no front page of its own and none stands in.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	public static function filter_show_on_front( mixed $value ): mixed {
		if ( 'page' !== $value || ! self::maps_options() ) {
			return $value;
		}

		$edition = CurrentRequest::edition()->id;

		return 0 === self::front_page_of( $edition ) && 0 === self::stand_in_front_page( $edition ) ? 'posts' : $value;
	}

	/**
	 * The posts archive link in the request edition: when another edition's
	 * posts page stands in, its slug under the request edition's address,
	 * where it lists the edition's posts.
	 *
	 * @param mixed $link      Link.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function posts_archive_link( mixed $link, mixed $post_type ): mixed {
		if ( ! is_string( $link ) || 'post' !== $post_type || ! self::maps_options() ) {
			return $link;
		}

		$edition  = CurrentRequest::edition();
		$stand_in = self::stand_in_posts_page( $edition->id );

		if ( 0 === $stand_in ) {
			return $link;
		}

		$own = get_permalink( $stand_in );

		return is_string( $own ) ? EditionUrls::current()->localize( $own, $edition ) : $link;
	}

	/**
	 * The page another edition contributes for a stored page (the front page
	 * or the posts page) in an edition that has no published translation of
	 * it and falls back: the published member of its fallback edition, else
	 * of the main edition. 0 when the edition has its own, does not fall
	 * back, or no stand-in edition has one.
	 *
	 * @param int    $page_id Stored page ID.
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function stand_in_for( int $page_id, string $edition ): int {
		if ( $page_id <= 0 || 0 !== self::page_in( $page_id, $edition ) ) {
			return 0;
		}

		$document = EditionUrls::current()->document();
		$own      = $document->find( $edition );
		$fallback = null === $own ? null : FallbackSelection::for_edition( $own, $document, RequestContext::hides_hidden_editions() );

		// A market language shows the page in place when it is one of its market pages.
		if ( null !== $own && null !== $fallback && $fallback->is_market() ) {
			$page  = get_post( $page_id );
			$shown = $page instanceof WP_Post ? ( new MarketPages() )->shown( $page, $own ) : null;

			return null === $shown ? 0 : (int) $shown->ID;
		}

		foreach ( null === $fallback ? array() : $fallback->stand_ins as $stand_in ) {
			$page = self::page_in( $page_id, $stand_in );

			if ( $page > 0 && 'publish' === get_post_status( $page ) ) {
				return $page;
			}
		}

		return 0;
	}

	/**
	 * The front page another edition contributes to an edition, or 0.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function stand_in_front_page( string $edition ): int {
		if ( 'page' !== self::stored( 'show_on_front' ) ) {
			return 0;
		}

		return self::stand_in_for( (int) self::stored( 'page_on_front' ), $edition );
	}

	/**
	 * The posts page another edition contributes to an edition, or 0.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function stand_in_posts_page( string $edition ): int {
		if ( 'page' !== self::stored( 'show_on_front' ) ) {
			return 0;
		}

		return self::stand_in_for( (int) self::stored( 'page_for_posts' ), $edition );
	}

	/**
	 * Whether a page stands in for an edition's missing front page or posts page.
	 *
	 * @param WP_Post $page    Page.
	 * @param string  $edition Edition ID.
	 * @return bool
	 */
	public static function is_stand_in( WP_Post $page, string $edition ): bool {
		$id = (int) $page->ID;

		return $id > 0 && ( self::stand_in_front_page( $edition ) === $id || self::stand_in_posts_page( $edition ) === $id );
	}

	/**
	 * Whether a page stands in under "Show the original, hidden from search
	 * engines": with the fallback notice, and asking search engines to leave
	 * it out. A market language's front page or posts page shown as a
	 * market page stands in too, but is a page of that language like any
	 * market page.
	 *
	 * @param WP_Post $page    Page.
	 * @param string  $edition Edition ID.
	 * @return bool
	 */
	public static function is_fallback_stand_in( WP_Post $page, string $edition ): bool {
		$document = EditionUrls::current()->document();
		$own      = $document->find( $edition );

		return self::is_stand_in( $page, $edition ) && ( null === $own || ! MarketPages::uses_market_pages( $own, $document ) );
	}

	/**
	 * The static front page of an edition, or 0 when it has none.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function front_page_of( string $edition ): int {
		if ( 'page' !== self::stored( 'show_on_front' ) ) {
			return 0;
		}

		return self::page_in( (int) self::stored( 'page_on_front' ), $edition );
	}

	/**
	 * The posts page of an edition, or 0 when it has none.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function posts_page_of( string $edition ): int {
		if ( 'page' !== self::stored( 'show_on_front' ) ) {
			return 0;
		}

		return self::page_in( (int) self::stored( 'page_for_posts' ), $edition );
	}

	/**
	 * Whether a page is the stored posts page, or one of its translations,
	 * while the edition has no posts page of its own.
	 *
	 * @param WP_Post $page    Page.
	 * @param string  $edition Edition ID.
	 * @return bool
	 */
	public static function is_missing_posts_page( WP_Post $page, string $edition ): bool {
		$posts_page = (int) self::stored( 'page_for_posts' );

		if ( $posts_page <= 0 || 'page' !== self::stored( 'show_on_front' ) || 0 !== self::posts_page_of( $edition ) || self::stand_in_posts_page( $edition ) === (int) $page->ID ) {
			return false;
		}

		if ( (int) $page->ID === $posts_page ) {
			return true;
		}

		$group = GroupMeta::read( ObjectRef::post( $posts_page ) )['group'];

		return null !== $group && GroupMeta::read( ObjectRef::post( (int) $page->ID ) )['group'] === $group;
	}

	/**
	 * A page in an edition: the page itself when it belongs to that edition,
	 * else its published translation there, else 0. Pages of types that are
	 * not translatable stay as they are. One cached index query.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function page_in( int $page_id, string $edition ): int {
		if ( $page_id <= 0 ) {
			return $page_id;
		}

		$key = $page_id . '|' . $edition;

		if ( ! isset( self::$memo[ $key ] ) ) {
			self::$memo[ $key ] = self::look_up( $page_id, $edition );
		}

		return self::$memo[ $key ];
	}

	/**
	 * A stored page as an edition shows it: its own translation, else the
	 * page standing in for it, else 0.
	 *
	 * @param int    $page_id Stored page ID.
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function shown_page( int $page_id, string $edition ): int {
		$own = self::page_in( $page_id, $edition );

		return 0 === $own && $page_id > 0 ? self::stand_in_for( $page_id, $edition ) : $own;
	}

	/**
	 * Forget looked-up translations.
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * A stored option value, without the edition mapping.
	 *
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function stored( string $option ): mixed {
		$previous             = self::$reading_stored;
		self::$reading_stored = true;
		$value                = get_option( $option );
		self::$reading_stored = $previous;

		return $value;
	}

	/**
	 * Whether options are mapped in this request.
	 *
	 * @return bool
	 */
	private static function maps_options(): bool {
		return ! self::$reading_stored && RequestContext::is_front();
	}

	/**
	 * Look a page up in an edition, through the object cache. The stored
	 * front page and posts page are looked up together for every edition,
	 * because a request that needs one of them almost always needs the
	 * other, and links to other editions' front pages need theirs. Their
	 * groups come from `Content\Counterparts`, which loads them together
	 * with the page's own post when the page is primed after the main query
	 * (`Seo\Alternates::prime()`): one query for all of them.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $edition Edition ID.
	 * @return int
	 */
	private static function look_up( int $page_id, string $edition ): int {
		$cached = wp_cache_get( self::cache_key( $page_id, $edition ), IndexTable::CACHE_GROUP );

		if ( is_int( $cached ) ) {
			return $cached;
		}

		$document = EditionUrls::current()->document();
		$ids      = array_values( array_unique( array_filter( array( $page_id, ...self::stored_pages() ), static fn ( int $id ): bool => $id > 0 ) ) );
		$found    = ( new Counterparts() )->of( array_map( static fn ( int $id ): ObjectRef => ObjectRef::post( $id ), $ids ) );
		$editions = array_unique( array_merge( $document->ids(), array( $edition ) ) );
		$mine     = 0;

		foreach ( $ids as $id ) {
			$members = $found[ ObjectRef::post( $id )->key() ] ?? array();
			$own     = null;

			foreach ( $members as $member ) {
				$own = $member['id'] === $id ? $member['edition'] : $own;
			}

			foreach ( $editions as $target ) {
				if ( null !== $own ) {
					$member = Counterparts::in_edition( $members, $target );
					$result = $own === $target ? $id : ( null !== $member && 'publish' === $member['status'] ? $member['id'] : 0 );
				} else {
					// No index row: a page of a type that is not translatable stays as
					// it is; a translatable page without an edition yet is in the main edition.
					$post_type = get_post_type( $id );
					$result    = false === $post_type || ! ( new TranslatableTypes() )->is_post_type( $post_type ) || $document->is_main( $target ) ? $id : 0;
				}

				wp_cache_set( self::cache_key( $id, $target ), $result, IndexTable::CACHE_GROUP );

				if ( $id === $page_id && $target === $edition ) {
					$mine = $result;
				}
			}
		}//end foreach

		return $mine;
	}

	/**
	 * The stored front page and posts page, 0 for none.
	 *
	 * @return array{0:int,1:int}
	 */
	public static function stored_pages(): array {
		return array( (int) self::stored( 'page_on_front' ), (int) self::stored( 'page_for_posts' ) );
	}

	/**
	 * Cache key of a page in an edition.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $edition Edition ID.
	 * @return string
	 */
	private static function cache_key( int $page_id, string $edition ): string {
		return 'page_in:' . $page_id . ':' . $edition . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' );
	}
}
