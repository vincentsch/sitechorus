<?php
/**
 * SiteChorus's part of Tools → Export Personal Data: the person's activity,
 * connected tools, translation runs as they may read them and SiteChorus's
 * user meta, in pages, never a token or a hash, and through WordPress's own
 * export file.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Privacy;

use SiteChorus\Auth\Clients;
use SiteChorus\Privacy\PersonalDataExporter;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\Ulid;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_User;
use ZipArchive;

final class PersonalDataExportTest extends JobsTestCase {

	/**
	 * Lena Hartmann, an administrator who translates.
	 *
	 * @var int
	 */
	private int $lena;

	public function set_up(): void {
		parent::set_up();

		$this->lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
				'user_email'   => 'lena@example.com',
			)
		);

		if ( is_multisite() ) {
			grant_super_admin( $this->lena );
		}
	}

	/**
	 * Every page of the export of an address, as WordPress asks for them.
	 *
	 * @param string $email Address.
	 * @return array{items:list<array<string,mixed>>,pages:int}
	 */
	private function export_all( string $email ): array {
		$items = array();
		$page  = 0;

		do {
			++$page;
			$answer = PersonalDataExporter::export( $email, $page );
			$items  = array_merge( $items, $answer['data'] );
		} while ( ! $answer['done'] && $page < 50 );

		$this->assertTrue( $answer['done'] );

		return array(
			'items' => $items,
			'pages' => $page,
		);
	}

	/**
	 * The items of one group, each as its fields by name.
	 *
	 * @param list<array<string,mixed>> $items Items.
	 * @param string                    $group Group ID.
	 * @return array<string,array<string,string>> Fields by name, by item ID.
	 */
	private static function group( array $items, string $group ): array {
		$found = array();

		foreach ( $items as $item ) {
			if ( $group === $item['group_id'] ) {
				$found[ $item['item_id'] ] = array_column( $item['data'], 'value', 'name' );
			}
		}

		return $found;
	}

	/**
	 * The one item of a group whose field has a value.
	 *
	 * @param array<string,array<string,string>> $group Items of a group.
	 * @param string                             $name  Field.
	 * @param string                             $value Value.
	 * @return array<string,string>
	 */
	private function item_with( array $group, string $name, string $value ): array {
		$found = array_values( array_filter( $group, static fn ( array $fields ): bool => ( $fields[ $name ] ?? null ) === $value ) );
		$this->assertCount( 1, $found, $name . ': ' . $value . ' in ' . (string) wp_json_encode( $group ) );

		return $found[0];
	}

	/**
	 * Activity entries written straight into the table, in one go.
	 *
	 * @param int    $user_id    User.
	 * @param int    $count      Entries.
	 * @param string $created_at UTC time.
	 * @return list<string> Their IDs, in order.
	 */
	private function bulk_activity( int $user_id, int $count, string $created_at = '2026-11-01 10:00:00' ): array {
		global $wpdb;

		$ids  = array();
		$rows = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$ids[]  = Ulid::generate()->to_string();
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %d, %s, %s)', end( $ids ), $created_at, 'settings_changed', $user_id, 'admin', 'Changed the glossary number ' . $i . '.' );
		}

		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$wpdb->prefix}sitechorus_activity (activity_id, created_at, action, user_id, channel, message) VALUES " . implode( ', ', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every row was prepared.
		}

		return $ids;
	}

	public function test_an_address_without_a_user_exports_nothing(): void {
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			PersonalDataExporter::export( 'nobody@example.com', 1 )
		);
	}

	public function test_the_export_holds_the_persons_activity_tools_and_runs_and_no_token_or_hash(): void {
		global $wpdb;

		// A tool that registered itself, from another address and with another browser than its login.
		$_SERVER['REMOTE_ADDR']     = '198.51.100.4';
		$_SERVER['HTTP_USER_AGENT'] = 'garden-agent/2.0';
		$client                     = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name' => 'Garden agent',
					'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
				)
			)
		);
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'sitechorus-cli/0.1 (test)';

		$device = $this->start_device( 'read write translate manage', $client['client_id'] );
		$this->assertNotNull( $this->decide_on_screen( $this->lena, $device['user_code'] ) );
		$agent = $this->data( $this->poll( $device['device_code'], $client['client_id'] ) );

		// The CLI on Lena's laptop, used once.
		$cli = $this->device_login( $this->lena );
		$this->assertSame( 200, $this->bearer( $cli['access_token'], 'GET', '/me' )->get_status() );

		// Lena's own personal access token, and one of the administrator who must not show up.
		$this->login_with_application_password( $this->lena );
		$token = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Lena desk',
					'scopes' => array( 'read' ),
				)
			)
		)['token'];

		// A finished run, and the rules that act for Lena.
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Herb spiral',
				'post_content' => '<!-- wp:paragraph --><p>Water the herbs in the morning.</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'wordpress-ai' ) )->get_status() );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->login_with_application_password( $admin );
		$this->assertSame(
			201,
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Front desk',
					'scopes' => array( 'read' ),
				)
			)->get_status()
		);

		$export = $this->export_all( 'lena@example.com' );
		$json   = (string) wp_json_encode( $export );
		$labels = array_unique( array_column( $export['items'], 'group_label', 'group_id' ) );

		$this->assertSame(
			array(
				'sitechorus-tools'    => 'SiteChorus connected tools',
				'sitechorus-runs'     => 'SiteChorus translation runs',
				'sitechorus-choices'  => 'SiteChorus choices',
				'sitechorus-activity' => 'SiteChorus activity',
			),
			$labels
		);
		$this->assertSame( count( $export['items'] ), count( array_unique( array_column( $export['items'], 'item_id' ) ) ), 'WordPress merges items with the same ID.' );

		// Connected tools: every login and token with its permissions, times and where it was used.
		$tools  = self::group( $export['items'], 'sitechorus-tools' );
		$logins = array_filter( $tools, static fn ( array $fields ): bool => 'Login of a tool' === $fields['Kind'] );
		$laptop = $this->item_with( array_diff_key( $tools, $logins ), 'Tool', 'SiteChorus CLI' );
		$this->assertSame( 'Laptop', $laptop['Name'] );
		$this->assertSame( 'Connected tool', $laptop['Kind'] );
		$this->assertStringContainsString( 'See languages, content and its translation state, settings and activity.', $laptop['Permissions'] );
		$this->assertSame( '203.0.113.7', $laptop['Last IP address'] );
		$this->assertSame( 'sitechorus-cli/0.1 (test)', $laptop['Last browser or tool'] );
		$this->assertNotSame( 'Never', $laptop['Created'] );
		$this->assertNotSame( 'Never', $laptop['Expires'] );
		$this->assertArrayNotHasKey( 'Registered from IP address', $laptop, 'The built-in CLI never registered itself.' );

		$garden = array_values( array_filter( $tools, static fn ( array $fields ): bool => 'Garden agent' === ( $fields['Tool'] ?? '' ) && 'Connected tool' === $fields['Kind'] ) )[0];
		$this->assertSame( 'Never', $garden['Last used'] );
		$this->assertSame( '198.51.100.4', $garden['Registered from IP address'] );
		$this->assertSame( 'garden-agent/2.0', $garden['Registered with browser or tool'] );

		$desk = $this->item_with( $tools, 'Name', 'Lena desk' );
		$this->assertSame( 'Personal access token', $desk['Kind'] );
		$this->assertArrayNotHasKey( 'Tool', $desk );

		$this->assertCount( 2, $logins, 'The two logins Lena approved are still stored.' );

		foreach ( $logins as $login ) {
			$this->assertSame( 'Approved, and the tool logged in', $login['Answer'] );
			$this->assertSame( '203.0.113.7', $login['IP address that asked'] );
			$this->assertSame( 'sitechorus-cli/0.1 (test)', $login['Browser or tool that asked'] );
			$this->assertSame( 'Laptop', $login['Device'] );
		}

		$this->assertStringNotContainsString( 'Front desk', $json, 'Only the person\'s own tools.' );

		// Translation runs and the settings that act for Lena.
		$runs = self::group( $export['items'], 'sitechorus-runs' );
		$run  = $this->item_with( $runs, 'Source', 'WordPress AI' );
		$this->assertStringContainsString( 'Herb spiral', $run['What it translated'] );
		$this->assertSame( 'German', $run['Languages'] );
		$this->assertStringStartsWith( 'Done. 1 of 1 done.', $run['Result'] );
		$this->assertStringContainsString( 'Lena Hartmann', $run['Started by'] );
		$this->assertArrayHasKey( 'Cost', $run );
		$this->item_with( $runs, 'Setting', 'This person turned on automatic updates with WordPress AI' );
		$this->item_with( $runs, 'Setting', 'This person turned on the automatic translation of new pages and posts into German with WordPress AI' );

		// What SiteChorus remembers for Lena on its screens.
		$choice = $this->item_with( self::group( $export['items'], 'sitechorus-choices' ), 'What SiteChorus remembers', 'What this person chose last when starting a translation run' );
		$this->assertSame( 'WordPress AI', $choice['Source'] );

		// Activity: Lena's entries as the Activity screen shows them, with what they came through.
		$activity = self::group( $export['items'], 'sitechorus-activity' );
		$this->assertNotEmpty( $activity );

		foreach ( $activity as $entry ) {
			$this->assertNotSame( '', $entry['Time'] );
			$this->assertNotSame( '', $entry['Through'] );
		}

		$connected = array_values( array_filter( $activity, static fn ( array $fields ): bool => str_contains( $fields['What happened'], 'connected the tool "SiteChorus CLI"' ) ) );
		$this->assertCount( 1, $connected, (string) wp_json_encode( $activity ) );
		$this->assertSame( 'SiteChorus CLI on Laptop', $connected[0]['Through'] );
		$this->item_with( $activity, 'What happened', 'Lena Hartmann created the personal access token "Lena desk".' );

		// Never a token, a hash or a secret.
		foreach ( array( $cli['access_token'], $cli['refresh_token'], $agent['access_token'], $agent['refresh_token'], $token ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}

		$hashes = array_merge(
			$wpdb->get_col( "SELECT token_hash FROM {$wpdb->prefix}sitechorus_oauth_tokens" ),
			$wpdb->get_col( "SELECT code_hash FROM {$wpdb->prefix}sitechorus_oauth_codes" ),
			array_filter( $wpdb->get_col( "SELECT user_code_hash FROM {$wpdb->prefix}sitechorus_oauth_codes" ) )
		);
		$this->assertNotEmpty( $hashes );

		foreach ( $hashes as $hash ) {
			$this->assertStringNotContainsString( (string) $hash, $json );
		}

		$this->assertDoesNotMatchRegularExpression( '/sc_(pat|at|rt)_/', $json );
	}

	public function test_a_run_of_a_page_the_person_may_no_longer_read_does_not_name_it(): void {
		$tom  = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Tom Reed',
				'user_email'   => 'tom@example.com',
			)
		);
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Staff salaries',
				'post_author' => $tom,
			)
		);
		$this->login_with_application_password( $tom );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $page ) ) )['status'] );

		// The page is now private to someone else, and Tom translates only what he may edit.
		wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'private',
				'post_author' => $this->lena,
			)
		);
		$user = new WP_User( $tom );
		$user->set_role( 'author' );
		$user->add_cap( Capabilities::TRANSLATE );

		$runs = self::group( $this->export_all( 'tom@example.com' )['items'], 'sitechorus-runs' );
		$this->assertCount( 1, $runs );
		$this->assertStringNotContainsString( 'Staff salaries', (string) wp_json_encode( $runs ) );
		$this->assertStringContainsString( '1 page', array_values( $runs )[0]['What it translated'] );
	}

	public function test_activity_comes_in_pages_of_500_in_the_order_it_was_written(): void {
		$ids = $this->bulk_activity( $this->lena, 1203 );
		$this->bulk_activity( self::factory()->user->create(), 40 );

		$first = PersonalDataExporter::export( 'lena@example.com', 1 );
		$this->assertFalse( $first['done'] );
		$this->assertSame( array(), $first['data'], 'Lena has no tools, logins or runs.' );

		$second = PersonalDataExporter::export( 'lena@example.com', 2 );
		$this->assertFalse( $second['done'] );
		$this->assertCount( 500, $second['data'] );

		$export = $this->export_all( 'lena@example.com' );
		$this->assertSame( 4, $export['pages'], 'The tools page and three pages of activity.' );
		$this->assertSame(
			array_map( static fn ( string $id ): string => 'sitechorus-activity-' . $id, $ids ),
			array_column( $export['items'], 'item_id' )
		);
		$this->assertSame( 'Lena Hartmann changed the glossary number 1202.', end( $export['items'] )['data'][1]['value'] );
		$this->assertSame( 'the admin', end( $export['items'] )['data'][2]['value'] );
	}

	public function test_wordpress_builds_the_export_file_with_the_sitechorus_groups(): void {
		require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$this->login_with_application_password( $this->lena );
		$this->assertSame(
			201,
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Lena desk',
					'scopes' => array( 'read' ),
				)
			)->get_status()
		);
		$this->bulk_activity( $this->lena, 3 );

		$request = wp_create_user_request( 'lena@example.com', 'export_personal_data', array(), 'confirmed' );
		$this->assertIsInt( $request );

		add_action( 'wp_privacy_personal_data_export_file', 'wp_privacy_generate_personal_data_export_file', 10 );

		// What the export button does, exporter after exporter and page after page.
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$this->assertArrayHasKey( PersonalDataExporter::ID, $exporters );
		$this->assertSame( 'SiteChorus', $exporters[ PersonalDataExporter::ID ]['exporter_friendly_name'] );
		$index = 0;

		foreach ( $exporters as $key => $exporter ) {
			++$index;
			$page = 0;

			do {
				++$page;
				$response = call_user_func( $exporter['callback'], 'lena@example.com', $page );
				$response = wp_privacy_process_personal_data_export_page( $response, $index, 'lena@example.com', $page, $request, false, $key );
			} while ( ! $response['done'] );
		}

		remove_action( 'wp_privacy_personal_data_export_file', 'wp_privacy_generate_personal_data_export_file', 10 );

		$file = wp_privacy_exports_dir() . get_post_meta( $request, '_export_file_name', true );
		$this->assertFileExists( $file );

		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $file ) );
		$json = json_decode( (string) $zip->getFromName( 'export.json' ), true );
		$html = (string) $zip->getFromName( 'index.html' );
		$zip->close();
		wp_delete_file( $file );

		$groups = $json['Personal Data Export for lena@example.com'] ?? array();
		$this->assertSame( 'SiteChorus connected tools', $groups['sitechorus-tools']['group_label'] ?? null, (string) wp_json_encode( array_keys( $groups ) ) );
		$this->assertSame( 'SiteChorus activity', $groups['sitechorus-activity']['group_label'] ?? null );
		$this->assertCount( 4, $groups['sitechorus-activity']['items'], 'Three entries and the token Lena created.' );
		$this->assertStringContainsString( 'Lena desk', $html );
		$this->assertStringContainsString( 'Lena Hartmann changed the glossary number 2.', $html );
	}
}
