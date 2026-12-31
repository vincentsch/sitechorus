<?php
/**
 * Refresh token rotation, the grace window and reuse.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Auth;

use SiteChorus\Auth\Secrets;
use SiteChorus\Tests\Support\OAuthTestCase;

final class RefreshTokenTest extends OAuthTestCase {

	public function test_a_repeat_within_30_seconds_returns_another_working_pair_in_the_same_connection(): void {
		$tokens = $this->device_login( $this->admin() );
		$first  = $this->data( $this->refresh( $tokens['refresh_token'] ) );

		// Parallel calls of the tool: the old refresh token again, within the grace window.
		$this->move_rotation_back( $tokens['refresh_token'], 29 );
		$repeat = $this->refresh( $tokens['refresh_token'] );
		$this->assertSame( 200, $repeat->get_status() );
		$second = $this->data( $repeat );

		$this->assertNotSame( $first['access_token'], $second['access_token'] );
		$this->assertNotSame( $first['refresh_token'], $second['refresh_token'] );

		// Both new pairs work and belong to the one connection.
		$connection = $this->data( $this->bearer( $tokens['access_token'], 'GET', '/me' ) )['authentication']['connection'];
		foreach ( array( $first, $second ) as $pair ) {
			$this->assertSame( $connection, $this->data( $this->bearer( $pair['access_token'], 'GET', '/me' ) )['authentication']['connection'] );
		}
		$this->assertSame( 200, $this->refresh( $first['refresh_token'] )->get_status() );
		$this->assertSame( 200, $this->refresh( $second['refresh_token'] )->get_status() );
	}

	public function test_a_reused_refresh_token_after_the_grace_window_revokes_the_connection(): void {
		global $wpdb;

		$admin  = $this->admin();
		$tokens = $this->device_login( $admin );
		$fresh  = $this->data( $this->refresh( $tokens['refresh_token'] ) );

		$this->move_rotation_back( $tokens['refresh_token'], 31 );

		$reused = $this->refresh( $tokens['refresh_token'] );
		$this->assertSame( 400, $reused->get_status() );
		$this->assertSame( 'invalid_grant', $this->data( $reused )['error'] );

		// The whole connection ended: the newest pair stops working too.
		$this->assert_error( $this->bearer( $fresh['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );
		$this->assertSame( 'invalid_grant', $this->data( $this->refresh( $fresh['refresh_token'] ) )['error'] );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_connections" ) );

		$entry = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}sitechorus_activity WHERE action = 'refresh_token_reused'", ARRAY_A );
		$this->assertIsArray( $entry, 'The reuse is recorded.' );
		$this->assertSame( (string) $admin, $entry['user_id'] );
		$this->assertStringNotContainsString( 'sc_rt_', (string) $entry['details'] );
	}

	public function test_refresh_tokens_belong_to_their_client_and_expire(): void {
		global $wpdb;

		$tokens = $this->device_login( $this->admin() );

		$other = $this->form(
			'/oauth/token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $tokens['refresh_token'],
				'client_id'     => 'sitechorus-mcp',
			)
		);
		$this->assertSame( 'invalid_grant', $this->data( $other )['error'] );
		$this->assertSame( 'invalid_grant', $this->data( $this->refresh( $tokens['access_token'] ) )['error'], 'An access token is not a refresh token.' );

		$narrow = $this->form(
			'/oauth/token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $tokens['refresh_token'],
				'client_id'     => 'sitechorus-cli',
				'scope'         => 'read admin',
			)
		);
		$this->assertSame( 'invalid_scope', $this->data( $narrow )['error'] );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_tokens SET expires_at = %s WHERE token_hash = %s", gmdate( 'Y-m-d H:i:s', time() - 1 ), Secrets::hash( $tokens['refresh_token'] ) ) );
		$this->assertSame( 'invalid_grant', $this->data( $this->refresh( $tokens['refresh_token'] ) )['error'] );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_tokens SET expires_at = %s WHERE token_hash = %s", gmdate( 'Y-m-d H:i:s', time() - 1 ), Secrets::hash( $tokens['access_token'] ) ) );
		$this->assert_error( $this->bearer( $tokens['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );
	}

	public function test_refresh_tokens_never_outlive_90_days_after_the_login(): void {
		global $wpdb;

		$tokens = $this->device_login( $this->admin() );

		// The login started 89 days and 23 hours ago.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_connections SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ) );

		$refreshed = $this->data( $this->refresh( $tokens['refresh_token'] ) );
		$expires   = strtotime( (string) $wpdb->get_var( $wpdb->prepare( "SELECT expires_at FROM {$wpdb->prefix}sitechorus_oauth_tokens WHERE token_hash = %s", Secrets::hash( $refreshed['refresh_token'] ) ) ) . ' UTC' );

		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $expires, 5 );
		$this->assertLessThanOrEqual( HOUR_IN_SECONDS, $refreshed['expires_in'] );
	}

	/**
	 * Pretend a refresh token was rotated some seconds ago.
	 *
	 * @param string $refresh_token Token.
	 * @param int    $seconds       Seconds ago.
	 */
	private function move_rotation_back( string $refresh_token, int $seconds ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_tokens SET rotated_at = %s WHERE token_hash = %s", gmdate( 'Y-m-d H:i:s', time() - $seconds ), Secrets::hash( $refresh_token ) ) );
	}
}
