<?php
/**
 * The crawler behind tools/lab/crawl/crawl.php.
 *
 * @package SiteChorus\Tools
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line tool that runs without WordPress.

/**
 * Fetches a lab site's addresses over HTTP, without cookies and without
 * following redirects, and hands the responses to the checks.
 *
 * A check file in tools/lab/crawl/checks/ returns an array of named checks;
 * each check is a callable that takes this crawl and returns a list of
 * problems as plain sentences (an empty list when everything is right).
 * Checks read `responses()`, `links_of()`, `fetch()` and `manifest()`.
 */
final class SiteChorusLabCrawl {

	/**
	 * Most addresses fetched in one crawl.
	 */
	public const LIMIT = 600;

	/**
	 * Paths that are never crawled: the admin, logins, REST and XML-RPC.
	 */
	private const SKIPPED = '#^/(?:[a-z0-9-]+/)?(?:wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-content|wp-includes)(?:/|$|\?)#';

	/**
	 * Responses by path: status, location, cookies, content type, body.
	 *
	 * @var array<string,array{status:int,location:string,cookies:list<string>,type:string,body:string}>
	 */
	private array $responses = array();

	/**
	 * Same-site links found on each fetched path.
	 *
	 * @var array<string,list<string>>
	 */
	private array $links = array();

	/**
	 * Create the crawl.
	 *
	 * @param string              $site     Site address without a trailing slash.
	 * @param array<string,mixed> $manifest Seed manifest.
	 */
	public function __construct( private readonly string $site, private readonly array $manifest ) {
	}

	/**
	 * Crawl, then run the checks.
	 *
	 * @param array $check_files Check files.
	 * @phpstan-param list<string> $check_files
	 * @return array{site:string,responses:array<string,array{status:int,location:string}>,checks:array<string,list<string>>}
	 */
	public function run( array $check_files ): array {
		$queue = array_merge( $this->strings( $this->manifest['start'] ?? array() ), $this->strings( $this->manifest['fixtures'] ?? array() ) );
		$seen  = array();

		$fetched = 0;

		while ( array() !== $queue && $fetched < self::LIMIT ) {
			$path = (string) array_shift( $queue );

			if ( isset( $seen[ $path ] ) ) {
				continue;
			}

			$seen[ $path ] = true;
			++$fetched;
			$response = $this->fetch( $path );
			$next     = $this->links_of( $path );

			if ( '' !== $response['location'] ) {
				$target = $this->path_of( $response['location'] );

				if ( null !== $target ) {
					$next[] = $target;
				}
			}

			foreach ( $next as $link ) {
				if ( ! isset( $seen[ $link ] ) ) {
					$queue[] = $link;
				}
			}
		}//end while

		$checks = array();

		foreach ( $check_files as $file ) {
			$named = require $file;

			foreach ( is_array( $named ) ? $named : array() as $name => $check ) {
				$checks[ (string) $name ] = array_values( array_map( 'strval', (array) $check( $this ) ) );
			}
		}

		return array(
			'site'      => $this->site,
			'responses' => array_map(
				static fn ( array $response ): array => array(
					'status'   => $response['status'],
					'location' => $response['location'],
				),
				$this->responses
			),
			'checks'    => $checks,
		);
	}

	/**
	 * The seed manifest.
	 *
	 * @return array<string,mixed>
	 */
	public function manifest(): array {
		return $this->manifest;
	}

	/**
	 * The site address without a trailing slash.
	 *
	 * @return string
	 */
	public function site(): string {
		return $this->site;
	}

	/**
	 * Every response so far, by path.
	 *
	 * @return array<string,array{status:int,location:string,cookies:list<string>,type:string,body:string}>
	 */
	public function responses(): array {
		return $this->responses;
	}

