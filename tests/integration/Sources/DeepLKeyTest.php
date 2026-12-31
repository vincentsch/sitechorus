<?php
/**
 * The DeepL key: saving, refusing, replacing and removing it over the API,
 * WP-CLI and the card, the test, readiness and uninstall. The key never
 * shows again.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sources;

use SiteChorus\Admin\SettingsForm;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Cli\SourcesCommand;
use SiteChorus\Runtime\Uninstaller;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeDeepL;
use SiteChorus\Tests\Support\HttpRecorder;

final class DeepLKeyTest extends DeepLTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function tear_down(): void {
		SettingsForm::reset();
		$_GET = array();

		parent::tear_down();
	}

	public function test_a_key_is_checked_with_deepl_stored_sealed_and_never_shown_again(): void {
		$response = $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => FakeDeepL::FREE_KEY ) );
		$answer   = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $answer ) );
		$this->assertTrue( $answer['changed'] );
		$this->assertTrue( $answer['source']['ready'] );
		$this->assertSame(
			array(
				'saved'     => true,
				'ends_with' => '3f9a',
				'plan'      => 'free',
				'state'     => 'ok',
			),
			array_intersect_key( $answer['source']['key'], array_flip( array( 'saved', 'ends_with', 'plan', 'state' ) ) )
		);
		$this->assertSame( 20000, $answer['source']['plan_usage']['used'] );
		$this->assertSame( 500000, $answer['source']['plan_usage']['limit'] );
		$this->assertSame( 480000, $answer['source']['plan_usage']['left'] );
		$this->assertSame( 'characters', $answer['source']['unit'] );
		$this->assertContains( 'de', $answer['source']['capabilities']['languages'] );
		$this->assertContains( 'en', $answer['source']['capabilities']['languages'] );
		$this->assertSame( array( 'GET /v2/usage', 'GET /v3/languages' ), $this->calls() );

		foreach ( $this->deepl->requests as $request ) {
			$this->assertSame( FakeDeepL::FREE, $request['host'], 'A Free key goes to DeepL API Free.' );
			$this->assertSame( FakeDeepL::FREE_KEY, $request['key'], 'The key travels in the header.' );
			$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, $request['url'] );
			$this->assertStringStartsWith( 'SiteChorus/', $request['user_agent'] );
			$this->assertSame( 30, $request['timeout'] );
		}

		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $answer ) );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $this->data( $this->api( 'GET', '/sources/deepl' ) ) ) );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( get_option( Account::OPTION ) ), 'The key is stored sealed.' );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $this->activity() ) );
		$this->assertSame( 'source_key_changed', $this->activity()[0]['action'] );
		$this->assertSame( 'Added a DeepL key.', $this->activity()[0]['message'] );
		$this->assertSame(
			array(
				'source' => 'deepl',
				'change' => 'added',
			),
			$this->activity()[0]['details']
		);

		global $wpdb;
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Account::OPTION ) ), 'The option is not autoloaded.' );
	}

	public function test_a_key_deepl_refuses_or_that_is_no_key_saves_nothing(): void {
		$refused = $this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => 'no-such-key:fx' ) ), 400, 'sitechorus_deepl_key_invalid' );

		$this->assertSame( 'DeepL did not accept this key. Copy it again from your DeepL account, under API keys.', $refused['message'] );
		$this->assertSame( 'api_key', $refused['data']['details']['errors'][0]['field'] );
		$this->assertSame( 'PATCH', $refused['data']['next_step']['api']['method'] );
		$this->assertFalse( get_option( Account::OPTION ) );
		$this->assertSame( array(), $this->activity() );
		$this->assertStringNotContainsString( 'no-such-key', (string) wp_json_encode( $refused ) );

		$this->deepl->requests = array();
		$this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => 'two words' ) ), 400, 'sitechorus_deepl_key_invalid' );
		$this->assertSame( array(), $this->calls(), 'A key that cannot be one is refused before DeepL is asked.' );
		$this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => 12 ) ), 400, 'sitechorus_invalid_parameter' );
	}

	public function test_without_an_answer_from_deepl_nothing_is_saved(): void {
		$this->deepl->fail( '#^/v2/usage$#', 'timeout' );

		$error = $this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => FakeDeepL::FREE_KEY ) ), 409, 'sitechorus_deepl_unreachable' );

		$this->assertSame( 'DeepL did not answer. Try again in a minute.', $error['message'] );
		$this->assertFalse( get_option( Account::OPTION ) );

		$this->deepl->fail( '#^/v2/usage$#', 503 );
		$this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => FakeDeepL::FREE_KEY ) ), 409, 'sitechorus_deepl_unreachable' );
		$this->assertFalse( get_option( Account::OPTION ) );
	}

	public function test_dry_runs_contact_nobody_and_change_nothing(): void {
		$dry = $this->data( $this->api( 'PATCH', '/sources/deepl', array( 'dry_run' => true ), array( 'api_key' => FakeDeepL::FREE_KEY ) ) );

		$this->assertTrue( $dry['dry_run'] );
		$this->assertFalse( $dry['source']['key']['saved'] );
		$this->assertSame( array(), $this->calls() );
		$this->assertFalse( get_option( Account::OPTION ) );

		$this->save_key();
		$removed = $this->data( $this->api( 'PATCH', '/sources/deepl', array( 'dry_run' => true ), array( 'api_key' => null ) ) );

		$this->assertTrue( $removed['dry_run'] );
		$this->assertTrue( $removed['changed'] );
		$this->assertTrue( $removed['source']['key']['saved'], 'The dry run keeps the key.' );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_replacing_and_removing_the_key(): void {
		$this->save_key();

		$paid = $this->save_key( FakeDeepL::PAID_KEY );

		$this->assertSame( 'paid', $paid['key']['plan'] );
		$this->assertSame( '7c2e', $paid['key']['ends_with'] );
		$this->assertNull( $paid['plan_usage']['limit'], 'A plan without a limit has none.' );
		$this->assertNull( $paid['plan_usage']['left'] );
		$this->assertSame( 'Replaced the DeepL key.', $this->activity()[0]['message'] );

		$removed = $this->data( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => null ) ) );

		$this->assertTrue( $removed['changed'] );
		$this->assertFalse( $removed['source']['key']['saved'] );
		$this->assertNull( $removed['source']['plan_usage'] );
		$this->assertFalse( $removed['source']['ready'] );
		$this->assertSame( 'no_key', $removed['source']['reason'] );
		$this->assertSame( 'Add your key in Translation sources.', $removed['source']['next_step'] );
		$this->assertNull( $removed['source']['capabilities']['languages'] );
		$this->assertSame( array(), $this->calls(), 'Removing contacts nobody.' );
		$this->assertFalse( get_option( Account::OPTION ) );
		$this->assertSame( 'Removed the DeepL key.', $this->activity()[0]['message'] );

		// Removing again changes nothing; UnSpar's key is not removed this way.
		$this->assertFalse( $this->data( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => null ) ) )['changed'] );
		$this->assertCount( 3, $this->activity() );
		$unspar = $this->assert_error( $this->api( 'PATCH', '/sources/unspar', array(), array( 'api_key' => null ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'UnSpar\'s key is not removed this way. Disconnect UnSpar instead.', $unspar['message'] );
		$typed = $this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => 123 ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertStringContainsString( 'body[api_key]', $typed['message'] );
		$this->assert_error( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'api_key' => 'abc' ) ), 400, 'sitechorus_invalid_setting' );
	}

	public function test_the_test_reads_the_plans_use_and_the_languages(): void {
		$this->save_key();
		$this->deepl->set_usage( FakeDeepL::FREE_KEY, 30000, 500000 );

		$tested = $this->data( $this->api( 'POST', '/sources/deepl/test' ) );

		$this->assertTrue( $tested['ok'] );
		$this->assertSame( 'DeepL accepted the key. 470,000 characters left on your DeepL plan.', $tested['message'] );
		$this->assertSame( 470000, $tested['source']['plan_usage']['left'] );
		$this->assertSame( array( 'GET /v2/usage', 'GET /v3/languages' ), $this->calls() );

		// No answer: the test says so and changes nothing.
		$this->deepl->requests = array();
		$this->deepl->set_usage( FakeDeepL::FREE_KEY, 40000, 500000 );
		$this->deepl->fail( '#^/v2/usage$#', 'refused' );
		$error = $this->assert_error( $this->api( 'POST', '/sources/deepl/test' ), 409, 'sitechorus_deepl_unreachable' );
		$this->assertSame( 'DeepL did not answer. Try again in a minute.', $error['message'] );
		$this->assertSame( 470000, $this->data( $this->api( 'GET', '/sources/deepl' ) )['plan_usage']['left'] );

		// A plan without a limit.
		$this->save_key( FakeDeepL::PAID_KEY );
		$this->assertSame( 'DeepL accepted the key. Your DeepL plan has no character limit.', $this->data( $this->api( 'POST', '/sources/deepl/test' ) )['message'] );

		// A key revoked in the DeepL account turns the source to key_refused.
		$this->deepl->revoke_key( FakeDeepL::PAID_KEY );
		$refused = $this->data( $this->api( 'POST', '/sources/deepl/test' ) );

		$this->assertFalse( $refused['ok'] );
		$this->assertSame( 'key_refused', $refused['source']['reason'] );
		$this->assertSame( 'Replace the key in Translation sources.', $refused['source']['next_step'] );
		$this->assertSame( 'refused', $refused['source']['key']['state'] );
		$this->assertSame( 'key_refused', $this->data( $this->api( 'GET', '/' ) )['features']['sources'][3]['reason'] );
	}

	public function test_reads_and_the_card_contact_nobody_and_never_show_the_key(): void {
		$this->save_key();

		$this->data( $this->api( 'GET', '/sources' ) );
		$this->data( $this->api( 'GET', '/sources/deepl' ) );
		$this->data( $this->api( 'GET', '/' ) );
		$html = $this->card();

		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), HttpRecorder::urls() );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, $html );
		$this->assertStringContainsString( 'data-sitechorus-deepl="ok"', $html );
		$this->assertStringContainsString( 'Saved key ending in 3f9a (DeepL API Free)', $html );
		$this->assertStringContainsString( '480,000 of 500,000 characters left, checked 1 minute ago.', $html, 'The key counts as saved a minute ago.' );
		$this->assertStringContainsString( 'name="sitechorus_test" value="deepl"', $html );
		$this->assertStringContainsString( 'name="monthly_cap[deepl]"', $html );
		$this->assertStringContainsString( 'name="auto_update[deepl]"', $html );
		$this->assertStringContainsString( '<summary>Replace key</summary>', $html );
		$this->assertStringContainsString( '<summary>Remove key</summary>', $html );
		$this->assertStringContainsString( 'SiteChorus forgets the key. Glossaries it made in your DeepL account stay there. Translations already in the site stay.', $html );
		$this->assertStringContainsString( 'For German, DeepL follows your notes.', $html );
		$this->assertStringContainsString( 'DeepL gets the texts you translate and the title of their page, with your glossary and translation notes. The texts of a page&#039;s images go along when they are included.', $html );
		$this->assertStringNotContainsString( 'button-primary', $html, 'The tab\'s Save stays its one filled button.' );
	}

	public function test_the_card_saves_a_key_on_its_own_and_a_refused_one_leaves_the_rest_as_it_was(): void {
		wp_set_current_user( $this->admin() );
		$html = $this->card();

		$this->assertStringContainsString( 'data-sitechorus-deepl="none"', $html );
		$this->assertStringContainsString( 'Not set up', $html );
		$this->assertStringContainsString( 'type="password" id="sitechorus-deepl-api-key" name="deepl_api_key" value=""', $html );
		$this->assertStringContainsString( 'Find it in your DeepL account under API keys. Free and paid keys both work.', $html );
		$this->assertStringContainsString( 'name="sitechorus_deepl" value="key"', $html );
		$this->assertStringContainsString( '>Save key</button>', $html );

		$this->assertNull(
			$this->submit(
				array(
					'sitechorus_deepl' => 'key',
					'deepl_api_key'    => 'wrong-key:fx',
					'monthly_cap'      => array( 'deepl' => '1234' ),
				)
			)
		);
		$html = $this->card();
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
		$this->assertStringContainsString( 'DeepL did not accept this key. Copy it again from your DeepL account, under API keys.', $html );
		$this->assertStringNotContainsString( 'wrong-key', $html, 'The key is never written back into the page.' );
		$this->assertNull( ( new \SiteChorus\Settings\SettingsStore() )->get()->monthly_cap( 'deepl' ), 'Nothing else on the tab was saved.' );
		$this->assertFalse( get_option( Account::OPTION ) );
		SettingsForm::reset();

		$redirect = (string) $this->submit(
			array(
				'sitechorus_deepl' => 'key',
				'deepl_api_key'    => FakeDeepL::FREE_KEY,
			)
		);
		$this->assertStringContainsString( 'notice=deepl_key_saved', $redirect );

		$page = $this->render(
			array(
				'tab'    => 'sources',
				'notice' => 'deepl_key_saved',
			)
		);
		$this->assertStringContainsString( 'DeepL accepted the key. 480,000 characters left on your DeepL plan.', $page );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, $page );

		$this->assertStringContainsString(
			'notice=deepl_key_removed',
			(string) $this->submit( array( 'sitechorus_deepl' => 'remove' ) )
		);
		$this->assertFalse( get_option( Account::OPTION ) );
		$this->assertStringContainsString(
			'SiteChorus forgot the DeepL key. Translations already in your site stay.',
			$this->render(
				array(
					'tab'    => 'sources',
					'notice' => 'deepl_key_removed',
				)
			)
		);
	}

	public function test_a_refused_key_shows_one_sentence_and_replace_key(): void {
		$this->save_key();
		$this->deepl->revoke_key( FakeDeepL::FREE_KEY );
		$this->data( $this->api( 'POST', '/sources/deepl/test' ) );

		$html = $this->card();

		$this->assertStringContainsString( 'data-sitechorus-deepl="refused"', $html );
		$this->assertStringContainsString( '<span class="sc-pill sc-pill--broken">Key not working</span>', $html, 'A key that stopped working has the problem colour.' );
		$this->assertStringContainsString( 'Key not working', $html );
		$this->assertStringContainsString( 'DeepL no longer accepts the saved key.', $html );
		$this->assertStringContainsString( '>Replace key</button>', $html );
		$this->assertStringNotContainsString( 'name="sitechorus_test"', $html );
	}

	public function test_a_key_the_site_can_no_longer_read_says_so(): void {
		$this->save_key();
		$stored                  = get_option( Account::OPTION );
		$stored['key']['sealed'] = 'not-a-sealed-key';
		update_option( Account::OPTION, $stored, false );

		$source = $this->data( $this->api( 'GET', '/sources/deepl' ) );

		$this->assertFalse( $source['ready'] );
		$this->assertSame( 'key_unreadable', $source['reason'] );
		$this->assertStringContainsString( 'SiteChorus can no longer read the saved DeepL key.', $this->card() );
		$this->assertSame( array(), $this->calls() );
	}

	public function test_wp_cli_saves_and_removes_the_key_from_standard_input(): void {
		$dry = $this->run_command( static fn ( SourcesCommand $command ) => $command->deepl( array( 'key' ), array( 'dry-run' => true ) ), FakeDeepL::FREE_KEY . "\n" );

		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array(), $this->calls(), 'A dry run contacts nobody.' );
		$this->assertFalse( get_option( Account::OPTION ) );

		$saved = $this->run_command( static fn ( SourcesCommand $command ) => $command->deepl( array( 'key' ), array() ), FakeDeepL::FREE_KEY . "\n" );

		$this->assertTrue( $saved['source']['key']['saved'] );
		$this->assertSame( '3f9a', $saved['source']['key']['ends_with'] );
		$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $saved ) );

		$this->deepl->requests = array();
		$this->assertTrue( $this->run_command( static fn ( SourcesCommand $command ) => $command->deepl( array( 'remove-key' ), array( 'dry-run' => true ) ) )['dry_run'] );
		$this->assertNotFalse( get_option( Account::OPTION ) );

		$removed = $this->run_command( static fn ( SourcesCommand $command ) => $command->deepl( array( 'remove-key' ), array() ) );

		$this->assertFalse( $removed['source']['key']['saved'] );
		$this->assertFalse( get_option( Account::OPTION ) );
		$this->assertSame( array(), $this->calls() );
	}

	public function test_uninstall_forgets_the_key_without_calling_deepl_and_keeps_the_rest(): void {
		$this->save_key();
		$editions = get_option( 'sitechorus_editions' );

		Uninstaller::uninstall_site();

		$this->assertFalse( get_option( Account::OPTION ) );
		$this->assertSame( $editions, get_option( 'sitechorus_editions' ), 'The site keeps its other data.' );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_data_and_privacy_names_what_is_stored_for_deepl(): void {
		$html = $this->render( array( 'tab' => 'privacy' ) );

		$this->assertStringContainsString( 'When you add a DeepL key: the key, encrypted with your site&#039;s security keys, and how much of your DeepL plan is used. Deleting the plugin always forgets it.', $html );
	}

	/**
	 * The DeepL card of the rendered tab.
	 *
	 * @return string
	 */
	private function card(): string {
		$html = $this->render( array( 'tab' => 'sources' ) );

		$this->assertSame( 1, preg_match( '#<section class="sc-card[^"]*sc-deepl".*?</section>#s', $html, $match ), 'The tab has the DeepL card.' );

		return $match[0];
	}

	/**
	 * Render the settings screen as the administrator.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	private function render( array $query ): string {
		wp_set_current_user( $this->admin() );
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
	 * Submit the Translation sources form as the administrator.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return string|null Redirect.
	 */
	private function submit( array $fields ): ?string {
		wp_set_current_user( $this->admin() );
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

	/**
	 * Run a sources command and read the JSON it printed.
	 *
	 * @param callable $command Command, given the command object.
	 * @param string   $input   What standard input holds.
	 * @return array<string,mixed>
	 */
	private function run_command( callable $command, string $input = '' ): array {
		$stream = fopen( 'php://memory', 'r+' );
		fwrite( $stream, $input );
		rewind( $stream );
		wp_set_current_user( $this->admin() );
		ob_start();

		try {
			$command( new SourcesCommand( $stream ) );
		} finally {
			$output = (string) ob_get_clean();
			fclose( $stream );
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return $data;
	}

	/**
	 * Activity, newest first.
	 *
	 * @return list<array{action:string,message:string,details:mixed}>
	 */
	private function activity(): array {
		global $wpdb;

		$rows = $wpdb->get_results( "SELECT action, message, details FROM {$wpdb->prefix}sitechorus_activity WHERE action LIKE 'source_key%' ORDER BY id DESC", ARRAY_A );

		return array_map(
			static fn ( array $row ): array => array(
				'action'  => (string) $row['action'],
				'message' => (string) $row['message'],
				'details' => json_decode( (string) $row['details'], true ),
			),
			is_array( $rows ) ? $rows : array()
		);
	}
}
