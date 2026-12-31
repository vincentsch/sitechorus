<?php
/**
 * Plugin Name: SiteChorus lab: a fake UnSpar
 * Description: Lab sites only. Points SiteChorus at a fake UnSpar inside the lab (`SITECHORUS_UNSPAR_URL` = this site's `/fake-unspar`), answers its calls in the WordPress process with the tests' `FakeUnSpar` (state in the lab option `sitechorus_lab_fake_unspar`), and serves a small consent page with "Connect site" and "Cancel", so the whole connection can be clicked through on a lab. Installed by `tools/lab.sh --fake-unspar` and the browser tests, with SiteChorus linked from the repository.
 *
 * Lab helpers: the option `sitechorus_lab_fake_unspar_script` takes a list
 * of scripted failures (`[{"match": "#^/api/v1/whoami$#", "with": "timeout"}]`),
 * each used up by the first call to UnSpar it matches, in whichever request
 * makes that call, and `wp eval 'sitechorus_lab_fake_unspar()->add_key();'`
 * prints a team key.
 *
 * Translation jobs: the option `sitechorus_lab_fake_unspar_speed` (JSON or an
 * array) sets how jobs run, applied on every request: `batch_seconds` (each
 * batch takes this long, in order; default 2), `batches_per_poll` (at most
 * this many more batches per read; default no limit), `stall` (jobs never
 * finish; default false) and `outage` (UnSpar's translation service is down:
 * every part that is not remembered ends `provider_unavailable`, uncharged,
 * until it is false again; default false), for example
 * `wp option update sitechorus_lab_fake_unspar_speed '{"stall": true}'`.
 * A run started with `{"outage": true}` pauses after its first request and
 * goes on at its next try once the option is deleted.
 * The same option's `body_limit` (bytes; default none) makes the fake answer
 * a longer request body with `413` and nginx's HTML page, as a web server in
 * front of UnSpar does, so a large run can be seen splitting on a lab:
 * `wp option update sitechorus_lab_fake_unspar_speed '{"body_limit": 200000}'`.
 * Segment errors: `wp eval 'sitechorus_lab_fake_unspar()->fail_segment( "/title/", "placeholder_mismatch" );'`,
 * more credits: `wp eval 'sitechorus_lab_fake_unspar()->add_credits( 25 );'`,
 * jobs that settle without a charge, as UnSpar waives one whose credits
 * expired while it ran: `wp eval 'sitechorus_lab_fake_unspar()->waive_charges( true );'`
 * (kept in the lab state until `waive_charges( false )`).
 * The purchase page an estimate links to (`/fake-unspar/credits/purchase`)
 * sells 25 credits with one click, then returns to `return_to` after three
 * seconds when it points at this lab site.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_fake_unspar_file = WP_PLUGIN_DIR . '/sitechorus/tests/Support/FakeUnSpar.php';

if ( is_readable( $sitechorus_fake_unspar_file ) ) {
	require_once $sitechorus_fake_unspar_file;

	if ( ! defined( 'SITECHORUS_UNSPAR_URL' ) ) {
		define( 'SITECHORUS_UNSPAR_URL', untrailingslashit( home_url( '/fake-unspar' ) ) );
	}

	// Whatever address SiteChorus ends up with, a lab never calls UnSpar itself.
	add_filter(
		'pre_http_request',
		static function ( $answer, $args, $url ) {
			return false === $answer && in_array( strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ), array( 'app.unspar.com' ), true )
				? new WP_Error( 'sitechorus_lab_offline', 'This lab does not call UnSpar. Its fake answers only at the address SiteChorus uses for it.' )
				: $answer;
		},
		PHP_INT_MAX,
		3
	);

	/**
	 * The lab's fake UnSpar of this request.
	 *
	 * @return \SiteChorus\Tests\Support\FakeUnSpar
	 */
	function sitechorus_lab_fake_unspar(): \SiteChorus\Tests\Support\FakeUnSpar {
		static $fake = null;

		if ( null === $fake ) {
			$fake   = new \SiteChorus\Tests\Support\FakeUnSpar( (string) SITECHORUS_UNSPAR_URL, true );
			$script = get_option( 'sitechorus_lab_fake_unspar_script', array() );
			$script = is_array( $script ) ? array_values( array_filter( $script, static fn ( $failure ): bool => is_array( $failure ) && is_string( $failure['match'] ?? null ) ) ) : array();

			foreach ( $script as $failure ) {
				$fake->fail( $failure['match'], is_int( $failure['with'] ?? null ) ? $failure['with'] : 'timeout', 1 );
			}

			// A scripted failure waits for the call to UnSpar it matches: a request
			// that reaches the lab in between without that call (WordPress's cron
			// spawn, for example) leaves it for the request it is meant for.
			if ( array() !== $script ) {
				add_action(
					'shutdown',
					static function () use ( $fake, $script ): void {
						$left = array();

						foreach ( $script as $index => $failure ) {
							if ( ( $fake->failures[ $index ]['times'] ?? 0 ) > 0 ) {
								$left[] = $failure;
							}
						}

						// A request that used none of them writes nothing, so it cannot bring back one another request used.
						if ( count( $left ) === count( $script ) ) {
							return;
						}

						if ( array() === $left ) {
							delete_option( 'sitechorus_lab_fake_unspar_script' );
						} else {
							update_option( 'sitechorus_lab_fake_unspar_script', $left, false );
						}
					}
				);
			}//end if

			// How jobs run: the option describes it completely, options left out take the lab defaults.
			$speed = get_option( 'sitechorus_lab_fake_unspar_speed', array() );
			$speed = is_string( $speed ) ? json_decode( $speed, true ) : $speed;
			$fake->script(
				( is_array( $speed ) ? $speed : array() ) + array(
					'batch_seconds'    => 2,
					'batches_per_poll' => null,
					'stall'            => false,
					'outage'           => false,
				)
			);
			$fake->limit_body( is_array( $speed ) && is_numeric( $speed['body_limit'] ?? null ) ? (int) $speed['body_limit'] : null );

			$fake->install();
		}//end if

		return $fake;
	}

	sitechorus_lab_fake_unspar();

	add_action(
		'init',
		static function (): void {
			// Pages only when SiteChorus is pointed at this lab's own fake (another
			// mu-plugin may point it elsewhere, such as at the production address).
			if ( ! str_starts_with( (string) SITECHORUS_UNSPAR_URL, untrailingslashit( home_url() ) . '/' ) ) {
				return;
			}

			$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );
			$base = (string) wp_parse_url( (string) SITECHORUS_UNSPAR_URL, PHP_URL_PATH );

			if ( ! str_starts_with( $path, $base . '/' ) ) {
				return;
			}

			sitechorus_lab_fake_unspar_page( substr( $path, strlen( $base ) ) );
			exit;
		},
		0
	);
}//end if

