<?php
/**
 * What SiteChorus asks an SEO plugin to print.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Content\Counterparts;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\PageFacts;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Query\EditionSelection;
use SiteChorus\Query\FallbackSelection;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\Indexability;
use SiteChorus\Seo\IndexabilityVerdict;
use SiteChorus\Seo\NoSeoPlugin;
use SiteChorus\Seo\PageAlternates;
use SiteChorus\Seo\RequestType;
use SiteChorus\Seo\SharedContent;
use SiteChorus\Storage\IndexTable;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_Term_Query;

/**
 * The answers the SEO plugin adapters put into the plugin's output, from
 * the same services as SiteChorus's own head tags and sitemaps, so they
 * never disagree:
 *
 * - whether the page is one SiteChorus keeps out of search engines
 *   (stand-ins, archives without content of their own, hidden editions
 *   seen by translators), added through the plugin's robots filter, with
 *   no canonical address;
 * - the Open Graph locales (`og:locale` and its alternates);
 * - the request edition's language for the schema's `inLanguage`;
 * - which posts, pages and terms an edition's sitemap lists, the SQL and
 *   term query arguments that limit a plugin's own sitemap queries to the
 *   request edition, and the
 *   `xhtml:link` alternates of sitemap entries. A market language's
 *   sitemaps list its own posts and its market pages (public view), and
 *   every term archive that lists one of them, at their market addresses,
 *   as the plugin reads them in its context;
 * - on a market page or market term archive, its address in place of a
 *   custom canonical address the original has, and on a page the site
 *   serves from its own rewrite rules the address it gives
 *   (`market_canonical()`, `route()`);
 * - on content that is not translated, its address in the main language in
 *   place of the page's own (`listed_address()`), and that the sitemaps of
 *   the other languages leave it out (`leaves_out_posts()`,
 *   `leaves_out_terms()`);
 * - the other live editions' addresses for `robots.txt`.
 *
 * While an adapter asks its plugin for a robots answer (`asking()`), the
 * adapter's own robots filter stands back, so the question does not turn
 * on itself.
 */
final class PluginOutput {

	/**
	 * XHTML namespace of sitemap alternates.
	 */
	public const XHTML = 'http://www.w3.org/1999/xhtml';

	/**
	 * Alias of the index table joined into plugins' sitemap queries.
	 */
	private const ALIAS = 'sitechorus_si';

	/**
	 * Query argument naming the market language whose own posts and market
	 * pages a sitemap's `WP_Query` lists (`market_clauses()`), or whose term
	 * archives its term query lists (`market_term_clauses()`).
	 */
	public const MARKET_ARG = 'sitechorus_market_sitemap';

	/**
	 * Alias of the index table `market_clauses()` and `market_term_clauses()` join.
	 */
	private const MARKET_ALIAS = 'sitechorus_sm';

	/**
	 * How deep an adapter is in asking its plugin.
	 *
	 * @var int
	 */
	private static int $asking = 0;

	/**
	 * Ask the plugin something while the adapter's robots filters stand back.
	 *
	 * @template T
	 * @param callable():T $question The question.
	 * @return T
	 */
	public static function asking( callable $question ): mixed {
		++self::$asking;

		try {
			return $question();
		} finally {
			--self::$asking;
		}
	}

	/**
	 * Whether an adapter is asking its plugin right now.
	 *
	 * @return bool
	 */
	public static function is_asking(): bool {
		return self::$asking > 0;
	}

	/**
	 * Whether the current front-end page is one SiteChorus keeps out of
	 * search engines with `noindex` (and no canonical address).
	 *
	 * @return bool
	 */
	public static function asks_noindex(): bool {
		if ( self::is_asking() || ! RequestContext::is_front() ) {
			return false;
		}

		$verdict = Alternates::current()->verdict;

		// Search results too: WordPress marks them `noindex` itself, but the plugin prints the robots tag in its place.
		return $verdict->asks_noindex() || IndexabilityVerdict::SEARCH === $verdict->reason;
	}

