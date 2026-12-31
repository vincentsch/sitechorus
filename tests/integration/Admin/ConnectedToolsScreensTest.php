<?php
/**
 * The approval, consent, profile and settings screens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\AuthorizeScreen;
use SiteChorus\Admin\ConnectScreen;
use SiteChorus\Admin\ProfileConnections;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Auth\Clients;
use SiteChorus\Auth\Pkce;
use SiteChorus\Tests\Support\OAuthTestCase;
use WPDieException;

final class ConnectedToolsScreensTest extends OAuthTestCase {

	public function test_the_approval_screen_shows_the_tool_where_the_request_came_from_and_the_scopes_in_plain_words(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'Agent "quoted" & more <script>alert(1)</script>';
		$device                     = $this->data(
			$this->form(
				'/oauth/device',
				array(
					'client_id'   => Clients::CLI,
					'scope'       => 'read manage',
					'device_name' => 'Laptop <b>bold</b>',
				)
			)
		);

		wp_set_current_user( $this->translator() );
		$_GET = array( 'user_code' => strtolower( $device['user_code'] ) );
		$html = $this->render( array( ConnectScreen::class, 'render' ) );

		$this->assertStringContainsString( '<section class="sc-card sc-card--pad sc-stack" aria-labelledby="sitechorus-connect-title">', $html, 'One card, centred.' );
		$this->assertStringContainsString( '<div class="sc-center sc-connect">', $html );
		$this->assertStringContainsString( 'A tool asked to use SiteChorus as you', $html );
		$this->assertStringContainsString( '<span class="sc-code">' . $device['user_code'] . '</span>', $html );
		$this->assertMatchesRegularExpression( '#Asked <b>\d+ seconds? ago</b> from <b class="sc-mono">203\.0\.113\.7</b>#', $html );
		$this->assertStringNotContainsString( 'Agent', $html, 'The browser string is not shown.' );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( 'Device: <b>Laptop bold</b>', $html );
		$this->assertStringContainsString( 'Tool: <b>SiteChorus CLI', $html );
		$this->assertStringContainsString( '>Allow</button>', $html );
		$this->assertStringContainsString( 'Only continue if you just ran <code>sitechorus login</code> yourself.', $html );
		$this->assertStringContainsString( 'See languages, content and its translation state, settings and activity', $html );
		$this->assertStringContainsString( 'value="manage" disabled="disabled"', $html, 'A translator cannot grant manage.' );
		$this->assertStringContainsString( 'value="read" checked="checked"', $html );
		$this->assertStringContainsString( 'name="sitechorus_connect_nonce"', $html );
		$this->assertStringNotContainsString( $device['device_code'], $html );
		$this->assertStringNotContainsString( 'edition', strtolower( wp_strip_all_tags( $html ) ) );

		// Without a code, the screen asks for it; with a wrong one it says so.
		$_GET = array();
		$this->assertStringContainsString( 'name="user_code"', $this->render( array( ConnectScreen::class, 'render' ) ) );
		$_GET = array( 'user_code' => 'BBBB-CCCC' );
		$html = $this->render( array( ConnectScreen::class, 'render' ) );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-user-code-error" role="alert">There is no waiting request with this code.', $html, 'The sentence is under the field.' );
		$this->assertMatchesRegularExpression( '/id="sitechorus-user-code" name="user_code" value="BBBB-CCCC"[^>]* aria-invalid="true" aria-describedby="sitechorus-user-code-error" autofocus/', $html, 'The field takes the focus again.' );
		$this->assertStringNotContainsString( 'notice-error', $html );
	}

	public function test_a_device_without_a_name_shows_none_and_the_time_reads_relative(): void {
		$device = $this->data(
			$this->form(
				'/oauth/device',
				array(
					'client_id' => Clients::CLI,
					'scope'     => 'read',
				)
			)
		);

		wp_set_current_user( $this->translator() );
		$_GET = array( 'user_code' => $device['user_code'] );
		$html = $this->render( array( ConnectScreen::class, 'render' ) );
		$this->assertStringNotContainsString( 'Device:', $html );
		$this->assertStringContainsString( 'data-sitechorus-tool-from="command_line">From: <b>Command line</b>', $html );

		// Only what the tool asked for is offered and ticked: here read, without write, translate or manage.
		$this->assertStringContainsString( 'value="read" checked="checked"', $html );
		foreach ( array( 'write', 'translate', 'manage' ) as $scope ) {
			$this->assertStringNotContainsString( 'value="' . $scope . '"', $html );
		}

		$this->assertSame( 'Asked <b>40 seconds ago</b> from <b class="sc-mono">127.0.0.1</b>', ConnectScreen::asked_sentence( 1000, '127.0.0.1', 1040 ) );
		$this->assertSame( 'Asked <b>1 second ago</b>', ConnectScreen::asked_sentence( 1000, '', 1001 ) );
		$this->assertSame( 'Asked <b>3 minutes ago</b> from <b class="sc-mono">127.0.0.1</b>', ConnectScreen::asked_sentence( 1000, '127.0.0.1', 1180 ) );
		$this->assertSame( 'Done. Go back to your terminal; it is logged in as Lena Hartmann with read, write, and translate.', ConnectScreen::approved_sentence( 'Lena Hartmann', 'read,write,translate' ) );
		$this->assertSame( 'Done. Go back to your terminal; it is logged in as Lena Hartmann.', ConnectScreen::approved_sentence( 'Lena Hartmann', 'nonsense' ) );
	}

	public function test_after_allow_the_card_names_the_account_and_permissions_and_a_wrong_code_returns_to_the_field(): void {
		$translator = $this->translator();
		wp_update_user(
			array(
				'ID'           => $translator,
				'display_name' => 'Lena Hartmann',
			)
		);
		$device = $this->start_device();
		wp_set_current_user( $translator );

		$_POST    = array(
			'sitechorus_connect_nonce' => wp_create_nonce( 'sitechorus_connect' ),
			'user_code'                => $device['user_code'],
			'sitechorus_decision'      => 'approve',
			'sitechorus_scopes'        => array( 'read', 'write', 'translate' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$redirect = ConnectScreen::handle();
		$_POST    = array();
		$_REQUEST = array();

		$this->assertIsString( $redirect );
		parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$this->assertSame( 'approved', $query['result'] );
		$_GET = $query;
		$html = $this->render( array( ConnectScreen::class, 'render' ) );
		$this->assertStringContainsString( 'Done. Go back to your terminal; it is logged in as Lena Hartmann with read, write, and translate.', $html );
		$this->assertStringContainsString( 'tab=tools', $html );

		// The same code again is gone: the sentence under the field, which takes the focus.
		$_POST    = array(
			'sitechorus_connect_nonce' => wp_create_nonce( 'sitechorus_connect' ),
			'user_code'                => $device['user_code'],
			'sitechorus_decision'      => 'approve',
			'sitechorus_scopes'        => array( 'read' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$this->assertNull( ConnectScreen::handle() );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array( 'user_code' => $device['user_code'] );
		$html     = $this->render( array( ConnectScreen::class, 'render' ) );
		$this->assertStringContainsString( 'id="sitechorus-user-code-error" role="alert">There is no waiting request with this code.', $html );
		$this->assertStringContainsString( 'autofocus="autofocus"', $html );
	}

	public function test_people_who_cannot_connect_tools_are_told_so(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_GET = array( 'user_code' => $this->start_device()['user_code'] );

		$html = $this->render( array( ConnectScreen::class, 'render' ) );
		$this->assertStringContainsString( 'Your account cannot connect tools to SiteChorus.', $html );
		$this->assertStringNotContainsString( 'name="sitechorus_decision"', $html );
	}

	public function test_the_consent_screen_shows_the_tool_and_where_the_person_returns(): void {
		wp_set_current_user( $this->admin() );
		$_GET = array(
			'page'                  => 'sitechorus-authorize',
			'response_type'         => 'code',
			'client_id'             => Clients::MCP,
			'redirect_uri'          => 'http://127.0.0.1:9999/cb',
			'scope'                 => 'read write',
			'state'                 => '"><script>x</script>',
			'code_challenge'        => Pkce::challenge( str_repeat( 'v', 50 ) ),
			'code_challenge_method' => 'S256',
		);

		$this->assertNull( AuthorizeScreen::handle() );
		$html = $this->render( array( AuthorizeScreen::class, 'render' ) );

		// The device approval's card and words: the tool, where it connects from, the permissions, Allow and Deny.
		$this->assertStringContainsString( 'A tool asked to use SiteChorus as you', $html );
		$this->assertStringContainsString( 'class="sc-center sc-connect"', $html );
		$this->assertStringContainsString( 'Tool: <b>SiteChorus MCP server</b>', $html );
		$this->assertStringContainsString( 'data-sitechorus-tool-from="browser">From: <b>Browser</b>', $html );
		$this->assertStringContainsString( 'Returns to: <b class="sc-mono">127.0.0.1</b>', $html );
		$this->assertStringContainsString( '<legend class="sc-label">What it may do</legend>', $html );
		$this->assertStringContainsString( '<strong>Write</strong>: Create and link translations', $html );
		$this->assertStringContainsString( 'name="sitechorus_decision" value="approve">Allow</button>', $html );
		$this->assertStringContainsString( 'name="sitechorus_decision" value="deny">Deny</button>', $html );
		$this->assertStringNotContainsString( 'Approve', $html );
		$this->assertStringNotContainsString( 'The tool may', $html );

		// Exactly the scopes the tool asked for are ticked, never more.
		$this->assertStringContainsString( 'value="read" checked="checked"', $html );
		$this->assertStringContainsString( 'value="write" checked="checked"', $html );
		$this->assertStringNotContainsString( 'value="translate"', $html );
		$this->assertStringNotContainsString( 'value="manage"', $html, 'Only requested scopes are offered.' );
		$this->assertStringNotContainsString( '<script>x', $html );

		$_GET['redirect_uri'] = 'https://elsewhere.example/cb';
		$this->assertNull( AuthorizeScreen::handle() );
		$this->assertStringContainsString( 'has not registered', $this->render( array( AuthorizeScreen::class, 'render' ) ) );
	}

	public function test_the_profile_page_lists_connections_and_shows_a_new_token_once(): void {
		$admin = $this->admin();
		$this->device_login( $admin );
		wp_set_current_user( $admin );

		$html = $this->render( array( ProfileConnections::class, 'render' ) );
		$this->assertStringContainsString( 'id="sitechorus-connections"', $html );
		$this->assertStringContainsString( 'SiteChorus connected tools', $html );
		$this->assertStringContainsString( 'Your tools', $html );
		$this->assertStringContainsString( 'Laptop', $html );
		$this->assertStringContainsString( 'SiteChorus CLI', $html );
		$this->assertStringContainsString( 'name="sitechorus_disconnect"', $html );
		$this->assertStringContainsString( 'form="sitechorus-disconnect-form"', $html );
		$this->assertStringContainsString( 'Create a personal access token', $html );

		$forms = $this->render( array( ProfileConnections::class, 'render_form_element' ) );
		$this->assertStringContainsString( 'id="sitechorus-disconnect-form"', $forms );
		$this->assertStringContainsString( 'action="' . esc_url( admin_url( 'profile.php' ) . '#sitechorus-connections' ) . '"', $forms );
		$this->assertStringContainsString( 'id="sitechorus-token-form"', $forms );

		// Create a token: it is in this page, escaped, and only this once.
		$_POST    = array(
			'sitechorus_connections_nonce' => wp_create_nonce( 'sitechorus_connections' ),
			'sitechorus_create_token'      => '1',
			'sitechorus_token_name'        => 'Build "server" & co',
			'sitechorus_token_days'        => '30',
			'sitechorus_scopes'            => array( 'read', 'manage' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$this->assertNull( ProfileConnections::handle() );
		$_POST    = array();
		$_REQUEST = array();

		$created = $this->render( array( ProfileConnections::class, 'render' ) );
		$this->assertSame( 1, preg_match( '/<input type="text" id="sitechorus-new-token" class="sitechorus-token code" readonly="readonly"[^>]* value="(sc_pat_[A-Za-z0-9_-]{43})"/', $created, $match ) );
		$this->assertSame( 1, substr_count( $created, $match[1] ) );
		$this->assertStringContainsString( '<div class="sc-callout sc-callout--ok sitechorus-new-token"', $created );
		$this->assertStringContainsString( 'Copy it now. SiteChorus cannot show it again.', $created );
		$this->assertStringContainsString( 'data-sitechorus-copy="sitechorus-new-token"', $created );
		$this->assertStringContainsString( 'Build &quot;server&quot; &amp; co', $created );
		$this->assertStringNotContainsString( 'Build "server"', $created );
		$this->assertSame( 200, $this->bearer( $match[1], 'GET', '/me' )->get_status() );

		// The next page load lists the token but never shows it again.
		wp_set_current_user( $admin );
		ProfileConnections::handle();
		$later = $this->render( array( ProfileConnections::class, 'render' ) );
		$this->assertStringNotContainsString( $match[1], $later );
		$this->assertStringNotContainsString( substr( $match[1], 7 ), $later );
		$this->assertStringContainsString( 'Personal access token', $later );
		$this->assertFalse( (bool) get_transient( 'sitechorus_new_token' ) );
	}

	public function test_the_profile_page_does_not_create_tokens_over_plain_http(): void {
		global $wpdb;

		unset( $_SERVER['HTTPS'] );
		wp_set_current_user( $this->admin() );

		$_POST    = array(
			'sitechorus_connections_nonce' => wp_create_nonce( 'sitechorus_connections' ),
			'sitechorus_create_token'      => '1',
			'sitechorus_token_name'        => 'Over HTTP',
			'sitechorus_token_days'        => '30',
			'sitechorus_scopes'            => array( 'read' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$this->assertNull( ProfileConnections::handle() );
		$_POST    = array();
		$_REQUEST = array();

		$html = $this->render( array( ProfileConnections::class, 'render' ) );
		$this->assertStringContainsString( 'Personal access tokens can only be created over HTTPS.', $html );
		$this->assertStringNotContainsString( 'sc_pat_', $html );
		$this->assertStringNotContainsString( 'name="sitechorus_create_token"', $html, 'The form is replaced by the explanation.' );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_oauth_tokens" ) );
	}

	public function test_the_profile_form_checks_the_nonce(): void {
		wp_set_current_user( $this->admin() );
		$_POST    = array(
			'sitechorus_connections_nonce' => 'wrong',
			'sitechorus_create_token'      => '1',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		$this->expectException( WPDieException::class );
		ProfileConnections::handle();
	}

	public function test_the_settings_screen_lists_every_connection_and_client_for_administrators(): void {
		$admin      = $this->admin();
		$translator = $this->translator();
		$this->device_login( $translator );
		$client = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Agent "x" & y',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)
		);

		wp_set_current_user( $admin );
		$_GET = array( 'tab' => 'tools' );
		$html = $this->render( array( SettingsScreen::class, 'render' ) );

		$this->assertStringContainsString( 'Connected tools', $html );
		$this->assertStringContainsString( 'Everyone&#039;s tools', $html );
		$this->assertStringContainsString( 'Registered tools', $html );
		$this->assertStringContainsString( esc_html( get_userdata( $translator )->display_name ), $html );
		$this->assertStringContainsString( 'Agent &quot;x&quot; &amp; y', $html );
		$this->assertStringContainsString( 'name="sitechorus_remove_client" value="' . $client['client_id'] . '"', $html );
		$this->assertStringNotContainsString( 'name="sitechorus_remove_client" value="' . Clients::CLI . '"', $html, 'Built-in clients cannot be removed.' );

		$_POST    = array(
			'sitechorus_settings_nonce' => wp_create_nonce( 'sitechorus_settings_connections' ),
			'sitechorus_remove_client'  => $client['client_id'],
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$this->assertSame(
			SettingsScreen::url(
				array(
					'tab'    => 'tools',
					'notice' => 'removed',
				)
			),
			SettingsScreen::handle()
		);
		$this->assertNull( ( new Clients() )->find( $client['client_id'] ) );

		wp_set_current_user( $translator );
		$this->expectException( WPDieException::class );
		SettingsScreen::handle();
	}

	/**
	 * Render a screen and return its HTML.
	 *
	 * @param callable $screen Render callback.
	 */
	private function render( callable $screen ): string {
		ob_start();

		try {
			$screen();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