/**
 * A page of the fake UnSpar.
 *
 * @param string $path Path below the fake's base.
 */
function sitechorus_lab_fake_unspar_page( string $path ): void {
	$fake = sitechorus_lab_fake_unspar();

	if ( '/credits/purchase' === $path ) {
		sitechorus_lab_fake_unspar_purchase();
		return;
	}

	if ( '/mcp/oauth/authorize' !== $path ) {
		$titles = array(
			'/terms'     => 'UnSpar terms (lab)',
			'/privacy'   => 'UnSpar privacy policy (lab)',
			'/dashboard' => 'UnSpar (lab)',
		);

		sitechorus_lab_fake_unspar_html( $titles[ $path ] ?? 'Not found', '<p>This is the lab\'s fake UnSpar.</p>' );
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- A lab stand-in for UnSpar's consent page, which has its own protection.
	$params = array();

	foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'ui_locales' ) as $name ) {
		if ( isset( $_REQUEST[ $name ] ) && is_string( $_REQUEST[ $name ] ) ) {
			$params[ $name ] = sanitize_text_field( wp_unslash( $_REQUEST[ $name ] ) );
		}
	}

	$decision = isset( $_POST['decision'] ) && is_string( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification

	$problem = $fake->authorization_problem( $params );

	if ( '' !== $problem ) {
		sitechorus_lab_fake_unspar_html( 'UnSpar', '<p>This connection request is not valid (' . esc_html( $problem ) . ').</p>' );
		return;
	}

	$redirect = $params['redirect_uri'];
	$host     = (string) wp_parse_url( $redirect, PHP_URL_HOST );
	$port     = wp_parse_url( $redirect, PHP_URL_PORT );
	$host     = null === $port ? $host : $host . ':' . $port;
	$query    = http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );

	if ( '' !== $decision ) {
		$back = 'connect' === $decision ? $fake->approve( $fake->base . '/mcp/oauth/authorize?' . $query ) : $fake->deny( $fake->base . '/mcp/oauth/authorize?' . $query );

		header( 'Location: ' . $redirect . ( str_contains( $redirect, '?' ) ? '&' : '?' ) . http_build_query( $back, '', '&', PHP_QUERY_RFC3986 ), true, 302 );
		return;
	}

	$team = esc_html( (string) $fake->state['team']['name'] );
	$body = '<p><strong>' . esc_html( $host ) . '</strong> wants to connect to UnSpar.</p>'
		. '<ul><li>It may translate the site\'s content.</li><li>It may use the team\'s credits.</li></ul>'
		. '<p>Translations are charged to your team ' . $team . '.</p>'
		. '<form method="post" action="?' . esc_attr( $query ) . '">'
		. '<button type="submit" name="decision" value="connect">Connect site</button> '
		. '<button type="submit" name="decision" value="cancel">Cancel</button>'
		. '</form>'
		. '<p><a href="' . esc_url( $redirect ) . '">Back to ' . esc_html( $host ) . '</a></p>';

	sitechorus_lab_fake_unspar_html( 'Connect a site to UnSpar', $body );
}