	/**
	 * The current page's Open Graph locales: the edition's locale first,
	 * then the locale of every indexable version in another edition. Empty
	 * when the page does not take part in hreflang, may not be indexed, or
	 * the site has one live edition.
	 *
	 * @return list<string>
	 */
	public static function open_graph_locales(): array {
		if ( ! RequestContext::is_front() ) {
			return array();
		}

		$page = Alternates::current();

		if ( null !== RequestType::exclusion( $page->type, $page->page ) || ! $page->verdict->indexable || self::live_editions() < 2 ) {
			return array();
		}

		$locales = array( $page->edition->locale );

		foreach ( $page->hreflang() as $version ) {
			if ( ! $version->current ) {
				$locales[] = $version->edition->locale;
			}
		}

		return array_values( array_unique( $locales ) );
	}

	/**
	 * The request edition.
	 *
	 * @return Edition
	 */
	public static function edition(): Edition {
		return CurrentRequest::edition();
	}

	/**
	 * The request edition's language tag, as the schema's `inLanguage`.
	 *
	 * @return string
	 */
	public static function language(): string {
		return CurrentRequest::edition()->language;
	}

	/**
	 * How many editions visitors can read.
	 *
	 * @return int
	 */
	public static function live_editions(): int {
		$live = 0;

		foreach ( EditionUrls::current()->document()->all() as $edition ) {
			$live += $edition->is_live() ? 1 : 0;
		}

		return $live;
	}

	/**
	 * Whether the request edition's sitemaps may answer: live editions and
	 * the main edition do; a hidden edition's sitemaps are a 404 for everyone.
	 *
	 * @return bool
	 */
	public static function serves_sitemaps(): bool {
		$edition = CurrentRequest::edition();

		return $edition->is_live() || EditionUrls::current()->document()->is_main( $edition->id );
	}

	/**
	 * Whether an edition's sitemap lists a post: a post of the request
	 * edition, or one a market language shows as its market page, that
	 * SiteChorus's rules let search engines index; one of a type that is not
	 * translated in the main edition's. The plugin's own rules are the
	 * plugin's.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function lists_post( WP_Post $post ): bool {
		$edition = ( new ObjectEditions() )->of_post( $post );

		if ( null === $edition ) {
			return ! self::leaves_out_posts( $post->post_type );
		}

		$request = CurrentRequest::edition();

		if ( $edition !== $request->id && ! ( MarketPages::uses_market_pages( $request, EditionUrls::current()->document() ) && ( new MarketPages() )->is_shown( $post, $request, true ) ) ) {
			return false;
		}

		return ( new Indexability( new NoSeoPlugin() ) )->of_post( $post, $request )->indexable;
	}

	/**
	 * Whether an edition's sitemap lists an address it did not get from a
	 * post or term (a home, posts page or post type archive the plugin adds
	 * itself): only when it is the request edition's own and that page is
	 * no stand-in, has content of its own and does not only list posts the
	 * main edition's sitemap lists.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function lists_page( string $url ): bool {
		$urls    = EditionUrls::current();
		$edition = $urls->edition_of( $url ) ?? self::at_site_address( $urls );
		$request = CurrentRequest::edition();

		if ( null !== $edition && $request->id !== $edition->id ) {
			return false;
		}

		$post = self::page_post( $url );

		if ( $post instanceof WP_Post ) {
			return self::lists_post( $post );
		}

		if ( self::is_home( $url ) ) {
			foreach ( ( new Alternates() )->for_home( $request ) as $version ) {
				if ( $version->current ) {
					return $version->indexable();
				}
			}
		}

		$type = self::archive_type( $url );

		return null === $type || ( ! self::leaves_out_posts( $type ) && self::has_own_posts( $type ) );
	}

	/**
	 * Whether the request edition's sitemaps leave out the posts and the
	 * archive of a post type: one that is not translated, in every edition
	 * but the main one, whose sitemaps list them (`SharedContent`).
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function leaves_out_posts( string $post_type ): bool {
		return RequestContext::is_front() && SharedContent::is_listed_elsewhere( CurrentRequest::edition() ) && SharedContent::is_post_type( $post_type );
	}

	/**
	 * Whether the request edition's sitemaps leave out the terms of a
	 * taxonomy that is not translated, in every edition but the main one:
	 * when all its archives list the same posts everywhere, as
	 * `leaves_out_posts()` says for posts, and when the edition has no post
	 * of its own in any of them, so each is kept out of search engines
	 * (`no_own_content`). That is so for product categories in German when
	 * only a market language shows products as market pages.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function leaves_out_terms( string $taxonomy ): bool {
		$edition = CurrentRequest::edition();

		if ( ! RequestContext::is_front() || ! SharedContent::is_listed_elsewhere( $edition ) || ( new TranslatableTypes() )->is_taxonomy( $taxonomy ) ) {
			return false;
		}

		$registered = get_taxonomy( $taxonomy );
		$types      = false === $registered ? array() : array_values( array_map( 'strval', (array) $registered->object_type ) );

		return SharedContent::is_taxonomy( $taxonomy ) || ( array() !== $types && false === ( PageFacts::editions_with_own( $types, array( $edition->id ) )[ $edition->id ] ?? true ) );
	}

	/**
	 * An address of the current page that a plugin prints for search engines
	 * (its canonical address, `og:url`): on content that is not translated
	 * the same address in the main language, with its page number. Any other
	 * page's address stays, and so does one that is not the page's
	 * language's, such as a canonical address a person entered.
	 *
	 * @param mixed $url Address.
	 * @return mixed
	 */
	public static function listed_address( mixed $url ): mixed {
		if ( ! is_string( $url ) || '' === $url || ! RequestContext::is_front() ) {
			return $url;
		}

		$page = Alternates::current();

		if ( null === $page->listed_at ) {
			return $url;
		}

		$urls    = EditionUrls::current();
		$edition = $urls->edition_of( $url ) ?? self::at_site_address( $urls );

		return $edition?->id === $page->edition->id ? SharedContent::address( $url ) : $url;
	}

