<?php
/**
 * Yoast SEO.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Media\MediaHooks;
use SiteChorus\Media\MediaVersionHooks;
use SiteChorus\Media\MediaVersions;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\Alternates;
use WP_Post;
use WP_Query;
use WP_Term;
use WP_User;
use WPSEO_Meta;
use WPSEO_Options;
use WPSEO_Sitemaps_Router;
use WPSEO_Taxonomy_Meta;

/**
 * Yoast SEO (pinned 28.8), through its documented filters and APIs:
 *
 * - sitemaps: its index and child sitemaps answer at each live edition's
 *   home (`/de/sitemap_index.xml`, from the edition's home address) and
 *   list that edition's objects only: its post queries bypass `WP_Query`,
 *   so their join and where filters (`wpseo_posts_*`, `wpseo_typecount_*`)
 *   limit them to the edition; its term queries get the edition's terms
 *   with posts of their own; authors are those with posts in the edition;
 *   the front page or home it adds first is left out when it stands in for
 *   another edition's. Entries get `xhtml:link` alternates through
 *   `wpseo_sitemap_url`. Its sitemap cache, whose keys know no language,
 *   stays off while more than one edition is live
 *   (`wpseo_enable_xml_sitemap_transient_caching`). `robots.txt` lists every
 *   live edition's index (`Yoast\WP\SEO\register_robots_rules`);
 * - canonical, home address and schema: addresses are read live
 *   (`wpseo_dynamic_permalinks_enabled`), so they carry the request
 *   edition; `inLanguage` is the edition's (`wpseo_schema_piece_language`);
 * - market pages (a market language showing another language's post, or
 *   the archive of its term, at its own address): the live address is the
 *   market address. A custom canonical address the original has gives way
 *   to it, for the canonical, `og:url` and the schema
 *   (`wpseo_frontend_presentation`), and in the market language's sitemaps
 *   (`SitemapCanonicals`); breadcrumbs, which it builds from the addresses
 *   it stored, link a market page at its market address
 *   (`wpseo_breadcrumb_links`); and a record it builds of such a post or
 *   term during the market language's request is not stored, as it would
 *   hold the market address (`wpseo_should_save_indexable`);
 * - pages the site serves from its own rewrite rules, which Yoast takes
 *   for the home or the page that carries them: the address the site gives
 *   is their canonical address, `og:url` and schema address
 *   (`wpseo_frontend_presentation`), and their sitemaps are added through
 *   `wpseo_sitemaps_providers` (`YoastRouteSitemaps`);
 * - content that is not translated: outside the main language its
 *   canonical address, `og:url` and schema name its address in the main one
 *   (`wpseo_canonical`, `wpseo_frontend_presentation`), and the post, term
 *   and author queries above find nothing of it (`Seo\SharedContent`);
 * - robots: SiteChorus's `noindex` pages through `wpseo_robots_array`,
 *   which also removes the canonical; its own settings answer `excludes_*()`;
 * - Open Graph: `og:locale` (`wpseo_og_locale`) and a presenter with the
 *   alternates (`wpseo_frontend_presenters`);
 * - image versions: it prints the image addresses it stored, so
 *   `wpseo_opengraph_image` and `wpseo_twitter_image` map an image's
 *   address to its version's file in the request edition, and the
 *   matching `wpseo_opengraph_image_type`, `_width` and `_height`, which
 *   receive no address, answer from the version the address matched;
 * - homepage texts: keys of `wpseo_titles` as site texts; it stores them
 *   with its home page, so on the home listing posts of another edition its
 *   title, description and social texts are the edition's
 *   (`wpseo_title`, `wpseo_metadesc`, `wpseo_opengraph_title`,
 *   `wpseo_opengraph_desc`, with its variables replaced).
 *
 * Post fields are post meta written with `WPSEO_Meta` (its watcher
 * rebuilds the post's stored data); term fields live in its taxonomy meta,
 * written with `WPSEO_Taxonomy_Meta`, after which the term is saved again
 * so its stored data follows. Template variables look like `%%title%%`.
 */
final class Yoast implements SeoPlugin {

	/**
	 * Post meta of the text fields (without `_yoast_wpseo_`), by name.
	 */
	private const POST_FIELDS = array(
		'title'               => 'title',
		'description'         => 'metadesc',
		'og_title'            => 'opengraph-title',
		'og_description'      => 'opengraph-description',
		'twitter_title'       => 'twitter-title',
		'twitter_description' => 'twitter-description',
	);

	/**
	 * Taxonomy meta keys of the text fields, by name.
	 */
	private const TERM_FIELDS = array(
		'title'               => 'wpseo_title',
		'description'         => 'wpseo_desc',
		'og_title'            => 'wpseo_opengraph-title',
		'og_description'      => 'wpseo_opengraph-description',
		'twitter_title'       => 'wpseo_twitter-title',
		'twitter_description' => 'wpseo_twitter-description',
	);

	/**
	 * Prefix of its post meta.
	 */
	private const PREFIX = '_yoast_wpseo_';

