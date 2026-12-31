<?php
/**
 * Facts about the page being served, for search engine rules.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Markets\SamePath;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_User;

/**
 * What a front-end page is, computed once per request after the main query:
 *
 * - `stand_in`: the page shows another edition's front page or posts page in
 *   place of the request edition's missing one (content policy `fallback`);
 * - `own_content`: for archives (home with latest posts, posts page, term,
 *   post type and author archives; not their feeds), whether the whole
 *   archive, across all its pages, lists at least one published item of the
 *   request edition; null for every other request.
 *
 * Items of post types without editions belong to every edition, so they
 * count as its own, and so do a market language's market pages.
 * `own_content` costs nothing when the page lists an item
 * of its own, or lists nothing at all. Otherwise an archive of a translatable
 * taxonomy reads the term's own counts (`OwnCounts`, term meta; in a
 * market language `Markets\MarketTerms`), and the other archives ask one
 * cached `EXISTS` query (post types, status, author and edition; other query changes by
 * themes and plugins are not taken into account). Immutable.
 */
final class PageFacts {

	/**
	 * Facts of the main query they were computed for.
	 *
	 * @var PageFacts|null
	 */
	private static ?PageFacts $current = null;

	/**
	 * Main query the facts were computed for.
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $query = null;

	/**
	 * Create the facts.
	 *
	 * @param bool      $stand_in    Whether the page stands in for a missing front page or posts page.
	 * @param bool|null $own_content For archives, whether they list an item of their own; else null.
	 */
	public function __construct( public readonly bool $stand_in, public readonly ?bool $own_content ) {
	}

	/**
	 * The facts of the current front-end request. Before the main query has
	 * run, and outside the front end, nothing is known: not a stand-in, no
	 * archive (not remembered).
	 *
	 * @return self
	 */
	public static function current(): self {
		global $wp_the_query;

		if ( ! RequestContext::is_front() || ! $wp_the_query instanceof WP_Query || ! is_array( $wp_the_query->posts ) ) {
			return new self( false, null );
		}

		if ( null === self::$current || self::$query !== $wp_the_query ) {
			self::$current = self::of( $wp_the_query );
			self::$query   = $wp_the_query;
		}

		return self::$current;
	}

	/**
	 * Forget the facts, as a new request would.
	 */
	public static function forget(): void {
		self::$current = null;
		self::$query   = null;
	}

	/**
	 * Compute the facts of a main query.
	 *
	 * @param WP_Query $query Main query that has run.
	 * @return self
	 */
	public static function of( WP_Query $query ): self {
		$edition  = CurrentRequest::edition()->id;
		$queried  = $query->get_queried_object();
		$stand_in = $queried instanceof WP_Post && ( $query->is_front_page() || $query->is_home() ) && FrontPages::is_fallback_stand_in( $queried, $edition );

		return new self( $stand_in, self::own_content( $query, $edition ) );
	}

	/**
	 * Whether an archive lists an item of its own edition, or null when the
	 * query is not an archive.
	 *
	 * @param WP_Query $query   Main query.
	 * @param string   $edition Request edition.
	 * @return bool|null
	 */
	private static function own_content( WP_Query $query, string $edition ): ?bool {
		$term    = $query->is_category() || $query->is_tag() || $query->is_tax();
		$archive = $query->is_home() || $term || $query->is_post_type_archive() || $query->is_author();

		if ( ! $archive || $query->is_feed() || $query->is_404() ) {
			return null;
		}

		$editions = new ObjectEditions();
		$current  = CurrentRequest::edition();
		// A market language's market pages count as its own (`Markets\MarketPages`).
		$market = $current->id === $edition && MarketPages::uses_market_pages( $current, EditionUrls::current()->document() ) ? new MarketPages() : null;

		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
				continue;
			}

			$post_edition = $editions->of_post( $post );