	/**
	 * The alternates of an entry a plugin adds itself (front page, posts
	 * page, home listing posts or post type archive), as `links()` gives them.
	 *
	 * @param string $loc Entry address.
	 * @return array<string,string>
	 */
	public static function page_alternates( string $loc ): array {
		$post = self::page_post( $loc );

		if ( $post instanceof WP_Post ) {
			return self::sitemap_alternates( array( $loc => ObjectRef::post( (int) $post->ID ) ) )[ $loc ] ?? array();
		}

		if ( self::is_home( $loc ) ) {
			return self::home_alternates( $loc );
		}

		$type = self::archive_type( $loc );

		return null === $type ? array() : ( SitemapRenderer::links( $loc, ( new Alternates() )->for_archive( $type, CurrentRequest::edition() ) )[ $loc ] ?? array() );
	}

	/**
	 * The post at an address of the request edition: its front page or
	 * posts page (the edition's, as the front end reads them), else what
	 * WordPress finds at the address.
	 *
	 * @param string $url Address.
	 * @return WP_Post|null
	 */
	private static function page_post( string $url ): ?WP_Post {
		foreach ( array( 'page_on_front', 'page_for_posts' ) as $option ) {
			$id = (int) get_option( $option );

			if ( $id > 0 && 'page' === get_option( 'show_on_front' ) && trailingslashit( (string) get_permalink( $id ) ) === trailingslashit( $url ) ) {
				$post = get_post( $id );

				return $post instanceof WP_Post ? $post : null;
			}
		}

		$id   = url_to_postid( $url );
		$post = $id > 0 ? get_post( $id ) : null;

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * Whether an address is the request edition's home.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	private static function is_home( string $url ): bool {
		return trailingslashit( $url ) === trailingslashit( EditionUrls::current()->home( CurrentRequest::edition() ) );
	}

	/**
	 * The post type whose archive is at an address, or null.
	 *
	 * @param string $url Address.
	 * @return string|null
	 */
	private static function archive_type( string $url ): ?string {
		foreach ( get_post_types( array( 'has_archive' => true ) ) as $type ) {
			$archive = get_post_type_archive_link( $type );

			if ( is_string( $archive ) && trailingslashit( $archive ) === trailingslashit( $url ) ) {
				return $type;
			}
		}

		return null;
	}

	/**
	 * The edition served at the site's own address, if any.
	 *
	 * @param EditionUrls $urls Addresses.
	 * @return Edition|null
	 */
	private static function at_site_address( EditionUrls $urls ): ?Edition {
		foreach ( $urls->document()->all() as $edition ) {
			if ( $urls->is_at_site_address( $edition ) ) {
				return $edition;
			}
		}

		return null;
	}

