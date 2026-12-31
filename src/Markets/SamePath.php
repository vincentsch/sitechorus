<?php
/**
 * Posts and terms of different languages that have the same path.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Markets;

use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Routing\PagePaths;
use SiteChorus\Routing\TermPaths;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Term;

/**
 * Slugs are unique within a language only. So a German page `kontakt` and
 * a page `kontakt` written for German (Austria) that are not versions of
 * each other would both answer at `/at/kontakt/`, if the German one were a
 * market page there. One address shows one page: the lookup takes the
 * language it reaches first (`MarketPages::lookup_order()`), so the German
 * page is no market page there (`MarketPages`).
 *
 * A post kept only in its own language (the role `market_only`) has the
 * address there and in no other market. On the way from German
 * (Switzerland) through German (Austria) to German, a page kept only in
 * Austria is passed by, and a German page at the same path is shown. The
 * same post can count in one lookup and not in another, so lookups name
 * its language apart, as `de-at:only`, where a market passes that language
 * on its way, and `in_the_way()` says which names count. Sites whose
 * markets each show pages of one language have no such names.
 *
 * The comparison exists once, as SQL (`ways()`): another published post of
 * the same type with the same slug (or a post with the slug of a page,
 * where permalinks are the slug alone), for hierarchical types below
 * parents with the same slugs, and for posts with the date or author the
 * permalinks carry. A front page is left out, as its address is the home,
 * and so are types whose addresses carry the ID. Term archives are compared
 * in the same way (`term_ways()`): another term of the same taxonomy with
 * the same slug, below parents with the same slugs where the permalinks
 * carry them. Sites without a language that shows market pages compare
 * nothing.
 *
 * It is asked in two forms. Lookups that load the group of a post or term
 * find the others by its slug and select their languages with the group
 * (`select_in()`, `select_terms_in()`), so asking the rule costs a page no
 * query of its own. Listings, counts and long lists look every post or term
 * up among the addresses the languages reached first have, which the
 * database gathers once per query (`is_taken()`, `term_is_taken()`):
 * hundreds of pages can share a slug below different parents, and comparing
 * each listed page with all of them takes minutes on a large site.
 *
 * @phpstan-type Way array{when:string,from:string,where:string,theirs:non-empty-list<string>,its:non-empty-list<string>,other:string,edition:string,id:string}
 */
final class SamePath {

	/**
	 * What a query selects until `select_in()` puts the languages there.
	 */
	private const COLUMN = 'NULL /* sitechorus_same_path */';

	/**
	 * What a query selects for terms until `select_terms_in()` puts the
	 * languages there.
	 */
	private const TERM_COLUMN = 'NULL /* sitechorus_same_term_path */';

	/**
	 * Number of loaded posts or terms from which the addresses to compare
	 * with are gathered once, instead of finding the others for each of them.
	 */
	private const LONG_LIST = 100;

	/**
	 * Keeps the database from taking a gathered list apart: without it, it
	 * may look the other posts up by slug for every single post after all,
	 * as it cannot tell that many of them share one.
	 */
	private const GATHERED = 'LIMIT 18446744073709551615';

	/**
	 * Follows a language ID in what lookups name where the post at the path
	 * is kept only in that language.
	 */
	private const ONLY = ':only';

	/**
	 * Aliases of the two parents compared on each level. Pages nested
	 * deeper never count as having the same path.
	 */
	private const PARENTS = array(
		array( 'sitechorus_sa', 'sitechorus_sb' ),
		array( 'sitechorus_sc', 'sitechorus_sd' ),
		array( 'sitechorus_se', 'sitechorus_sf' ),
		array( 'sitechorus_sg', 'sitechorus_sh' ),
	);

	/**
	 * The same for terms, each parent with the alias of its slug. Terms
	 * nested deeper on both sides count as having the same path: the
	 * doubtful case stays at its own address.
	 */
	private const TERM_PARENTS = array(
		array( 'sitechorus_qa', 'sitechorus_qan', 'sitechorus_qb', 'sitechorus_qbn' ),
		array( 'sitechorus_qc', 'sitechorus_qcn', 'sitechorus_qd', 'sitechorus_qdn' ),
		array( 'sitechorus_qe', 'sitechorus_qen', 'sitechorus_qf', 'sitechorus_qfn' ),
		array( 'sitechorus_qg', 'sitechorus_qgn', 'sitechorus_qh', 'sitechorus_qhn' ),
	);

