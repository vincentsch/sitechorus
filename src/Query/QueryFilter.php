<?php
/**
 * Limits listings to an edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Query;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostTerms;
use SiteChorus\Content\TermMutationScope;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Routing\TermPaths;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Query;
use WP_REST_Terms_Controller;
use WP_Tax_Query;
use WP_Term;

/**
 * Post and term queries for translatable types list one edition, through one
 * LEFT JOIN on the index table (no meta or taxonomy query). An object
 * without an index row counts as the main edition; objects of types that are
 * not translatable are never left out, also in mixed queries.
 *
 * Which editions a query lists:
 *
 * - its own `edition` (or `lang`) argument, in any context; `all` for every
 *   edition;
 * - otherwise, on the front end, the request edition. Singular lookups (by
 *   ID or slug) are not limited, so the address check can redirect to the
 *   object's own address;
 * - in core REST requests under an edition's prefix or domain, that
 *   edition; other core REST requests list every edition;
 * - in the admin, admin AJAX, WP-Cron and WP-CLI, every edition.
 *
 * Hidden editions are left out for users who may not see them, except on
 * admin screens, in WP-Cron and in WP-CLI, also when a query asks for them.
 *
 * Listings of the request edition fill up with other editions' content
 * (`FallbackSelection`), in the same statement:
 *
 * - on the front end, under the `fallback` content policy, every listing of
 *   content (main queries of home, archives and search, secondary queries,
 *   date archive lists, previous and next post links) shows one stand-in
 *   per translation group without a published member in the edition; under
 *   `market_pages` the same listings show the language's market pages; on
 *   term archives the taxonomy condition also takes the term's counterparts
 *   in the stand-in editions. Feeds never do: whatever the policy, a
 *   language's feeds (its home, category, tag and other feeds) list only
 *   its own items;
 * - site-building content (templates, template parts, synced patterns,
 *   navigation) always falls back to the main edition, on the front end and
 *   in core REST under an edition's address. Template queries elsewhere (the
 *   site editor) find the main edition's templates, so a template is never
 *   listed twice.
 *
 * A query that names editions lists exactly them, without stand-ins.
 *
 * Queries with `suppress_filters` (the default of `get_posts()`) skip these
 * filters, as WordPress skips every query filter for them; those that name
 * editions are limited through their taxonomy query (`limit_unfiltered`).
 *
 * `lang => ''`, passed by code as Polylang code does, lists every edition
 * the caller may see.
 */
final class QueryFilter {

	/**
	 * Alias of the joined index table.
	 */
	public const ALIAS = 'sitechorus_ei';

	/**
	 * Query arguments that name editions, in order.
	 */
	public const ARGS = array( 'edition', 'lang' );

	/**
	 * Query variable that marks a front-end lookup by slug whose result is one post.
	 */
	private const ONE_POST_ARG = 'sitechorus_one_post';

	/**
	 * Query variable that marks a template lookup whose result has one
	 * template per slug, and holds how many it returns (0 for all).
	 */
	private const ONE_PER_SLUG_ARG = 'sitechorus_one_per_slug';

	/**
	 * Term query arguments that look up given terms rather than list them.
	 */
	private const TERM_LOOKUP_ARGS = array( 'include', 'slug', 'name', 'term_taxonomy_id' );

