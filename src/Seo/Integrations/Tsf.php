<?php
/**
 * The SEO Framework.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo\Integrations;

use SiteChorus\Content\ShowInLanguages;
use SiteChorus\Media\MediaVersionHooks;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\FrontPages;
use SiteChorus\Routing\OwnRoutes;
use SiteChorus\Routing\RequestContext;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * The SEO Framework (pinned 5.2.0), through its `tsf()` API and filters:
 *
 * - sitemaps: its sitemap answers at each live edition's home
 *   (`/de/sitemap.xml`; it finds its address from the home address, which
 *   carries the request edition), with that edition's posts only (its
 *   query arguments get `edition`) and without stand-ins in place of a
 *   missing front page or posts page (its robots filter asked for those);
 *   a hidden edition has none. Its sitemap cache is keyed by the site's
 *   locale, which every edition shares, so it is off while more than one
 *   edition is live (option `cache_sitemap` through
 *   `the_seo_framework_get_options`). It has no filter for an
 *   entry's markup, so its sitemaps carry no `xhtml:link` alternates; the
 *   head's hreflang links stand. `robots.txt` lists every live edition's
 *   sitemap (`the_seo_framework_robots_txt_sections`);
 * - the site's own routes: its sitemap takes no pages from elsewhere, so
 *   while the site declares routes, WordPress's sitemaps stay on next to it
 *   for them alone, with their alternates (`wp_sitemaps_enabled` after the
 *   plugin, `wp_sitemaps_add_provider`), and `robots.txt` lists both. Their
 *   canonical address, `og:url` and schema address is the one the site
 *   gives, as the plugin takes such a page for the home or the page that
 *   carries it;
 * - canonical, home address and schema: built from the edition's home and
 *   links; the schema's `inLanguage` is the edition's language
 *   (`the_seo_framework_schema_graph_data`). On a market page the links are
 *   its market addresses, and a custom canonical address the original
 *   has is left out of the post's or term's settings there
 *   (`the_seo_framework_post_meta`, `the_seo_framework_term_meta`), so its
 *   canonical, `og:url` and schema name the market address; a market
 *   language's sitemap lists its market pages (its query arguments,
 *   `PluginOutput::sitemap_query_args()`);
 * - content that is not translated: outside the main language its
 *   canonical address, `og:url` and schema name its address in the main one
 *   (`the_seo_framework_meta_render_data`,
 *   `the_seo_framework_schema_graph_data`), and the sitemap's query
 *   arguments leave its post types out (`Seo\SharedContent`);
 * - robots: SiteChorus's `noindex` pages through
 *   `the_seo_framework_robots_meta_array`, which also removes the
 *   canonical; the plugin's own rules answer `excludes_*()`;
 * - Open Graph: `og:locale` and its alternates in its render data
 *   (`the_seo_framework_meta_render_data`);
 * - image versions: it builds images from the attachment's ID, so their
 *   file and size come from the version through WordPress's own
 *   functions, except a custom image's stored address, which it keeps
 *   while taking the version's size; that address is replaced by the
 *   version's through the image's ID
 *   (`the_seo_framework_custom_image_details`). Its fallback to an image
 *   found in the content keeps the address written there;
 * - homepage texts: keys of `autodescription-site-settings` as site texts;
 *   its options are read again once the site texts apply.
 *
 * Post fields are post meta, term fields keys of the term meta
 * `autodescription-term-settings`; both are written through its API,
 * which clears its caches. It has no template variables.
 */
final class Tsf implements SeoPlugin {

	/**
	 * Post meta of the text fields, by name.
	 */
	private const POST_FIELDS = array(
		'title'               => '_genesis_title',
		'description'         => '_genesis_description',
		'og_title'            => '_open_graph_title',
		'og_description'      => '_open_graph_description',
		'twitter_title'       => '_twitter_title',
		'twitter_description' => '_twitter_description',
	);

