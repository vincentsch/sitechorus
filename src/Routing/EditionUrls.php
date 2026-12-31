<?php
/**
 * Addresses of editions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Routing;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionsStore;
use WP_Post;
use WP_Term;

/**
 * Turns a site address into the same address in an edition, and back.
 *
 * - `root`: the site's own address, unchanged.
 * - `prefix`: the prefix after the home path (`/de/...`). With plain
 *   permalinks, where prefixes cannot work, the `edition` URL argument
 *   instead; the main edition needs none.
 * - `domain`: the edition's domain instead of the site's host, with the same
 *   path. Relative addresses stay as they are, because a browser resolves them
 *   against the domain it is on.
 *
 * Addresses outside the site (other hosts, the admin under another path)
 * are never changed. Immutable; `current()` keeps one instance per request
 * while the editions, the home address and the permalink structure stay the same.
 */
final class EditionUrls {

	/**
	 * URL argument that carries the edition with plain permalinks.
	 */
	public const ARG = 'edition';

	/**
	 * Home address without a trailing slash, as stored.
	 *
	 * @var string
	 */
	private string $home;

	/**
	 * Home address without scheme and trailing slash: `//host/path`.
	 *
	 * @var string
	 */
	private string $home_authority;

	/**
	 * Home path without a trailing slash, empty at the domain root.
	 *
	 * @var string
	 */
	private string $home_path;

	/**
	 * An edition at the site's own address, built on first use.
	 *
	 * @var Edition|null
	 */
	private ?Edition $root_stand_in = null;

	/**
	 * Per-request instance.
	 *
	 * @var self|null
	 */
	private static ?self $current = null;

	/**
	 * What the per-request instance was built from.
	 *
	 * @var string
	 */
	private static string $current_key = '';

	/**
	 * Create the address helper.
	 *
	 * @param EditionsDocument $document Editions.
	 * @param string           $home     The site's home address, as stored.
	 * @param bool             $pretty   Whether the site uses pretty permalinks.
	 */
	public function __construct( private readonly EditionsDocument $document, string $home, private readonly bool $pretty ) {
		$this->home           = rtrim( $home, '/' );
		$this->home_authority = rtrim( self::split( $this->home )[1], '/' );
		$this->home_path      = rtrim( self::path_of( $this->home ), '/' );
	}

	/**
	 * The instance for the site's current editions and settings.
	 *
	 * @return self
	 */
	public static function current(): self {
		$raw       = get_option( EditionsStore::OPTION, '' );
		$home      = (string) get_option( 'home' );
		$structure = (string) get_option( 'permalink_structure' );
		$key       = ( is_string( $raw ) ? $raw : '' ) . "\0" . $home . "\0" . $structure;

		if ( null === self::$current || $key !== self::$current_key ) {
			self::$current     = new self( ( new EditionRegistry() )->document(), $home, self::is_pretty_structure( $structure ) );
			self::$current_key = $key;
		}

		return self::$current;
	}

	/**
	 * Whether a permalink structure gives readable addresses that a prefix can
	 * go in front of. Plain permalinks and `/index.php/...` structures do not.
	 *
	 * @param string $structure Permalink structure.
	 * @return bool
	 */
	public static function is_pretty_structure( string $structure ): bool {
		return '' !== $structure && 1 !== preg_match( '#^/*index\.php#', $structure );
	}

	/**
	 * The editions.
	 *
	 * @return EditionsDocument
	 */
	public function document(): EditionsDocument {
		return $this->document;
	}

	/**
	 * Whether editions can use prefixes.
	 *
	 * @return bool
	 */
	public function is_pretty(): bool {
		return $this->pretty;
	}

	/**
	 * The home address as stored, without a trailing slash.
	 *
	 * @return string
	 */
	public function site_home(): string {
		return $this->home;
	}

	/**
	 * An edition, or the main edition when the ID is unknown.
	 *
	 * @param string $id Edition ID.
	 * @return Edition
	 */
	public function edition( string $id ): Edition {
		return $this->document->find( $id ) ?? $this->document->main();
	}