/**
 * The purchase page an estimate links to: one pack of 25 credits, bought
 * with one click, then back to `return_to` when it points at this lab site.
 */
function sitechorus_lab_fake_unspar_purchase(): void {
	$fake = sitechorus_lab_fake_unspar();

	// phpcs:disable WordPress.Security.NonceVerification -- A lab stand-in for UnSpar's purchase page, which has its own protection.
	$params = array();

	foreach ( array( 'team', 'site', 'credits', 'return_to' ) as $name ) {
		if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
			$params[ $name ] = 'return_to' === $name ? esc_url_raw( wp_unslash( $_GET[ $name ] ) ) : sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
		}
	}

	$bought = isset( $_POST['buy'] );
	// phpcs:enable WordPress.Security.NonceVerification

	$team      = (string) $fake->state['team']['name'];
	$suggested = absint( $params['credits'] ?? 0 );
	$return_to = (string) ( $params['return_to'] ?? '' );
	$lab_host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	$back_host = strtolower( (string) wp_parse_url( $return_to, PHP_URL_HOST ) );

	// Like UnSpar, follow return_to only to the site's own host.
	$back  = '' !== $return_to && $back_host === $lab_host ? $return_to : '';
	$port  = wp_parse_url( $back, PHP_URL_PORT );
	$shown = null === $port ? $back_host : $back_host . ':' . $port;
	$link  = '' === $back ? '' : ' <a href="' . esc_url( $back ) . '">Back to ' . esc_html( $shown ) . '</a>';

	if ( $bought ) {
		$fake->add_credits( 25 );

		sitechorus_lab_fake_unspar_html(
			'Buy credits (lab)',
			'<p>Done. 25 credits are on your team ' . esc_html( $team ) . '.' . $link . '</p>',
			'' === $back ? '' : '<meta http-equiv="refresh" content="3;url=' . esc_url( $back ) . '">'
		);
		return;
	}

	$body = ( $suggested > 0 ? '<p>Your team ' . esc_html( $team ) . ' needs ' . esc_html( (string) $suggested ) . ( 1 === $suggested ? ' more credit' : ' more credits' ) . ' for this translation.</p>' : '' )
		. '<p>The lab sells one pack of 25 credits, without payment.</p>'
		. '<form method="post" action="?' . esc_attr( http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ) ) . '">'
		. '<button type="submit" name="buy" value="25">Buy 25 credits</button>'
		. '</form>'
		. ( '' === $link ? '' : '<p>' . trim( $link ) . '</p>' );

	sitechorus_lab_fake_unspar_html( 'Buy credits (lab)', $body );
}

/**
 * Print a page of the fake UnSpar.
 *
 * @param string $title Title.
 * @param string $body  Escaped body.
 * @param string $head  Escaped extra head elements.
 */
function sitechorus_lab_fake_unspar_html( string $title, string $body, string $head = '' ): void {
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' . $head . '<title>' . esc_html( $title ) . '</title></head><body><main><h1>' . esc_html( $title ) . '</h1>' . $body . '</main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The head and body are escaped where they are built.
}
