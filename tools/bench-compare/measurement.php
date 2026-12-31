<?php
/**
 * Plugin Name: SiteChorus lab benchmark numbers
 * Description: Lab sites of the comparison benchmark only. For a request that carries the header X-SiteChorus-Bench (a request ID), writes the request's database queries, the statements its database connection sent, its server time and the outgoing HTTP requests it tried to wp-content/sitechorus-bench.log, keyed by that ID. The numbers are taken at the very end of the request, after WordPress flushed every output buffer, so work a plugin does in an output buffer callback counts. With SAVEQUERIES on (never while times are measured), it also writes which SiteChorus code ran each of SiteChorus's own queries. Requests without the header are left alone.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_bench_request = isset( $_SERVER['HTTP_X_SITECHORUS_BENCH'] ) ? (string) $_SERVER['HTTP_X_SITECHORUS_BENCH'] : '';

if ( 1 === preg_match( '/^[a-z0-9-]{1,100}$/', $sitechorus_bench_request ) ) {
	$GLOBALS['sitechorus_bench_http'] = array();

	// Every outgoing request the site tries, before anything answers or blocks it.
	add_filter(
		'pre_http_request',
		static function ( $response, $args, $url ) {
			$GLOBALS['sitechorus_bench_http'][] = array(
				'method' => is_array( $args ) && isset( $args['method'] ) ? (string) $args['method'] : 'GET',
				'url'    => (string) strtok( (string) $url, '?#' ),
			);

			return $response;
		},
		0,
		3
	);

	// WordPress flushes every output buffer at the start of `shutdown`
	// (wp_ob_end_flush_all, priority 1), which is where a plugin that
	// translates the page in an output buffer callback does its work. A
	// shutdown function registered by the last `shutdown` callback runs
	// after every other shutdown callback and function.
	add_action(
		'shutdown',
		static function () use ( $sitechorus_bench_request ): void {
			register_shutdown_function(
				static function () use ( $sitechorus_bench_request ): void {
					global $wpdb;

					while ( ob_get_level() > 0 ) {
						ob_end_flush();
					}

					$server_ms  = ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000;
					$queries    = isset( $wpdb ) ? (int) $wpdb->num_queries : 0;
					$statements = null;

					// Every statement the connection sent, also those sent past
					// WordPress's query counter; minus this one.
					if ( isset( $wpdb ) && $wpdb->dbh instanceof mysqli ) {
						// phpcs:disable WordPress.DB.RestrictedFunctions -- Asks the connection itself, past WordPress's query counter.
						$result = mysqli_query( $wpdb->dbh, "SHOW SESSION STATUS LIKE 'Questions'" );

						if ( $result instanceof mysqli_result ) {
							$row        = mysqli_fetch_row( $result );
							$statements = is_array( $row ) ? (int) $row[1] - 1 : null;
						}
						// phpcs:enable
					}

					$opcache = function_exists( 'opcache_get_status' ) ? opcache_get_status( false ) : false;
					$sources = isset( $wpdb ) && defined( 'SAVEQUERIES' ) && SAVEQUERIES && is_array( $wpdb->queries ) ? sitechorus_bench_sources( $wpdb->queries ) : null;

					file_put_contents(
						WP_CONTENT_DIR . '/sitechorus-bench.log',
						json_encode(
							array(
								'id'         => $sitechorus_bench_request,
								'status'     => http_response_code(),
								'queries'    => $queries,
								'statements' => $statements,
								'server_ms'  => round( $server_ms, 3 ),
								'http'       => $GLOBALS['sitechorus_bench_http'],
								'opcache'    => is_array( $opcache ) && ! empty( $opcache['opcache_enabled'] ),
								'php'        => PHP_VERSION,
								'sources'    => $sources,
							),
							JSON_UNESCAPED_SLASHES
						) . "\n",
						FILE_APPEND | LOCK_EX
					);
				}
			);
		},
		PHP_INT_MAX
	);
}//end if

/**
 * SiteChorus's own queries among a request's saved queries, grouped by the
 * WordPress hook SiteChorus answered, the SiteChorus function that hook
 * called and the SiteChorus function that ran the query.
 *
 * @param array<int,array<int,mixed>> $queries `$wpdb->queries`.
 * @return list<array{hook:string,entry:string,inner:string,count:int}>
 */
function sitechorus_bench_sources( array $queries ): array {
	$sources = array();

	foreach ( $queries as $query ) {
		$frames = explode( ', ', (string) ( $query[2] ?? '' ) );
		$own    = array_keys( array_filter( $frames, static fn ( string $frame ): bool => str_starts_with( $frame, 'SiteChorus\\' ) ) );

		if ( array() === $own ) {
			continue;
		}

		$hook = '';

		for ( $index = $own[0] - 1; $index >= 0; $index-- ) {
			if ( 1 === preg_match( "/^(?:do_action|do_action_ref_array|apply_filters|apply_filters_ref_array)\\('([^']+)'\\)$/", $frames[ $index ], $match ) ) {
				$hook = $match[1];
				break;
			}
		}

		$entry = $frames[ $own[0] ];
		$inner = $frames[ $own[ count( $own ) - 1 ] ];
		$key   = $hook . ' ' . $entry . ' ' . $inner;

		if ( ! isset( $sources[ $key ] ) ) {
			$sources[ $key ] = array(
				'hook'  => $hook,
				'entry' => $entry,
				'inner' => $inner,
				'count' => 0,
			);
		}

		++$sources[ $key ]['count'];
	}//end foreach

	return array_values( $sources );
}