	/**
	 * Whether an edition is served at the site's own address, so its links
	 * carry no prefix, domain or argument.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	public function is_at_site_address( Edition $edition ): bool {
		if ( $edition->address->is_root() ) {
			return true;
		}

		return ! $this->pretty && EditionAddress::PREFIX === $edition->address->mode && $this->document->is_main( $edition->id );
	}

	/**
	 * An edition's home address.
	 *
	 * @param Edition $edition Edition.
	 * @param string  $path    Path after the home address.
	 * @return string
	 */
	public function home( Edition $edition, string $path = '/' ): string {
		return $this->localize( $this->home . '/' . ltrim( $path, '/' ), $edition );
	}

	/**
	 * The same address in an edition. Addresses outside the site stay as they are.
	 *
	 * @param string  $url     Address.
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public function localize( string $url, Edition $edition ): string {
		$parts = $this->parts( $url );

		if ( null === $parts ) {
			return $url;
		}

		list( $scheme, $absolute, $rest ) = $parts;

		$rest = self::without_arg( $rest );

		switch ( $edition->address->mode ) {
			case EditionAddress::DOMAIN:
				return $absolute ? $scheme . '//' . $edition->address->domain . $this->home_path . $rest : $this->home_path . $rest;

			case EditionAddress::PREFIX:
				if ( ! $this->pretty ) {
					$base = $absolute ? $scheme . $this->home_authority : $this->home_path;

					return $this->document->is_main( $edition->id ) ? $base . $rest : self::with_arg( $base . $rest, $edition->id );
				}

				return ( $absolute ? $scheme . $this->home_authority : $this->home_path ) . '/' . $edition->address->prefix . $rest;

			default:
				return ( $absolute ? $scheme . $this->home_authority : $this->home_path ) . $rest;
		}
	}

	/**
	 * A post's address in an edition, whatever the request: its own path
	 * (slug, parent path, and the edition's translated bases) under the
	 * edition's prefix or domain. A market page's market address comes from
	 * here wherever SiteChorus names it (hreflang, sitemaps, the content
	 * list), never from the request's context.
	 *
	 * @param WP_Post $post    Post.
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public function post_in( WP_Post $post, Edition $edition ): string {
		return Links::made_in( $edition, static fn (): string => (string) get_permalink( $post ) );
	}

	/**
	 * A term archive's address in an edition, whatever the request: its own
	 * path (slug, its parents' where the permalinks carry them, and the
	 * edition's translated base) under the edition's prefix or domain, as
	 * `post_in()` builds a post's. Empty when the term has no address.
	 *
	 * @param WP_Term $term    Term.
	 * @param Edition $edition Edition.
	 * @return string
	 */
	public function term_in( WP_Term $term, Edition $edition ): string {
		return Links::term_made_in(
			$edition,
			static function () use ( $term ): string {
				$link = get_term_link( $term );

				return is_string( $link ) ? $link : '';
			}
		);
	}

	/**
	 * A post's own address, in the post's own edition (the main one for a
	 * post without an index row), whatever the request: `get_permalink()`
	 * answers the market address while a market language that shows the
	 * post is served.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public function own_post_address( WP_Post $post ): string {
		return $this->post_in( $post, $this->edition( (string) ( new ObjectEditions() )->of_post( $post ) ) );
	}

	/**
	 * A term archive's own address, in the term's own edition, whatever the
	 * request: `get_term_link()` answers the market address while a market
	 * language that shows the archive is served.
	 *
	 * @param WP_Term $term Term.
	 * @return string Empty when the term has no address.
	 */
	public function own_term_address( WP_Term $term ): string {
		return $this->term_in( $term, $this->edition( (string) ( new ObjectEditions() )->of_term( $term ) ) );
	}

	/**
	 * The site address an edition address stands for, without prefix,
	 * edition domain or argument.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public function base( string $url ): string {
		return $this->localize( $url, $this->root_stand_in() );
	}

	/**
	 * The edition whose prefix, domain or argument an address carries, or
	 * null for the site's own address and addresses outside the site.
	 *
	 * @param string $url Address.
	 * @return Edition|null
	 */
	public function edition_of( string $url ): ?Edition {
		$parts = $this->parts( $url );

		if ( null === $parts ) {
			return null;
		}

		$matched = $parts[3];

		if ( null !== $matched ) {
			return $matched;
		}

		if ( 1 === preg_match( '/(?:^|[?&;])' . self::ARG . '=([a-z0-9-]+)/', $parts[2], $found ) ) {
			return $this->document->find( $found[1] );
		}

		return null;
	}

