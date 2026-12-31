<?php
/**
 * Rank Math SEO.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use RankMath\Helper;
use RankMath\Sitemap\Router;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Media\MediaVersionHooks;
use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\Alternates;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Rank Math SEO (pinned 1.0.281), through its documented filters and its
 * `Helper` API:
 *
 * - sitemaps: its index and child sitemaps answer at each live edition's
 *   home (`/de/sitemap_index.xml`, from the edition's home address) and
 *   list that edition's objects only: its post queries bypass `WP_Query`,
 *   so their join and where filters (`rank_math/sitemap/post_count/*`,
 *   `rank_math/sitemap/get_posts/*`) limit them to the edition; its term
 *   queries get the edition's terms with posts of their own; a home or
 *   posts page it adds first is left out when it stands in for another
 *   edition's. Entries get `xhtml:link` alternates through
 *   `rank_math/sitemap/url`. Its sitemap cache stays off while more than
 *   one edition is live (`rank_math/sitemap/enable_caching`). `robots.txt`
 *   lists every live edition's index;
 * - canonical, home address and schema: built from the edition's home and
 *   links; `inLanguage` is the edition's (`rank_math/schema/language`). On
 *   a market page the links are its market addresses, and its canonical
 *   address (which `og:url` and the schema repeat) is the market address
 *   also when the original has a custom one (`rank_math/frontend/canonical`);
 *   a market language's sitemaps list its market pages through the same
 *   join and where filters, also those of originals with a custom canonical
 *   address (`SitemapCanonicals`). A page the site serves from its own
 *   rewrite rules, which Rank Math takes for the home or the page that
 *   carries it, gets the address the site gives through the same filter, and
 *   sitemaps through `rank_math/sitemap/providers` (`RankMathRouteSitemaps`);
 * - content that is not translated: outside the main language its
 *   canonical address, `og:url` and schema name its address in the main one
 *   through the same filter, and the sitemap queries above find nothing of
 *   it (`Seo\SharedContent`);
 * - robots: SiteChorus's `noindex` pages through `rank_math/frontend/robots`,
 *   with no canonical (`rank_math/frontend/canonical`); a market language's
 *   archive that lists only market pages is no empty one; its own settings
 *   answer `excludes_*()`;
 * - Open Graph: `og:locale` (`rank_math/opengraph/facebook/og_locale`) and
 *   its alternates (`rank_math/opengraph/facebook`);
 * - image versions: it builds its Open Graph and X images from the
 *   attachment's ID, so the file and size come from the version through
 *   WordPress's own functions; only the `type`, which it reads from the
 *   image's post, is set to the version's
 *   (`rank_math/opengraph/{network}/image_array`);
 * - homepage texts, website and organization names: keys of
 *   `rank-math-options-titles` as site texts; while the names are still
 *   the copy of the site title it makes when set up, other editions show
 *   their own site title; its settings are read again once the site texts
 *   apply.
 *
 * Post and term fields are post and term meta (`rank_math_title`, …).
 * Template variables look like `%title%` or `%customfield(name)%`.
 */
final class RankMath implements SeoPlugin {

	/**
	 * Post and term meta of the text fields, by name.
	 */
	private const FIELDS = array(
		'title'               => 'rank_math_title',
		'description'         => 'rank_math_description',
		'og_title'            => 'rank_math_facebook_title',
		'og_description'      => 'rank_math_facebook_description',
		'twitter_title'       => 'rank_math_twitter_title',
		'twitter_description' => 'rank_math_twitter_description',
	);

	/**
	 * What a new translation gets, besides its text fields as parts:
	 * robots settings and social images copied, the primary term mapped,
	 * the canonical address and the focus keyphrase never. Its redirects
	 * live in a table of their own and are never copied either.
	 */
	private const COPY_RULES = array(
		'copied'       => array(
			'rank_math_robots',
			'rank_math_advanced_robots',
			'rank_math_facebook_image',
			'rank_math_facebook_image_id',
			'rank_math_twitter_image',
			'rank_math_twitter_image_id',
		),
		'primary_term' => 'rank_math_primary_',
		'never'        => array( 'rank_math_canonical_url', 'rank_math_focus_keyword' ),
	);

