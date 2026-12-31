<?php
/**
 * The terms WordPress offers for one post, and gives it by name.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Query\QueryFilter;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Term;

/**
 * A post carries terms of its own language, a market's post terms of
 * exactly that market's language (`PostCopier`). WordPress lists terms, and
 * looks them up by name, without knowing for which post. So whoever does
 * know enters the post for that long: an editor's request that names it
 * (`CoreRest\PostTermRequests`), the classic screens (`Editor\PostTermBoxes`)
 * and saving names of terms for a post (`PostTermNames`). The entered post is
 * part of `EditionContext`'s entry, so both always end together. While a
 * post is entered, for the taxonomies it was entered for:
 *
 * - lists of terms have the post's language only. Lists of a hierarchical
 *   taxonomy also have the terms the post has in another language, so that
 *   one can be seen and removed, and the parents without which a term
 *   would be missing from the tree. Editors show a post's tags without
 *   asking for a list, so lists of tags do not repeat them: a tag removed
 *   and typed again is then the one in the post's language;
 * - a term looked up by name or slug is one the post already has, so
 *   saving never swaps it, or else one in the post's language. The first
 *   holds whether or not the current user may see that term's language;
 * - new terms, and other new objects, get the post's language.
 *
 * Terms looked up by ID, the terms of given objects, the hierarchy
 * WordPress stores and queries that name a language stay as they are. So
 * does everything on a site with one language, and for a post in a hidden
 * language the current user may not see everything but the terms it has.
 */
final class PostTerms {

