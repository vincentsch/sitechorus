<?php
/**
 * Term names and slugs that are unique per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Storage\IndexTable;
use WP_Term;

/**
 * Terms of the same taxonomy (and parent) may share a name and a slug when
 * they are in different editions. WordPress refuses a duplicate name in
 * `wp_insert_term()` and a duplicate slug in `wp_update_term()` before any
 * slug filter runs, through ordinary term lookups. So a short-lived scope
 * opens just before those checks:
 *
 * - on `pre_insert_term`, with the edition the new term will get
 *   (`EditionContext`), and on `wp_update_term_parent`, with the term's own
 *   edition;
 * - while it is open, lookups in its taxonomy of the name or the slug being
 *   saved, and the list of siblings WordPress compares names with
 *   (`terms_clauses`, which `get_terms()`, `term_exists()` and
 *   `get_term_by()` all use) see only terms of that edition, and
 *   `wp_unique_term_slug` and `wp_insert_term_duplicate_term_check` use the
 *   same edition;
 * - it ends when the term is saved (`saved_term`), at the next term
 *   mutation, when a post is entered (`PostTerms`), and at the end of the
 *   request. WordPress names no step for a term it refused, so until then a
 *   failed insert keeps it; that is why it covers nothing but the checks of
 *   that term. Every other term read stays unrestricted.
 *
 * The order of these steps in the pinned WordPress is recorded in the
 * architecture notes; an integration test fails when a core version moves a
 * check outside the scope.
 *
 * @phpstan-type Scope array{taxonomy:string,edition:string,term_id:int,name:string,slug:string,parent:int}
 */
final class TermMutationScope {

	/**
	 * Alias of the index table in narrowed lookups.
	 */
	private const ALIAS = 'sitechorus_tms';