	/**
	 * Option with the homepage texts.
	 */
	private const OPTION = 'rank-math-options-titles';

	/**
	 * The public API this adapter uses.
	 */
	private const API = array(
		'rank_math',
		'RankMath\Helper::is_post_indexable',
		'RankMath\Helper::is_term_indexable',
		'RankMath\Helper::is_author_archive_indexable',
		'RankMath\Helper::get_settings',
		'RankMath\Helper::is_module_active',
		'RankMath\Settings::reset',
		'RankMath\Sitemap\Router::get_base_url',
		'RankMath\Sitemap\Providers\Provider',
		'RankMath\OpenGraph\OpenGraph::tag',
	);

	/**
	 * Objects of the sitemap entries built so far, by address.
	 *
	 * @var array<string,ObjectRef>
	 */
	private static array $entries = array();

	/**
	 * Alternates of the sitemap's entries, once worked out.
	 *
	 * @var array<string,array<string,string>>|null
	 */
	private static ?array $alternates = null;

	/**
	 * Entry addresses whose alternates were worked out.
	 *
	 * @var array<string,mixed>
	 */
	private static array $worked_out = array();

	/**
	 * Stable ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'rank-math';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'Rank Math SEO';
	}

	/**
	 * Version.
	 *
	 * @return string
	 */
	public function version(): string {
		return defined( 'RANK_MATH_VERSION' ) ? (string) constant( 'RANK_MATH_VERSION' ) : '';
	}

	/**
	 * The API the plugin lacks. Until it is connected to an account or the
	 * connection was skipped, it runs nothing, so neither does the adapter.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		$missing = Api::missing( self::API );

		if ( array() === $missing && null === rank_math()->manager ) {
			$missing[] = 'RankMath\Module\Manager';
		}

		return $missing;
	}

	/**
	 * Hook the plugin's output.
	 */
	public function register_hooks(): void {
		add_filter( 'rank_math/sitemap/enable_caching', array( self::class, 'sitemap_cache' ), 10, 1 );
		add_filter( 'rank_math/sitemap/post_count/join', array( self::class, 'posts_join' ), 10, 2 );
		add_filter( 'rank_math/sitemap/get_posts/join', array( self::class, 'posts_join' ), 10, 2 );
		add_filter( 'rank_math/sitemap/post_count/where', array( self::class, 'posts_where' ), 10, 2 );
		add_filter( 'rank_math/sitemap/get_posts/where', array( self::class, 'posts_where' ), 10, 2 );
		add_filter( 'get_terms_args', array( PluginOutput::class, 'sitemap_terms_args' ), 10, 2 );
		add_filter( 'rank_math/sitemap/entry', array( self::class, 'entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/url', array( self::class, 'sitemap_url' ), 10, 2 );
		add_filter( 'rank_math/sitemap/providers', array( self::class, 'sitemap_providers' ), 10, 1 );
		add_action( 'wp_loaded', array( self::class, 'hook_urlsets' ), 10, 0 );
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 1, 2 );
		add_filter( 'rank_math/frontend/robots', array( self::class, 'robots' ), 10, 1 );
		add_filter( 'rank_math/frontend/canonical', array( self::class, 'canonical_tag' ), 10, 1 );
		add_filter( 'rank_math/opengraph/facebook/og_locale', array( self::class, 'og_locale' ), 10, 1 );
		add_action( 'rank_math/opengraph/facebook', array( self::class, 'og_locale_alternates' ), 2, 1 );
		add_filter( 'rank_math/schema/language', array( PluginOutput::class, 'language' ), 10, 0 );
		add_filter( 'rank_math/opengraph/facebook/image_array', array( self::class, 'image_array' ), 10, 1 );
		add_filter( 'rank_math/opengraph/twitter/image_array', array( self::class, 'image_array' ), 10, 1 );
		add_filter( 'option_' . self::OPTION, array( self::class, 'site_names' ), 20, 1 );
		// Its settings were read before the site texts applied; read them again.
		add_action( 'init', array( self::class, 'read_settings_again' ), 101, 0 );
		SitemapCanonicals::for_rank_math();
	}