	/**
	 * Keys of the term settings for the text fields, by name.
	 */
	private const TERM_FIELDS = array(
		'title'               => 'doctitle',
		'description'         => 'description',
		'og_title'            => 'og_title',
		'og_description'      => 'og_description',
		'twitter_title'       => 'tw_title',
		'twitter_description' => 'tw_description',
	);

	/**
	 * What a new translation gets, besides its text fields as parts:
	 * robots settings and the social image copied, the primary term mapped,
	 * the canonical address and the redirect never.
	 */
	private const COPY_RULES = array(
		'copied'       => array( '_genesis_noindex', '_genesis_nofollow', '_genesis_noarchive', '_social_image_url', '_social_image_id' ),
		'primary_term' => '_primary_term_',
		'never'        => array( '_genesis_canonical_uri', 'redirect' ),
	);

	/**
	 * The same for terms, as keys of the term settings.
	 */
	private const TERM_COPY_RULES = array(
		'copied' => array( 'noindex', 'nofollow', 'noarchive', 'social_image_url', 'social_image_id' ),
		'never'  => array( 'canonical', 'redirect' ),
	);

	/**
	 * Term meta holding the term settings.
	 */
	private const TERM_META = 'autodescription-term-settings';

	/**
	 * Site settings option.
	 */
	private const OPTION = 'autodescription-site-settings';

	/**
	 * The public API this adapter uses.
	 */
	private const API = array(
		'tsf',
		'The_SEO_Framework\Data\Plugin::flush_cache',
		'The_SEO_Framework\Data\Plugin::get_option',
		'The_SEO_Framework\Data\Plugin\Post::save_meta',
		'The_SEO_Framework\Data\Plugin\Post::get_meta',
		'The_SEO_Framework\Data\Plugin\Term::save_meta',
		'The_SEO_Framework\Data\Plugin\Term::get_meta',
		'The_SEO_Framework\Meta\Robots::get_generated_meta',
	);

	/**
	 * Whether the request serves one of its sitemaps.
	 *
	 * @var bool
	 */
	private static bool $sitemap = false;

	/**
	 * Stable ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'tsf';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'The SEO Framework';
	}

	/**
	 * Version.
	 *
	 * @return string
	 */
	public function version(): string {
		return defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? (string) constant( 'THE_SEO_FRAMEWORK_VERSION' ) : '';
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
		add_filter( 'the_seo_framework_sitemap_endpoint_list', array( self::class, 'endpoints' ), 10, 1 );
		add_action( 'the_seo_framework_sitemap_header', array( self::class, 'serving_sitemap' ), 10, 0 );
		add_filter( 'the_seo_framework_sitemap_hpt_query_args', array( self::class, 'sitemap_query' ), 10, 1 );
		add_filter( 'the_seo_framework_sitemap_nhpt_query_args', array( self::class, 'sitemap_query' ), 10, 1 );
		add_filter( 'posts_clauses', array( PluginOutput::class, 'market_clauses' ), 10, 2 );
		add_filter( 'the_seo_framework_post_meta', array( self::class, 'post_meta' ), 10, 2 );
		add_filter( 'the_seo_framework_term_meta', array( self::class, 'term_meta' ), 10, 2 );
		add_filter( 'the_seo_framework_get_options', array( self::class, 'options' ), 10, 1 );
		add_filter( 'the_seo_framework_description_excerpt', array( self::class, 'description_excerpt' ), 10, 2 );
		add_filter( 'the_seo_framework_robots_txt_sections', array( self::class, 'robots_txt' ), 10, 1 );
		add_filter( 'the_seo_framework_robots_meta_array', array( self::class, 'robots' ), 10, 2 );
		add_filter( 'the_seo_framework_meta_render_data', array( self::class, 'render_data' ), 10, 1 );
		add_filter( 'the_seo_framework_schema_graph_data', array( self::class, 'schema' ), 10, 1 );
		add_filter( 'the_seo_framework_custom_image_details', array( self::class, 'custom_image_details' ), 10, 1 );
		// After the plugin, which switches WordPress's sitemaps off at 10.
		add_filter( 'wp_sitemaps_enabled', array( self::class, 'keep_route_sitemaps' ), 11, 1 );
		add_filter( 'wp_sitemaps_add_provider', array( self::class, 'route_sitemaps_only' ), 10, 1 );
		// Its options were read at `init` 0; read them again once the site texts apply.
		add_action( 'init', array( self::class, 'read_options_again' ), 101, 0 );
	}

