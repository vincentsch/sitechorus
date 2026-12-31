<?php
/**
 * WordPress's built-in sitemaps.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\SharedContent;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Query;
use WP_Sitemaps;
use WP_Term;
use WP_User;

/**
 * WordPress's built-in sitemaps, one set per edition: the main edition's
 * index at `/wp-sitemap.xml`, each other live edition's at its own home
 * (`/de/wp-sitemap.xml` or the edition's domain). Each lists what
 * WordPress's own providers list, limited to the request edition and to
 * what search engines may index:
 *
 * - posts: the edition's published posts of each public type (posts of
 *   other editions, fallback originals included, never appear); a market
 *   language lists its market pages as well, at their market addresses
 *   (`PluginOutput::sitemap_query_args()`, public view);
 * - terms: the edition's terms whose archives list posts of their own
 *   (`Content\OwnCounts`); a market language lists every term archive that
 *   lists something there, also those it shows from other languages, at
 *   their market addresses (`PluginOutput::sitemap_term_query_args()`);
 * - content that is not translated: in the main edition's only, although
 *   every edition shows it (`Seo\SharedContent`);
 * - users: authors with published posts in the edition;
 * - the site's own routes (`Routing\OwnRoutes`), when it declares any: the
 *   one provider SiteChorus adds (`CoreRouteSitemaps`).
 *
 * Archives WordPress does not list stay out. A hidden edition has no
 * sitemaps, for anyone. `SitemapRenderer` adds the alternates of each entry
 * (posts, terms, the edition's home, authors and the site's own routes),
 * and `robots.txt` lists every live edition's index.
 */
final class CoreSitemaps {

	/**
	 * Query argument that asks for the editions of the posts found.
	 */
	private const PRIME_ARG = 'sitechorus_prime_editions';

	/**
	 * The post types an author archive lists, which its own content and the
	 * authors of the users sitemaps count.
	 */
	public const AUTHOR_TYPES = array( 'post' );

	/**
	 * Objects of the entries built for the sitemap being served, by address.
	 *
	 * @var array<string,ObjectRef>
	 */
	private static array $entries = array();

	/**
	 * Addresses of entries for the edition's home listing its latest posts.
	 *
	 * @var array<string,bool>
	 */
	private static array $homes = array();