			// Content that has no edition belongs to every edition alike.
			if ( null === $post_edition || $post_edition === $edition || ( null !== $market && $market->is_shown( $post, $current ) ) ) {
				return true;
			}
		}

		// Items of its own are always part of the listing.
		if ( 0 === (int) $query->found_posts ) {
			return false;
		}

		$queried = $query->get_queried_object();

		if ( $term ) {
			if ( ! $queried instanceof WP_Term ) {
				return false;
			}

			// Own counts exist for translatable taxonomies only, and know nothing of market pages.
			if ( ( new TranslatableTypes() )->is_taxonomy( $queried->taxonomy ) ) {
				return null === $market ? OwnCounts::has_own( $queried ) : ( new MarketTerms() )->lists_something( $queried, $current );
			}

			return self::exists( $query, $edition, 0, $queried );
		}

		return self::exists( $query, $edition, $query->is_author() && $queried instanceof WP_User ? (int) $queried->ID : 0 );
	}

	/**
	 * For each edition, whether a published post of the post types (by the
	 * author, in the dates) belongs to it: what `own_content` says about a listing of
	 * those types in that edition. Types without editions belong to every
	 * edition; a post without an index row belongs to the main edition. A
	 * market language's market pages count as its own, in the public view
	 * (the market condition of `Query\FallbackSelection`); a site without
	 * market pages asks nothing more. One query with one `EXISTS` per
	 * edition, cached until posts (and their marks), terms, the index, the
	 * permalinks, the chosen types or the market languages' chains change.
	 *
	 * @param string[] $types    Post types the listing shows.
	 * @phpstan-param list<string> $types
	 * @param string[] $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @param int      $author   Author ID, 0 for any.
	 * @param string[] $dates    Published from (inclusive) and before (exclusive), as `Y-m-d H:i:s` in the site's time; empty for any date.
	 * @phpstan-param array{}|array{0:string,1:string} $dates
	 * @return array<string,bool>
	 */
	public static function editions_with_own( array $types, array $editions, int $author = 0, array $dates = array() ): array {
		global $wpdb;

		$editions     = array_values( array_unique( $editions ) );
		$translatable = array_values( array_unique( array_intersect( $types, ( new TranslatableTypes() )->post_types() ) ) );

		if ( array() === $editions ) {
			return array();
		}

		// Content that has no edition belongs to every edition alike.
		if ( array() === $translatable ) {
			return array_fill_keys( $editions, true );
		}

		sort( $translatable );
		sort( $editions );

		$markets = self::market_conditions( $editions );
		$key     = 'editions_with_own:' . md5( (string) wp_json_encode( array( $translatable, $editions, $author, $dates, array_keys( $markets ), self::market_fingerprint( array_keys( $markets ) ) ) ) ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' ) . SamePath::cache_key();
		$cached  = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$type_list    = implode( ', ', array_fill( 0, count( $translatable ), '%s' ) );
		$edition_list = implode( ' UNION ALL ', array_fill( 0, count( $editions ), 'SELECT %s AS edition' ) );
		$market_sql   = '';

		foreach ( $markets as $market => $condition ) {
			$market_sql .= $wpdb->prepare( ' OR ( sitechorus_e.edition = %s AND ', $market ) . $condition . ' )';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Cached above. The lists hold one placeholder per type and per edition, and the market conditions of FallbackSelection take the place of a comment after the values are prepared (the cast lets Plugin Check's scan see that; it cannot follow them).
		$sql  = $wpdb->prepare(
			"SELECT sitechorus_e.edition, EXISTS (SELECT 1 FROM %i AS p
				LEFT JOIN %i AS sitechorus_oi ON (sitechorus_oi.object_type = %s AND sitechorus_oi.object_id = p.ID)
				WHERE p.post_status = 'publish' AND p.post_type IN ({$type_list}) AND ( %d = 0 OR p.post_author = %d )
					AND ( %d = 0 OR ( p.post_date >= %s AND p.post_date < %s ) )
					AND ( sitechorus_oi.edition = sitechorus_e.edition OR ( sitechorus_oi.edition IS NULL AND sitechorus_e.edition = %s ) /* sitechorus_markets */ )) AS own
			FROM ( {$edition_list} ) AS sitechorus_e",
			...array_merge(
				array( $wpdb->posts, ( new IndexTable() )->name(), ObjectRef::POST ),
				$translatable,
				array( $author, $author, array() === $dates ? 0 : 1, $dates[0] ?? '1000-01-01 00:00:00', $dates[1] ?? '9999-12-31 00:00:00', EditionUrls::current()->document()->main()->id ),
				$editions
			)
		);
		$rows = $wpdb->get_results( (string) str_replace( '/* sitechorus_markets */', $market_sql, (string) $sql ), ARRAY_A );
		// phpcs:enable

		$found = array_fill_keys( $editions, false );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( isset( $found[ (string) $row['edition'] ] ) ) {
				$found[ (string) $row['edition'] ] = 1 === (int) $row['own'];
			}
		}

		wp_cache_set( $key, $found, IndexTable::CACHE_GROUP );

		return $found;
	}

	/**
	 * The market condition of each market language among the editions, on
	 * the listed posts `p` and their index rows `sitechorus_oi`: its own
	 * posts and its market pages, in the public view. Empty on a site
	 * without market pages, which reads only the editions document here.
	 *
	 * @param string[] $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @return array<string,string> SQL condition by market language ID.
	 */
	private static function market_conditions( array $editions ): array {
		global $wpdb;

		$document   = EditionUrls::current()->document();
		$conditions = array();

		foreach ( MarketPages::markets( $document ) as $market ) {
			$selection = in_array( $market->id, $editions, true ) ? FallbackSelection::for_edition( $market, $document, true ) : null;

			if ( null !== $selection && $selection->is_market() ) {
				$conditions[ $market->id ] = $selection->condition( 'sitechorus_oi', esc_sql( ( new IndexTable() )->name() ), $wpdb->posts, $document, 'p' );
			}
		}

		return $conditions;
	}

	/**
	 * What the market conditions of some market languages depend on beyond
	 * posts and the index: the languages each one shows pages from and the
	 * chosen types.
	 *
	 * @param string[] $markets Market language IDs.
	 * @phpstan-param list<string> $markets
	 * @return array<string,mixed>
	 */
	private static function market_fingerprint( array $markets ): array {
		if ( array() === $markets ) {
			return array();
		}

		$document = EditionUrls::current()->document();
		$chains   = array();

		foreach ( $markets as $id ) {
			$market        = $document->find( $id );
			$chains[ $id ] = null === $market ? array() : MarketPages::stand_ins( $market, $document, true );
		}

		return array(
			'chains' => $chains,
			'types'  => MarketPages::types(),
		);
	}

	/**
	 * The dates a date archive lists: from its first moment (inclusive) to
	 * the first moment after it (exclusive), as `Y-m-d H:i:s` in the site's
	 * time, as posts store `post_date`. Empty for other queries. Week
	 * archives count as their year.
	 *
	 * @param WP_Query $query Main query.
	 * @return array{}|array{0:string,1:string}
	 */
	public static function date_range( WP_Query $query ): array {
		if ( ! $query->is_date() ) {
			return array();
		}

		$m     = (string) $query->get( 'm' );
		$year  = (int) ( '' !== $m ? substr( $m, 0, 4 ) : $query->get( 'year' ) );
		$month = (int) ( strlen( $m ) >= 6 ? substr( $m, 4, 2 ) : $query->get( 'monthnum' ) );
		$day   = (int) ( strlen( $m ) >= 8 ? substr( $m, 6, 2 ) : $query->get( 'day' ) );

		if ( $year < 1 || $year > 9998 || $month > 12 || $day > 31 ) {
			return array();
		}

		$utc = new \DateTimeZone( 'UTC' );

		if ( $month > 0 && $day > 0 && checkdate( $month, $day, $year ) ) {
			$from = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d 00:00:00', $year, $month, $day ), $utc );
			$to   = $from->modify( '+1 day' );
		} elseif ( $month > 0 ) {
			$from = new \DateTimeImmutable( sprintf( '%04d-%02d-01 00:00:00', $year, $month ), $utc );
			$to   = $from->modify( '+1 month' );
		} else {
			$from = new \DateTimeImmutable( sprintf( '%04d-01-01 00:00:00', $year ), $utc );
			$to   = $from->modify( '+1 year' );
		}

		return array( $from->format( 'Y-m-d H:i:s' ), $to->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Post types an archive lists: the query's own, else for a term archive
	 * the taxonomy's object types, else posts.
	 *
	 * @param WP_Query     $query Main query.
	 * @param WP_Term|null $term  Archive term.
	 * @return list<string>
	 */
	private static function archive_types( WP_Query $query, ?WP_Term $term ): array {
		$queried_type = $query->get( 'post_type' );

		if ( is_string( $queried_type ) && '' !== $queried_type && 'any' !== $queried_type ) {
			return array( $queried_type );
		}

		if ( is_array( $queried_type ) && array() !== $queried_type ) {
			return array_values( array_filter( $queried_type, 'is_string' ) );
		}

		if ( null !== $term ) {
			$taxonomy = get_taxonomy( $term->taxonomy );

			return false === $taxonomy ? array() : array_values( array_filter( (array) $taxonomy->object_type, 'is_string' ) );
		}

		return array( 'post' );
	}

	/**
	 * IDs of the terms a term archive lists posts of: the term, and its
	 * descendants in hierarchical taxonomies (WordPress includes children).
	 *
	 * @param WP_Term $term Archive term.
	 * @return list<int>
	 */
	private static function term_family( WP_Term $term ): array {
		$ids = array( (int) $term->term_id );

		if ( is_taxonomy_hierarchical( $term->taxonomy ) ) {
			$children = get_term_children( (int) $term->term_id, $term->taxonomy );
			$ids      = array_merge( $ids, is_array( $children ) ? array_map( 'intval', $children ) : array() );
		}

		sort( $ids );

		return $ids;
	}

	/**
	 * Whether a published post of the archive's post types (and author or
	 * term) in the edition exists: one `EXISTS` query, cached until posts,
	 * terms or the index change.
	 *
	 * @param WP_Query     $query   Main query.
	 * @param string       $edition Edition ID.
	 * @param int          $author  Author ID, 0 for any.
	 * @param WP_Term|null $term    Term of a term archive whose taxonomy has no editions.
	 * @return bool
	 */
	private static function exists( WP_Query $query, string $edition, int $author, ?WP_Term $term = null ): bool {
		global $wpdb;

		$types = array_values( array_unique( array_intersect( self::archive_types( $query, $term ), ( new TranslatableTypes() )->post_types() ) ) );

		if ( array() === $types ) {
			// Content that has no edition belongs to every edition alike.
			return true;
		}

		sort( $types );

		$term_ids = null === $term ? array() : self::term_family( $term );
		$key      = 'own_content:' . md5( (string) wp_json_encode( array( $types, $edition, $author, $term_ids ) ) ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'terms' );
		$cached   = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_int( $cached ) ) {
			return 1 === $cached;
		}

		// A site with one edition selects every post.
		$condition = (string) ( ( new EditionSelection( array( $edition ) ) )->condition( 'sitechorus_oi.edition', EditionUrls::current()->document() ) ?? '1 = 1' );
		$type_list = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// Without a term, the term condition holds for every post.
		$in_terms  = null === $term ? array( 0 ) : $term_ids;
		$term_list = implode( ', ', array_fill( 0, count( $in_terms ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Cached above. The type and term lists hold one placeholder per value; the edition condition is EditionSelection's, built from escaped edition IDs.
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT EXISTS (SELECT 1 FROM %i AS p
				LEFT JOIN %i AS sitechorus_oi ON (sitechorus_oi.object_type = %s AND sitechorus_oi.object_id = p.ID)
				WHERE p.post_status = 'publish' AND p.post_type IN ({$type_list}) AND ( %d = 0 OR p.post_author = %d ) AND {$condition}
				AND ( %d = 0 OR EXISTS (SELECT 1 FROM %i AS sitechorus_otr INNER JOIN %i AS sitechorus_ott ON sitechorus_ott.term_taxonomy_id = sitechorus_otr.term_taxonomy_id
					WHERE sitechorus_otr.object_id = p.ID AND sitechorus_ott.taxonomy = %s AND sitechorus_ott.term_id IN ({$term_list}))))",
				$wpdb->posts,
				( new IndexTable() )->name(),
				ObjectRef::POST,
				...array_merge(
					$types,
					array( $author, $author, null === $term ? 0 : 1, $wpdb->term_relationships, $wpdb->term_taxonomy, null === $term ? '' : $term->taxonomy ),
					$in_terms
				)
			)
		);
		// phpcs:enable

		wp_cache_set( $key, $found > 0 ? 1 : 0, IndexTable::CACHE_GROUP );

		return $found > 0;
	}
}