	/**
	 * The edition an address of the site is served in, as a request for it is
	 * detected (`EditionDetector`): by its domain, its prefix or its URL
	 * argument, else the main edition. Null for addresses outside the site.
	 *
	 * @param string $url Address.
	 * @return Edition|null
	 */
	public function served_in( string $url ): ?Edition {
		$found = $this->detected( $url );

		return null === $found ? null : $this->edition( $found->edition );
	}

	/**
	 * The edition an address of the site names in a URL argument (`edition`
	 * or `lang`), where neither its domain nor its prefix names one. Without
	 * pretty permalinks, and where they go through `index.php`, every edition
	 * without a domain is named like this. Null for every other address.
	 *
	 * @param string $url Address.
	 * @return Edition|null
	 */
	public function named_in_argument( string $url ): ?Edition {
		$found = $this->detected( $url );

		return null === $found || RequestEdition::QUERY !== $found->source ? null : $this->edition( $found->edition );
	}

	/**
	 * An address without the arguments that name one of the site's editions,
	 * for adding its query string to an address made in another one. The same
	 * arguments with other values stay.
	 *
	 * @param string $url Address, or only its query string and fragment.
	 * @return string
	 */
	public function without_named_edition( string $url ): string {
		$query = self::query_of( $url );

		foreach ( EditionDetector::QUERY_ARGS as $name ) {
			if ( is_string( $query[ $name ] ?? null ) && $this->document->has( $query[ $name ] ) ) {
				$url = self::without_arg( $url, $name );
			}
		}

		return $url;
	}

	/**
	 * What request detection says about an address of the site, or null for
	 * addresses outside the site.
	 *
	 * @param string $url Address.
	 * @return RequestEdition|null
	 */
	private function detected( string $url ): ?RequestEdition {
		if ( null === $this->parts( $url ) ) {
			return null;
		}

		return EditionDetector::detect( $this->document, $this->home, (string) wp_parse_url( $url, PHP_URL_HOST ), self::path_of( $url ), self::query_of( $url ), $this->pretty, rest_get_url_prefix() );
	}

	/**
	 * The URL arguments of an address. In HTML they may be joined with an
	 * escaped `&`.
	 *
	 * @param string $url Address.
	 * @return array<mixed>
	 */
	private static function query_of( string $url ): array {
		$query = array();
		$parts = explode( '?', explode( '#', str_replace( array( '&amp;', '&#038;' ), '&', $url ), 2 )[0], 2 );

		wp_parse_str( $parts[1] ?? '', $query );

		return $query;
	}

	/**
	 * A site address split where its edition's home address ends: what comes
	 * before the path (scheme, host, home path and prefix, up to and including
	 * the slash), the path after it, the query string and fragment, and the
	 * edition whose prefix or domain the address carries (null for the site's
	 * own address). Null for addresses outside the site.
	 *
	 * @param string $url Address.
	 * @return array{head:string,path:string,tail:string,edition:?Edition}|null
	 */
	public function split_at_home( string $url ): ?array {
		$parts = $this->parts( $url );

		if ( null === $parts ) {
			return null;
		}

		$rest  = $parts[2];
		$head  = substr( $url, 0, strlen( $url ) - strlen( $rest ) );
		$cut   = strcspn( $rest, '?#' );
		$path  = substr( $rest, 0, $cut );
		$slash = str_starts_with( $path, '/' );

		return array(
			'head'    => $head . ( $slash ? '/' : '' ),
			'path'    => $slash ? substr( $path, 1 ) : $path,
			'tail'    => substr( $rest, $cut ),
			'edition' => $parts[3],
		);
	}

	/**
	 * Path of an address, without host and query string.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function path_of( string $url ): string {
		list( , $rest ) = self::split( $url );

		if ( str_starts_with( $rest, '//' ) ) {
			$slash = strpos( $rest, '/', 2 );
			$rest  = false === $slash ? '' : substr( $rest, $slash );
		}

		return explode( '?', explode( '#', $rest, 2 )[0], 2 )[0];
	}

	/**
	 * Remove the edition argument from an address.
	 *
	 * @param string $url  Address.
	 * @param string $name Name of the argument.
	 * @return string
	 */
	public static function without_arg( string $url, string $name = self::ARG ): string {
		list( $before_fragment, $fragment ) = array_pad( explode( '#', $url, 2 ), 2, null );
		list( $path, $query )               = array_pad( explode( '?', (string) $before_fragment, 2 ), 2, null );

		if ( null === $query || ! str_contains( $query, $name . '=' ) ) {
			return $url;
		}

		// A `?` right after the value comes from code that appended its own
		// arguments to a home address that already carried the edition, such
		// as WordPress's author links with plain permalinks.
		$query = (string) preg_replace_callback(
			'/(^|&(?:amp;|#038;)?)' . preg_quote( $name, '/' ) . '=[^&?]*(\?)?/',
			static fn ( array $found ): string => isset( $found[2] ) ? $found[1] : '',
			$query
		);
		$query = (string) preg_replace( '/^&(?:amp;|#038;)?/', '', $query );

		return $path . ( '' === $query ? '' : '?' . $query ) . ( null === $fragment ? '' : '#' . $fragment );
	}

