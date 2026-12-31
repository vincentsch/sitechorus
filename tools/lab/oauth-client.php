<?php
/**
 * An OAuth client acting over HTTP against a lab site, as the CLI and an
 * app with a browser would. Run by tools/oauth-e2e.sh.
 *
 * Usage: php tools/lab/oauth-client.php <site URL> <file for issued tokens>
 *
 * The person's side (logging in, approving, disconnecting, creating a
 * personal access token) goes through the real wp-admin screens with a
 * cookie login. Every token the run sees is written to the given file, so
 * the caller can check that none of them reached a log.
 *
 * @package SiteChorus\Tools
 */

declare(strict_types=1);

$site_url     = rtrim( $argv[1] ?? '', '/' );
$secrets_path = $argv[2] ?? '';

if ( '' === $site_url || '' === $secrets_path ) {
	fwrite( STDERR, "Usage: php tools/lab/oauth-client.php <site URL> <secrets file>\n" );
	exit( 1 );
}

/**
 * A small HTTP client with a cookie jar for the browser side.
 */
final class SiteChorusLabHttp {

	/**
	 * Cookie jar file.
	 *
	 * @var string
	 */
	private string $jar;

	/**
	 * Create the client.
	 */
	public function __construct() {
		$this->jar = (string) tempnam( sys_get_temp_dir(), 'sitechorus-e2e-' );
	}

	/**
	 * Remove the cookie jar.
	 */
	public function __destruct() {
		if ( is_file( $this->jar ) ) {
			unlink( $this->jar );
		}
	}

	/**
	 * Send a request.
	 *
	 * @param string               $method  Method.
	 * @param string               $url     Address.
	 * @param array<string,string> $headers Headers.
	 * @param string|null          $body    Body.
	 * @param bool                 $cookies Whether to use the browser's cookies.
	 * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
	 */
	public function request( string $method, string $url, array $headers = array(), ?string $body = null, bool $cookies = false ): array {
		$curl = curl_init( $url );
		$sent = array();

		foreach ( $headers as $name => $value ) {
			$sent[] = $name . ': ' . $value;
		}

		$received = array();
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_HTTPHEADER     => $sent,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_HEADERFUNCTION => static function ( $handle, string $line ) use ( &$received ): int {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) ) {
						$received[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}
					return strlen( $line );
				},
			)
		);

		if ( null !== $body ) {
			curl_setopt( $curl, CURLOPT_POSTFIELDS, $body );
		}

		if ( $cookies ) {
			curl_setopt( $curl, CURLOPT_COOKIEJAR, $this->jar );
			curl_setopt( $curl, CURLOPT_COOKIEFILE, $this->jar );
		}

		$response = curl_exec( $curl );

		if ( false === $response ) {
			throw new RuntimeException( "{$method} {$url} failed: " . curl_error( $curl ) );
		}

		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );

		return array(
			'status'  => $status,
			'headers' => $received,
			'body'    => (string) $response,
			'json'    => json_decode( (string) $response, true ),
		);
	}

	/**
	 * A form-encoded POST, as OAuth clients send them.
	 *
	 * @param string               $url     Address.
	 * @param array<string,mixed>  $fields  Fields.
	 * @param bool                 $cookies Whether to use the browser's cookies.
	 * @param array<string,string> $headers More headers.
	 * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
	 */
	public function form( string $url, array $fields, bool $cookies = false, array $headers = array() ): array {
		return $this->request( 'POST', $url, array( 'Content-Type' => 'application/x-www-form-urlencoded' ) + $headers, http_build_query( $fields ), $cookies );
	}
}

$http    = new SiteChorusLabHttp();
$api     = $site_url . '/wp-json/sitechorus/v1';
$secrets = array();
$step    = 0;