	/**
	 * Core REST term collections being served right now.
	 *
	 * @var int
	 */
	private static int $rest_term_lists = 0;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'posts_clauses', array( self::class, 'filter_posts' ), 10, 2 );
		add_action( 'pre_get_posts', array( self::class, 'limit_unfiltered' ), 10, 1 );
		add_filter( 'posts_results', array( self::class, 'keep_first_post' ), 10, 2 );
		add_filter( 'posts_results', array( self::class, 'keep_one_template_per_slug' ), 10, 2 );
		add_action( 'parse_tax_query', array( self::class, 'widen_term_archive' ), 10, 1 );
		add_filter( 'terms_clauses', array( self::class, 'filter_terms' ), 10, 3 );
		add_filter( 'comments_clauses', array( self::class, 'filter_comments' ), 10, 1 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter_rest_term_list' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave_rest_term_list' ), 10, 2 );
		add_filter( 'getarchives_join', array( self::class, 'archives_join' ), 10, 2 );
		add_filter( 'getarchives_where', array( self::class, 'archives_where' ), 10, 2 );

		foreach ( array( 'previous', 'next' ) as $direction ) {
			add_filter( "get_{$direction}_post_join", array( self::class, 'adjacent_join' ), 10, 5 );
			add_filter( "get_{$direction}_post_where", array( self::class, 'adjacent_where' ), 10, 5 );
		}
	}

	/**
	 * Limit a post query.
	 *
	 * @param mixed $clauses Query clauses.
	 * @param mixed $query   Query.
	 * @return mixed
	 */
	public static function filter_posts( mixed $clauses, mixed $query ): mixed {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Query || ! self::index_ready() ) {
			return $clauses;
		}

		$types = self::post_types_scope( $query->get( 'post_type' ) );

		if ( null === $types ) {
			return $clauses;
		}

		global $wpdb;

		$conditions = self::type_conditions( $query, $types );
		$condition  = self::by_type( $conditions, "{$wpdb->posts}.post_type", $types );
		$preferred  = self::preferred_edition_conditions( $query );
		$templates  = self::template_fallback( $query, $types );

		if ( null === $condition && null === $preferred ) {
			return $clauses;
		}

		$clauses['join'] = ( $clauses['join'] ?? '' ) . self::join( 'post', "{$wpdb->posts}.ID" );

		if ( null !== $condition ) {
			$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . $condition;
		}

		if ( null !== $templates ) {
			// A template is looked up by slug: the request edition's published
			// one first, then the main edition's, one per slug (`keep_one_template_per_slug`).
			$own                = (string) self::condition( new EditionSelection( array( $templates->edition ) ) );
			$orderby            = trim( (string) ( $clauses['orderby'] ?? '' ) );
			$clauses['orderby'] = "({$wpdb->posts}.post_status = 'publish') DESC, ({$own}) DESC" . ( '' === $orderby ? '' : ', ' . $orderby );
			$limit              = (int) $query->get( 'posts_per_page' );

			$query->set( self::ONE_PER_SLUG_ARG, max( 0, $limit ) );

			if ( $limit > 0 && 0 === (int) $query->get( 'offset' ) && (int) $query->get( 'paged' ) <= 1 ) {
				$clauses['limits'] = '';
			}
		}

		if ( null !== $preferred ) {
			// Slugs are unique per edition, so several posts may answer a lookup
			// by slug. Exactly one of them is the result, before WordPress checks
			// whether the visitor may read it: a published post first (the
			// request edition's, else the nearest one a market language shows
			// market pages from, else one kept only in an edition it shows them
			// from or another edition's, which the address check redirects to
			// its own address), else the request edition's.
			$orderby            = trim( (string) ( $clauses['orderby'] ?? '' ) );
			$nearest            = array_map( static fn ( string $own ): string => '(' . self::scoped( $own, "{$wpdb->posts}.post_type", $types ) . ') DESC', $preferred );
			$clauses['orderby'] = "({$wpdb->posts}.post_status = 'publish') DESC, " . implode( ', ', $nearest ) . ( '' === $orderby ? '' : ', ' . $orderby );
			$query->set( self::ONE_POST_ARG, true );
		}

		return $clauses;
	}

	/**
	 * Limit a query that names editions although WordPress skips query
	 * filters for it (`suppress_filters`, the default of `get_posts()`).
	 * WordPress then skips every `posts_*` clause filter, so the index join
	 * cannot run, and SiteChorus never turns `suppress_filters` off, which
	 * would run other plugins' filters too. Instead a taxonomy condition on
	 * the edition taxonomy goes into the query's `tax_query` here: the
	 * named editions, minus hidden ones for callers who may not see them;
	 * for every edition (`all`, `lang => ''`) only the hidden ones left
	 * out. Queries without editions of their own stay unlimited.
	 *
	 * Two differences from the join: a post the background assignment has
	 * not reached yet has no edition term, so it is missing when the main
	 * edition is asked for; and types that are not translatable (such as
	 * attachments) have none either, so they drop out of `post_type =>
	 * 'any'` queries. Singular lookups are never limited.
	 *
	 * @param mixed $query Query about to run.
	 */
	public static function limit_unfiltered( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->get( 'suppress_filters' ) || ! taxonomy_exists( EditionTerms::POST_TAXONOMY ) ) {
			return;
		}

		$explicit = self::query_editions( $query );

		if ( null === $explicit ) {
			return;
		}

		$document = EditionUrls::current()->document();
		$excluded = array_values( array_intersect( RequestContext::hides_hidden_editions() ? self::hidden_editions() : array(), $document->ids() ) );

		if ( $explicit['all'] ) {
			if ( array() === $excluded ) {
				return;
			}

			$clause = array(
				'taxonomy'         => EditionTerms::POST_TAXONOMY,
				'field'            => 'slug',
				'terms'            => $excluded,
				'operator'         => 'NOT IN',
				'include_children' => false,
			);
		} else {
			$chosen = array_values( array_diff( array_intersect( $explicit['editions'], $document->ids() ), $excluded ) );

			if ( array() === $chosen ) {
				$query->set( 'post__in', array( 0 ) );
				return;
			}

			if ( array() === array_diff( $document->ids(), $chosen ) ) {
				return;
			}

			$clause = array(
				'taxonomy'         => EditionTerms::POST_TAXONOMY,
				'field'            => 'slug',
				'terms'            => $chosen,
				'operator'         => 'IN',
				'include_children' => false,
			);
		}//end if

		$existing = $query->get( 'tax_query' );
		$limited  = array( $clause );

		if ( is_array( $existing ) && array() !== $existing ) {
			$limited = array(
				'relation' => 'AND',
				$existing,
				$clause,
			);
		}

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The only condition WordPress still applies to queries that skip filters.
		$query->set( 'tax_query', $limited );
	}

	/**
	 * Keep only the chosen post of a front-end lookup by slug, before
	 * WordPress checks whether the visitor may read it.
	 *
	 * @param mixed $posts Posts found.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function keep_first_post( mixed $posts, mixed $query ): mixed {
		if ( ! is_array( $posts ) || count( $posts ) < 2 || ! $query instanceof WP_Query || true !== $query->get( self::ONE_POST_ARG ) ) {
			return $posts;
		}

		$query->found_posts   = 1;
		$query->max_num_pages = 1;

		return array_slice( $posts, 0, 1 );
	}

	/**
	 * Keep one template per slug in a template lookup that falls back to the
	 * main edition: the first, which the order made the request edition's
	 * published one when there is one.
	 *
	 * @param mixed $posts Posts found.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function keep_one_template_per_slug( mixed $posts, mixed $query ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || ! is_int( $query->get( self::ONE_PER_SLUG_ARG, null ) ) ) {
			return $posts;
		}

		$kept = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				return $posts;
			}

			$key = $post->post_type . '|' . $post->post_name;

			if ( ! isset( $kept[ $key ] ) ) {
				$kept[ $key ] = $post;
			}
		}

		$kept  = array_values( $kept );
		$limit = (int) $query->get( self::ONE_PER_SLUG_ARG );

		return $limit > 0 ? array_slice( $kept, 0, $limit ) : $kept;
	}

	/**
	 * On a term archive of an edition that falls back or shows market pages,
	 * widen the main query's taxonomy condition from the archive's term to
	 * the term and its group's members in the edition and the stand-in
	 * editions (with their descendants where the query includes children),
	 * so content assigned only to the counterpart term is listed too. The
	 * listing's one-per-group rule keeps one post per translation group.
	 * Stored relationships do not change.
	 *
	 * The archive's term is the queried object WordPress loads for the page
	 * anyway; the family comes from one cached index query that also gives
	 * the term taxonomy IDs, so WordPress needs no term lookups for the
	 * condition. Descendants are converted by WordPress, as it does for the
	 * archive's own children.
	 *
	 * @param mixed $query Query whose taxonomy query was just parsed.
	 */
	public static function widen_term_archive( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $query->is_main_query() || $query->is_singular() || ! ( $query->is_category() || $query->is_tag() || $query->is_tax() ) || ! self::index_ready() ) {
			return;
		}

		$editions = self::archive_editions( $query );

		if ( count( $editions ) < 2 || ! $query->tax_query instanceof WP_Tax_Query ) {
			return;
		}

		$found = $query->get_queried_object();

		if ( ! $found instanceof WP_Term || ! ( new TranslatableTypes() )->is_taxonomy( $found->taxonomy ) ) {
			return;
		}

		$term = self::term_at_path( $query, $found );

		foreach ( $query->tax_query->queries as $key => $clause ) {
			if ( ! is_array( $clause ) || ! self::names_term( $clause, $term ) ) {
				continue;
			}

			$family = self::term_family( $term, $editions );

			if ( count( $family ) < 2 && $term === $found ) {
				return;
			}

			$widened  = array(
				'taxonomy'         => $term->taxonomy,
				'terms'            => array_values( $family ),
				'field'            => 'term_taxonomy_id',
				'operator'         => 'IN',
				'include_children' => false,
			);
			$children = array();

			if ( ! empty( $clause['include_children'] ) && is_taxonomy_hierarchical( $term->taxonomy ) ) {
				foreach ( array_keys( $family ) as $member ) {
					$below    = get_term_children( $member, $term->taxonomy );
					$children = array_merge( $children, is_array( $below ) ? array_map( 'intval', $below ) : array() );
				}
			}

			$query->tax_query->queries[ $key ] = array() === $children ? $widened : array(
				'relation' => 'OR',
				$widened,
				array(
					'taxonomy'         => $term->taxonomy,
					'terms'            => array_values( array_unique( $children ) ),
					'field'            => 'term_id',
					'operator'         => 'IN',
					'include_children' => false,
				),
			);

			return;
		}//end foreach
	}

	/**
	 * The editions whose content a term archive lists: the request edition,
	 * then those that stand in for it (`FallbackSelection`), also where a
	 * market language shows no post type of theirs, because content without a
	 * language is in their terms too. Empty for any other listing.
	 *
	 * @param WP_Query $query Query.
	 * @return list<string>
	 */
	private static function archive_editions( WP_Query $query ): array {
		$fallback = self::content_fallback( $query );

		if ( null !== $fallback ) {
			return $fallback->editions();
		}

		$edition = RequestContext::is_front() && ! $query->is_feed() ? self::listing_edition( self::query_editions( $query ), ! $query->is_singular() ) : null;

		return null === $edition ? array() : MarketPages::lookup_order( $edition, EditionUrls::current()->document(), RequestContext::hides_hidden_editions() );
	}

	/**
	 * The term whose archive a request in a market language asks for.
	 * WordPress looks a term up by the last part of its path alone, and the
	 * market language and one it shows archives from can have two terms with
	 * that slug below different parents. Where addresses carry the parents,
	 * the whole path decides, and the page is about that term.
	 *
	 * @param WP_Query $query Main query of a term archive.
	 * @param WP_Term  $found The term WordPress found.
	 * @return WP_Term
	 */
	private static function term_at_path( WP_Query $query, WP_Term $found ): WP_Term {
		$market   = CurrentRequest::edition();
		$document = EditionUrls::current()->document();
		$taxonomy = get_taxonomy( $found->taxonomy );
		// The query's own variable keeps only the last part; what the address asked for is in the arguments.
		$asked = false === $taxonomy || ! is_string( $taxonomy->query_var ) || ! is_array( $query->query ) ? '' : ( $query->query[ $taxonomy->query_var ] ?? '' );

		if ( ! is_string( $asked ) || '' === $asked || ! MarketPages::uses_market_pages( $market, $document ) || ! TermPaths::carry_parents( $found->taxonomy ) || TermPaths::normalized( $asked ) === TermPaths::of( $found ) ) {
			return $found;
		}

		$term = TermPaths::find( $asked, $found->taxonomy, MarketPages::lookup_order( $market, $document, RequestContext::hides_hidden_editions() ) );

		if ( null === $term || $term->term_id === $found->term_id || ! $query->tax_query instanceof WP_Tax_Query ) {
			return $found;
		}

		$query->queried_object    = $term;
		$query->queried_object_id = (int) $term->term_id;

		$query->tax_query->queried_terms[ $term->taxonomy ] = array(
			'terms' => array( (int) $term->term_id ),
			'field' => 'term_id',
		);

		return $term;
	}

	/**
	 * A term and the members of its group in some editions, as term ID =>
	 * term taxonomy ID, the term first. Loads the group with
	 * `Counterparts`, which the page's alternates read again.
	 *
	 * @param WP_Term  $term     Archive term.
	 * @param string[] $editions Editions whose members belong to the family.
	 * @phpstan-param list<string> $editions
	 * @return array<int,int>
	 */
	private static function term_family( WP_Term $term, array $editions ): array {
		$family = array( (int) $term->term_id => (int) $term->term_taxonomy_id );

		foreach ( ( new Counterparts() )->members( ObjectRef::term( (int) $term->term_id ) ) as $member ) {
			if ( in_array( $member['edition'], $editions, true ) ) {
				$family[ $member['id'] ] = $member['term_taxonomy_id'];
			}
		}

		return $family;
	}

	/**
	 * Whether a taxonomy query clause selects exactly the archive's term.
	 *
	 * @param array<mixed> $clause Clause.
	 * @param WP_Term      $term   The archive's term.
	 * @return bool
	 */
	private static function names_term( array $clause, WP_Term $term ): bool {
		if ( ( $clause['taxonomy'] ?? '' ) !== $term->taxonomy || 'IN' !== strtoupper( (string) ( $clause['operator'] ?? 'IN' ) ) ) {
			return false;
		}

		$terms = array_values( array_unique( array_map( 'strval', (array) ( $clause['terms'] ?? array() ) ) ) );

		if ( 1 !== count( $terms ) ) {
			return false;
		}

		return match ( (string) ( $clause['field'] ?? 'term_id' ) ) {
			// The address carries the slug as typed; WordPress normalises it the same way.
			'slug'             => sanitize_title_for_query( $terms[0] ) === $term->slug,
			'name'             => $terms[0] === $term->name,
			'term_taxonomy_id' => (int) $terms[0] === (int) $term->term_taxonomy_id,
			default            => (int) $terms[0] === (int) $term->term_id,
		};
	}

	/**
	 * For a front-end lookup of a single post by slug, the conditions that a
	 * post is in each edition the lookup prefers, nearest first: the request
	 * edition, then those a market language shows market pages from. Where
	 * it shows them from several, one that is not kept only in its own
	 * edition comes before those. Null for any other query, and on a site
	 * with one edition.
	 *
	 * @param WP_Query $query Query.
	 * @return non-empty-list<string>|null
	 */
	private static function preferred_edition_conditions( WP_Query $query ): ?array {
		if ( ! RequestContext::is_front() || ! $query->is_singular() || '' === (string) $query->get( 'name' ) || ! empty( $query->get( 'p' ) ) ) {
			return null;
		}

		$conditions = array();
		$order      = MarketPages::lookup_order( CurrentRequest::edition(), EditionUrls::current()->document(), RequestContext::hides_hidden_editions() );

		foreach ( $order as $position => $edition ) {
			$condition = self::condition( new EditionSelection( array( $edition ) ) );

			if ( 1 === $position && count( $order ) > 2 ) {
				$conditions[] = self::condition( new EditionSelection( array_slice( $order, 1 ) ) ) . ' AND COALESCE(' . self::ALIAS . ".role, '') <> '" . MarketPages::ROLE_MARKET_ONLY . "'";
			}

			if ( null !== $condition ) {
				$conditions[] = $condition;
			}
		}

		return array() === $conditions ? null : $conditions;
	}

	/**
	 * Limit a term query.
	 *
	 * @param mixed $clauses    Query clauses.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Query arguments.
	 * @return mixed
	 */
	public static function filter_terms( mixed $clauses, mixed $taxonomies, mixed $args ): mixed {
		if ( ! is_array( $clauses ) || ! is_array( $args ) || ! self::index_ready() ) {
			return $clauses;
		}

		// The name of a term the post being saved has means that term, in a hidden language too.
		if ( array() !== PostTerms::assigned_by_name( $taxonomies, $args ) ) {
			return $clauses;
		}

		$selection = self::terms_selection( $args );
		$scope     = self::taxonomies_scope( is_array( $taxonomies ) ? $taxonomies : array() );

		if ( null === $scope ) {
			return $clauses;
		}

		$condition = null === $selection ? null : self::condition( $selection );
		// A term being saved checks its slug in its own edition.
		$preferred = TermMutationScope::covers( $taxonomies, $args ) ? null : self::preferred_term_condition( $args );

		if ( null === $condition && null === $preferred ) {
			return $clauses;
		}

		$clauses['join'] = ( $clauses['join'] ?? '' ) . self::join( 'term', 't.term_id' );

		foreach ( array( $condition, $preferred ) as $part ) {
			if ( null !== $part ) {
				$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . self::scoped( $part, 'tt.taxonomy', $scope );
			}
		}

		return $clauses;
	}

	/**
	 * For a front-end lookup of terms by slug, the condition that keeps the
	 * request edition's term when it has one with that slug in the taxonomy,
	 * else the one of the nearest edition a market language shows market
	 * pages from, and every edition's otherwise; else null. Term archives,
	 * `get_term_by()` and tax queries then find the request edition's term
	 * first, in the same query.
	 *
	 * @param array<mixed> $args Term query arguments.
	 * @return string|null
	 */
	private static function preferred_term_condition( array $args ): ?string {
		if ( ! RequestContext::is_front() || empty( $args['slug'] ) || ! empty( $args['object_ids'] ) || self::$rest_term_lists > 0 || null !== self::term_editions( $args ) ) {
			return null;
		}

		$document  = EditionUrls::current()->document();
		$preferred = MarketPages::lookup_order( CurrentRequest::edition(), $document, RequestContext::hides_hidden_editions() );

		if ( null === self::condition( new EditionSelection( $preferred ) ) ) {
			return null;
		}

		$kept   = array();
		$nearer = array();

		foreach ( $preferred as $edition ) {
			$own      = (string) self::condition( new EditionSelection( array( $edition ) ) );
			$kept[]   = array() === $nearer ? $own : "({$own} AND NOT " . self::same_slug_in( $nearer ) . ')';
			$nearer[] = $edition;
		}

		return '(' . implode( ' OR ', $kept ) . ' OR NOT ' . self::same_slug_in( $nearer ) . ')';
	}

	/**
	 * SQL condition that one of some editions has a term with the slug and
	 * taxonomy of the one a term query looks at.
	 *
	 * @param string[] $editions Edition IDs.
	 * @phpstan-param list<string> $editions
	 * @return string
	 */
	private static function same_slug_in( array $editions ): string {
		global $wpdb;

		$table = esc_sql( ( new IndexTable() )->name() );
		$in    = ( new EditionSelection( $editions ) )->condition( 'sitechorus_es.edition', EditionUrls::current()->document() ) ?? '1 = 1';

		return "EXISTS (SELECT 1 FROM {$wpdb->terms} AS sitechorus_et
			INNER JOIN {$wpdb->term_taxonomy} AS sitechorus_ett ON sitechorus_ett.term_id = sitechorus_et.term_id
			LEFT JOIN `{$table}` AS sitechorus_es ON (sitechorus_es.object_type = 'term' AND sitechorus_es.object_id = sitechorus_et.term_id)
			WHERE sitechorus_et.slug = t.slug AND sitechorus_ett.taxonomy = tt.taxonomy AND {$in})";
	}

	/**
	 * Leave comments on posts of hidden editions out of comment queries for
	 * visitors who may not see them (comment feeds, recent comments).
	 *
	 * @param mixed $clauses Query clauses.
	 * @return mixed
	 */
	public static function filter_comments( mixed $clauses ): mixed {
		global $wpdb;

		if ( ! is_array( $clauses ) || ! RequestContext::has_request_edition() || ! RequestContext::hides_hidden_editions() || ! self::index_ready() ) {
			return $clauses;
		}

		$condition = self::condition( new EditionSelection( null, self::hidden_editions() ) );

		if ( null === $condition ) {
			return $clauses;
		}

		$clauses['join']  = ( $clauses['join'] ?? '' ) . self::join( 'post', "{$wpdb->comments}.comment_post_ID" );
		$clauses['where'] = ( $clauses['where'] ?? '' ) . ( '' === trim( (string) ( $clauses['where'] ?? '' ) ) ? '' : ' AND ' ) . $condition;

		return $clauses;
	}

	/**
	 * Join for `wp_get_archives()`.
	 *
	 * @param mixed $join Join clause.
	 * @param mixed $args Archive arguments.
	 * @return mixed
	 */
	public static function archives_join( mixed $join, mixed $args ): mixed {
		global $wpdb;

		if ( ! is_string( $join ) || null === self::archives_condition( $args ) ) {
			return $join;
		}

		return $join . self::join( 'post', "{$wpdb->posts}.ID" );
	}

	/**
	 * Condition for `wp_get_archives()`.
	 *
	 * @param mixed $where Where clause.
	 * @param mixed $args  Archive arguments.
	 * @return mixed
	 */
	public static function archives_where( mixed $where, mixed $args ): mixed {
		$condition = self::archives_condition( $args );

		if ( ! is_string( $where ) || null === $condition ) {
			return $where;
		}

		return $where . ' AND ' . $condition;
	}

	/**
	 * Join for previous and next post links.
	 *
	 * @param mixed $join           Join clause.
	 * @param mixed $in_same_term   Whether the post must share a term.
	 * @param mixed $excluded_terms Excluded terms.
	 * @param mixed $taxonomy       Taxonomy.
	 * @param mixed $post           Current post.
	 * @return mixed
	 */
	public static function adjacent_join( mixed $join, mixed $in_same_term = false, mixed $excluded_terms = '', mixed $taxonomy = '', mixed $post = null ): mixed {
		if ( ! is_string( $join ) || null === self::adjacent_condition( $post ) ) {
			return $join;
		}

		return $join . self::join( 'post', 'p.ID' );
	}

	/**
	 * Condition for previous and next post links: posts of the same edition.
	 *
	 * @param mixed $where          Where clause.
	 * @param mixed $in_same_term   Whether the post must share a term.
	 * @param mixed $excluded_terms Excluded terms.
	 * @param mixed $taxonomy       Taxonomy.
	 * @param mixed $post           Current post.
	 * @return mixed
	 */
	public static function adjacent_where( mixed $where, mixed $in_same_term = false, mixed $excluded_terms = '', mixed $taxonomy = '', mixed $post = null ): mixed {
		$condition = self::adjacent_condition( $post );

		if ( ! is_string( $where ) || null === $condition ) {
			return $where;
		}

		return $where . ' AND ' . $condition;
	}

	/**
	 * Which editions a post query lists, or null for all without exception.
	 *
	 * @param WP_Query $query Query.
	 * @return EditionSelection|null
	 */
	public static function posts_selection( WP_Query $query ): ?EditionSelection {
		$explicit = self::query_editions( $query );

		return self::selection( $explicit, ! $query->is_singular() );
	}

	/**
	 * A core REST callback starts. Term queries of term collections stay
	 * limited whatever selector (`include`, `slug`, ...) the request uses.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @return mixed
	 */
	public static function enter_rest_term_list( mixed $response, mixed $handler ): mixed {
		if ( self::is_rest_term_list( $handler ) ) {
			++self::$rest_term_lists;
		}

		return $response;
	}

	/**
	 * A core REST callback finished.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @return mixed
	 */
	public static function leave_rest_term_list( mixed $response, mixed $handler ): mixed {
		if ( self::is_rest_term_list( $handler ) ) {
			self::$rest_term_lists = max( 0, self::$rest_term_lists - 1 );
		}

		return $response;
	}

	/**
	 * Which editions a term query lists, or null for all without exception.
	 *
	 * - A query that names editions gets them.
	 * - Core REST term collections are listings, whatever selector they use.
	 * - Relationship lookups (`object_ids`) are never limited: they fill the
	 *   object term cache, which every edition shares.
	 * - Other lookups of given terms (`include`, `slug`, `name`,
	 *   `term_taxonomy_id`, `get => all`) only leave hidden editions out for
	 *   visitors without access, so a term at the wrong address can still be
	 *   found and redirected.
	 *
	 * @param array<mixed> $args Term query arguments.
	 * @return EditionSelection|null
	 */
	public static function terms_selection( array $args ): ?EditionSelection {
		$explicit = self::term_editions( $args );

		if ( null !== $explicit || self::$rest_term_lists > 0 ) {
			return self::selection( $explicit, true );
		}

		if ( ! empty( $args['object_ids'] ) ) {
			return null;
		}

		$lookup = 'all' === ( $args['get'] ?? '' );

		foreach ( self::TERM_LOOKUP_ARGS as $name ) {
			$lookup = $lookup || ! empty( $args[ $name ] );
		}

		if ( $lookup ) {
			return RequestContext::hides_hidden_editions() ? new EditionSelection( null, self::hidden_editions() ) : null;
		}

		return self::selection( null, true );
	}

	/**
	 * Whether a REST route handler lists terms of a taxonomy.
	 *
	 * @param mixed $handler Route handler.
	 * @return bool
	 */
	private static function is_rest_term_list( mixed $handler ): bool {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;

		return is_array( $callback ) && ( $callback[0] ?? null ) instanceof WP_REST_Terms_Controller && 'get_items' === ( $callback[1] ?? null );
	}

	/**
	 * The selection for a query.
	 *
	 * @param array{all:bool,editions:list<string>}|null $explicit Editions the query asks for.
	 * @param bool                                       $listing  Whether the query lists content (not a singular lookup).
	 * @return EditionSelection|null
	 */
	private static function selection( ?array $explicit, bool $listing ): ?EditionSelection {
		$excluded = RequestContext::hides_hidden_editions() ? self::hidden_editions() : array();

		if ( null !== $explicit ) {
			return new EditionSelection( $explicit['all'] ? null : $explicit['editions'], $excluded );
		}

		if ( RequestContext::is_front() ) {
			return new EditionSelection( $listing ? array( CurrentRequest::edition()->id ) : null, $excluded );
		}

		if ( RequestContext::is_rest() && RequestContext::has_request_edition() && CurrentRequest::request()->matched_address() ) {
			return new EditionSelection( array( CurrentRequest::edition()->id ), $excluded );
		}

		return array() === $excluded ? null : new EditionSelection( null, $excluded );
	}

	/**
	 * Editions a post query names: its `edition` or `lang` argument, and
	 * every edition for `lang => ''` when code passed it (the key is in the
	 * query's own arguments; WordPress's empty defaults do not count).
	 *
	 * @param WP_Query $query Query.
	 * @return array{all:bool,editions:list<string>}|null
	 */
	public static function query_editions( WP_Query $query ): ?array {
		$explicit = self::explicit( array( $query->get( 'edition', '' ), $query->get( 'lang', '' ) ) );

		return $explicit ?? self::all_languages( is_array( $query->query ) ? $query->query : array() );
	}

	/**
	 * Editions a term query names: its `edition` or `lang` argument, and
	 * every edition for `lang => ''`.
	 *
	 * @param array<mixed> $args Term query arguments.
	 * @return array{all:bool,editions:list<string>}|null
	 */
	public static function term_editions( array $args ): ?array {
		return self::explicit( array( $args['edition'] ?? '', $args['lang'] ?? '' ) ) ?? self::all_languages( $args );
	}

	/**
	 * Every edition, when the arguments pass `lang` as an empty string, as
	 * code written for Polylang does to list all languages; else null.
	 * `edition => ''` keeps meaning no argument.
	 *
	 * @param array<mixed> $args Arguments the caller passed.
	 * @return array{all:bool,editions:list<string>}|null
	 */
	private static function all_languages( array $args ): ?array {
		if ( ! array_key_exists( 'lang', $args ) || '' !== $args['lang'] ) {
			return null;
		}

		return array(
			'all'      => true,
			'editions' => array(),
		);
	}

	/**
	 * Editions a query names, from the first argument that is set.
	 *
	 * @param mixed[] $values Argument values, in order.
	 * @phpstan-param list<mixed> $values
	 * @return array{all:bool,editions:list<string>}|null
	 */
	private static function explicit( array $values ): ?array {
		foreach ( $values as $value ) {
			$parsed = EditionSelection::parse_argument( $value );

			if ( null !== $parsed ) {
				return $parsed;
			}
		}

		return null;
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

	/**
	 * The edition condition for a selection.
	 *
	 * @param EditionSelection $selection Selection.
	 * @return string|null
	 */
	private static function condition( EditionSelection $selection ): ?string {
		return $selection->condition( self::ALIAS . '.edition', EditionUrls::current()->document() );
	}

	/**
	 * Which of the queried post types the condition applies to.
	 *
	 * @param mixed $post_type The query's `post_type`.
	 * @return array{only:bool,types:list<string>,queried:list<string>}|null Null when no queried type is translatable. `queried`: the translatable types the condition is about.
	 */
	private static function post_types_scope( mixed $post_type ): ?array {
		$translatable = ( new TranslatableTypes() )->post_types();

		if ( array() === $translatable ) {
			return null;
		}

		$queried = is_string( $post_type ) && '' !== $post_type ? array( $post_type ) : ( is_array( $post_type ) ? array_values( array_filter( $post_type, 'is_string' ) ) : array() );

		if ( array() === $queried || in_array( 'any', $queried, true ) ) {
			return array(
				'only'    => false,
				'types'   => $translatable,
				'queried' => $translatable,
			);
		}

		$matching = array_values( array_unique( array_intersect( $queried, $translatable ) ) );

		if ( array() === $matching ) {
			return null;
		}

		$only = count( $matching ) === count( array_unique( $queried ) );

		return array(
			'only'    => $only,
			'types'   => $translatable,
			'queried' => $only ? $matching : $translatable,
		);
	}

	/**
	 * The edition condition of each post type a query is about: the
	 * selection's, except where listings fall back (`FallbackSelection`), and
	 * the main edition's for template listings outside a request edition.
	 *
	 * @param WP_Query                                                 $query Query.
	 * @param array{only:bool,types:list<string>,queried:list<string>} $scope Type scope.
	 * @return array<string,string|null> Post type => condition, null for none.
	 */
	private static function type_conditions( WP_Query $query, array $scope ): array {
		$explicit  = self::query_editions( $query );
		$listing   = ! $query->is_singular();
		$selection = self::selection( $explicit, $listing );
		$base      = null === $selection ? null : self::condition( $selection );
		$edition   = self::listing_edition( $explicit, $listing );
		$document  = EditionUrls::current()->document();
		$content   = null !== $edition && RequestContext::is_front() && ! $query->is_feed() ? FallbackSelection::for_edition( $edition, $document, RequestContext::hides_hidden_editions() ) : null;
		$site      = null === $edition ? null : FallbackSelection::always( $edition->id, $document );
		$templates = null === $explicit && $listing && null === $edition ? self::condition( new EditionSelection( array( $document->main()->id ) ) ) : $base;

		$conditions = array();

		foreach ( $scope['queried'] as $type ) {
			if ( in_array( $type, TranslatableTypes::SITE_BUILDING_POST_TYPES, true ) ) {
				$conditions[ $type ] = null !== $site ? self::fallback_condition( $site ) : ( in_array( $type, TranslatableTypes::TEMPLATE_POST_TYPES, true ) ? $templates : $base );
			} else {
				$conditions[ $type ] = null !== $content ? self::fallback_condition( $content ) : $base;
			}
		}

		return $conditions;
	}

	/**
	 * For a listing of templates or template parts only that falls back to
	 * the main edition, its selection; else null.
	 *
	 * @param WP_Query                                                 $query Query.
	 * @param array{only:bool,types:list<string>,queried:list<string>} $scope Type scope.
	 * @return FallbackSelection|null
	 */
	private static function template_fallback( WP_Query $query, array $scope ): ?FallbackSelection {
		if ( ! $scope['only'] || array() !== array_diff( $scope['queried'], TranslatableTypes::TEMPLATE_POST_TYPES ) ) {
			return null;
		}

		$explicit = self::query_editions( $query );
		$edition  = self::listing_edition( $explicit, ! $query->is_singular() );

		return null === $edition ? null : FallbackSelection::always( $edition->id, EditionUrls::current()->document() );
	}

	/**
	 * The fallback selection of a front-end content listing, or null.
	 *
	 * @param WP_Query $query Query.
	 * @return FallbackSelection|null
	 */
	private static function content_fallback( WP_Query $query ): ?FallbackSelection {
		// Feeds list only the edition's own items.
		if ( ! RequestContext::is_front() || $query->is_feed() ) {
			return null;
		}

		$explicit = self::query_editions( $query );
		$edition  = self::listing_edition( $explicit, ! $query->is_singular() );

		return null === $edition ? null : FallbackSelection::for_edition( $edition, EditionUrls::current()->document(), RequestContext::hides_hidden_editions() );
	}

	/**
	 * The edition a listing without editions of its own is limited to: the
	 * request edition on the front end and in core REST under an edition's
	 * address; else null.
	 *
	 * @param array{all:bool,editions:list<string>}|null $explicit Editions the query asks for.
	 * @param bool                                       $listing  Whether the query lists content.
	 * @return Edition|null
	 */
	private static function listing_edition( ?array $explicit, bool $listing ): ?Edition {
		if ( null !== $explicit || ! $listing ) {
			return null;
		}

		if ( RequestContext::is_front() || ( RequestContext::is_rest() && RequestContext::has_request_edition() && CurrentRequest::request()->matched_address() ) ) {
			return CurrentRequest::edition();
		}

		return null;
	}

	/**
	 * The SQL condition of a fallback selection on the joined index table.
	 *
	 * @param FallbackSelection $fallback Selection.
	 * @param string            $listed   Reference of the listed posts table, when the query gives it an alias.
	 * @return string
	 */
	private static function fallback_condition( FallbackSelection $fallback, string $listed = '' ): string {
		global $wpdb;

		return $fallback->condition( self::ALIAS, esc_sql( ( new IndexTable() )->name() ), $wpdb->posts, EditionUrls::current()->document(), $listed );
	}

	/**
	 * One condition from conditions per post type. Types that share a
	 * condition are grouped; a query about one condition gets it as before.
	 *
	 * @param array<string,string|null>                                $conditions Post type => condition.
	 * @param string                                                   $column     Qualified type column.
	 * @param array{only:bool,types:list<string>,queried:list<string>} $scope      Type scope.
	 * @return string|null
	 */
	private static function by_type( array $conditions, string $column, array $scope ): ?string {
		$groups = array();

		foreach ( $conditions as $type => $condition ) {
			$groups[ $condition ?? '' ][] = (string) $type;
		}

		if ( count( $groups ) <= 1 ) {
			$condition = (string) array_key_first( $groups );

			return '' === $condition ? null : self::scoped( $condition, $column, $scope );
		}

		$parts = $scope['only'] ? array() : array( "{$column} NOT IN (" . EditionSelection::quoted( $scope['types'] ) . ')' );

		foreach ( $groups as $condition => $types ) {
			$in      = "{$column} IN (" . EditionSelection::quoted( $types ) . ')';
			$parts[] = '' === $condition ? $in : "({$in} AND {$condition})";
		}

		return '(' . implode( ' OR ', $parts ) . ')';
	}

	/**
	 * Which of the queried taxonomies the condition applies to.
	 *
	 * @param array<mixed> $taxonomies Queried taxonomies; empty for all.
	 * @return array{only:bool,types:list<string>}|null Null when none is translatable.
	 */
	private static function taxonomies_scope( array $taxonomies ): ?array {
		$translatable = ( new TranslatableTypes() )->taxonomies();
		$queried      = array_values( array_filter( $taxonomies, 'is_string' ) );

		if ( array() === $translatable ) {
			return null;
		}

		if ( array() === $queried ) {
			return array(
				'only'  => false,
				'types' => $translatable,
			);
		}

		$matching = array_values( array_intersect( $queried, $translatable ) );

		if ( array() === $matching ) {
			return null;
		}

		return array(
			'only'  => count( $matching ) === count( $queried ),
			'types' => $translatable,
		);
	}

	/**
	 * The condition, applied only to translatable types in mixed queries.
	 *
	 * @param string                              $condition Edition condition.
	 * @param string                              $column    Qualified type column.
	 * @param array{only:bool,types:list<string>} $scope     Type scope.
	 * @return string
	 */
	private static function scoped( string $condition, string $column, array $scope ): string {
		if ( $scope['only'] ) {
			return "({$condition})";
		}

		return "({$column} NOT IN (" . EditionSelection::quoted( $scope['types'] ) . ") OR {$condition})";
	}

	/**
	 * The LEFT JOIN on the index table.
	 *
	 * @param string $kind      `post` or `term`.
	 * @param string $id_column Qualified object ID column.
	 * @return string
	 */
	private static function join( string $kind, string $id_column ): string {
		$table = esc_sql( ( new IndexTable() )->name() );
		$alias = self::ALIAS;

		return " LEFT JOIN `{$table}` AS {$alias} ON ({$alias}.object_type = '" . esc_sql( $kind ) . "' AND {$alias}.object_id = {$id_column})";
	}

	/**
	 * Condition for `wp_get_archives()` on the front end, or null.
	 *
	 * @param mixed $args Archive arguments.
	 * @return string|null
	 */
	private static function archives_condition( mixed $args ): ?string {
		if ( ! RequestContext::is_front() || ! self::index_ready() ) {
			return null;
		}

		$post_type = is_array( $args ) && is_string( $args['post_type'] ?? null ) ? $args['post_type'] : 'post';

		if ( ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return null;
		}

		$fallback = in_array( $post_type, TranslatableTypes::SITE_BUILDING_POST_TYPES, true ) ? null : FallbackSelection::for_edition( CurrentRequest::edition(), EditionUrls::current()->document(), RequestContext::hides_hidden_editions() );

		if ( null !== $fallback ) {
			return self::fallback_condition( $fallback );
		}

		$selection = self::selection( null, true );

		return null === $selection ? null : self::condition( $selection );
	}

	/**
	 * Condition for previous and next post links on the front end, or null.
	 *
	 * @param mixed $post Current post.
	 * @return string|null
	 */
	private static function adjacent_condition( mixed $post ): ?string {
		if ( ! RequestContext::is_front() || ! $post instanceof WP_Post || ! self::index_ready() ) {
			return null;
		}

		$edition = ( new ObjectEditions() )->of_post( $post );

		if ( null === $edition ) {
			return null;
		}

		$document = EditionUrls::current()->document();
		$own      = $document->find( $edition );
		$current  = CurrentRequest::edition();

		// A market page's neighbours are those of the market language's listing.
		if ( $current->id !== $edition && MarketPages::uses_market_pages( $current, $document ) && ( new MarketPages() )->is_shown( $post, $current ) ) {
			$own     = $current;
			$edition = $current->id;
		}

		$fallback = null === $own || in_array( $post->post_type, TranslatableTypes::SITE_BUILDING_POST_TYPES, true ) ? null : FallbackSelection::for_edition( $own, $document, RequestContext::hides_hidden_editions() );

		if ( null !== $fallback ) {
			return self::fallback_condition( $fallback, 'p' );
		}

		$excluded = RequestContext::hides_hidden_editions() ? self::hidden_editions() : array();

		return self::condition( new EditionSelection( array( $edition ), $excluded ) );
	}

	/**
	 * Whether the index table exists, so queries may join it.
	 *
	 * @return bool
	 */
	private static function index_ready(): bool {
		return IndexTable::is_ready();
	}
}
