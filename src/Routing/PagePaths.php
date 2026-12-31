<?php
/**
 * Page paths per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Storage\IndexTable;

/**
 * WordPress finds pages, and posts of other hierarchical types, by their
 * path (`get_page_by_path()`), which knows nothing of editions: with `blog`
 * in English and German it would serve one of them at both addresses. On
 * the front end SiteChorus resolves the path before the main query runs:
 * in the request edition first (a market language then tries the languages
 * it shows market pages from, and a post kept only in one of them after
 * those of all of them, as it is in no other market's way), then in the
 * other editions the visitor may see (the address check then redirects to
 * the object's own address), and hands WordPress the ID it found. Where
 * permalinks are the slug alone, a page and a post can have the same path.
 * Within a language the page answers, as in WordPress, but a post of the
 * request edition is never hidden behind another edition's page. A private
 * page answers for people who may read it, as in WordPress too. One query
 * on a cold cache, none warm.
 */
final class PagePaths {

	/**
	 * Cache group for resolved paths.
	 */
	private const CACHE_GROUP = 'sitechorus_paths';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'request', array( self::class, 'resolve_request' ), 10, 1 );
	}

	/**
	 * Resolve a page path, or the path of a hierarchical post type, in the
	 * request edition.
	 *
	 * @param mixed $query_vars Query variables.
	 * @return mixed
	 */
	public static function resolve_request( mixed $query_vars ): mixed {
		if ( ! is_array( $query_vars ) || isset( $query_vars['error'] ) || ! RequestContext::is_front() || ! IndexTable::is_ready() ) {
			return $query_vars;
		}

		$types = new TranslatableTypes();

		if ( is_string( $query_vars['pagename'] ?? null ) && '' !== $query_vars['pagename'] && $types->is_post_type( 'page' ) && empty( $query_vars['post_type'] ) ) {
			$found = self::find( $query_vars['pagename'], 'page', CurrentRequest::edition()->id, self::may_read_private( 'page' ) );

			if ( $found['id'] > 0 ) {
				unset( $query_vars['pagename'] );
				$query_vars[ 'page' === $found['type'] ? 'page_id' : 'p' ] = $found['id'];
			}

			return $query_vars;
		}

		$post_type = $query_vars['post_type'] ?? null;
		$object    = is_string( $post_type ) ? get_post_type_object( $post_type ) : null;

		if ( null === $object || ! $object->hierarchical || ! $types->is_post_type( $object->name ) ) {
			return $query_vars;
		}

		// WordPress asks for a type without a query variable of its own by `pagename`, and treats its posts as pages.
		$own  = is_string( $object->query_var ) && '' !== $object->query_var ? $object->query_var : null;
		$path = $query_vars[ $own ?? 'pagename' ] ?? null;

		if ( ! is_string( $path ) || '' === $path ) {
			return $query_vars;
		}

		$id = self::find( $path, $object->name, CurrentRequest::edition()->id, self::may_read_private( $object->name ) )['id'];

		if ( $id > 0 ) {
			unset( $query_vars[ $own ?? 'pagename' ], $query_vars['name'] );
			$query_vars[ null === $own ? 'page_id' : 'p' ] = $id;
		}

		return $query_vars;
	}

	/**
	 * Whether the current user may read every private post of a type, which
	 * WordPress shows them at its address.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	private static function may_read_private( string $post_type ): bool {
		$object = get_post_type_object( $post_type );

		return null !== $object && is_user_logged_in() && current_user_can( $object->cap->read_private_posts );
	}

	/**
	 * The post at a path, of the editions the visitor may see: a published
	 * one first (the request edition's, else the nearest one a market
	 * language shows market pages from, else one kept only in an edition it
	 * shows them from, else another edition's), else the request edition's,
	 * else 0. At a page's path it may be a post (`path_types()`), published
	 * in one of the languages this address reaches.
	 *
	 * @param string $path      Path, such as `about/team`.
	 * @param string $post_type Post type.
	 * @param string $edition   Edition ID.
	 * @return int
	 */
	public static function resolve( string $path, string $post_type, string $edition ): int {
		return self::find( $path, $post_type, $edition )['id'];
	}

	/**
	 * The post types that share their paths with a post type, itself among
	 * them: pages and posts where permalinks are the slug alone
	 * (`/%postname%/`, or that after `/index.php`), since both then answer
	 * at `/<slug>/`.
	 *
	 * @param string $post_type Post type.
	 * @return list<string>
	 */
	public static function path_types( string $post_type ): array {
		$shared    = array( 'page', 'post' );
		$structure = (string) preg_replace( '#^/*index\.php/#', '', (string) get_option( 'permalink_structure' ) );

		return in_array( $post_type, $shared, true ) && '%postname%' === trim( $structure, '/' ) ? $shared : array( $post_type );
	}

	/**
	 * The post at a path and its type, as `resolve()` finds it. The number
	 * after the prefix of the cache key names the rule (`look_up()`), so
	 * answers found by an earlier rule are not read.
	 *
	 * @param string $path          Path.
	 * @param string $post_type     Post type.
	 * @param string $edition       Edition ID.
	 * @param bool   $reads_private Whether a private post of the type counts as a published one, for someone who may read it.
	 * @return array{id:int,type:string}
	 */
	private static function find( string $path, string $post_type, string $edition, bool $reads_private = false ): array {
		$path  = str_replace( array( '%2F', '%20' ), array( '/', ' ' ), rawurlencode( urldecode( $path ) ) );
		$parts = array_values( array_filter( array_map( 'sanitize_title_for_query', explode( '/', trim( $path, '/' ) ) ), static fn ( string $part ): bool => '' !== $part ) );

		if ( array() === $parts ) {
			return array(
				'id'   => 0,
				'type' => $post_type,
			);
		}

		// Only a page without a parent has a path a post can have.
		$types     = 1 === count( $parts ) ? self::path_types( $post_type ) : array( $post_type );
		$document  = EditionUrls::current()->document();
		$hides     = RequestContext::hides_hidden_editions();
		$hidden    = $hides ? self::hidden_editions() : array();
		$asked     = $document->find( $edition );
		$order     = null === $asked ? array( $edition ) : MarketPages::lookup_order( $asked, $document, $hides );
		$cache_key = 'path:2:' . md5( implode( '/', $parts ) . '|' . $post_type . '|' . implode( ',', $types ) . '|' . implode( ',', $order ) . '|' . implode( ',', $hidden ) . ( $reads_private ? '|private' : '' ) ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) && is_int( $cached['id'] ?? null ) && is_string( $cached['type'] ?? null ) ) {
			return array(
				'id'   => $cached['id'],
				'type' => $cached['type'],
			);
		}

		$found = self::look_up( $parts, $post_type, $types, $order, $hidden, $reads_private );

		wp_cache_set( $cache_key, $found, self::CACHE_GROUP );

		return $found;
	}

	/**
	 * Find the post at a path with one query.
	 *
	 * @param array  $parts         Path parts.
	 * @param string $post_type     Post type.
	 * @param array  $types         Post types found at the path, the one asked for among them.
	 * @param array  $order         Editions preferred, nearest first.
	 * @param array  $hidden        Editions left out.
	 * @param bool   $reads_private Whether a private post of the type asked for counts as a published one.
	 * @phpstan-param list<string> $parts
	 * @phpstan-param list<string> $types
	 * @phpstan-param list<string> $order
	 * @phpstan-param list<string> $hidden
	 * @return array{id:int,type:string}
	 */
	private static function look_up( array $parts, string $post_type, array $types, array $order, array $hidden, bool $reads_private ): array {
		global $wpdb;

		$main = EditionUrls::current()->document()->main()->id;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Replaces get_page_by_path() for the main query; cached above. The placeholder lists are built from the numbers of types and parts.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_name, p.post_parent, p.post_status, p.post_type, COALESCE(ei.edition, %s) AS edition, ei.role
				FROM {$wpdb->posts} AS p
				LEFT JOIN %i AS ei ON ei.object_type = 'post' AND ei.object_id = p.ID
				WHERE p.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND p.post_name IN (' . implode( ', ', array_fill( 0, count( $parts ), '%s' ) ) . ')',
				$main,
				( new IndexTable() )->name(),
				...$types,
				...$parts
			),
			ARRAY_A
		);
		// phpcs:enable

		$pages = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pages[ (int) $row['ID'] ] = array(
				'name'      => (string) $row['post_name'],
				'parent'    => (int) $row['post_parent'],
				'edition'   => (string) $row['edition'],
				'only'      => GroupMeta::ROLE_MARKET_ONLY === $row['role'],
				'type'      => (string) $row['post_type'],
				'published' => 'publish' === $row['post_status'] || ( $reads_private && 'private' === $row['post_status'] && $post_type === $row['post_type'] ),
			);
		}

		$leaf  = $parts[ count( $parts ) - 1 ];
		$best  = -1;
		$found = array(
			'id'   => 0,
			'type' => $post_type,
		);

		// A published page first (the preferred editions' in their order, then
		// those kept only in one of them, else another edition's), else an
		// unpublished one in the same order; within an edition the type asked
		// for, then the first found.
		$steps    = count( $order );
		$nearness = array_combine( $order, range( 2 * $steps, $steps + 1 ) );
		$kept     = array( $order[0] => 2 * $steps ) + array_combine( $order, range( $steps, 1 ) );

		foreach ( $pages as $id => $page ) {
			if ( $page['name'] !== $leaf || in_array( $page['edition'], $hidden, true ) || ! self::path_matches( $pages, $id, $parts ) ) {
				continue;
			}

			// A post at a page's path counts where its own address is found: published, in an edition this address reaches.
			if ( $page['type'] !== $post_type && ! ( $page['published'] && isset( $nearness[ $page['edition'] ] ) ) ) {
				continue;
			}

			$near = $page['only'] ? $kept : $nearness;
			$rank = 2 * ( ( $page['published'] ? 2 * $steps + 1 : 0 ) + ( $near[ $page['edition'] ] ?? 0 ) ) + ( $page['type'] === $post_type ? 1 : 0 );

			if ( $rank > $best ) {
				$best  = $rank;
				$found = array(
					'id'   => $id,
					'type' => $page['type'],
				);
			}
		}//end foreach

		return $found;
	}

	/**
	 * Whether a post's chain of parents spells the whole path.
	 *
	 * @param array<int,array{name:string,parent:int,edition:string,only:bool,type:string,published:bool}> $pages Candidates by ID.
	 * @param int                                                                                          $id    Post ID.
	 * @param array                                                                                        $parts Path parts.
	 * @phpstan-param list<string> $parts
	 * @return bool
	 */
	private static function path_matches( array $pages, int $id, array $parts ): bool {
		for ( $index = count( $parts ) - 1; $index >= 0; --$index ) {
			if ( ! isset( $pages[ $id ] ) || $pages[ $id ]['name'] !== $parts[ $index ] ) {
				return false;
			}

			$id = $pages[ $id ]['parent'];
		}

		return 0 === $id;
	}

	/**
	 * Hidden editions.
	 *
	 * @return list<string>
	 */
	private static function hidden_editions(): array {
		$hidden = array();

		foreach ( EditionUrls::current()->document()->all() as $edition ) {
			if ( ! $edition->is_live() ) {
				$hidden[] = $edition->id;
			}
		}

		return $hidden;
	}
}
