<?php
/**
 * The default category WordPress gives a post, in the post's language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

/**
 * WordPress puts a post without a category into the site's default one,
 * whatever language the post is in. Nobody chose it, so it gives way: when
 * the post changes its language, to the default category's version there or
 * to a category the post has in that language; and later, as soon as the
 * post gets a category of its own language. Until then it stays, because
 * WordPress wants every post to have one. Other categories are never
 * touched, nor is the default one when it is all a person adds.
 */
final class DefaultCategory {

	/**
	 * Register the hook.
	 */
	public static function register_hooks(): void {
		add_action( 'set_object_terms', array( self::class, 'terms_set' ), 5, 6 );
	}

	/**
	 * A post got categories: with one of its own language among the new
	 * ones, the default category of another language goes.
	 *
	 * @param int    $object_id  Post.
	 * @param mixed  $terms      Terms as they were given.
	 * @param int[]  $tt_ids     Term taxonomy IDs of the given terms.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether they were added to the ones it had.
	 * @param int[]  $old_tt_ids Term taxonomy IDs it had before.
	 */
	public static function terms_set( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		if ( 'category' !== $taxonomy ) {
			return;
		}

		$added = array_diff( array_map( 'intval', (array) $tt_ids ), array_map( 'intval', (array) $old_tt_ids ) );

		if ( array() !== $added ) {
			self::give_way( ObjectRef::post( (int) $object_id ), $added );
		}
	}

	/**
	 * A post changed its language.
	 *
	 * @param ObjectRef $post Post or term; a term is left alone.
	 */
	public static function language_changed( ObjectRef $post ): void {
		if ( $post->is_post() ) {
			self::give_way( $post, null );
		}
	}

	/**
	 * Take the default category of other languages off a post that has a
	 * category of its own language.
	 *
	 * @param ObjectRef  $ref   Post.
	 * @param int[]|null $added Term taxonomy IDs the post just got: one of its own language must be among them. Null when its language changed: any category of its own language counts, and without one it gets the default category's version there.
	 */
	private static function give_way( ObjectRef $ref, ?array $added ): void {
		$members = new Members();
		$types   = new TranslatableTypes();
		$default = $members->objects()->find( ObjectRef::term( max( 0, (int) get_option( 'default_category' ) ) ) );
		$post    = $members->objects()->find( $ref );
		$has     = null === $post ? array() : wp_get_object_terms( $ref->id, 'category', array( 'fields' => 'ids' ) );

		if ( null === $post || null === $default || ! is_array( $has ) || array() === $has || ! $types->includes( $default ) || ! $types->includes( $post ) ) {
			return;
		}

		$has      = array_map( 'intval', $has );
		$edition  = $members->edition_of( $post );
		$default  = $members->of( $default );
		$versions = array( $default->ref->id => $default->edition );

		foreach ( $members->group_of( $default ) as $version ) {
			$versions[ $version->ref->id ] = $version->edition;
		}

		$foreign = array_filter( $has, static fn ( int $id ): bool => isset( $versions[ $id ] ) && $versions[ $id ] !== $edition );

		if ( array() === $foreign ) {
			return;
		}

		$own = array();

		foreach ( array_diff( $has, $foreign ) as $id ) {
			$term = $members->objects()->find( ObjectRef::term( $id ) );

			if ( null !== $term && $members->edition_of( $term ) === $edition && ( null === $added || in_array( $term->relationship_id(), $added, true ) ) ) {
				$own[] = $id;
			}
		}

		if ( array() === $own && null === $added ) {
			$version = array_search( $edition, $versions, true );
			$own     = false === $version ? array() : wp_set_object_terms( $ref->id, array( $version ), 'category', true );
		}

		if ( is_array( $own ) && array() !== $own ) {
			wp_remove_object_terms( $ref->id, array_values( $foreign ), 'category' );
		}
	}
}
