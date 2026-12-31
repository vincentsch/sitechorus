<?php
/**
 * One lab of the comparison benchmark, for its command line scripts
 * (`measure.php` and `report.php`), which run outside WordPress: reading
 * the lab, requests over HTTP with the time to first byte as curl sees it,
 * deleting the lab's transients and reading the numbers the lab's
 * measurement mu-plugin logged.
 *
 * @package SiteChorus\Tools
 */

/**
 * One lab: its address, database, manifest and facts.
 */
final class SiteChorusBenchLab {

	/**
	 * The lab's plugin key.
	 *
	 * @var string
	 */
	public string $plugin;

	/**
	 * The lab's name.
	 *
	 * @var string
	 */
	public string $name;

	/**
	 * The site's address without a trailing slash.
	 *
	 * @var string
	 */
	public string $url;

	/**
	 * The lab's database.
	 *
	 * @var string
	 */
	public string $database;

	/**
	 * The lab's WordPress directory.
	 *
	 * @var string
	 */
	public string $directory;

	/**
	 * The seed's manifest.
	 *
	 * @var array<string,mixed>
	 */
	public array $manifest;

	/**
	 * The lab's facts (`lab-facts.php`).
	 *
	 * @var array<string,mixed>
	 */
	public array $facts;

	/**
	 * The administrator's cookies, once logged in.
	 *
	 * @var string
	 */
	private string $cookies = '';

	/**
	 * How far the numbers log was read.
	 *
	 * @var int
	 */
	private int $log_offset = 0;

	/**
	 * Read a lab.
	 *
	 * @param string $plugin  Plugin key.
	 * @param string $name    Lab name.
	 * @param string $sites   The labs' directory.
	 * @param string $workdir The benchmark's working directory (with `<plugin>.facts.json`).
	 */
	public function __construct( string $plugin, string $name, string $sites, string $workdir ) {
		$env = parse_ini_file( $sites . '/' . $name . '/lab.env', false, INI_SCANNER_RAW );

		if ( ! is_array( $env ) || ! isset( $env['LAB_PORT'], $env['LAB_DB_NAME'] ) ) {
			throw new RuntimeException( "The lab {$name} has no lab.env." );
		}

		$this->plugin    = $plugin;
		$this->name      = $name;
		$this->url       = 'http://127.0.0.1:' . $env['LAB_PORT'];
		$this->database  = (string) $env['LAB_DB_NAME'];
		$this->directory = $sites . '/' . $name . '/wordpress';
		$this->manifest  = self::json( $this->directory . '/wp-content/sitechorus-bench-seed.json' );
		$this->facts     = self::json( $workdir . '/' . $plugin . '.facts.json' );
	}

	/**
	 * The plugin's name in the report.
	 *
	 * @return string
	 */
	public function label(): string {
		return SiteChorusBenchPlugins::NAMES[ $this->plugin ];
	}

	/**
	 * A JSON file as an array.
	 *
	 * @param string $file File.
	 * @return array<string,mixed>
	 */
	public static function json( string $file ): array {
		$data = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;

		if ( ! is_array( $data ) ) {
			throw new RuntimeException( "{$file} is missing or is not JSON." );
		}

		return $data;
	}

	/**
	 * Request a path once.
	 *
	 * @param string $path    Path on the site.
	 * @param bool   $admin   Whether to send the administrator's cookies.
	 * @param string $request Request ID for the measurement mu-plugin, or ''.
	 * @return array{status:int,body:string,ttfb_ms:float,location:string}
	 */
	public function get( string $path, bool $admin = false, string $request = '' ): array {
		$headers = array( 'Accept: text/html,application/xml;q=0.9,*/*;q=0.8' );

		if ( '' !== $request ) {
			$headers[] = 'X-SiteChorus-Bench: ' . $request;
		}

		if ( $admin ) {
			$headers[] = 'Cookie: ' . $this->admin_cookies();
		}

		return self::http( $this->url . $path, $headers );
	}

