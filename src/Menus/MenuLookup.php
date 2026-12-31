<?php
/**
 * What rendering a menu in an edition needs, in one query.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Menus;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Markets\SamePath;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Storage\IndexTable;
use WP_Term;
use wpdb;

/**
 * For a menu shown in an edition: its version in that edition (with the
 * term row, so WordPress loads nothing more for it), the version link of
 * the menu itself, and for every item of the menu that is shown (the
 * version, else the menu) its parent item and the linked post or term with every member of its
 * group, each member's edition, status and role and what the market rule
 * reads: a post's "Leave out of" marks and the editions with another post
 * at its path, and, in a language that shows archives of others, the
 * editions with another term at a term's path and whether the term holds a
 * post listed there. With it come the posts' edition relationships. One
 * query, kept in the object cache until posts, terms or the index change.
 * It takes the place of the query that loads the editions of a menu's
 * posts.
 *
 * @phpstan-type Member array{id:int,edition:string,status:string|null,role:string,marks:list<string>,same_path:list<string>,lists:bool|null}
 * @phpstan-type Item array{kind:string,object:int,type:string,indexed:bool,members:list<Member>}
 * @phpstan-type Facts array{version:array<string,mixed>|null,own:array{menu:int,edition:string}|null,menu_tt:int,parents:array<int,int>,items:array<int,Item>,post_editions:array<int,array<int,string>>}
 */
final class MenuLookup {

	/**
	 * Database connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $index;

	/**
	 * Create the lookup.
	 *
	 * @param wpdb|null       $db    Database connection.
	 * @param IndexTable|null $index Index table.
	 */
	public function __construct( ?wpdb $db = null, ?IndexTable $index = null ) {
		global $wpdb;

		$this->db    = $db ?? $wpdb;
		$this->index = $index ?? new IndexTable( $this->db );
	}

	/**
	 * The facts of a menu shown in an edition, cached.
	 *
	 * @param WP_Term $menu    Menu term.
	 * @param string  $edition Edition ID.
	 * @return array<string,mixed>
	 * @phpstan-return Facts
	 */
	public function facts( WP_Term $menu, string $edition ): array {
		$market  = EditionUrls::current()->document()->find( $edition );
		$hidden  = RequestContext::hides_hidden_editions();
		$archive = MarketTerms::cache_key( $market, $hidden );
		// The prefix names the shape of the entries, so entries of an older shape are not read.
		$key    = 'menu_lookup:' . (int) $menu->term_id . ':' . (int) $menu->term_taxonomy_id . ':' . $edition . ':' . md5( $this->index->name() ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' ) . SamePath::cache_key() . $archive;
		$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) && array_key_exists( 'parents', $cached ) ) {
			/**
			 * Stored by this method.
			 *
			 * @phpstan-var Facts $cached
			 */
			return $cached;
		}

		$facts = $this->query( (int) $menu->term_id, (int) $menu->term_taxonomy_id, $edition, '' === $archive ? null : $market, $hidden );
		wp_cache_set( $key, $facts, IndexTable::CACHE_GROUP );

