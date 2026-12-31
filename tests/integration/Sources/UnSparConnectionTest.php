<?php
/**
 * Connecting UnSpar by OAuth and with a team key, its tokens, and the end of a connection.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sources;

use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\UnSparCallbackScreen;
use SiteChorus\Jobs\NamedLock;
use SiteChorus\Runtime\Uninstaller;
use SiteChorus\Security\SecretBox;
use SiteChorus\Sources\UnSpar\Address;
use SiteChorus\Sources\UnSpar\Client;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingApprovals;
use SiteChorus\Sources\UnSpar\ReturnAddress;
use SiteChorus\Tests\Support\FakeUnSpar;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\UnSparTestCase;

final class UnSparConnectionTest extends UnSparTestCase {

	public function test_connecting_reads_the_metadata_registers_the_site_once_and_answers_the_approval_address(): void {
		$url    = $this->start();
		$params = FakeUnSpar::query( $url );

		$this->assertStringStartsWith( 'https://app.unspar.com/mcp/oauth/authorize?', $url, 'The endpoint comes from the metadata.' );
		$this->assertSame( 'code', $params['response_type'] );
		$this->assertSame( 'translations', $params['scope'] );
		$this->assertSame( 'S256', $params['code_challenge_method'] );
		$this->assertSame( 'https://app.unspar.com/api/v1', $params['resource'] );
		$this->assertSame( 'en_US', $params['ui_locales'] );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-unspar-callback' ), $params['redirect_uri'] );
		$this->assertTrue( PendingApprovals::is_state( $params['state'] ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $params['code_challenge'] );

		$registration = $this->unspar->requests_to( '#^/mcp/oauth/register$#' );
		$this->assertCount( 1, $registration );
		$this->assertSame(
			array(
				'client_name'                => 'SiteChorus on ' . get_bloginfo( 'name' ),
				'redirect_uris'              => array( 'https://example.org/wp-admin/admin.php?page=sitechorus-unspar-callback' ),
				'token_endpoint_auth_method' => 'none',
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'scope'                      => 'translations',
			),
			$registration[0]['body']
		);

		foreach ( $this->unspar->requests as $request ) {
			$this->assertSame( 15, $request['timeout'] );
			$this->assertSame( 'SiteChorus/' . SITECHORUS_VERSION . '; example.org', $request['user_agent'] );
		}

		// Connecting again issues a new state, without registering or reading the metadata again.
		$again = FakeUnSpar::query( $this->start() );
		$this->assertNotSame( $params['state'], $again['state'] );
		$this->assertSame( $params['client_id'], $again['client_id'] );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/mcp/oauth/register$#' ) );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/\.well-known/#' ) );
		$this->assertCount( 0, $this->unspar->requests_to( '#^/api/#' ), 'Starting contacts no API.' );
	}

	public function test_coming_back_approved_registers_the_site_reads_the_account_and_returns_to_the_card(): void {
		$this->add_edition( 'de', 'German' );

		$outcome = $this->connect_by_oauth();

		$this->assertSame( 'Connected to UnSpar (Birkenhof). 25 credits.', $outcome['message'] );
		$this->assertTrue( $outcome['resume'] );
		$this->assertSame(
			SettingsScreen::url(
				array(
					'tab'    => 'sources',
					'notice' => 'unspar_connected',
				)
			),
			UnSparCallbackScreen::back_url()
		);

		$exchange = $this->unspar->requests_to( '#^/mcp/oauth/token$#' )[0]['body'];
		$this->assertSame( 'authorization_code', $exchange['grant_type'] );
		$this->assertSame( 'https://app.unspar.com/api/v1', $exchange['resource'] );
		$this->assertTrue( isset( $exchange['code_verifier'], $exchange['redirect_uri'], $exchange['client_id'] ) );

		$register = $this->unspar->requests_to( '#^/api/v1/connected-sites$#' )[0];
		$this->assertSame( 'access', $register['auth'] );
		$this->assertNotSame( '', $register['idempotency_key'] );
		$this->assertSame( 'https://example.org', $register['body']['url'] );
		$this->assertSame( get_bloginfo( 'name' ), $register['body']['name'] );
		$this->assertSame( SITECHORUS_VERSION, $register['body']['plugin_version'] );
		$this->assertSame( SettingsScreen::url( array( 'tab' => 'sources' ) ), $register['body']['admin_url'] );
		$this->assertSame(
			array(
				array(
					'id'       => 'en',
					'language' => 'en',
					'name'     => 'English',
					'main'     => true,
				),
				array(
					'id'       => 'de',
					'language' => 'de',
					'name'     => 'German',
					'main'     => false,
				),
			),
			array_map( static fn ( array $edition ): array => array_intersect_key( $edition, array_flip( array( 'id', 'language', 'name', 'main' ) ) ), $register['body']['editions'] )
		);
		$this->assertSame( array( '/api/v1/connected-sites', '/api/v1/whoami' ), array_slice( array_column( $this->unspar->requests_to( '#^/api/#' ), 'path' ), 0, 2 ) );

		$stored = (array) $this->stored();
		$this->assertSame( Connection::KIND_OAUTH, $stored['kind'] );
		$this->assertSame( 'https://example.org', $stored['site_url'] );
		$this->assertSame( $this->admin, $stored['user_id'] );
		$this->assertStringStartsWith( 'sb1:', $stored['access_token'] );
		$this->assertNotContains( ( new SecretBox() )->open( $stored['access_token'] ), array( null, '' ) );

		$item = $this->unspar_item();
		$this->assertTrue( $item['ready'] );
		$this->assertSame( 'Birkenhof', $item['team'] );
		$this->assertSame( 25, $item['credits'] );
		$this->assertSame(
			array(
				'left'  => 3200,
				'total' => 5000,
			),
			$item['allowance_words']
		);
		$this->assertSame(
			array(
				'words'   => 12400,
				'credits' => 7,
			),
			$item['usage_this_month']
		);
		$this->assertSame( 'economy', $item['quality'] );
		$this->assertSame( 'oauth', $item['connection']['kind'] );
		$this->assertSame(
			array(
				'id'   => $this->admin,
				'name' => 'Lena Hartmann',
			),
			$item['connection']['approved_by']
		);
		$this->assertNotNull( $item['connection']['approved_at'] );
		$this->assertNotNull( $item['connection']['expires_at'] );
		$this->assertNull( $item['connection']['ended'] );
		$this->assertTrue( $item['runnable'], 'Runs translate with UnSpar, so the Translate dialog offers it.' );

		$this->assertSame( 'Connected UnSpar (Birkenhof).', $this->activity()[0]['message'] );
	}

	public function test_a_cancel_in_unspar_connects_nothing_and_goes_back(): void {
		$outcome = $this->come_back( $this->unspar->deny( $this->start( array( 'screen' => 'overview' ) ) ) );

		$this->assertSame( 'cancelled', $outcome['outcome'] );
		$this->assertSame( 'You cancelled in UnSpar. Nothing was connected.', $outcome['message'] );
		$this->assertSame( 'overview', $outcome['return']['screen'] );
		$this->assertNull( $this->stored() );
		$this->assertCount( 0, $this->unspar->requests_to( '#^/mcp/oauth/token$#' ) );
	}

	public function test_an_unknown_used_old_or_foreign_state_or_another_issuer_exchanges_nothing(): void {
		$expired = 'This approval has expired. Connect again from here.';

		// Unknown.
		$this->assertSame(
			$expired,
			$this->come_back(
				array(
					'code'  => 'abc',
					'state' => PendingApprovals::new_state(),
					'iss'   => 'https://app.unspar.com',
				)
			)['message']
		);

		// Another person's.
		$approved = $this->unspar->approve( $this->start() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( $expired, $this->come_back( $approved )['message'] );
		wp_set_current_user( $this->admin );

		// Another issuer (RFC 9207).
		$this->assertSame( $expired, $this->come_back( array( 'iss' => 'https://evil.example' ) + $approved )['message'] );
		$this->assertCount( 0, $this->unspar->requests_to( '#^/mcp/oauth/token$#' ) );

		// Older than ten minutes.
		$old                  = $this->unspar->approve( $this->start() );
		$key                  = PendingApprovals::PREFIX . $old['state'];
		$value                = get_transient( $key );
		$value['created_at'] -= 11 * MINUTE_IN_SECONDS;
		set_transient( $key, $value, 600 );
		$this->assertSame( $expired, $this->come_back( $old )['message'] );
		$this->assertCount( 0, $this->unspar->requests_to( '#^/mcp/oauth/token$#' ), 'Nothing is exchanged.' );

		// Used once already.
		$fresh = $this->unspar->approve( $this->start() );
		$this->assertSame( 'connected', $this->come_back( $fresh )['outcome'] );
		$this->assertSame( $expired, $this->come_back( $fresh )['message'] );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/mcp/oauth/token$#' ) );
	}

	public function test_a_plain_visit_from_unspars_back_link_changes_nothing_and_shows_the_card(): void {
		$this->assertSame( 'nothing', $this->come_back( array() )['outcome'] );
		$this->assertSame( SettingsScreen::url( array( 'tab' => 'sources' ) ), UnSparCallbackScreen::handle() );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_an_approval_bound_to_another_site_forgets_the_new_tokens(): void {
		$this->unspar->fail( '#^/api/v1/connected-sites$#', 409 );

		$outcome = $this->come_back( $this->unspar->approve( $this->start() ) );

		$this->assertSame( 'conflict', $outcome['outcome'] );
		$this->assertSame( 'This UnSpar approval belongs to another site. Connect again from here.', $outcome['message'] );
		$this->assertNull( $this->stored() );
	}

	public function test_the_site_registers_again_after_it_moved_or_unspar_forgot_the_client(): void {
		$first = FakeUnSpar::query( $this->start() )['client_id'];

		// A move changes both addresses.
		update_option( 'home', 'https://www.example.org' );
		update_option( 'siteurl', 'https://www.example.org' );
		$moved = FakeUnSpar::query( $this->start() );
		$this->assertNotSame( $first, $moved['client_id'] );
		$this->assertSame( 'https://www.example.org/wp-admin/admin.php?page=sitechorus-unspar-callback', $moved['redirect_uri'] );

		// UnSpar answers invalid_client on the exchange: the next connect registers again.
		$approved = $this->unspar->approve( $this->start() );
		unset( $this->unspar->state['clients'][ $moved['client_id'] ] );
		$this->assertSame( 'failed', $this->come_back( $approved )['outcome'] );
		$this->assertNotSame( $moved['client_id'], FakeUnSpar::query( $this->start() )['client_id'] );
		$this->assertCount( 3, $this->unspar->requests_to( '#^/mcp/oauth/register$#' ) );
	}

	public function test_a_site_whose_admin_is_on_another_host_is_refused_before_unspar_and_connects_with_a_key(): void {
		update_option( 'siteurl', 'https://admin.example.org' );

		$error = $this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ), 409, 'sitechorus_unspar_address_mismatch' );
		$this->assertSame( 'The one-click connection needs the site and its admin on one address. This site is at example.org, but its admin is at admin.example.org. Paste a team API key instead.', $error['message'] );
		$this->assertSame(
			array(
				'site'  => 'example.org',
				'admin' => 'admin.example.org',
			),
			$error['data']['details']
		);
		$this->assertSame( 'Send a team API key as api_key instead.', $error['data']['next_step']['text'] );
		$this->assertSame( array(), $this->unspar->requests, 'Refused before any call to UnSpar.' );
		$this->assertSame( array(), HttpRecorder::urls() );

		// Another port is another address.
		update_option( 'siteurl', 'https://example.org:8443' );
		$this->assertSame( 'example.org:8443', $this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ), 409, 'sitechorus_unspar_address_mismatch' )['data']['details']['admin'] );

		// A team key connects such a site.
		update_option( 'siteurl', 'https://admin.example.org' );
		$this->assertTrue( $this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ) ) )['source']['ready'] );
		$this->assertSame( Connection::KIND_KEY, $this->stored()['kind'] ?? null );
	}

	public function test_a_connected_site_is_never_checked_and_keeps_working(): void {
		$this->connect_by_oauth();
		update_option( 'siteurl', 'https://admin.example.org' );

		$this->assertTrue( $this->unspar_item()['ready'] );
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['ok'], 'UnSpar checks only the first registration of an approval.' );
	}

	public function test_the_same_host_in_another_spelling_or_scheme_is_one_address(): void {
		foreach ( array(
			array( 'http://example.org', 'https://example.org' ),
			array( 'https://Example.ORG.', 'https://example.org' ),
			array( 'https://example.org:443', 'https://example.org' ),
			array( 'https://example.org', 'https://example.org/wordpress' ),
		) as $addresses ) {
			update_option( 'home', $addresses[0] );
			update_option( 'siteurl', $addresses[1] );

			$this->assertStringStartsWith( 'https://app.unspar.com/mcp/oauth/authorize?', $this->start(), implode( ' and ', $addresses ) );
		}
	}

	public function test_a_site_address_changed_while_an_approval_waits_ends_in_the_conflict_without_unspars_text(): void {
		$approved = $this->unspar->approve( $this->start() );

		// The site moves to another host after the person approved.
		update_option( 'home', 'https://www.example.org' );
		$outcome = $this->come_back( $approved );

		$refused = $this->unspar->requests_to( '#^/api/v1/connected-sites$#' );
		$this->assertCount( 1, $refused );
		$this->assertSame( 'https://www.example.org', $refused[0]['body']['url'] );
		$this->assertSame( 'conflict', $outcome['outcome'] );
		$this->assertSame( 'This UnSpar approval belongs to another site. Connect again from here.', $outcome['message'] );
		$this->assertStringNotContainsString( 'approved for', (string) wp_json_encode( $outcome ) );
		$this->assertNull( $this->stored() );
	}

	public function test_the_site_record_is_registered_again_at_the_next_check_after_a_language_changed(): void {
		$this->connect_by_oauth();
		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/connected-sites$#' ) );

		$this->add_edition( 'fr', 'French', false );
		$this->assertCount( 1, $this->unspar->requests_to( '#^/api/v1/connected-sites$#' ), 'Nothing is sent when the language changes.' );

		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['ok'] );
		$registrations = $this->unspar->requests_to( '#^/api/v1/connected-sites$#' );
		$this->assertCount( 2, $registrations );
		$this->assertContains( 'fr', array_column( $registrations[1]['body']['editions'], 'id' ) );

		$this->data( $this->api( 'POST', '/sources/unspar/test' ) );
		$this->assertCount( 2, $this->unspar->requests_to( '#^/api/v1/connected-sites$#' ), 'An unchanged record is not sent again.' );
	}

	public function test_a_team_key_connects_and_is_never_shown_again(): void {
		$key     = $this->unspar->add_key();
		$changed = $this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ) );

		$this->assertTrue( $changed['changed'] );
		$this->assertTrue( $changed['source']['ready'] );
		$this->assertSame( 'key', $changed['source']['connection']['kind'] );
		$this->assertNull( $changed['source']['connection']['expires_at'] );
		$this->assertSame( 'Birkenhof', $changed['source']['team'] );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( $changed ) );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( get_option( Connection::OPTION ) ) );
		$this->assertSame( 'key', $this->unspar->requests_to( '#^/api/v1/whoami$#' )[0]['auth'] );
		$this->assertSame( array( '/api/v1/whoami', '/api/v1/connected-sites' ), array_slice( array_column( $this->unspar->requests_to( '#^/api/#' ), 'path' ), 0, 2 ), 'whoami comes first with a key.' );
		$this->assertSame( 'Connected UnSpar (Birkenhof) with a team key.', $this->activity()[0]['message'] );
		$this->assertSame( array( 'api_key' ), $changed['fields'] );
		$this->assertSame( array( 'Connected UnSpar (Birkenhof) with a team key.' ), $changed['summary'], 'The answer says what Activity says.' );

		// A dry run contacts nobody.
		$requests = count( $this->unspar->requests );
		$dry_run  = $this->data(
			$this->api(
				'PATCH',
				'/sources/unspar',
				array(),
				array(
					'api_key' => $key,
					'dry_run' => true,
				)
			)
		);
		$this->assertTrue( $dry_run['changed'] );
		$this->assertSame( array( 'Would connect UnSpar with a team key.' ), $dry_run['summary'] );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( $dry_run ) );
		$this->assertCount( $requests, $this->unspar->requests );
	}

	public function test_a_quality_change_is_named_in_the_answer_and_in_fields(): void {
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ) ) );

		$dry_run = $this->data(
			$this->api(
				'PATCH',
				'/sources/unspar',
				array(),
				array(
					'quality' => 'standard',
					'dry_run' => true,
				)
			)
		);
		$this->assertSame( array( 'quality' ), $dry_run['fields'] );
		$this->assertSame( array( 'Would set the quality of UnSpar to Standard.' ), $dry_run['summary'] );

		$changed = $this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'quality' => 'standard' ) ) );
		$this->assertTrue( $changed['changed'] );
		$this->assertSame( array( 'quality' ), $changed['fields'] );
		$this->assertSame( array( 'Set the quality of UnSpar to Standard.' ), $changed['summary'] );

		$again = $this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'quality' => 'standard' ) ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array(), $again['fields'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );
	}

	public function test_a_refused_key_or_one_that_may_not_register_sites_stores_nothing(): void {
		foreach ( array( 'usk_unknown', $this->unspar->add_key( 'read_only' ), 'with space' ) as $key ) {
			$this->assert_error( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ), 400, 'sitechorus_unspar_key_invalid' );
		}

		$this->assertNull( $this->stored() );
		$this->assertCount( 0, $this->unspar->requests_to( '#^/api/v1/connected-sites$#' ) );
		$this->assertStringContainsString( 'Translations (SiteChorus)', $this->assert_error( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => 'usk_unknown' ) ), 400, 'sitechorus_unspar_key_invalid' )['message'] );
	}

	public function test_a_key_replaces_an_oauth_connection_and_an_http_site_sends_an_http_admin_address(): void {
		$this->connect_by_oauth();
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ) ) );

		$this->assertSame( Connection::KIND_KEY, $this->stored()['kind'] ?? null );
		$this->assertTrue( current( $this->unspar->state['authorizations'] )['revoked'], 'UnSpar ends the OAuth connection.' );

		$this->use_http();
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ) ) );
		$registrations = $this->unspar->requests_to( '#^/api/v1/connected-sites$#' );
		$this->assertSame( 'http://example.org/wp-admin/admin.php?page=sitechorus-settings&tab=sources', end( $registrations )['body']['admin_url'] );

		// An admin on another host than the site leaves admin_url out.
		update_option( 'siteurl', 'http://admin.example.org' );
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ) ) );
		$registrations = $this->unspar->requests_to( '#^/api/v1/connected-sites$#' );
		$this->assertArrayNotHasKey( 'admin_url', end( $registrations )['body'] );
	}

	public function test_a_token_close_to_its_expiry_or_refused_is_refreshed_once_with_the_resource(): void {
		$this->connect_by_oauth();

		( new Connection() )->update( array( 'access_expires_at' => time() + 30 ) );
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['ok'] );
		$refreshes = $this->refreshes();
		$this->assertCount( 1, $refreshes );
		$this->assertSame( 'https://app.unspar.com/api/v1', $refreshes[0]['body']['resource'] );
		$this->assertGreaterThan( time() + 800, $this->stored()['access_expires_at'] ?? 0 );

		// A 401 refreshes once and repeats the call.
		$this->unspar->expire_access_tokens();
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['ok'] );
		$this->assertCount( 2, $this->refreshes() );
	}

	public function test_two_refreshes_at_the_same_moment_end_with_one_valid_pair(): void {
		$this->connect_by_oauth();

		$stale = (string) ( $this->stored()['access_token'] ?? '' );
		$first = ( new Client() )->refresh( $stale );

		// The second request read the same tokens before the first one stored its pair.
		$second = ( new Client() )->refresh( $stale );

		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->refreshes(), 'Only one refresh reaches UnSpar; a second would reuse a rotated refresh token.' );
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['ok'] );
	}

	public function test_a_refresh_waits_for_the_lock_and_gives_up_without_a_call(): void {
		$this->connect_by_oauth();

		// Another request holds the lock, on its own database connection.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $GLOBALS['wpdb']->base_prefix );
		// On a network the prefix is the site's only once the site is set, as in a real request.
		$other->set_blog_id( get_current_blog_id() );
		$held = new NamedLock( 'unspar', 0, $other );
		$this->assertTrue( $held->acquire( 'refresh' ) );
		$busy = new NamedLock( 'unspar', 0 );

		try {
			( new Client( null, null, null, $busy ) )->refresh( (string) ( $this->stored()['access_token'] ?? '' ) );
			$this->fail( 'A refresh without the lock must not go on.' );
		} catch ( \SiteChorus\Sources\SourceFailure $failure ) {
			$this->assertSame( 'sitechorus_unspar_unreachable', $failure->error_code );
		}

		$held->release( 'refresh' );
		$this->assertCount( 0, $this->refreshes() );
	}

	public function test_an_expired_connection_ends_once_with_its_reason_and_makes_no_further_call(): void {
		$this->connect_by_oauth();
		$this->unspar->expire_connections();
		( new Connection() )->update( array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );

		$tested = $this->data( $this->api( 'POST', '/sources/unspar/test' ) );

		$this->assertFalse( $tested['ok'] );
		$this->assertSame( 'Connect again in Translation sources.', $tested['message'] );
		$this->assertSame( 'connection_ended', $tested['source']['reason'] );
		$this->assertSame( 'expired', $tested['source']['connection']['ended']['why'] );
		$this->assertSame( 'Birkenhof', $tested['source']['team'], 'The facts stay for the card.' );
		$this->assertNull( $this->stored(), 'The tokens are forgotten.' );
		$this->assertSame( 'Found that the UnSpar connection ended because it was not used for 30 days.', $this->activity()[0]['message'] );
		$this->assertSame( 'source_connection_ended', $this->activity()[0]['action'] );

		$requests = count( $this->unspar->requests );
		$this->data( $this->api( 'POST', '/sources/unspar/test' ) );
		$this->assertCount( $requests, $this->unspar->requests, 'An ended connection makes no call.' );
		$this->assertCount( 1, array_filter( $this->activity(), static fn ( array $entry ): bool => 'source_connection_ended' === $entry['action'] ) );
	}

	public function test_a_connection_ended_in_unspar_or_a_rejected_key_says_so(): void {
		$this->connect_by_oauth();
		$this->unspar->revoke_connections();

		$this->assertSame( 'revoked', $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['source']['connection']['ended']['why'] );
		$this->assertSame( 'Found that the UnSpar connection was ended in UnSpar.', $this->activity()[0]['message'] );

		$key = $this->unspar->add_key();
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ) );
		$this->unspar->revoke_key( $key );
		$ended = $this->data( $this->api( 'POST', '/sources/unspar/test' ) )['source'];
		$this->assertSame( array( 'key', 'revoked' ), array( $ended['connection']['kind'], $ended['connection']['ended']['why'] ) );
		$this->assertSame( 'Found that UnSpar no longer accepts the saved key.', $this->activity()[0]['message'] );
	}

	public function test_secrets_that_cannot_be_opened_end_the_connection_without_a_call(): void {
		$this->connect_by_oauth();

		$other = new SecretBox( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) );
		( new Connection() )->update(
			array(
				'access_token'  => $other->seal( 'acc_x' ),
				'refresh_token' => $other->seal( 'ref_x' ),
			)
		);
		$requests = count( $this->unspar->requests_to( '#^/api/#' ) );

		$tested = $this->data( $this->api( 'POST', '/sources/unspar/test' ) );

		$this->assertSame( 'secrets_unreadable', $tested['source']['connection']['ended']['why'] );
		$this->assertCount( $requests, $this->unspar->requests_to( '#^/api/#' ) );
		$this->assertStringContainsString( 'security keys changed', $this->activity()[0]['message'] );
	}

	public function test_a_copied_site_never_uses_the_original_connection(): void {
		$this->connect_by_oauth();

		// The copy has other salts too: the address is compared before any secret is opened.
		$other = new SecretBox( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) );
		( new Connection() )->update( array( 'access_token' => $other->seal( 'acc_x' ) ) );
		update_option( 'home', 'https://staging.example.org' );
		update_option( 'siteurl', 'https://staging.example.org' );
		$this->unspar->requests = array();

		$item = $this->unspar_item();
		$this->assertSame( array( false, 'other_site', 'Connect again for this site.' ), array( $item['ready'], $item['reason'], $item['next_step'] ) );
		$this->assertSame( 'https://example.org', $item['connection']['site_url'] );

		$tested = $this->data( $this->api( 'POST', '/sources/unspar/test' ) );
		$this->assertSame( 'other_site', $tested['source']['reason'] );

		$disconnected = $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) );
		$this->assertTrue( $disconnected['changed'] );
		$this->assertNull( $disconnected['note'] );
		$this->assertSame( array(), $this->unspar->requests, 'No call with the original\'s connection, not even a refresh or a disconnect.' );
		$this->assertFalse( current( $this->unspar->sites() )['disconnected'], 'The original stays connected in UnSpar.' );

		// Connecting from the copy makes its own connection.
		$this->connect_by_oauth();
		$this->assertSame( 'https://staging.example.org', $this->stored()['site_url'] ?? null );
	}

	public function test_disconnecting_ends_the_connection_in_unspar_and_forgets_it_here(): void {
		$this->connect_by_oauth();

		$dry = $this->data( $this->api( 'DELETE', '/sources/unspar/connection', array( 'dry_run' => true ) ) );
		$this->assertTrue( $dry['changed'] );
		$this->assertNotNull( $this->stored(), 'A dry run changes nothing.' );
		$this->assertSame( array(), array_filter( $this->unspar->requests, static fn ( array $request ): bool => 'DELETE' === $request['method'] ) );

		$site = (string) ( $this->stored()['connected_site_id'] ?? '' );
		$done = $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) );

		$this->assertSame( 'disconnect_source', $done['action'] );
		$this->assertTrue( $done['changed'] );
		$this->assertNull( $done['note'] );
		$this->assertSame( 'not_connected', $done['source']['reason'] );
		$this->assertNull( $done['source']['team'] );
		$this->assertTrue( $this->unspar->sites()[ $site ]['disconnected'] );
		$this->assertTrue( current( $this->unspar->state['authorizations'] )['revoked'] );
		$this->assertNull( $this->stored() );
		$this->assertSame( 'Disconnected UnSpar.', $this->activity()[0]['message'] );
		$this->assertFalse( $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) )['changed'], 'Nothing is left to disconnect.' );
	}

	public function test_disconnecting_says_what_really_happens_in_every_case(): void {
		$disconnect = fn ( bool $dry_run ): array => $this->data( $this->api( 'DELETE', '/sources/unspar/connection', $dry_run ? array( 'dry_run' => true ) : array() ) );

		// Nothing connected.
		$this->assertSame( array( 'UnSpar is not connected, so there is nothing to disconnect.' ), $disconnect( true )['summary'] );
		$this->assertSame( array( 'UnSpar was not connected, so nothing was disconnected.' ), $disconnect( false )['summary'] );

		// A one-click connection of this site.
		$this->connect_by_oauth();
		$this->assertSame( array( 'End the UnSpar connection in UnSpar and forget it on this site. Translations already in the site stay.' ), $disconnect( true )['summary'] );
		$this->assertSame( array( 'Ended the UnSpar connection in UnSpar and forgot it on this site. Translations already in the site stay.' ), $disconnect( false )['summary'] );

		// A team key of this site: UnSpar removes the site, and the key stays valid there.
		$key = $this->unspar->add_key();
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ) );
		$this->assertSame( array( 'Remove this site from UnSpar\'s connected sites and forget the key on this site. The key itself stays valid in UnSpar. Translations already in the site stay.' ), $disconnect( true )['summary'] );
		$this->assertSame( array( 'Removed this site from UnSpar\'s connected sites and forgot the key on this site. The key itself stays valid in UnSpar. Translations already in the site stay.' ), $disconnect( false )['summary'] );
		$this->assertArrayHasKey( $key, $this->unspar->state['keys'] );

		// A copy of the site only forgets it, and UnSpar is never asked.
		$this->connect_by_oauth();
		update_option( 'home', 'https://staging.example.org' );
		update_option( 'siteurl', 'https://staging.example.org' );
		$this->unspar->requests = array();
		$this->assertSame( array( 'Forget the UnSpar connection on this site only. It belongs to example.org, so UnSpar is not asked to end it.' ), $disconnect( true )['summary'] );
		$this->assertSame( array( 'Forgot the UnSpar connection on this site only. It belongs to example.org, so UnSpar was not asked to end it.' ), $disconnect( false )['summary'] );
		$this->assertSame( array(), $this->unspar->requests );
		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );

		// A connection that has already ended is only forgotten.
		$this->connect_by_oauth();
		( new Connection() )->end( Connection::ENDED_REVOKED );
		$this->assertSame( array( 'Forget the UnSpar connection on this site. It has already ended in UnSpar.' ), $disconnect( true )['summary'] );
		$ended = $disconnect( false );
		$this->assertSame( array( 'Forgot the UnSpar connection on this site. It had already ended in UnSpar.' ), $ended['summary'] );
		$this->assertNull( $ended['note'] );

		// One that ended in UnSpar meanwhile: the dry run cannot know, the real call says it.
		$key = $this->unspar->add_key();
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ) );
		$this->unspar->revoke_key( $key );
		$this->assertStringStartsWith( 'Remove this site from UnSpar\'s connected sites', $disconnect( true )['summary'][0] );
		$revoked = $disconnect( false );
		$this->assertSame( array( 'Forgot the UnSpar connection on this site. It had already ended in UnSpar.' ), $revoked['summary'] );
		$this->assertNull( $revoked['note'] );
		$this->assertNull( $this->stored() );

		// One the site can no longer read was never ended in UnSpar.
		$this->connect_by_oauth();
		( new Connection() )->end( Connection::ENDED_SECRETS );
		$this->assertSame( array( 'Forget the UnSpar connection on this site. SiteChorus can no longer read it, so UnSpar is not asked to end it.' ), $disconnect( true )['summary'] );
		$this->assertSame( array( 'Forgot the UnSpar connection on this site. SiteChorus could no longer read it, so UnSpar was not asked to end it.' ), $disconnect( false )['summary'] );

		// UnSpar did not answer: what happened here, then what is left to do there.
		$this->connect_by_oauth();
		$this->unspar->fail( '#^/api/v1/connected-sites/#', 'timeout' );
		$silent = $disconnect( false );
		$this->assertSame( array( 'Forgot the UnSpar connection on this site. Translations already in the site stay.', (string) $silent['note'] ), $silent['summary'] );
		$this->assertStringStartsWith( 'UnSpar did not answer, so the connection is only removed here.', (string) $silent['note'] );
	}

	public function test_a_disconnect_unspar_does_not_answer_still_forgets_the_connection(): void {
		$this->connect_by_oauth();
		$this->unspar->fail( '#^/api/v1/connected-sites/#', 'timeout' );

		$done = $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) );

		$this->assertTrue( $done['changed'] );
		$this->assertStringStartsWith( 'UnSpar did not answer, so the connection is only removed here.', (string) $done['note'] );
		$this->assertNull( $this->stored() );

		// With a key UnSpar is asked to remove the site too; the key stays valid there.
		$key = $this->unspar->add_key();
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ) );
		$site   = (string) $this->stored()['connected_site_id'];
		$before = count( $this->unspar->requests );
		$this->assertNull( $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) )['note'] );
		$deletes = array_filter( array_slice( $this->unspar->requests, $before ), static fn ( array $request ): bool => 'DELETE' === $request['method'] );
		$this->assertCount( 1, $deletes );
		$this->assertTrue( $this->unspar->sites()[ $site ]['disconnected'] );
		$this->assertArrayHasKey( $key, $this->unspar->state['keys'], 'The key itself is not revoked.' );
		$this->assertNull( $this->stored() );

		// When UnSpar does not answer, the key is still forgotten here.
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $key ) ) );
		$this->unspar->fail( '#^/api/v1/connected-sites/#', 'timeout' );
		$this->assertSame( 'UnSpar did not answer, so the key is only forgotten here. Remove the site on UnSpar\'s Connected sites page.', $this->data( $this->api( 'DELETE', '/sources/unspar/connection' ) )['note'] );
		$this->assertNull( $this->stored() );
	}

	public function test_unspar_that_does_not_answer_or_asks_to_slow_down_is_said_plainly(): void {
		$this->unspar->fail( '#^/\.well-known/#', 'timeout' );
		$unreachable = $this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ), 409, 'sitechorus_unspar_unreachable' );
		$this->assertSame( 'UnSpar did not answer. Try again in a minute.', $unreachable['message'] );

		$this->connect_by_oauth();
		$this->unspar->fail( '#^/api/v1/whoami$#', 'timeout' );
		$this->assert_error( $this->api( 'POST', '/sources/unspar/test' ), 409, 'sitechorus_unspar_unreachable' );
		$this->assertTrue( $this->unspar_item()['ready'], 'No answer is not the end of a connection.' );

		$this->unspar->fail( '#^/api/v1/whoami$#', 429 );
		$limited = $this->api( 'POST', '/sources/unspar/test' );
		$this->assert_error( $limited, 409, 'sitechorus_rate_limited' );
		$this->assertSame( 30, $this->data( $limited )['data']['details']['retry_after'] );

		$this->unspar->fail( '#^/api/v1/whoami$#', 503 );
		$this->assert_error( $this->api( 'POST', '/sources/unspar/test' ), 409, 'sitechorus_source_failed' );
	}

	public function test_a_refused_registration_is_said_without_unspars_text(): void {
		$this->unspar->refuse_registration = true;

		$refused = $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) );

		$this->assert_error( $refused, 409, 'sitechorus_source_failed' );
		$this->assertStringNotContainsString( 'scope field', (string) wp_json_encode( $this->data( $refused ) ) );
	}

	public function test_a_site_without_https_connects_with_a_key_instead(): void {
		$this->use_http();

		$this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ), 409, 'sitechorus_unspar_https_required' );
		$this->assertSame( array(), $this->unspar->requests );

		// A non-production UnSpar accepts the http redirect address, as the contract allows.
		$local = new FakeUnSpar( 'http://unspar.test' );
		$local->install();
		$service = new \SiteChorus\Sources\UnSpar\UnSparService( new Client( new Address( 'http://unspar.test' ) ) );
		$url     = $service->connect( \SiteChorus\Security\Actor::user( $this->admin ), array( 'screen' => 'settings' ) )['authorization_url'];
		$local->uninstall();
		$this->assertStringStartsWith( 'http://unspar.test/mcp/oauth/authorize?', $url );
		$this->assertSame( 'http://example.org/wp-admin/admin.php?page=sitechorus-unspar-callback', FakeUnSpar::query( $url )['redirect_uri'] );
	}

	public function test_only_people_who_manage_sources_connect_and_disconnect(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->login_with_application_password( $editor );

		$this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'settings' ) ) ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->api( 'DELETE', '/sources/unspar/connection' ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => 'usk_x' ) ), 403, 'sitechorus_forbidden' );
		$this->assertSame( array(), $this->unspar->requests );
	}

	public function test_the_return_address_is_built_from_the_stored_values_and_never_given(): void {
		$this->add_edition( 'de', 'German' );
		$post = self::factory()->post->create();

		$this->assertSame( SettingsScreen::url( array( 'tab' => 'sources' ) ), ReturnAddress::url( ReturnAddress::check( array( 'screen' => 'settings' ) ) ) );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus' ), ReturnAddress::url( ReturnAddress::check( array( 'screen' => 'overview' ) ) ) );
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-strings' ), ReturnAddress::url( ReturnAddress::check( array( 'screen' => 'strings' ) ) ) );
		$this->assertSame(
			get_edit_post_link( $post, 'url' ),
			ReturnAddress::url(
				ReturnAddress::check(
					array(
						'screen'  => 'editor',
						'post_id' => $post,
					)
				)
			)
		);

		$translations = ReturnAddress::url(
			ReturnAddress::check(
				array(
					'screen' => 'translations',
					'filter' => array(
						'edition' => 'de',
						'status'  => 'missing',
						'page'    => 'https://evil.example',
						'url'     => 'https://evil.example',
					),
				)
			)
		);
		$this->assertSame( admin_url( 'admin.php?page=sitechorus-translations&edition=de&status=missing' ), $translations );

		foreach ( array(
			array(),
			array( 'screen' => 'https://evil.example' ),
			array(
				'screen' => 'settings',
				'url'    => 'https://evil.example',
			),
			array(
				'screen'  => 'editor',
				'post_id' => 'x',
			),
		) as $bad ) {
			try {
				ReturnAddress::check( $bad );
				$this->fail( 'Refused: ' . wp_json_encode( $bad ) );
			} catch ( \SiteChorus\Support\ServiceError $refusal ) {
				$this->assertContains( $refusal->error_code, array( 'sitechorus_invalid_parameter', 'sitechorus_unknown_field' ) );
			}
		}

		$this->assert_error( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => array( 'screen' => 'elsewhere' ) ) ), 400, 'sitechorus_invalid_parameter' );
	}

	public function test_quality_and_cap_are_settings_of_the_source_and_quality_only_of_unspar(): void {
		$changed = $this->data(
			$this->api(
				'PATCH',
				'/sources/unspar',
				array(),
				array(
					'quality'     => 'standard',
					'monthly_cap' => 50,
				)
			)
		);

		$this->assertSame( 'standard', $changed['source']['quality'] );
		$this->assertSame( 50, $changed['source']['usage']['cap'] );
		$this->assertSame(
			array(
				'unspar' => array(
					'monthly_cap' => 50,
					'quality'     => 'standard',
				),
			),
			$this->data( $this->api( 'GET', '/settings' ) )['sources']
		);
		$this->assertSame( 'Set the quality of UnSpar to Standard.', $this->activity()[0]['message'] );

		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'monthly_cap' => null ) ) );
		$this->assertSame( array( 'unspar' => array( 'quality' => 'standard' ) ), $this->data( $this->api( 'GET', '/settings' ) )['sources'], 'Removing the cap keeps the quality.' );

		$this->assert_error( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'quality' => 'standard' ) ), 400, 'sitechorus_invalid_setting' );
		$this->assert_error( $this->api( 'PATCH', '/sources/unspar', array(), array( 'quality' => 'premium' ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'PATCH', '/sources/manual', array(), array( 'api_key' => 'x' ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( array(), $this->unspar->requests );
	}

	public function test_no_secret_appears_outside_the_sealed_option_after_a_full_connect_and_disconnect(): void {
		global $wpdb;

		$this->connect_by_oauth();
		$this->data( $this->api( 'POST', '/sources/unspar/test', array(), null, array( 'Idempotency-Key' => 'test-1' ) ) );
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ), array( 'Idempotency-Key' => 'key-1' ) ) );
		$listed = (string) wp_json_encode( $this->data( $this->api( 'GET', '/sources' ) ) );
		$this->data( $this->api( 'DELETE', '/sources/unspar/connection', array(), null, array( 'Idempotency-Key' => 'disconnect-1' ) ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test lookups.
		$stored = (string) wp_json_encode(
			array(
				$wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sitechorus_idempotency", ARRAY_A ),
				$wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sitechorus_activity", ARRAY_A ),
				$wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%sitechorus%'", ARRAY_A ),
			)
		);
		// phpcs:enable

		$this->assertNotSame( array(), $this->secrets() );

		foreach ( $this->secrets() as $secret ) {
			$this->assertStringNotContainsString( $secret, $stored );
			$this->assertStringNotContainsString( $secret, $listed );
		}
	}

	public function test_uninstalling_forgets_the_connection_and_pending_approvals_without_calling_unspar(): void {
		$this->connect_by_oauth();
		$state                  = FakeUnSpar::query( $this->start() )['state'];
		$this->unspar->requests = array();
		HttpRecorder::reset();

		Uninstaller::uninstall_site();

		$this->assertFalse( get_option( Connection::OPTION ) );
		$this->assertFalse( get_transient( PendingApprovals::PREFIX . $state ) );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_reads_and_the_card_contact_nobody(): void {
		$this->connect_by_oauth();
		HttpRecorder::reset();

		$this->data( $this->api( 'GET', '/sources' ) );
		$this->data( $this->api( 'GET', '/' ) );
		wp_set_current_user( $this->admin );
		ob_start();
		\SiteChorus\Admin\SettingsSources::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Birkenhof', $html );
		$this->assertSame( array(), HttpRecorder::urls() );

		foreach ( $this->secrets() as $secret ) {
			$this->assertStringNotContainsString( $secret, $html );
		}
	}

	/**
	 * The refreshes UnSpar saw.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function refreshes(): array {
		return array_values( array_filter( $this->unspar->requests_to( '#^/mcp/oauth/token$#' ), static fn ( array $request ): bool => 'refresh_token' === ( $request['body']['grant_type'] ?? '' ) ) );
	}
}
