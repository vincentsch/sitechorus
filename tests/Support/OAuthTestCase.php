<?php
/**
 * Base class for tests of the OAuth server.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Admin\ConnectScreen;
use SiteChorus\Api\Authentication;
use SiteChorus\Auth\BearerLogin;
use SiteChorus\Auth\Clients;
use SiteChorus\Security\Capabilities;
use WP_REST_Response;

/**
 * Runs on HTTPS, sends OAuth requests form-encoded as tools do, and logs
 * tools in through the device flow with the real approval screen.
 */
abstract class OAuthTestCase extends ApiTestCase {

	protected const TRANSLATOR_ROLE = 'sitechorus_test_translator';

	public function set_up(): void {
		parent::set_up();

		$_SERVER['HTTPS']           = 'on';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'sitechorus-cli/0.1 (test)';

		add_role( self::TRANSLATOR_ROLE, 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );
	}

	public function tear_down(): void {
		BearerLogin::forget();
		Authentication::use_token( null );
		unset( $_SERVER['HTTPS'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		remove_role( self::TRANSLATOR_ROLE );

		parent::tear_down();
	}

	/**
	 * A user with the translator test role: contributor plus `sitechorus_translate`.
	 */
	protected function translator(): int {
		return self::factory()->user->create( array( 'role' => self::TRANSLATOR_ROLE ) );
	}

	/**
	 * Start a device login.
	 *
	 * @param string $scope     Requested scopes.
	 * @param string $client_id Client.
	 * @return array<string,mixed>
	 */
	protected function start_device( string $scope = 'read write translate manage', string $client_id = Clients::CLI ): array {
		$response = $this->form(
			'/oauth/device',
			array(
				'client_id'      => $client_id,
				'scope'          => $scope,
				'device_name'    => 'Laptop',
				'client_version' => '0.1.0',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? null );

		return $this->data( $response );
	}

	/**
	 * Approve or deny a device login on the approval screen as a user.
	 *
	 * @param int               $user_id   User deciding.
	 * @param string            $user_code User code.
	 * @param list<string>|null $scopes    Scopes left selected, null for every checkbox shown.
	 * @param string            $decision  `approve` or `deny`.
	 * @return string|null Redirect after the decision, null when the screen showed an error.
	 */
	protected function decide_on_screen( int $user_id, string $user_code, ?array $scopes = null, string $decision = 'approve' ): ?string {
		$previous = get_current_user_id();
		wp_set_current_user( $user_id );

		$_POST    = array(
			'sitechorus_connect_nonce' => wp_create_nonce( 'sitechorus_connect' ),
			'user_code'                => $user_code,
			'sitechorus_decision'      => $decision,
			'sitechorus_scopes'        => $scopes ?? array( 'read', 'write', 'translate', 'manage' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		$redirect = ConnectScreen::handle();

		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( $previous );

		return $redirect;
	}

	/**
	 * Poll the token endpoint with a device code.
	 *
	 * @param string $device_code Device code.
	 * @param string $client_id   Client.
	 */
	protected function poll( string $device_code, string $client_id = Clients::CLI ): WP_REST_Response {
		return $this->form(
			'/oauth/token',
			array(
				'grant_type'  => Clients::GRANT_DEVICE_CODE,
				'device_code' => $device_code,
				'client_id'   => $client_id,
			)
		);
	}

	/**
	 * Log a tool in for a user through the device flow and the approval screen.
	 *
	 * @param int               $user_id User.
	 * @param string            $scope   Requested scopes.
	 * @param list<string>|null $chosen  Scopes the person leaves selected.
	 * @return array<string,mixed> Token response.
	 */
	protected function device_login( int $user_id, string $scope = 'read write translate manage', ?array $chosen = null ): array {
		$device = $this->start_device( $scope );

		$this->assertNotNull( $this->decide_on_screen( $user_id, $device['user_code'], $chosen ) );

		$response = $this->poll( $device['device_code'] );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Refresh tokens.
	 *
	 * @param string $refresh_token Refresh token.
	 */
	protected function refresh( string $refresh_token ): WP_REST_Response {
		return $this->form(
			'/oauth/token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id'     => Clients::CLI,
			)
		);
	}

	/**
	 * Call a resource route with a bearer token, as a tool does: no
	 * WordPress login, only the token.
	 *
	 * @param string                   $token  Token.
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path below the namespace.
	 * @param array<string,mixed>      $query  Query parameters.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @param array<string,string>     $headers More headers.
	 */
	protected function bearer( string $token, string $method, string $path, array $query = array(), ?array $body = null, array $headers = array() ): WP_REST_Response {
		wp_set_current_user( 0 );

		$response = $this->api( $method, $path, $query, $body, $headers + array( 'Authorization' => 'Bearer ' . $token ) );

		BearerLogin::forget();
		wp_set_current_user( 0 );

		return $response;
	}

	/**
	 * Rows of a SiteChorus table as one string, for searching secrets in it.
	 *
	 * @param string $suffix Table suffix.
	 */
	protected function table_dump( string $suffix ): string {
		global $wpdb;

		return (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . 'sitechorus_' . $suffix ), ARRAY_A ) );
	}
}