	/**
	 * The permalink tags besides the slug that tell two posts with the same
	 * slug apart, each with what it takes from a post.
	 */
	private const TAGS = array(
		'%year%'     => 'SUBSTRING(%s.post_date, 1, 4)',
		'%monthnum%' => 'SUBSTRING(%s.post_date, 6, 2)',
		'%day%'      => 'SUBSTRING(%s.post_date, 9, 2)',
		'%hour%'     => 'SUBSTRING(%s.post_date, 12, 2)',
		'%minute%'   => 'SUBSTRING(%s.post_date, 15, 2)',
		'%second%'   => 'SUBSTRING(%s.post_date, 18, 2)',
		'%author%'   => '%s.post_author',
	);

	/**
	 * Put the languages in which another published post has a loaded post's
	 * path into a query, where it selects a null with the comment
	 * `sitechorus_same_path`: a comma-separated list, which
	 * `IndexTable::marks_from()` reads and `in_the_way()` is compared with.
	 * Only languages a market address reaches before others are named. In a
	 * long list the post's own can be among them, which the rule never asks
	 * about.
	 *
	 * @param string $sql   Query, its values prepared.
	 * @param string $post  Alias of the loaded posts; in a long list, of an inner join.
	 * @param int    $posts How many posts the query loads, at least.
	 * @return string
	 */
	public static function select_in( string $sql, string $post, int $posts = 1 ): string {
		return str_replace( self::COLUMN, self::post_languages( $post, $posts ), $sql );
	}

	/**
	 * The same for loaded terms: the languages in which another term has a
	 * term's path, where a query selects a null with the comment
	 * `sitechorus_same_term_path`.
	 *
	 * @param string $sql      Query, its values prepared.
	 * @param string $term     Alias of the loaded terms in the terms table.
	 * @param string $taxonomy Their alias in the term taxonomy table.
	 * @param int    $terms    How many terms the query loads, at least.
	 * @return string
	 */
	public static function select_terms_in( string $sql, string $term, string $taxonomy, int $terms = 1 ): string {
		return str_replace( self::TERM_COLUMN, self::term_languages( $term, $taxonomy, $terms ), $sql );
	}

	/**
	 * What lookups name the languages whose post at a path keeps another
	 * one from being shown there: the market's own post does, kept only
	 * there or not, and of the languages the market address passes on its
	 * way, only one that is not kept in its own language.
	 *
	 * @param string[] $before Language IDs the address reaches before the other post's: the market, then the nearer ones (`MarketPages::reached_before()`).
	 * @phpstan-param list<string> $before
	 * @return list<string>
	 */
	public static function in_the_way( array $before ): array {
		return array_merge( $before, array_map( static fn ( string $market ): string => $market . self::ONLY, array_slice( $before, 0, 1 ) ) );
	}

	/**
	 * Of the posts or terms at one path, the one that keeps another from
	 * being shown there: that of the language the address reaches first.
	 *
	 * @param array<string,int> $holders IDs by the languages a lookup names (`holders()`, `term_holders()`).
	 * @param string[]          $before  Language IDs the address reaches before the other one's, the market first.
	 * @phpstan-param list<string> $before
	 * @return array{int,string}|null Its ID and its language's, or null.
	 */
	public static function first_in_the_way( array $holders, array $before ): ?array {
		foreach ( $before as $position => $edition ) {
			$id = $holders[ $edition ] ?? ( 0 === $position ? $holders[ $edition . self::ONLY ] ?? 0 : 0 );

			if ( $id > 0 ) {
				return array( $id, $edition );
			}
		}

		return null;
	}

	/**
	 * SQL condition that no post of some languages is in the way of a post
	 * at its path (`is_taken()`).
	 *
	 * @param string[] $editions Language IDs the address reaches before the post's own, the market first.
	 * @phpstan-param list<string> $editions
	 * @param string   $post     Reference of the post's row in the posts table.
	 * @return string
	 */
	public static function is_free( array $editions, string $post ): string {
		return 'NOT ' . self::is_taken( $editions, $post );
	}

	/**
	 * SQL condition that a published post of one of some languages has a
	 * post's path and is in its way there, as `in_the_way()` says for loaded
	 * posts: what the post would have to share with it is looked up in the
	 * list of what those posts have. The list does not depend on the post,
	 * so the database gathers it once.
	 *
	 * @param string[] $editions Language IDs the address reaches before the post's own, the market first.
	 * @phpstan-param list<string> $editions
	 * @param string   $post     Reference of the post's row in the posts table.
	 * @return string
	 */
	public static function is_taken( array $editions, string $post ): string {
		$ways = self::ways( $editions, $post );

		return self::taken( count( $editions ) < 2 ? $ways : self::among( $ways, '(' . self::is_kept( false ) . ' OR sitechorus_si.edition = ' . self::quoted( array_slice( $editions, 0, 1 ) ) . ')' ) );
	}

