<?php
/**
 * The taxonomies that hold the edition of posts and terms.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\Edition;
use WP_Error;
use WP_Term;

/**
 * Two non-public taxonomies with one term per edition (slug = edition ID):
 * `sitechorus_edition` for posts and `sitechorus_term_edition` for terms.
 * For terms, the relationship's object ID is the term's `term_taxonomy_id`.
 */
final class EditionTerms {

	public const POST_TAXONOMY = 'sitechorus_edition';
	public const TERM_TAXONOMY = 'sitechorus_term_edition';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 5, 0 );
		// Post types registered by other plugins on `init` exist by now.
		add_action( 'init', array( self::class, 'attach_post_types' ), 9999, 0 );
	}

	/**
	 * Register both taxonomies. Safe to call more than once.
	 */
	public static function register(): void {
		$args = array(
			'public'             => false,
			'publicly_queryable' => false,
			'show_ui'            => false,
			'show_in_menu'       => false,
			'show_in_nav_menus'  => false,
			'show_in_rest'       => false,
			'show_tagcloud'      => false,
			'show_admin_column'  => false,
			'hierarchical'       => false,
			'query_var'          => false,
			'rewrite'            => false,
		);

		if ( ! taxonomy_exists( self::POST_TAXONOMY ) ) {
			register_taxonomy( self::POST_TAXONOMY, array(), $args + array( 'label' => __( 'Language', 'sitechorus' ) ) );
		}

		if ( ! taxonomy_exists( self::TERM_TAXONOMY ) ) {
			register_taxonomy( self::TERM_TAXONOMY, array(), $args + array( 'label' => __( 'Language of terms', 'sitechorus' ) ) );
		}
	}

	/**
	 * Attach the post taxonomy to every translatable post type, so WordPress
	 * exports it and removes its relationships with the posts.
	 *
	 * @param TranslatableTypes|null $types Translatable types.
	 */
	public static function attach_post_types( ?TranslatableTypes $types = null ): void {
		self::register();

		foreach ( ( $types ?? new TranslatableTypes() )->post_types() as $post_type ) {
			if ( post_type_exists( $post_type ) ) {
				register_taxonomy_for_object_type( self::POST_TAXONOMY, $post_type );
			}
		}
	}

	/**
	 * Make sure an edition has its term in both taxonomies.
	 *
	 * @param Edition $edition Edition.
	 */
	public function ensure( Edition $edition ): void {
		self::register();

		foreach ( array( self::POST_TAXONOMY, self::TERM_TAXONOMY ) as $taxonomy ) {
			$this->term_id( $edition->id, $taxonomy );
		}
	}

	/**
	 * Edition IDs by term ID for both taxonomies, keyed by terms cache generation.
	 *
	 * @var array<string,array<mixed>>
	 */
	private static array $editions_by_term = array();

	/**
	 * Objects whose relationships are filled together on the first read, by site and taxonomy.
	 *
	 * @var array<string,array<int,true>>
	 */
	private static array $deferred = array();

	/**
	 * Menus whose posts' relationships were filled in this request, by site and term taxonomy ID.
	 *
	 * @var array<string,true>
	 */
	private static array $primed_menus = array();

	/**
	 * Edition IDs of edition terms seen in this request, by site and taxonomy, and term ID.
	 *
	 * @var array<string,array<int,string>>
	 */
	private static array $slugs = array();

	/**
	 * Edition of an object, or null when it has none yet. An object that two
	 * requests gave a language term each is in the first of them in
	 * alphabetical order, wherever SiteChorus reads its language.
	 *
	 * Reads term IDs from WordPress's object term cache, which post queries
	 * fill for their posts, and turns them into edition IDs through one
	 * cached list of the taxonomy's terms, so no term object is loaded.
	 *
	 * @param ContentObject $item Object.
	 * @return string|null
	 */
	public function edition_of( ContentObject $item ): ?string {
		return $this->editions_of( $item )[0] ?? null;
	}

	/**
	 * Every edition an object has a language term of, in alphabetical
	 * order: one, none yet, or more when two requests gave it one each.
	 *
	 * @param ContentObject $item Object.
	 * @return list<string>
	 */
	public function editions_of( ContentObject $item ): array {
		self::register();

		$taxonomy  = self::taxonomy_for( $item->ref );
		$object_id = $item->relationship_id();
		$term_ids  = wp_cache_get( $object_id, $taxonomy . '_relationships' );

		if ( ! is_array( $term_ids ) && isset( self::$deferred[ self::site_key( $taxonomy ) ][ $object_id ] ) ) {
			$this->prime_relationships( $taxonomy, array_keys( self::$deferred[ self::site_key( $taxonomy ) ] ) );
			self::$deferred[ self::site_key( $taxonomy ) ] = array();
			$term_ids                                      = wp_cache_get( $object_id, $taxonomy . '_relationships' );
		}

		if ( ! is_array( $term_ids ) ) {
			$term_ids = wp_get_object_terms(
				$object_id,
				$taxonomy,
				array(
					'fields'                 => 'ids',
					'update_term_meta_cache' => false,
				)
			);

			if ( $term_ids instanceof WP_Error ) {
				return array();
			}

			wp_cache_add( $object_id, $term_ids, $taxonomy . '_relationships' );
		}

		$slugs = array();

		foreach ( $term_ids as $term_id ) {
			$term_id = $term_id instanceof WP_Term ? $term_id->term_id : $term_id;
			$slug    = is_numeric( $term_id ) ? self::edition_slug( (int) $term_id, $taxonomy ) : null;

			if ( null !== $slug ) {
				$slugs[] = $slug;
			}
		}

		$slugs = array_values( array_unique( $slugs ) );
		sort( $slugs );

		return $slugs;
	}

	/**
	 * The edition ID an edition term stands for, or null when the term is
	 * not one of the taxonomy's. Read from what this request already loaded
	 * (relationship lookups and WordPress's term cache) before the cached
	 * list of all edition terms.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Edition taxonomy.
	 * @return string|null
	 */
	private static function edition_slug( int $term_id, string $taxonomy ): ?string {
		if ( isset( self::$slugs[ self::site_key( $taxonomy ) ][ $term_id ] ) ) {
			return self::$slugs[ self::site_key( $taxonomy ) ][ $term_id ];
		}

		$term = wp_cache_get( $term_id, 'terms' );

		if ( is_object( $term ) && ( $term->taxonomy ?? null ) === $taxonomy && is_string( $term->slug ?? null ) ) {
			return $term->slug;
		}

		return self::editions_by_term( $taxonomy )[ $term_id ] ?? null;
	}

	/**
	 * Remember objects whose editions may be needed soon: the first edition
	 * read of any of them fills the cache for all of them with one query, and
	 * none is made when no edition is read. Term lists use this, so listing
	 * terms costs nothing until one of their links is made.
	 *
	 * @param string $taxonomy   `sitechorus_edition` or `sitechorus_term_edition`.
	 * @param int[]  $object_ids Relationship object IDs.
	 * @phpstan-param list<int> $object_ids
	 */
	public function defer_relationships( string $taxonomy, array $object_ids ): void {
		foreach ( $object_ids as $object_id ) {
			if ( $object_id > 0 ) {
				self::$deferred[ self::site_key( $taxonomy ) ][ $object_id ] = true;
			}
		}
	}

	/**
	 * Key of a request memo for the current site: term IDs belong to one site
	 * of a network.
	 *
	 * @param string $key Key on one site.
	 * @return string
	 */
	private static function site_key( string $key ): string {
		return get_current_blog_id() . ':' . $key;
	}

	/**
	 * Remember the edition relationships of posts a query already returned,
	 * so making their links asks the database nothing more. Objects already
	 * cached keep their entry.
	 *
	 * @param array<int,array<int,string>> $by_post Post ID => edition term ID => edition ID (empty: no edition).
	 */
	public function remember_post_editions( array $by_post ): void {
		foreach ( $by_post as $post_id => $terms ) {
			foreach ( $terms as $term_id => $slug ) {
				self::$slugs[ self::site_key( self::POST_TAXONOMY ) ][ $term_id ] = $slug;
			}

			wp_cache_add( $post_id, array_keys( $terms ), self::POST_TAXONOMY . '_relationships' );
		}
	}

	/**
	 * Remember the edition relationships of terms a query already returned,
	 * by term taxonomy ID, as `remember_post_editions()` does for posts.
	 *
	 * @param array<int,array<int,string>> $by_term Term taxonomy ID => edition term ID => edition ID (empty: no edition).
	 */
	public function remember_term_editions( array $by_term ): void {
		foreach ( $by_term as $term_taxonomy_id => $terms ) {
			foreach ( $terms as $term_id => $slug ) {
				self::$slugs[ self::site_key( self::TERM_TAXONOMY ) ][ $term_id ] = $slug;
			}

			wp_cache_add( $term_taxonomy_id, array_keys( $terms ), self::TERM_TAXONOMY . '_relationships' );
		}
	}

	/**
	 * Fill the edition relationships of the posts a menu links to, with one
	 * query cached until posts or terms change, once per menu and request.
	 *
	 * @param int $menu_term_taxonomy_id Term taxonomy ID of the menu.
	 */
	public function prime_menu_items( int $menu_term_taxonomy_id ): void {
		global $wpdb;

		if ( $menu_term_taxonomy_id <= 0 || isset( self::$primed_menus[ self::site_key( (string) $menu_term_taxonomy_id ) ] ) ) {
			return;
		}

		self::$primed_menus[ self::site_key( (string) $menu_term_taxonomy_id ) ] = true;

		$key    = 'menu_editions:' . $menu_term_taxonomy_id . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' );
		$cached = wp_cache_get( $key, 'sitechorus' );

		if ( is_array( $cached ) && is_array( $cached['objects'] ?? null ) && is_array( $cached['slugs'] ?? null ) ) {
			foreach ( $cached['objects'] as $object_id => $term_ids ) {
				wp_cache_add( (int) $object_id, $term_ids, self::POST_TAXONOMY . '_relationships' );
			}

			foreach ( $cached['slugs'] as $term_id => $slug ) {
				self::$slugs[ self::site_key( self::POST_TAXONOMY ) ][ (int) $term_id ] = (string) $slug;
			}

			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fills WordPress's own relationship cache for a menu's posts in one query, once per request.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT oid.meta_value AS object_id, tt.term_id, t.slug
				FROM %i AS menu
				INNER JOIN %i AS kind ON kind.post_id = menu.object_id AND kind.meta_key = '_menu_item_type' AND kind.meta_value = 'post_type'
				INNER JOIN %i AS oid ON oid.post_id = menu.object_id AND oid.meta_key = '_menu_item_object_id'
				LEFT JOIN %i AS er ON er.object_id = oid.meta_value
				LEFT JOIN %i AS tt ON tt.term_taxonomy_id = er.term_taxonomy_id AND tt.taxonomy = %s
				LEFT JOIN %i AS t ON t.term_id = tt.term_id
				WHERE menu.term_taxonomy_id = %d",
				$wpdb->term_relationships,
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				self::POST_TAXONOMY,
				$wpdb->terms,
				$menu_term_taxonomy_id
			)
		);

		$by_object = array();
		$slugs     = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$object_id = (int) $row->object_id;

			if ( $object_id <= 0 ) {
				continue;
			}

			$by_object[ $object_id ] ??= array();

			if ( null !== $row->term_id ) {
				$by_object[ $object_id ][]    = (int) $row->term_id;
				$slugs[ (int) $row->term_id ] = (string) $row->slug;
				self::$slugs[ self::site_key( self::POST_TAXONOMY ) ][ (int) $row->term_id ] = (string) $row->slug;
			}
		}

		foreach ( $by_object as $object_id => $term_ids ) {
			$by_object[ $object_id ] = array_values( array_unique( $term_ids ) );
			wp_cache_add( $object_id, $by_object[ $object_id ], self::POST_TAXONOMY . '_relationships' );
		}

		wp_cache_set(
			$key,
			array(
				'objects' => $by_object,
				'slugs'   => $slugs,
			),
			'sitechorus'
		);
	}

	/**
	 * Fill the object term cache of an edition taxonomy for many objects with
	 * one query. Objects already cached are skipped; objects without an
	 * edition are cached as having none.
	 *
	 * @param string $taxonomy   `sitechorus_edition` or `sitechorus_term_edition`.
	 * @param int[]  $object_ids Relationship object IDs (post IDs, or term taxonomy IDs).
	 * @phpstan-param list<int> $object_ids
	 */
	public function prime_relationships( string $taxonomy, array $object_ids ): void {
		global $wpdb;

		$object_ids = array_values( array_unique( array_filter( $object_ids ) ) );

		if ( array() === $object_ids ) {
			return;
		}

		$group   = $taxonomy . '_relationships';
		$cached  = wp_cache_get_multiple( $object_ids, $group );
		$missing = array();

		foreach ( $object_ids as $object_id ) {
			if ( false === ( $cached[ $object_id ] ?? false ) ) {
				$missing[] = $object_id;
			}
		}

		if ( array() === $missing ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fills WordPress's own relationship cache in one query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT tr.object_id, tt.term_id, t.slug FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND tr.object_id IN (' . implode( ', ', array_fill( 0, count( $missing ), '%d' ) ) . ')',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $taxonomy ), $missing )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$by_object = array_fill_keys( $missing, array() );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_object[ (int) $row->object_id ][]                              = (int) $row->term_id;
			self::$slugs[ self::site_key( $taxonomy ) ][ (int) $row->term_id ] = (string) $row->slug;
		}

		foreach ( $by_object as $object_id => $term_ids ) {
			wp_cache_add( $object_id, $term_ids, $group );
		}
	}

	/**
	 * Edition IDs of a taxonomy's terms, by term ID. One query for both
	 * edition taxonomies, cached until terms change.
	 *
	 * @param string $taxonomy Edition taxonomy.
	 * @return array<int,string>
	 */
	private static function editions_by_term( string $taxonomy ): array {
		global $wpdb;

		$key = 'edition_terms:' . wp_cache_get_last_changed( 'terms' );

		if ( ! isset( self::$editions_by_term[ $key ] ) ) {
			$map = wp_cache_get( $key, 'sitechorus' );

			if ( ! is_array( $map ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached right below until terms change; reads only SiteChorus's own taxonomies.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT tt.term_id, tt.taxonomy, t.slug FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.taxonomy IN (%s, %s)', $wpdb->term_taxonomy, $wpdb->terms, self::POST_TAXONOMY, self::TERM_TAXONOMY ) );
				$map  = array(
					self::POST_TAXONOMY => array(),
					self::TERM_TAXONOMY => array(),
				);

				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$map[ (string) $row->taxonomy ][ (int) $row->term_id ] = (string) $row->slug;
				}

				wp_cache_set( $key, $map, 'sitechorus' );
			}

			// Keep the current generation only; a long WP-CLI run changes terms often.
			self::$editions_by_term = array( $key => $map );
		}//end if

		$map = self::$editions_by_term[ $key ][ $taxonomy ] ?? array();

		return is_array( $map ) ? $map : array();
	}

	/**
	 * Forget the edition IDs of edition terms remembered in this request,
	 * after a term's slug changed (the importer's rename of the main
	 * edition).
	 */
	public static function forget_slugs(): void {
		self::$slugs            = array();
		self::$editions_by_term = array();
	}

	/**
	 * Give an object an edition only while it has none, for the background
	 * assignment: one statement writes the relationship only where no
	 * edition term is related to the object, so a language another request
	 * set since the batch read its list stays, and the object never gets a
	 * second one from the batch. Never removes a relationship.
	 *
	 * When it writes, it tells WordPress and other plugins what
	 * `wp_set_object_terms()` would have: `added_term_relationship` and
	 * `set_object_terms` with the same arguments, the language's count
	 * (deferred while counting is deferred), and the object's cached
	 * relationships and the terms' cache generation. When it writes
	 * nothing, it does nothing else.
	 *
	 * @param ContentObject $item    Object.
	 * @param Edition       $edition Edition.
	 * @return bool Whether the object got the edition.
	 */
	public function add_if_none( ContentObject $item, Edition $edition ): bool {
		global $wpdb;

		self::register();

		$taxonomy  = self::taxonomy_for( $item->ref );
		$term      = $this->term( $edition->id, $taxonomy );
		$object_id = $item->relationship_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One statement that writes only where no language is; WordPress has no conditional insert.
		$written = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (object_id, term_taxonomy_id) SELECT %d, %d FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s )', $wpdb->term_relationships, $object_id, $term['term_taxonomy_id'], $wpdb->term_relationships, $wpdb->term_taxonomy, $object_id, $taxonomy ) );

		if ( 1 !== $written ) {
			return false;
		}

		/** This action is documented in wp-includes/taxonomy.php */
		do_action( 'added_term_relationship', $object_id, $term['term_taxonomy_id'], $taxonomy ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action, fired as wp_set_object_terms() fires it.

		wp_update_term_count( array( $term['term_taxonomy_id'] ), $taxonomy );
		wp_cache_delete( $object_id, $taxonomy . '_relationships' );
		wp_cache_set_terms_last_changed();

		/** This action is documented in wp-includes/taxonomy.php */
		do_action( 'set_object_terms', $object_id, array( $term['term_id'] ), array( $term['term_taxonomy_id'] ), $taxonomy, false, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action, fired as wp_set_object_terms() fires it.

		return true;
	}

	/**
	 * Set an object's edition, replacing any other.
	 *
	 * @param ContentObject $item  Object.
	 * @param Edition       $edition Edition.
	 */
	public function set( ContentObject $item, Edition $edition ): void {
		self::register();

		$taxonomy = self::taxonomy_for( $item->ref );
		$term_id  = $this->term_id( $edition->id, $taxonomy );

		wp_set_object_terms( $item->relationship_id(), array( $term_id ), $taxonomy, false );
	}

	/**
	 * Objects in an edition, posts first, each in ID order.
	 *
	 * @param string $edition_id Edition ID.
	 * @return list<ObjectRef>
	 */
	public function objects_in( string $edition_id ): array {
		global $wpdb;

		self::register();

		$refs = array();

		$post_term = get_term_by( 'slug', $edition_id, self::POST_TAXONOMY );
		if ( $post_term instanceof WP_Term ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk lookup for removing a language; get_objects_in_term() has no ordering.
			$post_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT object_id FROM %i WHERE term_taxonomy_id = %d ORDER BY object_id', $wpdb->term_relationships, $post_term->term_taxonomy_id ) );

			foreach ( $post_ids as $post_id ) {
				$refs[] = ObjectRef::post( (int) $post_id );
			}
		}

		$term_term = get_term_by( 'slug', $edition_id, self::TERM_TAXONOMY );
		if ( $term_term instanceof WP_Term ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Maps term_taxonomy_id objects back to term IDs.
			$term_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.object_id WHERE tr.term_taxonomy_id = %d ORDER BY tt.term_id', $wpdb->term_relationships, $wpdb->term_taxonomy, $term_term->term_taxonomy_id ) );

			foreach ( $term_ids as $term_id ) {
				$refs[] = ObjectRef::term( (int) $term_id );
			}
		}

		return $refs;
	}

	/**
	 * How many objects an edition has, per post type and per taxonomy: the
	 * objects `objects_in()` lists (trashed posts included), counted with one
	 * query per kind, for previews that must not load every object.
	 *
	 * @param string $edition_id Edition ID.
	 * @return array{posts:array<string,int>,terms:array<string,int>}
	 */
	public function counts_in( string $edition_id ): array {
		global $wpdb;

		self::register();

		$counts = array(
			'posts' => array(),
			'terms' => array(),
		);

		$post_term = get_term_by( 'slug', $edition_id, self::POST_TAXONOMY );
		if ( $post_term instanceof WP_Term ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts for the removal preview.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.post_type AS type, COUNT(*) AS n FROM %i AS tr INNER JOIN %i AS p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = %d GROUP BY p.post_type ORDER BY p.post_type', $wpdb->term_relationships, $wpdb->posts, $post_term->term_taxonomy_id ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$counts['posts'][ (string) $row['type'] ] = (int) $row['n'];
			}
		}

		$term_term = get_term_by( 'slug', $edition_id, self::TERM_TAXONOMY );
		if ( $term_term instanceof WP_Term ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counts for the removal preview.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT tt.taxonomy AS type, COUNT(*) AS n FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.object_id WHERE tr.term_taxonomy_id = %d GROUP BY tt.taxonomy ORDER BY tt.taxonomy', $wpdb->term_relationships, $wpdb->term_taxonomy, $term_term->term_taxonomy_id ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$counts['terms'][ (string) $row['type'] ] = (int) $row['n'];
			}
		}

		return $counts;
	}

	/**
	 * Remove an edition's terms from both taxonomies. Objects still assigned
	 * lose their relationship.
	 *
	 * @param string $edition_id Edition ID.
	 */
	public function remove( string $edition_id ): void {
		self::register();

		foreach ( array( self::POST_TAXONOMY, self::TERM_TAXONOMY ) as $taxonomy ) {
			$term = get_term_by( 'slug', $edition_id, $taxonomy );

			if ( $term instanceof WP_Term ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
		}
	}

	/**
	 * Remove a term's own edition relationship. WordPress does not do this
	 * when the term is deleted, because the term is the object of it.
	 *
	 * @param int $term_taxonomy_id The deleted term's `term_taxonomy_id`.
	 */
	public function forget_term( int $term_taxonomy_id ): void {
		self::register();
		wp_delete_object_term_relationships( $term_taxonomy_id, self::TERM_TAXONOMY );
	}

	/**
	 * Remove a post's edition relationship.
	 *
	 * @param int $post_id Post ID.
	 */
	public function forget_post( int $post_id ): void {
		self::register();
		wp_delete_object_term_relationships( $post_id, self::POST_TAXONOMY );
	}

	/**
	 * The taxonomy that holds an object's edition.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string
	 */
	public static function taxonomy_for( ObjectRef $ref ): string {
		return $ref->is_post() ? self::POST_TAXONOMY : self::TERM_TAXONOMY;
	}

	/**
	 * ID of an edition's term in a taxonomy, creating the term when needed.
	 *
	 * @param string $edition_id Edition ID.
	 * @param string $taxonomy   Taxonomy.
	 * @return int
	 */
	private function term_id( string $edition_id, string $taxonomy ): int {
		return $this->term( $edition_id, $taxonomy )['term_id'];
	}

	/**
	 * The IDs of an edition's term in a taxonomy, creating the term when
	 * needed. The term is named after the edition ID, so names never
	 * collide.
	 *
	 * @param string $edition_id Edition ID.
	 * @param string $taxonomy   Taxonomy.
	 * @return array{term_id:int,term_taxonomy_id:int}
	 * @throws \RuntimeException When the term cannot be created.
	 */
	private function term( string $edition_id, string $taxonomy ): array {
		$term = get_term_by( 'slug', $edition_id, $taxonomy );

		if ( ! $term instanceof WP_Term ) {
			$created = wp_insert_term( $edition_id, $taxonomy, array( 'slug' => $edition_id ) );

			if ( ! $created instanceof WP_Error ) {
				return array(
					'term_id'          => (int) $created['term_id'],
					'term_taxonomy_id' => (int) $created['term_taxonomy_id'],
				);
			}

			// Another request created it a moment ago.
			$term = is_numeric( $created->get_error_data( 'term_exists' ) ) ? get_term( (int) $created->get_error_data( 'term_exists' ), $taxonomy ) : null;

			if ( ! $term instanceof WP_Term ) {
				$refusal = new \RuntimeException( esc_html( 'The language term could not be created: ' . $created->get_error_message() ) );
				throw $refusal;
			}
		}

		return array(
			'term_id'          => (int) $term->term_id,
			'term_taxonomy_id' => (int) $term->term_taxonomy_id,
		);
	}
}
