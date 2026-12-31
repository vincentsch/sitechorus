<?php
/**
 * The authorization code flow with PKCE, and personal access tokens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Auth;

use SiteChorus\Admin\AuthorizeScreen;
use SiteChorus\Auth\Clients;
use SiteChorus\Auth\Connections;
use SiteChorus\Auth\Pkce;
use SiteChorus\Auth\Secrets;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\OAuthTestCase;

final class AuthorizationCodeTest extends OAuthTestCase {

	private const VERIFIER = 'M25iVXpKU3puUjFaYWg3T1NDTDQtcW1ROUY5YXlwalNoc0hhakxifmZHag';

	public function test_an_app_with_a_browser_logs_in_with_pkce_and_a_loopback_redirect(): void {
		$admin    = $this->admin();
		$redirect = 'http://127.0.0.1:53682/callback';

		// The consent screen sends the person back with a code and the state.
		$location = $this->consent( $admin, $this->authorize_params( $redirect, 'read write' ), 'approve', array( 'read', 'write' ) );
		$this->assertIsString( $location );
		$this->assertStringStartsWith( $redirect . '?', $location );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$this->assertSame( 'xyz state', $query['state'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $query['code'] );

		// A wrong verifier or redirect URI gets nothing.
		$this->assertSame( 'invalid_grant', $this->data( $this->exchange( $query['code'], $redirect, str_repeat( 'b', 43 ) ) )['error'] );
		$this->assertSame( 'invalid_grant', $this->data( $this->exchange( $query['code'], 'http://127.0.0.1:1/callback', self::VERIFIER ) )['error'] );

		$response = $this->exchange( $query['code'], $redirect, self::VERIFIER );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$tokens = $this->data( $response );
		$this->assertSame( 'read write', $tokens['scope'] );
		$this->assertSame( $admin, $this->data( $this->bearer( $tokens['access_token'], 'GET', '/me' ) )['user_id'] );

		// The code works once; using it again also ends the login it created.
		$this->assertSame( 'invalid_grant', $this->data( $this->exchange( $query['code'], $redirect, self::VERIFIER ) )['error'] );
		$this->assert_error( $this->bearer( $tokens['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );
	}

	public function test_codes_expire_after_60_seconds(): void {
		global $wpdb;

		$redirect = 'http://[::1]:8123/cb';
		$location = (string) $this->consent( $this->admin(), $this->authorize_params( $redirect, 'read' ), 'approve', array( 'read' ) );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_codes SET expires_at = %s", gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		$this->assertSame( 'invalid_grant', $this->data( $this->exchange( $query['code'], $redirect, self::VERIFIER ) )['error'] );
	}

	public function test_denials_and_bad_requests_go_back_to_the_tool_and_unknown_redirects_stop_on_the_screen(): void {
		$admin    = $this->admin();
		$redirect = 'http://127.0.0.1:4000/cb';

		$this->assertSame( $redirect . '?error=access_denied&state=xyz%20state', $this->consent( $admin, $this->authorize_params( $redirect, 'read' ), 'deny' ) );

		$plain = array( 'code_challenge_method' => 'plain' ) + $this->authorize_params( $redirect, 'read' );
		$this->assertStringStartsWith( $redirect . '?error=invalid_request', (string) $this->consent( $admin, $plain ) );
		$this->assertStringStartsWith( $redirect . '?error=invalid_scope', (string) $this->consent( $admin, $this->authorize_params( $redirect, 'everything' ) ) );

		// Never redirect to an address the client has not registered.
		$this->assertNull( $this->consent( $admin, $this->authorize_params( 'https://evil.example/cb', 'read' ) ) );
		$this->assertNull( $this->consent( $admin, array( 'client_id' => 'unknown' ) + $this->authorize_params( $redirect, 'read' ) ) );
	}

	public function test_a_registered_client_logs_in_with_an_exact_https_redirect(): void {
		$registered = $this->api(
			'POST',
			'/oauth/register',
			array(),
			array(
				'client_name'   => 'Translation dashboard',
				'redirect_uris' => array( 'https://dashboard.example/oauth/callback' ),
			)
		);
		$this->assertSame( 201, $registered->get_status() );
		$this->assertSame( 'no-store', $registered->get_headers()['Cache-Control'] );
		$client = $this->data( $registered );
		$this->assertSame( 'none', $client['token_endpoint_auth_method'] );

		$params   = array( 'client_id' => $client['client_id'] ) + $this->authorize_params( 'https://dashboard.example/oauth/callback', 'read' );
		$location = (string) $this->consent( $this->admin(), $params, 'approve', array( 'read' ) );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		$tokens = $this->data(
			$this->form(
				'/oauth/token',
				array(
					'grant_type'    => 'authorization_code',
					'code'          => $query['code'],
					'redirect_uri'  => 'https://dashboard.example/oauth/callback',
					'code_verifier' => self::VERIFIER,
					'client_id'     => $client['client_id'],
				)
			)
		);
		$this->assertSame( 'read', $tokens['scope'] );

		$this->assertNull( $this->consent( $this->admin(), array( 'redirect_uri' => 'https://dashboard.example/other' ) + $params ), 'Exact match for https redirects.' );
	}

	public function test_a_removed_tool_stops_on_the_screen_which_says_the_site_does_not_know_it(): void {
		$client = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name'   => 'Translation dashboard',
					'redirect_uris' => array( 'https://dashboard.example/oauth/callback' ),
				)
			)
		);
		( new Connections() )->remove_client( Actor::user( $this->admin() ), $client['client_id'] );

		$params = array( 'client_id' => $client['client_id'] ) + $this->authorize_params( 'https://dashboard.example/oauth/callback', 'read' );
		$this->assertNull( $this->consent( $this->admin(), $params ), 'The screen never sends anyone to a tool the site no longer knows.' );

		ob_start();
		AuthorizeScreen::render();
		$this->assertStringContainsString( 'This tool is not known to the site. Ask its developer to register it, then try again.', (string) ob_get_clean() );
	}

	public function test_a_personal_access_token_works_for_a_scripted_call_and_is_shown_once(): void {
		global $wpdb;

		$admin = $this->admin();
		$this->login_with_application_password( $admin );

		$created = $this->api(
			'POST',
			'/tokens',
			array(),
			array(
				'name'            => 'Deploy script',
				'scopes'          => array( 'read' ),
				'expires_in_days' => 30,
			),
			array( 'Idempotency-Key' => 'pat-1' )
		);
		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( 'no-store', $created->get_headers()['Cache-Control'] );
		$data = $this->data( $created );
		$this->assertMatchesRegularExpression( '/^sc_pat_[A-Za-z0-9_-]{43}$/', $data['token'] );
		$this->assertSame( 'personal', $data['connection']['kind'] );
		$this->assertNull( $data['connection']['client'] );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, strtotime( $data['connection']['expires_at'] ), 5 );

		// Never stored as an idempotency record, and the same key creates another token.
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_idempotency" ) );
		$again = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Deploy script',
					'scopes' => array( 'read' ),
				),
				array( 'Idempotency-Key' => 'pat-1' )
			)
		);
		$this->assertNotSame( $data['token'], $again['token'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_idempotency" ) );
		wp_set_current_user( 0 );

		// A script calls the API with it, within its scope.
		$this->assertSame( 'token', $this->data( $this->bearer( $data['token'], 'GET', '/me' ) )['authentication']['method'] );
		$this->assertSame( 200, $this->bearer( $data['token'], 'GET', '/editions' )->get_status() );
		$this->assert_error( $this->bearer( $data['token'], 'POST', '/editions/en/hide' ), 403, 'sitechorus_insufficient_scope' );

		// The fallback header works for hosts that strip Authorization.
		wp_set_current_user( 0 );
		$fallback = $this->api( 'GET', '/me', array(), null, array( 'X-SiteChorus-Authorization' => 'Bearer ' . $data['token'] ) );
		$this->assertSame( $admin, $this->data( $fallback )['user_id'] );

		// Revoking it (RFC 7009) needs no client.
		$this->assertSame( 200, $this->form( '/oauth/revoke', array( 'token' => $data['token'] ) )->get_status() );
		$this->assert_error( $this->bearer( $data['token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_tokens WHERE token_hash = %s", Secrets::hash( $data['token'] ) ) ) );
	}

	public function test_personal_access_tokens_need_manage_from_a_token_and_never_exceed_the_caller(): void {
		$admin = $this->admin();
		$read  = $this->device_login( $admin, 'read' );
		$this->assert_error(
			$this->bearer(
				$read['access_token'],
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'x',
					'scopes' => array( 'read' ),
				)
			),
			403,
			'sitechorus_insufficient_scope'
		);

		$manage = $this->device_login( $admin, 'read manage' );
		$this->assert_error(
			$this->bearer(
				$manage['access_token'],
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'x',
					'scopes' => array( 'write' ),
				)
			),
			400,
			'sitechorus_invalid_scope'
		);
		$this->assertSame(
			201,
			$this->bearer(
				$manage['access_token'],
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'x',
					'scopes' => array( 'read', 'manage' ),
				)
			)->get_status()
		);

		$this->login_with_application_password( $admin );
		$this->assert_error(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'            => 'x',
					'scopes'          => array( 'read' ),
					'expires_in_days' => 366,
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => '',
					'scopes' => array( 'read' ),
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assert_error(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => '   ',
					'scopes' => array( 'read' ),
				)
			),
			400,
			'sitechorus_invalid_token_name'
		);

		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assert_error(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'x',
					'scopes' => array( 'read' ),
				)
			),
			403,
			'sitechorus_forbidden'
		);
	}

	/**
	 * Consent request parameters.
	 *
	 * @param string $redirect Redirect URI.
	 * @param string $scope    Scopes.
	 * @return array<string,string>
	 */
	private function authorize_params( string $redirect, string $scope ): array {
		return array(
			'page'                  => 'sitechorus-authorize',
			'response_type'         => 'code',
			'client_id'             => Clients::CLI,
			'redirect_uri'          => $redirect,
			'scope'                 => $scope,
			'state'                 => 'xyz state',
			'code_challenge'        => Pkce::challenge( self::VERIFIER ),
			'code_challenge_method' => 'S256',
		);
	}

	/**
	 * Open the consent screen and decide.
	 *
	 * @param int                  $user_id  User.
	 * @param array<string,string> $params   Address parameters.
	 * @param string               $decision `approve`, `deny`, or empty to only open it.
	 * @param list<string>         $scopes   Scopes left selected.
	 * @return string|null Where the person is sent, null when the screen shows an error or the form.
	 */
	private function consent( int $user_id, array $params, string $decision = '', array $scopes = array() ): ?string {
		wp_set_current_user( $user_id );
		$_GET = $params;

		if ( '' !== $decision ) {
			$_POST = array(
				'sitechorus_authorize_nonce' => wp_create_nonce( 'sitechorus_authorize' ),
				'sitechorus_decision'        => $decision,
				'sitechorus_scopes'          => $scopes,
			);
		}

		$_REQUEST = $_GET + $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$location = AuthorizeScreen::handle();

		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );

		return $location;
	}

	/**
	 * Exchange a code at the token endpoint.
	 *
	 * @param string $code     Code.
	 * @param string $redirect Redirect URI.
	 * @param string $verifier Verifier.
	 */
	private function exchange( string $code, string $redirect, string $verifier ): \WP_REST_Response {
		return $this->form(
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => $redirect,
				'code_verifier' => $verifier,
				'client_id'     => Clients::CLI,
			)
		);
	}
}
