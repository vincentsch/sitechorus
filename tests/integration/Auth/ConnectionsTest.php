<?php
/**
 * Listing and ending connections, and managing clients.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Auth;

use SiteChorus\Auth\Clients;
use SiteChorus\Auth\TokenIssuer;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Tests\Support\OAuthTestCase;

final class ConnectionsTest extends OAuthTestCase {

	public function test_a_user_lists_and_ends_their_own_connection_through_the_api(): void {
		global $wpdb;

		$translator = $this->translator();
		$laptop     = $this->device_login( $translator );
		$desktop    = $this->device_login( $translator, 'read write' );

		$list = $this->data( $this->bearer( $laptop['access_token'], 'GET', '/connections' ) );
		$this->assertCount( 2, $list['items'] );
		$this->assertNull( $list['next_cursor'] );
		$this->assertSame( array( 'read', 'write' ), $list['items'][0]['scopes'], 'Newest first.' );
		$this->assertSame( 'Laptop', $list['items'][0]['name'] );
		$this->assertSame( 'SiteChorus CLI', $list['items'][0]['client']['name'] );
		$this->assertSame( '203.0.113.7', $list['items'][1]['last_used_from']['ip'] );
		$this->assertSame( 'sitechorus-cli/0.1 (test)', $list['items'][1]['last_used_from']['user_agent'] );

		$page = $this->data( $this->bearer( $laptop['access_token'], 'GET', '/connections', array( 'limit' => 1 ) ) );
		$this->assertCount( 1, $page['items'] );
		$next = $this->data(
			$this->bearer(
				$laptop['access_token'],
				'GET',
				'/connections',
				array(
					'limit'  => 1,
					'cursor' => $page['next_cursor'],
				)
			)
		);
		$this->assertSame( $list['items'][1]['id'], $next['items'][0]['id'] );

		$desktop_id = $list['items'][0]['id'];
		$dry        = $this->data( $this->bearer( $laptop['access_token'], 'DELETE', '/connections/' . $desktop_id, array( 'dry_run' => true ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'Disconnect "Laptop". Its tokens stop working at once.' ), $dry['summary'] );
		$this->assertSame( 200, $this->bearer( $desktop['access_token'], 'GET', '/me' )->get_status() );

		$ended = $this->bearer( $laptop['access_token'], 'DELETE', '/connections/' . $desktop_id, array(), null, array( 'Idempotency-Key' => 'end-desktop' ) );
		$this->assertSame( 200, $ended->get_status() );
		$this->assertSame( 'disconnect', $this->data( $ended )['action'] );
		$this->assertSame( array( 'Disconnected "Laptop". Its tokens stopped working.' ), $this->data( $ended )['summary'], 'The real call says what it did.' );
		$this->assertContains( 'Disconnected "Laptop".', $wpdb->get_col( "SELECT message FROM {$wpdb->prefix}sitechorus_activity WHERE action = 'tool_disconnected'" ), 'Activity keeps the first sentence only.' );
		$this->assert_error( $this->bearer( $desktop['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );

		$replay = $this->bearer( $laptop['access_token'], 'DELETE', '/connections/' . $desktop_id, array(), null, array( 'Idempotency-Key' => 'end-desktop' ) );
		$this->assertSame( 'true', $replay->get_headers()['Idempotent-Replayed'] );
		$this->assertSame( $this->data( $ended )['summary'], $this->data( $replay )['summary'], 'A replay repeats it.' );

		$this->assert_error( $this->bearer( $laptop['access_token'], 'DELETE', '/connections/' . $desktop_id ), 404, 'sitechorus_connection_not_found' );
		$this->assertCount( 1, $this->data( $this->bearer( $laptop['access_token'], 'GET', '/connections' ) )['items'] );
	}

	public function test_a_user_without_manage_cannot_see_or_end_other_peoples_connections(): void {
		$admin      = $this->admin();
		$translator = $this->translator();
		$admin_tool = $this->device_login( $admin );
		$own        = $this->device_login( $translator );
		$admin_id   = $this->data( $this->bearer( $admin_tool['access_token'], 'GET', '/me' ) )['authentication']['connection'];

		$this->assert_error( $this->bearer( $own['access_token'], 'GET', '/connections', array( 'user' => 'all' ) ), 403, 'sitechorus_forbidden' );
		$this->assertSame( array( $translator ), array_column( $this->data( $this->bearer( $own['access_token'], 'GET', '/connections' ) )['items'], 'user_id' ) );
		$this->assert_error( $this->bearer( $own['access_token'], 'DELETE', '/connections/' . $admin_id ), 404, 'sitechorus_connection_not_found' );
		$this->assertSame( 200, $this->bearer( $admin_tool['access_token'], 'GET', '/me' )->get_status() );

		$this->assert_error( $this->bearer( $own['access_token'], 'GET', '/oauth/clients' ), 403, 'sitechorus_insufficient_scope' );
	}

	public function test_an_administrator_ends_another_users_connection_and_removes_a_registered_client(): void {
		global $wpdb;

		$admin      = $this->admin();
		$translator = $this->translator();
		$tool       = $this->device_login( $admin );
		$theirs     = $this->device_login( $translator );
		$their_id   = $this->data( $this->bearer( $theirs['access_token'], 'GET', '/me' ) )['authentication']['connection'];

		// A token without manage cannot end someone else's connection, even for an administrator.
		$narrow = $this->device_login( $admin, 'read write' );
		$this->assert_error( $this->bearer( $narrow['access_token'], 'DELETE', '/connections/' . $their_id ), 403, 'sitechorus_insufficient_scope' );

		$all = $this->data( $this->bearer( $tool['access_token'], 'GET', '/connections', array( 'user' => 'all' ) ) );
		$this->assertCount( 3, $all['items'] );
		$this->assertSame( 200, $this->bearer( $tool['access_token'], 'DELETE', '/connections/' . $their_id )->get_status() );
		$this->assert_error( $this->bearer( $theirs['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );

		// A registered client with a login, then removed with every connection.
		$client = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Agent',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)
		);
		$device = $this->start_device( 'read', $client['client_id'] );
		$this->decide_on_screen( $translator, $device['user_code'] );
		$agent = $this->data( $this->poll( $device['device_code'], $client['client_id'] ) );
		$this->assertSame( 'Agent', $this->data( $this->bearer( $agent['access_token'], 'GET', '/me' ) )['authentication']['client']['name'] );

		$clients = $this->data( $this->bearer( $tool['access_token'], 'GET', '/oauth/clients' ) )['items'];
		$this->assertSame( array( Clients::CLI, Clients::MCP, $client['client_id'] ), array_column( $clients, 'id' ) );
		$this->assertSame( array( true, true, false ), array_column( $clients, 'builtin' ) );
		$this->assertSame( 1, $clients[2]['connections'] );

		$this->assert_error( $this->bearer( $tool['access_token'], 'DELETE', '/oauth/clients/' . Clients::CLI ), 409, 'sitechorus_builtin_client' );
		$this->assert_error( $this->bearer( $tool['access_token'], 'DELETE', '/oauth/clients/unknown' ), 404, 'sitechorus_client_not_found' );

		$preview = $this->data( $this->bearer( $tool['access_token'], 'DELETE', '/oauth/clients/' . $client['client_id'], array( 'dry_run' => true ) ) );
		$this->assertSame( array( 'Remove the tool "Agent" and end its 1 connection.' ), $preview['summary'] );

		$removed = $this->data( $this->bearer( $tool['access_token'], 'DELETE', '/oauth/clients/' . $client['client_id'] ) );
		$this->assertCount( 1, $removed['ended_connections'] );
		$this->assertSame( array( 'Removed the tool "Agent" and ended its 1 connection.' ), $removed['summary'], 'The real call says what it did.' );
		$this->assert_error( $this->bearer( $agent['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );
		$this->assertSame( 'invalid_client', $this->data( $this->form( '/oauth/device', array( 'client_id' => $client['client_id'] ) ) )['error'] );
		$this->assertContains( 'oauth_client_removed', $wpdb->get_col( "SELECT action FROM {$wpdb->prefix}sitechorus_activity" ) );

		$page = $this->data( $this->bearer( $tool['access_token'], 'GET', '/oauth/clients', array( 'limit' => 1 ) ) );
		$this->assertSame( array( Clients::CLI ), array_column( $page['items'], 'id' ) );
		$this->assertSame(
			array( Clients::MCP ),
			array_column(
				$this->data(
					$this->bearer(
						$tool['access_token'],
						'GET',
						'/oauth/clients',
						array(
							'limit'  => 1,
							'cursor' => $page['next_cursor'],
						)
					)
				)['items'],
				'id'
			)
		);
	}

	public function test_ending_connections_needs_write_for_your_own_and_only_manage_for_other_peoples(): void {
		$admin      = $this->admin();
		$translator = $this->translator();
		$manager    = $this->device_login( $admin, 'manage' );
		$theirs     = $this->device_login( $translator );
		$own_id     = $this->data( $this->bearer( $manager['access_token'], 'GET', '/me' ) )['authentication']['connection'];
		$their_id   = $this->data( $this->bearer( $theirs['access_token'], 'GET', '/me' ) )['authentication']['connection'];

		$this->assertSame( 'manage', $manager['scope'] );

		// A token with only `manage` ends another user's connection.
		$dry = $this->bearer( $manager['access_token'], 'DELETE', '/connections/' . $their_id, array( 'dry_run' => true ) );
		$this->assertSame( 200, $dry->get_status() );
		$this->assertSame( 200, $this->bearer( $theirs['access_token'], 'GET', '/me' )->get_status() );

		$ended = $this->bearer( $manager['access_token'], 'DELETE', '/connections/' . $their_id, array(), null, array( 'Idempotency-Key' => 'end-theirs' ) );
		$this->assertSame( 200, $ended->get_status(), (string) wp_json_encode( $ended->get_data() ) );
		$this->assert_error( $this->bearer( $theirs['access_token'], 'GET', '/me' ), 401, 'sitechorus_invalid_token' );

		// The replay runs the same ownership-aware scope check and passes.
		$replay = $this->bearer( $manager['access_token'], 'DELETE', '/connections/' . $their_id, array(), null, array( 'Idempotency-Key' => 'end-theirs' ) );
		$this->assertSame( 200, $replay->get_status() );
		$this->assertSame( 'true', $replay->get_headers()['Idempotent-Replayed'] ?? null );

		// Its own connection needs `write`, which it does not hold.
		$own   = $this->bearer( $manager['access_token'], 'DELETE', '/connections/' . $own_id );
		$error = $this->assert_error( $own, 403, 'sitechorus_insufficient_scope' );
		$this->assertSame( 'write', $error['data']['details']['scope'] );
		$this->assertSame( 'Bearer realm="SiteChorus", error="insufficient_scope", scope="write"', $own->get_headers()['WWW-Authenticate'] );
		$this->assertSame( 200, $this->bearer( $manager['access_token'], 'GET', '/me' )->get_status() );
	}

	public function test_a_replay_is_refused_when_the_caller_lost_manage(): void {
		$admin    = $this->admin();
		$manager  = $this->device_login( $admin, 'read manage' );
		$theirs   = $this->device_login( $this->translator() );
		$their_id = $this->data( $this->bearer( $theirs['access_token'], 'GET', '/me' ) )['authentication']['connection'];

		$this->assertSame( 200, $this->bearer( $manager['access_token'], 'DELETE', '/connections/' . $their_id, array(), null, array( 'Idempotency-Key' => 'end-once' ) )->get_status() );

		( new \WP_User( $admin ) )->set_role( 'editor' );

		$this->assert_error( $this->bearer( $manager['access_token'], 'DELETE', '/connections/' . $their_id, array(), null, array( 'Idempotency-Key' => 'end-once' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_registrations_that_never_log_in_are_removed_after_a_day(): void {
		global $wpdb;

		$unused = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name'   => 'Unused',
					'redirect_uris' => array( 'http://127.0.0.1/cb' ),
				)
			)
		);
		$used   = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Used',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)
		);
		$this->assertSame( 'invalid_redirect_uri', $this->data( $this->api( 'POST', '/oauth/register', array(), array( 'client_name' => 'No redirect' ) ) )['error'], 'The code grant needs a redirect URI.' );

		$device = $this->start_device( 'read', $used['client_id'] );
		$this->decide_on_screen( $this->admin(), $device['user_code'] );
		$this->assertSame( 200, $this->poll( $device['device_code'], $used['client_id'] )->get_status() );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_clients SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ) ) );

		$this->assertNotFalse( wp_next_scheduled( ScheduledEvents::PRUNE_OAUTH ) );
		do_action( ScheduledEvents::PRUNE_OAUTH );

		$this->assertSame( array( $used['client_id'] ), $wpdb->get_col( "SELECT client_id FROM {$wpdb->prefix}sitechorus_oauth_clients" ) );
		$this->assertNotSame( $unused['client_id'], $used['client_id'] );
	}

	public function test_the_daily_cleanup_removes_expired_tokens_codes_and_connections(): void {
		global $wpdb;

		$tokens = $this->device_login( $this->admin() );
		$this->start_device();
		$past = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_tokens SET expires_at = %s", $past ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_connections SET expires_at = %s", $past ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}sitechorus_oauth_codes SET expires_at = %s", $past ) );

		( new TokenIssuer() )->prune();

		foreach ( array( 'oauth_tokens', 'oauth_connections', 'oauth_codes' ) as $table ) {
			$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_{$table}" ), $table );
		}
		$this->assertSame( 'invalid_grant', $this->data( $this->refresh( $tokens['refresh_token'] ) )['error'] );
	}

	public function test_deleting_a_user_removes_their_connections(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/user.php';

		$translator = $this->translator();
		$tokens     = $this->device_login( $translator );
		$other      = $this->device_login( $this->admin() );

		if ( is_multisite() ) {
			wpmu_delete_user( $translator );
		} else {
			wp_delete_user( $translator );
		}

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_connections WHERE user_id = %d", $translator ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_tokens WHERE user_id = %d", $translator ) ) );
		$this->assertSame( 'invalid_grant', $this->data( $this->refresh( $tokens['refresh_token'] ) )['error'] );
		$this->assertSame( 200, $this->bearer( $other['access_token'], 'GET', '/me' )->get_status() );
	}
}