	/**
	 * One HTTP request with curl, without following redirects.
	 *
	 * @param string      $url     Address.
	 * @param string[]    $headers Request headers.
	 * @param string|null $post    Form body to post, or null for GET.
	 * @return array{status:int,body:string,ttfb_ms:float,location:string,cookies:list<string>}
	 */
	public static function http( string $url, array $headers = array(), ?string $post = null ): array {
		$cookies  = array();
		$location = '';
		$handle   = curl_init( $url );

		curl_setopt_array(
			$handle,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_TIMEOUT        => 120,
				CURLOPT_FORBID_REUSE   => true,
				CURLOPT_ENCODING       => '',
				CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$cookies, &$location ): int {
					if ( 1 === preg_match( '/^Set-Cookie:\s*([^;]+)/i', $line, $match ) ) {
						$cookies[] = trim( $match[1] );
					} elseif ( 1 === preg_match( '/^Location:\s*(.+)$/i', $line, $match ) ) {
						$location = trim( $match[1] );
					}

					return strlen( $line );
				},
			)
		);

		if ( null !== $post ) {
			curl_setopt( $handle, CURLOPT_POSTFIELDS, $post );
		}

		$body = curl_exec( $handle );

		if ( ! is_string( $body ) ) {
			throw new RuntimeException( "The request to {$url} failed: " . curl_error( $handle ) );
		}

		return array(
			'status'   => (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ),
			'body'     => $body,
			'ttfb_ms'  => round( (int) curl_getinfo( $handle, CURLINFO_STARTTRANSFER_TIME_T ) / 1000, 3 ),
			'location' => $location,
			'cookies'  => $cookies,
		);
	}

	/**
	 * The administrator's cookies, logging in once.
	 *
	 * @return string
	 */
	private function admin_cookies(): string {
		if ( '' !== $this->cookies ) {
			return $this->cookies;
		}

		$response = self::http(
			$this->url . '/wp-login.php',
			array( 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' ),
			http_build_query(
				array(
					'log'         => 'admin',
					'pwd'         => 'password',
					'wp-submit'   => 'Log In',
					'redirect_to' => $this->url . '/wp-admin/',
					'testcookie'  => '1',
				)
			)
		);
		$cookies  = array_values( array_filter( $response['cookies'], static fn ( string $cookie ): bool => str_starts_with( $cookie, 'wordpress_' ) && ! str_ends_with( $cookie, '=deleted' ) ) );

		if ( 302 !== $response['status'] || array() === $cookies ) {
			throw new RuntimeException( "The {$this->name} lab did not log the administrator in (answer {$response['status']})." );
		}

		$this->cookies = implode( '; ', $cookies );

		return $this->cookies;
	}

	/**
	 * Delete every transient of the lab's site (not WordPress's site-wide
	 * transients, which hold its update checks), as a cold request finds
	 * it.
	 *
	 * @param mysqli $db Connection to the database server.
	 */
	public function delete_transients( mysqli $db ): void {
		$db->query( 'DELETE FROM `' . $db->real_escape_string( $this->database ) . "`.`wp_options` WHERE option_name LIKE '\\_transient\\_%'" );
	}

	/**
	 * Start reading the numbers log from its current end.
	 */
	public function skip_log(): void {
		clearstatcache();
		$file             = $this->directory . '/wp-content/sitechorus-bench.log';
		$this->log_offset = is_file( $file ) ? (int) filesize( $file ) : 0;
	}

	/**
	 * The numbers the measurement mu-plugin logged for a request.
	 *
	 * @param string $request Request ID.
	 * @return array<string,mixed>
	 */
	public function numbers( string $request ): array {
		$file = $this->directory . '/wp-content/sitechorus-bench.log';

		for ( $attempt = 0; $attempt < 200; $attempt++ ) {
			clearstatcache();

			if ( is_file( $file ) && filesize( $file ) > $this->log_offset ) {
				$handle = fopen( $file, 'rb' );
				fseek( $handle, $this->log_offset );
				$chunk = (string) stream_get_contents( $handle );
				fclose( $handle );

				$end = strrpos( $chunk, "\n" );

				if ( false !== $end ) {
					$this->log_offset += $end + 1;

					foreach ( explode( "\n", substr( $chunk, 0, $end ) ) as $line ) {
						$entry = json_decode( $line, true );

						if ( is_array( $entry ) && ( $entry['id'] ?? '' ) === $request ) {
							return $entry;
						}
					}
				}
			}

			usleep( 10000 );
		}//end for

		throw new RuntimeException( "The {$this->name} lab logged no numbers for request {$request}." );
	}
}