	/**
	 * Fetch a path once, without cookies and without following redirects.
	 *
	 * @param string $path Path with query string.
	 * @return array{status:int,location:string,cookies:list<string>,type:string,body:string}
	 */
	public function fetch( string $path ): array {
		if ( isset( $this->responses[ $path ] ) ) {
			return $this->responses[ $path ];
		}

		$headers = array();
		$handle  = curl_init( $this->site . $path );

		curl_setopt_array(
			$handle,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$headers ): int {
					$parts = explode( ':', $line, 2 );

					if ( isset( $parts[1] ) ) {
						$headers[] = array( strtolower( trim( $parts[0] ) ), trim( $parts[1] ) );
					}

					return strlen( $line );
				},
			)
		);

		$body   = curl_exec( $handle );
		$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );

		$location = '';
		$cookies  = array();
		$type     = '';

		foreach ( $headers as list( $name, $value ) ) {
			if ( 'location' === $name ) {
				$location = $value;
			} elseif ( 'set-cookie' === $name ) {
				$cookies[] = $value;
			} elseif ( 'content-type' === $name ) {
				$type = $value;
			}
		}

		$this->responses[ $path ] = array(
			'status'   => $status,
			'location' => $location,
			'cookies'  => $cookies,
			'type'     => $type,
			'body'     => is_string( $body ) ? $body : '',
		);

		$this->links[ $path ] = $this->extract_links( $this->responses[ $path ] );

		return $this->responses[ $path ];
	}

	/**
	 * Same-site paths a fetched page or sitemap links to.
	 *
	 * @param string $path Path.
	 * @return list<string>
	 */
	public function links_of( string $path ): array {
		return $this->links[ $path ] ?? array();
	}

	/**
	 * The path (with query string) of a same-site address, or null for
	 * other sites, fragments only and addresses that are never crawled.
	 *
	 * @param string $url Address as found.
	 * @return string|null
	 */
	public function path_of( string $url ): ?string {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5 );
		$url = explode( '#', $url, 2 )[0];

		if ( '' === $url || str_starts_with( $url, 'mailto:' ) || str_starts_with( $url, 'tel:' ) || str_starts_with( $url, 'javascript:' ) ) {
			return null;
		}

		if ( str_starts_with( $url, '//' ) ) {
			$url = 'http:' . $url;
		}

		if ( 1 === preg_match( '#^https?://#i', $url ) ) {
			if ( 0 !== strncasecmp( $url, $this->site . '/', strlen( $this->site ) + 1 ) && strcasecmp( $url, $this->site ) !== 0 ) {
				return null;
			}

			$url = substr( $url, strlen( $this->site ) );
		}

		if ( ! str_starts_with( $url, '/' ) ) {
			return null;
		}

		return 1 === preg_match( self::SKIPPED, $url ) || str_contains( $url, 'replytocom=' ) ? null : $url;
	}

	/**
	 * Links of a response.
	 *
	 * @param array{status:int,location:string,cookies:list<string>,type:string,body:string} $response Response.
	 * @return list<string>
	 */
	private function extract_links( array $response ): array {
		if ( 200 !== $response['status'] ) {
			return array();
		}

		$found = array();

		if ( str_contains( $response['type'], 'xml' ) && preg_match_all( '#<loc>\s*([^<]+?)\s*</loc>#i', $response['body'], $matches ) ) {
			$found = $matches[1];
		} elseif ( str_contains( $response['type'], 'html' ) ) {
			preg_match_all( '#<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1#is', $response['body'], $anchors );
			preg_match_all( '#<link\s[^>]*?rel\s*=\s*(["\'])alternate\1[^>]*?href\s*=\s*(["\'])(.*?)\2#is', $response['body'], $alternates );
			$found = array_merge( $anchors[2], $alternates[3] );
		}

		$paths = array();

		foreach ( $found as $url ) {
			$path = $this->path_of( $url );

			if ( null !== $path ) {
				$paths[ $path ] = true;
			}
		}

		return array_keys( $paths );
	}

	/**
	 * Strings of a list.
	 *
	 * @param mixed $values Values.
	 * @return list<string>
	 */
	private function strings( mixed $values ): array {
		return array_values( array_filter( is_array( $values ) ? $values : array(), 'is_string' ) );
	}
}
