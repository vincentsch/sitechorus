<?php
/**
 * The pages a site serves from its own rewrite rules.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use DateTimeImmutable;
use DateTimeZone;
use SiteChorus\Editions\Edition;
use Throwable;
use WeakMap;
use WP;
use WP_Hook;
use WP_Query;
use WP_Sitemaps;

/**
 * A product catalog, a product finder or a brand page is often no post: the
 * site serves it from rewrite rules of its own, so only the site knows
 * where such a page is in another language. Through the filter
 * `sitechorus_own_routes` it adds one entry per kind of route, keyed by a
 * short name such as `catalog`, with three callbacks:
 *
 * - `versions( WP $wp ): ?array`: null when the request is none of the
 *   kind's pages, else the page's absolute address in each language it
 *   exists in, by language ID, its own language included;
 * - `count( string $edition ): int`: how many pages the language's sitemap
 *   lists;
 * - `entries( string $edition, int $offset, int $limit ): array`: those
 *   pages, each `{ url, lastmod?, versions? }`.
 *
 * WordPress takes a request that sets only the site's own query variables
 * for its home page, and a route may be served through a page that carries
 * its template, so nothing else tells such a page apart: `page()` asks the
 * kinds. What they answer is checked here (addresses of the site, each in
 * the language it is given for), and a callback that fails or answers
 * something else leaves the page, or the sitemap, as without the filter. On
 * a site that adds no filter nothing is asked.
 *
 * The filter runs once per request and site of a network (`kinds()`), also
 * while code switches languages, and again when its callbacks change. WordPress sets its sitemaps up once per
 * request, during `init`; whether they list the site's own routes is decided
 * then (`in_sitemaps()`), and kinds added later get a notice.
 *
 * `Seo\Alternates` makes a page of type `route` of the answer, and
 * `Seo\Integrations\RouteSitemaps` the sitemaps.
 *
 * @phpstan-type Kind array{versions:callable,count:callable,entries:callable}
 * @phpstan-type RouteEntry array{url:string,lastmod:string|null,versions:array<string,string>}
 */
final class OwnRoutes {

	/**
	 * The filter a site adds its kinds of routes to.
	 */
	public const FILTER = 'sitechorus_own_routes';

	/**
	 * The callbacks every kind has.
	 */
	private const CALLBACKS = array( 'versions', 'count', 'entries' );

	/**
	 * Main query the kinds were asked about last.
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $query = null;

	/**
	 * What they answered for it.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $answer = null;

	/**
	 * Whether the kinds are being asked right now.
	 *
	 * @var bool
	 */
	private static bool $asking = false;

	/**
	 * The kinds the filter answered, by site of a network, with the filter's
	 * callbacks they came from.
	 *
	 * @var array<int,array{callbacks:string,kinds:array<string,Kind>}>
	 */
	private static array $kinds = array();

	/**
	 * Whether WordPress's sitemaps list the site's own routes, decided once
	 * for the sitemaps of a request, and whether a developer was told that
	 * kinds came too late for them.
	 *
	 * @var WeakMap<WP_Sitemaps,array{listed:bool,told:bool}>|null
	 */
	private static ?WeakMap $sitemaps = null;

	/**
	 * The kinds of routes the site declares, by name, in its order. An entry
	 * without a proper name or one of its callbacks is left out. The filter
	 * runs once per request and site, and again when a callback is added to
	 * it or removed.
	 *
	 * @return array<string,Kind>
	 */
	public static function kinds(): array {
		if ( ! has_filter( self::FILTER ) ) {
			return array();
		}

		$site      = get_current_blog_id();
		$callbacks = self::callbacks();

		if ( isset( self::$kinds[ $site ] ) && self::$kinds[ $site ]['callbacks'] === $callbacks ) {
			return self::$kinds[ $site ]['kinds'];
		}

		$kinds                = self::declared();
		self::$kinds[ $site ] = array(
			'callbacks' => $callbacks,
			'kinds'     => $kinds,
		);

		if ( array() !== $kinds ) {
			self::tell_if_late();
		}

		return $kinds;
	}

