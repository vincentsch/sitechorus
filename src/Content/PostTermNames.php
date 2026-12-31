<?php
/**
 * Terms given to a post by name while it is saved.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionContext;
use WP_Post;

/**
 * `wp_insert_post()` and `wp_update_post()` take the terms of a taxonomy
 * without a hierarchy, such as tags, as names (`tags_input`, `tax_input`):
 * an existing term of that name is used, else one is made. This enters the
 * post (`PostTerms`) while WordPress does that, so the names mean terms the
 * post already has, or else terms of its own language.
 *
 * `wp_insert_post_data`, the last step before the post is written, says
 * which taxonomies get names. For each of them the post is entered when
 * `wp_set_object_terms()` starts, which first reads the terms the post has
 * (`wp_get_object_terms_args`), and left when it has set them
 * (`set_object_terms`), before other code hears of it.
 *
 * WordPress can also stop halfway without a word. When a term is refused,
 * `set_object_terms` never comes; the post is left when its cache is cleaned
 * after its terms (`clean_post_cache`). When the write fails or the page
 * template is gone, `transition_post_status`, which ends a save, never
 * comes. So a save is known by how deep in WordPress's hooks it runs, and
 * one that was cut off ends as soon as a hook here runs less deep, or
 * another save starts as deep. What a callback does during a save, such as
 * saving another post or cleaning a cache, runs deeper and changes nothing.
 * An end can come late, so it only ever ends the save's own entry.
 *
 * One case has no end: an exception thrown while terms are set and caught
 * outside the save leaves the post entered until an enclosing
 * `EditionContext::creating_in()` or the process ends.
 *
 * A post that exists has its language. A new one has it only when the code
 * or the request that makes it names it (`PostTerms::edition_for_new()`). A new
 * post that merely falls back to the main language keeps WordPress's
 * lookup, because importers and code written for Polylang set the language
 * after inserting the post. A new post is recognized by its title, so when
 * another filter changes the title after this class saw it, WordPress's
 * lookup stays too.
 *
 * `wp_set_post_terms()` called on its own works as in WordPress, for the
 * same reason.
 *
 * @phpstan-type Save array{depth:int,post:int,title:string,taxonomies:list<string>,edition:string|null,entry:int}
 */
final class PostTermNames {

	/**
	 * Saves that give names, innermost last: how deep in WordPress's hooks
	 * each runs, its post (0 and the title until a new one has an ID), the
	 * taxonomies and what ends the entry of the one being set (else 0).
	 *
	 * @var list<Save>
	 */
	private static array $saves = array();

