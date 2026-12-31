<?php
/**
 * How many published posts of its own edition a term has.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use WP_Post;
use WP_Term;
use wpdb;

/**
 * A term's own count: the number of published posts of translatable post
 * types that are assigned to the term directly and belong to the term's
 * edition (a post or term without an edition counts as the main edition).
 * Stored in the term meta `_sitechorus_own_count`; no meta means 0.
 * Descendants are not part of a term's own count; `has_own()` adds them for
 * hierarchical taxonomies, as WordPress's term archives include children.
 *
 * Kept up to date when a post's publication status changes, when term
 * relationships change (`set_object_terms`, and their removal), and when a
 * post or term moves to another edition (its edition relationship changes).
 * `wp sitechorus index rebuild`, the schema 6 upgrade and a change of the
 * translatable types recompute every count. Reading a count is
 * a term meta read, which loads with the term's other meta.
 */
final class OwnCounts {

	/**
	 * Term meta key.
	 */
	public const META = '_sitechorus_own_count';

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the service.
	 *
	 * @param wpdb|null              $db       Database connection.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param EditionRegistry|null   $registry Editions.
	 */
	public function __construct( ?wpdb $db = null, ?TranslatableTypes $types = null, ?EditionRegistry $registry = null ) {
		global $wpdb;

		$this->db       = $db ?? $wpdb;
		$this->types    = $types ?? new TranslatableTypes();
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'transition_post_status', array( self::class, 'status_changed' ), 10, 3 );
		add_action( 'set_object_terms', array( self::class, 'terms_set' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( self::class, 'terms_removed' ), 10, 3 );
	}

	/**
	 * A term's own count.
	 *
	 * @param int $term_id Term ID.
	 * @return int
	 */
	public static function of( int $term_id ): int {
		return max( 0, (int) get_term_meta( $term_id, self::META, true ) );
	}

