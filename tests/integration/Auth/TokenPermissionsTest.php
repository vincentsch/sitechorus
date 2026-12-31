<?php
/**
 * Tokens never exceed their scopes or their user, and never leak.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Auth;

use ActionScheduler_Store;
use RuntimeException;
use SiteChorus\Api\Authentication;
use SiteChorus\Api\RestApi;
use SiteChorus\Auth\BearerLogin;
use SiteChorus\Auth\Clients;
use SiteChorus\Auth\Connections;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Tests\Support\OAuthTestCase;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

final class TokenPermissionsTest extends OAuthTestCase {

	public function test_a_token_cannot_exceed_its_scopes(): void {
		$tokens   = $this->device_login( $this->admin(), 'read' );
		$response = $this->bearer( $tokens['access_token'], 'POST', '/editions/en/hide' );

		$error = $this->assert_error( $response, 403, 'sitechorus_insufficient_scope' );
		$this->assertSame( 'manage', $error['data']['details']['scope'] );
		$this->assertSame( 'Bearer realm="SiteChorus", error="insufficient_scope", scope="manage"', $response->get_headers()['WWW-Authenticate'] );
		$this->assertSame( 200, $this->bearer( $tokens['access_token'], 'GET', '/settings' )->get_status() );
	}

	public function test_an_editors_token_does_not_get_the_indexnow_key(): void {
		( new SettingsService() )->update( Actor::system(), array( 'indexnow' => array( 'enabled' => true ) ) );
		$key    = IndexNowState::get()['key'];
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$answer = $this->bearer( $this->device_login( $editor, 'read' )['access_token'], 'GET', '/settings' );

		$this->assertSame( 200, $answer->get_status() );
		$this->assertTrue( $this->data( $answer )['indexnow']['enabled'] );
		$this->assertNull( $this->data( $answer )['indexnow']['key_url'] );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( $answer->get_data() ) );
		$this->assertStringContainsString( $key, (string) $this->data( $this->bearer( $this->device_login( $this->admin() )['access_token'], 'GET', '/settings' ) )['indexnow']['key_url'] );
	}

	public function test_a_read_token_that_follows_a_check_whose_action_was_lost_schedules_it_once(): void {
		( new SeoCheck() )->start( Actor::system() );
		$id = SeoCheckState::get()['running']['id'] ?? '';
		as_unschedule_all_actions( SeoCheck::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP );
		$token = $this->device_login( $this->admin(), 'read' )['access_token'];

		foreach ( array( 'first', 'second' ) as $read ) {
			$answer = $this->bearer( $token, 'GET', '/seo/check' );
			$this->assertSame( 200, $answer->get_status() );
			$this->assertSame( 'queued', $this->data( $answer )['status'] );
			$waiting = as_get_scheduled_actions(
				array(
					'hook'   => SeoCheck::HOOK,
					'args'   => array( $id ),
					'group'  => ScheduledEvents::ACTION_GROUP,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			);
			$this->assertCount( 1, $waiting, "After the {$read} read, one action waits." );
		}
	}

	public function test_a_token_never_exceeds_its_user_even_after_a_role_change(): void {
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin );

		$this->assertSame( 200, $this->bearer( $tokens['access_token'], 'GET', '/activity' )->get_status() );

		// The user becomes an author: the token keeps its scopes but loses the capabilities.
		( new \WP_User( $admin ) )->set_role( 'author' );

		$this->assert_error( $this->bearer( $tokens['access_token'], 'GET', '/activity' ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->bearer( $tokens['access_token'], 'POST', '/editions/en/hide' ), 403, 'sitechorus_forbidden' );
		$this->assertSame( array(), $this->data( $this->bearer( $tokens['access_token'], 'GET', '/me' ) )['capabilities'] );
	}

	public function test_the_translator_role_connects_but_gets_only_what_its_capabilities_allow(): void {
		$translator = $this->translator();
		$tokens     = $this->device_login( $translator );

		$this->assertSame( 'read write translate', $tokens['scope'], 'manage is not granted: the translator does not have it.' );

		$own = self::factory()->post->create(
			array(
				'post_author' => $translator,
				'post_status' => 'draft',
			)
		);
		$this->add_edition( 'de', 'German' );
		$other = self::factory()->post->create(
			array(
				'post_author' => $translator,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( 200, $this->bearer( $tokens['access_token'], 'GET', '/editions' )->get_status() );
		$this->assertSame(
			201,
			$this->bearer(
				$tokens['access_token'],
				'POST',
				'/groups',
				array(),
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => $own,
						),
						array(
							'kind'    => 'post',
							'id'      => $other,
							'edition' => 'de',
						),
					),
				)
			)->get_status()
		);
		$this->assert_error( $this->bearer( $tokens['access_token'], 'POST', '/editions/de/hide' ), 403, 'sitechorus_insufficient_scope' );
		$this->assert_error( $this->bearer( $tokens['access_token'], 'GET', '/activity' ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->bearer( $tokens['access_token'], 'GET', '/connections', array( 'user' => 'all' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_people_without_sitechorus_capabilities_cannot_connect_tools(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$device = $this->start_device();

		$this->assertNull( $this->decide_on_screen( $author, $device['user_code'] ) );
		$this->assertSame( 'authorization_pending', $this->data( $this->poll( $device['device_code'] ) )['error'] );
	}

	public function test_tokens_authenticate_only_sitechorus_routes(): void {
		$tokens = $this->device_login( $this->admin() );

		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/wp/v2/users/me' );
		$request->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );
		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status(), 'Not a general WordPress login.' );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_invalid_tokens_and_missing_logins_get_www_authenticate(): void {
		$invalid = $this->bearer( 'sc_at_' . str_repeat( 'A', 43 ), 'GET', '/editions' );
		$this->assert_error( $invalid, 401, 'sitechorus_invalid_token' );
		$this->assertSame( 'Bearer realm="SiteChorus", error="invalid_token"', $invalid->get_headers()['WWW-Authenticate'] );

		$this->assert_error( $this->bearer( 'not-a-token', 'GET', '/' ), 401, 'sitechorus_invalid_token' );

		wp_set_current_user( 0 );
		$anonymous = $this->api( 'GET', '/editions' );
		$this->assert_error( $anonymous, 401, 'sitechorus_authentication_required' );
		$this->assertSame( 'Bearer realm="SiteChorus"', $anonymous->get_headers()['WWW-Authenticate'] );
	}

	public function test_tokens_need_https_except_on_development_hosts(): void {
		$tokens = $this->device_login( $this->admin() );

		unset( $_SERVER['HTTPS'] );

		$this->assert_error( $this->bearer( $tokens['access_token'], 'GET', '/me' ), 403, 'sitechorus_https_required' );
		$device = $this->form( '/oauth/device', array( 'client_id' => Clients::CLI ) );
		$this->assertSame( 'invalid_request', $this->data( $device )['error'] );
		$this->assertNotContains( 'token', $this->data( $this->api( 'GET', '/' ) )['authentication']['methods'] );

		$local = static fn (): string => 'http://mysite.test';
		add_filter( 'home_url', $local );
		$this->assertSame( 200, $this->bearer( $tokens['access_token'], 'GET', '/me' )->get_status() );
		remove_filter( 'home_url', $local );
	}

	public function test_personal_access_tokens_are_not_issued_over_plain_http(): void {
		global $wpdb;

		$admin = $this->admin();
		$body  = array(
			'name'   => 'Over HTTP',
			'scopes' => array( 'read' ),
		);

		unset( $_SERVER['HTTPS'] );

		// A WordPress login (application password) over plain HTTP.
		$this->login_with_application_password( $admin );
		$refused = $this->api( 'POST', '/tokens', array(), $body );
		$this->assert_error( $refused, 403, 'sitechorus_https_required' );
		$this->assertStringNotContainsString( 'sc_pat_', (string) wp_json_encode( $refused->get_data() ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_tokens" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_connections" ) );

		// Development hosts may use plain HTTP.
		$local = static fn (): string => 'http://mysite.local';
		add_filter( 'home_url', $local );
		$this->assertSame( 201, $this->api( 'POST', '/tokens', array(), $body )->get_status() );
		remove_filter( 'home_url', $local );
	}

	public function test_oauth_errors_use_the_rfc_format(): void {
		$responses = array(
			$this->form( '/oauth/token', array( 'grant_type' => 'refresh_token' ) ),
			$this->form(
				'/oauth/token',
				array(
					'grant_type'    => 'refresh_token',
					'client_id'     => Clients::CLI,
					'refresh_token' => 'nope',
				)
			),
			$this->form( '/oauth/revoke', array( 'client_id' => Clients::CLI ) ),
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name'   => 'x',
					'redirect_uris' => array( 'http://example.com/cb' ),
				)
			),
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name'                => 'x',
					'token_endpoint_auth_method' => 'client_secret_basic',
				)
			),
			$this->form( '/oauth/register', array( 'client_name' => 'x' ) ),
		);
		$expected  = array( 'invalid_client', 'invalid_grant', 'invalid_request', 'invalid_redirect_uri', 'invalid_client_metadata', 'invalid_client_metadata' );

		foreach ( $responses as $index => $response ) {
			$data = $this->data( $response );

			$this->assertSame( $expected[ $index ], $data['error'], (string) wp_json_encode( $data ) );
			$this->assertIsString( $data['error_description'] );
			$this->assertArrayNotHasKey( 'code', $data );
			$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		}

		$this->assertSame(
			200,
			$this->form(
				'/oauth/revoke',
				array(
					'client_id' => Clients::CLI,
					'token'     => 'sc_rt_unknown',
				)
			)->get_status(),
			'Unknown tokens are fine (RFC 7009).'
		);

		$metadata = $this->data( $this->api( 'GET', '/oauth/metadata' ) );
		$this->assertSame( untrailingslashit( home_url() ), $metadata['issuer'] );
		$this->assertSame( array( 'S256' ), $metadata['code_challenge_methods_supported'] );
		$this->assertSame( rest_url( 'sitechorus/v1/oauth/device' ), $metadata['device_authorization_endpoint'] );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-authorize' ), $metadata['authorization_endpoint'] );
	}

	public function test_the_token_device_and_registration_endpoints_are_rate_limited(): void {
		add_filter(
			'sitechorus_oauth_rate_limits',
			static fn (): array => array(
				'token'    => array(
					'ip'     => array( 3, 60 ),
					'client' => array( 100, 60 ),
				),
				'device'   => array(
					'ip'     => array( 2, 60 ),
					'client' => array( 100, 60 ),
				),
				'register' => array( 'ip' => array( 1, 3600 ) ),
			)
		);

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 400, $this->refresh( 'sc_rt_' . str_repeat( 'x', 43 ) )->get_status() );
		}
		$limited = $this->refresh( 'sc_rt_' . str_repeat( 'x', 43 ) );
		$this->assertSame( 429, $limited->get_status() );
		$this->assertSame( 'temporarily_unavailable', $this->data( $limited )['error'] );
		$this->assertGreaterThan( 0, (int) $limited->get_headers()['Retry-After'] );

		$this->start_device();
		$this->start_device();
		$this->assertSame( 429, $this->form( '/oauth/device', array( 'client_id' => Clients::CLI ) )->get_status() );

		$this->assertSame(
			201,
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'One',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)->get_status()
		);
		$this->assertSame(
			429,
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Two',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)->get_status()
		);

		// Another address has its own budget.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
		$this->assertSame( 200, $this->form( '/oauth/device', array( 'client_id' => Clients::CLI ) )->get_status() );
	}

	public function test_a_client_has_its_own_budget_across_addresses(): void {
		add_filter(
			'sitechorus_oauth_rate_limits',
			static fn (): array => array(
				'device' => array(
					'ip'     => array( 100, 60 ),
					'client' => array( 2, 60 ),
				),
			)
		);

		foreach ( array( '198.51.100.1', '198.51.100.2' ) as $address ) {
			$_SERVER['REMOTE_ADDR'] = $address;
			$this->assertSame( 200, $this->form( '/oauth/device', array( 'client_id' => Clients::MCP ) )->get_status() );
		}

		$_SERVER['REMOTE_ADDR'] = '198.51.100.3';
		$this->assertSame( 429, $this->form( '/oauth/device', array( 'client_id' => Clients::MCP ) )->get_status() );
		$this->assertSame( 200, $this->form( '/oauth/device', array( 'client_id' => Clients::CLI ) )->get_status() );
	}

	public function test_tokens_never_appear_in_activity_idempotency_records_or_other_responses(): void {
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin );
		$this->login_with_application_password( $admin );
		$pat = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'CI',
					'scopes' => array( 'read', 'manage' ),
				)
			)
		)['token'];
		wp_set_current_user( 0 );

		$refreshed = $this->data( $this->refresh( $tokens['refresh_token'] ) );

		// Writes with idempotency keys, made with the tokens.
		$this->assertSame(
			201,
			$this->bearer(
				$refreshed['access_token'],
				'POST',
				'/editions',
				array(),
				array(
					'id'       => 'de',
					'language' => 'de',
					'locale'   => 'de_DE',
					'name'     => 'German',
				),
				array( 'Idempotency-Key' => 'create-de' )
			)->get_status()
		);
		$this->assertSame( 200, $this->bearer( $pat, 'POST', '/editions/de/launch', array(), null, array( 'Idempotency-Key' => 'launch-de' ) )->get_status() );

		$outputs = array(
			$this->table_dump( 'activity' ),
			$this->table_dump( 'idempotency' ),
			$this->table_dump( 'oauth_tokens' ),
			$this->table_dump( 'oauth_connections' ),
			$this->table_dump( 'oauth_codes' ),
			(string) wp_json_encode( $this->data( $this->bearer( $pat, 'GET', '/me' ) ) ),
			(string) wp_json_encode( $this->data( $this->bearer( $pat, 'GET', '/connections', array( 'user' => 'all' ) ) ) ),
			(string) wp_json_encode( $this->data( $this->bearer( $pat, 'GET', '/activity', array( 'limit' => 200 ) ) ) ),
			(string) wp_json_encode( $this->data( $this->bearer( $pat, 'GET', '/' ) ) ),
		);

		foreach ( array( $tokens['access_token'], $tokens['refresh_token'], $refreshed['access_token'], $refreshed['refresh_token'], $pat ) as $secret ) {
			foreach ( $outputs as $output ) {
				$this->assertStringNotContainsString( $secret, $output );
				$this->assertStringNotContainsString( substr( $secret, -43 ), $output );
			}
		}

		$this->assertSame( 2, substr_count( $this->table_dump( 'idempotency' ), '"state":"done"' ), 'Both writes were stored, keyed to their connection.' );
	}

	public function test_idempotency_keys_of_token_requests_belong_to_the_connection(): void {
		$admin  = $this->admin();
		$first  = $this->device_login( $admin );
		$second = $this->device_login( $admin );
		$body   = array(
			'id'       => 'de',
			'language' => 'de',
			'locale'   => 'de_DE',
			'name'     => 'German',
		);

		$this->assertSame( 201, $this->bearer( $first['access_token'], 'POST', '/editions', array(), $body, array( 'Idempotency-Key' => 'same-key' ) )->get_status() );

		$replay = $this->bearer( $first['access_token'], 'POST', '/editions', array(), $body, array( 'Idempotency-Key' => 'same-key' ) );
		$this->assertSame( 'true', $replay->get_headers()['Idempotent-Replayed'] ?? null );

		// The same user with another connection does not see the first connection's result.
		$other = $this->bearer( $second['access_token'], 'POST', '/editions', array(), $body, array( 'Idempotency-Key' => 'same-key' ) );
		$this->assert_error( $other, 409, 'sitechorus_edition_exists' );
		$this->assertArrayNotHasKey( 'Idempotent-Replayed', $other->get_headers() );
	}

	public function test_discovery_reports_the_metadata_and_whether_the_authorization_header_arrived(): void {
		$without = $this->data( $this->api( 'GET', '/' ) );
		$this->assertFalse( $without['authentication']['authorization_header'] );
		$this->assertSame( rest_url( 'sitechorus/v1/oauth/metadata' ), $without['authentication']['oauth_metadata'] );
		$this->assertContains( 'token', $without['authentication']['methods'] );

		$with = $this->data( $this->api( 'GET', '/', array(), null, array( 'Authorization' => 'SiteChorus-Probe' ) ) );
		$this->assertTrue( $with['authentication']['authorization_header'] );
		$this->assertFalse( $with['authentication']['authenticated'] );

		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'SiteChorus-Probe';
		$this->assertTrue( $this->data( $this->api( 'GET', '/' ) )['authentication']['authorization_header'] );
	}

	public function test_a_bearer_token_in_redirect_http_authorization_logs_in(): void {
		$tokens = $this->device_login( $this->admin() );

		wp_set_current_user( 0 );
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['access_token'];

		$this->assertSame( 'token', $this->data( $this->api( 'GET', '/me' ) )['authentication']['method'] );
	}

	public function test_only_people_with_connect_capability_see_the_scopes_they_could_grant(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertTrue( user_can( $editor, Capabilities::TRANSLATE ) );

		$tokens = $this->device_login( $editor );
		$this->assertSame( 'read write translate', $tokens['scope'] );
	}

	public function test_a_tokens_login_ends_with_its_own_request(): void {
		$tokens = $this->device_login( $this->admin(), 'read' );
		wp_set_current_user( 0 );

		// The token's request, and the process goes on, as when a route allows batching or a plugin chains requests.
		$me = $this->api( 'GET', '/me', array(), null, array( 'Authorization' => 'Bearer ' . $tokens['access_token'] ) );
		$this->assertSame( 'token', $this->data( $me )['authentication']['method'] );

		// A later request to another route runs without the token's user, so a read token never counts as a WordPress login there.
		$listed = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) );
		$this->assertSame( 401, $listed->get_status() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertNull( Authentication::token() );

		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/sitechorus/get-status/run' ) )->get_status() );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status() );

		// A publishing tool's request right after a token's: the site's filter for its language is asked about nobody, and WordPress refuses the post.
		$asked = array();
		add_filter(
			'sitechorus_rest_edition',
			static function ( mixed $edition, WP_REST_Request $request, WP_User $user ) use ( &$asked ): mixed {
				$asked[] = $user->ID;

				return $edition;
			},
			10,
			3
		);
		$me = $this->api( 'GET', '/me', array(), null, array( 'Authorization' => 'Bearer ' . $tokens['access_token'] ) );
		$this->assertSame( 'token', $this->data( $me )['authentication']['method'] );
		$post = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$post->set_param( 'title', 'From a publishing tool' );
		$this->assertSame( 401, rest_do_request( $post )->get_status() );
		$this->assertSame( array( 0 ), $asked );
	}

	public function test_a_request_from_inside_the_tokens_request_keeps_its_user(): void {
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin, 'read' );
		wp_set_current_user( 0 );

		// A route of the namespace that asks WordPress for another route while it runs, as a plugin may.
		register_rest_route(
			RestApi::NAMESPACE,
			'/asks-another-route',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn (): WP_REST_Response => rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) ),
			)
		);

		$request = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/asks-another-route' );
		$request->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );
		$nested = rest_ensure_response( $this->server->dispatch( $request ) );

		$this->assertSame( 200, $nested->get_status(), (string) wp_json_encode( $nested->get_data() ) );
		$this->assertSame( $admin, $nested->get_data()['id'] );

		// Once the token's request has finished, the next one starts without its user.
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status() );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_a_tokens_request_that_fails_does_not_leave_its_user_to_the_next_request(): void {
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin, 'read' );
		wp_set_current_user( 0 );

		// A route of the namespace that asks WordPress for another route and then fails, as a plugin's may.
		$inside = array();
		register_rest_route(
			RestApi::NAMESPACE,
			'/fails',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () use ( &$inside ): never {
					$inside[] = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_data()['id'] ?? 0;

					throw new RuntimeException( 'The route failed.' );
				},
			)
		);

		// Whoever runs several requests in one process catches the failure and goes on.
		$request = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/fails' );
		$request->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );

		try {
			rest_do_request( $request );
			$this->fail( 'The route throws.' );
		} catch ( RuntimeException $failure ) {
			$this->assertSame( 'The route failed.', $failure->getMessage() );
		}

		$this->assertSame( array( $admin ), $inside, 'Until it failed, the request dispatched from inside it had the token\'s user.' );

		// The next request carries no token: it is nobody's, on a WordPress route and on an own one.
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertNull( Authentication::token() );

		try {
			rest_do_request( $request );
			$this->fail( 'The route throws.' );
		} catch ( RuntimeException $failure ) {
			unset( $failure );
		}

		$this->assert_error( $this->api( 'GET', '/me' ), 401, 'sitechorus_authentication_required' );
		$this->assertSame( 0, get_current_user_id() );

		// A request with a token still logs in afterwards, and one dispatched from inside it keeps its user.
		$me = $this->api( 'GET', '/me', array(), null, array( 'Authorization' => 'Bearer ' . $tokens['access_token'] ) );
		$this->assertSame( 'token', $this->data( $me )['authentication']['method'] );

		register_rest_route(
			RestApi::NAMESPACE,
			'/asks-another-route',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn (): WP_REST_Response => rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) ),
			)
		);
		$asks = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/asks-another-route' );
		$asks->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );
		$nested = rest_ensure_response( rest_do_request( $asks ) );
		$this->assertSame( 200, $nested->get_status(), (string) wp_json_encode( $nested->get_data() ) );
		$this->assertSame( $admin, $nested->get_data()['id'] );
	}

	public function test_a_failed_tokens_request_that_is_tried_again_has_its_token_checked_again(): void {
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin, 'read' );
		wp_set_current_user( 0 );

		$runs = 0;
		register_rest_route(
			RestApi::NAMESPACE,
			'/fails',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () use ( &$runs ): never {
					++$runs;

					throw new RuntimeException( 'The route failed.' );
				},
			)
		);

		$request = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/fails' );
		$request->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );

		try {
			rest_do_request( $request );
			$this->fail( 'The route throws.' );
		} catch ( RuntimeException $failure ) {
			unset( $failure );
		}

		// The tool is disconnected before a worker tries the very same request again.
		foreach ( ( new OAuthConnectionsTable() )->ids_for_user( $admin ) as $connection ) {
			( new Connections() )->end( Actor::system(), $connection );
		}

		$again = rest_ensure_response( rest_do_request( $request ) );
		$this->assertSame( 401, $again->get_status() );
		$this->assertSame( 'sitechorus_invalid_token', $again->get_data()['code'] );
		$this->assertSame( 1, $runs, 'The route did not run a second time.' );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertNull( Authentication::token() );
	}

	public function test_an_ability_a_plugin_runs_during_or_after_a_tokens_request_runs_for_nobody(): void {
		$admin  = $this->admin();
		$tokens = $this->device_login( $admin, 'read' );
		wp_set_current_user( 0 );

		// A route of the namespace whose callback runs an ability, as a plugin may.
		register_rest_route(
			RestApi::NAMESPACE,
			'/runs-an-ability',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function (): WP_REST_Response {
					$answer = wp_get_ability( 'sitechorus/get-status' )->execute();

					return new WP_REST_Response( is_wp_error( $answer ) ? $answer->get_error_code() : 'ran' );
				},
			)
		);

		$request = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/runs-an-ability' );
		$request->set_header( 'Authorization', 'Bearer ' . $tokens['access_token'] );
		$during = rest_ensure_response( $this->server->dispatch( $request ) );

		$this->assertSame( 200, $during->get_status() );
		$this->assertSame( 'ability_invalid_permissions', $during->get_data() );

		// After the token's request, its user is still the current one until the next request starts.
		$this->assertSame( $admin, get_current_user_id() );
		$this->assertNotNull( Authentication::token() );
		$after = wp_get_ability( 'sitechorus/get-status' )->execute();
		$this->assertWPError( $after );
		$this->assertSame( 'ability_invalid_permissions', $after->get_error_code() );

		// The same person logged in to WordPress runs it.
		BearerLogin::forget();
		wp_set_current_user( $admin );
		$this->assertNotWPError( wp_get_ability( 'sitechorus/get-status' )->execute() );
	}
}