	/**
	 * Read the plugin's options again on pages of an edition other than the
	 * main one, so its homepage texts are the edition's.
	 */
	public static function read_options_again(): void {
		if ( RequestContext::is_front() && ! EditionUrls::current()->document()->is_main( CurrentRequest::edition()->id ) ) {
			tsf()->data()->plugin()->flush_cache();
		}
	}

	/**
	 * No sitemap addresses in a hidden edition: its sitemaps are a 404.
	 *
	 * @param mixed $endpoints Sitemap endpoints.
	 * @return mixed
	 */
	public static function endpoints( mixed $endpoints ): mixed {
		return RequestContext::is_front() && ! PluginOutput::serves_sitemaps() ? array() : $endpoints;
	}

	/**
	 * Note that the request serves a sitemap.
	 */
	public static function serving_sitemap(): void {
		self::$sitemap = true;
	}

	/**
	 * The sitemap's posts: the request edition's, and a market language's
	 * market pages.
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public static function sitemap_query( mixed $args ): mixed {
		if ( ! is_array( $args ) || ! RequestContext::is_front() ) {
			return $args;
		}

		$types = array_values( array_filter( is_array( $args['post_type'] ?? null ) ? $args['post_type'] : array( $args['post_type'] ?? '' ), 'is_string' ) );
		$kept  = array_values( array_filter( $types, static fn ( string $type ): bool => ! PluginOutput::leaves_out_posts( $type ) ) );

		if ( $kept !== $types ) {
			$args = array_merge( $args, array() === $kept ? array( 'post__in' => array( 0 ) ) : array( 'post_type' => $kept ) );
		}

		return PluginOutput::sitemap_query_args( $args, $kept );
	}

	/**
	 * A post's settings as the plugin reads them: on a market language's
	 * pages, a post shown there as a market page has no custom canonical
	 * address, which belongs to the original's own address.
	 *
	 * @param mixed $meta    The post's settings.
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public static function post_meta( mixed $meta, mixed $post_id = 0 ): mixed {
		if ( is_array( $meta ) && ! empty( $meta['_genesis_canonical_uri'] ) && is_numeric( $post_id ) && PluginOutput::shows_market_pages() && PluginOutput::is_at_market_address( get_post( (int) $post_id ) ) ) {
			$meta['_genesis_canonical_uri'] = '';
		}

		return $meta;
	}

	/**
	 * The same for a term's settings, on the pages of a market language that
	 * shows the term's archive.
	 *
	 * @param mixed $meta    The term's settings.
	 * @param mixed $term_id Term ID.
	 * @return mixed
	 */
	public static function term_meta( mixed $meta, mixed $term_id = 0 ): mixed {
		if ( is_array( $meta ) && ! empty( $meta['canonical'] ) && is_numeric( $term_id ) && PluginOutput::shows_market_pages() && PluginOutput::is_at_market_address( get_term( (int) $term_id ) ) ) {
			$meta['canonical'] = '';
		}

		return $meta;
	}

	/**
	 * Its options: no sitemap cache while more than one edition is live.
	 * Its cache is keyed by the site's locale, which is the same for every
	 * edition (SiteChorus sets the language of each request, not the site's
	 * locale).
	 *
	 * @param mixed $options Options.
	 * @return mixed
	 */
	public static function options( mixed $options ): mixed {
		if ( is_array( $options ) && PluginOutput::live_editions() > 1 ) {
			$options['cache_sitemap'] = 0;
		}

		return is_array( $options ) ? self::front_page_texts( $options ) : $options;
	}

