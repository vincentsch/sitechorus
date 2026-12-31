<?php
/**
 * Post slugs that are unique per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Storage\IndexTable;
use WP_Post;

/**
 * Posts of the same type and parent may share a slug when they are in
 * different editions. WordPress makes a slug unique across the whole site;
 * when it had to change one, the `wp_unique_post_slug` filter makes it again
 * with WordPress's own rules, but only looking at posts in the same edition.
 * Everything else stays: feed words, `embed`, page-number slugs, date
 * archive numbers, the bad-slug filters, and attachments, which belong to no
 * edition and so collide with every one.
 *
 * Templates and template parts are unique per theme in WordPress, checked
 * before its general rules (`pre_wp_unique_post_slug`); when that check
 * changed a slug, it is made again looking only at the same theme and
 * edition, so a translation keeps the original's slug.
 *
 * The edition of the post is its own, or for a new post the one it is
 * about to get (`EditionContext`: an explicit service edition, the admin
 * edition, the request's prefix or domain, else the main edition). A post
 * without an edition counts as the main edition, as everywhere.
 */
final class PostSlugs {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_unique_post_slug', array( self::class, 'unique_in_edition' ), 10, 6 );
		// After WordPress's own check of template slugs per theme (priority 10).
		add_filter( 'pre_wp_unique_post_slug', array( self::class, 'template_unique_in_edition' ), 20, 5 );
	}

	/**
	 * Make a template's or template part's slug unique within its theme and
	 * edition instead of its theme only.
	 *
	 * @param mixed $override_slug Slug WordPress chose, or null when nothing chose one yet.
	 * @param mixed $slug          Slug asked for.
	 * @param mixed $post_id       Post ID, 0 for a new post.
	 * @param mixed $post_status   Post status.
	 * @param mixed $post_type     Post type.
	 * @return mixed
	 */
	public static function template_unique_in_edition( mixed $override_slug, mixed $slug = '', mixed $post_id = 0, mixed $post_status = '', mixed $post_type = '' ): mixed {
		if ( ! is_string( $override_slug ) || ! is_string( $slug ) || '' === $slug || $override_slug === $slug || ! is_string( $post_type ) || ! TranslatableTypes::has_fixed_slug( $post_type ) ) {
			return $override_slug;
		}

		if ( ! IndexTable::is_ready() || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return $override_slug;
		}

		$post_id = (int) $post_id;
		$edition = self::edition_for( $post_id );
		$theme   = self::theme_of( $post_id );

		if ( ! self::is_taken_in_theme( $slug, $post_id, $post_type, $theme, $edition ) ) {
			return $slug;
		}

		$suffix = 2;

		do {
			$alternative = _truncate_post_slug( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . "-$suffix";
			++$suffix;
		} while ( self::is_taken_in_theme( $alternative, $post_id, $post_type, $theme, $edition ) );

		return $alternative;
	}

	/**
	 * Make a slug unique within the post's edition instead of the whole site.
	 *
	 * @param mixed $slug          Slug WordPress made unique across the site.
	 * @param mixed $post_id       Post ID, 0 for a new post.
	 * @param mixed $post_status   Post status.
	 * @param mixed $post_type     Post type.
	 * @param mixed $post_parent   Parent post ID.
	 * @param mixed $original_slug Slug before WordPress changed it.
	 * @return mixed
	 */
	public static function unique_in_edition( mixed $slug, mixed $post_id = 0, mixed $post_status = '', mixed $post_type = '', mixed $post_parent = 0, mixed $original_slug = null ): mixed {
		if ( ! is_string( $slug ) || ! is_string( $original_slug ) || '' === $original_slug || $slug === $original_slug || ! is_string( $post_type ) ) {
			return $slug;
		}

		if ( ! IndexTable::is_ready() || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return $slug;
		}

		$post_id     = (int) $post_id;
		$post_parent = (int) $post_parent;
		$edition     = self::edition_for( $post_id );

		if ( ! self::is_taken( $original_slug, $post_id, $post_type, $post_parent, $edition ) && ! self::is_unusable( $original_slug, $post_id, $post_type, $post_parent ) ) {
			return $original_slug;
		}

		$suffix = 2;

		do {
			$alternative = _truncate_post_slug( $original_slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . "-$suffix";
			++$suffix;
		} while ( self::is_taken( $alternative, $post_id, $post_type, $post_parent, $edition ) );

		return $alternative;
	}

	/**
	 * The edition a post is in, or the one a new post gets.
	 *
	 * @param int $post_id Post ID, 0 for a new post.
	 * @return string
	 */
	public static function edition_for( int $post_id ): string {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( $post instanceof WP_Post ) {
			$edition = ( new EditionTerms() )->edition_of( ContentObjects::from_post( $post ) );

			if ( null !== $edition ) {
				return $edition;
			}
		}

		return EditionContext::for_new_object( new EditionRegistry() );
	}

	/**
	 * Whether another post of an edition uses a slug where a post would have
	 * it there, whatever edition the post is in now: another one of its type
	 * and parent, for templates and template parts of its theme.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $slug    Slug.
	 * @param string  $edition Edition ID.
	 * @return bool
	 */
	public static function is_used( WP_Post $post, string $slug, string $edition ): bool {
		return TranslatableTypes::has_fixed_slug( $post->post_type )
			? self::is_taken_in_theme( $slug, $post->ID, $post->post_type, self::theme_of( $post->ID ), $edition )
			: self::is_taken( $slug, $post->ID, $post->post_type, (int) $post->post_parent, $edition );
	}

	/**
	 * Whether another post of the edition, or an attachment for hierarchical
	 * types, already uses a slug, by WordPress's rules.
	 *
	 * @param string $slug        Slug.
	 * @param int    $post_id     Post ID to leave out.
	 * @param string $post_type   Post type.
	 * @param int    $post_parent Parent post ID.
	 * @param string $edition     Edition ID.
	 * @return bool
	 */
	private static function is_taken( string $slug, int $post_id, string $post_type, int $post_parent, string $edition ): bool {
		global $wpdb;

		$table   = ( new IndexTable() )->name();
		$is_main = ( new EditionRegistry() )->main()->id === $edition ? 1 : 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress's own uniqueness check, limited to one edition.
		if ( is_post_type_hierarchical( $post_type ) ) {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.post_name FROM %i AS p
					LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
					WHERE p.post_name = %s AND p.post_type IN ( %s, 'attachment' ) AND p.ID != %d AND p.post_parent = %d
					AND ( p.post_type = 'attachment' OR ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) ) LIMIT 1",
					$wpdb->posts,
					$table,
					$slug,
					$post_type,
					$post_id,
					$post_parent,
					$edition,
					$is_main
				)
			);
		} else {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.post_name FROM %i AS p
					LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
					WHERE p.post_name = %s AND p.post_type = %s AND p.ID != %d
					AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) ) LIMIT 1",
					$wpdb->posts,
					$table,
					$slug,
					$post_type,
					$post_id,
					$edition,
					$is_main
				)
			);
		}//end if
		// phpcs:enable

		return null !== $found;
	}

	/**
	 * The theme a template belongs to, as WordPress decides it for slugs:
	 * its `wp_theme` term, else the active theme.
	 *
	 * @param int $post_id Post ID, 0 for a new post.
	 * @return string
	 */
	public static function theme_of( int $post_id ): string {
		$terms = $post_id > 0 ? get_the_terms( $post_id, 'wp_theme' ) : false;

		return is_array( $terms ) && isset( $terms[0] ) ? (string) $terms[0]->name : (string) get_stylesheet();
	}

	/**
	 * Whether another template of the type, theme and edition uses a slug.
	 *
	 * @param string $slug      Slug.
	 * @param int    $post_id   Post ID to leave out.
	 * @param string $post_type `wp_template` or `wp_template_part`.
	 * @param string $theme     Theme stylesheet.
	 * @param string $edition   Edition ID.
	 * @return bool
	 */
	private static function is_taken_in_theme( string $slug, int $post_id, string $post_type, string $theme, string $edition ): bool {
		global $wpdb;

		$is_main = ( new EditionRegistry() )->main()->id === $edition ? 1 : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress's own uniqueness check of template slugs per theme, limited to one edition.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM %i AS p
				INNER JOIN %i AS tr ON tr.object_id = p.ID
				INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'wp_theme'
				INNER JOIN %i AS t ON t.term_id = tt.term_id AND t.name = %s
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				WHERE p.post_name = %s AND p.post_type = %s AND p.ID != %d AND p.post_status NOT IN ( 'trash', 'auto-draft' )
				AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) ) LIMIT 1",
				$wpdb->posts,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$theme,
				( new IndexTable() )->name(),
				$slug,
				$post_type,
				$post_id,
				$edition,
				$is_main
			)
		);

		return null !== $found;
	}

	/**
	 * Whether WordPress refuses a slug for reasons other than another post
	 * using it: feed words, `embed`, page numbers, date archive numbers and
	 * the bad-slug filters, exactly as `wp_unique_post_slug()` checks them.
	 *
	 * @param string $slug        Slug.
	 * @param int    $post_id     Post ID.
	 * @param string $post_type   Post type.
	 * @param int    $post_parent Parent post ID.
	 * @return bool
	 */
	private static function is_unusable( string $slug, int $post_id, string $post_type, int $post_parent ): bool {
		global $wp_rewrite;

		$feeds = $wp_rewrite instanceof \WP_Rewrite && is_array( $wp_rewrite->feeds ) ? $wp_rewrite->feeds : array();

		if ( in_array( $slug, $feeds, true ) || 'embed' === $slug ) {
			return true;
		}

		if ( is_post_type_hierarchical( $post_type ) ) {
			$pagination = $wp_rewrite instanceof \WP_Rewrite ? (string) $wp_rewrite->pagination_base : 'page';

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, applied as wp_unique_post_slug() does.
			return 1 === preg_match( "@^($pagination)?\d+$@", $slug ) || (bool) apply_filters( 'wp_unique_post_slug_is_bad_hierarchical_slug', false, $slug, $post_type, $post_parent );
		}

		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( 'post' === $post_type && ( ! $post instanceof WP_Post || $post->post_name !== $slug ) && 1 === preg_match( '/^[0-9]+$/', $slug ) && (int) $slug > 0 ) {
			$parts = array_values( array_filter( explode( '/', (string) get_option( 'permalink_structure' ) ) ) );
			$index = array_search( '%postname%', $parts, true );

			if ( 0 === $index || ( $index && '%year%' === $parts[ $index - 1 ] && 13 > (int) $slug ) || ( $index && '%monthnum%' === $parts[ $index - 1 ] && 32 > (int) $slug ) ) {
				return true;
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, applied as wp_unique_post_slug() does.
		return (bool) apply_filters( 'wp_unique_post_slug_is_bad_flat_slug', false, $slug, $post_type );
	}
}