	/**
	 * The post whose form is being saved, its language and what ends its
	 * entry, or null.
	 *
	 * @var array{post:int,edition:string,entry:int}|null
	 */
	private static ?array $form = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_insert_post_data', array( self::class, 'start' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_get_object_terms_args', array( self::class, 'enter' ), PHP_INT_MAX, 3 );
		add_action( 'set_object_terms', array( self::class, 'leave' ), PHP_INT_MIN, 0 );
		add_action( 'clean_post_cache', array( self::class, 'leave' ), PHP_INT_MIN, 0 );
		add_action( 'transition_post_status', array( self::class, 'end' ), PHP_INT_MIN, 0 );
	}

	/**
	 * A post's terms are about to be read from a form and saved. WordPress
	 * looks the typed names up before it saves the post, so the screens that
	 * know the post say so here (`Editor\PostTermBoxes`).
	 *
	 * @param WP_Post     $post    Post.
	 * @param string|null $edition The language of its terms, which quick edit may be about to change. Null when nothing limits them.
	 */
	public static function expect( WP_Post $post, ?string $edition ): void {
		self::$form = null === $edition ? null : array(
			'post'    => $post->ID,
			'edition' => $edition,
			'entry'   => PostTerms::enter( $post->ID, PostTerms::taxonomies( $post->post_type ), $edition ),
		);
	}

	/**
	 * A post is about to be written: remember it when it is given names of
	 * terms and its language is known.
	 *
	 * @param mixed $data        Post data to write.
	 * @param mixed $postarr     Arguments of the save, sanitized.
	 * @param mixed $unsanitized Arguments of the save, as given.
	 * @param mixed $update      Whether the post exists.
	 * @return mixed The data, unchanged.
	 */
	public static function start( mixed $data, mixed $postarr = array(), mixed $unsanitized = array(), mixed $update = false ): mixed {
		self::end();

		$post    = true === $update && is_array( $postarr ) ? get_post( (int) ( $postarr['ID'] ?? 0 ) ) : null;
		$edition = null;

		if ( null !== self::$form && $post instanceof WP_Post && $post->ID === self::$form['post'] ) {
			EditionContext::drop_creating( self::$form['entry'] );
			$edition    = self::$form['edition'];
			self::$form = null;
		}

		$type       = is_array( $data ) && is_string( $data['post_type'] ?? null ) ? $data['post_type'] : '';
		$taxonomies = is_array( $postarr ) ? self::named( $postarr, PostTerms::taxonomies( $type ) ) : array();

		if ( array() === $taxonomies || ! PostTerms::applies_to( $type ) ) {
			return $data;
		}

		$edition ??= $post instanceof WP_Post ? PostTerms::edition_for( $post ) : PostTerms::edition_for_new( $type );

		// A post that exists keeps the terms it has also when its language must not be told.
		if ( null !== $edition || $post instanceof WP_Post ) {
			self::$saves[] = array(
				'depth'      => self::depth(),
				'post'       => $post instanceof WP_Post ? $post->ID : 0,
				'title'      => is_array( $data ) && is_string( $data['post_title'] ?? null ) ? wp_unslash( $data['post_title'] ) : '',
				'taxonomies' => $taxonomies,
				'edition'    => $edition,
				'entry'      => 0,
			);
		}

		return $data;
	}

	/**
	 * `wp_set_object_terms()` reads the terms a post has before it sets new
	 * ones: enter the post when that is the save at hand setting names.
	 *
	 * @param mixed $args       Arguments of the query.
	 * @param mixed $object_ids Object IDs.
	 * @param mixed $taxonomies Taxonomies.
	 * @return mixed The arguments, unchanged.
	 */
	public static function enter( mixed $args, mixed $object_ids = array(), mixed $taxonomies = array() ): mixed {
		if ( array() === self::$saves ) {
			return $args;
		}

		self::end( self::depth() + 1 );

		$last     = array_key_last( self::$saves );
		$post_id  = is_array( $object_ids ) && 1 === count( $object_ids ) ? (int) reset( $object_ids ) : 0;
		$taxonomy = is_array( $taxonomies ) && 1 === count( $taxonomies ) ? reset( $taxonomies ) : '';

		if ( null === $last || $post_id < 1 || ! is_array( $args ) || 'tt_ids' !== ( $args['fields'] ?? '' ) || 'none' !== ( $args['orderby'] ?? '' ) ) {
			return $args;
		}

		$save = self::$saves[ $last ];

		if ( self::depth() !== $save['depth'] || ! in_array( $taxonomy, $save['taxonomies'], true ) || ! self::saves( $save, $post_id ) ) {
			return $args;
		}

		EditionContext::drop_creating( $save['entry'] );
		self::$saves[ $last ]['post']  = $post_id;
		self::$saves[ $last ]['entry'] = PostTerms::enter( $post_id, array( $taxonomy ), $save['edition'] );

		return $args;
	}

	/**
	 * Terms were set, or the save went on without them: leave the post.
	 */
	public static function leave(): void {
		$last = array_key_last( self::$saves );

		if ( null !== $last && self::depth() === self::$saves[ $last ]['depth'] ) {
			EditionContext::drop_creating( self::$saves[ $last ]['entry'] );
			self::$saves[ $last ]['entry'] = 0;
		}
	}

	/**
	 * Saves that run as deep as this in WordPress's hooks, or deeper, are
	 * over: the post was written and has its terms, or another save starts
	 * where the last one did not get that far.
	 *
	 * @param int|null $depth How deep, null for the current hook.
	 */
	public static function end( ?int $depth = null ): void {
		$depth ??= self::depth();

		while ( array() !== self::$saves && self::$saves[ array_key_last( self::$saves ) ]['depth'] >= $depth ) {
			$save = array_pop( self::$saves );
			EditionContext::drop_creating( $save['entry'] );
		}
	}

	/**
	 * How deep in WordPress's hooks the current one runs.
	 *
	 * @return int
	 */
	private static function depth(): int {
		$running = $GLOBALS['wp_current_filter'] ?? null;

		return is_array( $running ) ? count( $running ) : 0;
	}

	/**
	 * Whether a save is the one of a post. A new post has no ID until its
	 * first terms are set, so it is known by its title.
	 *
	 * @param array $save    Save.
	 * @phpstan-param Save $save
	 * @param int   $post_id Post ID.
	 * @return bool
	 */
	private static function saves( array $save, int $post_id ): bool {
		return 0 === $save['post'] ? get_post_field( 'post_title', $post_id, 'raw' ) === $save['title'] : $post_id === $save['post'];
	}

	/**
	 * The taxonomies a save gives names of terms for.
	 *
	 * @param array<mixed> $postarr    Arguments of the save.
	 * @param string[]     $taxonomies The post's translatable taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @return list<string>
	 */
	private static function named( array $postarr, array $taxonomies ): array {
		$input = is_array( $postarr['tax_input'] ?? null ) ? $postarr['tax_input'] : array();
		$named = array();

		foreach ( $taxonomies as $taxonomy ) {
			$terms = array_merge( 'post_tag' === $taxonomy ? (array) ( $postarr['tags_input'] ?? array() ) : array(), (array) ( $input[ $taxonomy ] ?? array() ) );

			if ( ! is_taxonomy_hierarchical( $taxonomy ) && array() !== array_filter( $terms, static fn ( mixed $term ): bool => is_string( $term ) && '' !== trim( $term ) ) ) {
				$named[] = $taxonomy;
			}
		}

		return $named;
	}
}
