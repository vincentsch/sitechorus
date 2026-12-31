<?php
/**
 * Old post slugs per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Storage\IndexTable;
use WP_Post;

/**
 * WordPress keeps the earlier slugs of posts (`_wp_old_slug`) and redirects
 * a request for one to the post. With slugs shared across editions, an old
 * slug only redirects to a post of the request edition: when WordPress found
 * a post of another edition, the same old slug is looked up in the request
 * edition, and without one there is no redirect. The request edition is
 * never a hidden one for a visitor who may not see it. When a post of
 * another edition has that slug today, there is no 404 and no old slug
 * redirect; `Router::answer()` then looks here before it sends the request to
 * that post. Several posts of an edition can have had one slug: one that
 * everyone can see comes first.
 */
final class OldSlugs {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'old_slug_redirect_post_id', array( self::class, 'post_in_request_edition' ), 10, 1 );
	}

	/**
	 * The post an old slug redirects to.
	 *
	 * @param mixed $post_id Post WordPress found, 0 for none.
	 * @return mixed
	 */
	public static function post_in_request_edition( mixed $post_id ): mixed {
		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 || ! RequestContext::is_front() || ! IndexTable::is_ready() ) {
			return $post_id;
		}

		$post = get_post( (int) $post_id );

		if ( ! $post instanceof WP_Post ) {
			return $post_id;
		}

		$edition = ( new ObjectEditions() )->of_post( $post );
		$request = CurrentRequest::edition();

		// WordPress does not look whether the post it found is published.
		if ( null === $edition || ( $edition === $request->id && is_post_publicly_viewable( $post ) ) ) {
			return $post_id;
		}

		return self::post_with_old_slug( (string) get_query_var( 'name' ), $post->post_type, $request->id, (int) get_query_var( 'year' ), (int) get_query_var( 'monthnum' ), (int) get_query_var( 'day' ) );
	}

	/**
	 * A post of an edition with an old slug, or 0: the post WordPress
	 * would redirect a request for that slug in that edition to. Where
	 * several had it, one that everyone can see comes before drafts, private
	 * posts and those in the trash, then the newest. The link index asks it
	 * for addresses that answer 404.
	 *
	 * @param string $slug      Old slug.
	 * @param string $post_type Post type.
	 * @param string $edition   Edition ID.
	 * @param int    $year      Year of the address, 0 for none.
	 * @param int    $month     Month of the address, 0 for none.
	 * @param int    $day       Day of the address, 0 for none.
	 * @return int
	 */
	public static function post_with_old_slug( string $slug, string $post_type, string $edition, int $year = 0, int $month = 0, int $day = 0 ): int {
		global $wpdb;

		if ( '' === $slug || ! IndexTable::is_ready() ) {
			return 0;
		}

		$is_main = EditionUrls::current()->document()->is_main( $edition ) ? 1 : 0;
		$public  = array_values( array_filter( get_post_stati(), 'is_post_status_viewable' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only runs for a 404 whose old slug WordPress found in another edition or in a post not everyone can see, for a request WordPress answered with another edition's post, and in the link index's background work. The list holds one placeholder per status.
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM %i AS pm
				INNER JOIN %i AS p ON p.ID = pm.post_id
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				WHERE p.post_type = %s AND pm.meta_key = '_wp_old_slug' AND pm.meta_value = %s
				AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) )
				AND ( 0 = %d OR YEAR( p.post_date ) = %d ) AND ( 0 = %d OR MONTH( p.post_date ) = %d ) AND ( 0 = %d OR DAYOFMONTH( p.post_date ) = %d )
				ORDER BY p.post_status IN (" . implode( ', ', array_fill( 0, count( $public ), '%s' ) ) . ') DESC, p.ID DESC LIMIT 1',
				$wpdb->postmeta,
				$wpdb->posts,
				( new IndexTable() )->name(),
				$post_type,
				$slug,
				$edition,
				$is_main,
				$year,
				$year,
				$month,
				$month,
				$day,
				$day,
				...$public
			)
		);
		// phpcs:enable

		return null === $id ? 0 : (int) $id;
	}
}