	/**
	 * Whether the request edition has published posts of a type of its own;
	 * a market language's market pages count.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	private static function has_own_posts( string $type ): bool {
		if ( ! ( new TranslatableTypes() )->is_post_type( $type ) ) {
			return true;
		}

		$request = CurrentRequest::edition();

		if ( MarketPages::uses_market_pages( $request, EditionUrls::current()->document() ) ) {
			return PageFacts::editions_with_own( array( $type ), array( $request->id ) )[ $request->id ] ?? false;
		}

		$found = get_posts(
			array(
				'post_type'        => $type,
				'post_status'      => 'publish',
				'edition'          => CurrentRequest::edition()->id,
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);

		return array() !== $found;
	}

	/**
	 * A join that limits a plugin's own SQL over the posts table to the
	 * request edition, for posts of a translatable type; empty otherwise.
	 *
	 * @param string $posts     Alias or name of the posts table in the query.
	 * @param string $post_type Post type the query lists.
	 * @return string
	 */
	public static function posts_join( string $posts, string $post_type ): string {
		global $wpdb;

		if ( null === self::posts_condition( $post_type, $posts ) ) {
			return '';
		}

		return $wpdb->prepare( ' LEFT JOIN %i AS %i ON (%i.object_type = %s AND %i.object_id = %i.ID)', ( new IndexTable() )->name(), self::ALIAS, self::ALIAS, ObjectRef::POST, self::ALIAS, $posts );
	}

	/**
	 * The condition that goes with `posts_join()`, starting with `AND`;
	 * empty when the query needs none.
	 *
	 * @param string $post_type Post type the query lists.
	 * @param string $posts     Alias of the posts table in the query, when it has one.
	 * @return string
	 */
	public static function posts_where( string $post_type, string $posts = '' ): string {
		$condition = self::posts_condition( $post_type, $posts );

		return null === $condition ? '' : ' AND ' . $condition;
	}

	/**
	 * The request edition condition on the joined index table, or null: its
	 * own posts, and in a market language whose market pages include the
	 * type, its market pages as well. No posts of a type its sitemaps leave
	 * out (`leaves_out_posts()`), and no page that only introduces an
	 * archive of them (`SharedContent::archive_page()`).
	 *
	 * @param string $post_type Post type.
	 * @param string $posts     Alias of the posts table in the query, when it has one.
	 * @return string|null
	 */
	private static function posts_condition( string $post_type, string $posts ): ?string {
		global $wpdb;

		if ( self::leaves_out_posts( $post_type ) ) {
			return '1 = 0';
		}

		if ( ! RequestContext::is_front() || ! ( new TranslatableTypes() )->is_post_type( $post_type ) ) {
			return null;
		}

		$document  = EditionUrls::current()->document();
		$edition   = CurrentRequest::edition();
		$market    = self::market_listing( $edition, array( $post_type ) );
		$condition = null !== $market
			? $market->condition( self::ALIAS, esc_sql( ( new IndexTable() )->name() ), $wpdb->posts, $document, $posts )
			: ( new EditionSelection( array( $edition->id ) ) )->condition( self::ALIAS . '.edition', $document );
		$left_out  = 'page' === $post_type ? SharedContent::archive_page( $edition->id ) : 0;

		return $left_out > 0 ? $condition . $wpdb->prepare( ' AND %i.ID <> %d', '' === $posts ? $wpdb->posts : $posts, $left_out ) : $condition;
	}

	/**
	 * The listing of a market language for a sitemap: its own posts and its
	 * market pages, in the public view. Null when the edition shows no
	 * market pages of any of the post types, and on sites without market
	 * pages, which read only the editions document here.
	 *
	 * @param Edition  $edition    Edition.
	 * @param string[] $post_types Post types the sitemap lists.
	 * @phpstan-param list<string> $post_types
	 * @return FallbackSelection|null
	 */
	public static function market_listing( Edition $edition, array $post_types ): ?FallbackSelection {
		$document = EditionUrls::current()->document();

		if ( ! MarketPages::uses_market_pages( $edition, $document ) ) {
			return null;
		}

		$selection = FallbackSelection::for_edition( $edition, $document, true );

		return null !== $selection && $selection->is_market() && array() !== array_intersect( $post_types, (array) $selection->types ) ? $selection : null;
	}