	/**
	 * Read its settings again on pages of an edition other than the main one.
	 */
	public static function read_settings_again(): void {
		if ( RequestContext::is_front() && ! EditionUrls::current()->document()->is_main( CurrentRequest::edition()->id ) ) {
			rank_math()->settings->reset();
		}
	}

	/**
	 * Its website and organization names, which it copies from the site
	 * title when it is set up: while they are still that copy, pages of
	 * another edition show that edition's site title instead. Names of
	 * their own are site texts like its homepage texts.
	 *
	 * @param mixed $titles Its titles settings, as the edition reads them.
	 * @return mixed
	 */
	public static function site_names( mixed $titles ): mixed {
		if ( ! is_array( $titles ) || ! RequestContext::is_front() || EditionUrls::current()->document()->is_main( CurrentRequest::edition()->id ) ) {
			return $titles;
		}

		$stored = SiteTextFilters::stored( 'blogname' );

		foreach ( array( 'website_name', 'knowledgegraph_name' ) as $key ) {
			if ( isset( $titles[ $key ] ) && $titles[ $key ] === $stored ) {
				$titles[ $key ] = get_bloginfo( 'name' );
			}
		}

		return $titles;
	}

	/**
	 * No sitemap cache while more than one edition is live, as its keys
	 * know no language, nor while the site declares its own routes: the
	 * plugin renews a cached sitemap only when a post or term of it changes,
	 * which a route's pages are not.
	 *
	 * @param mixed $enabled Whether the cache is on.
	 * @return mixed
	 */
	public static function sitemap_cache( mixed $enabled ): mixed {
		return PluginOutput::live_editions() > 1 || array() !== OwnRoutes::kinds() ? false : $enabled;
	}

	/**
	 * The join of its post sitemap queries (posts table `p`), with the index table.
	 *
	 * @param mixed $join      SQL so far.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function posts_join( mixed $join, mixed $post_type ): mixed {
		return is_string( $post_type ) ? ( is_string( $join ) ? $join : '' ) . PluginOutput::posts_join( 'p', $post_type ) : $join;
	}

	/**
	 * The condition of its post sitemap queries: the request edition's posts.
	 *
	 * @param mixed $where     SQL so far.
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function posts_where( mixed $where, mixed $post_type ): mixed {
		return is_string( $post_type ) ? ( is_string( $where ) ? $where : '' ) . PluginOutput::posts_where( $post_type, 'p' ) : $where;
	}

	/**
	 * Add the XHTML namespace to the `urlset` of every sitemap type.
	 */
	public static function hook_urlsets(): void {
		$types = array_merge( get_post_types( array( 'public' => true ) ), get_taxonomies( array( 'public' => true ) ), array( 'author' ) );

		foreach ( $types as $type ) {
			add_filter( 'rank_math/sitemap/' . $type . '_urlset', array( PluginOutput::class, 'urlset' ), 10, 1 );
		}
	}

	/**
	 * Its sitemap providers, with the sitemaps of the site's own routes.
	 * They list nothing on a site that declares none.
	 *
	 * @param mixed $providers Providers added so far.
	 * @return mixed
	 */
	public static function sitemap_providers( mixed $providers ): mixed {
		return is_array( $providers ) ? array_merge( $providers, array( new RankMathRouteSitemaps() ) ) : $providers;
	}

	/**
	 * Remember which object an entry lists, for its alternates. No author
	 * archive in the other languages when posts are not translated: it lists
	 * the same posts in every language.
	 *
	 * @param mixed $url    Entry.
	 * @param mixed $type   `post`, `term` or `user`.
	 * @param mixed $item   The object.
	 * @return mixed
	 */
	public static function entry( mixed $url, mixed $type, mixed $item ): mixed {
		if ( ! is_array( $url ) || ! is_string( $url['loc'] ?? null ) || ! RequestContext::is_front() ) {
			return $url;
		}

		if ( 'user' === $type && PluginOutput::leaves_out_posts( 'post' ) ) {
			return false;
		}

		// Posts may come as rows of its own query rather than `WP_Post` objects.
		$post_id = 'post' === $type && is_object( $item ) && isset( $item->ID ) ? (int) $item->ID : 0;

		if ( $post_id > 0 && ( new TranslatableTypes() )->is_post_type( (string) get_post_type( $post_id ) ) ) {
			self::$entries[ $url['loc'] ] = ObjectRef::post( $post_id );
		} elseif ( 'term' === $type && $item instanceof WP_Term && ( new TranslatableTypes() )->is_taxonomy( $item->taxonomy ) ) {
			self::$entries[ $url['loc'] ] = ObjectRef::term( (int) $item->term_id );
		}

		return $url;
	}