	/**
	 * Authors of the author archive entries built for the sitemap being
	 * served, by address.
	 *
	 * @var array<string,int>
	 */
	private static array $authors = array();

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'wp_sitemaps_init', array( self::class, 'use_renderer' ), 10, 1 );
		add_action( 'wp_sitemaps_init', array( self::class, 'add_routes' ), 10, 1 );
		add_filter( 'request', array( self::class, 'hidden_edition_request' ), 20, 1 );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'posts_args' ), 10, 2 );
		add_filter( 'posts_clauses', array( PluginOutput::class, 'market_clauses' ), 10, 2 );
		add_filter( 'posts_results', array( self::class, 'prime_editions' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_entry', array( self::class, 'post_entry' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_show_on_front_entry', array( self::class, 'home_entry' ), 10, 1 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( self::class, 'terms_args' ), 10, 2 );
		add_filter( 'terms_clauses', array( PluginOutput::class, 'market_term_clauses' ), 10, 3 );
		add_filter( 'terms_pre_query', array( PluginOutput::class, 'prime_market_terms' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_entry', array( self::class, 'term_entry' ), 10, 4 );
		add_filter( 'wp_sitemaps_users_query_args', array( self::class, 'users_args' ), 10, 1 );
		add_filter( 'wp_sitemaps_users_entry', array( self::class, 'user_entry' ), 10, 2 );
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 20, 2 );
	}

	/**
	 * Render sitemaps with the alternates of their entries.
	 *
	 * @param mixed $sitemaps WordPress's sitemaps.
	 */
	public static function use_renderer( mixed $sitemaps ): void {
		if ( $sitemaps instanceof WP_Sitemaps ) {
			$sitemaps->renderer = new SitemapRenderer();
		}
	}

	/**
	 * Add the sitemaps of the site's own routes, where the site declares any
	 * when WordPress sets its sitemaps up (`OwnRoutes::in_sitemaps()`). When
	 * WordPress refuses the provider, a developer is told: those pages are
	 * then in no sitemap.
	 *
	 * @param mixed $sitemaps WordPress's sitemaps.
	 */
	public static function add_routes( mixed $sitemaps ): void {
		if ( ! $sitemaps instanceof WP_Sitemaps || ! OwnRoutes::in_sitemaps( $sitemaps ) ) {
			return;
		}

		if ( ! $sitemaps->registry->add_provider( CoreRouteSitemaps::NAME, new CoreRouteSitemaps() ) ) {
			_doing_it_wrong(
				'WP_Sitemaps_Registry::add_provider',
				esc_html( sprintf( 'WordPress\'s sitemaps refused SiteChorus\'s provider "%1$s" for the pages of %2$s, so those pages are in no sitemap: another provider has its name, the sitemaps have as many providers as they take, or a callback of wp_sitemaps_add_provider removed it.', CoreRouteSitemaps::NAME, OwnRoutes::FILTER ) ),
				'0.1.0'
			);
		}
	}

	/**
	 * A sitemap of a hidden edition is a 404, also for people who may see
	 * the edition.
	 *
	 * @param mixed $query_vars Query variables.
	 * @return mixed
	 */
	public static function hidden_edition_request( mixed $query_vars ): mixed {
		if ( ! is_array( $query_vars ) || ! isset( $query_vars['sitemap'] ) || ! RequestContext::is_front() ) {
			return $query_vars;
		}

		$edition = CurrentRequest::edition();

		return $edition->is_live() || EditionUrls::current()->document()->is_main( $edition->id ) ? $query_vars : array( 'error' => '404' );
	}

	/**
	 * Query arguments of a post type's sitemap: the request edition's posts,
	 * and a market language's market pages. Their links follow the request,
	 * so market pages get their market addresses. No posts of a type the
	 * main edition's sitemap lists; the home WordPress adds to the sitemap
	 * of pages stays.
	 *
	 * @param mixed $args      Query arguments.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function posts_args( mixed $args, mixed $post_type ): mixed {
		if ( is_array( $args ) && is_string( $post_type ) && PluginOutput::leaves_out_posts( $post_type ) ) {
			$args['post__in'] = array( 0 );
		}

		if ( ! is_array( $args ) || ! is_string( $post_type ) || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return $args;
		}

		$args = PluginOutput::sitemap_query_args( $args, array( $post_type ) );
		// Each entry's link needs the post's edition; load them with the posts.
		$args[ self::PRIME_ARG ] = true;

		return $args;
	}

	/**
	 * Load the editions of a sitemap's posts with one query, without the
	 * other terms of the posts.
	 *
	 * @param mixed $posts Posts found.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function prime_editions( mixed $posts, mixed $query ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || true !== $query->get( self::PRIME_ARG ) ) {
			return $posts;
		}

		$ids = array();

		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$ids[] = (int) $post->ID;
			}
		}

		( new EditionTerms() )->prime_relationships( EditionTerms::POST_TAXONOMY, $ids );

		return $posts;
	}

	/**
	 * Remember which post an entry lists, for its alternates.
	 *
	 * @param mixed $entry Sitemap entry.
	 * @param mixed $post  Post.
	 * @return mixed
	 */
	public static function post_entry( mixed $entry, mixed $post ): mixed {
		if ( is_array( $entry ) && is_string( $entry['loc'] ?? null ) && $post instanceof WP_Post && ( new TranslatableTypes() )->is_post_type( $post->post_type ) ) {
			self::$entries[ $entry['loc'] ] = ObjectRef::post( (int) $post->ID );
		}

		return $entry;
	}

	/**
	 * Remember the entry of the edition's home when it lists the latest
	 * posts, for its alternates.
	 *
	 * @param mixed $entry Sitemap entry.
	 * @return mixed
	 */
	public static function home_entry( mixed $entry ): mixed {
		if ( is_array( $entry ) && is_string( $entry['loc'] ?? null ) ) {
			self::$homes[ $entry['loc'] ] = true;
		}

		return $entry;
	}

	/**
	 * Query arguments of a taxonomy's sitemap: the request edition's terms
	 * whose archives list posts of their own, in a market language every
	 * archive that lists something there. Their links follow the request, so
	 * market term archives get their market addresses. No terms of a taxonomy
	 * the main edition's sitemap lists.
	 *
	 * @param mixed $args     Query arguments.
	 * @param mixed $taxonomy Taxonomy.
	 * @return mixed
	 */
	public static function terms_args( mixed $args, mixed $taxonomy ): mixed {
		if ( is_array( $args ) && is_string( $taxonomy ) && PluginOutput::leaves_out_terms( $taxonomy ) ) {
			$args['include'] = array( 0 );
		}

		if ( ! is_array( $args ) || ! is_string( $taxonomy ) || ! ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			return $args;
		}

		return PluginOutput::sitemap_term_query_args( $args );
	}

	/**
	 * Remember which term an entry lists, for its alternates.
	 *
	 * @param mixed $entry    Sitemap entry.
	 * @param mixed $term_id  Term ID.
	 * @param mixed $taxonomy Taxonomy.
	 * @param mixed $term     Term.
	 * @return mixed
	 */
	public static function term_entry( mixed $entry, mixed $term_id, mixed $taxonomy = null, mixed $term = null ): mixed {
		if ( is_array( $entry ) && is_string( $entry['loc'] ?? null ) && is_string( $taxonomy ) && ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			self::$entries[ $entry['loc'] ] = ObjectRef::term( $term instanceof WP_Term ? (int) $term->term_id : (int) $term_id );
		}

		return $entry;
	}

	/**
	 * Query arguments of the users sitemap: authors with published posts in
	 * the request edition, of the type their archives list (`AUTHOR_TYPES`),
	 * so it lists the archives that have content of their own. Posts of
	 * types without editions count for the main edition.
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public static function users_args( mixed $args ): mixed {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$args['include'] = self::authors_in( CurrentRequest::edition()->id, self::AUTHOR_TYPES );

		return $args;
	}

	/**
	 * Remember which author an entry's archive lists, for its alternates.
	 *
	 * @param mixed $entry Sitemap entry.
	 * @param mixed $user  User.
	 * @return mixed
	 */
	public static function user_entry( mixed $entry, mixed $user ): mixed {
		if ( is_array( $entry ) && is_string( $entry['loc'] ?? null ) && $user instanceof WP_User ) {
			self::$authors[ $entry['loc'] ] = (int) $user->ID;
		}

		return $entry;
	}

	/**
	 * IDs of authors with published posts of some types in an edition, at
	 * least `0` so an empty list selects nobody. A market language's market
	 * pages of those types count, as its author archives list them; posts of
	 * types that are not translated count for the main edition only. One
	 * query, cached until posts (and their marks), the index or what the
	 * condition reads change.
	 *
	 * @param string   $edition Edition ID.
	 * @param string[] $types   Post types.
	 * @phpstan-param list<string> $types
	 * @return list<int>
	 */
	public static function authors_in( string $edition, array $types ): array {
		global $wpdb;

		$document = EditionUrls::current()->document();

		if ( ! $document->is_main( $edition ) ) {
			$types = array_values( array_filter( $types, static fn ( string $type ): bool => ! SharedContent::is_post_type( $type ) ) );
		}

		if ( array() === $types ) {
			return array( 0 );
		}

		sort( $types );

		$translatable = array_values( array_intersect( $types, ( new TranslatableTypes() )->post_types() ) );
		$listed       = $document->find( $edition );
		$market       = null === $listed ? null : PluginOutput::market_listing( $listed, $translatable );

		// Both conditions are built from escaped edition IDs and types. The casts let Plugin Check's scan see that; it cannot follow the builders.
		if ( null !== $market ) {
			$condition = (string) $market->condition( 'sitechorus_ai', esc_sql( ( new IndexTable() )->name() ), $wpdb->posts, $document, 'p' );
		} else {
			$condition = (string) ( ( new EditionSelection( array( $edition ) ) )->condition( 'sitechorus_ai.edition', $document ) ?? '1 = 1' );
		}

		$key    = 'authors_in:' . md5( (string) wp_json_encode( array( $edition, $types, $condition ) ) ) . ':' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' );
		$cached = wp_cache_get( $key, IndexTable::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return array_values( array_map( 'intval', $cached ) );
		}

		$own      = array() === $translatable ? array( '' ) : $translatable;
		$all_list = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$own_list = implode( ', ', array_fill( 0, count( $own ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Cached above. The type lists hold one placeholder per type; the edition condition is FallbackSelection's or EditionSelection's, built from escaped edition IDs and types.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.post_author FROM %i AS p
				LEFT JOIN %i AS sitechorus_ai ON (sitechorus_ai.object_type = %s AND sitechorus_ai.object_id = p.ID)
				WHERE p.post_status = 'publish' AND p.post_type IN ({$all_list}) AND ( p.post_type NOT IN ({$own_list}) OR {$condition} )",
				...array_merge( array( $wpdb->posts, ( new IndexTable() )->name(), ObjectRef::POST ), $types, $own )
			)
		);
		// phpcs:enable

		$authors = array_values( array_unique( array_merge( array( 0 ), array_map( 'intval', is_array( $ids ) ? $ids : array() ) ) ) );

		wp_cache_set( $key, $authors, IndexTable::CACHE_GROUP );

		return $authors;
	}

	/**
	 * The objects of the entries built so far, by address.
	 *
	 * @return array<string,ObjectRef>
	 */
	public static function entries(): array {
		return self::$entries;
	}

	/**
	 * Addresses of entries for the edition's home listing its latest posts.
	 *
	 * @return list<string>
	 */
	public static function homes(): array {
		return array_keys( self::$homes );
	}

	/**
	 * The authors of the author archive entries built so far, by address.
	 *
	 * @return array<string,int>
	 */
	public static function authors(): array {
		return self::$authors;
	}

	/**
	 * Forget the entries, once a sitemap is rendered.
	 */
	public static function forget(): void {
		self::$entries = array();
		self::$homes   = array();
		self::$authors = array();

		RouteSitemaps::forget();
	}

	/**
	 * `robots.txt` lists the sitemap index of every live edition, after the
	 * one WordPress adds for the edition of the request. Where that one is
	 * missing, something else wrote the file and names no sitemaps, such as
	 * The SEO Framework when its setting says so; then neither does this.
	 *
	 * @param mixed $output    Contents.
	 * @param mixed $is_public Whether search engines are welcome.
	 * @return mixed
	 */
	public static function robots_txt( mixed $output, mixed $is_public ): mixed {
		if ( ! is_string( $output ) || ! $is_public || ! wp_sitemaps_get_server()->sitemaps_enabled() ) {
			return $output;
		}

		$urls    = EditionUrls::current();
		$current = CurrentRequest::edition();
		$own     = wp_sitemaps_get_server()->index->get_index_url();
		$index   = $urls->base( $own );

		if ( ! str_contains( $output, esc_url( $own ) ) ) {
			return $output;
		}

		foreach ( $urls->document()->all() as $edition ) {
			if ( $edition->is_live() && $edition->id !== $current->id ) {
				$output .= 'Sitemap: ' . esc_url( $urls->localize( $index, $edition ) ) . "\n";
			}
		}

		return $output;
	}
}
