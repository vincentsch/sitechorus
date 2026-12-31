<?php
/**
 * Keeps editions, groups and the index in step with WordPress.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use WP_Post;
use WP_Term;

/**
 * New posts and terms get an edition, saved objects keep their index row,
 * and permanently deleted objects leave their group and lose their edition
 * relationship and index row, and posts that named a deleted post as their
 * equivalent forget it. Trashed posts stay in their group.
 */
final class ContentHooks {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_insert_post', array( self::class, 'post_saved' ), 10, 2 );
		add_action( 'created_term', array( self::class, 'term_created' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'post_deleting' ), 10, 1 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 2 );
		add_action( 'pre_delete_term', array( self::class, 'term_deleting' ), 10, 2 );
		add_action( 'delete_term', array( self::class, 'term_deleted' ), 10, 3 );
	}

	/**
	 * A post was created or updated.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function post_saved( int $post_id, WP_Post $post ): void {
		self::object_saved( ContentObjects::from_post( $post ) );
	}

	/**
	 * A term was created.
	 *
	 * @param int    $term_id          Term ID.
	 * @param int    $term_taxonomy_id Term taxonomy ID.
	 * @param string $taxonomy         Taxonomy.
	 */
	public static function term_created( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		if ( in_array( $taxonomy, array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ), true ) ) {
			return;
		}

		$term = get_term( $term_id, $taxonomy );

		if ( $term instanceof WP_Term ) {
			self::object_saved( ContentObjects::from_term( $term ) );
		}
	}

	/**
	 * A post is about to be deleted permanently: it leaves its group while
	 * its meta still exists.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function post_deleting( int $post_id ): void {
		if ( '' !== (string) get_post_meta( $post_id, GroupMeta::GROUP, true ) ) {
			self::leave_group( ObjectRef::post( $post_id ) );
		}
	}

	/**
	 * A post was deleted permanently: it leaves the index, and the posts
	 * that named it as their equivalent forget it. Revisions are never
	 * named, and WordPress deletes many of them.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    The post as it was.
	 */
	public static function post_deleted( int $post_id, ?WP_Post $post = null ): void {
		( new EditionTerms() )->forget_post( $post_id );
		( new Index() )->remove( ObjectRef::post( $post_id ) );

		if ( 'revision' !== $post?->post_type ) {
			Equivalents::forget_post( $post_id );
		}
	}

	/**
	 * A term is about to be deleted: it leaves its group while its meta still exists.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function term_deleting( int $term_id, string $taxonomy ): void {
		if ( in_array( $taxonomy, array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ), true ) ) {
			return;
		}

		if ( '' !== (string) get_term_meta( $term_id, GroupMeta::GROUP, true ) ) {
			self::leave_group( ObjectRef::term( $term_id ) );
		}
	}

	/**
	 * A term was deleted. WordPress removes the relationships where the term
	 * is the term, but not the one where it is the object, so SiteChorus does.
	 *
	 * @param int    $term_id          Term ID.
	 * @param int    $term_taxonomy_id Term taxonomy ID.
	 * @param string $taxonomy         Taxonomy.
	 */
	public static function term_deleted( int $term_id, int $term_taxonomy_id, string $taxonomy ): void {
		if ( in_array( $taxonomy, array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ), true ) ) {
			return;
		}

		( new EditionTerms() )->forget_term( $term_taxonomy_id );
		( new Index() )->remove( ObjectRef::term( $term_id ) );
	}

	/**
	 * Give a translatable object its edition when it has none, and refresh its index row.
	 *
	 * @param ContentObject $item Object.
	 */
	private static function object_saved( ContentObject $item ): void {
		$types = new TranslatableTypes();

		if ( ! $types->includes( $item ) ) {
			return;
		}

		$terms = new EditionTerms();
		$index = new Index( null, $terms, $types );

		if ( null === $terms->edition_of( $item ) ) {
			$registry = new EditionRegistry();
			$edition  = $registry->get( EditionContext::for_new_object( $registry ) );
			$terms->set( $item, $edition );
		}

		$index->sync( $item );
	}

	/**
	 * Take a deleted object out of its group.
	 *
	 * @param ObjectRef $ref Object.
	 */
	private static function leave_group( ObjectRef $ref ): void {
		$members = new Members();
		$item    = $members->objects()->find( $ref );

		if ( null !== $item ) {
			( new TranslationGroups( null, $members ) )->leave( Actor::system(), $members->of( $item ) );
		}
	}
}