	/**
	 * An entry's markup with its `xhtml:link` alternates. The home, posts
	 * page or archive it adds first is left out when it is not the request
	 * edition's own. The alternates of every remembered entry are worked out
	 * in one batch, the first time.
	 *
	 * @param mixed $output Markup of the entry.
	 * @param mixed $url    Entry.
	 * @return mixed
	 */
	public static function sitemap_url( mixed $output, mixed $url ): mixed {
		if ( ! is_string( $output ) || ! is_array( $url ) || ! is_string( $url['loc'] ?? null ) || ! RequestContext::is_front() ) {
			return $output;
		}

		$loc   = $url['loc'];
		$route = RouteSitemaps::links_of( $loc );

		if ( null !== $route ) {
			return array() === $route ? $output : PluginOutput::with_alternates( $output, $route );
		}

		$listed = self::$entries;

		// Worked out once for the whole sitemap; again only for entries remembered later.
		if ( null === self::$alternates || ( isset( $listed[ $url['loc'] ] ) && ! isset( self::$worked_out[ $url['loc'] ] ) ) ) {
			self::$worked_out = $listed;
			self::$alternates = PluginOutput::sitemap_alternates( self::$entries );
		}

		if ( ! isset( self::$entries[ $loc ] ) ) {
			if ( ! PluginOutput::lists_page( $loc ) ) {
				return '';
			}

			$links = PluginOutput::page_alternates( $loc );

			return array() === $links ? $output : PluginOutput::with_alternates( $output, $links );
		}

		$links = self::$alternates[ $loc ] ?? array();

		return array() === $links ? $output : PluginOutput::with_alternates( $output, $links );
	}

	/**
	 * `robots.txt` lists every live edition's sitemap index, after the one
	 * it adds for the request edition.
	 *
	 * @param mixed $output    Contents.
	 * @param mixed $is_public Whether search engines are welcome.
	 * @return mixed
	 */
	public static function robots_txt( mixed $output, mixed $is_public = true ): mixed {
		if ( ! is_string( $output ) || ! $is_public || ! Helper::is_module_active( 'sitemap' ) ) {
			return $output;
		}

		foreach ( PluginOutput::in_other_live_editions( Router::get_base_url( 'sitemap_index.xml' ) ) as $url ) {
			$output .= "\nSitemap: " . esc_url( $url );
		}

		return $output;
	}

	/**
	 * Robots: `noindex` on the pages SiteChorus keeps out of search engines.
	 *
	 * @param mixed $robots Robots directives.
	 * @return mixed
	 */
	public static function robots( mixed $robots ): mixed {
		if ( ! is_array( $robots ) ) {
			return $robots;
		}

		if ( ! PluginOutput::asks_noindex() ) {
			if ( 'noindex' === ( $robots['index'] ?? null ) && self::is_taken_for_empty() ) {
				$robots['index'] = 'index';
			}

			return $robots;
		}

		$robots['index'] = 'noindex';

		foreach ( array( 'max-snippet', 'max-video-preview', 'max-image-preview' ) as $key ) {
			unset( $robots[ $key ] );
		}

		return $robots;
	}

	/**
	 * Whether Rank Math keeps a market language's term archive out of search
	 * engines only as an empty one: WordPress counts no post in the term,
	 * but the archive lists market pages. Its other reasons for `noindex`
	 * (the term's and taxonomy's settings, later pages, several terms at
	 * once) stand.
	 *
	 * @return bool
	 */
	private static function is_taken_for_empty(): bool {
		global $wp_query;

		$term = get_queried_object();

		if ( ! $term instanceof WP_Term || 0 !== (int) $term->count || ! PluginOutput::shows_market_pages() || ! Helper::get_settings( 'titles.noindex_empty_taxonomies' ) ) {
			return false;
		}

		$asked = $wp_query instanceof WP_Query ? ( $wp_query->tax_query->queried_terms[ $term->taxonomy ]['terms'] ?? array() ) : array();

		return count( (array) $asked ) < 2 && ! ( is_paged() && Helper::get_settings( 'titles.noindex_archive_subpages' ) ) && Alternates::current()->verdict->indexable;
	}