	/**
	 * Query arguments of a sitemap's `WP_Query` for posts of some types: the
	 * request edition's posts; in a market language, its market pages too,
	 * through `market_clauses()`. A page that only introduces an archive
	 * search engines find elsewhere is left out.
	 *
	 * @param array<mixed> $args       Query arguments.
	 * @param string[]     $post_types Post types the query lists.
	 * @phpstan-param list<string> $post_types
	 * @return array<mixed>
	 */
	public static function sitemap_query_args( array $args, array $post_types ): array {
		$edition  = CurrentRequest::edition();
		$market   = self::market_listing( $edition, $post_types );
		$left_out = in_array( 'page', $post_types, true ) ? SharedContent::archive_page( $edition->id ) : 0;

		if ( $left_out > 0 ) {
			$args['post__not_in'] = array( ...wp_parse_id_list( $args['post__not_in'] ?? array() ), $left_out ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Adds one page to the list.
		}

		if ( null === $market ) {
			$args['edition'] = $edition->id;

			return $args;
		}

		// The editions it may list; `market_clauses()` keeps its own posts and its market pages.
		$args['edition']          = $market->editions();
		$args[ self::MARKET_ARG ] = $edition->id;

		return $args;
	}

	/**
	 * The clauses of a sitemap query `sitemap_query_args()` marked for a
	 * market language: its own posts and its market pages, in the public
	 * view, for posts of translatable types; other types as they are.
	 *
	 * @param mixed $clauses Query clauses.
	 * @param mixed $query   Query.
	 * @return mixed
	 */
	public static function market_clauses( mixed $clauses, mixed $query ): mixed {
		global $wpdb;

		if ( ! is_array( $clauses ) || ! $query instanceof WP_Query ) {
			return $clauses;
		}

		$id = $query->get( self::MARKET_ARG );

		// Every other query, at once.
		if ( ! is_string( $id ) || '' === $id ) {
			return $clauses;
		}

		$document     = EditionUrls::current()->document();
		$market       = $document->find( $id );
		$translatable = ( new TranslatableTypes() )->post_types();

		if ( null === $market || array() === $translatable ) {
			return $clauses;
		}

		$index     = esc_sql( ( new IndexTable() )->name() );
		$selection = FallbackSelection::for_edition( $market, $document, true );
		$condition = null !== $selection && $selection->is_market()
			? $selection->condition( self::MARKET_ALIAS, $index, $wpdb->posts, $document )
			: ( new EditionSelection( array( $market->id ) ) )->condition( self::MARKET_ALIAS . '.edition', $document );

		if ( null === $condition ) {
			return $clauses;
		}

		$clauses['join']  = ( $clauses['join'] ?? '' ) . ' LEFT JOIN `' . $index . '` AS ' . self::MARKET_ALIAS . ' ON (' . self::MARKET_ALIAS . ".object_type = '" . ObjectRef::POST . "' AND " . self::MARKET_ALIAS . ".object_id = {$wpdb->posts}.ID)";
		$clauses['where'] = ( $clauses['where'] ?? '' ) . " AND ({$wpdb->posts}.post_type NOT IN (" . EditionSelection::quoted( $translatable ) . ") OR {$condition})";

		return $clauses;
	}

	/**
	 * The post or term of the current front-end page when it is a market
	 * page or a market term archive: one of another language that a market
	 * language shows at its own address. Null on every other page; sites
	 * without market pages ask nothing.
	 *
	 * @return WP_Post|WP_Term|null
	 */
	public static function market_object(): WP_Post|WP_Term|null {
		global $wp_the_query;

		if ( ! $wp_the_query instanceof WP_Query || ! self::shows_market_pages() ) {
			return null;
		}

		$item = $wp_the_query->get_queried_object();
		$page = match ( true ) {
			$item instanceof WP_Post => $wp_the_query->is_singular() || $wp_the_query->is_front_page() || $wp_the_query->is_home(),
			$item instanceof WP_Term => $wp_the_query->is_category() || $wp_the_query->is_tag() || $wp_the_query->is_tax(),
			default                  => false,
		};

		return $page && self::is_at_market_address( $item ) ? $item : null;
	}

	/**
	 * Whether the request edition is a market language that shows market
	 * pages. Reads only the editions document.
	 *
	 * @return bool
	 */
	public static function shows_market_pages(): bool {
		return RequestContext::is_front() && MarketPages::uses_market_pages( CurrentRequest::edition(), EditionUrls::current()->document() );
	}

	/**
	 * Whether the request serves one of the sitemaps Yoast SEO or Rank Math
	 * builds for a market language that shows market pages.
	 *
	 * @return bool
	 */
	public static function serves_market_sitemap(): bool {
		return self::is_sitemap() && self::shows_market_pages();
	}

	/**
	 * Whether the request asks for a sitemap of an SEO plugin or of
	 * WordPress (the `sitemap` query variable).
	 *
	 * @return bool
	 */
	private static function is_sitemap(): bool {
		return RequestContext::serves_sitemap();
	}

	/**
	 * Whether the request's market language shows a post or term of another
	 * language at its own address, so what an SEO plugin stored for the
	 * original's own address does not count there.
	 *
	 * @param mixed     $item         Post or term; anything else is not.
	 * @param bool|null $hides_hidden Whether hidden languages are skipped, as sitemaps do; the viewer's view by default.
	 * @return bool
	 */
	public static function is_at_market_address( mixed $item, ?bool $hides_hidden = null ): bool {
		if ( ! self::shows_market_pages() ) {
			return false;
		}

		$market = CurrentRequest::edition();

		return match ( true ) {
			$item instanceof WP_Post => ( new ObjectEditions() )->of_post( $item ) !== $market->id && ( new MarketPages() )->is_shown( $item, $market, $hides_hidden ),
			$item instanceof WP_Term => ( new MarketTerms() )->is_shown( $item, $market, $hides_hidden ),
			default                  => false,
		};
	}

	/**
	 * The canonical address of the current page when it is a market page or
	 * a market term archive: its market address with its page number, also
	 * when the original has a custom canonical address in the SEO plugin
	 * (that address belongs to the original's own address). On a page the
	 * site serves from its own rewrite rules, the address it gives, or an
	 * empty one when the page is kept out of search engines: the plugin only
	 * knows the home or the page behind it. Null on every other page and on
	 * market pages SiteChorus keeps out of search engines.
	 *
	 * @return string|null
	 */
	public static function market_canonical(): ?string {
		$route = self::route();

		if ( null !== $route ) {
			return (string) $route->canonical();
		}

		return null === self::market_object() ? null : Alternates::current()->canonical();
	}

	/**
	 * The current front-end page when the site serves it from its own
	 * rewrite rules, null on every other page. An SEO plugin takes it for
	 * the home page, or for the page that carries it.
	 *
	 * @return PageAlternates|null
	 */
	public static function route(): ?PageAlternates {
		$page = RequestContext::is_front() ? Alternates::current() : null;

		return null !== $page && RequestType::ROUTE === $page->type ? $page : null;
	}

	/**
	 * The `xhtml:link` alternates of sitemap entries, by entry address:
	 * language tag (and `x-default`) => address, for entries with a
	 * hreflang set. The versions of all entries load in one batch.
	 *
	 * @param array<string,ObjectRef> $entries Objects by entry address.
	 * @return array<string,array<string,string>>
	 */
	public static function sitemap_alternates( array $entries ): array {
		if ( array() === $entries ) {
			return array();
		}

		$versions = ( new Alternates() )->for_objects( array_values( $entries ), CurrentRequest::edition() );
		$found    = array();

		foreach ( $entries as $loc => $ref ) {
			$found += SitemapRenderer::links( (string) $loc, $versions[ $ref->key() ] ?? array() );
		}

		return $found;
	}

	/**
	 * The alternates of the request edition's home, for a sitemap entry.
	 *
	 * @param string $loc Entry address.
	 * @return array<string,string>
	 */
	public static function home_alternates( string $loc ): array {
		return SitemapRenderer::links( $loc, ( new Alternates() )->for_home( CurrentRequest::edition() ) )[ $loc ] ?? array();
	}

	/**
	 * A sitemap entry's markup with `xhtml:link` alternates before its end.
	 *
	 * @param string               $output Markup of the entry, ending in `</url>`.
	 * @param array<string,string> $links  Language tag (or `x-default`) => address.
	 * @return string
	 */
	public static function with_alternates( string $output, array $links ): string {
		$end = strrpos( $output, '</url>' );

		if ( false === $end ) {
			return $output;
		}

		$start = $end;

		// Keep the indentation of the closing tag.
		while ( $start > 0 && in_array( $output[ $start - 1 ], array( "\t", ' ' ), true ) ) {
			--$start;
		}

		return substr( $output, 0, $start ) . self::xhtml_links( $links ) . substr( $output, $start );
	}

	/**
	 * A sitemap's opening `urlset` tag with the XHTML namespace of the
	 * alternates.
	 *
	 * @param mixed $urlset Opening tag.
	 * @return mixed
	 */
	public static function urlset( mixed $urlset ): mixed {
		if ( ! is_string( $urlset ) || str_contains( $urlset, 'xmlns:xhtml=' ) ) {
			return $urlset;
		}

		return (string) preg_replace( '/<urlset\b/', '<urlset xmlns:xhtml="' . self::XHTML . '"', $urlset, 1 );
	}

	/**
	 * Term queries of an SEO plugin's sitemap (a request with the `sitemap`
	 * query variable) that list terms of translated taxonomies, limited as
	 * `sitemap_term_query_args()` says, and no terms of taxonomies the
	 * edition's sitemaps leave out. Conditions the plugin adds stay.
	 * Queries for given terms (the categories in a post's address) or for
	 * every term (WordPress's stored hierarchy) are no list.
	 *
	 * @param mixed $args       Query arguments.
	 * @param mixed $taxonomies Taxonomies.
	 * @return mixed
	 */
	public static function sitemap_terms_args( mixed $args, mixed $taxonomies ): mixed {
		if ( ! is_array( $args ) || ! is_array( $taxonomies ) || array() === $taxonomies || ! RequestContext::is_front() || ! self::is_sitemap() || 'all' === ( $args['get'] ?? '' ) ) {
			return $args;
		}

		foreach ( array( 'object_ids', 'include', 'slug', 'name', 'term_taxonomy_id' ) as $named ) {
			if ( ! empty( $args[ $named ] ) ) {
				return $args;
			}
		}

		$types = new TranslatableTypes();

		if ( array() === array_filter( $taxonomies, static fn ( mixed $taxonomy ): bool => ! is_string( $taxonomy ) || ! self::leaves_out_terms( $taxonomy ) ) ) {
			return array( 'include' => array( 0 ) ) + $args;
		}

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! is_string( $taxonomy ) || ! $types->is_taxonomy( $taxonomy ) ) {
				return $args;
			}
		}

