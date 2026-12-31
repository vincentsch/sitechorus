<?php
/**
 * What kind of front-end page a request is.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use WP_Query;

/**
 * The request types search engine output distinguishes, read from a main
 * query, and the fixed rule which of them take part in hreflang: single
 * posts and pages, edition homes, posts pages, term archives, post type
 * archives, author archives and the site's own routes do, on their first
 * page only; date and search pages, 404 pages and everything else (feeds,
 * embeds) never do, whatever their robots answer. An author's archive in
 * each edition lists that edition's versions of the same posts, so it is
 * the same page in another language; a date archive has no check for posts
 * of its own, so its versions could not be judged by the same rule on both
 * sides.
 *
 * `route` is a page the site serves from its own rewrite rules. WordPress's
 * query looks like a home or a single page there, so `of()` never answers
 * it: `Alternates` asks the site first (`Routing\OwnRoutes`).
 */
final class RequestType {

	public const SINGULAR          = 'singular';
	public const FRONT_PAGE        = 'front_page';
	public const POSTS_PAGE        = 'posts_page';
	public const TERM              = 'term';
	public const POST_TYPE_ARCHIVE = 'post_type_archive';
	public const AUTHOR            = 'author';
	public const DATE              = 'date';
	public const SEARCH            = 'search';
	public const NOT_FOUND         = 'not_found';
	public const ROUTE             = 'route';
	public const OTHER             = 'other';

	/**
	 * Every request type.
	 */
	public const ALL = array( self::SINGULAR, self::FRONT_PAGE, self::POSTS_PAGE, self::TERM, self::POST_TYPE_ARCHIVE, self::AUTHOR, self::DATE, self::SEARCH, self::NOT_FOUND, self::ROUTE, self::OTHER );

	/**
	 * Request types that take part in hreflang, on their first page.
	 */
	public const TAKING_PART = array( self::SINGULAR, self::FRONT_PAGE, self::POSTS_PAGE, self::TERM, self::POST_TYPE_ARCHIVE, self::AUTHOR, self::ROUTE );

	/**
	 * Request types whose canonical address SiteChorus prints itself, when
	 * the page is indexable and no SEO plugin prints one. WordPress prints
	 * the canonical address of single posts and pages, a static front page
	 * and a page that carries one of the site's own routes included.
	 */
	public const OWN_CANONICAL = array( self::FRONT_PAGE, self::POSTS_PAGE, self::TERM, self::POST_TYPE_ARCHIVE, self::AUTHOR, self::DATE, self::ROUTE );

	/**
	 * Why a page does not take part in hreflang because of its request type.
	 */
	public const EXCLUDED_TYPE = 'request_type';

	/**
	 * Why a later page of an archive or a split post does not take part.
	 */
	public const EXCLUDED_PAGE = 'paginated';

	/**
	 * The request type of a main query that has run.
	 *
	 * @param WP_Query $query Main query.
	 * @return string
	 */
	public static function of( WP_Query $query ): string {
		return match ( true ) {
			$query->is_404()                                                       => self::NOT_FOUND,
			$query->is_feed() || $query->is_embed() || $query->is_robots() || $query->is_favicon() || $query->is_trackback() => self::OTHER,
			$query->is_search()                                                    => self::SEARCH,
			$query->is_front_page()                                                => self::FRONT_PAGE,
			$query->is_home()                                                      => self::POSTS_PAGE,
			$query->is_singular()                                                  => self::SINGULAR,
			$query->is_category() || $query->is_tag() || $query->is_tax()          => self::TERM,
			$query->is_post_type_archive()                                         => self::POST_TYPE_ARCHIVE,
			$query->is_author()                                                    => self::AUTHOR,
			$query->is_date()                                                      => self::DATE,
			default                                                                => self::OTHER,
		};
	}

	/**
	 * The page number of a main query: the part of a post split with
	 * `<!--nextpage-->`, or the page of an archive; 1 for the first.
	 *
	 * @param WP_Query $query Main query.
	 * @return int
	 */
	public static function page( WP_Query $query ): int {
		return max( 1, (int) $query->get( $query->is_singular() ? 'page' : 'paged' ) );
	}

	/**
	 * The page number of a main query behind one of the site's own routes,
	 * served through a page that carries it or not.
	 *
	 * @param WP_Query $query Main query.
	 * @return int
	 */
	public static function route_page( WP_Query $query ): int {
		return max( 1, (int) $query->get( 'paged' ), (int) $query->get( 'page' ) );
	}

	/**
	 * Why a page of a request type does not take part in hreflang by its
	 * type and page number (`request_type` or `paginated`), or null when it
	 * does.
	 *
	 * @param string $type Request type.
	 * @param int    $page Page number.
	 * @return string|null
	 */
	public static function exclusion( string $type, int $page ): ?string {
		if ( ! in_array( $type, self::TAKING_PART, true ) ) {
			return self::EXCLUDED_TYPE;
		}

		return $page > 1 ? self::EXCLUDED_PAGE : null;
	}
}