	/**
	 * The excerpt the plugin generates descriptions from, without the texts
	 * of "Show in languages" blocks the page's language does not show: the
	 * plugin reads the raw post content, where they are still present.
	 *
	 * @param mixed $excerpt Excerpt.
	 * @param mixed $args    The plugin's query arguments (`id`, `tax`, `pta`, `uid`), null for the current page.
	 * @return mixed
	 */
	public static function description_excerpt( mixed $excerpt, mixed $args = null ): mixed {
		if ( ! is_string( $excerpt ) || '' === $excerpt ) {
			return $excerpt;
		}

		if ( is_array( $args ) ) {
			$post_id = empty( $args['tax'] ) && empty( $args['pta'] ) && empty( $args['uid'] ) ? (int) ( $args['id'] ?? 0 ) : 0;
		} else {
			$post_id = is_singular() || is_front_page() || is_home() ? (int) get_queried_object_id() : 0;
		}

		$content = $post_id > 0 ? get_post_field( 'post_content', $post_id ) : '';
		$hidden  = is_string( $content ) ? ShowInLanguages::hidden_texts( $content ) : array();

		if ( array() === $hidden ) {
			return $excerpt;
		}

		$plain = ShowInLanguages::plain( $excerpt );

		foreach ( $hidden as $text ) {
			$plain = str_replace( $text, '', $plain );
		}

		return trim( (string) preg_replace( '/\s+/u', ' ', $plain ) );
	}

	/**
	 * On pages of an edition other than the main one, a homepage title or
	 * description without the edition's own text gives way to the
	 * edition's front page's own title or description, when it has one:
	 * The SEO Framework prefers its homepage settings over the front page's
	 * fields, which would show the main language's text on the edition's
	 * home. Emptied, the plugin reads the front page's field as it does
	 * without homepage settings.
	 *
	 * @param array<mixed> $options Options.
	 * @return array<mixed>
	 */
	private static function front_page_texts( array $options ): array {
		if ( ! RequestContext::is_front() || ! did_action( 'init' ) ) {
			return $options;
		}

		$edition = CurrentRequest::edition()->id;

		if ( EditionUrls::current()->document()->is_main( $edition ) ) {
			return $options;
		}

		$texts = SiteTexts::stored();
		$front = null;

		foreach ( array(
			'homepage_title'       => '_genesis_title',
			'homepage_description' => '_genesis_description',
		) as $setting => $field ) {
			if ( ! is_string( $options[ $setting ] ?? null ) || '' === $options[ $setting ] || null !== $texts->text( $edition, self::OPTION . '/' . $setting ) ) {
				continue;
			}

			$front ??= FrontPages::front_page_of( $edition );
			$own     = $front > 0 ? get_post_meta( $front, $field, true ) : '';

			if ( is_string( $own ) && '' !== trim( $own ) ) {
				$options[ $setting ] = '';
			}
		}

		return $options;
	}

	/**
	 * Whether WordPress's sitemaps serve the site's own routes next to the
	 * plugin's sitemap: it has one, the site declared routes when WordPress
	 * set its sitemaps up (`OwnRoutes::in_sitemaps()`, decided at the first
	 * question, which this is), and search engines are welcome. Without the
	 * plugin's sitemap, WordPress's are on as they are without the plugin and
	 * list everything.
	 *
	 * @return bool
	 */
	private static function has_route_sitemaps(): bool {
		return OwnRoutes::in_sitemaps() && (bool) get_option( 'blog_public' ) && (bool) tsf()->data()->plugin()->get_option( 'sitemaps_output' );
	}

	/**
	 * WordPress's sitemaps, which the plugin switches off in favour of its
	 * own, stay on for the site's own routes.
	 *
	 * @param mixed $enabled Whether they are on.
	 * @return mixed
	 */
	public static function keep_route_sitemaps( mixed $enabled ): mixed {
		return self::has_route_sitemaps() ? true : $enabled;
	}

	/**
	 * While they are on for the routes only, WordPress's sitemaps list
	 * nothing else: the plugin's sitemap lists the site's posts.
	 *
	 * @param mixed $provider A sitemap provider about to be added.
	 * @return mixed
	 */
	public static function route_sitemaps_only( mixed $provider ): mixed {
		return $provider instanceof CoreRouteSitemaps || ! self::has_route_sitemaps() ? $provider : false;
	}