	/**
	 * Alias of the index table in limited term queries.
	 */
	private const ALIAS = 'sitechorus_pt';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'terms_clauses', array( self::class, 'limit' ), 20, 3 );
	}

	/**
	 * Whether posts of a type have terms of their own language: the type is
	 * translatable and the site has a second language.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function applies_to( string $post_type ): bool {
		return ( new TranslatableTypes() )->is_post_type( $post_type ) && count( EditionUrls::current()->document()->ids() ) > 1 && IndexTable::is_ready();
	}

	/**
	 * The language a post's terms are in, or null when WordPress keeps
	 * offering every term: its type is not translatable, the site has one
	 * language, or the current user may not see the post's language.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null
	 */
	public static function edition_for( WP_Post $post ): ?string {
		return self::applies_to( $post->post_type ) ? self::visible( ( new ObjectEditions() )->of_post( $post ) ) : null;
	}

	/**
	 * The same for a post that is about to be made: null also when nothing
	 * names its language yet, so it only falls back to the main language.
	 *
	 * @param string $post_type Its type.
	 * @return string|null
	 */
	public static function edition_for_new( string $post_type ): ?string {
		return self::applies_to( $post_type ) ? self::visible( EditionContext::named( new EditionRegistry() ) ) : null;
	}

	/**
	 * The translatable taxonomies of a post type.
	 *
	 * @param string $post_type Post type.
	 * @return list<string>
	 */
	public static function taxonomies( string $post_type ): array {
		return array_values( array_intersect( ( new TranslatableTypes() )->taxonomies(), get_object_taxonomies( $post_type ) ) );
	}

	/**
	 * Enter a post until `EditionContext::leave_creating()`.
	 *
	 * @param int         $post_id    Post ID, 0 for a post that is about to be made.
	 * @param string[]    $taxonomies The taxonomies whose terms are meant.
	 * @phpstan-param list<string> $taxonomies
	 * @param string|null $edition    The language of its terms, null when only the terms it has matter.
	 * @return int What leave_creating() needs.
	 */
	public static function enter( int $post_id, array $taxonomies, ?string $edition ): int {
		// A term that could not be made earlier has nothing to do with this post.
		TermMutationScope::end();

		return EditionContext::enter_creating( $edition, new EnteredPost( $post_id, $taxonomies, $edition ) );
	}

	/**
	 * Limit a term query to what the innermost entered post is offered.
	 *
	 * @param mixed $clauses    Query clauses.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Query arguments.
	 * @return mixed
	 */
	public static function limit( mixed $clauses, mixed $taxonomies, mixed $args ): mixed {
		$entry = is_array( $clauses ) && is_array( $args ) && is_array( $taxonomies ) ? self::entered_for( $taxonomies, $args ) : null;

		if ( null === $entry ) {
			return $clauses;
		}

		$given = self::assigned_by_name( $taxonomies, $args );

		if ( array() !== $given ) {
			$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . self::one_of( $given );

			return $clauses;
		}

		if ( null === $entry->edition ) {
			return $clauses;
		}

		$also  = self::is_lookup( $args ) ? array() : self::also_listed( $entry->id, $entry->edition, (string) reset( $taxonomies ), $args );
		$alias = self::ALIAS;
		$table = esc_sql( ( new IndexTable() )->name() );
		$own   = (string) ( new EditionSelection( array( $entry->edition ) ) )->condition( "{$alias}.edition", EditionUrls::current()->document() );

		$clauses['join']  = ( $clauses['join'] ?? '' ) . " LEFT JOIN `{$table}` AS {$alias} ON ({$alias}.object_type = 'term' AND {$alias}.object_id = t.term_id)";
		$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . ( array() === $also ? $own : "({$own} OR " . self::one_of( $also ) . ')' );

		return $clauses;
	}

	/**
	 * The terms the entered post already has under the name a lookup asks
	 * for, or the slug of the name: those in its own language when there are
	 * any. Such a lookup means them, so `QueryFilter` leaves it alone.
	 *
	 * @param mixed        $taxonomies Taxonomies.
	 * @param array<mixed> $args       Term query arguments.
	 * @return list<int> Term IDs, none when no post is entered or the query is no such lookup.
	 */
	public static function assigned_by_name( mixed $taxonomies, array $args ): array {
		$entry = is_array( $taxonomies ) && self::is_lookup( $args ) ? self::entered_for( $taxonomies, $args ) : null;

		// WordPress turns both into lists. It asks for one at a time when it saves a post.
		$names = array_filter( (array) ( $args['name'] ?? array() ), 'is_string' );
		$slugs = array_filter( (array) ( $args['slug'] ?? array() ), 'is_string' );

		if ( null === $entry || count( $names ) + count( $slugs ) !== 1 ) {
			return array();
		}

		$taxonomy = (string) reset( $taxonomies );
		$name     = array() === $names ? '' : mb_strtolower( stripslashes( (string) sanitize_term_field( 'name', reset( $names ), 0, $taxonomy, 'db' ) ) );
		$slug     = array() === $slugs ? '' : reset( $slugs );
		$own      = array();
		$others   = array();

		foreach ( self::assigned( $entry->id, $taxonomy ) as $term ) {
			if ( '' === $slug ? mb_strtolower( $term->name ) !== $name : sanitize_title( $term->name ) !== $slug ) {
				continue;
			}

			if ( null !== $entry->edition && ( new ObjectEditions() )->of_term( $term ) === $entry->edition ) {
				$own[] = $term->term_id;
			} else {
				$others[] = $term->term_id;
			}
		}

		return array() === $own ? $others : $own;
	}

	/**
	 * The entered post, when a query is one of the lists and lookups it limits.
	 *
	 * @param array<mixed> $taxonomies Taxonomies.
	 * @param array<mixed> $args       Term query arguments.
	 * @return EnteredPost|null
	 */
	private static function entered_for( array $taxonomies, array $args ): ?EnteredPost {
		$entry = EditionContext::creating_for();

		if ( ! $entry instanceof EnteredPost || 1 !== count( $taxonomies ) || ! in_array( reset( $taxonomies ), $entry->taxonomies, true ) ) {
			return null;
		}

		// A term being saved checks its name and slug in its own edition.
		return self::is_other_query( $args ) || TermMutationScope::covers( $taxonomies, $args ) ? null : $entry;
	}

	/**
	 * Whether a query looks terms up by name or slug.
	 *
	 * @param array<mixed> $args Term query arguments.
	 * @return bool
	 */
	private static function is_lookup( array $args ): bool {
		return ! empty( $args['name'] ) || ! empty( $args['slug'] );
	}

	/**
	 * Whether a query is none of the lists and lookups a post limits.
	 *
	 * @param array<mixed> $args Term query arguments.
	 * @return bool
	 */
	private static function is_other_query( array $args ): bool {
		return ! empty( $args['object_ids'] )
			|| ! empty( $args['include'] )
			|| ! empty( $args['term_taxonomy_id'] )
			// The hierarchy of the whole taxonomy, which WordPress stores in an option.
			|| 'id=>parent' === ( $args['fields'] ?? '' )
			|| null !== QueryFilter::term_editions( $args );
	}

	/**
	 * The terms a list of a hierarchical taxonomy has next to those in the
	 * post's language: the ones the post has, and the parents that keep
	 * them and the language's own terms in the tree.
	 *
	 * @param int          $post_id  Post ID, 0 for a post that is about to be made.
	 * @param string       $edition  Its language.
	 * @param string       $taxonomy Taxonomy.
	 * @param array<mixed> $args     Term query arguments.
	 * @return list<int> Term IDs.
	 */
	private static function also_listed( int $post_id, string $edition, string $taxonomy, array $args ): array {
		if ( ! is_taxonomy_hierarchical( $taxonomy ) ) {
			return array();
		}

		$listed  = array_map( static fn ( WP_Term $term ): int => $term->term_id, self::assigned( $post_id, $taxonomy ) );
		$parents = array();

		// The most used terms are no tree.
		foreach ( 'count' === ( $args['orderby'] ?? '' ) ? array() : _get_term_hierarchy( $taxonomy ) as $parent => $children ) {
			foreach ( (array) $children as $child ) {
				$parents[ (int) $child ] = (int) $parent;
			}
		}

		if ( array() === $parents ) {
			return $listed;
		}

		$own = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'edition'    => $edition,
				'fields'     => 'ids',
				'hide_empty' => false,
			)
		);

		foreach ( array_merge( $listed, is_array( $own ) ? array_map( 'intval', $own ) : array() ) as $id ) {
			while ( isset( $parents[ $id ] ) ) {
				$parent = $parents[ $id ];
				unset( $parents[ $id ] );
				$listed[] = $parent;
				$id       = $parent;
			}
		}

		return array_values( array_unique( $listed ) );
	}

	/**
	 * The terms a post has.
	 *
	 * @param int    $post_id  Post ID, 0 for a post that is about to be made.
	 * @param string $taxonomy Taxonomy.
	 * @return list<WP_Term>
	 */
	private static function assigned( int $post_id, string $taxonomy ): array {
		$terms = $post_id > 0 ? get_the_terms( $post_id, $taxonomy ) : array();

		return is_array( $terms ) ? array_values( $terms ) : array();
	}

	/**
	 * The SQL condition for some terms.
	 *
	 * @param int[] $ids Term IDs.
	 * @phpstan-param non-empty-list<int> $ids
	 * @return string
	 */
	private static function one_of( array $ids ): string {
		return 't.term_id IN (' . implode( ', ', $ids ) . ')';
	}

	/**
	 * A language when the current user may see it, else null.
	 *
	 * @param string|null $edition Edition ID.
	 * @return string|null
	 */
	private static function visible( ?string $edition ): ?string {
		$found = null === $edition ? null : EditionUrls::current()->document()->find( $edition );

		return null !== $found && ( $found->is_live() || ! RequestContext::hides_hidden_editions() ) ? $edition : null;
	}
}
