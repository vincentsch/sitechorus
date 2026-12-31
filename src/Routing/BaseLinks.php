<?php
/**
 * Links with translated bases.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Editions\Edition;
use WP_Post;
use WP_Term;

/**
 * Puts an edition's translated bases into links. The link filters in
 * `Links` and `home_url` already give each link its edition's prefix or
 * domain: post, term, post type single and archive links that of their
 * object, date, author, search and pagination links that of the request
 * edition. These filters run after them and replace the base of the
 * edition the link carries, so the main edition's links never change.
 * Posts and date archives have no base of their own: their links only get
 * the edition's front (`BaseMap::front_path()`), and links of a kind
 * without a translated base fall back to it.
 */
final class BaseLinks {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'post_link', array( self::class, 'post_link' ), 20, 1 );
		add_filter( 'term_link', array( self::class, 'term_link' ), 20, 2 );
		add_filter( 'post_type_link', array( self::class, 'post_type_link' ), 20, 2 );
		add_filter( 'post_type_archive_link', array( self::class, 'post_type_archive_link' ), 20, 2 );
		add_filter( 'year_link', array( self::class, 'date_link' ), 20, 1 );
		add_filter( 'month_link', array( self::class, 'date_link' ), 20, 1 );
		add_filter( 'day_link', array( self::class, 'date_link' ), 20, 1 );
		add_filter( 'author_link', array( self::class, 'author_link' ), 20, 1 );
		add_filter( 'search_link', array( self::class, 'search_link' ), 20, 1 );
		add_filter( 'get_pagenum_link', array( self::class, 'pagenum_link' ), 20, 2 );
		add_filter( 'paginate_links', array( self::class, 'paginate_link' ), 20, 1 );
	}

	/**
	 * Link of a post. The placeholders the editor's sample permalink keeps
	 * (`%postname%`, `%pagename%`) stay as they are.
	 *
	 * @param mixed $url Link.
	 * @return mixed
	 */
	public static function post_link( mixed $url ): mixed {
		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->front_path( $path ) );
	}

	/**
	 * Link of a year, month or day archive.
	 *
	 * @param mixed $url Link.
	 * @return mixed
	 */
	public static function date_link( mixed $url ): mixed {
		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->front_path( $path ) );
	}

	/**
	 * Link of a term.
	 *
	 * @param mixed $url  Link.
	 * @param mixed $term Term.
	 * @return mixed
	 */
	public static function term_link( mixed $url, mixed $term ): mixed {
		if ( ! $term instanceof WP_Term ) {
			return $url;
		}

		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->link_path( $path, 'taxonomies', $term->taxonomy ) );
	}

	/**
	 * Link of a custom post type entry.
	 *
	 * @param mixed $url  Link.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public static function post_type_link( mixed $url, mixed $post ): mixed {
		if ( ! $post instanceof WP_Post ) {
			return $url;
		}

		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->link_path( $path, 'post_types', $post->post_type ) );
	}

	/**
	 * Link of a post type archive.
	 *
	 * @param mixed $url       Link.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function post_type_archive_link( mixed $url, mixed $post_type ): mixed {
		if ( ! is_string( $post_type ) ) {
			return $url;
		}

		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->link_path( $path, 'post_types', $post_type, BaseMap::ARCHIVE ) );
	}

	/**
	 * Link of an author archive.
	 *
	 * @param mixed $url Link.
	 * @return mixed
	 */
	public static function author_link( mixed $url ): mixed {
		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->link_path( $path, 'author', '' ) );
	}

	/**
	 * Link of a search.
	 *
	 * @param mixed $url Link.
	 * @return mixed
	 */
	public static function search_link( mixed $url ): mixed {
		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->link_path( $path, 'search', '' ) );
	}

	/**
	 * Link of a page of a listing.
	 *
	 * @param mixed $url     Link.
	 * @param mixed $pagenum Page number.
	 * @return mixed
	 */
	public static function pagenum_link( mixed $url, mixed $pagenum = null ): mixed {
		$number = is_numeric( $pagenum ) ? (int) $pagenum : null;

		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->page_link_path( $path, $number ) );
	}

	/**
	 * A link made by `paginate_links()`.
	 *
	 * @param mixed $url Link.
	 * @return mixed
	 */
	public static function paginate_link( mixed $url ): mixed {
		return self::translate( $url, static fn ( BaseMap $map, string $path ): string => $map->page_link_path( $path ) );
	}

	/**
	 * The same site address in another edition: with that edition's prefix,
	 * domain or argument, and its translated bases in place of the bases of
	 * the edition the address carries (an archive, author, search or
	 * pagination address). Addresses outside the site stay as they are.
	 *
	 * @param string  $url     Address in any edition.
	 * @param Edition $edition Edition to move it to.
	 * @return string
	 */
	public static function same_address_in( string $url, Edition $edition ): string {
		$urls  = EditionUrls::current();
		$split = $urls->split_at_home( $url );

		if ( null === $split ) {
			return $url;
		}

		$bases = Bases::current();
		$path  = $split['path'];

		if ( $bases->active() ) {
			if ( null !== $split['edition'] ) {
				$path = $bases->for_edition( $split['edition'] )->to_main( $path );
			}

			$path = $bases->for_edition( $edition )->to_translated( $path );
		}

		return $urls->localize( $split['head'] . $path . $split['tail'], $edition );
	}

	/**
	 * Translate the path of a link in the edition it carries.
	 *
	 * @param mixed                            $url       Link.
	 * @param callable(BaseMap,string): string $translate Path translation.
	 * @return mixed
	 */
	private static function translate( mixed $url, callable $translate ): mixed {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$bases = Bases::current();

		if ( ! $bases->active() ) {
			return $url;
		}

		$split = EditionUrls::current()->split_at_home( $url );

		if ( null === $split || null === $split['edition'] ) {
			return $url;
		}

		$map = $bases->for_edition( $split['edition'] );

		if ( $map->is_empty() ) {
			return $url;
		}

		$path = $translate( $map, $split['path'] );

		return $path === $split['path'] ? $url : $split['head'] . $path . $split['tail'];
	}
}