	/**
	 * No canonical address on the pages SiteChorus keeps out of search
	 * engines; on a market page, its market address, also in place of a
	 * custom canonical address of the original; on a page the site serves
	 * from its own rewrite rules, the address it gives; on content that is
	 * not translated, its address in the main language.
	 *
	 * @param mixed $canonical Canonical address.
	 * @return mixed
	 */
	public static function canonical_tag( mixed $canonical ): mixed {
		if ( PluginOutput::asks_noindex() ) {
			return '';
		}

		return PluginOutput::market_canonical() ?? PluginOutput::listed_address( $canonical );
	}

	/**
	 * `og:locale`: the edition's locale on pages that list their versions.
	 *
	 * @param mixed $locale Locale.
	 * @return mixed
	 */
	public static function og_locale( mixed $locale ): mixed {
		$locales = PluginOutput::open_graph_locales();

		return array() === $locales ? $locale : $locales[0];
	}

	/**
	 * An Open Graph or X image built from an image that has a version in
	 * the request edition: its address and size already are the version's,
	 * its type is set to the version's.
	 *
	 * @param mixed $attachment The image it is about to add.
	 * @return mixed
	 */
	public static function image_array( mixed $attachment ): mixed {
		if ( ! is_array( $attachment ) || ! is_numeric( $attachment['id'] ?? null ) ) {
			return $attachment;
		}

		$version = MediaVersionHooks::version( (int) $attachment['id'] );
		$type    = null === $version ? false : get_post_mime_type( $version );

		if ( is_string( $type ) && '' !== $type ) {
			$attachment['type'] = $type;
		}

		return $attachment;
	}

	/**
	 * `og:locale:alternate` for each indexable version in another edition,
	 * right after its `og:locale`.
	 *
	 * @param mixed $open_graph Its Open Graph printer.
	 */
	public static function og_locale_alternates( mixed $open_graph ): void {
		if ( ! is_object( $open_graph ) || ! method_exists( $open_graph, 'tag' ) ) {
			return;
		}

		foreach ( array_slice( PluginOutput::open_graph_locales(), 1 ) as $locale ) {
			$open_graph->tag( 'og:locale:alternate', $locale );
		}
	}

	/**
	 * Whether its settings keep a post out of search engines.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function excludes_post( int $post_id ): bool {
		return ! Helper::is_post_indexable( $post_id, false );
	}

	/**
	 * Whether its settings keep a term's archive out of search engines.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public function excludes_term( int $term_id ): bool {
		$term = get_term( $term_id );

		return $term instanceof WP_Term && ! Helper::is_term_indexable( $term );
	}

	/**
	 * Whether its settings keep the page out of search engines: author and
	 * date archives.
	 *
	 * @param WP_Query $query The page's main query.
	 * @return bool
	 */
	public function excludes_page( WP_Query $query ): bool {
		if ( $query->is_author() ) {
			return ! Helper::is_author_archive_indexable();
		}

		if ( $query->is_date() ) {
			return in_array( 'noindex', (array) Helper::get_settings( 'titles.date_archive_robots' ), true );
		}

		return false;
	}

	/**
	 * It prints the canonical address.
	 *
	 * @return bool
	 */
	public function prints_canonical(): bool {
		return true;
	}

	/**
	 * It prints Open Graph tags.
	 *
	 * @return bool
	 */
	public function prints_open_graph(): bool {
		return true;
	}

	/**
	 * Text field names.
	 *
	 * @return list<string>
	 */
	public function fields(): array {
		return array_keys( self::FIELDS );
	}

	/**
	 * Post meta keys of the text fields.
	 *
	 * @return list<string>
	 */
	public function tracked_meta_keys(): array {
		return array_values( self::FIELDS );
	}

	/**
	 * A post's text fields.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,string>
	 */
	public function read_post( int $post_id ): array {
		return Api::post_meta( $post_id, self::FIELDS );
	}

