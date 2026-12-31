<?php
/**
 * IndexNow and a hidden x-default through the settings API, the launch
 * answer and WP-CLI.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Cli\SeoCommand;
use SiteChorus\Cli\SettingsCommand;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowRun;
use SiteChorus\Seo\IndexNowSenders;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\FakeIndexNow;

final class IndexNowSettingsApiTest extends ApiTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		Placements::forget();
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		remove_all_filters( IndexNowSenders::FILTER );
		Placements::forget();
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * Run a WP-CLI command and decode its JSON.
	 *
	 * @param callable $command Command.
	 * @return array<string,mixed>
	 */
	private function run_command( callable $command ): array {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );
		$this->assertSame( 1, $data['schema_version'] ?? null );

		return $data;
	}

	public function test_get_settings_answers_the_indexnow_state(): void {
		$indexnow = $this->data( $this->api( 'GET', '/settings' ) )['indexnow'];

		$this->assertSame(
			array(
				'enabled'      => false,
				'key_url'      => null,
				'other_sender' => null,
				'pending'      => array(
					'pages'    => 0,
					'launches' => array(),
				),
				'last'         => null,
				'sentence'     => 'SiteChorus does not tell search engines about changes. They find new and changed pages on their next visit.',
			),
			$indexnow
		);
	}

	public function test_patch_settings_turns_indexnow_on_with_a_summary_on_both_calls(): void {
		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'indexnow' => array( 'enabled' => true ) ) ) );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( array( 'indexnow' ), $preview['fields'] );
		$this->assertSame( array( 'Would change whether search engines are told about changes (IndexNow).', 'SiteChorus would tell search engines about new and changed pages (IndexNow).' ), $preview['summary'] );
		$this->assertFalse( ( new SettingsStore() )->get()->indexnow, 'A dry run changes nothing.' );
		$this->assertSame( '', IndexNowState::get()['key'], 'A dry run makes no key.' );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) ) );
		$this->assertFalse( $changed['dry_run'] );
		$this->assertSame( array( 'Changed whether search engines are told about changes (IndexNow).', 'SiteChorus now tells search engines about new and changed pages (IndexNow).' ), $changed['summary'] );

		$key = IndexNowState::get()['key'];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );
		$this->assertTrue( $changed['settings']['indexnow']['enabled'] );
		$this->assertSame( 'http://example.org/' . $key . '.txt', $changed['settings']['indexnow']['key_url'] );
		$this->assertSame( 'SiteChorus tells search engines about new and changed pages in your live languages a few minutes after they change.', $changed['settings']['indexnow']['sentence'] );
		$this->assertSame( $changed['settings'], $this->data( $this->api( 'GET', '/settings' ) ) );

		$line = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'settings_changed', $line['action'] );
		$this->assertSame( 'Changed whether search engines are told about changes (IndexNow).', $line['message'] );

		// The same value again changes nothing, and says so.
		$again = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );

		// Off: the queue empties and the key stays.
		self::factory()->post->create(
			array(
				'post_title'  => 'Seeds',
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 1, $this->data( $this->api( 'GET', '/settings' ) )['indexnow']['pending']['pages'] );
		$off = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => false ) ) ) );
		$this->assertSame( 'SiteChorus no longer tells search engines about changes (IndexNow).', $off['summary'][1] );
		$this->assertNull( $off['settings']['indexnow']['key_url'] );
		$this->assertSame( 0, $off['settings']['indexnow']['pending']['pages'] );
		$this->assertSame( $key, IndexNowState::get()['key'] );

		$dry_off = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'indexnow' => array( 'enabled' => true ) ) ) );
		$this->assertSame( 'SiteChorus would tell search engines about new and changed pages (IndexNow).', $dry_off['summary'][1] );
		$this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) );
		$this->assertSame( 'SiteChorus would no longer tell search engines about changes (IndexNow).', $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'indexnow' => array( 'enabled' => false ) ) ) )['summary'][1] );
	}

	public function test_other_writes_of_the_settings_say_what_changed_on_the_real_call_too(): void {
		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'delete_data_on_uninstall' => true ) ) );
		$this->assertSame( array( 'Changed whether deleting SiteChorus deletes its data.' ), $changed['summary'] );

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'delete_data_on_uninstall' => true ) ) );
		$this->assertSame( array( 'Nothing would change.' ), $preview['summary'] );
	}

	public function test_indexnow_takes_only_enabled(): void {
		$refused = $this->assert_error(
			$this->api(
				'PATCH',
				'/settings',
				array(),
				array(
					'indexnow' => array(
						'enabled' => true,
						'key'     => 'mine',
					),
				)
			),
			400,
			'sitechorus_invalid_setting'
		);
		$this->assertSame( 'Only "enabled" can be changed.', $refused['message'] );
		$this->assertSame( 'indexnow', $refused['data']['details']['errors'][0]['field'] ?? null );

		foreach ( array( true, array( 'enabled' => 'yes' ), array() ) as $value ) {
			$wrong = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'indexnow' => $value ) ), 400, 'sitechorus_invalid_setting' );
			$this->assertSame( 'Send "indexnow" as {"enabled": true} or {"enabled": false}.', $wrong['message'] );
		}

		$this->assertFalse( ( new SettingsStore() )->get()->indexnow );
	}

	public function test_the_settings_name_another_sender_and_a_discouraging_site(): void {
		$this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) );
		add_filter( IndexNowSenders::FILTER, static fn (): string => 'IndexNow' );

		$indexnow = $this->data( $this->api( 'GET', '/settings' ) )['indexnow'];
		$this->assertSame( 'IndexNow', $indexnow['other_sender'] );
		$this->assertSame( 'IndexNow already tells search engines about new and changed pages, translations included. SiteChorus leaves that to IndexNow and tells them only when a language goes live.', $indexnow['sentence'] );

		update_option( 'blog_public', '0' );
		$this->assertSame( 'Your site asks search engines not to index it (Settings, Reading), so SiteChorus sends nothing.', $this->data( $this->api( 'GET', '/settings' ) )['indexnow']['sentence'] );
	}

	public function test_only_people_who_manage_sitechorus_get_the_keys_address(): void {
		$this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) );
		$key     = IndexNowState::get()['key'];
		$address = 'http://example.org/' . $key . '.txt';

		// A refused send, stored as an earlier version stored it: with the address in its sentence.
		$state         = IndexNowState::get();
		$state['last'] = array(
			'at'        => '2026-12-16T09:40:12Z',
			'kind'      => 'changes',
			'edition'   => null,
			'host'      => 'example.org',
			'addresses' => 3,
			'result'    => 'refused',
			'status'    => 403,
			'sentence'  => 'IndexNow could not read the key file at ' . $address . '. Open that address: it must show the key.',
		);
		IndexNowState::save( $state );

		$admin = $this->data( $this->api( 'GET', '/settings' ) )['indexnow'];
		$this->assertSame( $address, $admin['key_url'] );
		$this->assertSame( 'IndexNow could not read the key file at ' . $address . '. Open that address: it must show the key. A security plugin or a cache may block it. SiteChorus does not send these addresses again.', $admin['last']['sentence'] );

		// An Editor may read the settings, and the state without the key.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->login_with_application_password( $editor );
		$response = $this->api( 'GET', '/settings' );
		$read     = $this->data( $response )['indexnow'];
		$this->assertNull( $read['key_url'] );
		$this->assertTrue( $read['enabled'] );
		$this->assertSame( 'IndexNow could not read the key file. Someone who manages SiteChorus can open its address under Settings, Addresses.', $read['last']['sentence'] );
		$this->assertSame( array( 'refused', 403, 'example.org' ), array( $read['last']['result'], $read['last']['status'], $read['last']['host'] ) );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( $response->get_data() ), 'The key is nowhere in the answer.' );

		// WP-CLI answers as its user: the Editor, and the trusted command line without one.
		$as_editor = $this->run_command( static fn () => ( new SettingsCommand() )->get( array( 'indexnow' ), array() ) );
		$this->assertSame( $read, $as_editor['indexnow'] );
		wp_set_current_user( 0 );
		$as_server = $this->run_command( static fn () => ( new SettingsCommand() )->get( array( 'indexnow' ), array() ) );
		$this->assertSame( $admin, $as_server['indexnow'] );
	}

	public function test_without_readable_addresses_the_settings_say_why_nothing_goes_out(): void {
		$sentence = 'Readable addresses are off, so search engines cannot fetch the IndexNow key and SiteChorus sends nothing until you turn them on.';
		$this->set_permalink_structure( '' );

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'indexnow' => array( 'enabled' => true ) ) ) );
		$this->assertSame( array( 'Would change whether search engines are told about changes (IndexNow).', 'SiteChorus would tell search engines about new and changed pages (IndexNow).', $sentence ), $preview['summary'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) ) );
		$this->assertSame( $sentence, $changed['summary'][2] ?? null );
		$this->assertSame( $sentence, $changed['settings']['indexnow']['sentence'] );

		// A language that goes live is not announced either, and its launch does not promise it.
		$this->add_edition( 'fr', 'French', false );
		$facts = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertFalse( $facts['indexnow'] );
		$this->assertNotContains( 'SiteChorus also tells them through IndexNow a few minutes after the launch.', $facts['sentences'] );

		// A site that asks search engines not to index it says that first; another sender's sentence comes after both.
		add_filter( IndexNowSenders::FILTER, static fn (): string => 'IndexNow' );
		$this->assertSame( $sentence, $this->data( $this->api( 'GET', '/settings' ) )['indexnow']['sentence'] );
		update_option( 'blog_public', '0' );
		$this->assertStringStartsWith( 'Your site asks search engines not to index it', $this->data( $this->api( 'GET', '/settings' ) )['indexnow']['sentence'] );
		update_option( 'blog_public', '1' );
		remove_all_filters( IndexNowSenders::FILTER );

		$this->set_permalink_structure( '/%postname%/' );
		$this->assertSame( 'SiteChorus tells search engines about new and changed pages in your live languages a few minutes after they change.', $this->data( $this->api( 'GET', '/settings' ) )['indexnow']['sentence'] );
	}

	public function test_a_hidden_x_default_is_stored_with_its_sentence(): void {
		$this->add_edition( 'fr', 'French', false );

		$preview = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'x_default' => 'fr' ) ) );
		$this->assertSame( array( 'Would change the default version for search engines.', 'French is hidden. Pages get no x-default link until French goes live.' ), $preview['summary'] );

		$changed = $this->data( $this->api( 'PATCH', '/settings', array(), array( 'x_default' => 'fr' ) ) );
		$this->assertSame( 'fr', $changed['settings']['x_default'] );
		$this->assertSame( array( 'Changed the default version for search engines.', 'French is hidden. Pages get no x-default link until French goes live.' ), $changed['summary'] );

		$refused = $this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'x_default' => 'xx' ) ), 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'Choose one of your languages for x-default, or "none" to leave it out.', $refused['message'] );
		$this->assertSame( 'fr', ( new SettingsStore() )->get()->x_default );
	}

	public function test_the_launch_says_when_indexnow_and_x_default_apply(): void {
		$this->add_edition( 'fr', 'French', false );
		self::factory()->post->create(
			array(
				'post_title'  => 'Seeds',
				'post_status' => 'publish',
			)
		);

		$plain = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertFalse( $plain['indexnow'] );
		$this->assertFalse( $plain['x_default'] );
		$this->assertNotContains( 'SiteChorus also tells them through IndexNow a few minutes after the launch.', $plain['sentences'] );

		$this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) );
		$this->api( 'PATCH', '/settings', array(), array( 'x_default' => 'fr' ) );

		$facts = $this->data( $this->api( 'POST', '/editions/fr/launch', array( 'dry_run' => 'true' ) ) )['facts'];
		$this->assertTrue( $facts['indexnow'] );
		$this->assertTrue( $facts['x_default'] );
		$search = array_search( 'Search engines are told about the French pages through language links and the sitemap.', $facts['sentences'], true );
		$this->assertIsInt( $search );
		$this->assertSame( 'SiteChorus also tells them through IndexNow a few minutes after the launch.', $facts['sentences'][ $search + 1 ] );
		$this->assertSame( 'French is the default version for search engines (x-default), so after the launch, pages with a version in French name it as the default.', $facts['sentences'][ $search + 2 ] );
		$this->assertFalse( ( new IndexNowQueue() )->has_work(), 'A dry run queues nothing.' );

		$launched = $this->data( $this->api( 'POST', '/editions/fr/launch' ) );
		$this->assertContains( 'SiteChorus also tells them through IndexNow within a few minutes.', $launched['summary'] );
		$this->assertContains( 'French is the default version for search engines (x-default): pages with a version in French now name it as the default.', $launched['summary'] );
		$this->assertSame( array( 'fr' ), $this->data( $this->api( 'GET', '/settings' ) )['indexnow']['pending']['launches'] );
	}

	public function test_a_language_set_live_through_its_update_sends_its_addresses_once(): void {
		$this->add_edition( 'fr', 'French', false );
		$graines = self::factory()->post->create(
			array(
				'post_title'  => 'Graines',
				'post_status' => 'publish',
			)
		);
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $graines ), 'fr' );
		$this->api( 'PATCH', '/settings', array(), array( 'indexnow' => array( 'enabled' => true ) ) );

		$this->assertSame( 200, $this->api( 'PATCH', '/editions/fr', array(), array( 'state' => 'live' ) )->get_status() );

		$this->assertSame( array( 'fr' => null ), ( new IndexNowQueue() )->all()['launches'] );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => IndexNow::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);

		$fake = new FakeIndexNow();
		$fake->install();

		try {
			( new IndexNowRun() )->run();
			$state            = IndexNowState::get();
			$state['sent_at'] = null;
			IndexNowState::save( $state );
			( new IndexNowRun() )->run();
		} finally {
			$fake->uninstall();
		}

		$this->assertSame( array( array( 'http://example.org/fr/', 'http://example.org/fr/graines/' ) ), $fake->url_lists(), 'French goes out once, its home first.' );
		$this->assertSame( 'launch', IndexNowState::get()['last']['kind'] ?? null );
		$this->assertFalse( ( new IndexNowQueue() )->has_work() );
	}

	public function test_wp_cli_turns_indexnow_on_and_shows_its_state(): void {
		$preview = $this->run_command(
			static fn () => ( new SeoCommand() )->indexnow(
				array(),
				array(
					'notify'  => 'on',
					'dry-run' => true,
				)
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertTrue( $preview['changed'] );
		$this->assertSame( array( 'Would change whether search engines are told about changes (IndexNow).', 'SiteChorus would tell search engines about new and changed pages (IndexNow).' ), $preview['summary'] );
		$this->assertFalse( ( new SettingsStore() )->get()->indexnow );

		$on = $this->run_command( static fn () => ( new SeoCommand() )->indexnow( array(), array( 'notify' => 'on' ) ) );
		$this->assertSame( 'SiteChorus now tells search engines about new and changed pages (IndexNow).', $on['summary'][1] );
		$this->assertTrue( $on['indexnow']['enabled'] );
		$this->assertTrue( ( new SettingsStore() )->get()->indexnow );

		$read = $this->run_command( static fn () => ( new SettingsCommand() )->get( array( 'indexnow' ), array() ) );
		$this->assertSame( array( 'schema_version', 'indexnow' ), array_keys( $read ) );
		$this->assertSame( $this->data( $this->api( 'GET', '/settings' ) )['indexnow'], $read['indexnow'] );

		$off = $this->run_command( static fn () => ( new SeoCommand() )->indexnow( array(), array( 'notify' => 'off' ) ) );
		$this->assertSame( 'SiteChorus no longer tells search engines about changes (IndexNow).', $off['summary'][1] );
		$this->assertFalse( ( new SettingsStore() )->get()->indexnow );
	}
}
