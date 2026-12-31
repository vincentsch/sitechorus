<?php
/**
 * The device flow, refresh rotation and disconnecting, through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Auth;

use SiteChorus\Admin\ProfileConnections;
use SiteChorus\Auth\Clients;
use SiteChorus\Tests\Support\OAuthTestCase;

final class DeviceFlowTest extends OAuthTestCase {

	public function test_a_tool_logs_in_with_the_device_flow_works_refreshes_and_is_disconnected(): void {
		global $wpdb;

		$admin  = $this->admin();
		$device = $this->start_device();

		$this->assertMatchesRegularExpression( '/^[A-Z]{4}-[A-Z]{4}$/', $device['user_code'] );
		$this->assertSame( 600, $device['expires_in'] );
		$this->assertSame( 5, $device['interval'] );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-connect' ), $device['verification_uri'] );
		$this->assertStringContainsString( 'user_code=' . $device['user_code'], $device['verification_uri_complete'] );

		// Before approval the tool hears it should keep polling, in the RFC format.
		$pending = $this->poll( $device['device_code'] );
		$this->assertSame( 400, $pending->get_status() );
		$this->assertSame( 'authorization_pending', $this->data( $pending )['error'] );
		$this->assertArrayNotHasKey( 'code', $this->data( $pending ) );
		$this->assertSame( 'no-store', $pending->get_headers()['Cache-Control'] );

		// Polling again right away is too fast.
		$this->assertSame( 'slow_down', $this->data( $this->poll( $device['device_code'] ) )['error'] );
		$this->assertSame( '10', (string) $wpdb->get_var( "SELECT poll_interval FROM {$wpdb->prefix}sitechorus_oauth_codes" ), 'slow_down adds five seconds.' );

		// The person approves on the screen; a wrong code does not match.
		$this->assertNull( $this->decide_on_screen( $admin, 'BBBB-CCCC' ) );
		$this->assertSame(
			add_query_arg(
				array(
					'result' => 'approved',
					'scopes' => 'read,write,translate,manage',
				),
				admin_url( 'admin.php?page=sitechorus-connect' )
			),
			$this->decide_on_screen( $admin, strtolower( $device['user_code'] ) ),
			'The screen names the permissions the tool got.'
		);

		$this->wait_for_next_poll();
		$tokens = $this->data( $this->poll( $device['device_code'] ) );

		$this->assertMatchesRegularExpression( '/^sc_at_[A-Za-z0-9_-]{43}$/', $tokens['access_token'] );
		$this->assertMatchesRegularExpression( '/^sc_rt_[A-Za-z0-9_-]{43}$/', $tokens['refresh_token'] );
		$this->assertSame( 'Bearer', $tokens['token_type'] );
		$this->assertSame( 3600, $tokens['expires_in'] );
		$this->assertSame( 'read write translate manage', $tokens['scope'] );
		$this->assertSame(
			array(
				'url'      => home_url( '/' ),
				'name'     => get_bloginfo( 'name' ),
				'api_root' => rest_url( 'sitechorus/v1' ),
			),
			$tokens['site']
		);

		// The device code works once.
		$this->wait_for_next_poll();
		$this->assertSame( 'invalid_grant', $this->data( $this->poll( $device['device_code'] ) )['error'] );

		// Who am I, with the token's scopes, expiry and client.
		$me = $this->data( $this->bearer( $tokens['access_token'], 'GET', '/me' ) );
		$this->assertSame( $admin, $me['user_id'] );
		$this->assertSame( 'token', $me['authentication']['method'] );
		$this->assertSame( array( 'read', 'write', 'translate', 'manage' ), $me['authentication']['scopes'] );
		$this->assertSame(
			array(
				'id'   => Clients::CLI,
				'name' => 'SiteChorus CLI',
			),
			$me['authentication']['client']
		);
		$this->assertEqualsWithDelta( time() + 3600, strtotime( $me['authentication']['expires_at'] ), 5 );
		$connection = $me['authentication']['connection'];
		$this->assertMatchesRegularExpression( '/^[0-9A-Z]{26}$/', $connection );

		// List and create editions, then link two posts.
		$this->assertSame( array( 'en' ), array_column( $this->data( $this->bearer( $tokens['access_token'], 'GET', '/editions' ) )['items'], 'id' ) );
		$created = $this->bearer(
			$tokens['access_token'],
			'POST',
			'/editions',
			array(),
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);
		$this->assertSame( 201, $created->get_status() );

		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		$linked  = $this->bearer(
			$tokens['access_token'],
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'post',
						'id'   => $english,
					),
					array(
						'kind'    => 'post',
						'id'      => $german,
						'edition' => 'de',
					),
				),
			)
		);
		$this->assertSame( 201, $linked->get_status() );

		// The activity names the client and the connection behind each change, and the login.
		$entries = $wpdb->get_results( "SELECT action, client, connection_id, channel FROM {$wpdb->prefix}sitechorus_activity ORDER BY id", ARRAY_A );
		$by      = array_column( $entries, null, 'action' );
		$this->assertSame( Clients::CLI, $by['tool_connected']['client'] );
		$this->assertSame( $connection, $by['tool_connected']['connection_id'] );
		$this->assertSame( Clients::CLI, $by['edition_created']['client'] );
		$this->assertSame( $connection, $by['edition_created']['connection_id'] );
		$this->assertSame( $connection, $by['linked']['connection_id'] );
		$this->assertSame( 'api', $by['linked']['channel'] );

		// Refreshing rotates the refresh token and keeps the connection.
		$refreshed = $this->data( $this->refresh( $tokens['refresh_token'] ) );
		$this->assertNotSame( $tokens['refresh_token'], $refreshed['refresh_token'] );
		$this->assertNotSame( $tokens['access_token'], $refreshed['access_token'] );
		$this->assertSame( $connection, $this->data( $this->bearer( $refreshed['access_token'], 'GET', '/me' ) )['authentication']['connection'] );

		// The person disconnects the tool on their profile page.
		$this->assertStringContainsString( 'sitechorus_notice=disconnected', (string) $this->disconnect_on_profile( $admin, $connection ) );

		foreach ( array( $tokens['access_token'], $refreshed['access_token'] ) as $token ) {
			$refused = $this->bearer( $token, 'GET', '/me' );
			$this->assert_error( $refused, 401, 'sitechorus_invalid_token' );
			$this->assertSame( 'Bearer realm="SiteChorus", error="invalid_token"', $refused->get_headers()['WWW-Authenticate'] );
		}
		$this->assertSame( 'invalid_grant', $this->data( $this->refresh( $refreshed['refresh_token'] ) )['error'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_tokens" ) );
		$this->assertContains( 'tool_disconnected', $wpdb->get_col( "SELECT action FROM {$wpdb->prefix}sitechorus_activity" ) );
	}

	public function test_a_denied_or_expired_device_login_gets_no_tokens(): void {
		global $wpdb;

		$admin  = $this->admin();
		$denied = $this->start_device();

		$this->assertSame( add_query_arg( 'result', 'denied', admin_url( 'admin.php?page=sitechorus-connect' ) ), $this->decide_on_screen( $admin, $denied['user_code'], null, 'deny' ) );
		$this->assertSame( 'access_denied', $this->data( $this->poll( $denied['device_code'] ) )['error'] );
		$this->assertNull( $this->decide_on_screen( $admin, $denied['user_code'] ), 'A decided request cannot be approved afterwards.' );

		$expired = $this->start_device();
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_codes SET expires_at = %s WHERE status = 'pending'", gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		$this->assertNull( $this->decide_on_screen( $admin, $expired['user_code'] ) );
		$this->assertSame( 'expired_token', $this->data( $this->poll( $expired['device_code'] ) )['error'] );

		// Another client cannot redeem the code, and unknown clients are refused.
		$other = $this->start_device();
		$this->decide_on_screen( $admin, $other['user_code'] );
		$this->assertSame( 'invalid_grant', $this->data( $this->poll( $other['device_code'], Clients::MCP ) )['error'] );
		$unknown = $this->poll( $other['device_code'], 'nobody' );
		$this->assertSame( 401, $unknown->get_status() );
		$this->assertSame( 'invalid_client', $this->data( $unknown )['error'] );

		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_tokens" ) );
	}

	public function test_the_person_narrows_the_scopes_on_the_approval_screen(): void {
		$tokens = $this->device_login( $this->admin(), 'read write manage', array( 'read', 'translate' ) );

		$this->assertSame( 'read', $tokens['scope'], 'Never more than requested, and only what the person left selected.' );

		$device = $this->start_device( 'read write' );
		$this->assertNull( $this->decide_on_screen( $this->admin(), $device['user_code'], array() ), 'At least one scope.' );
	}

	public function test_device_requests_validate_client_scope_and_encoding(): void {
		$this->assertSame(
			'invalid_scope',
			$this->data(
				$this->form(
					'/oauth/device',
					array(
						'client_id' => Clients::CLI,
						'scope'     => 'read admin',
					)
				)
			)['error']
		);

		$unknown = $this->form( '/oauth/device', array( 'client_id' => 'someone' ) );
		$this->assertSame( 401, $unknown->get_status() );
		$this->assertSame( 'invalid_client', $this->data( $unknown )['error'] );

		// JSON is accepted on the device endpoint, not on the token endpoint.
		$json = $this->api( 'POST', '/oauth/device', array(), array( 'client_id' => Clients::MCP ) );
		$this->assertSame( 200, $json->get_status() );
		$this->assertSame(
			'invalid_request',
			$this->data(
				$this->api(
					'POST',
					'/oauth/token',
					array(),
					array(
						'grant_type' => 'refresh_token',
						'client_id'  => Clients::CLI,
					)
				)
			)['error']
		);
		$this->assertSame(
			'unsupported_grant_type',
			$this->data(
				$this->form(
					'/oauth/token',
					array(
						'grant_type' => 'password',
						'client_id'  => Clients::CLI,
					)
				)
			)['error']
		);
	}

	/**
	 * Move the last poll back so the next poll is not too fast.
	 */
	private function wait_for_next_poll(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_codes SET last_polled_at = %s", gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
	}

	/**
	 * Press Disconnect on the profile page.
	 *
	 * @param int    $user_id    User.
	 * @param string $connection Connection ID.
	 * @return string|null Redirect.
	 */
	private function disconnect_on_profile( int $user_id, string $connection ): ?string {
		wp_set_current_user( $user_id );

		$_POST    = array(
			'sitechorus_connections_nonce' => wp_create_nonce( 'sitechorus_connections' ),
			'sitechorus_disconnect'        => $connection,
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		$redirect = ProfileConnections::handle();

		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );

		return $redirect;
	}
}
