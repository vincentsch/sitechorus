<?php
/**
 * SiteChorus's part of Tools → Erase Personal Data: the person leaves
 * activity, tools, finished runs, user meta and every stored ID, page by
 * page, sentences that name them are built again, what still works and the
 * rules that run for them stay with a message on the last page, and nobody
 * else's records change.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Privacy;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\TranslationsFilter;
use SiteChorus\Auth\Clients;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editor\EditorForms;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Jobs\Runner;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Privacy\DataInventory;
use SiteChorus\Privacy\PersonalDataEraser;
use SiteChorus\Privacy\PersonalDataExporter;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\UnSpar\Connection as UnSparConnection;
use SiteChorus\Sources\UnSpar\ConnectionActivity;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\OAuthClientsTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\Scanner;
use SiteChorus\Strings\StringsService;
use SiteChorus\Tests\Support\JobsTestCase;

final class PersonalDataEraseTest extends JobsTestCase {

	/**
	 * What the last page says when the person made translations or changed
	 * theme and plugin texts.
	 */
	private const AUTHORSHIP_KEPT = 'SiteChorus keeps who made each translation and who last changed each theme and plugin text, by user ID, as a record of the site\'s content.';

	/**
	 * Lena Hartmann, an administrator who translates.
	 *
	 * @var int
	 */
	private int $lena;

	/**
	 * Ben Okafor, another administrator, whose records must not change.
	 *
	 * @var int
	 */
	private int $ben;

	public function set_up(): void {
		parent::set_up();

		$this->lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
				'user_email'   => 'lena@example.com',
			)
		);
		$this->ben  = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Ben Okafor',
				'user_email'   => 'ben@example.com',
			)
		);

		if ( is_multisite() ) {
			grant_super_admin( $this->lena );
			grant_super_admin( $this->ben );
		}
	}

	/**
	 * Activity entries made through a tool, written straight into the table.
	 *
	 * @param int $user_id User.
	 * @param int $count   Entries.
	 */
	private function bulk_activity( int $user_id, int $count ): void {
		global $wpdb;

		$rows = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %d, %s, %s, %s, %s, %s)', Ulid::generate()->to_string(), '2026-11-01 10:00:00', 'settings_changed', $user_id, 'api', Clients::CLI, '01KBV7Q4J0Z8D6Y2M3N4P5R6S7', 'Changed the glossary.', '{"fields":["glossary"]}' );
		}

		foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$wpdb->prefix}sitechorus_activity (activity_id, created_at, action, user_id, channel, client, connection_id, message, details) VALUES " . implode( ', ', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every row was prepared.
		}
	}

	/**
	 * Runs that ended or still work, written straight into the table.
	 *
	 * @param int    $user_id User the runs are for.
	 * @param int    $count   Runs.
	 * @param string $status  Status.
	 * @return list<string> Their IDs, in order.
	 */
	private function bulk_runs( int $user_id, int $count, string $status = 'done' ): array {
		global $wpdb;

		$ids = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = Ulid::generate()->to_string();
			$wpdb->insert(
				$wpdb->prefix . 'sitechorus_jobs',
				array(
					'job_id'      => end( $ids ),
					'status'      => $status,
					'source'      => 'wordpress-ai',
					'editions'    => '["de"]',
					'selection'   => '{"ids":[]}',
					'user_id'     => $user_id,
					'channel'     => 'api',
					'client'      => Clients::CLI,
					'connection'  => '01KBV7Q4J0Z8D6Y2M3N4P5R6S7',
					'created_at'  => '2026-11-01 10:00:00',
					'finished_at' => 'done' === $status ? '2026-11-01 10:05:00' : null,
					'updated_at'  => '2026-11-01 10:05:00',
				)
			);
		}

		return $ids;
	}

	/**
	 * Every activity entry by its position, with the columns that may name a person.
	 *
	 * @return array<int,array{action:string,user_id:int,channel:string,client:string,connection_id:string,message:string,details:array<mixed>}>
	 */
	private function entries(): array {
		global $wpdb;

		$entries = array();

		foreach ( $wpdb->get_results( "SELECT id, action, user_id, channel, client, connection_id, message, details FROM {$wpdb->prefix}sitechorus_activity ORDER BY id", ARRAY_A ) as $row ) {
			$details                     = json_decode( (string) $row['details'], true );
			$entries[ (int) $row['id'] ] = array(
				'action'        => (string) $row['action'],
				'user_id'       => (int) $row['user_id'],
				'channel'       => (string) $row['channel'],
				'client'        => (string) $row['client'],
				'connection_id' => (string) $row['connection_id'],
				'message'       => (string) $row['message'],
				'details'       => is_array( $details ) ? $details : array(),
			);
		}

		return $entries;
	}

	/**
	 * The entries of one person, or of one action of one person.
	 *
	 * @param int    $user_id User.
	 * @param string $action  Action, empty for every action.
	 * @return array<int,array<string,mixed>>
	 */
	private function entries_of( int $user_id, string $action = '' ): array {
		return array_filter( $this->entries(), static fn ( array $entry ): bool => $user_id === $entry['user_id'] && ( '' === $action || $action === $entry['action'] ) );
	}

	/**
	 * Rows of a SiteChorus table that match a prepared condition.
	 *
	 * @param string $suffix    Table suffix.
	 * @param string $condition Prepared condition.
	 */
	private function rows( string $suffix, string $condition ): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sitechorus_{$suffix} WHERE {$condition}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The caller prepared the condition.
	}

	/**
	 * Lena logs a tool in through the device flow.
	 *
	 * @param string $client_id Tool.
	 * @return string The new connection's ID.
	 */
	private function login( string $client_id = Clients::CLI ): string {
		$before = ( new OAuthConnectionsTable() )->ids_for_user( $this->lena );
		$device = $this->start_device( 'read write translate manage', $client_id );
		$this->assertNotNull( $this->decide_on_screen( $this->lena, $device['user_code'] ) );
		$this->assertSame( 200, $this->poll( $device['device_code'], $client_id )->get_status() );

		return array_values( array_diff( ( new OAuthConnectionsTable() )->ids_for_user( $this->lena ), $before ) )[0];
	}

	/**
	 * Erase a person's data page by page, as WordPress's Erase Personal Data
	 * does: until the eraser is done, joining the messages of every page and
	 * combining the flags.
	 *
	 * @param string $email Address.
	 * @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool,pages:int}
	 */
	private function erase_all( string $email ): array {
		$joined = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => false,
			'pages'          => 0,
		);

		do {
			++$joined['pages'];
			$answer                   = PersonalDataEraser::erase( $email, $joined['pages'] );
			$joined['items_removed']  = $joined['items_removed'] || $answer['items_removed'];
			$joined['items_retained'] = $joined['items_retained'] || $answer['items_retained'];
			$joined['messages']       = array_merge( $joined['messages'], $answer['messages'] );
			$joined['done']           = $answer['done'];
		} while ( ! $answer['done'] && $joined['pages'] < 50 );

		return $joined;
	}

	/**
	 * Erase a person's data as an administrator in wp-admin.
	 *
	 * @param string $email Address.
	 * @return array{0:array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool,pages:int},1:int} WordPress's answer and who erased.
	 */
	private function erase_as_admin( string $email ): array {
		$admin = $this->admin();
		wp_set_current_user( $admin );

		return array( $this->erase_all( $email ), $admin );
	}

	/**
	 * A finished run of a person, with its items failed with these notes.
	 *
	 * @param int                             $user_id User the run is for, logged in with an application password.
	 * @param list<array{0:string,1:array<string,mixed>,2:string}> $notes Per item: note, error details and error code.
	 * @return list<string> The items' IDs, in the order of the notes.
	 */
	private function failed_run( int $user_id, array $notes ): array {
		$this->login_with_application_password( $user_id );
		$posts = array();

		foreach ( $notes as $index => $note ) {
			$posts[] = self::factory()->post->create( array( 'post_title' => 'Herb bed ' . $index ) );
		}

		$job = $this->start_ai( $posts );
		$this->assertSame( 'done', $this->work( $job )['status'] );
		$items = new JobItemsTable();
		$ids   = array();

		foreach ( $items->for_job( $job ) as $index => $item ) {
			$ids[] = $item->id;
			$items->update(
				$item->id,
				array(
					'status' => JobItem::FAILED,
					'note'   => $notes[ $index ][0],
					'error'  => array(
						'code'    => $notes[ $index ][2],
						'message' => $notes[ $index ][0],
						'details' => $notes[ $index ][1],
					),
				)
			);
		}

		return $ids;
	}

	public function test_an_address_without_a_user_erases_nothing(): void {
		$before = $this->entries();

		$this->assertSame(
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			PersonalDataEraser::erase( 'nobody@example.com', 1 )
		);
		$this->assertSame( $before, $this->entries(), 'Nothing to erase, nothing to record.' );
	}

	public function test_the_person_leaves_every_record_and_what_still_runs_for_them_stays(): void {
		global $wpdb;

		// A tool that registered itself; Lena's logins: one Ben ends, two that still work.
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
		)['client_id'];
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'sitechorus-cli/0.1 (test)';

		$ended = $this->login();
		$this->login();
		$this->login( $client );

		$this->login_with_application_password( $this->ben );
		$this->assertSame( 200, $this->api( 'DELETE', '/connections/' . $ended )->get_status() );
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
		$this->bulk_activity( $this->ben, 10 );

		// Lena's token, runs and estimate, and the rules that act for her.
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

		$post     = self::factory()->post->create(
			array(
				'post_title'   => 'Herb spiral',
				'post_content' => '<!-- wp:paragraph --><p>Water the herbs in the morning.</p><!-- /wp:paragraph -->',
			)
		);
		$finished = $this->start_ai( array( $post ) );
		$this->assertSame( 'done', $this->work( $finished )['status'] );
		$working  = $this->start_ai( array( self::factory()->post->create( array( 'post_title' => 'Compost' ) ) ) );
		$estimate = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate']['id'];

		$removed = 'WordPress removed <input> from 2 parts when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';
		$item    = ( new JobItemsTable() )->for_job( $finished )[0];
		( new JobItemsTable() )->update(
			$item->id,
			array(
				'status' => JobItem::FAILED,
				'note'   => $removed,
				'error'  => array(
					'code'    => Runner::HTML_REMOVED,
					'message' => $removed,
					'details' => array( 'tags' => array( 'input' ) ),
				),
			)
		);

		$this->assertSame( 200, $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'auto_update' => true ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'wordpress-ai' ) )->get_status() );

		// Earlier, automatic updates with UnSpar and the automatic translation into German stopped, naming Lena.
		$updates_stopped   = AutoUpdates::stopped_sentence( 'UnSpar', 'Lena Hartmann' );
		$translate_stopped = AutoTranslations::stopped_sentence( 'German', 'Lena Hartmann' );
		$log               = new ActivityLog();
		$log->record(
			Actor::system(),
			'auto_updates_stopped',
			$updates_stopped,
			null,
			'',
			'',
			array(
				'source' => 'unspar',
				'user'   => $this->lena,
			)
		);
		$log->record(
			Actor::system(),
			'auto_translate_stopped',
			$translate_stopped,
			null,
			'de',
			'',
			array(
				'source' => 'wordpress-ai',
				'user'   => $this->lena,
			)
		);
		( new AutoUpdateProblems() )->stopped( 'unspar', $updates_stopped );
		( new AutoUpdateProblems() )->translation_stopped( 'de', 'wordpress-ai', $translate_stopped );

		// The other places that keep her ID.
		$wpdb->insert(
			$wpdb->prefix . 'sitechorus_idempotency',
			array(
				'key_hash'   => hash( 'sha256', 'lena-start' ),
				'user_id'    => $this->lena,
				'method'     => 'POST',
				'route'      => '/jobs',
				'state'      => 'done',
				'response'   => '{}',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		update_option(
			UnSparConnection::OPTION,
			array(
				'connection' => array(
					'kind'         => UnSparConnection::KIND_KEY,
					'api_key'      => 'sealed',
					'user_id'      => $this->lena,
					'connected_at' => '2026-11-07T10:00:00Z',
				),
			),
			false
		);
		( new Account() )->save_key( '0f3c2b1a-1111-2222-3333-444455556666:fx', $this->lena, null, null );
		TranslateAgainOffers::record( 'de', $this->lena, array( TranslateAgainOffers::CAUSE_NOTES ) );
		update_option(
			Scanner::STATE_OPTION,
			array(
				'status'      => Scanner::DONE,
				'started_at'  => '2026-11-01T10:00:00Z',
				'finished_at' => '2026-11-01T10:05:00Z',
				'user'        => $this->lena,
				'channel'     => 'admin',
			),
			false
		);
		$imports                   = new ImportRecords();
		$started_by                = array(
			'user_id'    => $this->lena,
			'channel'    => 'cli',
			'client'     => '',
			'connection' => '',
		);
		$finished_import           = $imports->create( $started_by, array(), 0, false );
		$finished_import['status'] = ImportRecords::STATUS_DONE;
		$imports->save( $finished_import );
		$running_import = $imports->create( $started_by, array(), 3, false );

		$this->bulk_activity( $this->lena, PersonalDataEraser::BATCH + 200 );

		$this->assertCount( 3, ( new OAuthConnectionsTable() )->ids_for_user( $this->lena ) );
		$lenas = array_map( static fn ( array $entry ): string => $entry['channel'], $this->entries_of( $this->lena ) );
		$bens  = $this->entries_of( $this->ben );
		$this->assertNotEmpty( $this->entries_of( $this->ben, 'tool_disconnected' ) );

		list( $answer, $admin ) = $this->erase_as_admin( 'lena@example.com' );

		$this->assertTrue( $answer['items_removed'] );
		$this->assertTrue( $answer['items_retained'] );
		$this->assertTrue( $answer['done'] );
		$this->assertSame(
			array(
				'1 translation run this person started is still working. Erase again when it has finished.',
				'A Polylang import this person started is still running. Erase again when it has finished.',
				'This person turned on automatic updates with WordPress AI. Turn them off under SiteChorus → Settings → Translation sources, or turn them on again there yourself. Then erase again.',
				'This person turned on the automatic translation of new pages and posts into German. Turn it off on that language\'s page under SiteChorus → Languages, or turn it on again there yourself. Then erase again.',
				self::AUTHORSHIP_KEPT,
			),
			$answer['messages']
		);

		// Activity: Lena's entries stay without her, keeping their channel.
		$entries = $this->entries();
		$this->assertSame( array(), $this->entries_of( $this->lena ) );
		$this->assertGreaterThan( PersonalDataEraser::BATCH, count( $lenas ), 'More than one batch.' );

		foreach ( $lenas as $row => $channel ) {
			$this->assertSame( array( 0, '', '', $channel ), array( $entries[ $row ]['user_id'], $entries[ $row ]['client'], $entries[ $row ]['connection_id'], $entries[ $row ]['channel'] ) );
		}

		// Sentences that named her, her tools or her token, wherever they are.
		foreach ( $entries as $entry ) {
			$this->assertStringNotContainsString( 'Lena', $entry['message'] );
			$this->assertStringNotContainsString( 'Laptop', $entry['message'] );
			$this->assertNotSame( $this->lena, $entry['details']['user'] ?? $entry['details']['user_id'] ?? null, $entry['action'] );
		}

		$by_action = array_column( $entries, 'message', 'action' );
		$this->assertSame( 'Automatic updates with UnSpar stopped because the person who turned them on can no longer start translation runs.', $by_action['auto_updates_stopped'] );
		$this->assertSame( 'Automatic translation into German stopped because the person who turned it on can no longer start translation runs.', $by_action['auto_translate_stopped'] );
		$this->assertContains( 'Created a personal access token.', array_column( $entries, 'message' ) );

		$sentences = array_column( ( new AutoUpdateProblems() )->all(), 'sentence' );
		$this->assertContains( 'Automatic updates with UnSpar stopped because the person who turned them on can no longer start translation runs.', $sentences );
		$this->assertContains( 'Automatic translation into German stopped because the person who turned it on can no longer start translation runs.', $sentences );

		// Ben's entries keep everything; only the one about ending Lena's login loses her tool's name.
		foreach ( $bens as $row => $entry ) {
			if ( 'tool_disconnected' === $entry['action'] ) {
				$this->assertSame( 'Disconnected a tool.', $entries[ $row ]['message'] );
				$this->assertSame( $this->ben, $entries[ $row ]['user_id'] );
				$this->assertSame( array(), array_intersect_key( $entries[ $row ]['details'], array_flip( array( 'user_id', 'connection', 'client' ) ) ), 'Nor which login and tool it was about.' );
				continue;
			}

			$this->assertSame( $entry, $entries[ $row ] );
		}

		$this->assertContains( 'Created the personal access token "Front desk".', array_column( $this->entries_of( $this->ben ), 'message' ) );

		// Tools: Lena's logins, token and approved logins are gone at once; registrations stay without their origin.
		$this->assertSame( array(), ( new OAuthConnectionsTable() )->ids_for_user( $this->lena ) );
		$this->assertSame( 0, $this->rows( 'oauth_tokens', $wpdb->prepare( 'user_id = %d', $this->lena ) ) );
		$this->assertSame( 0, $this->rows( 'oauth_codes', $wpdb->prepare( 'user_id = %d', $this->lena ) ) );
		$this->assertSame( 1, $this->rows( 'oauth_connections', $wpdb->prepare( 'user_id = %d', $this->ben ) ) );
		$registration = ( new OAuthClientsTable() )->find( $client );
		$this->assertNotNull( $registration );
		$this->assertSame( '', $registration->registered_ip );
		$this->assertSame( '', $registration->registered_user_agent );
		$this->assertSame( 0, $this->rows( 'idempotency', $wpdb->prepare( 'user_id = %d', $this->lena ) ) );

		// Runs: the finished one stays without her, its note without her name; the working one keeps her.
		$jobs = new JobsTable();
		$run  = $jobs->find( $finished );
		$this->assertNotNull( $run );
		$this->assertSame( array( 0, 'api', '', '' ), array( $run->user_id, $run->channel, $run->client, $run->connection ) );
		$this->assertSame( $this->lena, $jobs->find( $working )?->user_id );
		$this->assertNull( $jobs->find( $estimate ), 'An estimate nobody confirmed goes.' );

		$note = ( new JobItemsTable() )->find( $item->id );
		$this->assertNotNull( $note );
		$this->assertStringContainsString( 'because the person this run is for may not publish that HTML', $note->note );
		$this->assertStringContainsString( 'because the person this run is for may not publish that HTML', (string) ( $note->error['message'] ?? '' ) );
		$this->assertSame( array( 'input' ), $note->error['details']['tags'] ?? null );

		// The rules still run for her; who made the translation stays.
		$this->assertSame( $this->lena, ( new SettingsStore() )->get()->auto_update( 'wordpress-ai' )['by'] ?? null );
		$this->assertSame( $this->lena, ( new EditionRegistry() )->find( 'de' )?->auto_translate_new['by'] );
		$this->assertGreaterThan( 0, $this->rows( 'baselines', $wpdb->prepare( 'created_by = %d', $this->lena ) ) );

		// Every other stored ID.
		$this->assertSame( 0, ( new UnSparConnection() )->connection( true )['user_id'] ?? null );
		$this->assertSame( 0, ( new Account() )->key_facts()['saved_by'] ?? null );
		$offer = TranslateAgainOffers::of( 'de' );
		$this->assertNotNull( $offer );
		$this->assertNull( $offer['by'] );
		$this->assertSame( 0, Scanner::state()['user'] );
		$this->assertSame(
			array(
				'user_id'    => 0,
				'channel'    => 'cli',
				'client'     => '',
				'connection' => '',
			),
			$imports->find( $finished_import['id'] )['started_by'] ?? null
		);
		$this->assertSame( $this->lena, $imports->find( $running_import['id'] )['started_by']['user_id'] ?? null );

		// One line, led by whoever erased, without Lena: her entries, plus the three others made about her.
		$lines = array_values( $this->entries_of( $admin, 'personal_data_erased' ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( 'admin', $lines[0]['channel'] );
		$this->assertSame(
			sprintf( 'Erased the personal data SiteChorus kept about a user: %s activity entries and 1 run anonymised, 2 connected tools and 1 personal access token ended.', number_format_i18n( count( $lenas ) + 3 ) ),
			$lines[0]['message']
		);
		$this->assertSame( 1, $lines[0]['details']['personal_access_tokens'] ?? null );

		// Erasing again finds nothing more, says what still keeps her and records nothing.
		$again = $this->erase_all( 'lena@example.com' );
		$this->assertFalse( $again['items_removed'] );
		$this->assertSame( 1, $again['pages'] );
		$this->assertSame( $answer['messages'], $again['messages'] );
		$this->assertCount( 1, $this->entries_of( $admin, 'personal_data_erased' ) );
	}

	public function test_a_large_erasure_goes_page_by_page_and_says_its_totals_once(): void {
		global $wpdb;

		$finished = $this->bulk_runs( $this->lena, PersonalDataEraser::RUNS_PAGE + 1 );
		$working  = $this->bulk_runs( $this->lena, 1, 'running' );
		$bens     = $this->bulk_runs( $this->ben, 3 );
		$this->bulk_activity( $this->lena, PersonalDataEraser::BATCH + 10 );
		$this->bulk_activity( $this->ben, 5 );
		RunChoices::remember( $this->lena, 'wordpress-ai', array( 'de' ), 'draft' );
		$ben_entries = $this->entries_of( $this->ben );

		$admin = $this->admin();
		wp_set_current_user( $admin );
		$answers = array();

		// A persistent object cache, which may drop what it holds between two requests.
		$external = wp_using_ext_object_cache( true );
		$this->addToAssertionCount( 1 );

		try {
			// Page 1 does the small steps; asked again, it finds nothing more.
			$answers[] = PersonalDataEraser::erase( 'lena@example.com', 1 );
			$this->assertSame( array( true, false, array(), false ), array( $answers[0]['items_removed'], $answers[0]['items_retained'], $answers[0]['messages'], $answers[0]['done'] ) );
			wp_cache_flush();
			$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, 'sitechorus_erasure_' . $this->lena ) ), 'The totals wait in the database, not loaded on every request.' );
			$answers[] = PersonalDataEraser::erase( 'lena@example.com', 1 );
			$this->assertSame( array( false, array(), false ), array( $answers[1]['items_removed'], $answers[1]['messages'], $answers[1]['done'] ) );
			wp_cache_flush();

			// The first runs, then a new erasure from page 1 goes on where this one stopped.
			$answers[] = PersonalDataEraser::erase( 'lena@example.com', 2 );
			$this->assertTrue( $answers[2]['items_removed'] );
			$this->assertFalse( $answers[2]['done'] );
			$this->assertSame( PersonalDataEraser::RUNS_PAGE, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = 0', $wpdb->prefix . 'sitechorus_jobs' ) ) );

			$page = 0;

			do {
				wp_cache_flush();
				++$page;
				$answers[] = PersonalDataEraser::erase( 'lena@example.com', $page );
			} while ( ! end( $answers )['done'] && $page < 10 );
		} finally {
			// Without a cache drop-in the flag starts as null, and passing null only reads it; false puts it back.
			wp_using_ext_object_cache( (bool) $external );
		}

		$this->assertSame( 4, $page, 'Page 1, the last run, and two batches of activity.' );
		$this->assertSame(
			array( '1 translation run this person started is still working. Erase again when it has finished.' ),
			array_merge( ...array_column( $answers, 'messages' ) ),
			'WordPress joins the messages of every page: they come once, on the last.'
		);
		$this->assertTrue( end( $answers )['items_retained'] );

		// Everything of hers is anonymised once; the totals of every page add up in the one line.
		$this->assertSame( array(), $this->entries_of( $this->lena ) );
		$this->assertSame( array(), ( new JobsTable() )->ids_for_user( $this->lena, array( 'done' ) ) );
		$this->assertSame( $working, ( new JobsTable() )->ids_for_user( $this->lena, array( 'running' ) ) );
		$this->assertSame( $bens, ( new JobsTable() )->ids_for_user( $this->ben, array( 'done' ) ) );
		$this->assertSame( $ben_entries, $this->entries_of( $this->ben ) );
		$this->assertCount( PersonalDataEraser::RUNS_PAGE + 1, array_filter( $finished, static fn ( string $run ): bool => 0 === ( new JobsTable() )->find( $run )?->user_id ) );
		$this->assertSame(
			array( 'Erased the personal data SiteChorus kept about a user: 5,010 activity entries and 101 runs anonymised.' ),
			array_values( array_column( $this->entries_of( $admin, 'personal_data_erased' ), 'message' ) )
		);
		$this->assertFalse( get_option( 'sitechorus_erasure_' . $this->lena ), 'The totals between pages are gone.' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s', $wpdb->options, 'sitechorus_erasure_' . $this->lena ) ) );

		// Asked once more, the last page changes nothing and records nothing.
		$last = PersonalDataEraser::erase( 'lena@example.com', 4 );
		$this->assertFalse( $last['items_removed'] );
		$this->assertTrue( $last['done'] );
		$this->assertCount( 1, $this->entries_of( $admin, 'personal_data_erased' ) );
	}

	public function test_the_totals_of_an_erasure_that_stopped_half_way_count_for_a_day_and_go_with_the_user(): void {
		$option = 'sitechorus_erasure_' . $this->lena;
		$admin  = $this->admin();
		wp_set_current_user( $admin );

		// The first page of an erasure stores its totals with the time of the page.
		$this->bulk_runs( $this->lena, 1 );
		$this->assertFalse( PersonalDataEraser::erase( 'lena@example.com', 1 )['done'] );
		$stored = get_option( $option );
		$this->assertIsArray( $stored );
		$this->assertIsInt( $stored['at'] ?? null );
		$this->assertEqualsWithDelta( time(), $stored['at'], 5 );

		// An attempt that stopped half-way months ago: the tab was closed after a few pages.
		$stopped = array(
			'entries'  => 40,
			'runs'     => 2,
			'tools'    => 1,
			'personal' => 0,
			'other'    => 3,
			'at'       => time() - PersonalDataEraser::TOTALS_KEPT - 60,
		);
		update_option( $option, $stopped, false );
		$this->bulk_activity( $this->lena, 3 );

		$this->assertTrue( $this->erase_all( 'lena@example.com' )['done'] );
		$this->assertSame(
			array( 'Erased the personal data SiteChorus kept about a user: 3 activity entries and 1 run anonymised.' ),
			array_values( array_column( $this->entries_of( $admin, 'personal_data_erased' ), 'message' ) ),
			'The line counts only what this erasure changed.'
		);
		$this->assertFalse( get_option( $option ) );

		// The same day, a new erasure goes on with the totals of the one that stopped.
		$this->bulk_activity( $this->lena, 2 );
		update_option( $option, array( 'at' => time() - 60 ) + $stopped, false );
		$this->erase_all( 'lena@example.com' );
		$lines = array_values( array_column( $this->entries_of( $admin, 'personal_data_erased' ), 'message' ) );
		sort( $lines );
		$this->assertSame(
			array(
				'Erased the personal data SiteChorus kept about a user: 3 activity entries and 1 run anonymised.',
				'Erased the personal data SiteChorus kept about a user: 42 activity entries and 2 runs anonymised, 1 connected tool ended.',
			),
			$lines
		);

		// Deleting the person deletes the totals of an erasure that stopped.
		update_option( $option, $stopped, false );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->lena );
		$this->assertFalse( get_option( $option ) );
	}

	public function test_only_the_persons_tool_entries_are_read(): void {
		global $wpdb;

		// Many entries about other people's tools, and Lena's own login.
		for ( $i = 0; $i < 40; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'sitechorus_activity',
				array(
					'activity_id' => Ulid::generate()->to_string(),
					'created_at'  => '2026-11-01 10:00:00',
					'action'      => 0 === $i % 2 ? 'tool_connected' : 'tool_disconnected',
					'user_id'     => $this->ben,
					'channel'     => 'api',
					'message'     => 'Connected the tool "Ben\'s agent ' . $i . '".',
					'details'     => (string) wp_json_encode(
						array(
							'connection' => '01KBV7Q4J0Z8D6Y2M3N4P5R6S7',
							'client'     => Clients::CLI,
							'user_id'    => $this->ben,
						)
					),
				)
			);
		}

		$this->login();
		$bens = $this->entries_of( $this->ben );

		$read    = array();
		$capture = static function ( string $query ) use ( &$read ): string {
			if ( str_starts_with( ltrim( $query ), 'SELECT' ) && str_contains( $query, 'sitechorus_activity' ) && str_contains( $query, 'action IN' ) ) {
				$read[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $capture );
		$this->erase_as_admin( 'lena@example.com' );
		remove_filter( 'query', $capture );

		$this->assertNotEmpty( $read );

		// What those queries find: never an entry about someone else's tool.
		foreach ( $read as $query ) {
			$this->assertSame( array(), array_values( array_filter( (array) $wpdb->get_col( $query, 2 ), fn ( mixed $user ): bool => $this->ben === (int) $user ) ), $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The eraser's own prepared queries, read again.
		}

		$this->assertSame( $bens, $this->entries_of( $this->ben ) );
		$this->assertContains( 'Connected a tool.', array_column( $this->entries(), 'message' ) );
	}

	public function test_a_run_note_is_built_again_and_no_other_word_changes(): void {
		$al = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Al',
				'user_email'   => 'al@example.com',
			)
		);

		if ( is_multisite() ) {
			grant_super_admin( $al );
		}

		$trashed  = ' The earlier German version was in the trash. It is no longer linked to this page and stays in the trash.';
		$filtered = 'WordPress removed <input> from 2 parts when it saved the German page, because Al may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';
		$plain    = 'WordPress removed <input> from 1 part when it saved the German page, so it stays a draft. Already published parts stay as they are. Also check the form block.';
		$older    = 'WordPress removed <iframe> from 2 parts when it saved the German page, because Al may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';
		$other    = 'The translation did not keep the link markers in 1 part. Also see the Already translated parts.';
		$page     = 'WordPress removed <iframe> when it saved the German page, because Al may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';
		$items    = $this->failed_run(
			$al,
			array(
				array(
					$filtered . $trashed,
					array(
						'parts'    => array( 'a', 'b', 'c' ),
						'tags'     => array( 'input' ),
						'filtered' => true,
						'removed'  => 2,
					),
					Runner::HTML_REMOVED,
				),
				array(
					$plain,
					array(
						'parts'    => array( 'd' ),
						'tags'     => array( 'input' ),
						'filtered' => false,
						'removed'  => 1,
					),
					Runner::HTML_REMOVED,
				),
				// From before the details kept whether WordPress filtered the save.
				array(
					$older,
					array(
						'parts' => array( 'e' ),
						'tags'  => array( 'iframe' ),
					),
					Runner::HTML_REMOVED,
				),
				array(
					$plain,
					array(
						'parts' => array( 'f' ),
						'tags'  => array( 'input' ),
					),
					Runner::HTML_REMOVED,
				),
				array( $other, array( 'parts' => array( 'g' ) ), 'sitechorus_placeholder_mismatch' ),
				// The page lost something outside its parts.
				array(
					$page . $trashed,
					array(
						'parts'    => array(),
						'tags'     => array( 'iframe' ),
						'filtered' => true,
						'removed'  => 0,
					),
					Runner::HTML_REMOVED,
				),
			)
		);

		$this->erase_as_admin( 'al@example.com' );

		$notes = array_map( static fn ( string $id ): array => array( ( new JobItemsTable() )->find( $id )?->note, ( new JobItemsTable() )->find( $id )?->error['message'] ?? null ), $items );
		$this->assertSame(
			array(
				array_fill( 0, 2, 'WordPress removed <input> from 2 parts when it saved the German page, because the person this run is for may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.' . $trashed ),
				array_fill( 0, 2, $plain ),
				array_fill( 0, 2, 'WordPress removed <iframe> from 1 part when it saved the German page, because the person this run is for may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.' ),
				array_fill( 0, 2, $plain ),
				array_fill( 0, 2, $other ),
				array_fill( 0, 2, str_replace( 'because Al may', 'because the person this run is for may', $page ) . $trashed ),
			),
			$notes
		);
	}

	public function test_a_note_written_in_german_stays_german_when_an_english_admin_erases(): void {
		// The run worked in German; the plugin ships only its template, so German comes from a filter.
		$named   = array(
			1 => 'WordPress hat beim Speichern der Seite auf %3$s %1$s aus %2$d Teil entfernt, weil %4$s dieses HTML nicht veröffentlichen darf. Sie bleibt ein Entwurf. Wer jedes HTML veröffentlichen darf, kann es noch einmal versuchen.',
			2 => 'WordPress hat beim Speichern der Seite auf %3$s %1$s aus %2$d Teilen entfernt, weil %4$s dieses HTML nicht veröffentlichen darf. Sie bleibt ein Entwurf. Wer jedes HTML veröffentlichen darf, kann es noch einmal versuchen.',
		);
		$plural  = static function ( string $translation, string $single, string $plural, int $number, string $domain ) use ( $named ): string {
			$filtered = 'WordPress removed %1$s from %2$d part when it saved the %3$s page, because %4$s may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';

			return 'sitechorus' === $domain && 'de_DE' === determine_locale() && $filtered === $single ? $named[ 1 === $number ? 1 : 2 ] : $translation;
		};
		$single  = static fn ( string $translation, string $text, string $domain ): string => 'sitechorus' === $domain && 'de_DE' === determine_locale() && 'the person this run is for' === $text ? 'die Person, für die dieser Lauf ist,' : $translation;
		$trashed = ' Die frühere deutsche Fassung lag im Papierkorb. Sie bleibt dort.';
		add_filter( 'ngettext', $plural, 10, 5 );
		add_filter( 'gettext', $single, 10, 3 );

		try {
			$items = $this->failed_run(
				$this->lena,
				array(
					array(
						sprintf( $named[2], '<input>', 2, 'German', 'Lena Hartmann' ) . $trashed,
						array(
							'parts'    => array( 'a', 'b' ),
							'tags'     => array( 'input' ),
							'filtered' => true,
							'removed'  => 2,
							'locale'   => 'de_DE',
						),
						Runner::HTML_REMOVED,
					),
					// Written in German before notes kept their language.
					array(
						sprintf( $named[1], '<iframe>', 1, 'German', 'Lena Hartmann' ) . $trashed,
						array(
							'parts'    => array( 'c' ),
							'tags'     => array( 'iframe' ),
							'filtered' => true,
							'removed'  => 1,
						),
						Runner::HTML_REMOVED,
					),
				)
			);

			// The admin's profile is in English, like the site.
			$this->assertSame( 'en_US', determine_locale() );
			$this->erase_as_admin( 'lena@example.com' );
			$this->assertSame( 'en_US', determine_locale(), 'The erasure goes back to its own language.' );
		} finally {
			remove_filter( 'ngettext', $plural, 10 );
			remove_filter( 'gettext', $single, 10 );
		}

		$notes = array_map( static fn ( string $id ): array => array( ( new JobItemsTable() )->find( $id )?->note, ( new JobItemsTable() )->find( $id )?->error['message'] ?? null ), $items );
		$this->assertSame(
			array(
				array_fill( 0, 2, sprintf( $named[2], '<input>', 2, 'German', 'die Person, für die dieser Lauf ist,' ) . $trashed ),
				array_fill( 0, 2, sprintf( $named[1], '<iframe>', 1, 'German', 'die Person, für die dieser Lauf ist,' ) . $trashed ),
			),
			$notes,
			'Each note keeps its German sentence, without her name, and the sentence after it.'
		);
	}

	public function test_a_person_renamed_after_the_run_is_still_erased(): void {
		$named = 'WordPress removed <input> from 1 part when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';
		$items = $this->failed_run(
			$this->lena,
			array(
				array(
					$named,
					array(
						'parts'    => array( 'a' ),
						'tags'     => array( 'input' ),
						'filtered' => true,
						'removed'  => 1,
					),
					Runner::HTML_REMOVED,
				),
			)
		);

		wp_update_user(
			array(
				'ID'           => $this->lena,
				'display_name' => 'Lena Berg',
			)
		);
		$this->erase_as_admin( 'lena@example.com' );

		$item = ( new JobItemsTable() )->find( $items[0] );
		$this->assertNotNull( $item );
		$this->assertSame( 'WordPress removed <input> from 1 part when it saved the German page, because the person this run is for may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', $item->note );
		$this->assertStringNotContainsString( 'Lena', (string) wp_json_encode( $item->error ) );
	}

	public function test_a_run_whose_notes_the_database_does_not_give_stays_the_persons_until_it_does(): void {
		$named = 'WordPress removed <input> from 1 part when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';
		$items = $this->failed_run(
			$this->lena,
			array(
				array(
					$named,
					array(
						'parts'    => array( 'a' ),
						'tags'     => array( 'input' ),
						'filtered' => true,
						'removed'  => 1,
					),
					Runner::HTML_REMOVED,
				),
			)
		);
		$job   = ( new JobItemsTable() )->find( $items[0] )?->job_id;
		$this->assertIsString( $job );

		// The database does not answer when the notes of her runs are read.
		$unanswered = static fn ( string $query ): string => str_contains( $query, 'SELECT item_id, edition, note, error FROM' ) ? 'SELECT note FROM sitechorus_missing_table' : $query;
		add_filter( 'query', $unanswered );

		$answer = $this->erase_as_admin( 'lena@example.com' )[0];
		remove_filter( 'query', $unanswered );

		$this->assertTrue( $answer['done'] );
		$this->assertContains( 'SiteChorus could not finish erasing this person\'s data. Erase again later.', $answer['messages'] );
		$this->assertSame( $this->lena, ( new JobsTable() )->find( $job )?->user_id, 'The run stays hers, so the next erasure finds it.' );
		$this->assertSame( $named, ( new JobItemsTable() )->find( $items[0] )?->note );

		$again = $this->erase_all( 'lena@example.com' );

		$this->assertNotContains( 'SiteChorus could not finish erasing this person\'s data. Erase again later.', $again['messages'] );
		$this->assertSame( 0, ( new JobsTable() )->find( $job )?->user_id );
		$this->assertStringNotContainsString( 'Lena', (string) ( new JobItemsTable() )->find( $items[0] )?->note );
	}

	public function test_nothing_of_the_person_is_left_in_user_meta_or_in_their_connection_entries(): void {
		$this->login();
		ConnectionActivity::connected( Actor::user( $this->lena ), UnSparConnection::KIND_KEY, 'Lena\'s Team' );
		ConnectionActivity::connected( Actor::user( $this->lena ), UnSparConnection::KIND_OAUTH, 'Lena\'s Team' );
		ConnectionActivity::connected( Actor::user( $this->ben ), UnSparConnection::KIND_OAUTH, 'Garden club' );

		RunChoices::remember( $this->lena, 'wordpress-ai', array( 'de' ), 'publish' );
		update_user_meta( $this->lena, TranslationsFilter::META_EDITION, 'de' );
		update_user_meta(
			$this->lena,
			EditorForms::NOTICE_META,
			array(
				'type'    => 'success',
				'message' => 'Linked the translation.',
			)
		);
		// A key a later version adds is found by its prefix.
		update_user_meta( $this->lena, '_sitechorus_garden_plan', array( 'beds' => 3 ) );
		update_user_meta( $this->lena, 'nickname_color', 'green' );

		// Her export lists every key of SiteChorus, each in words.
		$choices = array_values(
			array_filter(
				PersonalDataExporter::export( 'lena@example.com', 1 )['data'],
				static fn ( array $item ): bool => 'sitechorus-choices' === $item['group_id']
			)
		);
		$this->assertSame(
			array(
				array( 'What this person chose last when starting a translation run', 'WordPress AI', 'Publish new translations' ),
				array( 'The language this person last listed translations in', 'German' ),
				array( 'The result of a change, waiting to show in the editor', 'Linked the translation.' ),
				array( '_sitechorus_garden_plan', '{"beds":3}' ),
			),
			array_map( static fn ( array $item ): array => array_column( $item['data'], 'value' ), $choices )
		);

		$this->erase_as_admin( 'lena@example.com' );

		$this->assertSame( array(), DataInventory::user_meta_keys( $this->lena ) );
		$this->assertSame( 'green', get_user_meta( $this->lena, 'nickname_color', true ), 'Other plugins\' meta stays.' );

		$this->assertContains( 'Connected a tool.', array_column( $this->entries(), 'message' ) );
		$this->assertSame(
			array( 'Connected UnSpar with a team key.', 'Connected UnSpar.', 'Ben Okafor connected UnSpar (Garden club).' ),
			array_values(
				array_map(
					static fn ( array $entry ): string => 0 === $entry['user_id'] ? $entry['message'] : 'Ben Okafor ' . lcfirst( $entry['message'] ),
					array_filter( $this->entries(), static fn ( array $entry ): bool => 'source_connected' === $entry['action'] )
				)
			)
		);
	}

	public function test_erasing_anyone_who_used_a_tool_erases_where_it_registered_from(): void {
		global $wpdb;

		// Lena registers a tool from home and translates a page; Ben and Mia log the tool in too.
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
		)['client_id'];
		$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
		$_SERVER['HTTP_USER_AGENT'] = 'sitechorus-cli/0.1 (test)';

		$mia = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'mia@example.com',
			)
		);

		foreach ( array( $this->lena, $this->ben, $mia ) as $user ) {
			$device = $this->start_device( 'read', $client );
			$this->assertNotNull( $this->decide_on_screen( $user, $device['user_code'] ) );
			$this->assertSame( 200, $this->poll( $device['device_code'], $client )->get_status() );
		}

		$this->login_with_application_password( $this->lena );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( self::factory()->post->create( array( 'post_title' => 'Herb spiral' ) ) ) ) )['status'] );

		// A person's export shows the details only while the tool is theirs alone.
		$exported = (string) wp_json_encode( PersonalDataExporter::export( 'lena@example.com', 1 ) ) . wp_json_encode( PersonalDataExporter::export( 'ben@example.com', 1 ) );
		$this->assertStringContainsString( 'Garden agent', $exported );
		$this->assertStringNotContainsString( '198.51.100.4', $exported, 'Others use the tool too.' );
		$this->assertStringNotContainsString( 'garden-agent/2.0', $exported );

		// Lena's erasure erases them, and says what it keeps.
		list( $answer ) = $this->erase_as_admin( 'lena@example.com' );

		$registration = ( new OAuthClientsTable() )->find( $client );
		$this->assertNotNull( $registration, 'The registration stays for the others.' );
		$this->assertSame( array( '', '' ), array( $registration->registered_ip, $registration->registered_user_agent ) );
		$this->assertSame( array( true, true, array( self::AUTHORSHIP_KEPT ) ), array( $answer['items_removed'], $answer['items_retained'], $answer['messages'] ) );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE client_id = %s', $wpdb->prefix . 'sitechorus_oauth_connections', $client ) ), 'Ben and Mia stay logged in.' );
		$this->assertGreaterThan( 0, $this->rows( 'baselines', $wpdb->prepare( 'created_by = %d', $this->lena ) ), 'Who made the translation stays.' );

		// Ben made no translation and changed no text: nothing is kept, and nothing is said.
		list( $bens ) = $this->erase_as_admin( 'ben@example.com' );
		$this->assertSame( array( true, false, array() ), array( $bens['items_removed'], $bens['items_retained'], $bens['messages'] ) );

		// Mia last changed a theme text: that stays, and her erasure says so.
		$texts = ( new Catalogue() )->record( array( new FoundText( 'birkenhof', 'Read more' ) ), CatalogueString::FROM_THEME, 'birkenhof', gmdate( 'Y-m-d H:i:s' ) );
		( new StringsService() )->set( Actor::user( $mia ), array_values( $texts )[0], 'de', array( 'text' => 'Weiterlesen' ) );
		list( $mias ) = $this->erase_as_admin( 'mia@example.com' );
		$this->assertSame( array( true, true, array( self::AUTHORSHIP_KEPT ) ), array( $mias['items_removed'], $mias['items_retained'], $mias['messages'] ) );
	}

	public function test_a_reworded_tool_entry_names_no_login_or_tool_and_a_first_page_asked_again_keeps_it(): void {
		// Lena ends one of her logins herself, Ben ends the other, and she creates a token.
		$own   = $this->login();
		$other = $this->login();
		$this->login_with_application_password( $this->lena );
		$this->assertSame( 200, $this->api( 'DELETE', '/connections/' . $own )->get_status() );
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
		$this->login_with_application_password( $this->ben );
		$this->assertSame( 200, $this->api( 'DELETE', '/connections/' . $other )->get_status() );

		$tools = static fn ( array $entries ): array => array_values( array_filter( $entries, static fn ( array $entry ): bool => in_array( $entry['action'], array( 'tool_connected', 'tool_disconnected', 'personal_token_created' ), true ) ) );
		$this->assertCount( 5, $tools( $this->entries() ) );

		wp_set_current_user( $this->admin() );
		$this->assertTrue( PersonalDataEraser::erase( 'lena@example.com', 1 )['items_removed'] );
		$reworded = $tools( $this->entries() );

		$this->assertSame(
			array( 'Connected a tool.', 'Connected a tool.', 'Disconnected a tool.', 'Created a personal access token.', 'Disconnected a tool.' ),
			array_column( $reworded, 'message' )
		);

		foreach ( $reworded as $entry ) {
			$this->assertSame( array(), array_intersect_key( $entry['details'], array_flip( array( 'user_id', 'connection', 'client' ) ) ), $entry['message'] );
		}

		// WordPress asks for page 1 again: the entries stay as they are.
		PersonalDataEraser::erase( 'lena@example.com', 1 );
		$this->assertSame( $reworded, $tools( $this->entries() ) );
	}

	public function test_a_person_who_erases_their_own_data_is_not_named(): void {
		$this->bulk_activity( $this->lena, 3 );
		wp_set_current_user( $this->lena );

		$this->assertTrue( $this->erase_all( 'lena@example.com' )['done'] );

		$lines = array_values( array_filter( $this->entries(), static fn ( array $entry ): bool => 'personal_data_erased' === $entry['action'] ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( array( 0, 'admin', 'Erased the personal data SiteChorus kept about them: 3 activity entries anonymised.' ), array( $lines[0]['user_id'], $lines[0]['channel'], $lines[0]['message'] ) );

		$this->assertSame( 'A removed user erased the personal data SiteChorus kept about them: 3 activity entries anonymised.', Labels::activity_sentence( $lines[0] + array( 'connection' => '' ) ) );
	}

	public function test_what_the_person_did_for_a_market_is_erased_like_the_rest(): void {
		// A page translated into German, so a change of German's market details offers to translate it again.
		$this->login_with_application_password( $this->lena );
		$post = self::factory()->post->create( array( 'post_title' => 'Watering tomatoes' ) );
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );

		$lena = Actor::user( $this->lena );
		( new EditionService() )->set_market( $lena, 'de', array( 'country' => 'AT' ) );
		$this->assertSame( $this->lena, TranslateAgainOffers::of( 'de' )['by'] ?? null, 'The offer after the market change is hers.' );

		// She leaves one page out of the market and keeps another only in its language.
		$imprint = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Imprint',
			)
		);
		$local   = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Shop in Leeds',
			)
		);
		( new MarketPages() )->set_shown( $lena, ObjectRef::post( $imprint ), 'de', false );
		( new PostRoles() )->set( $lena, ObjectRef::post( $local ), GroupMeta::ROLE_MARKET_ONLY );

		$market = array( 'edition_updated', 'market_page_changed', 'role_changed' );
		$hers   = array_filter( $this->entries_of( $this->lena ), static fn ( array $entry ): bool => in_array( $entry['action'], $market, true ) );
		$this->assertSame( $market, array_column( $hers, 'action' ) );

		$this->erase_as_admin( 'lena@example.com' );

		$this->assertSame( array(), $this->entries_of( $this->lena ) );
		$kept = array_intersect_key( $this->entries(), $hers );
		$this->assertSame( $market, array_column( $kept, 'action' ), 'The lines stay, without her.' );

		foreach ( $kept as $entry ) {
			$this->assertSame( array( 0, '', '' ), array( $entry['user_id'], $entry['client'], $entry['connection_id'] ), $entry['action'] );
			$this->assertStringNotContainsString( 'Lena', $entry['message'] . wp_json_encode( $entry['details'] ), $entry['action'] );
			$this->assertStringNotContainsString( 'Hartmann', $entry['message'] . wp_json_encode( $entry['details'] ), $entry['action'] );
		}

		$offer = TranslateAgainOffers::of( 'de' );
		$this->assertNotNull( $offer, 'The offer stays.' );
		$this->assertNull( $offer['by'] );

		// What she chose for the market is the site's content and stays.
		$this->assertSame( array( 'de' ), MarketPages::marked( $imprint ) );
		$this->assertSame( GroupMeta::ROLE_MARKET_ONLY, get_post_meta( $local, GroupMeta::ROLE, true ) );
		$this->assertSame( 'AT', ( new EditionRegistry() )->get( 'de' )->market['country'] ?? null );
	}

	public function test_an_admin_who_ended_someone_elses_token_leaves_that_token_its_name(): void {
		$this->login_with_application_password( $this->ben );
		$token = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Front desk',
					'scopes' => array( 'read' ),
				)
			)
		);

		$this->login_with_application_password( $this->lena );
		$this->assertSame( 200, $this->api( 'DELETE', '/connections/' . $token['connection']['id'] )->get_status() );

		$this->erase_as_admin( 'lena@example.com' );

		$messages = array_column( $this->entries(), 'message' );
		$this->assertContains( 'Created the personal access token "Front desk".', $messages, 'Ben\'s own entry keeps his token\'s name.' );
		$this->assertContains( 'Disconnected a personal access token.', $messages, 'The entry Lena made no longer quotes what she ended.' );
	}

	public function test_wordpress_erases_a_confirmed_request_with_sitechorus(): void {
		require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';

		$this->bulk_activity( $this->lena, 3 );
		$request = wp_create_user_request( 'lena@example.com', 'remove_personal_data', array(), 'confirmed' );
		$this->assertIsInt( $request );

		$admin = $this->admin();
		wp_set_current_user( $admin );

		// What the erase button does, eraser after eraser.
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertSame( 'SiteChorus', $erasers[ PersonalDataEraser::ID ]['eraser_friendly_name'] ?? null );
		$index = 0;

		foreach ( $erasers as $eraser ) {
			++$index;
			$page = 0;

			do {
				++$page;
				$response = call_user_func( $eraser['callback'], 'lena@example.com', $page );
				$response = wp_privacy_process_personal_data_erasure_page( $response, $index, 'lena@example.com', $page, $request );
			} while ( ! $response['done'] );
		}

		$this->assertSame( 'request-completed', get_post_status( $request ) );
		$this->assertSame( array(), $this->entries_of( $this->lena ) );
		$this->assertSame(
			array( 'Erased the personal data SiteChorus kept about a user: 3 activity entries anonymised.' ),
			array_values( array_column( $this->entries_of( $admin, 'personal_data_erased' ), 'message' ) )
		);
	}
}