	/**
	 * Whether WordPress's sitemaps list the site's own routes in this
	 * request. WordPress sets its sitemaps up once per request, during
	 * `init`: the answer is taken at the first question then, which The SEO
	 * Framework's setup asks (`Seo\Integrations\Tsf`) or SiteChorus when it
	 * adds the sitemaps' provider (`Seo\Integrations\CoreSitemaps`), and
	 * kept for those sitemaps. Kinds a site adds later are not in them, and
	 * a developer is told once.
	 *
	 * @param WP_Sitemaps|null $sitemaps WordPress's sitemaps; those of the request when null.
	 * @return bool
	 */
	public static function in_sitemaps( ?WP_Sitemaps $sitemaps = null ): bool {
		$sitemaps ??= self::request_sitemaps();

		if ( null === $sitemaps ) {
			return array() !== self::kinds();
		}

		self::$sitemaps ??= new WeakMap();

		if ( ! isset( self::$sitemaps[ $sitemaps ] ) ) {
			self::$sitemaps[ $sitemaps ] = array(
				'listed' => array() !== self::kinds(),
				'told'   => false,
			);
		} elseif ( ! self::$sitemaps[ $sitemaps ]['listed'] ) {
			// Kinds that came later are seen here too, so the notice can come.
			self::kinds();
		}

		return self::$sitemaps[ $sitemaps ]['listed'];
	}

	/**
	 * Forget the kinds, when a new request starts (`CurrentRequest::detect()`).
	 * Switching languages keeps them: a site's own functions often switch
	 * while they make addresses. The answer for the page being served stays,
	 * as it belongs to its main query, and so does what WordPress's sitemaps
	 * list: they are set up once.
	 */
	public static function forget(): void {
		self::$kinds = array();
	}

	/**
	 * The kinds the filter answers now.
	 *
	 * @return array<string,Kind>
	 */
	private static function declared(): array {
		/**
		 * Filters the pages the site serves from its own rewrite rules, such
		 * as a product catalog, so that SiteChorus links their versions in
		 * other languages and lists them in the sitemaps. Add it when your
		 * plugin loads: WordPress decides on its sitemaps during `init`.
		 *
		 * @param array<string,array{versions:callable,count:callable,entries:callable}> $routes Callbacks by the kind's name (lowercase letters, digits and `_`).
		 */
		$declared = apply_filters( 'sitechorus_own_routes', array() );
		$kinds    = array();

		foreach ( is_array( $declared ) ? $declared : array() as $name => $entry ) {
			$missing = array_filter( self::CALLBACKS, static fn ( string $callback ): bool => ! is_array( $entry ) || ! is_callable( $entry[ $callback ] ?? null ) );

			if ( 1 !== preg_match( '/^[a-z0-9_]+$/', (string) $name ) ) {
				self::misused( sprintf( 'The kind of route "%s" is left out: name it with lowercase letters, digits and _ only.', $name ) );
			} elseif ( array() !== $missing || ! is_array( $entry ) ) {
				self::misused( sprintf( 'The kind of route "%1$s" is left out: it needs a function for %2$s.', $name, implode( ', ', $missing ) ) );
			} else {
				$kinds[ (string) $name ] = array(
					'versions' => $entry['versions'],
					'count'    => $entry['count'],
					'entries'  => $entry['entries'],
				);
			}
		}

		return $kinds;
	}

	/**
	 * The filter's callbacks, as WordPress keeps them: by priority, each by
	 * its own ID, so that one added or removed is noticed.
	 *
	 * @return string
	 */
	private static function callbacks(): string {
		global $wp_filter;

		$hook = $wp_filter[ self::FILTER ] ?? null;
		$ids  = array();

		foreach ( $hook instanceof WP_Hook ? $hook->callbacks : array() as $priority => $callbacks ) {
			foreach ( array_keys( $callbacks ) as $id ) {
				$ids[] = $priority . ':' . $id;
			}
		}

		return implode( ' ', $ids );
	}

	/**
	 * WordPress's sitemaps of this request, once it set them up.
	 *
	 * @return WP_Sitemaps|null
	 */
	private static function request_sitemaps(): ?WP_Sitemaps {
		$sitemaps = $GLOBALS['wp_sitemaps'] ?? null;

		return $sitemaps instanceof WP_Sitemaps ? $sitemaps : null;
	}