	/**
	 * Add the edition argument to an address.
	 *
	 * @param string $url        Address without the argument.
	 * @param string $edition_id Edition ID.
	 * @return string
	 */
	public static function with_arg( string $url, string $edition_id ): string {
		list( $before_fragment, $fragment ) = array_pad( explode( '#', $url, 2 ), 2, null );
		list( $path, $query )               = array_pad( explode( '?', (string) $before_fragment, 2 ), 2, null );

		$query = null === $query || '' === $query ? '' : $query . '&';

		return $path . '?' . $query . self::ARG . '=' . $edition_id . ( null === $fragment ? '' : '#' . $fragment );
	}

	/**
	 * Split an address into its scheme (`https:`, or empty) and the rest.
	 *
	 * @param string $url Address.
	 * @return array{0:string,1:string}
	 */
	private static function split( string $url ): array {
		if ( 1 === preg_match( '#^([a-z][a-z0-9+.-]*:)(//.*)$#is', $url, $matches ) ) {
			return array( $matches[1], $matches[2] );
		}

		return array( '', $url );
	}

	/**
	 * Split a site address into scheme, whether it is absolute, the part after
	 * the (edition) home address, and the edition whose address matched.
	 *
	 * @param string $url Address.
	 * @return array{0:string,1:bool,2:string,3:?Edition}|null Null for addresses outside the site.
	 */
	private function parts( string $url ): ?array {
		list( $scheme, $rest ) = self::split( $url );

		if ( str_starts_with( $rest, '//' ) ) {
			foreach ( $this->document->all() as $edition ) {
				$base = match ( true ) {
					EditionAddress::DOMAIN === $edition->address->mode => '//' . $edition->address->domain . $this->home_path,
					EditionAddress::PREFIX === $edition->address->mode && $this->pretty => $this->home_authority . '/' . $edition->address->prefix,
					default => null,
				};

				$after = null === $base ? null : self::after( $rest, $base );

				if ( null !== $after ) {
					return array( $scheme, true, $after, $edition );
				}
			}

			$after = self::after( $rest, $this->home_authority );

			return null === $after ? null : array( $scheme, true, $after, null );
		}

		if ( ! str_starts_with( $rest, '/' ) ) {
			return null;
		}

		if ( $this->pretty ) {
			foreach ( $this->document->all() as $edition ) {
				if ( EditionAddress::PREFIX === $edition->address->mode ) {
					$after = self::after( $rest, $this->home_path . '/' . $edition->address->prefix );

					if ( null !== $after ) {
						return array( '', false, $after, $edition );
					}
				}
			}
		}

		$after = '' === $this->home_path ? $rest : self::after( $rest, $this->home_path );

		return null === $after ? null : array( '', false, $after, null );
	}

	/**
	 * The part of an address after a base, when the address starts with it
	 * and continues with a path, query, fragment or nothing.
	 *
	 * @param string $url  Address without scheme.
	 * @param string $base Base without trailing slash.
	 * @return string|null
	 */
	private static function after( string $url, string $base ): ?string {
		if ( 0 !== strncasecmp( $url, $base, strlen( $base ) ) ) {
			return null;
		}

		$after = substr( $url, strlen( $base ) );

		if ( '' !== $after && ! in_array( $after[0], array( '/', '?', '#' ), true ) ) {
			return null;
		}

		return $after;
	}

	/**
	 * An edition at the site's own address, used to strip edition marks.
	 *
	 * @return Edition
	 */
	private function root_stand_in(): Edition {
		$this->root_stand_in ??= $this->document->main()->with( array( 'address' => EditionAddress::root() ) );

		return $this->root_stand_in;
	}
}