	/**
	 * The open scope.
	 *
	 * @var Scope|null
	 */
	private static ?array $scope = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'pre_insert_term', array( self::class, 'start_insert' ), PHP_INT_MAX, 3 );
		add_filter( 'wp_update_term_parent', array( self::class, 'start_update' ), PHP_INT_MAX, 4 );
		add_action( 'saved_term', array( self::class, 'end' ), PHP_INT_MIN, 0 );
		add_action( 'shutdown', array( self::class, 'end' ), 10, 0 );
		add_filter( 'terms_clauses', array( self::class, 'limit_lookups' ), 20, 3 );
		add_filter( 'wp_unique_term_slug', array( self::class, 'unique_slug' ), 10, 3 );
		add_filter( 'wp_insert_term_duplicate_term_check', array( self::class, 'duplicate_check' ), 10, 3 );
	}

	/**
	 * A term is about to be inserted: open the scope with the edition it will get.
	 *
	 * @param mixed $term     Term name, or an error.
	 * @param mixed $taxonomy Taxonomy.
	 * @param mixed $args     Arguments passed to `wp_insert_term()`.
	 * @return mixed
	 */
	public static function start_insert( mixed $term, mixed $taxonomy = '', mixed $args = array() ): mixed {
		self::end();

		if ( is_string( $term ) && is_string( $taxonomy ) && IndexTable::is_ready() && ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			$args = is_array( $args ) || is_string( $args ) ? wp_parse_args( $args ) : array();

			// The name and the slug WordPress looks up: cleaned, and the slug made from the name when none is given.
			$name = wp_unslash( (string) sanitize_term_field( 'name', $term, 0, $taxonomy, 'db' ) );
			$slug = is_string( $args['slug'] ?? null ) ? (string) sanitize_term_field( 'slug', $args['slug'], 0, $taxonomy, 'db' ) : '';

			self::$scope = array(
				'taxonomy' => $taxonomy,
				'edition'  => EditionContext::for_new_object( new EditionRegistry() ),
				'term_id'  => 0,
				'name'     => $name,
				'slug'     => sanitize_title( '' === $slug ? $name : $slug ),
				'parent'   => is_numeric( $args['parent'] ?? null ) ? (int) $args['parent'] : 0,
			);
		}

		return $term;
	}

	/**
	 * A term is about to be updated: open the scope with its own edition.
	 *
	 * @param mixed $parent_id Parent term ID.
	 * @param mixed $term_id   Term ID.
	 * @param mixed $taxonomy  Taxonomy.
	 * @param mixed $args      The term as it is about to be saved.
	 * @return mixed
	 */
	public static function start_update( mixed $parent_id, mixed $term_id = 0, mixed $taxonomy = '', mixed $args = array() ): mixed {
		self::end();

		if ( is_numeric( $term_id ) && is_string( $taxonomy ) && IndexTable::is_ready() && ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			self::$scope = array(
				'taxonomy' => $taxonomy,
				'edition'  => self::edition_of_term( (int) $term_id, $taxonomy ),
				'term_id'  => (int) $term_id,
				'name'     => is_array( $args ) && is_string( $args['name'] ?? null ) ? $args['name'] : '',
				'slug'     => is_array( $args ) && is_string( $args['slug'] ?? null ) ? sanitize_title( $args['slug'] ) : '',
				'parent'   => is_numeric( $parent_id ) ? (int) $parent_id : 0,
			);
		}

		return $parent_id;
	}

	/**
	 * Close the scope.
	 */
	public static function end(): void {
		self::$scope = null;
	}

	/**
	 * The open scope, or null.
	 *
	 * @return Scope|null
	 */
	public static function active(): ?array {
		return self::$scope;
	}

	/**
	 * Whether a term query is one of WordPress's checks of the term being
	 * saved: a lookup of its name or its slug, or the list of its siblings.
	 *
	 * @param mixed        $taxonomies Taxonomies.
	 * @param array<mixed> $args       Term query arguments.
	 * @return bool
	 */
	public static function covers( mixed $taxonomies, array $args ): bool {
		if ( null === self::$scope || ! is_array( $taxonomies ) || array( self::$scope['taxonomy'] ) !== array_values( $taxonomies ) ) {
			return false;
		}

		if ( ! empty( $args['object_ids'] ) || ! empty( $args['include'] ) || ! empty( $args['term_taxonomy_id'] ) ) {
			return false;
		}

		// WordPress turns both into lists.
		$names = (array) ( $args['name'] ?? array() );
		$slugs = (array) ( $args['slug'] ?? array() );

		if ( array() === array_filter( array_merge( $names, $slugs ) ) ) {
			return 'all' === ( $args['get'] ?? '' ) && is_numeric( $args['parent'] ?? null ) && (int) $args['parent'] === self::$scope['parent'];
		}

		return in_array( self::$scope['name'], $names, true ) || in_array( self::$scope['slug'], $slugs, true );
	}

	/**
	 * Limit WordPress's checks of the term being saved to its edition.
	 *
	 * @param mixed $clauses    Query clauses.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Query arguments.
	 * @return mixed
	 */
	public static function limit_lookups( mixed $clauses, mixed $taxonomies, mixed $args ): mixed {
		if ( null === self::$scope || ! is_array( $clauses ) || ! is_array( $args ) || ! self::covers( $taxonomies, $args ) ) {
			return $clauses;
		}

		$alias            = self::ALIAS;
		$clauses['join']  = ( $clauses['join'] ?? '' ) . self::join( $alias, 't.term_id' );
		$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . self::condition( $alias, self::$scope['edition'] );

		return $clauses;
	}

	/**
	 * Make a term slug unique within the scope's edition instead of the whole
	 * site, by WordPress's rules: a slug used in the taxonomy gets the
	 * parent's slug added (hierarchical taxonomies), then a number.
	 *
	 * @param mixed $slug          Slug WordPress made unique.
	 * @param mixed $term          Term data (`taxonomy`, `parent`, `term_id`).
	 * @param mixed $original_slug Slug before WordPress changed it.
	 * @return mixed
	 */
	public static function unique_slug( mixed $slug, mixed $term = null, mixed $original_slug = null ): mixed {
		if ( null === self::$scope || ! is_string( $slug ) || ! is_string( $original_slug ) || $slug === $original_slug || ! is_object( $term ) || ( $term->taxonomy ?? '' ) !== self::$scope['taxonomy'] ) {
			return $slug;
		}

		$edition = self::$scope['edition'];
		$term_id = (int) ( $term->term_id ?? 0 );

		if ( ! self::slug_in_taxonomy( $original_slug, self::$scope['taxonomy'], $term_id, $edition ) ) {
			return $original_slug;
		}

		$candidate = $original_slug;
		$parent_id = (int) ( $term->parent ?? 0 );

		if ( is_taxonomy_hierarchical( self::$scope['taxonomy'] ) ) {
			$suffix = '';

			while ( $parent_id > 0 ) {
				$parent = get_term( $parent_id, self::$scope['taxonomy'] );

				if ( ! $parent instanceof WP_Term ) {
					break;
				}

				$suffix .= '-' . $parent->slug;

				if ( ! self::slug_used( $original_slug . $suffix, 0, $edition ) ) {
					break;
				}

				$parent_id = (int) $parent->parent;
			}

			$candidate .= $suffix;
		}//end if

		if ( self::slug_used( $candidate, $term_id, $edition ) ) {
			$number = 2;

			do {
				$alternative = $candidate . '-' . $number;
				++$number;
			} while ( self::slug_used( $alternative, 0, $edition ) );

			$candidate = $alternative;
		}

		return $candidate;
	}

	/**
	 * Keep WordPress from merging a new term into one of another edition
	 * that has the same slug and parent.
	 *
	 * @param mixed $duplicate Duplicate term row WordPress found, if any.
	 * @param mixed $term      Term name.
	 * @param mixed $taxonomy  Taxonomy.
	 * @return mixed
	 */
	public static function duplicate_check( mixed $duplicate, mixed $term = '', mixed $taxonomy = '' ): mixed {
		if ( null === self::$scope || ! is_object( $duplicate ) || $taxonomy !== self::$scope['taxonomy'] || ! isset( $duplicate->term_id ) ) {
			return $duplicate;
		}

		return self::edition_of_term( (int) $duplicate->term_id, self::$scope['taxonomy'] ) === self::$scope['edition'] ? $duplicate : null;
	}

	/**
	 * The edition of a term; the main edition when it has none yet.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private static function edition_of_term( int $term_id, string $taxonomy ): string {
		$term = get_term( $term_id, $taxonomy );

		if ( $term instanceof WP_Term ) {
			$edition = ( new EditionTerms() )->edition_of( ContentObjects::from_term( $term ) );

			if ( null !== $edition ) {
				return $edition;
			}
		}

		return ( new EditionRegistry() )->main()->id;
	}

	/**
	 * Whether another term of the taxonomy in the edition uses a slug.
	 *
	 * @param string $slug     Slug.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term to leave out.
	 * @param string $edition  Edition ID.
	 * @return bool
	 */
	private static function slug_in_taxonomy( string $slug, string $taxonomy, int $term_id, string $edition ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only runs when WordPress had to change a slug during a term change.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT t.term_id FROM %i AS t
				INNER JOIN %i AS tt ON tt.term_id = t.term_id
				LEFT JOIN %i AS ei ON ei.object_type = 'term' AND ei.object_id = t.term_id
				WHERE t.slug = %s AND tt.taxonomy = %s AND t.term_id != %d
				AND ( ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) ) LIMIT 1",
				$wpdb->terms,
				$wpdb->term_taxonomy,
				( new IndexTable() )->name(),
				$slug,
				$taxonomy,
				$term_id,
				$edition,
				self::is_main( $edition )
			)
		);

		return null !== $found;
	}

	/**
	 * Whether another term in the edition, or a term of a taxonomy that is
	 * not translated, uses a slug in any taxonomy, as WordPress's own suffix
	 * check looks at every taxonomy.
	 *
	 * @param string $slug    Slug.
	 * @param int    $term_id Term to leave out.
	 * @param string $edition Edition ID.
	 * @return bool
	 */
	private static function slug_used( string $slug, int $term_id, string $edition ): bool {
		global $wpdb;

		// A taxonomy name is never empty, so the list always has one entry.
		$translatable = array_merge( ( new TranslatableTypes() )->taxonomies(), array( '' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only runs when WordPress had to change a slug during a term change; one placeholder per taxonomy.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT t.term_id FROM %i AS t
				INNER JOIN %i AS tt ON tt.term_id = t.term_id
				LEFT JOIN %i AS ei ON ei.object_type = 'term' AND ei.object_id = t.term_id
				WHERE t.slug = %s AND t.term_id != %d
				AND ( tt.taxonomy NOT IN (" . implode( ', ', array_fill( 0, count( $translatable ), '%s' ) ) . ') OR ei.edition = %s OR ( ei.edition IS NULL AND 1 = %d ) ) LIMIT 1',
				$wpdb->terms,
				$wpdb->term_taxonomy,
				( new IndexTable() )->name(),
				$slug,
				$term_id,
				...array_merge( $translatable, array( $edition, self::is_main( $edition ) ) )
			)
		);
		// phpcs:enable

		return null !== $found;
	}

	/**
	 * 1 when an edition is the main edition, else 0, for SQL conditions.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	private static function is_main( string $edition ): int {
		return ( new EditionRegistry() )->main()->id === $edition ? 1 : 0;
	}

	/**
	 * The join of the index table for terms.
	 *
	 * @param string $alias     Alias.
	 * @param string $id_column Qualified term ID column.
	 * @return string
	 */
	private static function join( string $alias, string $id_column ): string {
		$table = esc_sql( ( new IndexTable() )->name() );

		return " LEFT JOIN `{$table}` AS {$alias} ON ({$alias}.object_type = 'term' AND {$alias}.object_id = {$id_column})";
	}

	/**
	 * The condition that a joined term is in an edition (no index row counts
	 * as the main edition).
	 *
	 * @param string $alias   Alias of the joined index table.
	 * @param string $edition Edition ID.
	 * @return string
	 */
	private static function condition( string $alias, string $edition ): string {
		$quoted = "'" . esc_sql( $edition ) . "'";

		return ( new EditionRegistry() )->main()->id === $edition ? "({$alias}.edition = {$quoted} OR {$alias}.edition IS NULL)" : "{$alias}.edition = {$quoted}";
	}
}
