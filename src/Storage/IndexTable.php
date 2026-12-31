<?php
/**
 * The index table.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Markets\SamePath;
use wpdb;

/**
 * `sitechorus_index`: `(object_type, object_id) → edition, group, role` for
 * every post and term of a translatable type that has an edition. It is a
 * derived copy of the edition taxonomies and the group meta, so it can be
 * rebuilt from them at any time. An object without a row has no edition yet
 * and counts as the main edition.
 *
 * Row writes never print a database error into a page: if the table went
 * missing, admin page loads recreate it and a rebuild fills it again.
 *
 * @phpstan-type LinkCandidates array{edition:string,members:list<array{id:int,edition:string,status:string|null,role:string,marks:list<string>,same_path:list<string>,lists:bool|null}>,post_editions:array<int,array<int,string>>,term_editions:array<int,array<int,string>>,terms:array<int,array{term_id:int,name:string,slug:string,term_group:int,term_taxonomy_id:int,taxonomy:string,description:string,parent:int,count:int}>}
 */
final class IndexTable {

	public const SUFFIX = 'index';

	/**
	 * Cache group whose last-changed time moves on every write, so cached
	 * lookups based on the index expire.
	 */
	public const CACHE_GROUP = 'sitechorus_index';

	/**
	 * Columns and keys in dbDelta format.
	 */
	public const DEFINITION = "object_type varchar(10) NOT NULL,
object_id bigint(20) unsigned NOT NULL,
edition varchar(32) NOT NULL,
subtype varchar(32) NOT NULL DEFAULT '',
group_id varchar(26) NOT NULL DEFAULT '',
role varchar(20) NOT NULL DEFAULT '',
PRIMARY KEY  (object_type,object_id),
KEY edition_object (edition,object_type,object_id),
KEY group_id (group_id)";

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Create the table access.
	 *
	 * @param wpdb|null $db Database connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->db->prefix . SchemaManager::TABLE_PREFIX . self::SUFFIX;
	}

	/**
	 * Write an object's row.
	 *
	 * @param ObjectRef $ref     Object.
	 * @param string    $subtype Post type or taxonomy.
	 * @param string    $edition Edition ID.
	 * @param string    $group   Group ID, empty for none.
	 * @param string    $role    Role, empty for none.
	 */
	public function put( ObjectRef $ref, string $subtype, string $edition, string $group, string $role ): void {
		$suppressed = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own index table.
		$this->db->replace(
			$this->name(),
			array(
				'object_type' => $ref->kind,
				'object_id'   => $ref->id,
				'edition'     => $edition,
				'subtype'     => $subtype,
				'group_id'    => $group,
				'role'        => $role,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		$this->db->suppress_errors( $suppressed );
		self::changed();
	}

	/**
	 * Remove an object's row.
	 *
	 * @param ObjectRef $ref Object.
	 */
	public function remove( ObjectRef $ref ): void {
		$suppressed = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own index table.
		$this->db->delete(
			$this->name(),
			array(
				'object_type' => $ref->kind,
				'object_id'   => $ref->id,
			),
			array( '%s', '%d' )
		);

		$this->db->suppress_errors( $suppressed );
		self::changed();
	}

	/**
	 * Remove every row of an edition.
	 *
	 * @param string $edition Edition ID.
	 */
	public function remove_edition( string $edition ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own index table.
		$this->db->delete( $this->name(), array( 'edition' => $edition ), array( '%s' ) );
		self::changed();
	}

	/**
	 * Give every row of an edition another edition ID (the importer's
	 * rename of the main edition).
	 *
	 * @param string $from Current edition ID.
	 * @param string $to   New edition ID.
	 */
	public function rename_edition( string $from, string $to ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes SiteChorus's own index table.
		$this->db->update( $this->name(), array( 'edition' => $to ), array( 'edition' => $from ), array( '%s' ), array( '%s' ) );
		self::changed();
	}

	/**
	 * The terms of some taxonomies that are not in the main edition, by
	 * edition.
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @param string   $main       Main edition ID.
	 * @return array<string,list<int>> Term IDs.
	 */
	public function terms_by_edition( array $taxonomies, string $main ): array {
		if ( array() === $taxonomies ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Reads SiteChorus's own index table, once for a post list; one placeholder per taxonomy.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT edition, object_id FROM %i WHERE object_type = %s AND edition <> %s AND subtype IN (' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') ORDER BY object_id',
				$this->name(),
				ObjectRef::TERM,
				$main,
				...$taxonomies
			),
			ARRAY_A
		);
		// phpcs:enable

		$terms = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$terms[ (string) $row['edition'] ][] = (int) $row['object_id'];
		}

		return $terms;
	}

	/**
	 * ID of the member of a group in an edition, or null.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param string $group   Group ID.
	 * @param string $edition Edition ID.
	 * @return int|null
	 */
	public function member_in( string $kind, string $group, string $edition ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table; callers cache with last_changed().
		$id = $this->db->get_var( $this->db->prepare( 'SELECT object_id FROM %i WHERE group_id = %s AND object_type = %s AND edition = %s ORDER BY object_id LIMIT 1', $this->name(), $group, $kind, $edition ) );

		return null === $id ? null : (int) $id;
	}

	/**
	 * The originals of translations, without those whose original is in the
	 * trash or that have none.
	 *
	 * @param int[] $post_ids Translations.
	 * @phpstan-param list<int> $post_ids
	 * @return array<int,int> Original by translation.
	 */
	public function originals( array $post_ids ): array {
		if ( array() === $post_ids ) {
			return array();
		}

		$list = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Reads SiteChorus's own index table; the list holds one placeholder per post.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT m.object_id AS translation, o.object_id AS original FROM %i AS m INNER JOIN %i AS o ON o.object_type = m.object_type AND o.group_id = m.group_id AND o.role = 'original' INNER JOIN %i AS p ON p.ID = o.object_id AND p.post_status <> 'trash' WHERE m.object_type = 'post' AND m.group_id <> '' AND m.role <> 'original' AND m.object_id IN ({$list})", $this->name(), $this->name(), $this->db->posts, ...$post_ids ), ARRAY_A );

		return array_map( 'intval', array_column( is_array( $rows ) ? $rows : array(), 'original', 'translation' ) );
	}

	/**
	 * A post's edition and its published translation in another edition, in
	 * one query. Null when the post has no index row (it is not translatable,
	 * or has no edition yet).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $edition Edition ID.
	 * @return array{edition:string,translation:int}|null Translation 0 when there is none.
	 */
	public function published_translation( int $post_id, string $edition ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table; callers cache with last_changed().
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT s.edition, p.ID AS translation
				FROM %i AS s
				LEFT JOIN %i AS t ON t.object_type = s.object_type AND t.group_id = s.group_id AND s.group_id <> '' AND t.edition = %s
				LEFT JOIN %i AS p ON p.ID = t.object_id AND p.post_status = 'publish'
				WHERE s.object_type = %s AND s.object_id = %d
				LIMIT 1",
				$this->name(),
				$this->name(),
				$edition,
				$this->db->posts,
				ObjectRef::POST,
				$post_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'edition'     => (string) $row['edition'],
			'translation' => (int) $row['translation'],
		);
	}

	/**
	 * Posts and terms with every member of their groups (themselves
	 * included), each member's edition and role, for posts its status, its
	 * "Leave out of" marks, the editions with another post at its path and
	 * its edition relationships, and for terms their rows and edition
	 * relationships, in one query, so links to the right member can be
	 * made, and the market rule asked, without asking again. For a language
	 * that shows archives of others, terms carry the editions with another
	 * term at their path and whether they hold a post listed there. Objects
	 * without an index row are left out. Not cached: callers cache with
	 * last_changed().
	 *
	 * @param ObjectRef[]  $refs         Objects.
	 * @phpstan-param list<ObjectRef> $refs
	 * @param Edition|null $market       Language of the request, when it shows market pages.
	 * @param bool         $hides_hidden Whether hidden editions are left out for the visitor.
	 * @return array<string,LinkCandidates> By object key (`post:12`).
	 */
	public function link_candidates( array $refs, ?Edition $market = null, bool $hides_hidden = true ): array {
		$ids = array(
			ObjectRef::POST => array(),
			ObjectRef::TERM => array(),
		);

		foreach ( $refs as $ref ) {
			$ids[ $ref->kind ][ $ref->id ] = $ref->id;
		}

		$conditions = array();
		$values     = array();

		foreach ( $ids as $kind => $list ) {
			if ( array() !== $list ) {
				$conditions[] = '( o.object_type = %s AND o.object_id IN (' . implode( ', ', array_fill( 0, count( $list ), '%d' ) ) . ') )';
				$values       = array_merge( $values, array( $kind ), array_values( $list ) );
			}
		}

		if ( array() === $conditions ) {
			return array();
		}

		$where = implode( ' OR ', $conditions );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table; callers cache with last_changed().
		$sql = SamePath::select_in(
			(string) $this->db->prepare(
				"SELECT o.object_type, o.object_id, o.edition, COALESCE( m.object_id, o.object_id ) AS member, COALESCE( m.edition, o.edition ) AS member_edition,
					COALESCE( m.role, o.role ) AS member_role,
					( SELECT GROUP_CONCAT( mk.meta_value ) FROM %i AS mk WHERE o.object_type = %s AND mk.post_id = COALESCE( m.object_id, o.object_id ) AND mk.meta_key = %s ) AS member_marks,
					NULL /* sitechorus_same_path */ AS member_same_path, NULL /* sitechorus_same_term_path */ AS member_same_term_path, NULL /* sitechorus_term_lists */ AS member_lists,
					p.post_status, et.term_id AS edition_term, et.slug AS edition_slug,
					mtt.term_taxonomy_id AS member_term_taxonomy_id, tet.term_id AS term_edition_term, tet.slug AS term_edition_slug,
					mt.name AS term_name, mt.slug AS term_slug, mt.term_group AS term_group, mtt.taxonomy AS term_taxonomy, mtt.description AS term_description, mtt.parent AS term_parent, mtt.count AS term_count
				FROM %i AS o
				LEFT JOIN %i AS m ON m.object_type = o.object_type AND m.group_id = o.group_id AND o.group_id <> ''
				LEFT JOIN %i AS p ON o.object_type = %s AND p.ID = COALESCE( m.object_id, o.object_id )
				LEFT JOIN ( %i AS er
					INNER JOIN %i AS ett ON ett.term_taxonomy_id = er.term_taxonomy_id AND ett.taxonomy = %s
					INNER JOIN %i AS et ON et.term_id = ett.term_id
				) ON o.object_type = %s AND er.object_id = COALESCE( m.object_id, o.object_id )
				LEFT JOIN %i AS mtt ON o.object_type = %s AND mtt.term_id = COALESCE( m.object_id, o.object_id )
				LEFT JOIN %i AS mt ON mt.term_id = mtt.term_id
				LEFT JOIN ( %i AS ter
					INNER JOIN %i AS tett ON tett.term_taxonomy_id = ter.term_taxonomy_id AND tett.taxonomy = %s
					INNER JOIN %i AS tet ON tet.term_id = tett.term_id
				) ON ter.object_id = mtt.term_taxonomy_id
				WHERE {$where}",
				$this->db->postmeta,
				ObjectRef::POST,
				GroupMeta::NOT_IN_MARKET,
				$this->name(),
				$this->name(),
				$this->db->posts,
				ObjectRef::POST,
				$this->db->term_relationships,
				$this->db->term_taxonomy,
				EditionTerms::POST_TAXONOMY,
				$this->db->terms,
				ObjectRef::POST,
				$this->db->term_taxonomy,
				ObjectRef::TERM,
				$this->db->terms,
				$this->db->term_relationships,
				$this->db->term_taxonomy,
				EditionTerms::TERM_TAXONOMY,
				$this->db->terms,
				...$values
			),
			'p'
		);

		if ( null !== $market ) {
			$sql = MarketTerms::select_in( SamePath::select_terms_in( $sql, 'mt', 'mtt', count( $ids[ ObjectRef::TERM ] ) ), 'mtt', 'COALESCE( m.edition, o.edition )', $market, $hides_hidden );
		}

		$rows = $this->db->get_results( $sql, ARRAY_A );
		// phpcs:enable

		return self::candidates_from_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The columns of WordPress's posts table, as `WP_Post` has them.
	 */
	public const POST_COLUMNS = array( 'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' );

	/**
	 * The columns of WordPress's terms and term taxonomy tables, as
	 * `WP_Term` has them.
	 */
	public const TERM_COLUMNS = array( 'term_id', 'name', 'slug', 'term_group', 'term_taxonomy_id', 'taxonomy', 'description', 'parent', 'count' );

	/**
	 * The post columns of a counterparts query's post rows.
	 */
	private const POST_SELECT = 'p.ID AS ID, p.post_author AS post_author, p.post_date AS post_date, p.post_date_gmt AS post_date_gmt, p.post_content AS post_content, p.post_title AS post_title, p.post_excerpt AS post_excerpt, p.post_status AS post_status, p.comment_status AS comment_status, p.ping_status AS ping_status, p.post_password AS post_password, p.post_name AS post_name, p.to_ping AS to_ping, p.pinged AS pinged, p.post_modified AS post_modified, p.post_modified_gmt AS post_modified_gmt, p.post_content_filtered AS post_content_filtered, p.post_parent AS post_parent, p.guid AS guid, p.menu_order AS menu_order, p.post_type AS post_type, p.post_mime_type AS post_mime_type, p.comment_count AS comment_count';

	/**
	 * The post columns of a counterparts query's term rows.
	 */
	private const POST_NULLS = 'NULL AS ID, NULL AS post_author, NULL AS post_date, NULL AS post_date_gmt, NULL AS post_content, NULL AS post_title, NULL AS post_excerpt, NULL AS post_status, NULL AS comment_status, NULL AS ping_status, NULL AS post_password, NULL AS post_name, NULL AS to_ping, NULL AS pinged, NULL AS post_modified, NULL AS post_modified_gmt, NULL AS post_content_filtered, NULL AS post_parent, NULL AS guid, NULL AS menu_order, NULL AS post_type, NULL AS post_mime_type, NULL AS comment_count';

	/**
	 * The term columns of a counterparts query's term rows.
	 */
	private const TERM_SELECT = 't.term_id AS term_id, t.name AS name, t.slug AS slug, t.term_group AS term_group, tt.term_taxonomy_id AS term_taxonomy_id, tt.taxonomy AS taxonomy, tt.description AS description, tt.parent AS parent, tt.count AS count';

	/**
	 * The term columns of a counterparts query's post rows.
	 */
	private const TERM_NULLS = 'NULL AS term_id, NULL AS name, NULL AS slug, NULL AS term_group, NULL AS term_taxonomy_id, NULL AS taxonomy, NULL AS description, NULL AS parent, NULL AS count';

	/**
	 * The two rows a counterparts query reads for each member: its own (1)
	 * and its parent's (0). Joined like this, each is found by its ID,
	 * while a condition that names both IDs makes the database compare every
	 * member with every post. So does one it can look terms up by, such as
	 * the same taxonomy: it may pair all terms of the taxonomy first.
	 */
	private const OWN_AND_PARENT = '( SELECT 1 AS own UNION ALL SELECT 0 )';

	/**
	 * Posts and terms with every member of their groups (themselves
	 * included), in one query for both kinds:
	 *
	 * - posts as full post rows, each member's parent page too (so
	 *   hierarchical addresses need no more lookups);
	 * - terms as full term rows, each member's parent term too, with their
	 *   own counts.
	 *
	 * Each row has `sitechorus_kind` (`post` or `term`), the object's
	 * columns (those of the other kind are null), `sitechorus_of` (the
	 * object asked about), `sitechorus_member` (1 for a member, 0 for a
	 * parent), `sitechorus_edition` (the member's edition in the index),
	 * `sitechorus_marks` (a post's "Leave out of" marks, comma-separated
	 * market language IDs, or null), `sitechorus_same_path` (the editions
	 * with another published post at a post's path, or another term at a
	 * term's, where a language shows market pages, as
	 * `Markets\SamePath::select_in()` names them, or null),
	 * `sitechorus_own` (a term's stored own count, or null) and
	 * `sitechorus_edition_term`/`sitechorus_edition_slug` (one edition
	 * relationship, or null). An object without a group is its only member;
	 * objects without an index row are left out. Not cached: callers cache
	 * with last_changed().
	 *
	 * @param int[] $post_ids Post IDs.
	 * @phpstan-param list<int> $post_ids
	 * @param int[] $term_ids Term IDs.
	 * @phpstan-param list<int> $term_ids
	 * @return list<array<string,mixed>>
	 */
	public function counterparts( array $post_ids, array $term_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		$term_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_ids ) ) ) );
		$parts    = array();
		$values   = array();

		if ( array() !== $post_ids ) {
			list( $members, $member_values ) = $this->members_of( ObjectRef::POST, $post_ids );

			$parts[] = "SELECT 'post' AS sitechorus_kind, g.of_id AS sitechorus_of, o.own AS sitechorus_member, g.member_edition AS sitechorus_edition, g.member_role AS sitechorus_role,
					( SELECT GROUP_CONCAT( mk.meta_value ) FROM %i AS mk WHERE mk.post_id = p.ID AND mk.meta_key = %s ) AS sitechorus_marks, NULL /* sitechorus_same_path */ AS sitechorus_same_path,
					NULL AS sitechorus_own, et.term_id AS sitechorus_edition_term, et.slug AS sitechorus_edition_slug, " . self::POST_SELECT . ', ' . self::TERM_NULLS . "
				FROM {$members} AS g
				INNER JOIN %i AS mp ON mp.ID = g.member_id
				INNER JOIN " . self::OWN_AND_PARENT . ' AS o
				INNER JOIN %i AS p ON p.ID = IF( o.own = 1, mp.ID, mp.post_parent )
				LEFT JOIN ( %i AS er
					INNER JOIN %i AS ett ON ett.term_taxonomy_id = er.term_taxonomy_id AND ett.taxonomy = %s
					INNER JOIN %i AS et ON et.term_id = ett.term_id
				) ON er.object_id = p.ID';
			$values  = array_merge(
				$values,
				array( $this->db->postmeta, GroupMeta::NOT_IN_MARKET ),
				$member_values,
				array(
					$this->db->posts,
					$this->db->posts,
					$this->db->term_relationships,
					$this->db->term_taxonomy,
					EditionTerms::POST_TAXONOMY,
					$this->db->terms,
				)
			);
		}//end if

		if ( array() !== $term_ids ) {
			list( $members, $member_values ) = $this->members_of( ObjectRef::TERM, $term_ids );

			$parts[] = "SELECT 'term' AS sitechorus_kind, g.of_id AS sitechorus_of, o.own AS sitechorus_member, g.member_edition AS sitechorus_edition, g.member_role AS sitechorus_role,
					NULL AS sitechorus_marks, NULL /* sitechorus_same_term_path */ AS sitechorus_same_path, om.meta_value AS sitechorus_own, et.term_id AS sitechorus_edition_term, et.slug AS sitechorus_edition_slug, " . self::POST_NULLS . ', ' . self::TERM_SELECT . "
				FROM {$members} AS g
				INNER JOIN %i AS mtt ON mtt.term_id = g.member_id
				INNER JOIN " . self::OWN_AND_PARENT . ' AS o
				INNER JOIN %i AS tt ON tt.term_id = IF( o.own = 1, mtt.term_id, mtt.parent ) AND STRCMP( tt.taxonomy, mtt.taxonomy ) = 0
				INNER JOIN %i AS t ON t.term_id = tt.term_id
				LEFT JOIN %i AS om ON om.term_id = tt.term_id AND om.meta_key = %s
				LEFT JOIN ( %i AS er
					INNER JOIN %i AS ett ON ett.term_taxonomy_id = er.term_taxonomy_id AND ett.taxonomy = %s
					INNER JOIN %i AS et ON et.term_id = ett.term_id
				) ON er.object_id = tt.term_taxonomy_id';
			$values  = array_merge(
				$values,
				$member_values,
				array(
					$this->db->term_taxonomy,
					$this->db->term_taxonomy,
					$this->db->terms,
					$this->db->termmeta,
					OwnCounts::META,
					$this->db->term_relationships,
					$this->db->term_taxonomy,
					EditionTerms::TERM_TAXONOMY,
					$this->db->terms,
				)
			);
		}//end if

		if ( array() === $parts ) {
			return array();
		}

		$sql = isset( $parts[1] ) ? $parts[0] . ' UNION ALL ' . $parts[1] : $parts[0];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table; callers cache with last_changed().
		$sql  = SamePath::select_terms_in( SamePath::select_in( (string) $this->db->prepare( $sql, ...$values ), 'p', count( $post_ids ) ), 't', 'tt', count( $term_ids ) );
		$rows = $this->db->get_results( $sql, ARRAY_A );
		// phpcs:enable

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * A derived table of the members of objects' groups, for a prepared
	 * query: `of_id` (the object asked about), `member_id`,
	 * `member_edition` and `member_role`. An object without a group is its only member;
	 * objects without an index row are left out. The two parts use the
	 * primary key and the group index.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int[]  $ids  Object IDs, not empty.
	 * @phpstan-param non-empty-list<int> $ids
	 * @return array{0:literal-string,1:list<int|string>} SQL with placeholders, and their values.
	 */
	private function members_of( string $kind, array $ids ): array {
		$in  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql = "( SELECT s.object_id AS of_id, m.object_id AS member_id, m.edition AS member_edition, m.role AS member_role
				FROM %i AS s
				INNER JOIN %i AS m ON m.object_type = s.object_type AND m.group_id = s.group_id
				WHERE s.object_type = %s AND s.group_id <> '' AND s.object_id IN ({$in})
			UNION ALL
			SELECT s.object_id, s.object_id, s.edition, s.role
				FROM %i AS s
				WHERE s.object_type = %s AND s.group_id = '' AND s.object_id IN ({$in}) )";

		return array( $sql, array_merge( array( $this->name(), $this->name(), $kind ), $ids, array( $this->name(), $kind ), $ids ) );
	}

	/**
	 * Objects with every member of their groups (themselves included), each
	 * member's edition and role and, for posts, its publication state and
	 * the cached state of its record, in one query: what a list table's
	 * language column needs for a page of rows. A group's original and an
	 * object without a group have no record. Objects without an index row
	 * are left out. Not cached: a list shows each page once.
	 *
	 * @param string $kind    `post` or `term`.
	 * @param int[]  $ids     Object IDs.
	 * @phpstan-param list<int> $ids
	 * @param string $records Name of the records table.
	 * @return list<array{of:int,id:int,edition:string,group:string,role:string,published:bool,trashed:bool,baseline:bool,needs_update:bool,conflicts:int}>
	 */
	public function list_states( string $kind, array $ids, string $records ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$post = ObjectRef::POST === $kind;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own tables for one page of a list.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT g.of_id, g.member_id, g.member_edition, g.member_group, g.member_role, p.post_status, r.baseline_id, r.needs_update, r.conflicts
				FROM (
					SELECT s.object_id AS of_id, m.object_id AS member_id, m.edition AS member_edition, m.group_id AS member_group, m.role AS member_role
						FROM %i AS s
						INNER JOIN %i AS m ON m.object_type = s.object_type AND m.group_id = s.group_id
						WHERE s.object_type = %s AND s.group_id <> '' AND s.object_id IN ({$in})
					UNION ALL
					SELECT s.object_id, s.object_id, s.edition, s.group_id, s.role
						FROM %i AS s
						WHERE s.object_type = %s AND s.group_id = '' AND s.object_id IN ({$in})
				) AS g
				LEFT JOIN %i AS p ON %d = 1 AND p.ID = g.member_id
				LEFT JOIN %i AS r ON %d = 1 AND r.target_id = g.member_id AND g.member_group <> '' AND g.member_role <> 'original'
				ORDER BY g.of_id, g.member_id",
				...array_merge(
					array( $this->name(), $this->name(), $kind ),
					$ids,
					array( $this->name(), $kind ),
					$ids,
					array( $this->db->posts, $post ? 1 : 0, $records, $post ? 1 : 0 )
				)
			),
			ARRAY_A
		);
		// phpcs:enable

		$states = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$states[] = array(
				'of'           => (int) $row['of_id'],
				'id'           => (int) $row['member_id'],
				'edition'      => (string) $row['member_edition'],
				'group'        => (string) $row['member_group'],
				'role'         => (string) $row['member_role'],
				'published'    => ! $post || 'publish' === $row['post_status'],
				'trashed'      => $post && 'trash' === $row['post_status'],
				'baseline'     => '' !== (string) ( $row['baseline_id'] ?? '' ),
				'needs_update' => (bool) (int) ( $row['needs_update'] ?? 0 ),
				'conflicts'    => (int) ( $row['conflicts'] ?? 0 ),
			);
		}

		return $states;
	}

	/**
	 * Group rows of objects, their members and the members' edition terms by
	 * object key.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with `object_type`, `object_id`, `edition`, `member`, `member_edition`, `post_status`, `edition_term` and `edition_slug`, and optionally `member_role`, `member_marks`, `member_same_path`, `member_same_term_path`, `member_lists`, `member_term_taxonomy_id`, `term_edition_term`, `term_edition_slug` and the `term_*` columns of the term's row.
	 * @return array<string,LinkCandidates>
	 */
	public static function candidates_from_rows( array $rows ): array {
		$found = array();

		foreach ( $rows as $row ) {
			if ( null === ( $row['object_type'] ?? null ) || null === ( $row['member'] ?? null ) ) {
				continue;
			}

			$kind   = (string) $row['object_type'];
			$key    = $kind . ':' . (int) $row['object_id'];
			$member = (int) $row['member'];

			$found[ $key ] ??= array(
				'edition'       => (string) $row['edition'],
				'members'       => array(),
				'post_editions' => array(),
				'term_editions' => array(),
				'terms'         => array(),
			);

			$known = false;
			foreach ( $found[ $key ]['members'] as $existing ) {
				$known = $known || $existing['id'] === $member;
			}

			if ( ! $known ) {
				$found[ $key ]['members'][] = array(
					'id'        => $member,
					'edition'   => (string) $row['member_edition'],
					'status'    => null === $row['post_status'] ? null : (string) $row['post_status'],
					'role'      => (string) ( $row['member_role'] ?? '' ),
					'marks'     => self::marks_from( $row['member_marks'] ?? null ),
					'same_path' => self::marks_from( $row[ ObjectRef::TERM === $kind ? 'member_same_term_path' : 'member_same_path' ] ?? null ),
					'lists'     => ObjectRef::TERM === $kind && null !== ( $row['member_lists'] ?? null ) ? 1 === (int) $row['member_lists'] : null,
				);
			}

			if ( ObjectRef::POST === $kind ) {
				$found[ $key ]['post_editions'][ $member ] ??= array();

				if ( null !== $row['edition_term'] ) {
					$found[ $key ]['post_editions'][ $member ][ (int) $row['edition_term'] ] = (string) $row['edition_slug'];
				}
			} elseif ( null !== ( $row['member_term_taxonomy_id'] ?? null ) ) {
				$term_taxonomy_id = (int) $row['member_term_taxonomy_id'];

				$found[ $key ]['term_editions'][ $term_taxonomy_id ] ??= array();

				if ( null !== ( $row['term_edition_term'] ?? null ) ) {
					$found[ $key ]['term_editions'][ $term_taxonomy_id ][ (int) $row['term_edition_term'] ] = (string) $row['term_edition_slug'];
				}

				if ( null !== ( $row['term_slug'] ?? null ) ) {
					$found[ $key ]['terms'][ $member ] = array(
						'term_id'          => $member,
						'name'             => (string) $row['term_name'],
						'slug'             => (string) $row['term_slug'],
						'term_group'       => (int) $row['term_group'],
						'term_taxonomy_id' => $term_taxonomy_id,
						'taxonomy'         => (string) $row['term_taxonomy'],
						'description'      => (string) $row['term_description'],
						'parent'           => (int) $row['term_parent'],
						'count'            => (int) $row['term_count'],
					);
				}
			}//end if
		}//end foreach

		return $found;
	}

	/**
	 * The language IDs of a post's "Leave out of" marks, or those with
	 * another post at its path, from a query's comma-separated list (null
	 * when it has none).
	 *
	 * @param mixed $value Column value.
	 * @return list<string>
	 */
	public static function marks_from( mixed $value ): array {
		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}

		return array_values( array_unique( array_filter( explode( ',', $value ), static fn ( string $id ): bool => '' !== $id ) ) );
	}

	/**
	 * Whether the index table exists, so queries may join it: the editions
	 * migration has run.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		return (int) get_option( SchemaManager::VERSION_OPTION, 0 ) >= ( new EditionsMigration() )->version();
	}

	/**
	 * Last-changed time of the index, for cache keys.
	 *
	 * @return string
	 */
	public static function last_changed(): string {
		return wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Mark the index as changed, so cached lookups expire, and drop the
	 * groups and the market answers this request remembered: a page that is
	 * linked, unlinked or moved to another language counts at once.
	 */
	public static function changed(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
		Counterparts::forget();
		MarketPages::forget();
		MarketTerms::forget();
	}

	/**
	 * An object's row, or null.
	 *
	 * @param ObjectRef $ref Object.
	 * @return array{object_type:string,object_id:int,edition:string,subtype:string,group_id:string,role:string}|null
	 */
	public function find( ObjectRef $ref ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT object_type, object_id, edition, subtype, group_id, role FROM %i WHERE object_type = %s AND object_id = %d', $this->name(), $ref->kind, $ref->id ), ARRAY_A );

		return is_array( $row ) ? self::typed_row( $row ) : null;
	}

	/**
	 * The post types or taxonomies among some that have translations or
	 * adapted versions.
	 *
	 * @param string   $kind     `post` or `term`.
	 * @param string[] $subtypes Post types or taxonomies.
	 * @phpstan-param list<string> $subtypes
	 * @return list<string>
	 */
	public function translated_subtypes( string $kind, array $subtypes ): array {
		if ( array() === $subtypes ) {
			return array();
		}

		$list = implode( ', ', array_fill( 0, count( $subtypes ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Reads SiteChorus's own index table; the list holds one placeholder per type.
		$found = $this->db->get_col( $this->db->prepare( "SELECT DISTINCT subtype FROM %i WHERE object_type = %s AND role IN ('translation', 'adaptation') AND subtype IN ({$list})", $this->name(), $kind, ...$subtypes ) );

		return array_values( array_intersect( $subtypes, array_map( 'strval', $found ) ) );
	}

	/**
	 * Every row, in key order. For checks and tests on small sites.
	 *
	 * @return list<array{object_type:string,object_id:int,edition:string,subtype:string,group_id:string,role:string}>
	 */
	public function all(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT object_type, object_id, edition, subtype, group_id, role FROM %i ORDER BY object_type, object_id', $this->name() ), ARRAY_A );

		return array_map( array( self::class, 'typed_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Number of rows.
	 *
	 * @return int
	 */
	public function count(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads SiteChorus's own index table.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->name() ) );
	}

	/**
	 * Compare the table with what the taxonomies and meta say, and replace
	 * its contents unless this is a dry run.
	 *
	 * @param string[] $post_types Translatable post types.
	 * @phpstan-param list<string> $post_types
	 * @param string[] $taxonomies Translatable taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @param bool     $dry_run    Only report.
	 * @return array{rows_before:int,rows_after:int,added:int,removed:int,changed:int}
	 */
	public function rebuild( array $post_types, array $taxonomies, bool $dry_run ): array {
		$expected = $this->expected_rows_sql( $post_types, $taxonomies );
		$table    = (string) $this->db->prepare( '%i', $this->name() );
		$same_key = 'BINARY i.object_type = BINARY e.object_type AND i.object_id = e.object_id';

		// The derived rows come from core tables whose collation may differ from this table's, so text is compared as binary.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compares SiteChorus's own derived table with the rows it should hold.
		$after   = (int) $this->db->get_var( "SELECT COUNT(*) FROM ({$expected}) AS e" );
		$added   = (int) $this->db->get_var( "SELECT COUNT(*) FROM ({$expected}) AS e LEFT JOIN {$table} AS i ON {$same_key} WHERE i.object_id IS NULL" );
		$removed = (int) $this->db->get_var( "SELECT COUNT(*) FROM {$table} AS i LEFT JOIN ({$expected}) AS e ON {$same_key} WHERE e.object_id IS NULL" );
		$changed = (int) $this->db->get_var( "SELECT COUNT(*) FROM ({$expected}) AS e INNER JOIN {$table} AS i ON {$same_key} WHERE BINARY i.edition <> BINARY e.edition OR BINARY i.subtype <> BINARY e.subtype OR BINARY i.group_id <> BINARY e.group_id OR BINARY i.role <> BINARY e.role" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$report = array(
			'rows_before' => $this->count(),
			'rows_after'  => $after,
			'added'       => $added,
			'removed'     => $removed,
			'changed'     => $changed,
		);

		if ( ! $dry_run ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Replaces SiteChorus's own derived table.
			$this->db->query( $this->db->prepare( 'DELETE FROM %i', $this->name() ) );
			$this->db->query( "INSERT INTO {$table} (object_type, object_id, edition, subtype, group_id, role) {$expected}" );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::changed();
		}

		return $report;
	}

	/**
	 * SELECT of the rows the table should hold, built from prepared parts.
	 *
	 * @param string[] $post_types Translatable post types.
	 * @phpstan-param list<string> $post_types
	 * @param string[] $taxonomies Translatable taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @return string
	 */
	private function expected_rows_sql( array $post_types, array $taxonomies ): string {
		$db = $this->db;

		$posts = (string) $db->prepare(
			'SELECT %s AS object_type, p.ID AS object_id, MIN(t.slug) AS edition, p.post_type AS subtype, COALESCE(MAX(g.meta_value), %s) AS group_id, COALESCE(MAX(r.meta_value), %s) AS role
			FROM %i AS p
			INNER JOIN %i AS tr ON tr.object_id = p.ID
			INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
			INNER JOIN %i AS t ON t.term_id = tt.term_id
			LEFT JOIN %i AS g ON g.post_id = p.ID AND g.meta_key = %s
			LEFT JOIN %i AS r ON r.post_id = p.ID AND r.meta_key = %s',
			ObjectRef::POST,
			'',
			'',
			$db->posts,
			$db->term_relationships,
			$db->term_taxonomy,
			EditionTerms::POST_TAXONOMY,
			$db->terms,
			$db->postmeta,
			GroupMeta::GROUP,
			$db->postmeta,
			GroupMeta::ROLE
		);

		$terms = (string) $db->prepare(
			'SELECT %s AS object_type, tt.term_id AS object_id, MIN(et.slug) AS edition, tt.taxonomy AS subtype, COALESCE(MAX(g.meta_value), %s) AS group_id, COALESCE(MAX(r.meta_value), %s) AS role
			FROM %i AS tt
			INNER JOIN %i AS tr ON tr.object_id = tt.term_taxonomy_id
			INNER JOIN %i AS ett ON ett.term_taxonomy_id = tr.term_taxonomy_id AND ett.taxonomy = %s
			INNER JOIN %i AS et ON et.term_id = ett.term_id
			LEFT JOIN %i AS g ON g.term_id = tt.term_id AND g.meta_key = %s
			LEFT JOIN %i AS r ON r.term_id = tt.term_id AND r.meta_key = %s',
			ObjectRef::TERM,
			'',
			'',
			$db->term_taxonomy,
			$db->term_relationships,
			$db->term_taxonomy,
			EditionTerms::TERM_TAXONOMY,
			$db->terms,
			$db->termmeta,
			GroupMeta::GROUP,
			$db->termmeta,
			GroupMeta::ROLE
		);

		return $posts . ' WHERE p.post_type IN (' . $this->in_list( $post_types ) . ') GROUP BY p.ID, p.post_type'
			. ' UNION ALL '
			. $terms . ' WHERE tt.taxonomy IN (' . $this->in_list( $taxonomies ) . ') GROUP BY tt.term_id, tt.taxonomy';
	}

	/**
	 * Values for an IN list, prepared with one placeholder each; a quoted
	 * empty string when there are none.
	 *
	 * @param string[] $values Post type or taxonomy names.
	 * @phpstan-param list<string> $values
	 * @return string
	 */
	private function in_list( array $values ): string {
		$values = array() === $values ? array( '' ) : array_values( $values );

		return (string) $this->db->prepare( implode( ', ', array_fill( 0, count( $values ), '%s' ) ), ...$values );
	}

	/**
	 * A row with typed values.
	 *
	 * @param array<mixed> $row Raw row.
	 * @return array{object_type:string,object_id:int,edition:string,subtype:string,group_id:string,role:string}
	 */
	private static function typed_row( array $row ): array {
		return array(
			'object_type' => (string) $row['object_type'],
			'object_id'   => (int) $row['object_id'],
			'edition'     => (string) $row['edition'],
			'subtype'     => (string) $row['subtype'],
			'group_id'    => (string) $row['group_id'],
			'role'        => (string) $row['role'],
		);
	}
}