	/**
	 * Whether a term has published posts of its own edition, counting its
	 * descendants in hierarchical taxonomies unless told not to. Reads term
	 * meta only: at most one query, shared with the meta of the terms
	 * WordPress queued for lazy loading.
	 *
	 * @param WP_Term|int $term             Term or term ID.
	 * @param bool        $with_descendants Whether descendants count.
	 * @return bool
	 */
	public static function has_own( WP_Term|int $term, bool $with_descendants = true ): bool {
		$term = $term instanceof WP_Term ? $term : get_term( $term );

		if ( ! $term instanceof WP_Term ) {
			return false;
		}

		$ids = $with_descendants ? self::with_descendants( (int) $term->term_id, $term->taxonomy ) : array( (int) $term->term_id );

		// Loaded together with the term meta WordPress queued for lazy loading (the listed posts' terms).
		wp_lazyload_term_meta( $ids );

		foreach ( $ids as $id ) {
			if ( self::of( $id ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Queue the counts of many terms with their descendants, so the first
	 * `has_own()` reads them all with its one query.
	 *
	 * @param array<int,string> $terms Taxonomy by term ID.
	 */
	public static function queue( array $terms ): void {
		$ids = array();

		foreach ( $terms as $term_id => $taxonomy ) {
			$ids = array_merge( $ids, self::with_descendants( $term_id, $taxonomy ) );
		}

		wp_lazyload_term_meta( array_values( array_unique( $ids ) ) );
	}

	/**
	 * A term and its descendants, when its taxonomy is hierarchical.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return list<int>
	 */
	private static function with_descendants( int $term_id, string $taxonomy ): array {
		$children = is_taxonomy_hierarchical( $taxonomy ) ? get_term_children( $term_id, $taxonomy ) : array();

		return array_merge( array( $term_id ), is_array( $children ) ? array_values( array_map( 'intval', $children ) ) : array() );
	}

	/**
	 * A post's publication status changed: recount its terms when it was or
	 * is published.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public static function status_changed( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( $new_status === $old_status || ! $post instanceof WP_Post || ( 'publish' !== $new_status && 'publish' !== $old_status ) ) {
			return;
		}

		$counts = new self();

		if ( $counts->types->is_post_type( $post->post_type ) ) {
			$counts->recount_post( (int) $post->ID );
		}
	}

	/**
	 * Terms of an object were set: recount the terms it left and joined, all
	 * its terms when a post moved to another edition, or the term itself
	 * when a term did.
	 *
	 * @param mixed $object_id  Object ID.
	 * @param mixed $terms      Terms given.
	 * @param mixed $tt_ids     Term taxonomy IDs now set.
	 * @param mixed $taxonomy   Taxonomy.
	 * @param mixed $append     Whether the terms were added.
	 * @param mixed $old_tt_ids Term taxonomy IDs set before.
	 */
	public static function terms_set( mixed $object_id, mixed $terms, mixed $tt_ids, mixed $taxonomy, mixed $append = false, mixed $old_tt_ids = array() ): void {
		$object_id = (int) $object_id;
		$now       = array_values( array_map( 'intval', is_array( $tt_ids ) ? $tt_ids : array() ) );
		$before    = array_values( array_map( 'intval', is_array( $old_tt_ids ) ? $old_tt_ids : array() ) );
		$counts    = new self();

		if ( EditionTerms::POST_TAXONOMY === $taxonomy || EditionTerms::TERM_TAXONOMY === $taxonomy ) {
			if ( ! $counts->edition_changed( (string) $taxonomy, $now, $before ) ) {
				return;
			}

			if ( EditionTerms::TERM_TAXONOMY === $taxonomy ) {
				$counts->recount( array( $object_id ) );
			} elseif ( $counts->types->is_post_type( (string) get_post_type( $object_id ) ) ) {
				$counts->recount_post( $object_id );
			}

			return;
		}

		if ( ! is_string( $taxonomy ) || ! $counts->types->is_taxonomy( $taxonomy ) || ! $counts->types->is_post_type( (string) get_post_type( $object_id ) ) ) {
			return;
		}

		$counts->recount( array_merge( $now, $before ) );
	}

	/**
	 * Term relationships were removed: recount those terms.
	 *
	 * @param mixed $object_id Object ID.
	 * @param mixed $tt_ids    Term taxonomy IDs removed.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public static function terms_removed( mixed $object_id, mixed $tt_ids, mixed $taxonomy ): void {
		$counts = new self();

		if ( ! is_string( $taxonomy ) || ! is_array( $tt_ids ) || ! $counts->types->is_taxonomy( $taxonomy ) ) {
			return;
		}

		$counts->recount( array_values( array_map( 'intval', $tt_ids ) ) );
	}

	/**
	 * Recount every term a post is assigned to in translatable taxonomies.
	 *
	 * @param int $post_id Post ID.
	 */
	public function recount_post( int $post_id ): void {
		$taxonomies = array_values( array_intersect( $this->types->taxonomies(), get_object_taxonomies( (string) get_post_type( $post_id ) ) ) );

		if ( array() === $taxonomies ) {
			return;
		}

		$tt_ids = wp_get_object_terms( $post_id, $taxonomies, array( 'fields' => 'tt_ids' ) );

		if ( is_array( $tt_ids ) ) {
			$this->recount( array_values( array_map( 'intval', $tt_ids ) ) );
		}
	}

	/**
	 * Recount terms and store what changed.
	 *
	 * @param int[] $tt_ids Term taxonomy IDs.
	 * @phpstan-param list<int> $tt_ids
	 */
	public function recount( array $tt_ids ): void {
		$tt_ids = array_values( array_unique( array_filter( $tt_ids ) ) );

		if ( array() === $tt_ids || array() === $this->types->post_types() ) {
			return;
		}

		$in = implode( ', ', array_fill( 0, count( $tt_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Maps term taxonomy IDs to terms.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT term_id, taxonomy FROM %i WHERE term_taxonomy_id IN ({$in})", $this->db->term_taxonomy, ...$tt_ids ), ARRAY_A );
		// phpcs:enable

		$counts = $this->counts( (string) $this->db->prepare( "tt.term_taxonomy_id IN ({$in})", ...$tt_ids ) );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( $this->types->is_taxonomy( (string) $row['taxonomy'] ) ) {
				$this->store( (int) $row['term_id'], $counts[ (int) $row['term_id'] ] ?? 0 );
			}
		}
	}

	/**
	 * Recompute every term's own count.
	 *
	 * @return int Number of terms with posts of their own.
	 */
	public function rebuild(): int {
		delete_metadata( 'term', 0, self::META, '', true );

		if ( array() === $this->types->taxonomies() || array() === $this->types->post_types() ) {
			return 0;
		}

		$counts = $this->counts( 'tt.taxonomy IN (' . $this->in_list( $this->types->taxonomies() ) . ')' );

		foreach ( array_chunk( array_keys( $counts ), 200 ) as $chunk ) {
			update_termmeta_cache( $chunk );

			foreach ( $chunk as $term_id ) {
				$this->store( $term_id, $counts[ $term_id ] );
			}
		}

		return count( $counts );
	}

	/**
	 * Own counts above zero of the terms a condition on `tt` selects, in one query.
	 *
	 * @param string $where Condition on the term taxonomy table `tt`, prepared.
	 * @return array<int,int> Term ID => own count.
	 */
	private function counts( string $where ): array {
		$main          = $this->registry->main()->id;
		$post_taxonomy = (string) $this->db->prepare( '%s', EditionTerms::POST_TAXONOMY );
		$term_taxonomy = (string) $this->db->prepare( '%s', EditionTerms::TERM_TAXONOMY );
		$post_edition  = "(SELECT MIN(sitechorus_pe.slug) FROM {$this->db->term_relationships} AS sitechorus_pr
			INNER JOIN {$this->db->term_taxonomy} AS sitechorus_pt ON sitechorus_pt.term_taxonomy_id = sitechorus_pr.term_taxonomy_id AND sitechorus_pt.taxonomy = {$post_taxonomy}
			INNER JOIN {$this->db->terms} AS sitechorus_pe ON sitechorus_pe.term_id = sitechorus_pt.term_id
			WHERE sitechorus_pr.object_id = p.ID)";
		$term_edition  = "(SELECT MIN(sitechorus_te.slug) FROM {$this->db->term_relationships} AS sitechorus_tr
			INNER JOIN {$this->db->term_taxonomy} AS sitechorus_tt ON sitechorus_tt.term_taxonomy_id = sitechorus_tr.term_taxonomy_id AND sitechorus_tt.taxonomy = {$term_taxonomy}
			INNER JOIN {$this->db->terms} AS sitechorus_te ON sitechorus_te.term_id = sitechorus_tt.term_id
			WHERE sitechorus_tr.object_id = tt.term_taxonomy_id)";
		$main_quoted   = (string) $this->db->prepare( '%s', $main );

		$sql = "SELECT tt.term_id, COUNT(DISTINCT p.ID) AS own
			FROM {$this->db->term_taxonomy} AS tt
			INNER JOIN {$this->db->term_relationships} AS tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
			INNER JOIN {$this->db->posts} AS p ON p.ID = tr.object_id AND p.post_status = 'publish' AND p.post_type IN (" . $this->in_list( $this->types->post_types() ) . ")
			WHERE {$where} AND COALESCE({$post_edition}, {$main_quoted}) = COALESCE({$term_edition}, {$main_quoted})
			GROUP BY tt.term_id";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts posts for SiteChorus's own term meta.
		$rows = $this->db->get_results( $sql, ARRAY_A );
		// phpcs:enable

		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( (int) $row['own'] > 0 ) {
				$counts[ (int) $row['term_id'] ] = (int) $row['own'];
			}
		}

		return $counts;
	}

	/**
	 * Store a term's own count, only when it changed.
	 *
	 * @param int $term_id Term ID.
	 * @param int $count   Count.
	 */
	private function store( int $term_id, int $count ): void {
		$stored = get_term_meta( $term_id, self::META, true );

		if ( $count > 0 ) {
			if ( (string) $count !== (string) $stored ) {
				update_term_meta( $term_id, self::META, $count );
			}
		} elseif ( '' !== $stored && false !== $stored ) {
			delete_term_meta( $term_id, self::META );
		}
	}

	/**
	 * Whether a change of edition relationships changes the edition an
	 * object counts as: an object without an edition counts as the main one.
	 *
	 * @param string $taxonomy Edition taxonomy.
	 * @param int[]  $now      Term taxonomy IDs now set.
	 * @phpstan-param list<int> $now
	 * @param int[]  $before   Term taxonomy IDs set before.
	 * @phpstan-param list<int> $before
	 * @return bool
	 */
	private function edition_changed( string $taxonomy, array $now, array $before ): bool {
		return $this->edition_from( $taxonomy, $now ) !== $this->edition_from( $taxonomy, $before );
	}

	/**
	 * The edition edition relationships name, the main edition for none.
	 *
	 * @param string $taxonomy Edition taxonomy.
	 * @param int[]  $tt_ids   Term taxonomy IDs.
	 * @phpstan-param list<int> $tt_ids
	 * @return string
	 */
	private function edition_from( string $taxonomy, array $tt_ids ): string {
		$slugs = array();

		foreach ( $tt_ids as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );

			if ( $term instanceof WP_Term ) {
				$slugs[] = $term->slug;
			}
		}

		sort( $slugs );

		return $slugs[0] ?? $this->registry->main()->id;
	}

	/**
	 * Names for an IN list, prepared with one placeholder each; a quoted
	 * empty string when there are none.
	 *
	 * @param string[] $values Names.
	 * @phpstan-param list<string> $values
	 * @return string
	 */
	private function in_list( array $values ): string {
		$values = array() === $values ? array( '' ) : array_values( $values );

		return (string) $this->db->prepare( implode( ', ', array_fill( 0, count( $values ), '%s' ) ), ...$values );
	}
}