	/**
	 * Tell a developer once when kinds came after WordPress set up this
	 * request's sitemaps without them. Nothing else changes: the sitemaps
	 * leave them out in this request.
	 */
	private static function tell_if_late(): void {
		$sitemaps = self::request_sitemaps();

		if ( null === $sitemaps || null === self::$sitemaps || ! isset( self::$sitemaps[ $sitemaps ] ) ) {
			return;
		}

		$decided = self::$sitemaps[ $sitemaps ];

		if ( $decided['listed'] || $decided['told'] ) {
			return;
		}

		self::$sitemaps[ $sitemaps ] = array(
			'listed' => false,
			'told'   => true,
		);

		self::misused( 'Kinds of routes were added after WordPress set up its sitemaps during init, so its sitemaps leave them out in this request. Add the filter when your plugin loads.' );
	}

	/**
	 * The addresses of the page being served, by language ID, when it is one
	 * of the site's own routes; null for every other page. The kinds are
	 * asked once per page, one after the other until one answers with the
	 * page's own address in the language the request was made in.
	 *
	 * @param WP_Query $query The page's main query, after it ran.
	 * @return array<string,string>|null
	 */
	public static function page( WP_Query $query ): ?array {
		global $wp;

		if ( self::$asking || ! $wp instanceof WP || ! has_filter( self::FILTER ) || ! self::may_be_route( $query ) ) {
			return null;
		}

		if ( self::$query === $query ) {
			return self::$answer;
		}

		$answer       = null;
		self::$asking = true;

		try {
			foreach ( self::kinds() as $name => $kind ) {
				// A name of digits only is a number as an array key.
				$answer = self::checked( (string) $name, self::ask( (string) $name, 'versions', $kind['versions'], array( $wp ) ) );

				if ( null !== $answer ) {
					break;
				}
			}
		} finally {
			self::$asking = false;
		}

		self::$query  = $query;
		self::$answer = $answer;

		return $answer;
	}

	/**
	 * How many pages of a kind a language's sitemap lists.
	 *
	 * @param string  $name    The kind's name.
	 * @param Edition $edition Language.
	 * @return int 0 for an unknown kind.
	 */
	public static function count( string $name, Edition $edition ): int {
		$kind  = self::kinds()[ $name ] ?? null;
		$count = null === $kind ? 0 : self::ask( $name, 'count', $kind['count'], array( $edition->id ), 0 );

		if ( ! is_numeric( $count ) ) {
			self::misused( sprintf( 'The kind of route "%s" counts no pages: its function count answered no number.', $name ) );

			return 0;
		}

		return max( 0, (int) $count );
	}

	/**
	 * Some pages of a kind for a language's sitemap: those with an address of
	 * the site in that language, each with its addresses by language ID, its
	 * own included.
	 *
	 * @param string  $name    The kind's name.
	 * @param Edition $edition Language.
	 * @param int     $offset  How many to skip.
	 * @param int     $limit   How many at most.
	 * @return list<RouteEntry> Nothing for an unknown kind.
	 */
	public static function entries( string $name, Edition $edition, int $offset, int $limit ): array {
		$kind  = self::kinds()[ $name ] ?? null;
		$found = null === $kind ? array() : self::ask( $name, 'entries', $kind['entries'], array( $edition->id, $offset, $limit ), array() );

		if ( ! is_array( $found ) ) {
			self::misused( sprintf( 'The kind of route "%s" lists no pages: its function entries answered no array.', $name ) );

			return array();
		}

		$entries = array();

		foreach ( array_slice( $found, 0, $limit ) as $entry ) {
			$own = self::addresses( array( $edition->id => is_array( $entry ) ? ( $entry['url'] ?? null ) : null ) );

			if ( ! is_array( $entry ) || array() === $own ) {
				self::misused( sprintf( 'The kind of route "%1$s" lists a page without an address of this site in the language %2$s, which is left out.', $name, $edition->id ) );
				continue;
			}

			$versions  = $entry['versions'] ?? null;
			$entries[] = array(
				'url'      => $own[ $edition->id ],
				'lastmod'  => self::date( $entry['lastmod'] ?? null ),
				'versions' => $own + self::addresses( is_array( $versions ) ? $versions : array() ),
			);
		}

		return $entries;
	}

	/**
	 * Whether a main query may be of a page the site serves itself: not of a
	 * 404, a search, a feed, an embed, `robots.txt`, a favicon or a trackback.
	 *
	 * @param WP_Query $query Main query.
	 * @return bool
	 */
	private static function may_be_route( WP_Query $query ): bool {
		return ! ( $query->is_404() || $query->is_search() || $query->is_feed() || $query->is_embed() || $query->is_robots() || $query->is_favicon() || $query->is_trackback() );
	}