	/**
	 * What a new translation gets, besides its text fields as parts:
	 * robots settings and social images copied, the primary term mapped,
	 * the canonical address, the redirect and the focus keyphrase never.
	 */
	private const COPY_RULES = array(
		'copied'       => array(
			'_yoast_wpseo_meta-robots-noindex',
			'_yoast_wpseo_meta-robots-nofollow',
			'_yoast_wpseo_meta-robots-adv',
			'_yoast_wpseo_opengraph-image',
			'_yoast_wpseo_opengraph-image-id',
			'_yoast_wpseo_twitter-image',
			'_yoast_wpseo_twitter-image-id',
		),
		'primary_term' => '_yoast_wpseo_primary_',
		'never'        => array( '_yoast_wpseo_canonical', '_yoast_wpseo_redirect', '_yoast_wpseo_focuskw' ),
	);

	/**
	 * The same for terms, as taxonomy meta keys.
	 */
	private const TERM_COPY_RULES = array(
		'copied' => array( 'wpseo_noindex', 'wpseo_opengraph-image', 'wpseo_opengraph-image-id', 'wpseo_twitter-image', 'wpseo_twitter-image-id' ),
		'never'  => array( 'wpseo_canonical', 'wpseo_focuskw' ),
	);

	/**
	 * Option with the homepage texts.
	 */
	private const OPTION = 'wpseo_titles';

	/**
	 * Homepage texts by the output filter that prints them.
	 */
	private const HOME_TEXTS = array(
		'wpseo_title'           => 'title-home-wpseo',
		'wpseo_metadesc'        => 'metadesc-home-wpseo',
		'wpseo_opengraph_title' => 'open_graph_frontpage_title',
		'wpseo_opengraph_desc'  => 'open_graph_frontpage_desc',
	);

	/**
	 * The public API this adapter uses.
	 */
	private const API = array(
		'wpseo_replace_vars',
		'WPSEO_Meta::get_value',
		'WPSEO_Meta::set_value',
		'WPSEO_Meta::delete',
		'WPSEO_Options::get',
		'WPSEO_Options::clear_cache',
		'WPSEO_Taxonomy_Meta::get_term_meta',
		'WPSEO_Taxonomy_Meta::set_values',
		'WPSEO_Sitemaps_Router::get_base_url',
		'WPSEO_Sitemap_Provider',
		'Yoast\WP\SEO\Presenters\Abstract_Indexable_Presenter',
	);

	/**
	 * Objects of the sitemap entries built so far, by address.
	 *
	 * @var array<string,ObjectRef>
	 */
	private static array $entries = array();

	/**
	 * Addresses of the entries it adds itself (front page, posts page, home, archives).
	 *
	 * @var array<string,true>
	 */
	private static array $pages = array();

	/**
	 * Authors of its author sitemap's entries, by address.
	 *
	 * @var array<string,int>
	 */
	private static array $authors = array();