		return self::sitemap_term_query_args( $args );
	}

	/**
	 * Arguments of a sitemap's query for terms of translated taxonomies:
	 * the request edition's terms whose archives list posts of their own.
	 * A market language's sitemap lists every archive that lists something
	 * there, of its own terms and of those it shows from other languages,
	 * through `market_term_clauses()`; WordPress's count knows neither.
	 *
	 * @param array<mixed> $args Query arguments.
	 * @return array<mixed>
	 */
	public static function sitemap_term_query_args( array $args ): array {
		$edition  = CurrentRequest::edition();
		$editions = MarketPages::lookup_order( $edition, EditionUrls::current()->document(), true );

		if ( count( $editions ) > 1 ) {
			$args['edition']          = $editions;
			$args['hide_empty']       = false;
			$args['hierarchical']     = false;
			$args[ self::MARKET_ARG ] = $edition->id;
			// WordPress forgets term queries when a term changes. What these list also changes with the posts in the terms and their languages.
			$args['cache_domain'] = 'sitechorus:' . IndexTable::last_changed() . ':' . wp_cache_get_last_changed( 'posts' );

			return $args;
		}

		$own = array(
			'key'     => OwnCounts::META,
			'compare' => 'EXISTS',
		);

		$args['edition']    = $edition->id;
		$args['meta_query'] = empty( $args['meta_query'] ) ? array( $own ) : array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Own counts are stored only above zero, so the condition is a key lookup.
			'relation' => 'AND',
			$args['meta_query'],
			$own,
		);

		return $args;
	}

	/**
	 * The clauses of a sitemap's term query `sitemap_term_query_args()`
	 * marked for a market language: the archives that list something there
	 * (`Markets\MarketTerms`, public view), in an order that does not change
	 * from page to page where terms share a name.
	 *
	 * @param mixed $clauses    Query clauses.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $args       Query arguments.
	 * @return mixed
	 */
	public static function market_term_clauses( mixed $clauses, mixed $taxonomies, mixed $args ): mixed {
		$id = is_array( $args ) ? ( $args[ self::MARKET_ARG ] ?? '' ) : '';

		// Every other query, at once.
		if ( ! is_array( $clauses ) || ! is_string( $id ) || '' === $id ) {
			return $clauses;
		}

		$document = EditionUrls::current()->document();
		$market   = $document->find( $id );
		$listed   = array_values( array_intersect( is_array( $taxonomies ) ? $taxonomies : array(), ( new TranslatableTypes() )->taxonomies() ) );

		if ( null === $market || array() === $listed ) {
			return $clauses;
		}

		$clauses['join']  = ( $clauses['join'] ?? '' ) . ' LEFT JOIN `' . esc_sql( ( new IndexTable() )->name() ) . '` AS ' . self::MARKET_ALIAS . ' ON (' . self::MARKET_ALIAS . ".object_type = '" . ObjectRef::TERM . "' AND " . self::MARKET_ALIAS . '.object_id = t.term_id)';
		$clauses['where'] = ( $clauses['where'] ?? '' ) . ' AND ' . MarketTerms::sitemap_condition( $market, $document, 't', 'tt', self::MARKET_ALIAS, $listed );

		if ( ! empty( $clauses['orderby'] ) ) {
			$clauses['order'] = ( $clauses['order'] ?? '' ) . ', t.term_id';
		}

		return $clauses;
	}

	/**
	 * Before WordPress reads the terms of a marked query: when the sitemap
	 * links the first of them, load the languages and groups of all, and
	 * name them for what their archives list, instead of asking for each.
	 * WordPress passes on what a term query found nowhere, only the query
	 * itself.
	 *
	 * @param mixed $terms Terms, null to let WordPress read them.
	 * @param mixed $query Term query.
	 * @return mixed
	 */
	public static function prime_market_terms( mixed $terms, mixed $query ): mixed {
		if ( ! $query instanceof WP_Term_Query || '' === (string) ( $query->query_vars[ self::MARKET_ARG ] ?? '' ) ) {
			return $terms;
		}

		$prime = static function ( mixed $link ) use ( $query, &$prime ): mixed {
			remove_filter( 'pre_term_link', $prime );

			$found   = array_values( array_filter( is_array( $query->terms ) ? $query->terms : array(), static fn ( mixed $term ): bool => $term instanceof WP_Term ) );
			$groups  = ( new Counterparts() )->of( array_map( static fn ( WP_Term $term ): ObjectRef => ObjectRef::term( (int) $term->term_id ), $found ) );
			$members = array();

			foreach ( $found as $term ) {
				$members += array_fill_keys( array_column( $groups[ ObjectRef::term( (int) $term->term_id )->key() ] ?? array(), 'id' ), $term->taxonomy );
			}

			MarketTerms::note( $found );
			OwnCounts::queue( $members );

			return $link;
		};

		add_filter( 'pre_term_link', $prime );

		return $terms;
	}

	/**
	 * `xhtml:link` elements for alternates.
	 *
	 * @param array<string,string> $links Language tag (or `x-default`) => address.
	 * @return string
	 */
	public static function xhtml_links( array $links ): string {
		$markup = '';

		foreach ( $links as $hreflang => $href ) {
			$markup .= "\t\t" . '<xhtml:link rel="alternate" hreflang="' . esc_attr( (string) $hreflang ) . '" href="' . esc_url( $href ) . '" />' . "\n";
		}

		return $markup;
	}

	/**
	 * An address of the request edition (such as its sitemap index) at
	 * every other live edition, for `robots.txt`.
	 *
	 * @param string $url Address in the request edition.
	 * @return list<string>
	 */
	public static function in_other_live_editions( string $url ): array {
		$urls    = EditionUrls::current();
		$current = CurrentRequest::edition();
		$base    = $urls->base( $url );
		$found   = array();

		foreach ( $urls->document()->all() as $edition ) {
			if ( $edition->is_live() && $edition->id !== $current->id ) {
				$found[] = $urls->localize( $base, $edition );
			}
		}

		return $found;
	}
}