	/**
	 * Write a post's text fields as its post meta.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $values  Texts by name.
	 */
	public function write_post( int $post_id, array $values ): void {
		foreach ( $values as $name => $value ) {
			if ( ! isset( self::FIELDS[ $name ] ) ) {
				continue;
			}

			if ( '' === $value ) {
				delete_post_meta( $post_id, self::FIELDS[ $name ] );
			} else {
				update_post_meta( $post_id, self::FIELDS[ $name ], wp_slash( $value ) );
			}
		}
	}

	/**
	 * A term's text fields.
	 *
	 * @param WP_Term $term Term.
	 * @return array<string,string>
	 */
	public function read_term( WP_Term $term ): array {
		$found = array();

		foreach ( self::FIELDS as $name => $key ) {
			$value = get_term_meta( (int) $term->term_id, $key, true );

			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$found[ $name ] = $value;
			}
		}

		return $found;
	}

	/**
	 * Write a term's text fields as its term meta.
	 *
	 * @param WP_Term              $term   Term.
	 * @param array<string,string> $values Texts by name.
	 */
	public function write_term( WP_Term $term, array $values ): void {
		foreach ( $values as $name => $value ) {
			if ( ! isset( self::FIELDS[ $name ] ) ) {
				continue;
			}

			if ( '' === $value ) {
				delete_term_meta( (int) $term->term_id, self::FIELDS[ $name ] );
			} else {
				update_term_meta( (int) $term->term_id, self::FIELDS[ $name ], wp_slash( $value ) );
			}
		}
	}

	/**
	 * What a new post translation gets.
	 *
	 * @return array{copied:list<string>,primary_term:string,never:list<string>}
	 */
	public function post_copy_rules(): array {
		return self::COPY_RULES;
	}

	/**
	 * Give a new term translation its settings: the same keys as posts.
	 *
	 * @param WP_Term              $source Source term.
	 * @param WP_Term              $copy   New term.
	 * @param array<string,string> $texts  Text fields by name.
	 */
	public function copy_term( WP_Term $source, WP_Term $copy, array $texts ): void {
		foreach ( self::COPY_RULES['copied'] as $key ) {
			foreach ( get_term_meta( (int) $source->term_id, $key, false ) as $value ) {
				add_term_meta( (int) $copy->term_id, $key, wp_slash( $value ) );
			}
		}

		$this->write_term( $copy, $texts );
	}

	/**
	 * The custom canonical address of a post or a term (`rank_math_canonical_url`).
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function canonical( WP_Post|WP_Term $item ): string {
		$value = $item instanceof WP_Post ? get_post_meta( (int) $item->ID, 'rank_math_canonical_url', true ) : get_term_meta( (int) $item->term_id, 'rank_math_canonical_url', true );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * None: its redirects live in a table of their own, which is not read.
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function redirect( WP_Post|WP_Term $item ): string {
		unset( $item );

		return '';
	}

	/**
	 * Where posts keep what affects their language links.
	 *
	 * @return array{canonical:string,redirect:null,noindex:string}
	 */
	public function language_link_keys(): array {
		return array(
			'canonical' => 'rank_math_canonical_url',
			'redirect'  => null,
			'noindex'   => 'rank_math_robots',
		);
	}

	/**
	 * Its template variables, such as `%title%`, `%sep%` or `%customfield(name)%`.
	 *
	 * @return string
	 */
	public function variables(): string {
		return '/%[a-z0-9_\-]+(?:\([^)%]*\))?%/i';
	}

	/**
	 * Its homepage texts.
	 *
	 * @return list<array{key:string,label:string}>
	 */
	public function site_texts(): array {
		return array(
			array(
				'key'   => self::OPTION . '/homepage_title',
				'label' => __( 'Homepage title (Rank Math)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_description',
				'label' => __( 'Homepage description (Rank Math)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_facebook_title',
				'label' => __( 'Homepage social title (Rank Math)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_facebook_description',
				'label' => __( 'Homepage social description (Rank Math)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/website_name',
				'label' => __( 'Website name (Rank Math)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/knowledgegraph_name',
				'label' => __( 'Person or organization name (Rank Math)', 'sitechorus' ),
			),
		);
	}
}
