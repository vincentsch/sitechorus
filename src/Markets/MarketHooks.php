<?php
/**
 * What market pages need from WordPress's own events.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Content\Counterparts;
use SiteChorus\Editions\Edition;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_Comment;
use WP_Post;
use WP_Term;

/**
 * Hooks of market pages:
 *
 * - a post that is published, withdrawn, deleted or gets another slug,
 *   parent or other terms, and a term that is made, changed or deleted,
 *   change what markets show, so the answers this request remembered are
 *   dropped: a page published on the spot is not missed by the ping, the
 *   link or the count that follows in the same request
 *   (`IndexTable::changed()` does the same when a post or term is linked,
 *   unlinked or moved to another language);
 * - a listing served in a market language loads what the market-page rule
 *   reads for all its posts at once (`MarketPages::prime()`), so linking
 *   each post asks the database nothing more; the posts and the terms a
 *   page finds are named to `MarketTerms`, which answers them together
 *   when the first of them is linked;
 * - the comment form of a market page names its market language, and a
 *   comment posted from it returns to the market address. Only a language
 *   that shows the post as a market page is accepted, and the address is
 *   built here, so only the site's own addresses come out.
 *
 * Sites without a market language return before any work.
 */
final class MarketHooks {

	/**
	 * Name of the comment form's field that carries the market language.
	 */
	public const COMMENT_FIELD = 'sitechorus_market';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'transition_post_status', array( self::class, 'status_changed' ), 1, 3 );
		add_action( 'post_updated', array( self::class, 'post_updated' ), 1, 3 );
		// After the deleted post left the index (`ContentHooks`).
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 20, 2 );
		add_action( 'set_object_terms', array( self::class, 'terms_set' ), 20, 6 );
		add_action( 'deleted_term_relationships', array( self::class, 'term_changed' ), 20, 0 );
		add_action( 'created_term', array( self::class, 'term_changed' ), 20, 0 );
		add_action( 'edited_term', array( self::class, 'term_changed' ), 20, 0 );
		add_action( 'delete_term', array( self::class, 'term_changed' ), 20, 0 );
		add_filter( 'the_posts', array( self::class, 'prime_listing' ), 10, 1 );
		add_filter( 'get_terms', array( self::class, 'note_terms' ), 10, 1 );
		add_action( 'comment_form', array( self::class, 'comment_field' ), 10, 0 );
		add_filter( 'comment_post_redirect', array( self::class, 'comment_return' ), 10, 2 );
	}

	/**
	 * A post got another status.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Status before.
	 * @param mixed $post       Post.
	 */
	public static function status_changed( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( $new_status !== $old_status && $post instanceof WP_Post ) {
			self::forget_answers( $post );
		}
	}

	/**
	 * A post was saved; only another slug or parent moves its address.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $after   The post as it is.
	 * @param mixed $before  The post as it was.
	 */
	public static function post_updated( mixed $post_id, mixed $after, mixed $before ): void {
		if ( $after instanceof WP_Post && $before instanceof WP_Post && ( $after->post_name !== $before->post_name || (int) $after->post_parent !== (int) $before->post_parent ) ) {
			self::forget_answers( $after );
		}
	}

	/**
	 * A post was deleted for good, which changes no status.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post as it was.
	 */
	public static function post_deleted( mixed $post_id, mixed $post = null ): void {
		if ( $post instanceof WP_Post ) {
			self::forget_answers( $post );
		}
	}

	/**
	 * A post got other terms, which changes what their archives list.
	 *
	 * @param mixed $object_id  Object ID.
	 * @param mixed $terms      Terms, as given.
	 * @param mixed $tt_ids     Term taxonomy IDs set.
	 * @param mixed $taxonomy   Taxonomy.
	 * @param mixed $append     Whether they were added to those before.
	 * @param mixed $old_tt_ids Term taxonomy IDs before.
	 */
	public static function terms_set( mixed $object_id, mixed $terms, mixed $tt_ids, mixed $taxonomy, mixed $append, mixed $old_tt_ids ): void {
		if ( ! is_array( $tt_ids ) || ! is_array( $old_tt_ids ) || array() !== array_diff( array_map( 'intval', $tt_ids ), array_map( 'intval', $old_tt_ids ) ) || ( ! $append && count( $tt_ids ) !== count( $old_tt_ids ) ) ) {
			self::term_changed();
		}
	}

	/**
	 * A term was made, changed or deleted, or posts left it.
	 */
	public static function term_changed(): void {
		if ( array() === MarketPages::markets( EditionUrls::current()->document() ) ) {
			return;
		}

		MarketTerms::forget();
		Counterparts::forget();
	}

	/**
	 * Drop what this request worked out about market pages and loaded for
	 * them, on a site that shows any.
	 *
	 * @param WP_Post $post The changed post.
	 */
	private static function forget_answers( WP_Post $post ): void {
		if ( 'revision' === $post->post_type || array() === MarketPages::markets( EditionUrls::current()->document() ) ) {
			return;
		}

		MarketPages::forget();
		MarketTerms::forget();
		Counterparts::forget();
	}

	/**
	 * Load what the rule reads for the posts of a listing in a market
	 * language, and name the posts whose terms the page may link.
	 *
	 * @param mixed $posts Posts found.
	 * @return mixed
	 */
	public static function prime_listing( mixed $posts ): mixed {
		if ( ! is_array( $posts ) || array() === $posts || ! RequestContext::is_front() || null === self::served_market() ) {
			return $posts;
		}

		$found = array_values( array_filter( $posts, static fn ( mixed $post ): bool => $post instanceof WP_Post ) );

		if ( count( $found ) > 1 ) {
			( new MarketPages() )->prime( $found );
		}

		MarketTerms::note_posts( $found );

		return $posts;
	}

	/**
	 * Name the terms a page of a market language finds, which it may link.
	 *
	 * @param mixed $terms Terms found, or whatever the query was asked for.
	 * @return mixed
	 */
	public static function note_terms( mixed $terms ): mixed {
		if ( is_array( $terms ) && reset( $terms ) instanceof WP_Term && RequestContext::is_front() && null !== self::served_market() ) {
			MarketTerms::note( $terms );
		}

		return $terms;
	}

	/**
	 * On a market page, the comment form carries its market language.
	 */
	public static function comment_field(): void {
		$market = self::served_market();
		$post   = get_queried_object();

		if ( null === $market || ! is_singular() || ! $post instanceof WP_Post || ! ( new MarketPages() )->is_shown( $post, $market ) ) {
			return;
		}

		printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( self::COMMENT_FIELD ), esc_attr( $market->id ) );
	}

	/**
	 * A comment posted from a market page returns to the market address.
	 *
	 * @param mixed $location Address WordPress returns to.
	 * @param mixed $comment  Comment.
	 * @return mixed
	 */
	public static function comment_return( mixed $location, mixed $comment ): mixed {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The comment form has no nonce; the value only names a language, checked below, and the address is built here.
		$id = isset( $_POST[ self::COMMENT_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::COMMENT_FIELD ] ) ) : '';

		if ( ! is_string( $location ) || '' === $id || ! $comment instanceof WP_Comment ) {
			return $location;
		}

		$urls     = EditionUrls::current();
		$document = $urls->document();
		$market   = $document->find( $id );
		$post     = get_post( (int) $comment->comment_post_ID );

		if ( null === $market || ! $post instanceof WP_Post || ! MarketPages::uses_market_pages( $market, $document ) || ! ( new MarketPages() )->is_shown( $post, $market ) ) {
			return $location;
		}

		$own = (string) get_permalink( $post );

		return '' !== $own && str_starts_with( $location, $own ) ? $urls->post_in( $post, $market ) . substr( $location, strlen( $own ) ) : $location;
	}

	/**
	 * The request's language when it shows market pages, else null.
	 *
	 * @return Edition|null
	 */
	private static function served_market(): ?Edition {
		$current = CurrentRequest::edition();

		return MarketPages::uses_market_pages( $current, EditionUrls::current()->document() ) ? $current : null;
	}
}
