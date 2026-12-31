<?php
/**
 * The UnSpar card of Settings → Translation sources and the callback screen.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use SiteChorus\Admin\SettingsForm;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Admin\UnSparCallbackScreen;
use SiteChorus\Admin\UnSparCard;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingApprovals;
use SiteChorus\Tests\Support\FakeUnSpar;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\UnSparTestCase;

final class UnSparCardTest extends UnSparTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( $this->admin );
		SettingsScreen::handle();
	}

	public function tear_down(): void {
		SettingsForm::reset();
		$_GET = array();

		parent::tear_down();
	}

	public function test_not_connected_offers_the_one_click_connection_and_a_key(): void {
		$html = $this->card();

		$this->assertStringContainsString( 'data-sitechorus-unspar="not_connected"', $html );
		$this->assertStringContainsString( 'Not connected', $html );
		$this->assertStringContainsString( 'Paid service by UnSpar. Translates your site and keeps translations up to date, with your glossary and translation memory, and a review pass with Standard. Free to start, then 1 credit per 2,000 words with Economy.', $html );
		$this->assertStringNotContainsString( 'per 1,000 words', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-unspar-auto-update-waiting', $html, 'Automatic updates are off.' );
		$this->assertStringContainsString( 'name="sitechorus_unspar" value="connect"', $html );
		$this->assertStringContainsString( '>Connect UnSpar</button>', $html );
		$this->assertStringContainsString( '<summary>Use a team API key instead</summary>', $html );
		$this->assertStringContainsString( 'type="password" id="sitechorus-unspar-api-key" name="unspar_api_key" value=""', $html );
		$this->assertStringContainsString( 'href="https://app.unspar.com/terms"', $html );
		$this->assertStringContainsString( 'href="https://app.unspar.com/privacy"', $html );
		$this->assertStringContainsString( 'UnSpar gets the texts you translate, the texts around them and the field each one comes from, with your glossary and translation notes. It also gets the address, ID and type of their page and, for an update, the current translation. The texts of a page&#039;s images go along when they are included. An estimate sends all of this too.', $html );
		$this->assertStringNotContainsString( 'button-primary', $html, 'The tab\'s Save stays its one filled button.' );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_without_https_the_card_shows_the_key_field(): void {
		$this->use_http();

		$html = $this->card();

		$this->assertStringContainsString( 'The one-click connection needs HTTPS. Paste a team API key instead.', $html );
		$this->assertStringNotContainsString( 'value="connect"', $html );
		$this->assertStringNotContainsString( '<summary>', $html, 'The field is shown, not behind a disclosure.' );
		$this->assertStringContainsString( 'name="unspar_api_key"', $html );
	}

	public function test_connect_unspar_sends_the_browser_to_unspar_in_the_same_tab(): void {
		$redirect = $this->submit( array( 'sitechorus_unspar' => 'connect' ) );

		$this->assertIsString( $redirect );
		$this->assertStringStartsWith( 'https://app.unspar.com/mcp/oauth/authorize?', $redirect );
		$this->assertContains( 'app.unspar.com', apply_filters( 'allowed_redirect_hosts', array() ), 'UnSpar\'s host is allowed for this redirect.' );
		$this->assertSame( 'settings', get_transient( PendingApprovals::PREFIX . FakeUnSpar::query( $redirect )['state'] )['return']['screen'] );

		// When UnSpar does not answer, the card says so with "Try again".
		$this->unspar->state['clients'] = array();
		delete_option( Connection::OPTION );
		$this->unspar->fail( '#^/\.well-known/#', 'timeout' );
		$this->assertNull( $this->submit( array( 'sitechorus_unspar' => 'connect' ) ) );
		$html = $this->card();
		$this->assertStringContainsString( 'UnSpar did not answer. Try again in a minute.', $html );
		$this->assertStringContainsString( '>Try again</button>', $html );
	}

	public function test_the_callback_shows_the_success_and_goes_back_to_the_card(): void {
		$params = $this->unspar->approve( $this->start() );

		$_GET = $params + array( 'page' => 'sitechorus-unspar-callback' );
		remove_all_actions( 'admin_head' );
		UnSparCallbackScreen::on_load();
		ob_start();
		do_action( 'admin_head' );
		$head = (string) ob_get_clean();
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof). 25 credits. Taking you back…', $html );
		$this->assertStringContainsString(
			'<meta http-equiv="refresh" content="1;url=' . esc_attr(
				SettingsScreen::url(
					array(
						'tab'    => 'sources',
						'notice' => 'unspar_connected',
					)
				)
			) . '" />',
			$head
		);

		foreach ( $this->secrets() as $secret ) {
			$this->assertStringNotContainsString( $secret, $html . $head );
		}

		$card = $this->render(
			array(
				'tab'    => 'sources',
				'notice' => 'unspar_connected',
			)
		);
		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof). 25 credits.', $card );
	}

	public function test_an_expired_approval_offers_to_connect_again_from_the_callback(): void {
		$_GET = array(
			'page'  => 'sitechorus-unspar-callback',
			'code'  => 'abc',
			'state' => str_repeat( 'a', 43 ),
			'iss'   => 'https://app.unspar.com',
		);
		UnSparCallbackScreen::handle();
		ob_start();
		UnSparCallbackScreen::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'This approval has expired. Connect again from here.', $html );
		$this->assertStringContainsString( 'name="sitechorus_unspar" value="connect"', $html );
		$this->assertStringContainsString( 'name="' . SettingsForm::nonce_field( 'sources' ) . '"', $html );
	}

	public function test_connected_shows_the_team_who_connected_it_the_facts_and_quality(): void {
		$this->connect_by_oauth();

		$html = $this->card();

		$this->assertStringContainsString( 'data-sitechorus-unspar="connected"', $html );
		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof) by Lena Hartmann on ' . wp_date( 'j F' ) . '.', $html );
		$this->assertStringContainsString( '<b class="sc-num">25</b><span>credits</span>', $html );
		$this->assertStringContainsString( '<b class="sc-num">3,200</b><span>free words left</span>', $html );
		$this->assertStringContainsString( '<b class="sc-num">12,400</b><span>words this month · 7 credits</span>', $html );
		$this->assertStringContainsString( 'Checked just now', $html );
		$this->assertStringContainsString( 'name="sitechorus_test" value="unspar"', $html );
		$this->assertStringContainsString( 'Check again', $html );
		$this->assertStringContainsString( 'value="economy" checked', $html );
		$this->assertStringContainsString( 'name="monthly_cap[unspar]"', $html );
		$this->assertStringContainsString( 'In credits. Leave it empty for no cap.', $html );
		$this->assertStringContainsString( 'Open UnSpar', $html );
		$this->assertStringContainsString( 'view=disconnect-unspar', $html );
		$this->assertStringNotContainsString( 'no credits left', $html );
		$this->assertStringNotContainsString( 'lena@', $html, 'No UnSpar account is shown.' );

		// Saving the card as it is logs nothing: the default quality was already in effect.
		$changes_before = count( array_filter( ( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::system(), 200 ), static fn ( array $entry ): bool => 'source_changed' === $entry['action'] ) );
		$this->submit(
			array(
				'unspar_quality' => 'economy',
				'monthly_cap'    => array( 'unspar' => '' ),
			)
		);
		$this->assertCount( $changes_before, array_filter( ( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::system(), 200 ), static fn ( array $entry ): bool => 'source_changed' === $entry['action'] ), 'Only settings that changed are logged.' );

		// Quality and Monthly cap save with the tab's Save.
		$this->assertStringContainsString(
			'notice=saved',
			(string) $this->submit(
				array(
					'unspar_quality' => 'standard',
					'monthly_cap'    => array( 'unspar' => '40' ),
				)
			)
		);
		$settings = ( new SettingsStore() )->get();
		$this->assertSame( array( 'standard', 40 ), array( $settings->quality( 'unspar' ), $settings->monthly_cap( 'unspar' ) ) );

		// "Check again" is the source test.
		$this->unspar->set_balance( 0, 0 );
		$this->assertNull( $this->submit( array( 'sitechorus_test' => 'unspar' ) ) );
		$html = $this->card();
		$this->assertStringContainsString( 'Birkenhof has no UnSpar credits left. Buy more before your next run with UnSpar.', $html );
		$this->assertStringContainsString( 'Buy credits', $html );
		$this->assertTrue( $this->unspar_item()['ready'], 'No credits is not the end of a connection.' );
	}

	public function test_the_card_names_the_day_this_site_connected_not_the_day_unspar_approved(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->connect_by_oauth();

		// UnSpar's approval is from the day before; the site connected at 08:38 in Berlin.
		( new Connection() )->update(
			array(
				'approved_at'  => '2026-11-21T10:00:00Z',
				'connected_at' => '2026-11-22T07:38:00Z',
			)
		);

		$card = $this->card();
		$this->assertStringContainsString( 'on 22 November.', $card );
		$this->assertStringNotContainsString( '21 November', $card );
		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof) by Lena Hartmann on 22 November.', $card );

		// `GET /sources` gains no field and keeps UnSpar's approval time.
		$connection = $this->unspar_item()['connection'];
		$this->assertSame( '2026-11-21T10:00:00Z', $connection['approved_at'] );
		$this->assertArrayNotHasKey( 'connected_at', $connection );
	}

	public function test_the_day_of_the_connection_is_the_day_in_the_sites_timezone(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->connect_by_oauth();

		// 23:30 UTC on 21 November is 00:30 on 22 November in Berlin.
		( new Connection() )->update(
			array(
				'approved_at'  => '2026-11-21T23:30:00Z',
				'connected_at' => '2026-11-21T23:30:00Z',
			)
		);

		$this->assertStringContainsString( 'Connected to UnSpar (Birkenhof) by Lena Hartmann on 22 November.', $this->card() );
	}

	public function test_a_team_name_never_stands_next_to_the_word_team(): void {
		// UnSpar names personal teams "<name>'s Team".
		$this->unspar->state['team']['name'] = "Vincent's Team";

		$this->assertSame( "Connected to UnSpar (Vincent's Team). 25 credits.", $this->connect_by_oauth()['message'] );
		$this->assertSame( "Connected UnSpar (Vincent's Team).", $this->activity()[0]['message'] );
		$this->assertStringContainsString( "Connected to UnSpar (Vincent's Team) by Lena Hartmann on " . wp_date( 'j F' ) . '.', html_entity_decode( $this->card(), ENT_QUOTES ) );

		$this->unspar->set_balance( 0, 0 );
		$this->submit( array( 'sitechorus_test' => 'unspar' ) );
		$this->assertStringContainsString( "Vincent's Team has no UnSpar credits left. Buy more before your next run with UnSpar.", html_entity_decode( $this->card(), ENT_QUOTES ) );

		// The purchase tab back from UnSpar.
		$this->unspar->set_balance( 801021 );
		delete_transient( \SiteChorus\Sources\UnSpar\UnSparService::BALANCE_TRANSIENT );
		$_GET = array(
			'page'     => 'sitechorus-unspar-callback',
			'purchase' => '1',
		);
		UnSparCallbackScreen::handle();
		ob_start();
		UnSparCallbackScreen::render();
		$this->assertStringContainsString( "Vincent's Team has 801,021 UnSpar credits.", html_entity_decode( (string) ob_get_clean(), ENT_QUOTES ) );

		// A connection that ended names the team it was made with.
		$this->unspar->expire_connections();
		( new Connection() )->update( array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );
		$this->submit( array( 'sitechorus_test' => 'unspar' ) );
		$this->assertStringContainsString( "Last connected to UnSpar (Vincent's Team).", html_entity_decode( $this->card(), ENT_QUOTES ) );
	}

	public function test_a_key_connects_from_the_card_and_a_refused_one_is_marked(): void {
		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_unspar' => 'key',
					'unspar_api_key'    => 'usk_wrong',
				)
			)
		);
		$html = $this->card();
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertStringContainsString( 'UnSpar did not accept this key.', $html );
		$this->assertStringNotContainsString( 'usk_wrong', $html, 'The key is never shown again.' );

		$key = $this->unspar->add_key();
		$this->assertStringContainsString(
			'notice=unspar_connected',
			(string) $this->submit(
				array(
					'sitechorus_unspar' => 'key',
					'unspar_api_key'    => $key,
				)
			)
		);

		$html = $this->render(
			array(
				'tab'    => 'sources',
				'notice' => 'unspar_connected',
			)
		);
		$this->assertStringContainsString( 'Connected with a key', $html );
		$this->assertStringContainsString( '<p>Connected to UnSpar (Birkenhof).</p>', $html );
		$this->assertStringContainsString( '<summary>Replace key</summary>', $html );
		$this->assertStringContainsString( 'Disconnect forgets the key here and removes this site from your UnSpar team. The key stays valid in UnSpar.', $html );

		$dialog = $this->render(
			array(
				'tab'  => 'sources',
				'view' => UnSparCard::DISCONNECT_VIEW,
			)
		);
		$this->assertStringContainsString( 'Forgets the key here and removes this site from your UnSpar team. The key stays valid in UnSpar.', $dialog );
		$this->assertStringNotContainsString( $key, $html );
	}

	public function test_disconnect_asks_first_and_the_card_returns_to_not_connected(): void {
		$this->connect_by_oauth();

		$dialog = $this->render(
			array(
				'tab'  => 'sources',
				'view' => UnSparCard::DISCONNECT_VIEW,
			)
		);
		$this->assertStringContainsString( 'Disconnect UnSpar?', $dialog );
		$this->assertStringContainsString( 'Translations already in your site stay. Runs in progress stop. You can connect again any time.', $dialog );
		$this->assertStringNotContainsString( 'sc-settings-form', $dialog );

		$_GET     = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'sources',
		);
		$_POST    = array( UnSparCard::DISCONNECT_NONCE_FIELD => wp_create_nonce( UnSparCard::DISCONNECT_NONCE_ACTION ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.
		$redirect = SettingsScreen::handle();
		$_POST    = array();
		$_REQUEST = array();

		$this->assertStringContainsString( 'notice=unspar_disconnected', (string) $redirect );
		$this->assertStringContainsString(
			'UnSpar is disconnected.',
			$this->render(
				array(
					'tab'    => 'sources',
					'notice' => 'unspar_disconnected',
				)
			)
		);
		$this->assertStringContainsString( 'data-sitechorus-unspar="not_connected"', $this->card() );
	}

	public function test_an_ended_or_copied_connection_says_why_and_offers_to_connect_again(): void {
		$this->connect_by_oauth();
		$this->unspar->expire_connections();
		( new Connection() )->update( array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );
		$this->submit( array( 'sitechorus_test' => 'unspar' ) );

		$html = $this->card();
		$this->assertStringContainsString( '<span class="sc-pill sc-pill--broken">Connection ended</span>', $html, 'A connection that ended has the problem colour, like the callout under it.' );
		$this->assertStringContainsString( 'The UnSpar connection ended. It was not used for 30 days. Translations already in your site stay.', $html );
		$this->assertStringContainsString( 'Last connected to UnSpar (Birkenhof).', $html );
		$this->assertStringContainsString( '>Connect again</button>', $html );

		// A copy of the site has both its addresses on its own host.
		$this->connect_by_oauth();
		update_option( 'home', 'https://copy.example.org' );
		update_option( 'siteurl', 'https://copy.example.org' );
		$html = $this->card();
		$this->assertStringContainsString( 'This connection belongs to example.org. Connect again for this site.', $html );
		$this->assertStringContainsString( '>Connect again</button>', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-unspar-address', $html );
	}

	public function test_a_site_whose_admin_is_on_another_host_offers_only_the_key(): void {
		update_option( 'siteurl', 'https://admin.example.org' );
		$sentence = 'The one-click connection needs the site and its admin on one address. This site is at example.org, but its admin is at admin.example.org. Paste a team API key instead.';

		$html = $this->card();
		$this->assertStringContainsString( 'data-sitechorus-unspar="not_connected"', $html );
		$this->assertStringContainsString( '<p data-sitechorus-unspar-address>' . $sentence . '</p>', $html );
		$this->assertStringNotContainsString( 'value="connect"', $html, 'No button that would fail after the approval.' );
		$this->assertStringNotContainsString( '<summary>', $html, 'The field is shown, not behind a disclosure.' );
		$this->assertStringContainsString( 'name="unspar_api_key"', $html );
		$this->assertStringNotContainsString( 'siteurl', $html, 'It never asks to change WordPress\'s addresses.' );
		$this->assertSame( array(), HttpRecorder::urls(), 'The check contacts nobody.' );

		// An ended connection offers no "Connect again" there either.
		update_option( 'siteurl', 'https://example.org' );
		$this->connect_by_oauth();
		$this->unspar->expire_connections();
		( new Connection() )->update( array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );
		$this->submit( array( 'sitechorus_test' => 'unspar' ) );
		update_option( 'siteurl', 'https://admin.example.org' );

		$html = $this->card();
		$this->assertStringContainsString( 'The UnSpar connection ended.', $html );
		$this->assertStringNotContainsString( '>Connect again</button>', $html );
		$this->assertStringContainsString( '<p data-sitechorus-unspar-address>' . $sentence . '</p>', $html );
		$this->assertStringContainsString( 'name="unspar_api_key"', $html );

		// A connected card does not change.
		$this->data( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => $this->unspar->add_key() ) ) );
		$html = $this->card();
		$this->assertStringContainsString( 'Connected with a key', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-unspar-address', $html );
	}

	public function test_connecting_from_the_callback_after_a_refusal_shows_the_address_state(): void {
		update_option( 'siteurl', 'https://admin.example.org' );

		// The callback's "Connect UnSpar" posts to the card, which is refused before UnSpar and says why.
		$this->assertNull( $this->submit( array( 'sitechorus_unspar' => 'connect' ) ) );
		$html = $this->card();
		$this->assertStringContainsString( 'data-sitechorus-unspar-address', $html );
		$this->assertStringContainsString( 'This site is at example.org, but its admin is at admin.example.org.', $html );
		$this->assertStringContainsString( 'name="unspar_api_key"', $html );
		$this->assertSame( array(), $this->unspar->requests );
	}

	public function test_a_free_start_under_review_is_named_and_never_offered_as_free(): void {
		$this->unspar->set_balance( 0 );
		$this->unspar->set_allowance_state( 'under_review' );
		$this->connect_by_oauth();

		$this->assertSame( 'under_review', $this->unspar_item()['allowance_state'] );
		$html = $this->card();
		$this->assertStringContainsString( 'data-sitechorus-unspar-free-start-review', $html );
		$this->assertStringContainsString( 'Your free start is being checked. UnSpar checks some new sign-ups before it grants the free words; until then, buy credits to translate now, or ask UnSpar&#039;s support to finish the check.', $html );
		$this->assertStringContainsString( 'Buy credits', $html );
		$this->assertStringNotContainsString( 'no credits left', $html, 'One callout: the free start being checked.' );
		$this->assertStringNotContainsString( 'free words left', $html );
		$this->assertStringNotContainsString( 'Free to start', $html );
	}

	public function test_a_whoami_without_the_free_start_state_reads_as_before(): void {
		$this->unspar->set_allowance_state( 'omit' );
		$this->connect_by_oauth();
		// This one answer imitates an UnSpar from before the field, which the pinned document no longer allows.
		$this->unspar->api_answers = array_values( array_filter( $this->unspar->api_answers, static fn ( array $answer ): bool => ! str_ends_with( (string) $answer['path'], '/whoami' ) ) );

		$item = $this->unspar_item();
		$this->assertNull( $item['allowance_state'] );
		$this->assertSame(
			array(
				'left'  => 3200,
				'total' => 5000,
			),
			$item['allowance_words']
		);
		$html = $this->card();
		$this->assertStringContainsString( '<b class="sc-num">3,200</b><span>free words left</span>', $html );
		$this->assertStringNotContainsString( 'data-sitechorus-unspar-free-start-review', $html );
	}

	public function test_after_a_disconnect_the_card_says_automatic_updates_wait_and_turns_them_off(): void {
		$this->connect_by_oauth();
		( new \SiteChorus\Sources\SourceService() )->update( \SiteChorus\Security\Actor::current(), 'unspar', array( 'auto_update' => true ), false );
		( new \SiteChorus\Sources\UnSpar\UnSparService() )->disconnect( \SiteChorus\Security\Actor::current(), false );

		$html = $this->card();
		$this->assertStringContainsString( 'data-sitechorus-unspar="not_connected"', $html );
		$this->assertStringContainsString( 'Automatic updates are on, but UnSpar is not connected. They wait until you connect again.', $html );
		$this->assertStringContainsString( 'name="sitechorus_auto_update_off" value="unspar"', $html );
		$this->assertStringContainsString( '>Turn off<', $html );

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( array( 'sitechorus_auto_update_off' => 'unspar' ) ) );
		$this->assertNull( ( new SettingsStore() )->get()->auto_update( 'unspar' ) );
		$this->assertStringNotContainsString( 'data-sitechorus-unspar-auto-update-waiting', $this->card() );
	}

	public function test_a_cancel_in_unspar_comes_back_to_the_card_with_the_sentence(): void {
		$_GET = array();

		foreach ( $this->unspar->deny( $this->start() ) as $name => $value ) {
			$_GET[ $name ] = $value;
		}

		$redirect = UnSparCallbackScreen::handle();
		$this->assertStringContainsString( 'notice=unspar_cancelled', (string) $redirect );
		$this->assertStringContainsString(
			'You cancelled in UnSpar. Nothing was connected.',
			$this->render(
				array(
					'tab'    => 'sources',
					'notice' => 'unspar_cancelled',
				)
			)
		);
	}

	public function test_people_who_do_not_manage_cannot_open_the_callback(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( current_user_can( \SiteChorus\Security\Capabilities::MANAGE ) );
		$this->assertSame( 'expired', ( new \SiteChorus\Sources\UnSpar\UnSparService() )->finish( \SiteChorus\Security\Actor::current(), $this->unspar->approve( $this->start_as_admin() ) )['outcome'] );
		$this->assertNull( $this->stored() );
	}

	/**
	 * Start connecting as the administrator, then come back.
	 *
	 * @return string
	 */
	private function start_as_admin(): string {
		$user = get_current_user_id();
		wp_set_current_user( $this->admin );
		$url = $this->start();
		wp_set_current_user( $user );

		return $url;
	}

	/**
	 * The UnSpar card of the rendered tab.
	 *
	 * @return string
	 */
	private function card(): string {
		$html = $this->render( array( 'tab' => 'sources' ) );

		$this->assertSame( 1, preg_match( '#<section class="sc-card[^"]*sc-unspar".*?</section>#s', $html, $match ), 'The tab has the UnSpar card.' );

		return $match[0];
	}

	/**
	 * Render the screen.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	private function render( array $query ): string {
		$_GET = $query + array( 'page' => SettingsScreen::PAGE );
		ob_start();

		try {
			SettingsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Submit the Translation sources form.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return string|null Redirect.
	 */
	private function submit( array $fields ): ?string {
		$_GET     = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'sources',
		);
		$_POST    = $fields + array(
			SettingsForm::nonce_field( 'sources' ) => wp_create_nonce( SettingsForm::nonce_action( 'sources' ) ),
			'settings_complete'                    => '1',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- The test builds the request.

		try {
			return SettingsScreen::handle();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}
}