	/**
	 * SQL condition that another post of `ways()` is kept only in its own
	 * language, or that it is not.
	 *
	 * @param bool $only Which of the two.
	 * @return string
	 */
	private static function is_kept( bool $only ): string {
		return 'sitechorus_si.role ' . ( $only ? '=' : '<>' ) . ' ' . self::quoted( array( MarketPages::ROLE_MARKET_ONLY ) );
	}

	/**
	 * Some ways with one more condition on the other posts.
	 *
	 * @param array[] $ways      Ways.
	 * @phpstan-param list<Way> $ways
	 * @param string  $condition Condition.
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<Way>
	 */
	private static function among( array $ways, string $condition ): array {
		return array_map( static fn ( array $way ): array => array( 'where' => "{$way['where']} AND {$condition}" ) + $way, $ways );
	}

	/**
	 * SQL condition that no term of some languages has a term's path.
	 *
	 * @param string[] $editions Language IDs, none of them the term's own.
	 * @phpstan-param list<string> $editions
	 * @param string   $term     Reference of the term's row in the terms table.
	 * @param string   $taxonomy Reference of its row in the term taxonomy table.
	 * @return string
	 */
	public static function term_is_free( array $editions, string $term, string $taxonomy ): string {
		return 'NOT ' . self::term_is_taken( $editions, $term, $taxonomy );
	}

	/**
	 * SQL condition that a term of one of some languages has a term's path.
	 *
	 * @param string[] $editions Language IDs, none of them the term's own.
	 * @phpstan-param list<string> $editions
	 * @param string   $term     Reference of the term's row in the terms table.
	 * @param string   $taxonomy Reference of its row in the term taxonomy table.
	 * @return string
	 */
	public static function term_is_taken( array $editions, string $term, string $taxonomy ): string {
		return self::taken( self::term_ways( $editions, $term, $taxonomy ) );
	}

	/**
	 * SQL condition that one of some ways holds, with the addresses it
	 * compares with gathered once for the whole query.
	 *
	 * @param array[] $ways Ways.
	 * @phpstan-param list<Way> $ways
	 * @return string
	 */
	private static function taken( array $ways ): string {
		$conditions = array();

		foreach ( $ways as $way ) {
			$theirs       = array_map( static fn ( string $part, int $index ): string => "{$part} AS sitechorus_s{$index}", $way['theirs'], array_keys( $way['theirs'] ) );
			$conditions[] = "({$way['when']} AND (" . implode( ', ', $way['its'] ) . ') IN (SELECT * FROM (SELECT DISTINCT ' . implode( ', ', $theirs ) . " FROM {$way['from']} WHERE {$way['where']} " . self::GATHERED . ') AS sitechorus_ss))';
		}

		return array() === $conditions ? '(1 = 0)' : '(' . implode( ' OR ', $conditions ) . ')';
	}