		return $facts;
	}

	/**
	 * Ask the database.
	 *
	 * @param int          $menu_id      Menu term ID.
	 * @param int          $menu_tt      Menu term taxonomy ID.
	 * @param string       $edition      Edition ID.
	 * @param Edition|null $market       The edition, when it shows archives of others.
	 * @param bool         $hides_hidden Whether hidden editions are left out for the visitor.
	 * @return array<string,mixed>
	 * @phpstan-return Facts
	 */
	private function query( int $menu_id, int $menu_tt, string $edition, ?Edition $market, bool $hides_hidden ): array {
		$db = $this->db;

		// The linked terms' rows, which only such a language's links are compared by.
		$terms = null === $market ? '' : ' LEFT JOIN %i AS mtt ON kind.meta_value = \'taxonomy\' AND mtt.term_id = COALESCE( m.object_id, o.object_id ) LEFT JOIN %i AS mt ON mt.term_id = mtt.term_id';

		// The version's `_sitechorus_menu_of` value is always stored in one
		// form (MenuVersions::of_value()), so it is matched exactly.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One query per menu and edition, cached above; it replaces the query that loaded the editions of a menu's posts.
		$sql = SamePath::select_in(
			(string) $db->prepare(
				"SELECT ver.term_id AS version_id, ver.name AS version_name, ver.slug AS version_slug, ver.term_group AS version_group,
					ver.term_taxonomy_id AS version_tt, ver.description AS version_description, ver.parent AS version_parent, ver.count AS version_count,
					own.meta_value AS own_of,
					rel.object_id AS item_id, par.meta_value AS item_parent, kind.meta_value AS item_type, obj.meta_value AS item_object_type, CAST( oid.meta_value AS UNSIGNED ) AS item_object,
					o.object_id AS indexed, o.edition,
					COALESCE( m.object_id, o.object_id, CAST( oid.meta_value AS UNSIGNED ) ) AS member, COALESCE( m.edition, o.edition ) AS member_edition,
					COALESCE( m.role, o.role ) AS member_role,
					( SELECT GROUP_CONCAT( mk.meta_value ) FROM %i AS mk WHERE kind.meta_value = 'post_type' AND mk.post_id = COALESCE( m.object_id, o.object_id ) AND mk.meta_key = %s ) AS member_marks,
					NULL /* sitechorus_same_path */ AS member_same_path, NULL /* sitechorus_same_term_path */ AS member_same_term_path, NULL /* sitechorus_term_lists */ AS member_lists,
					p.post_status, et.term_id AS edition_term, et.slug AS edition_slug
				FROM ( SELECT 1 AS one ) AS base
				LEFT JOIN (
					SELECT vt.term_id, vt.name, vt.slug, vt.term_group, vtt.term_taxonomy_id, vtt.description, vtt.parent, vtt.count
					FROM %i AS mo
					INNER JOIN %i AS vtt ON vtt.term_id = mo.term_id AND vtt.taxonomy = %s
					INNER JOIN %i AS vt ON vt.term_id = vtt.term_id
					WHERE mo.meta_key = %s AND mo.meta_value = %s
					ORDER BY vt.term_id
					LIMIT 1
				) AS ver ON 1 = 1
				LEFT JOIN %i AS own ON own.term_id = %d AND own.meta_key = %s
				LEFT JOIN %i AS rel ON rel.term_taxonomy_id = COALESCE( ver.term_taxonomy_id, %d )
				LEFT JOIN %i AS par ON par.post_id = rel.object_id AND par.meta_key = '_menu_item_menu_item_parent'
				LEFT JOIN %i AS kind ON kind.post_id = rel.object_id AND kind.meta_key = '_menu_item_type'
				LEFT JOIN %i AS obj ON obj.post_id = rel.object_id AND obj.meta_key = '_menu_item_object'
				LEFT JOIN %i AS oid ON oid.post_id = rel.object_id AND oid.meta_key = '_menu_item_object_id'
				LEFT JOIN %i AS o ON o.object_type = ( CASE kind.meta_value WHEN 'post_type' THEN %s WHEN 'taxonomy' THEN %s ELSE '' END ) AND o.object_id = CAST( oid.meta_value AS UNSIGNED )
				LEFT JOIN %i AS m ON m.object_type = o.object_type AND m.group_id = o.group_id AND o.group_id <> ''
				LEFT JOIN %i AS p ON kind.meta_value = 'post_type' AND p.ID = COALESCE( m.object_id, o.object_id, CAST( oid.meta_value AS UNSIGNED ) )
				LEFT JOIN ( %i AS er
					INNER JOIN %i AS ett ON ett.term_taxonomy_id = er.term_taxonomy_id AND ett.taxonomy = %s
					INNER JOIN %i AS et ON et.term_id = ett.term_id
				) ON kind.meta_value = 'post_type' AND er.object_id = COALESCE( m.object_id, o.object_id, CAST( oid.meta_value AS UNSIGNED ) )" . $terms,
				$db->postmeta,
				GroupMeta::NOT_IN_MARKET,
				$db->termmeta,
				$db->term_taxonomy,
				MenuVersions::TAXONOMY,
				$db->terms,
				MenuVersions::OF_META,
				maybe_serialize( MenuVersions::of_value( $menu_id, $edition ) ),
				$db->termmeta,
				$menu_id,
				MenuVersions::OF_META,
				$db->term_relationships,
				$menu_tt,
				$db->postmeta,
				$db->postmeta,
				$db->postmeta,
				$db->postmeta,
				$this->index->name(),
				ObjectRef::POST,
				ObjectRef::TERM,
				$this->index->name(),
				$db->posts,
				$db->term_relationships,
				$db->term_taxonomy,
				EditionTerms::POST_TAXONOMY,
				$db->terms,
				...( null === $market ? array() : array( $db->term_taxonomy, $db->terms ) )
			),
			'p'
		);

		if ( null !== $market ) {
			$sql = MarketTerms::select_in( SamePath::select_terms_in( $sql, 'mt', 'mtt' ), 'mtt', 'COALESCE( m.edition, o.edition )', $market, $hides_hidden );
		}

		$rows = $db->get_results( $sql, ARRAY_A );
		// phpcs:enable

		return self::facts_from_rows( is_array( $rows ) ? $rows : array(), $menu_tt );
	}

	/**
	 * Turn the query's rows into facts.
	 *
	 * @param array<int,array<string,mixed>> $rows    Rows.
	 * @param int                            $menu_tt Term taxonomy ID of the menu asked for.
	 * @return array<string,mixed>
	 * @phpstan-return Facts
	 */
	public static function facts_from_rows( array $rows, int $menu_tt ): array {
		$facts = array(
			'version'       => null,
			'own'           => null,
			'menu_tt'       => $menu_tt,
			'parents'       => array(),
			'items'         => array(),
			'post_editions' => array(),
		);

		foreach ( $rows as $row ) {
			if ( null === $facts['version'] && null !== ( $row['version_id'] ?? null ) ) {
				$facts['version'] = array(
					'term_id'          => (int) $row['version_id'],
					'name'             => (string) $row['version_name'],
					'slug'             => (string) $row['version_slug'],
					'term_group'       => (int) $row['version_group'],
					'term_taxonomy_id' => (int) $row['version_tt'],
					'taxonomy'         => MenuVersions::TAXONOMY,
					'description'      => (string) $row['version_description'],
					'parent'           => (int) $row['version_parent'],
					'count'            => (int) $row['version_count'],
				);
				$facts['menu_tt'] = (int) $row['version_tt'];
			}

			if ( null === $facts['own'] && is_string( $row['own_of'] ?? null ) ) {
				$facts['own'] = MenuVersions::read_of( maybe_unserialize( $row['own_of'] ) );
			}

			$item = (int) ( $row['item_id'] ?? 0 );
			$type = (string) ( $row['item_type'] ?? '' );

			if ( $item > 0 ) {
				$facts['parents'][ $item ] = (int) ( $row['item_parent'] ?? 0 );
			}

			if ( $item <= 0 || ! in_array( $type, array( 'post_type', 'taxonomy' ), true ) || (int) $row['item_object'] <= 0 ) {
				continue;
			}

			$facts['items'][ $item ] ??= array(
				'kind'    => 'post_type' === $type ? ObjectRef::POST : ObjectRef::TERM,
				'object'  => (int) $row['item_object'],
				'type'    => (string) $row['item_object_type'],
				'indexed' => null !== $row['indexed'],
				'members' => array(),
			);

			$member = (int) $row['member'];
			$known  = false;

			foreach ( $facts['items'][ $item ]['members'] as $existing ) {
				$known = $known || $existing['id'] === $member;
			}

			if ( ! $known && $member > 0 ) {
				$facts['items'][ $item ]['members'][] = array(
					'id'        => $member,
					'edition'   => (string) ( $row['member_edition'] ?? '' ),
					'status'    => 'post_type' === $type ? ( null === $row['post_status'] ? 'missing' : (string) $row['post_status'] ) : null,
					'role'      => (string) ( $row['member_role'] ?? '' ),
					'marks'     => IndexTable::marks_from( $row['member_marks'] ?? null ),
					'same_path' => IndexTable::marks_from( $row[ 'taxonomy' === $type ? 'member_same_term_path' : 'member_same_path' ] ?? null ),
					'lists'     => 'taxonomy' === $type && null !== ( $row['member_lists'] ?? null ) ? 1 === (int) $row['member_lists'] : null,
				);
			}

			if ( 'post_type' === $type && $member > 0 ) {
				$facts['post_editions'][ $member ] ??= array();

				if ( null !== $row['edition_term'] ) {
					$facts['post_editions'][ $member ][ (int) $row['edition_term'] ] = (string) $row['edition_slug'];
				}
			}
		}//end foreach

		return $facts;
	}
}