	/**
	 * `robots.txt` lists every live edition's sitemap, after the request
	 * edition's. WordPress's own sitemaps get theirs from SiteChorus already
	 * (`CoreSitemaps::robots_txt()`); while they serve the site's own routes,
	 * the request edition's is named here, as the plugin replaces what
	 * WordPress wrote.
	 *
	 * @param mixed $sections Sections.
	 * @return mixed
	 */
	public static function robots_txt( mixed $sections ): mixed {
		$listed = is_array( $sections ) ? ( $sections['sitemaps']['sitemaps'] ?? null ) : null;
		$routes = self::has_route_sitemaps();

		if ( ! is_array( $sections ) || ! is_array( $listed ) || array() === $listed || ( ! $routes && wp_sitemaps_get_server()->sitemaps_enabled() ) ) {
			return $sections;
		}

		$sitemaps = array();

		foreach ( $listed as $url ) {
			$sitemaps[] = $url;

			foreach ( PluginOutput::in_other_live_editions( (string) $url ) as $other ) {
				$sitemaps[] = esc_url( $other );
			}
		}

		if ( $routes ) {
			$sitemaps[] = esc_url( wp_sitemaps_get_server()->index->get_index_url() );
		}

		$sections['sitemaps']['sitemaps'] = array_values( array_unique( $sitemaps ) );

		return $sections;
	}

	/**
	 * Robots: `noindex` on the pages SiteChorus keeps out of search engines;
	 * in a sitemap, on a front page or posts page shown in place of the
	 * edition's own (the sitemap asks for those by ID), so it is not listed.
	 *
	 * @param mixed $meta Robots directives.
	 * @param mixed $args The object asked about, or null for the current page.
	 * @return mixed
	 */
	public static function robots( mixed $meta, mixed $args = null ): mixed {
		if ( ! is_array( $meta ) || PluginOutput::is_asking() || ! RequestContext::is_front() ) {
			return $meta;
		}

		if ( null === $args ) {
			if ( PluginOutput::asks_noindex() ) {
				$meta['noindex'] = 'noindex';
			}

			return $meta;
		}

		if ( self::$sitemap && is_array( $args ) && empty( $args['tax'] ) && empty( $args['pta'] ) && empty( $args['uid'] ) && ! self::sitemap_lists( (int) ( $args['id'] ?? 0 ) ) ) {
			$meta['noindex'] = 'noindex';
		}

		return $meta;
	}

	/**
	 * Whether the edition's sitemap lists the front page, the posts page or
	 * the home listing posts (ID 0) the plugin adds by ID. Other posts come
	 * from the edition's query.
	 *
	 * @param int $post_id Post ID, 0 for the home.
	 * @return bool
	 */
	private static function sitemap_lists( int $post_id ): bool {
		if ( 0 === $post_id ) {
			return PluginOutput::lists_page( EditionUrls::current()->home( CurrentRequest::edition() ) );
		}

		if ( ! in_array( $post_id, array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ), true ) ) {
			return true;
		}

		$post = get_post( $post_id );