	/**
	 * A kind's answer for the page being served: the addresses that count,
	 * or null when it is no answer or names another page than the one asked
	 * for, so that no page gets another page's canonical address.
	 *
	 * @param string $name   The kind's name.
	 * @param mixed  $answer What its function answered.
	 * @return array<string,string>|null
	 */
	private static function checked( string $name, mixed $answer ): ?array {
		if ( null === $answer ) {
			return null;
		}

		$request   = self::request();
		$language  = self::language_of( $request );
		$addresses = self::addresses( is_array( $answer ) ? $answer : array() );
		$own       = $addresses[ $language ] ?? null;

		if ( null === $own || self::place_of( $own ) !== self::place_of( $request ) ) {
			self::misused( sprintf( 'The answer of the kind of route "%1$s" for %2$s is ignored: its address in the language %3$s must be the address of the page.', $name, $request, $language ) );

			return null;
		}

		return $addresses;
	}

	/**
	 * The addresses that count among those a site gives by language ID:
	 * absolute addresses of the site, each in the language it is given for.
	 *
	 * @param array<mixed> $given Addresses by language ID.
	 * @return array<string,string>
	 */
	private static function addresses( array $given ): array {
		$urls  = EditionUrls::current();
		$found = array();

		foreach ( $given as $id => $url ) {
			if ( is_string( $url ) && 1 === preg_match( '#^https?://#i', $url ) && $urls->served_in( $url )?->id === (string) $id ) {
				$found[ (string) $id ] = $url;
			}
		}

		return $found;
	}

	/**
	 * The address of the request being served, without its scheme.
	 *
	 * @return string
	 */
	private static function request(): string {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		return '//' . $host . '/' . ltrim( $uri, '/' );
	}

	/**
	 * The language a request was made in, whatever language code switched to
	 * since: the main one where the address names a hidden language the
	 * viewer may not see.
	 *
	 * @param string $request The request's address.
	 * @return string
	 */
	private static function language_of( string $request ): string {
		$urls    = EditionUrls::current();
		$main    = $urls->document()->main();
		$edition = $urls->served_in( $request ) ?? $main;

		return $edition->is_live() || RequestContext::may_serve_hidden() ? $edition->id : $main->id;
	}

	/**
	 * Host and path of an address, to compare two: in lowercase without a
	 * default port, and decoded without a slash at the end.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function place_of( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = (int) wp_parse_url( $url, PHP_URL_PORT );

		return $host . ( in_array( $port, array( 0, 80, 443 ), true ) ? '' : ':' . $port ) . untrailingslashit( rawurldecode( EditionUrls::path_of( $url ) ) );
	}

	/**
	 * When a page last changed, as sitemaps write it: a date, or a date with
	 * its time; null for anything else.
	 *
	 * @param mixed $given What the site says, in UTC unless it names a time zone.
	 * @return string|null
	 */
	private static function date( mixed $given ): ?string {
		if ( ! is_string( $given ) || '' === trim( $given ) ) {
			return null;
		}

		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $given ) ) ) {
			return trim( $given );
		}

		try {
			return ( new DateTimeImmutable( $given, new DateTimeZone( 'UTC' ) ) )->format( DATE_W3C );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Ask one of a kind's functions. One that fails answers nothing: an
	 * error in the site's own code never takes a page or a sitemap down.
	 *
	 * @param string       $name      The kind's name.
	 * @param string       $callback  Which function.
	 * @param callable     $ask       The function.
	 * @param array<mixed> $arguments Its arguments.
	 * @param mixed        $otherwise What counts when it fails.
	 * @return mixed
	 */
	private static function ask( string $name, string $callback, callable $ask, array $arguments, mixed $otherwise = null ): mixed {
		try {
			return $ask( ...$arguments );
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A broken function must not break the page; the log names it for the site owner.
			error_log( sprintf( 'SiteChorus ignored the kind of route "%1$s" registered through %2$s: its function %3$s failed (%4$s: %5$s in %6$s on line %7$d).', $name, self::FILTER, $callback, get_class( $error ), $error->getMessage(), $error->getFile(), $error->getLine() ) );

			return $otherwise;
		}
	}

	/**
	 * Tell a developer what is wrong with what the filter or a callback gave.
	 *
	 * @param string $message What is wrong.
	 */
	private static function misused( string $message ): void {
		_doing_it_wrong( esc_html( self::FILTER ), esc_html( $message ), '0.1.0' );
	}
}