	/**
	 * The languages in which another published post has a post's path, as
	 * `select_in()` names them.
	 *
	 * @param WP_Post $post Post.
	 * @return list<string>
	 */
	public static function of( WP_Post $post ): array {
		global $wpdb;

		$languages = self::post_languages( 'p' );

		if ( self::COLUMN === $languages ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The languages are selected with SQL that `ways()` builds from prepared parts (the cast lets Plugin Check's scan see that, it cannot follow them), only for a post the background assignment has not reached yet.
		$sql = $wpdb->prepare( "SELECT {$languages} AS same_path FROM %i AS p WHERE p.ID = %d", $wpdb->posts, $post->ID );
		$row = $wpdb->get_row( (string) $sql, ARRAY_A );
		// phpcs:enable

		return IndexTable::marks_from( $row['same_path'] ?? null );
	}

	/**
	 * The languages in which another term has a term's path.
	 *
	 * @param WP_Term $term Term.
	 * @return list<string>
	 */
	public static function of_term( WP_Term $term ): array {
		global $wpdb;

		$languages = self::term_languages( 't', 'tt' );

		if ( self::TERM_COLUMN === $languages ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- As `of()`: the languages are selected with SQL that `term_ways()` builds from prepared parts, only for a term the background assignment has not reached yet.
		$sql = $wpdb->prepare( "SELECT {$languages} AS same_path FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.term_taxonomy_id = %d", $wpdb->term_taxonomy, $wpdb->terms, $term->term_taxonomy_id );
		$row = $wpdb->get_row( (string) $sql, ARRAY_A );
		// phpcs:enable

		return IndexTable::marks_from( $row['same_path'] ?? null );
	}

	/**
	 * The posts whose path another published post has, for counts over the
	 * whole site: one query that starts from the posts of the languages a
	 * market address reaches before others.
	 *
	 * @return array<int,list<string>> Languages, as `select_in()` names them, by post ID.
	 */
	public static function by_post(): array {
		global $wpdb;

		$found   = array();
		$reached = self::reached_first();

		foreach ( self::pairs( self::ways( array_keys( $reached ), 'p', array_keys( $reached, true, true ) ), "{$wpdb->posts} AS p" ) as $pair ) {
			$found[ (int) $pair['id'] ][] = (string) $pair['edition'];
		}

		return $found;
	}

	/**
	 * The post that keeps a post from being shown at its path, or null.
	 *
	 * @param WP_Post  $post   Post.
	 * @param string[] $before Language IDs the address reaches before the post's own, the market first.
	 * @phpstan-param list<string> $before
	 * @return WP_Post|null
	 */
	public static function holder( WP_Post $post, array $before ): ?WP_Post {
		$first = self::first_in_the_way( self::holders( array( (int) $post->ID ), $before )[ (int) $post->ID ] ?? array(), $before );

		return null === $first ? null : get_post( $first[0] );
	}

	/**
	 * The posts that answer at the paths of some posts, in one query; those
	 * kept only in their own language are named apart in every language.
	 *
	 * @param int[]    $post_ids Posts.
	 * @phpstan-param list<int> $post_ids
	 * @param string[] $editions Language IDs.
	 * @phpstan-param list<string> $editions
	 * @return array<int,array<string,int>> Post ID by language, as `select_in()` names it, by the ID of the post whose path it has.
	 */
	public static function holders( array $post_ids, array $editions ): array {
		global $wpdb;

		return array() === $post_ids ? array() : self::by_edition( self::pairs( self::ways( $editions, 'p', $editions ), "{$wpdb->posts} AS p", $post_ids ) );
	}

	/**
	 * The terms that answer at the paths of some terms, in one query.
	 *
	 * @param int[]    $term_ids Terms.
	 * @phpstan-param list<int> $term_ids
	 * @param string[] $editions Language IDs.
	 * @phpstan-param list<string> $editions
	 * @return array<int,array<string,int>> Term ID by language ID, by the ID of the term whose path it has.
	 */
	public static function term_holders( array $term_ids, array $editions ): array {
		global $wpdb;

		return array() === $term_ids ? array() : self::by_edition( self::pairs( self::term_ways( $editions, 't', 'tt' ), "{$wpdb->term_taxonomy} AS tt INNER JOIN {$wpdb->terms} AS t ON t.term_id = tt.term_id", $term_ids ) );
	}

	/**
	 * Pairs by the ID they were asked for and the language of the other one;
	 * the oldest where a language has several.
	 *
	 * @param list<array<string,mixed>> $pairs Pairs (`pairs()`).
	 * @return array<int,array<string,int>>
	 */
	private static function by_edition( array $pairs ): array {
		$found = array();

		foreach ( $pairs as $pair ) {
			$found[ (int) $pair['id'] ][ (string) $pair['edition'] ] = (int) $pair['other'];
		}

		return $found;
	}

	/**
	 * A part for the keys of cached answers that depend on the comparison:
	 * it changes when the languages, the chosen types and taxonomies, the
	 * permalinks or the front page do. Empty where nothing is compared.
	 *
	 * @return string
	 */
	public static function cache_key(): string {
		$posts = self::post_languages( 'p' );
		$terms = self::term_languages( 't', 'tt' );
		$parts = ( self::COLUMN === $posts ? '' : $posts ) . ( self::TERM_COLUMN === $terms ? '' : $terms );

		return '' === $parts ? '' : ':' . substr( md5( $parts ), 0, 12 );
	}

	/**
	 * The languages in which another published post has a post's path, as
	 * SQL of a column (`select_in()`), or `COLUMN` where nothing has to be
	 * compared.
	 *
	 * @param string $post  Alias of the loaded posts.
	 * @param int    $posts How many posts the query loads, at least.
	 * @return string
	 */
	private static function post_languages( string $post, int $posts = 1 ): string {
		return self::languages( static fn ( array $editions, array $apart ): array => self::ways( $editions, $post, $apart ), $posts, true ) ?? self::COLUMN;
	}

	/**
	 * The same for terms (`select_terms_in()`), or `TERM_COLUMN`.
	 *
	 * @param string $term     Alias of the loaded terms in the terms table.
	 * @param string $taxonomy Their alias in the term taxonomy table.
	 * @param int    $terms    How many terms the query loads, at least.
	 * @return string
	 */
	private static function term_languages( string $term, string $taxonomy, int $terms = 1 ): string {
		return self::languages( static fn ( array $editions ): array => self::term_ways( $editions, $term, $taxonomy ), $terms, false ) ?? self::TERM_COLUMN;
	}

	/**
	 * The languages in which another post or term has a loaded one's path,
	 * as SQL of a column: a comma-separated list. Null where nothing has to
	 * be compared.
	 *
	 * @param callable $ways       The ways for some languages, and for those of them whose posts kept only there are named apart.
	 * @phpstan-param callable(list<string>,list<string>):list<Way> $ways
	 * @param int      $loaded     How many posts or terms the query loads, at least.
	 * @param bool     $have_roles Whether they can be kept only in their own language, as posts can.
	 * @return string|null
	 */
	private static function languages( callable $ways, int $loaded, bool $have_roles ): ?string {
		$reached  = self::reached_first();
		$editions = array_keys( $reached );
		$apart    = $have_roles ? array_keys( $reached, true, true ) : array();
		$all      = $ways( $editions, $apart );

		if ( array() === $all ) {
			return null;
		}

		if ( $loaded < self::LONG_LIST ) {
			$found = array_map( static fn ( array $way ): string => "IF({$way['when']}, (SELECT GROUP_CONCAT(DISTINCT {$way['edition']}) FROM {$way['from']} WHERE {$way['where']} AND " . self::shared_by( $way ) . " AND {$way['other']} <> {$way['id']}), NULL)", $all );
		} else {
			$found = array();

			foreach ( $editions as $edition ) {
				$its   = $ways( array( $edition ), array() );
				$named = in_array( $edition, $apart, true )
					? array(
						$edition              => self::among( $its, self::is_kept( false ) ),
						$edition . self::ONLY => self::among( $its, self::is_kept( true ) ),
					)
					: array( $edition => $its );

				foreach ( $named as $name => $compared ) {
					$found[] = 'IF(' . self::taken( $compared ) . ', ' . self::quoted( array( (string) $name ) ) . ', NULL)';
				}
			}
		}

		return "CONCAT_WS(',', " . implode( ', ', $found ) . ')';
	}

	/**
	 * The languages a market address reaches before another one it shows
	 * pages from: each market language, and the nearer ones of a longer
	 * chain, hidden ones too. Empty when no language shows market pages.
	 *
	 * @return array<string,bool> By language ID, whether a longer chain passes it on its way.
	 */
	private static function reached_first(): array {
		$document = EditionUrls::current()->document();
		$reached  = array();

		foreach ( MarketPages::markets( $document ) as $market ) {
			foreach ( array_slice( MarketPages::lookup_order( $market, $document, false ), 0, -1 ) as $position => $edition ) {
				$reached[ $edition ] = $position > 0 || ( $reached[ $edition ] ?? false );
			}
		}

		return $reached;
	}

	/**
	 * Posts or terms with another one of some languages at their path: the
	 * ID, the other one's and its language, the oldest other one last.
	 *
	 * @param array[]    $ways  Ways.
	 * @phpstan-param list<Way> $ways
	 * @param string     $table The table they are read from, with the alias the ways name.
	 * @param int[]|null $ids   Only these, or every one.
	 * @phpstan-param list<int>|null $ids
	 * @return list<array<string,mixed>>
	 */
	private static function pairs( array $ways, string $table, ?array $ids = null ): array {
		global $wpdb;

		if ( array() === $ways ) {
			return array();
		}

		$only    = null === $ids || array() === $ids ? '' : (string) $wpdb->prepare( implode( ', ', array_fill( 0, count( $ids ), '%d' ) ), ...array_values( $ids ) );
		$selects = array_map(
			static fn ( array $way ): string => "SELECT {$way['id']} AS id, {$way['other']} AS other, {$way['edition']} AS edition FROM {$way['from']} INNER JOIN ({$table}) ON " . self::shared_by( $way ) . " WHERE {$way['where']} AND {$way['when']} AND {$way['other']} <> {$way['id']}" . ( null === $ids ? '' : " AND {$way['id']} IN ({$only})" ),
			$ways
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Built from table names and the prepared parts of `ways()` and `term_ways()` (the cast lets Plugin Check's scan see that, it cannot follow them), read for a count, for one page of a list, or when a person asks to show a page.
		$rows = $wpdb->get_results( (string) ( implode( ' UNION ALL ', $selects ) . ' ORDER BY other DESC' ), ARRAY_A );
		// phpcs:enable

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The condition that another post or term shares with one what a way
	 * names.
	 *
	 * @param array<string,mixed> $way One of `ways()`.
	 * @phpstan-param Way $way
	 * @return string
	 */
	private static function shared_by( array $way ): string {
		return implode( ' AND ', array_map( static fn ( string $theirs, string $its ): string => "{$theirs} = {$its}", $way['theirs'], $way['its'] ) );
	}

	/**
	 * The ways another post of some languages can have a post's path: both
	 * at the top, or both below parents that have the same path. Each way
	 * names when the post can have its path like that (`when`), the tables
	 * and conditions that find the other posts (`from`, `where`), what one
	 * of them (`theirs`) has to share with the post (`its`), in the same
	 * order and never null, and the columns of the other post's ID and
	 * language, as lookups name it, and of the post's ID (`other`,
	 * `edition`, `id`). Empty when no chosen type has addresses made from
	 * slugs.
	 *
	 * @param string[] $editions Language IDs.
	 * @phpstan-param list<string> $editions
	 * @param string   $post     Reference of the post's row in the posts table.
	 * @param string[] $apart    Those whose posts kept only there are named apart (`ONLY`).
	 * @phpstan-param list<string> $apart
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<Way>
	 */
	private static function ways( array $editions, string $post, array $apart = array() ): array {
		global $wpdb;

		$types = array() === $editions ? array() : self::types();

		if ( array() === $types ) {
			return array();
		}

		// Where pages and posts share their paths, one is compared with the other, whichever is chosen.
		$shared = PagePaths::path_types( 'page' );
		$shared = count( $shared ) > 1 && array() !== array_intersect( $shared, $types ) ? $shared : array();
		$types  = array_values( array_unique( array_merge( $types, $shared ) ) );
		$nested = array_values( array_filter( $types, 'is_post_type_hierarchical' ) );
		$index  = (string) $wpdb->prepare( '%i', ( new IndexTable() )->name() );
		$front  = 'page' === FrontPages::stored( 'show_on_front' ) ? (int) FrontPages::stored( 'page_on_front' ) : 0;
		$home   = (string) $wpdb->prepare( '%d', $front );

		// The address of the static front page and its versions is the home.
		$when  = $front <= 0 ? '1 = 1' : "{$post}.ID <> {$home} AND {$post}.ID NOT IN (SELECT sitechorus_fb.object_id FROM {$index} AS sitechorus_fa INNER JOIN {$index} AS sitechorus_fb ON sitechorus_fb.object_type = sitechorus_fa.object_type AND sitechorus_fb.group_id = sitechorus_fa.group_id WHERE sitechorus_fa.object_type = 'post' AND sitechorus_fa.object_id = {$home} AND sitechorus_fa.group_id <> '')";
		$from  = "{$index} AS sitechorus_si INNER JOIN {$wpdb->posts} AS sitechorus_so ON sitechorus_so.ID = sitechorus_si.object_id";
		$where = "sitechorus_si.object_type = 'post' AND sitechorus_si.edition IN (" . self::quoted( $editions ) . ") AND sitechorus_so.post_status = 'publish' AND sitechorus_so.post_name <> ''";

		$ids = array(
			'other'   => 'sitechorus_so.ID',
			'edition' => array() === $apart ? 'sitechorus_si.edition' : 'IF(' . self::is_kept( true ) . ' AND sitechorus_si.edition IN (' . self::quoted( $apart ) . "), CONCAT(sitechorus_si.edition, '" . self::ONLY . "'), sitechorus_si.edition)",
			'id'      => "{$post}.ID",
		);

		// A post without an index row belongs to the main language, which no lookup reaches before another one.
		$ways = array(
			array(
				'when'   => $when . self::has_no_parent( $post, $nested ),
				'from'   => $from,
				'where'  => "{$where} AND sitechorus_so.post_type IN (" . self::quoted( $types ) . ')' . self::has_no_parent( 'sitechorus_so', $nested ),
				'theirs' => self::top_path( 'sitechorus_so', $types, $shared ),
				'its'    => self::top_path( $post, $types, $shared ),
			) + $ids,
		);

		if ( array() !== $nested ) {
			list( $a, $b ) = self::PARENTS[0];

			$ways[] = array(
				'when'   => "{$when} AND {$post}.post_parent <> 0",
				'from'   => "{$from} INNER JOIN {$wpdb->posts} AS {$a} ON {$a}.ID = sitechorus_so.post_parent INNER JOIN {$wpdb->posts} AS {$b} ON {$b}.post_name = {$a}.post_name",
				'where'  => "{$where} AND sitechorus_so.post_type IN (" . self::quoted( $nested ) . ') AND ' . self::have_same_parents( 0 ),
				'theirs' => array( 'sitechorus_so.post_type', 'sitechorus_so.post_name', "{$b}.ID" ),
				'its'    => array( "{$post}.post_type", "{$post}.post_name", "{$post}.post_parent" ),
			) + $ids;
		}

		return $ways;
	}

	/**
	 * The ways another term of some languages can have a term's path, as
	 * `ways()` gives them for posts: the same taxonomy and slug, and where
	 * the permalinks carry parents, both at the top or both below parents
	 * that have the same path. Both addresses in a market have that
	 * language's base of the taxonomy, so it needs no comparison. Empty when
	 * no chosen taxonomy has addresses made from slugs.
	 *
	 * @param string[] $editions Language IDs.
	 * @phpstan-param list<string> $editions
	 * @param string   $term     Reference of the term's row in the terms table.
	 * @param string   $taxonomy Reference of its row in the term taxonomy table.
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<Way>
	 */
	private static function term_ways( array $editions, string $term, string $taxonomy ): array {
		global $wpdb;

		$taxonomies = array() === $editions ? array() : array_values( array_filter( MarketTerms::taxonomies(), array( TermPaths::class, 'are_slugs' ) ) );

		if ( array() === $taxonomies ) {
			return array();
		}

		$nested = array_values( array_filter( $taxonomies, array( TermPaths::class, 'carry_parents' ) ) );
		$index  = (string) $wpdb->prepare( '%i', ( new IndexTable() )->name() );
		$from   = "{$index} AS sitechorus_qi INNER JOIN {$wpdb->term_taxonomy} AS sitechorus_qo ON sitechorus_qo.term_id = sitechorus_qi.object_id INNER JOIN {$wpdb->terms} AS sitechorus_qn ON sitechorus_qn.term_id = sitechorus_qo.term_id";
		$where  = "sitechorus_qi.object_type = 'term' AND sitechorus_qi.edition IN (" . self::quoted( $editions ) . ')';
		$ids    = array(
			'other'   => 'sitechorus_qo.term_id',
			'edition' => 'sitechorus_qi.edition',
			'id'      => "{$taxonomy}.term_id",
		);
		$at_top = static fn ( string $reference ): string => array() === $nested ? '' : " AND ({$reference}.taxonomy NOT IN (" . self::quoted( $nested ) . ") OR {$reference}.parent = 0)";

		$ways = array(
			array(
				'when'   => '1 = 1' . $at_top( $taxonomy ),
				'from'   => $from,
				'where'  => "{$where} AND sitechorus_qo.taxonomy IN (" . self::quoted( $taxonomies ) . ')' . $at_top( 'sitechorus_qo' ),
				'theirs' => array( 'sitechorus_qo.taxonomy', 'sitechorus_qn.slug' ),
				'its'    => array( "{$taxonomy}.taxonomy", "{$term}.slug" ),
			) + $ids,
		);

		if ( array() !== $nested ) {
			list( $a, $a_name, $b, $b_name ) = self::TERM_PARENTS[0];

			$ways[] = array(
				'when'   => "{$taxonomy}.parent <> 0",
				'from'   => "{$from} INNER JOIN {$wpdb->term_taxonomy} AS {$a} ON {$a}.term_id = sitechorus_qo.parent AND {$a}.taxonomy = sitechorus_qo.taxonomy" . self::same_named_terms( $a, $a_name, $b, $b_name ),
				'where'  => "{$where} AND sitechorus_qo.taxonomy IN (" . self::quoted( $nested ) . ') AND ' . self::terms_have_same_parents( 0 ),
				'theirs' => array( 'sitechorus_qo.taxonomy', 'sitechorus_qn.slug', "{$b}.term_id" ),
				'its'    => array( "{$taxonomy}.taxonomy", "{$term}.slug", "{$taxonomy}.parent" ),
			) + $ids;
		}

		return $ways;
	}

	/**
	 * Joins that find the terms of the same taxonomy with a term's slug, the
	 * term among them.
	 *
	 * @param string $a      Alias of the term in the term taxonomy table, already joined.
	 * @param string $a_name Alias for its row in the terms table.
	 * @param string $b      Alias for a term found, in the term taxonomy table.
	 * @param string $b_name Alias for its row in the terms table.
	 * @return string
	 */
	private static function same_named_terms( string $a, string $a_name, string $b, string $b_name ): string {
		global $wpdb;

		return " INNER JOIN {$wpdb->terms} AS {$a_name} ON {$a_name}.term_id = {$a}.term_id INNER JOIN {$wpdb->terms} AS {$b_name} ON {$b_name}.slug = {$a_name}.slug INNER JOIN {$wpdb->term_taxonomy} AS {$b} ON {$b}.term_id = {$b_name}.term_id AND {$b}.taxonomy = {$a}.taxonomy";
	}

	/**
	 * SQL condition that the two terms of a level of `TERM_PARENTS` have no
	 * parents, or parents with the same slug that have the same parents in
	 * turn. On the last level compared, two terms that both have parents
	 * count as the same too: what lies deeper is not compared, and a market
	 * address that might be another term's is not taken.
	 *
	 * @param int $level Level.
	 * @return string
	 */
	private static function terms_have_same_parents( int $level ): string {
		global $wpdb;

		$a    = self::TERM_PARENTS[ $level ][0];
		$b    = self::TERM_PARENTS[ $level ][2];
		$none = "({$a}.parent = 0 AND {$b}.parent = 0)";

		if ( ! isset( self::TERM_PARENTS[ $level + 1 ] ) ) {
			return "(({$a}.parent = 0) = ({$b}.parent = 0))";
		}

		list( $c, $c_name, $d, $d_name ) = self::TERM_PARENTS[ $level + 1 ];

		return "({$none} OR EXISTS (SELECT 1 FROM {$wpdb->term_taxonomy} AS {$c}" . self::same_named_terms( $c, $c_name, $d, $d_name ) . " WHERE {$c}.term_id = {$a}.parent AND {$c}.taxonomy = {$a}.taxonomy AND {$d}.term_id = {$b}.parent AND " . self::terms_have_same_parents( $level + 1 ) . '))';
	}

	/**
	 * What makes the path of a post without a parent: its type (one for
	 * both where pages and posts share their paths), its slug, and for
	 * posts the parts of the date and the author that the permalinks carry.
	 *
	 * @param string   $post   Reference of a row in the posts table.
	 * @param string[] $types  Compared types.
	 * @phpstan-param list<string> $types
	 * @param string[] $shared Types that share their paths.
	 * @phpstan-param list<string> $shared
	 * @return non-empty-list<string> SQL expressions.
	 */
	private static function top_path( string $post, array $types, array $shared ): array {
		$structure = in_array( 'post', $types, true ) ? (string) get_option( 'permalink_structure' ) : '';
		$parts     = array(
			array() === $shared ? "{$post}.post_type" : "IF({$post}.post_type IN (" . self::quoted( $shared ) . '), ' . self::quoted( array( $shared[0] ) ) . ", {$post}.post_type)",
			"{$post}.post_name",
		);

		foreach ( self::TAGS as $tag => $taken ) {
			if ( str_contains( $structure, $tag ) ) {
				$parts[] = "IF({$post}.post_type = 'post', " . sprintf( $taken, $post ) . ", '')";
			}
		}

		return $parts;
	}

	/**
	 * SQL to go on with after another condition: no parent is in the
	 * address of a post.
	 *
	 * @param string   $post   Reference of a row in the posts table.
	 * @param string[] $nested Hierarchical types.
	 * @phpstan-param list<string> $nested
	 * @return string
	 */
	private static function has_no_parent( string $post, array $nested ): string {
		return array() === $nested ? '' : " AND ({$post}.post_type NOT IN (" . self::quoted( $nested ) . ") OR {$post}.post_parent = 0)";
	}

	/**
	 * Values for an IN list, prepared with one placeholder each; empty when
	 * there are none.
	 *
	 * @param string[] $values Language IDs, types or taxonomies.
	 * @phpstan-param list<string> $values
	 * @return string
	 */
	private static function quoted( array $values ): string {
		global $wpdb;

		return array() === $values ? '' : (string) $wpdb->prepare( implode( ', ', array_fill( 0, count( $values ), '%s' ) ), ...array_values( $values ) );
	}

	/**
	 * SQL condition that the two posts of a level of `PARENTS` have no
	 * parents, or parents with the same slug that have the same parents in
	 * turn.
	 *
	 * @param int $level Level.
	 * @return string
	 */
	private static function have_same_parents( int $level ): string {
		global $wpdb;

		list( $a, $b ) = self::PARENTS[ $level ];
		$none          = "({$a}.post_parent = 0 AND {$b}.post_parent = 0)";

		if ( ! isset( self::PARENTS[ $level + 1 ] ) ) {
			return $none;
		}

		list( $c, $d ) = self::PARENTS[ $level + 1 ];

		return "({$none} OR EXISTS (SELECT 1 FROM {$wpdb->posts} AS {$c} INNER JOIN {$wpdb->posts} AS {$d} ON {$d}.post_name = {$c}.post_name WHERE {$c}.ID = {$a}.post_parent AND {$d}.ID = {$b}.post_parent AND " . self::have_same_parents( $level + 1 ) . '))';
	}

	/**
	 * The chosen types whose addresses are made from slugs: pages and posts
	 * by the permalink settings, other types when they have an address or a
	 * query variable of their own. The others are addressed by their ID.
	 *
	 * @return list<string>
	 */
	private static function types(): array {
		$structure = (string) get_option( 'permalink_structure' );
		$types     = array();

		foreach ( MarketPages::types() as $type ) {
			$object = get_post_type_object( $type );
			$slugs  = match ( true ) {
				null === $object => false,
				'page' === $type => '' !== $structure,
				'post' === $type => str_contains( $structure, '%postname%' ) && ! str_contains( $structure, '%post_id%' ),
				default          => ( '' !== $structure && false !== $object->rewrite ) || ( is_string( $object->query_var ) && '' !== $object->query_var ),
			};

			if ( $slugs ) {
				$types[] = $type;
			}
		}

		return $types;
	}
}