		return $post instanceof WP_Post && PluginOutput::lists_post( $post );
	}

	/**
	 * Its custom social images (a post's, a term's, the homepage's): an
	 * image with a version in the request edition gets the version's
	 * address, matching the size it already read through the image's ID.
	 *
	 * @param mixed $details Image details, each with `url` and `id`.
	 * @return mixed
	 */
	public static function custom_image_details( mixed $details ): mixed {
		if ( ! is_array( $details ) ) {
			return $details;
		}

		foreach ( $details as $index => $image ) {
			if ( ! is_array( $image ) || ! is_numeric( $image['id'] ?? null ) || null === MediaVersionHooks::version( (int) $image['id'] ) ) {
				continue;
			}

			$url = wp_get_attachment_url( (int) $image['id'] );

			if ( is_string( $url ) && '' !== $url ) {
				$details[ $index ]['url'] = $url;
			}
		}

		return $details;
	}

	/**
	 * Its head tags: no canonical on pages SiteChorus keeps out of search
	 * engines; on a page the site serves from its own rewrite rules, the
	 * address it gives; the edition's `og:locale` with an
	 * `og:locale:alternate` per indexable version in another edition.
	 *
	 * @param mixed $tags Render data by tag ID.
	 * @return mixed
	 */
	public static function render_data( mixed $tags ): mixed {
		if ( ! is_array( $tags ) || ! RequestContext::is_front() ) {
			return $tags;
		}

		$route = PluginOutput::route();

		if ( null !== $route ) {
			$tags = self::route_tags( $tags, $route->canonical(), (string) $route->address );
		} elseif ( PluginOutput::asks_noindex() ) {
			unset( $tags['canonical'] );
		} else {
			$tags = self::listed_tags( $tags );
		}

		$locales = PluginOutput::open_graph_locales();

		if ( array() === $locales || ! isset( $tags['og:locale'] ) || ! is_array( $tags['og:locale'] ) ) {
			return $tags;
		}

		$tagged = array();

		foreach ( $tags as $id => $tag ) {
			if ( 'og:locale' !== $id ) {
				$tagged[ $id ] = $tag;
				continue;
			}

			$tag['attributes']['content'] = $locales[0];
			$tagged[ $id ]                = $tag;

			foreach ( array_slice( $locales, 1 ) as $locale ) {
				$tagged[ 'og:locale:alternate:' . $locale ] = array(
					'attributes' => array(
						'property' => 'og:locale:alternate',
						'content'  => $locale,
					),
				);
			}
		}

		return $tagged;
	}

	/**
	 * The head tags of a page the site serves from its own rewrite rules,
	 * with the page's address as the canonical address and, where the plugin
	 * prints Open Graph tags, as `og:url`. The plugin has neither for such a
	 * page when the site's front page is a page: WordPress takes the request
	 * for a listing of posts that has no address there.
	 *
	 * @param array<mixed> $tags      Render data by tag ID.
	 * @param string|null  $canonical Canonical address, null on a page kept out of search engines.
	 * @param string       $address   The page's address.
	 * @return array<mixed>
	 */
	private static function route_tags( array $tags, ?string $canonical, string $address ): array {
		$open_graph = array_filter( array_keys( $tags ), static fn ( int|string $id ): bool => str_starts_with( (string) $id, 'og:' ) );

		if ( array() !== $open_graph ) {
			$tags['og:url'] = array(
				'attributes' => array(
					'property' => 'og:url',
					'content'  => $address,
				),
			);
		}

		if ( null === $canonical ) {
			unset( $tags['canonical'] );

			return $tags;
		}

		$tags['canonical'] = array(
			'tag'        => 'link',
			'attributes' => array(
				'rel'  => 'canonical',
				'href' => $canonical,
			),
		);

		return $tags;
	}

	/**
	 * The head tags with the canonical address and `og:url` where search
	 * engines list the page: on content that is not translated, in the main
	 * language (`PluginOutput::listed_address()`).
	 *
	 * @param array<mixed> $tags Render data by tag ID.
	 * @return array<mixed>
	 */
	private static function listed_tags( array $tags ): array {
		foreach ( array(
			'canonical' => 'href',
			'og:url'    => 'content',
		) as $id => $name ) {
			if ( is_array( $tags[ $id ] ?? null ) && isset( $tags[ $id ]['attributes'][ $name ] ) ) {
				$tags[ $id ]['attributes'][ $name ] = PluginOutput::listed_address( $tags[ $id ]['attributes'][ $name ] );
			}
		}

		return $tags;
	}

	/**
	 * The schema's `inLanguage`: the request edition's language. The page's
	 * own entity, named by its address, gets the address the site gives on a
	 * page it serves from its own rewrite rules, and the main language's on
	 * content that is not translated.
	 *
	 * @param mixed $graph Graph entities.
	 * @return mixed
	 */
	public static function schema( mixed $graph ): mixed {
		if ( ! is_array( $graph ) || ! RequestContext::is_front() ) {
			return $graph;
		}

		$address = PluginOutput::route()?->address;

		foreach ( $graph as $index => $entity ) {
			if ( ! is_array( $entity ) ) {
				continue;
			}

			if ( array_key_exists( 'inLanguage', $entity ) ) {
				$entity['inLanguage'] = PluginOutput::language();
			}

			if ( isset( $entity['@id'], $entity['url'] ) && $entity['@id'] === $entity['url'] ) {
				$named = $address ?? PluginOutput::listed_address( $entity['url'] );

				if ( $named !== $entity['url'] && is_array( $entity['potentialAction'] ?? null ) && isset( $entity['potentialAction']['target'] ) ) {
					$entity['potentialAction']['target'] = $named;
				}

				$entity['@id'] = $named;
				$entity['url'] = $named;
			}

			$graph[ $index ] = $entity;
		}//end foreach

		return $graph;
	}

	/**
	 * Whether its settings keep a post out of search engines.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function excludes_post( int $post_id ): bool {
		return self::generated_noindex( array( 'id' => $post_id ) );
	}

	/**
	 * Whether its settings keep a term's archive out of search engines. Its
	 * rule against empty archives stands back while it is asked: SiteChorus
	 * answers that first (`Seo\Indexability`), and WordPress's count knows
	 * nothing of the market pages an archive lists.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public function excludes_term( int $term_id ): bool {
		$term = get_term( $term_id );

		if ( ! $term instanceof WP_Term ) {
			return false;
		}

		add_filter( 'the_seo_framework_enable_noindex_no_posts', '__return_false', 20, 0 );

		try {
			return self::generated_noindex(
				array(
					'id'  => $term_id,
					'tax' => $term->taxonomy,
				)
			);
		} finally {
			remove_filter( 'the_seo_framework_enable_noindex_no_posts', '__return_false', 20 );
		}
	}

	/**
	 * Whether its settings keep the page out of search engines (such as its
	 * `noindex` for date archives).
	 *
	 * @param WP_Query $query The page's main query.
	 * @return bool
	 */
	public function excludes_page( WP_Query $query ): bool {
		return self::generated_noindex( null );
	}

	/**
	 * Its own `noindex` answer.
	 *
	 * @param array<string,mixed>|null $args The object, or null for the current page.
	 * @return bool
	 */
	private static function generated_noindex( ?array $args ): bool {
		return PluginOutput::asking(
			static fn (): bool => 'noindex' === ( tsf()->robots()->get_generated_meta( $args, array( 'noindex' ), 0b001 )['noindex'] ?? false )
		);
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
		return (bool) tsf()->data()->plugin()->get_option( 'og_tags' );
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
		return array_values( self::POST_FIELDS );
	}

	/**
	 * A post's text fields.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,string>
	 */
	public function read_post( int $post_id ): array {
		return Api::post_meta( $post_id, self::POST_FIELDS );
	}

	/**
	 * Write a post's text fields through its API.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string,string> $values  Texts by name.
	 */
	public function write_post( int $post_id, array $values ): void {
		$meta = tsf()->data()->plugin()->post()->get_meta( $post_id );

		foreach ( $values as $name => $value ) {
			if ( isset( self::POST_FIELDS[ $name ] ) ) {
				$meta[ self::POST_FIELDS[ $name ] ] = $value;
			}
		}

		tsf()->data()->plugin()->post()->save_meta( $post_id, $meta );
	}

	/**
	 * A term's text fields.
	 *
	 * @param WP_Term $term Term.
	 * @return array<string,string>
	 */
	public function read_term( WP_Term $term ): array {
		$settings = get_term_meta( (int) $term->term_id, self::TERM_META, true );
		$found    = array();

		foreach ( self::TERM_FIELDS as $name => $key ) {
			$value = is_array( $settings ) ? ( $settings[ $key ] ?? '' ) : '';

			if ( is_string( $value ) && '' !== $value ) {
				$found[ $name ] = $value;
			}
		}

		return $found;
	}

	/**
	 * Write a term's text fields through its API.
	 *
	 * @param WP_Term              $term   Term.
	 * @param array<string,string> $values Texts by name.
	 */
	public function write_term( WP_Term $term, array $values ): void {
		$this->save_term( (int) $term->term_id, $values, array() );
	}

	/**
	 * Save term settings: text fields by name, other settings by key.
	 *
	 * @param int                  $term_id  Term ID.
	 * @param array<string,string> $values   Texts by name.
	 * @param array<string,mixed>  $settings Other settings by key.
	 */
	private function save_term( int $term_id, array $values, array $settings ): void {
		$meta = tsf()->data()->plugin()->term()->get_meta( $term_id );

		foreach ( $values as $name => $value ) {
			if ( isset( self::TERM_FIELDS[ $name ] ) ) {
				$meta[ self::TERM_FIELDS[ $name ] ] = $value;
			}
		}

		tsf()->data()->plugin()->term()->save_meta( $term_id, array_merge( $meta, $settings ) );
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
		$stored   = get_term_meta( (int) $source->term_id, self::TERM_META, true );
		$settings = array();

		foreach ( self::TERM_COPY_RULES['copied'] as $key ) {
			if ( is_array( $stored ) && array_key_exists( $key, $stored ) ) {
				$settings[ $key ] = $stored[ $key ];
			}
		}

		$this->save_term( (int) $copy->term_id, $texts, $settings );
	}

	/**
	 * The custom canonical address of a post (`_genesis_canonical_uri`) or
	 * a term (`canonical` of its settings).
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function canonical( WP_Post|WP_Term $item ): string {
		return self::stored_address( $item, '_genesis_canonical_uri', 'canonical' );
	}

	/**
	 * The redirect of a post (`redirect`) or a term (`redirect` of its settings).
	 *
	 * @param WP_Post|WP_Term $item Post or term.
	 * @return string
	 */
	public function redirect( WP_Post|WP_Term $item ): string {
		return self::stored_address( $item, 'redirect', 'redirect' );
	}

	/**
	 * Where posts keep what affects their language links.
	 *
	 * @return array{canonical:string,redirect:string,noindex:string}
	 */
	public function language_link_keys(): array {
		return array(
			'canonical' => '_genesis_canonical_uri',
			'redirect'  => 'redirect',
			'noindex'   => '_genesis_noindex',
		);
	}

	/**
	 * An address stored with a post or among a term's settings.
	 *
	 * @param WP_Post|WP_Term $item     Post or term.
	 * @param string          $post_key Post meta key.
	 * @param string          $term_key Key of the term settings.
	 * @return string
	 */
	private static function stored_address( WP_Post|WP_Term $item, string $post_key, string $term_key ): string {
		if ( $item instanceof WP_Post ) {
			$value = get_post_meta( (int) $item->ID, $post_key, true );
		} else {
			$settings = get_term_meta( (int) $item->term_id, self::TERM_META, true );
			$value    = is_array( $settings ) ? ( $settings[ $term_key ] ?? '' ) : '';
		}

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * It has no template variables.
	 *
	 * @return string|null
	 */
	public function variables(): ?string {
		return null;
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
				'label' => __( 'Homepage title (The SEO Framework)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_title_tagline',
				'label' => __( 'Homepage title tagline (The SEO Framework)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_description',
				'label' => __( 'Homepage description (The SEO Framework)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_og_title',
				'label' => __( 'Homepage social title (The SEO Framework)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_og_description',
				'label' => __( 'Homepage social description (The SEO Framework)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_twitter_title',
				'label' => __( 'Homepage X title (The SEO Framework)', 'sitechorus' ),
			),
			array(
				'key'   => self::OPTION . '/homepage_twitter_description',
				'label' => __( 'Homepage X description (The SEO Framework)', 'sitechorus' ),
			),
		);
	}
}
