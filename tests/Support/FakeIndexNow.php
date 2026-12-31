<?php
/**
 * A fake IndexNow endpoint for tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use WP_Error;

/**
 * Answers requests to api.indexnow.org on the `pre_http_request` filter,
 * after `HttpRecorder` blocked and recorded them, with the answers a test
 * queues (202 when none waits), and keeps each request's method, headers,
 * timeout and decoded JSON body. A redirect is followed as WordPress
 * follows it, unless the request asked for none. Every other address is
 * left alone.
 */
final class FakeIndexNow {

	public const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * The requests, oldest first.
	 *
	 * @var list<array{method:string,headers:array<string,mixed>,timeout:mixed,body:mixed}>
	 */
	public array $requests = array();

	/**
	 * Answers that wait: a status, a status with headers, or a WP_Error.
	 *
	 * @var list<int|array{0:int,1:array<string,string>}|WP_Error>
	 */
	private array $answers = array();

	/**
	 * Start answering.
	 */
	public function install(): void {
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	/**
	 * Stop answering.
	 */
	public function uninstall(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
	}

	/**
	 * Queue the next answers, in order.
	 *
	 * @param int|array{0:int,1:array<string,string>}|WP_Error ...$answers Statuses, `[ status, headers ]` (lowercase names) or errors.
	 */
	public function will_answer( int|array|WP_Error ...$answers ): void {
		$this->answers = array_merge( $this->answers, array_values( $answers ) );
	}

	/**
	 * The addresses each request carried.
	 *
	 * @return list<list<string>>
	 */
	public function url_lists(): array {
		return array_map( static fn ( array $request ): array => (array) ( $request['body']['urlList'] ?? array() ), $this->requests );
	}

	/**
	 * The `pre_http_request` filter.
	 *
	 * @param mixed  $preempt Answer so far.
	 * @param mixed  $args    Request arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function answer( $preempt, $args, $url ) {
		if ( self::ENDPOINT !== (string) $url ) {
			return $preempt;
		}

		$args             = is_array( $args ) ? $args : array();
		$this->requests[] = array(
			'method'  => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
			'headers' => array_change_key_case( is_array( $args['headers'] ?? null ) ? $args['headers'] : array() ),
			'timeout' => $args['timeout'] ?? null,
			'body'    => json_decode( (string) ( $args['body'] ?? '' ), true ),
		);

		$next = array_shift( $this->answers ) ?? 202;

		if ( $next instanceof WP_Error ) {
			return $next;
		}

		$status = is_array( $next ) ? $next[0] : $next;
		$target = is_array( $next ) ? ( $next[1]['location'] ?? null ) : null;

		// WordPress follows up to five redirects unless `redirection` says otherwise; this filter runs before it would.
		if ( $status >= 300 && $status < 400 && is_string( $target ) && (int) ( $args['redirection'] ?? 5 ) > 0 ) {
			return wp_remote_request( $target, array_merge( $args, array( 'redirection' => (int) ( $args['redirection'] ?? 5 ) - 1 ) ) );
		}

		return array(
			'headers'  => is_array( $next ) ? $next[1] : array(),
			'body'     => '',
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
