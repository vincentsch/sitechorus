<?php
/**
 * Plugin Name: SiteChorus lab HTTP log
 * Description: Lab sites only. Records every outgoing HTTP request, whether SiteChorus made it and whether it goes to the site itself, answers WordPress.org update checks with an empty response so labs stay offline and quiet, and answers IndexNow itself (202, or the status in the option sitechorus_lab_indexnow_status) so no lab ever reaches it. Only the address is written, never headers or bodies, so keys such as DeepL's (sent in the `Authorization` header) never reach the log.
 *
 * @package SiteChorus\Tools
 */

add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		$plugin = realpath( WP_PLUGIN_DIR . '/sitechorus' );
		$from   = false;

		if ( false !== $plugin ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Lab diagnostics.
				$file = isset( $frame['file'] ) ? $frame['file'] : '';
				if ( 0 === strpos( $file, $plugin . '/src/' ) || 0 === strpos( $file, $plugin . '/vendor/' ) || 0 === strpos( $file, $plugin . '/sitechorus.php' ) ) {
					$from = true;
					break;
				}
			}
		}

		// Requests to the site itself (WP-Cron, Action Scheduler's queue runner) never leave the site.
		$site_host = wp_parse_url( site_url(), PHP_URL_HOST ) . ':' . wp_parse_url( site_url(), PHP_URL_PORT );
		$url_host  = wp_parse_url( (string) $url, PHP_URL_HOST ) . ':' . wp_parse_url( (string) $url, PHP_URL_PORT );
		$indexnow  = 1 === preg_match( '#^https?://api\.indexnow\.org/#i', (string) $url );
		$entry     = array(
			'url'             => (string) $url,
			'from_sitechorus' => $from,
			'loopback'        => $site_host === $url_host,
		);

		if ( $indexnow ) {
			// What IndexNow would get, so a lab check can see the addresses.
			$sent              = json_decode( is_array( $args ) && is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
			$entry['indexnow'] = array(
				'host'        => is_array( $sent ) ? ( $sent['host'] ?? null ) : null,
				'keyLocation' => is_array( $sent ) ? ( $sent['keyLocation'] ?? null ) : null,
				'urlList'     => is_array( $sent ) ? ( $sent['urlList'] ?? null ) : null,
			);
		}

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Lab diagnostics.
			WP_CONTENT_DIR . '/sitechorus-lab-http.log',
			wp_json_encode( $entry ) . "\n",
			FILE_APPEND
		);

		if ( $indexnow ) {
			$status = (int) get_option( 'sitechorus_lab_indexnow_status', 202 );
			$status = $status >= 100 && $status <= 599 ? $status : 202;

			return array(
				'headers'  => 429 === $status ? array( 'retry-after' => '120' ) : array(),
				'body'     => '',
				'response' => array(
					'code'    => $status,
					'message' => get_status_header_desc( $status ),
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		if ( preg_match( '#^https?://([a-z0-9-]+\.)*wordpress\.org/#i', (string) $url ) ) { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A host name.
			return array(
				'headers'  => array(),
				'body'     => '{"offers":[],"plugins":[],"themes":[],"no_update":[],"translations":[],"upgrade":false,"insecure":false,"is_acceptable":true,"is_secure":true,"is_supported":true,"is_lower_than_future_minimum":false}',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		return $response;
	},
	1,
	3
);