$check = static function ( bool $condition, string $what, mixed $context = null ) use ( &$step ): void {
	++$step;

	if ( ! $condition ) {
		fwrite( STDERR, "Failed: {$what}\n" . ( null === $context ? '' : json_encode( $context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" ) );
		exit( 1 );
	}
};

$remember = static function ( string $token ) use ( &$secrets, $secrets_path ): void {
	$secrets[] = $token;
	file_put_contents( $secrets_path, implode( "\n", $secrets ) . "\n" );
};

$bearer = static fn ( string $token, string $method, string $path, ?array $body = null ): array => $http->request(
	$method,
	$api . $path,
	array( 'Authorization' => 'Bearer ' . $token ) + ( null === $body ? array() : array( 'Content-Type' => 'application/json' ) ),
	null === $body ? null : (string) json_encode( $body )
);

$hidden_field = static function ( string $html, string $name ): string {
	return preg_match( '/name="' . preg_quote( $name, '/' ) . '" value="([^"]*)"/', $html, $match ) ? html_entity_decode( $match[1] ) : '';
};

// Discovery and metadata, as `sitechorus login` starts.
$discovery = $http->request( 'GET', $api . '/' );
$check( 200 === $discovery['status'] && is_array( $discovery['json'] ), 'discovery answers', $discovery['body'] );
$check( in_array( 'token', $discovery['json']['authentication']['methods'], true ), 'tokens are offered on a development host' );
$probe = $http->request( 'GET', $api . '/', array( 'Authorization' => 'SiteChorus-Probe' ) );
$check( true === $probe['json']['authentication']['authorization_header'], 'discovery sees the Authorization header', $probe['json'] );
$metadata = $http->request( 'GET', $discovery['json']['authentication']['oauth_metadata'] )['json'];
$check( is_array( $metadata ) && $api . '/oauth/token' === $metadata['token_endpoint'], 'metadata names the token endpoint', $metadata );
$well_known = $http->request( 'GET', $site_url . '/.well-known/oauth-authorization-server' );
$check( 200 === $well_known['status'] && $metadata === $well_known['json'], 'metadata is served at the well-known address', $well_known['body'] );

// The person logs in to WordPress in a browser.
$http->request( 'GET', $site_url . '/wp-login.php', array(), null, true );
$login = $http->form(
	$site_url . '/wp-login.php',
	array(
		'log'         => 'admin',
		'pwd'         => 'password',
		'testcookie'  => '1',
		'redirect_to' => $site_url . '/wp-admin/',
	),
	true,
	array( 'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check' )
);
$check( 302 === $login['status'], 'the person logs in to wp-admin', $login['status'] );

$device_login = static function ( string $device_name ) use ( $http, $metadata, $check, $remember, $hidden_field, $site_url ): array {
	$device = $http->form(
		$metadata['device_authorization_endpoint'],
		array(
			'client_id'      => 'sitechorus-cli',
			'scope'          => 'read write translate manage',
			'device_name'    => $device_name,
			'client_version' => '0.0.0-e2e',
		)
	);
	$check( 200 === $device['status'] && 'no-store' === ( $device['headers']['cache-control'] ?? '' ), 'the device endpoint answers without caching', $device );
	$remember( $device['json']['device_code'] );

	$poll = static fn (): array => $http->form(
		$metadata['token_endpoint'],
		array(
			'grant_type'  => 'urn:ietf:params:oauth:grant-type:device_code',
			'device_code' => $device['json']['device_code'],
			'client_id'   => 'sitechorus-cli',
		)
	);

	$pending = $poll();
	$check( 400 === $pending['status'] && 'authorization_pending' === $pending['json']['error'], 'polling before approval is pending', $pending['json'] );

	// The approval screen, opened from verification_uri_complete.
	$screen = $http->request( 'GET', $device['json']['verification_uri_complete'], array(), null, true );
	$check( 200 === $screen['status'] && str_contains( $screen['body'], $device['json']['user_code'] ) && str_contains( $screen['body'], $device_name ), 'the approval screen shows the code and the device', $screen['status'] );
	$check( str_contains( $screen['body'], '127.0.0.1' ), 'the approval screen shows where the request came from' );

	$approved = $http->form(
		$site_url . '/wp-admin/admin.php?page=sitechorus-connect&user_code=' . rawurlencode( $device['json']['user_code'] ),
		array(
			'sitechorus_connect_nonce' => $hidden_field( $screen['body'], 'sitechorus_connect_nonce' ),
			'user_code'                => $device['json']['user_code'],
			'sitechorus_decision'      => 'approve',
			'sitechorus_scopes'        => array( 'read', 'write', 'translate', 'manage' ),
		),
		true
	);
	$check( 302 === $approved['status'] && str_contains( $approved['headers']['location'] ?? '', 'result=approved' ), 'the person approves', $approved['status'] );

	sleep( (int) $device['json']['interval'] + 1 );
	$tokens = $poll();
	$check( 200 === $tokens['status'] && 'no-store' === ( $tokens['headers']['cache-control'] ?? '' ), 'the tool gets its tokens', $tokens['json'] );
	$remember( $tokens['json']['access_token'] );
	$remember( $tokens['json']['refresh_token'] );

	return $tokens['json'];
};

$refresh = static function ( string $refresh_token ) use ( $http, $metadata, $remember ): array {
	$response = $http->form(
		$metadata['token_endpoint'],
		array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh_token,
			'client_id'     => 'sitechorus-cli',
		)
	);

	if ( 200 === $response['status'] ) {
		$remember( $response['json']['access_token'] );
		$remember( $response['json']['refresh_token'] );
	}

	return $response;
};

// 1. Device flow, then work through the API.
$tokens = $device_login( 'E2E laptop' );
$check( 'read write translate manage' === $tokens['scope'] && rtrim( $tokens['site']['api_root'], '/' ) === $api, 'the token response has the scopes and the site', $tokens );

$me = $bearer( $tokens['access_token'], 'GET', '/me' );
$check( 200 === $me['status'] && 'token' === $me['json']['authentication']['method'] && 'sitechorus-cli' === $me['json']['authentication']['client']['id'], 'GET /me with the token', $me['json'] );

$editions = $bearer( $tokens['access_token'], 'GET', '/editions' );
$check( 200 === $editions['status'] && array( 'en' ) === array_column( $editions['json']['items'], 'id' ), 'list editions', $editions['json'] );
$created = $bearer(
	$tokens['access_token'],
	'POST',
	'/editions',
	array(
		'id'       => 'de',
		'language' => 'de',
		'locale'   => 'de_DE',
		'name'     => 'German',
	)
);
$check( 201 === $created['status'], 'create an edition', $created['json'] );

$listed = $bearer( $tokens['access_token'], 'GET', '/content?kind=post&post_type=post&limit=2' );
$check( 200 === $listed['status'] && 2 === count( $listed['json']['items'] ), 'list two posts', $listed['json'] );
$linked = $bearer(
	$tokens['access_token'],
	'POST',
	'/groups',
	array(
		'members' => array(
			array(
				'kind' => 'post',
				'id'   => $listed['json']['items'][0]['id'],
			),
			array(
				'kind'    => 'post',
				'id'      => $listed['json']['items'][1]['id'],
				'edition' => 'de',
			),
		),
	)
);
$check( 201 === $linked['status'], 'link two posts', $linked['json'] );

$refreshed = $refresh( $tokens['refresh_token'] );
$check( 200 === $refreshed['status'] && $refreshed['json']['refresh_token'] !== $tokens['refresh_token'], 'refresh rotates the refresh token', $refreshed['json'] );
$check( 200 === $bearer( $refreshed['json']['access_token'], 'GET', '/me' )['status'], 'the new access token works' );

// The person disconnects the tool on the profile page.
$profile = $http->request( 'GET', $site_url . '/wp-admin/profile.php', array(), null, true );
$check( str_contains( $profile['body'], 'E2E laptop' ), 'the profile page lists the connection' );
$check( 1 === preg_match( '/name="sitechorus_disconnect" value="([0-9A-Z]{26})"/', $profile['body'], $connection ), 'the profile page has a Disconnect button' );
$disconnected = $http->form(
	$site_url . '/wp-admin/profile.php',
	array(
		'sitechorus_connections_nonce' => $hidden_field( $profile['body'], 'sitechorus_connections_nonce' ),
		'sitechorus_disconnect'        => $connection[1],
	),
	true
);
$check( 302 === $disconnected['status'] && str_contains( $disconnected['headers']['location'] ?? '', 'sitechorus_notice=disconnected' ), 'the person disconnects the tool', $disconnected['status'] );

$refused = $bearer( $refreshed['json']['access_token'], 'GET', '/me' );
$check( 401 === $refused['status'] && 'sitechorus_invalid_token' === $refused['json']['code'], 'the disconnected tool is refused', $refused['json'] );
$check( str_contains( $refused['headers']['www-authenticate'] ?? '', 'error="invalid_token"' ), 'the refusal says invalid_token in WWW-Authenticate', $refused['headers'] );
$check( 400 === $refresh( $refreshed['json']['refresh_token'] )['status'], 'the disconnected tool cannot refresh' );

// 2. A reused refresh token outside the grace window revokes the connection.
$second = $device_login( 'E2E desktop' );
$newer  = $refresh( $second['refresh_token'] );
$check( 200 === $newer['status'], 'refresh in the second login' );
$repeat = $refresh( $second['refresh_token'] );
$check( 200 === $repeat['status'] && 200 === $bearer( $repeat['json']['access_token'], 'GET', '/me' )['status'], 'a repeat within the grace window returns another working pair' );
sleep( 32 );
$reused = $refresh( $second['refresh_token'] );
$check( 400 === $reused['status'] && 'invalid_grant' === $reused['json']['error'], 'reuse after the grace window is refused in the RFC format', $reused['json'] );
$check( 401 === $bearer( $newer['json']['access_token'], 'GET', '/me' )['status'], 'reuse revoked the whole connection' );
$check( 401 === $bearer( $repeat['json']['access_token'], 'GET', '/me' )['status'], 'reuse revoked the grace pair too' );

// 3. Authorization code with PKCE and a loopback redirect.
$verifier  = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
$redirect  = 'http://127.0.0.1:' . random_int( 40000, 60000 ) . '/callback';
$authorize = $metadata['authorization_endpoint'] . '&' . http_build_query(
	array(
		'response_type'         => 'code',
		'client_id'             => 'sitechorus-mcp',
		'redirect_uri'          => $redirect,
		'scope'                 => 'read write',
		'state'                 => 'e2e-state',
		'code_challenge'        => $challenge,
		'code_challenge_method' => 'S256',
	),
	'',
	'&',
	PHP_QUERY_RFC3986
);
$consent   = $http->request( 'GET', $authorize, array(), null, true );
$check( 200 === $consent['status'] && str_contains( $consent['body'], 'SiteChorus MCP server' ), 'the consent screen shows the tool', $consent['status'] );
$decided  = $http->form(
	$authorize,
	array(
		'sitechorus_authorize_nonce' => $hidden_field( $consent['body'], 'sitechorus_authorize_nonce' ),
		'sitechorus_decision'        => 'approve',
		'sitechorus_scopes'          => array( 'read', 'write' ),
	),
	true
);
$location = $decided['headers']['location'] ?? '';
$check( 302 === $decided['status'] && str_starts_with( $location, $redirect . '?' ), 'consent redirects to the loopback address', $decided['headers'] );
parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $returned );
$check( 'e2e-state' === ( $returned['state'] ?? '' ) && isset( $returned['code'] ), 'the redirect carries the code and the state', $returned );
$remember( $returned['code'] );

$exchanged = $http->form(
	$metadata['token_endpoint'],
	array(
		'grant_type'    => 'authorization_code',
		'code'          => $returned['code'],
		'redirect_uri'  => $redirect,
		'code_verifier' => $verifier,
		'client_id'     => 'sitechorus-mcp',
	)
);
$check( 200 === $exchanged['status'] && 'read write' === $exchanged['json']['scope'], 'the code is exchanged with the verifier', $exchanged['json'] );
$remember( $exchanged['json']['access_token'] );
$remember( $exchanged['json']['refresh_token'] );
$check( 'sitechorus-mcp' === $bearer( $exchanged['json']['access_token'], 'GET', '/me' )['json']['authentication']['client']['id'], 'the code flow token works' );
$check(
	400 === $http->form(
		$metadata['token_endpoint'],
		array(
			'grant_type'    => 'authorization_code',
			'code'          => $returned['code'],
			'redirect_uri'  => $redirect,
			'code_verifier' => $verifier,
			'client_id'     => 'sitechorus-mcp',
		)
	)['status'],
	'the code works once'
);

// 4. A personal access token from the profile page, for a script.
$profile = $http->request( 'GET', $site_url . '/wp-admin/profile.php', array(), null, true );
$created = $http->form(
	$site_url . '/wp-admin/profile.php',
	array(
		'sitechorus_connections_nonce' => $hidden_field( $profile['body'], 'sitechorus_connections_nonce' ),
		'sitechorus_create_token'      => '1',
		'sitechorus_token_name'        => 'E2E script',
		'sitechorus_token_days'        => '7',
		'sitechorus_scopes'            => array( 'read' ),
	),
	true
);
$check( 200 === $created['status'] && 1 === preg_match( '/<input type="text" id="sitechorus-new-token" class="sitechorus-token code" readonly="readonly"[^>]* value="(sc_pat_[A-Za-z0-9_-]{43})"/', $created['body'], $pat ), 'the profile page shows the new token', $created['status'] );
$remember( $pat[1] );
$check( 1 === substr_count( $created['body'], $pat[1] ), 'the token appears once in the page' );

$scripted = $http->request( 'GET', $api . '/editions', array( 'Authorization' => 'Bearer ' . $pat[1] ) );
$check( 200 === $scripted['status'], 'a script lists editions with the personal access token', $scripted['json'] );
$forbidden = $http->request( 'POST', $api . '/editions/de/launch', array( 'Authorization' => 'Bearer ' . $pat[1] ) );
$check( 403 === $forbidden['status'] && str_contains( $forbidden['headers']['www-authenticate'] ?? '', 'insufficient_scope' ), 'the personal access token stays within its scope', $forbidden['headers'] );
$check( 200 === $http->request( 'GET', $api . '/me', array( 'X-SiteChorus-Authorization' => 'Bearer ' . $pat[1] ) )['status'], 'the fallback header works' );

$again = $http->request( 'GET', $site_url . '/wp-admin/profile.php', array(), null, true );
$check( ! str_contains( $again['body'], $pat[1] ), 'the token is never shown again' );

// Administrators see every connection under SiteChorus → Settings.
$settings = $http->request( 'GET', $site_url . '/wp-admin/admin.php?page=sitechorus-settings&tab=tools', array(), null, true );
$check( 200 === $settings['status'] && str_contains( $settings['body'], 'Connected tools' ) && str_contains( $settings['body'], 'E2E script' ) && str_contains( $settings['body'], 'sitechorus-mcp' ), 'the settings screen lists connections and clients', $settings['status'] );

// Tokens are no WordPress login.
$check( 401 === $http->request( 'GET', $site_url . '/wp-json/wp/v2/users/me', array( 'Authorization' => 'Bearer ' . $pat[1] ) )['status'], 'tokens do not log in to the core REST API' );

fwrite( STDOUT, "OAuth end to end: {$step} checks passed.\n" );