	/**
	 * The image version the last Open Graph image address matched, for its
	 * type, width and height filters, which run right after the address's.
	 *
	 * @var array{url:string,width:int,height:int,type:string}|null
	 */
	private static ?array $og_version = null;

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
		return 'yoast';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'Yoast SEO';
	}

	/**
	 * Version.
	 *
	 * @return string
	 */
	public function version(): string {
		return defined( 'WPSEO_VERSION' ) ? (string) constant( 'WPSEO_VERSION' ) : '';
	}

	/**
	 * The API the plugin lacks.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		return Api::missing( self::API );
	}

	/**
	 * Hook the plugin's output.
	 */
	public function register_hooks(): void {
		add_filter( 'wpseo_dynamic_permalinks_enabled', '__return_true', 10, 0 );
		add_filter( 'wpseo_enable_xml_sitemap_transient_caching', array( self::class, 'sitemap_cache' ), 10, 1 );
		add_filter( 'wpseo_posts_join', array( self::class, 'posts_join' ), 10, 2 );
		add_filter( 'wpseo_typecount_join', array( self::class, 'posts_join' ), 10, 2 );
		add_filter( 'wpseo_posts_where', array( self::class, 'posts_where' ), 10, 2 );
		add_filter( 'wpseo_typecount_where', array( self::class, 'posts_where' ), 10, 2 );
		add_filter( 'get_terms_args', array( PluginOutput::class, 'sitemap_terms_args' ), 10, 2 );
		add_filter( 'wpseo_sitemap_exclude_author', array( self::class, 'authors' ), 10, 1 );
		add_filter( 'wpseo_sitemap_entry', array( self::class, 'entry' ), 10, 3 );
		add_filter( 'wpseo_sitemap_post_type_first_links', array( self::class, 'first_links' ), 10, 1 );
		add_filter( 'wpseo_sitemap_urlset', array( PluginOutput::class, 'urlset' ), 10, 1 );
		add_filter( 'wpseo_sitemap_url', array( self::class, 'sitemap_url' ), 10, 2 );
		add_filter( 'wpseo_sitemaps_providers', array( self::class, 'sitemap_providers' ), 10, 1 );
		add_action( 'Yoast\WP\SEO\register_robots_rules', array( self::class, 'robots_txt' ), 10, 1 );
		add_filter( 'wpseo_robots_array', array( self::class, 'robots' ), 10, 1 );
		// After Yoast's own filter for WooCommerce's shop page.
		add_filter( 'wpseo_canonical', array( self::class, 'canonical_tag' ), 20, 2 );
		add_filter( 'wpseo_og_locale', array( self::class, 'og_locale' ), 10, 1 );
		add_filter( 'wpseo_frontend_presenters', array( self::class, 'presenters' ), 10, 1 );
		add_filter( 'wpseo_schema_piece_language', array( PluginOutput::class, 'language' ), 10, 0 );
		add_filter( 'wpseo_opengraph_image', array( self::class, 'og_image' ), 10, 1 );
		add_filter( 'wpseo_opengraph_image_type', array( self::class, 'og_image_type' ), 10, 1 );
		add_filter( 'wpseo_opengraph_image_width', array( self::class, 'og_image_width' ), 10, 1 );
		add_filter( 'wpseo_opengraph_image_height', array( self::class, 'og_image_height' ), 10, 1 );
		add_filter( 'wpseo_twitter_image', array( self::class, 'twitter_image' ), 10, 1 );
		add_filter( 'wpseo_should_save_indexable', array( self::class, 'save_indexable' ), 10, 2 );
		add_filter( 'wpseo_frontend_presentation', array( self::class, 'presentation' ), 10, 1 );
		add_filter( 'wpseo_breadcrumb_links', array( self::class, 'breadcrumb_links' ), 10, 1 );
		SitemapCanonicals::for_yoast();

		foreach ( array_keys( self::HOME_TEXTS ) as $filter ) {
			add_filter( $filter, array( self::class, 'home_text' ), 20, 2 );
		}

		// Its options were read before the site texts applied; read them again.
		add_action( 'init', array( self::class, 'read_options_again' ), 101, 0 );
	}

	/**
	 * Read its options again on pages of an edition other than the main one.
	 */
	public static function read_options_again(): void {
		if ( RequestContext::is_front() && ! EditionUrls::current()->document()->is_main( CurrentRequest::edition()->id ) ) {
			WPSEO_Options::clear_cache();
		}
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
	 * The join of its post sitemap queries, with the index table.
	 *
	 * @param mixed $join      SQL so far (false or empty when none).
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function posts_join( mixed $join, mixed $post_type ): mixed {
		global $wpdb;

		if ( ! is_string( $post_type ) ) {
			return $join;
		}

		$own = PluginOutput::posts_join( $wpdb->posts, $post_type );

		return '' === $own ? $join : ( is_string( $join ) ? $join : '' ) . $own;
	}

	/**
	 * The condition of its post sitemap queries: the request edition's posts.
	 *
	 * @param mixed $where     SQL so far (false or empty when none).
	 * @param mixed $post_type Post type.
	 * @return mixed
	 */
	public static function posts_where( mixed $where, mixed $post_type ): mixed {
		if ( ! is_string( $post_type ) ) {
			return $where;
		}

		$own = PluginOutput::posts_where( $post_type );

		return '' === $own ? $where : ( is_string( $where ) ? $where : '' ) . $own;
	}

	/**
	 * Its author sitemap: authors with published posts in the request
	 * edition, of the type their archives list (`CoreSitemaps::AUTHOR_TYPES`).
	 *
	 * @param mixed $users Users.
	 * @return mixed
	 */
	public static function authors( mixed $users ): mixed {
		if ( ! is_array( $users ) || ! RequestContext::is_front() ) {
			return $users;
		}

		$ids = array_flip( CoreSitemaps::authors_in( CurrentRequest::edition()->id, CoreSitemaps::AUTHOR_TYPES ) );

		return array_values( array_filter( $users, static fn ( mixed $user ): bool => $user instanceof WP_User && isset( $ids[ (int) $user->ID ] ) ) );
	}

	/**
	 * Remember which object an entry lists (a post, a term, or the author
	 * of an author archive), for its alternates; leave out a post of
	 * another edition.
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

		// Posts may come as rows of its own query rather than `WP_Post` objects.
		$post_id = 'post' === $type && is_object( $item ) && isset( $item->ID ) ? (int) $item->ID : 0;

		if ( $post_id > 0 && ( new TranslatableTypes() )->is_post_type( (string) get_post_type( $post_id ) ) ) {
			self::$entries[ $url['loc'] ] = ObjectRef::post( $post_id );
		} elseif ( 'term' === $type && $item instanceof WP_Term && ( new TranslatableTypes() )->is_taxonomy( $item->taxonomy ) ) {
			self::$entries[ $url['loc'] ] = ObjectRef::term( (int) $item->term_id );
		} elseif ( 'user' === $type && $item instanceof WP_User ) {
			self::$authors[ $url['loc'] ] = (int) $item->ID;
		}

		return $url;
	}

	/**
	 * The front page, home or post type archive it lists first: left out
	 * when it is not the request edition's own (a stand-in, or an archive
	 * without posts of its own); remembered for its alternates otherwise.
	 *
	 * @param mixed $links Links.
	 * @return mixed
	 */
	public static function first_links( mixed $links ): mixed {
		if ( ! is_array( $links ) || ! RequestContext::is_front() ) {
			return $links;
		}

		$kept = array();

		foreach ( $links as $link ) {
			$loc = is_array( $link ) && is_string( $link['loc'] ?? null ) ? $link['loc'] : '';

			if ( '' === $loc || ! PluginOutput::lists_page( $loc ) ) {
				continue;
			}

			self::$pages[ $loc ] = true;
			$kept[]              = $link;
		}

		return $kept;
	}

	/**
	 * Its sitemap providers, with the sitemaps of the site's own routes.
	 * They list nothing on a site that declares none.
	 *
	 * @param mixed $providers Providers added so far.
	 * @return mixed
	 */
	public static function sitemap_providers( mixed $providers ): mixed {
		return is_array( $providers ) ? array_merge( $providers, array( new YoastRouteSitemaps() ) ) : $providers;
	}

	/**
	 * An entry's markup with its `xhtml:link` alternates. The alternates of
	 * every entry of the sitemap are worked out in one batch, the first time.
	 *
	 * @param mixed $output Markup of the entry.
	 * @param mixed $url    Entry.
	 * @return mixed
	 */
	public static function sitemap_url( mixed $output, mixed $url ): mixed {
		if ( ! is_string( $output ) || ! is_array( $url ) || ! is_string( $url['loc'] ?? null ) ) {
			return $output;
		}

		$route = RouteSitemaps::links_of( $url['loc'] );

		if ( null !== $route ) {
			return array() === $route ? $output : PluginOutput::with_alternates( $output, $route );
		}

		$listed = self::$entries + self::$pages + self::$authors;

		// Worked out once for the whole sitemap; again only for entries remembered later.
		if ( null === self::$alternates || ( isset( $listed[ $url['loc'] ] ) && ! isset( self::$worked_out[ $url['loc'] ] ) ) ) {
			self::$worked_out = $listed;
			self::$alternates = PluginOutput::sitemap_alternates( self::$entries );

			foreach ( array_keys( self::$pages ) as $loc ) {
				$links = PluginOutput::page_alternates( $loc );

				if ( array() !== $links ) {
					self::$alternates[ $loc ] = $links;
				}
			}

			foreach ( self::$authors as $loc => $author ) {
				self::$alternates += SitemapRenderer::links( (string) $loc, ( new Alternates() )->for_author( $author, CurrentRequest::edition() ) );
			}
		}

		$links = self::$alternates[ $url['loc'] ] ?? array();

		return array() === $links ? $output : PluginOutput::with_alternates( $output, $links );
	}

	/**
	 * `robots.txt` lists every live edition's sitemap index.
	 *
	 * @param mixed $helper Its robots.txt rules.
	 */
	public static function robots_txt( mixed $helper ): void {
		if ( ! is_object( $helper ) || ! method_exists( $helper, 'add_sitemap' ) || ! WPSEO_Options::get( 'enable_xml_sitemap' ) ) {
			return;
		}

		foreach ( PluginOutput::in_other_live_editions( WPSEO_Sitemaps_Router::get_base_url( 'sitemap_index.xml' ) ) as $url ) {
			$helper->add_sitemap( esc_url( $url ) );
		}
	}

	/**
	 * Robots: `noindex` on the pages SiteChorus keeps out of search engines.
	 *
	 * @param mixed $robots Robots directives.
	 * @return mixed
	 */
	public static function robots( mixed $robots ): mixed {
		if ( ! is_array( $robots ) || ! PluginOutput::asks_noindex() ) {
			return $robots;
		}

		$robots['index'] = 'noindex';

		foreach ( array( 'imageindex', 'archive', 'snippet', 'max-snippet', 'max-image-preview', 'max-video-preview' ) as $key ) {
			unset( $robots[ $key ] );
		}

		return $robots;
	}

	/**
	 * No canonical address on the pages SiteChorus keeps out of search
	 * engines; on content that is not translated, its address in the main
	 * language. Another post asked about on the page keeps its own.
	 *
	 * @param mixed $canonical    Canonical address.
	 * @param mixed $presentation Yoast's presentation the address belongs to, when it says so.
	 * @return mixed
	 */
	public static function canonical_tag( mixed $canonical, mixed $presentation = null ): mixed {
		if ( PluginOutput::asks_noindex() ) {
			return '';
		}

		$model = is_object( $presentation ) ? ( $presentation->model ?? null ) : null;

		return is_object( $model ) && ! self::is_of_page( $model ) ? $canonical : PluginOutput::listed_address( $canonical );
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
	 * Its presenters, with the `og:locale:alternate` tags after its locale.
	 *
	 * @param mixed $presenters Presenters.
	 * @return mixed
	 */
	public static function presenters( mixed $presenters ): mixed {
		$locales = array_slice( PluginOutput::open_graph_locales(), 1 );

		if ( ! is_array( $presenters ) || array() === $locales ) {
			return $presenters;
		}

		$placed = array();
		$added  = false;

		foreach ( $presenters as $presenter ) {
			$placed[] = $presenter;

			if ( ! $added && is_object( $presenter ) && str_ends_with( get_class( $presenter ), 'Open_Graph\Locale_Presenter' ) ) {
				$placed[] = new YoastLocaleAlternates( $locales );
				$added    = true;
			}
		}

		return $placed;
	}

	/**
	 * `og:image`: the address of the image version the request edition
	 * shows instead, remembered for the type, width and height that follow.
	 *
	 * @param mixed $url Address it would print.
	 * @return mixed
	 */
	public static function og_image( mixed $url ): mixed {
		self::$og_version = is_string( $url ) && '' !== $url ? self::versioned( $url ) : null;

		return null === self::$og_version ? $url : self::$og_version['url'];
	}

	/**
	 * `og:image:type` of the image version the address matched.
	 *
	 * @param mixed $type Type it would print.
	 * @return mixed
	 */
	public static function og_image_type( mixed $type ): mixed {
		return null === self::$og_version || '' === self::$og_version['type'] ? $type : self::$og_version['type'];
	}

	/**
	 * `og:image:width` of the image version the address matched.
	 *
	 * @param mixed $width Width it would print.
	 * @return mixed
	 */
	public static function og_image_width( mixed $width ): mixed {
		return null === self::$og_version || self::$og_version['width'] <= 0 ? $width : self::$og_version['width'];
	}

	/**
	 * `og:image:height` of the image version the address matched.
	 *
	 * @param mixed $height Height it would print.
	 * @return mixed
	 */
	public static function og_image_height( mixed $height ): mixed {
		return null === self::$og_version || self::$og_version['height'] <= 0 ? $height : self::$og_version['height'];
	}

	/**
	 * `twitter:image`: the address of the image version the request
	 * edition shows instead. It prints one only for an image a person set.
	 *
	 * @param mixed $url Address it would print.
	 * @return mixed
	 */
	public static function twitter_image( mixed $url ): mixed {
		$found = is_string( $url ) && '' !== $url ? self::versioned( $url ) : null;

		return null === $found ? $url : $found['url'];
	}

	/**
	 * Whether Yoast may store a page record it built during this request.
	 * Not when the request shows image versions and the record names an
	 * image that has one in the request's language: Yoast builds its images
	 * from the image's ID, so the record would keep the version's address
	 * and size for every language, also after the version is removed. Nor
	 * when the record is of a post or term the request's market language
	 * shows from another language: its address would be the market address.
	 * The page still prints what was built, and the record is stored when
	 * it is built where neither applies, as in the admin.
	 *
	 * @param mixed $intend    Whether Yoast intends to store it.
	 * @param mixed $indexable The record (Yoast's indexable).
	 * @return mixed
	 */
	public static function save_indexable( mixed $intend, mixed $indexable ): mixed {
		if ( true === $intend && is_object( $indexable ) && self::is_market_page_record( $indexable ) ) {
			return false;
		}

		$edition = true === $intend && is_object( $indexable ) ? MediaHooks::edition() : null;

		if ( null === $edition ) {
			return $intend;
		}

		$versions = MediaVersions::stored();

		foreach ( array( 'open_graph_image_id', 'twitter_image_id' ) as $field ) {
			$image = isset( $indexable->{$field} ) && is_numeric( $indexable->{$field} ) ? (int) $indexable->{$field} : 0;

			if ( $image > 0 && null !== $versions->version_of( $image, $edition ) ) {
				return false;
			}
		}

		return $intend;
	}

	/**
	 * Whether a record is of a post or term the request's market language
	 * shows from another language, so Yoast built it with the market address.
	 *
	 * @param object $indexable The record (Yoast's indexable).
	 * @return bool
	 */
	private static function is_market_page_record( object $indexable ): bool {
		$id = is_numeric( $indexable->object_id ?? null ) ? (int) $indexable->object_id : 0;

		return $id > 0 && PluginOutput::shows_market_pages() && PluginOutput::is_at_market_address(
			match ( $indexable->object_type ?? null ) {
				'post'  => get_post( $id ),
				'term'  => get_term( $id ),
				default => null,
			}
		);
	}

	/**
	 * On a market page or market term archive whose original has a custom
	 * canonical address, the market address as its canonical address and
	 * `og:url`; the schema reads the same canonical address. Yoast takes the
	 * custom address from its stored record of the post or term, and it
	 * belongs to the original's own address. Only the presentation of the
	 * page itself changes, never the record. A page the site serves from its
	 * own rewrite rules gets its address in the same places (`route()`), and
	 * content that is not translated its address in the main language.
	 *
	 * @param mixed $presentation Its presentation of a page.
	 * @return mixed
	 */
	public static function presentation( mixed $presentation ): mixed {
		$model = is_object( $presentation ) && isset( $presentation->model ) && is_object( $presentation->model ) ? $presentation->model : null;
		$route = null === $model ? null : PluginOutput::route();

		if ( is_object( $presentation ) && null !== $model && null !== $route ) {
			return self::is_of_page( $model ) ? self::route( $presentation, (string) $route->canonical(), (string) $route->address ) : $presentation;
		}

		if ( is_object( $presentation ) && null !== $model && RequestContext::is_front() && null !== Alternates::current()->listed_at ) {
			foreach ( self::is_of_page( $model ) ? array( 'canonical', 'open_graph_url' ) : array() as $name ) {
				self::set_value( $presentation, $name, PluginOutput::listed_address( $presentation->{$name} ?? null ) );
			}

			return $presentation;
		}

		$custom = null === $model ? null : ( $model->canonical ?? null );
		$page   = is_string( $custom ) && '' !== $custom ? PluginOutput::market_object() : null;
		$record = $page instanceof WP_Term ? array( 'term', (int) $page->term_id ) : array( 'post', (int) ( $page->ID ?? 0 ) );

		if ( null === $model || null === $page || ! is_object( $presentation ) || array( $model->object_type ?? null, (int) ( $model->object_id ?? 0 ) ) !== $record ) {
			return $presentation;
		}

		$canonical = PluginOutput::market_canonical();

		// Its presentation works each value out once, on first use: worked out here, then given the market address.
		if ( null !== $canonical && null !== ( $presentation->canonical ?? null ) && property_exists( $presentation, 'canonical' ) ) {
			$presentation->canonical = $canonical;
		}

		if ( null !== $canonical && null !== ( $presentation->open_graph_url ?? null ) && property_exists( $presentation, 'open_graph_url' ) ) {
			$presentation->open_graph_url = $canonical;
		}

		return $presentation;
	}

	/**
	 * Whether a record is the one Yoast shows the current page with, among
	 * them a page from the site's own rewrite rules: of the post the page
	 * shows or that carries it, of the shop page on WooCommerce's shop, of
	 * the posts page on a home listing posts, or of no post at all. A post
	 * the page only lists keeps its own address.
	 *
	 * @param object $model The record (Yoast's indexable).
	 * @return bool
	 */
	private static function is_of_page( object $model ): bool {
		$type = $model->object_type ?? null;
		$id   = (int) ( $model->object_id ?? 0 );

		if ( 'post' === $type ) {
			return ( is_singular() || is_post_type_archive() ? get_queried_object_id() : (int) get_option( 'page_for_posts' ) ) === $id;
		}

		return ! in_array( $type, array( 'term', 'user' ), true ) || get_queried_object_id() === $id;
	}

	/**
	 * The presentation of a page the site serves from its own rewrite rules,
	 * with the page's address: as its canonical address, as `og:url`, and as
	 * the address the schema names it by. Yoast has none of them for such a
	 * page when the site's front page is a page: WordPress takes the request
	 * for a listing of posts that has no address there.
	 *
	 * @param object $presentation Yoast's presentation of the page.
	 * @param string $canonical    Canonical address, empty on a page kept out of search engines.
	 * @param string $address      The page's address.
	 * @return object
	 */
	private static function route( object $presentation, string $canonical, string $address ): object {
		$values = array(
			// These it builds from the address below, on first use; they stay what it makes of WordPress's own query.
			'rel_prev'       => $presentation->rel_prev ?? null,
			'rel_next'       => $presentation->rel_next ?? null,
			'canonical'      => $canonical,
			'open_graph_url' => $address,
			'permalink'      => $address,
		);

		foreach ( $values as $name => $value ) {
			self::set_value( $presentation, $name, $value );
		}

		return $presentation;
	}

	/**
	 * Set a value of a presentation that is one of its own, worked out
	 * already or not.
	 *
	 * @param object $presentation Yoast's presentation.
	 * @param string $name         Which value.
	 * @param mixed  $value        What it is now.
	 */
	private static function set_value( object $presentation, string $name, mixed $value ): void {
		if ( isset( $presentation->{$name} ) || property_exists( $presentation, $name ) ) {
			$presentation->{$name} = $value;
		}
	}

	/**
	 * Its breadcrumbs on a market language's pages: a post shown there as a
	 * market page (the page itself, a parent, the front page) and a term
	 * whose archive is shown there link to their market addresses. Yoast
	 * links the addresses it stored, which are their own.
	 *
	 * @param mixed $crumbs Breadcrumbs, each with `url`, and `id` for posts or `term_id` for terms.
	 * @return mixed
	 */
	public static function breadcrumb_links( mixed $crumbs ): mixed {
		if ( ! is_array( $crumbs ) || ! PluginOutput::shows_market_pages() ) {
			return $crumbs;
		}

		$edition = CurrentRequest::edition();
		$urls    = EditionUrls::current();

		foreach ( $crumbs as $index => $crumb ) {
			$post = is_array( $crumb ) && is_numeric( $crumb['id'] ?? null ) ? get_post( (int) $crumb['id'] ) : null;
			$term = is_array( $crumb ) && is_numeric( $crumb['term_id'] ?? null ) ? get_term( (int) $crumb['term_id'] ) : null;

			if ( $post instanceof WP_Post && PluginOutput::is_at_market_address( $post ) ) {
				$crumbs[ $index ]['url'] = $urls->post_in( $post, $edition );
			} elseif ( $term instanceof WP_Term && PluginOutput::is_at_market_address( $term ) ) {
				$crumbs[ $index ]['url'] = $urls->term_in( $term, $edition );
			}
		}

		return $crumbs;
	}

	/**
	 * The image version's file for an image address it stored.
	 *
	 * @param string $url Address.
	 * @return array{url:string,width:int,height:int,type:string}|null
	 */
	private static function versioned( string $url ): ?array {
		$found = MediaVersionHooks::address( $url );

		return null === $found ? null : array(
			'url'    => $found['url'],
			'width'  => $found['width'],
			'height' => $found['height'],
			'type'   => $found['type'],
		);
	}

	/**
	 * A homepage text of the request edition on its home listing posts,
	 * with Yoast's variables replaced.
	 *
	 * @param mixed $text         Text it would print.
	 * @param mixed $presentation Its presentation.
	 * @return mixed
	 */
	public static function home_text( mixed $text, mixed $presentation = null ): mixed {
		if ( ! RequestContext::is_front() || ! is_front_page() || ! is_home() ) {
			return $text;
		}

		$edition = CurrentRequest::edition()->id;

		if ( EditionUrls::current()->document()->is_main( $edition ) ) {
			return $text;
		}

		$key  = self::HOME_TEXTS[ current_filter() ] ?? null;
		$own  = null === $key ? null : SiteTexts::stored()->text( $edition, self::OPTION . '/' . $key );
		$args = is_object( $presentation ) && isset( $presentation->source ) ? $presentation->source : array();

		return null === $own || '' === $own ? $text : wpseo_replace_vars( $own, $args );
	}

	/**
	 * Whether its settings keep a post out of search engines: the post's
	 * own setting, else the setting of its type.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function excludes_post( int $post_id ): bool {
		$setting = (string) WPSEO_Meta::get_value( 'meta-robots-noindex', $post_id );

		if ( '1' === $setting || '2' === $setting ) {
			return '1' === $setting;
		}

		return (bool) WPSEO_Options::get( 'noindex-' . get_post_type( $post_id ) );
	}

	/**
	 * Whether its settings keep a term's archive out of search engines.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public function excludes_term( int $term_id ): bool {
		$term = get_term( $term_id );

		if ( ! $term instanceof WP_Term ) {
			return false;
		}

		$setting = WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy, 'noindex' );

		if ( 'noindex' === $setting || 'index' === $setting ) {
			return 'noindex' === $setting;
		}

		return (bool) WPSEO_Options::get( 'noindex-tax-' . $term->taxonomy );
	}

	/**
	 * Whether its settings keep the page out of search engines: author and
	 * date archives, post type archives.
	 *
	 * @param WP_Query $query The page's main query.
	 * @return bool
	 */
	public function excludes_page( WP_Query $query ): bool {
		if ( $query->is_author() ) {
			$author = (int) $query->get( 'author' );

			// "Do not allow search engines to show this author's archives" on the person's profile counts as well.
			return (bool) WPSEO_Options::get( 'noindex-author-wpseo' ) || ( $author > 0 && 'on' === get_user_meta( $author, 'wpseo_noindex_author', true ) );
		}

		if ( $query->is_date() ) {
			return (bool) WPSEO_Options::get( 'noindex-archive-wpseo' );
		}

		if ( $query->is_post_type_archive() ) {
			$type = $query->get( 'post_type' );

			return is_string( $type ) && (bool) WPSEO_Options::get( 'noindex-ptarchive-' . $type );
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
	 * Whether it prints Open Graph tags.
	 *
	 * @return bool
	 */
	public function prints_open_graph(): bool {
		return (bool) WPSEO_Options::get( 'opengraph' );
	}

	/**
	 * Text field names.
	 *
	 * @return list<string>
	 */
	public function fields(): array {
		return array_keys( self::POST_FIELDS );
	}

	/**
	 * Post meta keys of the text fields.
	 *
	 * @return list<string>
	 */
	public function tracked_meta_keys(): array {
		return array_values( array_map( static fn ( string $key ): string => self::PREFIX . $key, self::POST_FIELDS ) );
	}

	/**
	 * A post's text fields.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,string>
	 */
	public function read_post( int $post_id ): array {
		return Api::post_meta( $post_id, array_map( static fn ( string $key ): string => self::PREFIX . $key, self::POST_FIELDS ) );
	}

	/**
	 * Write a post's text fields through `WPSEO_Meta`.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $values  Texts by name.
	 */
	public function write_post( int $post_id, array $values ): void {
		foreach ( $values as $name => $value ) {
			if ( ! isset( self::POST_FIELDS[ $name ] ) ) {
				continue;
			}

			if ( '' === $value ) {
				WPSEO_Meta::delete( self::POST_FIELDS[ $name ], $post_id );
			} else {
				WPSEO_Meta::set_value( self::POST_FIELDS[ $name ], $value, $post_id );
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
		$meta  = WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy );
		$found = array();

		foreach ( self::TERM_FIELDS as $name => $key ) {
			$value = is_array( $meta ) ? ( $meta[ $key ] ?? '' ) : '';

			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$found[ $name ] = $value;
			}
		}

		return $found;
	}

	/**
	 * Write a term's text fields through `WPSEO_Taxonomy_Meta`.
	 *
	 * @param WP_Term              $term   Term.
	 * @param array<string,string> $values Texts by name.
	 */
	public function write_term( WP_Term $term, array $values ): void {
		$this->save_term( $term, $values, array() );
	}

	/**
	 * Save a term's taxonomy meta: its current values with texts by name
	 * and other settings by key; then save the term, so Yoast's stored data
	 * for it follows.
	 *
	 * @param WP_Term              $term     Term.
	 * @param array<string,string> $values   Texts by name.
	 * @param array<string,mixed>  $settings Other settings by key.
	 */
	private function save_term( WP_Term $term, array $values, array $settings ): void {
		$meta = WPSEO_Taxonomy_Meta::get_term_meta( $term, $term->taxonomy );
		$meta = is_array( $meta ) ? $meta : array();

		foreach ( $values as $name => $value ) {
			if ( isset( self::TERM_FIELDS[ $name ] ) ) {
				$meta[ self::TERM_FIELDS[ $name ] ] = $value;
			}
		}

		WPSEO_Taxonomy_Meta::set_values( (int) $term->term_id, $term->taxonomy, array_merge( $meta, $settings ) );
		wp_update_term( (int) $term->term_id, $term->taxonomy );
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
	 * Give a new term translation its settings.
	 *
	 * @param WP_Term              $source Source term.
	 * @param WP_Term              $copy   New term.
	 * @param array<string,string> $texts  Text fields by name.
	 */
	public function copy_term( WP_Term $source, WP_Term $copy, array $texts ): void {
		$stored   = WPSEO_Taxonomy_Meta::get_term_meta( $source, $source->taxonomy );
		$settings = array();

		foreach ( self::TERM_COPY_RULES['copied'] as $key ) {
			if ( is_array( $stored ) && isset( $stored[ $key ] ) ) {
				$settings[ $key ] = $stored[ $key ];
			}
		}

		$this->save_term( $copy, $texts, $settings );
	}

	/**
	 * The custom canonical address of a post (`_yoast_wpseo_canonical`) or
	 * a term (`wpseo_canonical` of its taxonomy meta).
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function canonical( WP_Post|WP_Term $item ): string {
		if ( $item instanceof WP_Post ) {
			$value = get_post_meta( (int) $item->ID, self::PREFIX . 'canonical', true );
		} else {
			$meta  = WPSEO_Taxonomy_Meta::get_term_meta( $item, $item->taxonomy );
			$value = is_array( $meta ) ? ( $meta['wpseo_canonical'] ?? '' ) : '';
		}

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * The redirect of a post (`_yoast_wpseo_redirect`, which Yoast SEO
	 * follows although it has no field for it any more). Terms have none.
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function redirect( WP_Post|WP_Term $item ): string {
		$value = $item instanceof WP_Post ? get_post_meta( (int) $item->ID, self::PREFIX . 'redirect', true ) : '';

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Where posts keep what affects their language links.
	 *
	 * @return array{canonical:string,redirect:string,noindex:string}
	 */
	public function language_link_keys(): array {
		return array(
			'canonical' => self::PREFIX . 'canonical',
			'redirect'  => self::PREFIX . 'redirect',
			'noindex'   => self::PREFIX . 'meta-robots-noindex',
		);
	}

	/**
	 * Its template variables, such as `%%title%%` or `%%cf_name%%`.
	 *
	 * @return string
	 */
	public function variables(): string {
		return '/%%[A-Za-z0-9_\-]+%%/';
	}

	/**
	 * Its homepage texts.
	 *
	 * @return list<array{key:string,label:string}>
	 */
	public function site_texts(): array {
		return array(
			array(
				'key'   => self::OPTION . '/title-home-wpseo',
				'label' => __( 'Homepage title (Yoast SEO)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/metadesc-home-wpseo',
				'label' => __( 'Homepage description (Yoast SEO)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/open_graph_frontpage_title',
				'label' => __( 'Homepage social title (Yoast SEO)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/open_graph_frontpage_desc',
				'label' => __( 'Homepage social description (Yoast SEO)', 'sitechorus' ),
			),
		);
	}
}
