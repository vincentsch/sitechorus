<?php
/**
 * How long activity and old change records are kept: the two settings
 * through the API and WP-CLI, and the daily cleanup that deletes what they
 * no longer keep, in batches, from the exact cutoff. The same cleanup
 * erases where a tool registered from once nobody uses the tool, the
 * "left untranslated" marks of languages that are gone, and the totals of
 * an erasure that stopped half-way more than a day ago.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Privacy;

use ReflectionProperty;
use SiteChorus\Auth\Clients;
use SiteChorus\Cli\SettingsCommand;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Privacy\DataInventory;
use SiteChorus\Privacy\Retention;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\OAuthClientsTable;
use SiteChorus\Storage\OAuthConnectionsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Sync\Baseline;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_CLI;
use WP_CLI\ExitException;

final class RecordsRetentionTest extends JobsTestCase {

	/**
	 * The time the cleanup counts from: 16 December 2026, 03:00 UTC.
	 */
	private const NOW = 1797390000;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		// Only the entries each test writes.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}sitechorus_activity" );
	}

	public function tear_down(): void {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );

		parent::tear_down();
	}

	/**
	 * Keep records for these times.
	 *
	 * @param string $activity       `keep_activity`.
	 * @param string $change_records `keep_old_change_records`.
	 */
	private function keep( string $activity, string $change_records ): void {
		$store = new SettingsStore();
		$store->save( $store->get()->with_keep_activity( $activity )->with_keep_old_change_records( $change_records ) );
	}

	/**
	 * Activity entries written at a time, straight into the table.
	 *
	 * @param int    $count      Entries.
	 * @param string $created_at UTC time, `Y-m-d H:i:s`.
	 * @param string $action     Action.
	 */
	private function activity_at( int $count, string $created_at, string $action = 'settings_changed' ): void {
		global $wpdb;

		$rows = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %d, %s, %s)', Ulid::generate()->to_string(), $created_at, $action, 1, 'admin', 'Changed the glossary.' );
		}

		foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$wpdb->prefix}sitechorus_activity (activity_id, created_at, action, user_id, channel, message) VALUES " . implode( ', ', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every row was prepared.
		}
	}

	/**
	 * Times of the activity entries, oldest first.
	 *
	 * @return list<string>
	 */
	private function activity_times(): array {
		global $wpdb;

		return $wpdb->get_col( "SELECT created_at FROM {$wpdb->prefix}sitechorus_activity ORDER BY created_at, id" );
	}

	/**
	 * A baseline written straight into the table.
	 *
	 * @param int    $record_id  Record.
	 * @param string $state      `current`, `previous` or `pending`.
	 * @param string $created_at UTC time, `Y-m-d H:i:s`.
	 * @return string Its ID.
	 */
	private function baseline( int $record_id, string $state, string $created_at ): string {
		global $wpdb;

		$id = Ulid::generate()->to_string();
		$wpdb->insert(
			$wpdb->prefix . 'sitechorus_baselines',
			array(
				'baseline_id' => $id,
				'record_id'   => $record_id,
				'state'       => $state,
				'format'      => 'blocks',
				'data'        => '{"entries":[]}',
				'created_at'  => $created_at,
				'created_by'  => 1,
			)
		);

		return $id;
	}

	/**
	 * IDs of the stored baselines.
	 *
	 * @return list<string>
	 */
	private function baselines(): array {
		global $wpdb;

		return $wpdb->get_col( "SELECT baseline_id FROM {$wpdb->prefix}sitechorus_baselines ORDER BY id" );
	}

	/**
	 * Run a WP-CLI command; its JSON, or null without, and its exit code.
	 *
	 * @param callable $command The command.
	 * @return array{0:array<string,mixed>|null,1:int}
	 */
	private function run_command( callable $command ): array {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		$code = 0;
		ob_start();

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );

		return array( is_array( $data ) ? $data : null, $code );
	}

	/**
	 * The newest settings line in Activity.
	 *
	 * @return array{message:string,channel:string}|null
	 */
	private function settings_line(): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT message, channel FROM %i WHERE action = %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'sitechorus_activity', 'settings_changed' ), ARRAY_A );

		return is_array( $row ) ? array(
			'message' => (string) $row['message'],
			'channel' => (string) $row['channel'],
		) : null;
	}

	public function test_both_times_are_settings_and_a_change_is_recorded_in_words(): void {
		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame( '1_year', $settings['keep_activity'] );
		$this->assertSame( '1_year', $settings['keep_old_change_records'] );

		$dry = $this->data( $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'keep_activity' => '90_days' ) ) );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( '1_year', ( new SettingsStore() )->get()->keep_activity, 'A dry run changes nothing.' );

		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'keep_activity'           => 'forever',
				'keep_old_change_records' => '3_months',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'keep_activity', 'keep_old_change_records' ), $this->data( $response )['fields'] );
		$this->assertSame( 'forever', $this->data( $response )['settings']['keep_activity'] );

		$settings = $this->data( $this->api( 'GET', '/settings' ) );
		$this->assertSame( 'forever', $settings['keep_activity'] );
		$this->assertSame( '3_months', $settings['keep_old_change_records'] );
		$this->assertSame( 'Changed how long activity is kept and how long old change records are kept.', $this->settings_line()['message'] ?? null );
	}

	public function test_a_time_that_is_not_offered_is_refused_naming_the_choices(): void {
		$response = $this->api(
			'PATCH',
			'/settings',
			array(),
			array(
				'keep_activity'           => '6_months',
				'keep_old_change_records' => 90,
			)
		);

		$error = $this->assert_error( $response, 400, 'sitechorus_invalid_setting' );
		$this->assertSame( 'Choose how long activity is kept: one of 90_days, 1_year, 2_years, forever.', $error['message'] );
		$this->assertSame(
			array(
				array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'keep_activity',
					'message' => 'Choose how long activity is kept: one of 90_days, 1_year, 2_years, forever.',
				),
				array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'keep_old_change_records',
					'message' => 'Choose how long old change records are kept: one of 3_months, 1_year, forever.',
				),
			),
			$error['data']['details']['errors']
		);
		$this->assertSame( '1_year', ( new SettingsStore() )->get()->keep_activity );
	}

	public function test_the_command_line_changes_them_as_the_api_does(): void {
		$command = new SettingsCommand();

		list( $dry, $code ) = $this->run_command(
			static fn () => $command->set(
				array(),
				array(
					'keep-activity' => '90_days',
					'dry-run'       => true,
				)
			)
		);
		$this->assertSame( 0, $code );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 'Would change how long activity is kept.' ), $dry['summary'], 'The answer of PATCH /settings, in words.' );
		$this->assertSame( array(), $dry['notes_changed'] );
		$this->assertSame( '1_year', ( new SettingsStore() )->get()->keep_activity, 'A dry run changes nothing.' );

		list( $saved, $code ) = $this->run_command(
			static fn () => $command->set(
				array(),
				array(
					'keep-activity'           => '90_days',
					'keep-old-change-records' => 'forever',
				)
			)
		);
		$this->assertSame( 0, $code );
		$this->assertSame( array( 'keep_activity', 'keep_old_change_records' ), $saved['fields'] );
		$this->assertSame( array( 'Changed how long activity is kept and how long old change records are kept.' ), $saved['summary'] );
		$this->assertSame( '90_days', ( new SettingsStore() )->get()->keep_activity );
		$this->assertSame( 'forever', ( new SettingsStore() )->get()->keep_old_change_records );
		$this->assertSame(
			array(
				'message' => 'Changed how long activity is kept and how long old change records are kept.',
				'channel' => 'cli',
			),
			$this->settings_line()
		);

		list( $refused, $code ) = $this->run_command( static fn () => $command->set( array(), array( 'keep-old-change-records' => '2_years' ) ) );
		$this->assertSame( 2, $code );
		$this->assertSame( 'sitechorus_invalid_setting', $refused['error']['code'] );
		$this->assertSame( 'Choose how long old change records are kept: one of 3_months, 1_year, forever.', $refused['error']['message'] );
		$this->assertSame( 'forever', ( new SettingsStore() )->get()->keep_old_change_records );

		list( $nothing, $code ) = $this->run_command( static fn () => $command->set( array(), array( 'dry-run' => true ) ) );
		$this->assertSame( 1, $code, 'Without a setting to change the arguments are wrong.' );
		$this->assertNull( $nothing );
	}

	public function test_activity_older_than_the_time_kept_goes_and_the_cutoff_itself_stays(): void {
		$this->keep( '90_days', 'forever' );
		$cutoff = gmdate( 'Y-m-d H:i:s', self::NOW - 90 * DAY_IN_SECONDS );
		$this->assertSame( $cutoff, Retention::cutoff( '90_days', self::NOW ) );

		$this->activity_at( 2, gmdate( 'Y-m-d H:i:s', self::NOW - 90 * DAY_IN_SECONDS - 1 ) );
		$this->activity_at( 1, $cutoff );
		$this->activity_at( 1, gmdate( 'Y-m-d H:i:s', self::NOW - DAY_IN_SECONDS ) );

		$this->assertSame(
			array(
				'activity'           => 2,
				'change_records'     => 0,
				'tool_registrations' => 0,
				'left_untranslated'  => 0,
				'erasure_totals'     => 0,
			),
			( new Retention() )->apply( self::NOW )
		);
		$this->assertSame( array( $cutoff, gmdate( 'Y-m-d H:i:s', self::NOW - DAY_IN_SECONDS ) ), $this->activity_times() );

		// Forever deletes nothing, however old.
		$this->activity_at( 3, '2016-01-01 00:00:00' );
		$this->keep( 'forever', 'forever' );
		$this->assertSame( 0, ( new Retention() )->apply( self::NOW )['activity'] );
		$this->assertCount( 5, $this->activity_times() );
	}

	public function test_who_erased_personal_data_and_who_changed_rights_stay_on_record(): void {
		global $wpdb;

		$this->keep( '1_year', 'forever' );
		$old = gmdate( 'Y-m-d H:i:s', self::NOW - 400 * DAY_IN_SECONDS );
		$this->activity_at( 2, $old );
		$this->activity_at( 1, $old, 'personal_data_erased' );
		$this->activity_at( 1, $old, 'roles_changed' );
		// A post's change of role is another action with nearly the same name, and goes like any old entry.
		$this->activity_at( 1, $old, 'role_changed' );
		$this->activity_at( 1, gmdate( 'Y-m-d H:i:s', self::NOW - DAY_IN_SECONDS ) );

		$this->assertSame( 3, ( new Retention() )->apply( self::NOW )['activity'], 'Only the other old entries go.' );
		$this->assertSame( array( 'personal_data_erased', 'roles_changed', 'settings_changed' ), $wpdb->get_col( "SELECT action FROM {$wpdb->prefix}sitechorus_activity ORDER BY action" ) );
		$this->assertSame( 0, ( new Retention() )->apply( self::NOW )['activity'], 'The next day finds nothing more.' );
	}

	public function test_an_old_change_record_ages_from_when_a_newer_one_replaced_it(): void {
		$this->keep( 'forever', '3_months' );
		$cutoff = (string) Retention::cutoff( '3_months', self::NOW );
		$this->assertSame( '2026-09-16 03:00:00', $cutoff );

		// Replaced a second before the cutoff: the old copy goes.
		$gone    = $this->baseline( 1, Baseline::PREVIOUS, '2024-05-01 10:00:00' );
		$current = $this->baseline( 1, Baseline::CURRENT, '2026-09-16 02:59:59' );

		// Replaced at the cutoff, or later: the old copy stays, however old it is itself.
		$at_cutoff = array( $this->baseline( 2, Baseline::PREVIOUS, '2024-05-01 10:00:00' ), $this->baseline( 2, Baseline::CURRENT, $cutoff ) );
		$recent    = array( $this->baseline( 3, Baseline::PREVIOUS, '2025-01-01 10:00:00' ), $this->baseline( 3, Baseline::CURRENT, '2026-12-01 10:00:00' ) );

		// Current and pending baselines always stay.
		$alone = array( $this->baseline( 4, Baseline::CURRENT, '2020-01-01 10:00:00' ), $this->baseline( 4, Baseline::PENDING, '2020-02-01 10:00:00' ) );

		$this->assertSame( 1, ( new Retention() )->apply( self::NOW )['change_records'] );
		$this->assertSame( array_merge( array( $current ), $at_cutoff, $recent, $alone ), $this->baselines() );
		$this->assertNotContains( $gone, $this->baselines() );

		// Forever keeps every old copy.
		$this->baseline( 1, Baseline::PREVIOUS, '2024-05-01 10:00:00' );
		$this->keep( 'forever', 'forever' );
		$this->assertSame( 0, ( new Retention() )->apply( self::NOW )['change_records'] );
		$this->assertCount( 8, $this->baselines() );
	}

	public function test_a_large_log_is_deleted_in_batches_in_one_run(): void {
		global $wpdb;

		$this->keep( '90_days', 'forever' );
		$this->activity_at( 12000, '2025-01-01 10:00:00' );
		$this->activity_at( 5, '2026-12-01 10:00:00' );

		$statements = array();
		$count      = static function ( string $query ) use ( &$statements, $wpdb ): string {
			if ( str_starts_with( $query, 'DELETE FROM `' . $wpdb->prefix . 'sitechorus_activity`' ) ) {
				$statements[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $count );
		$deleted = ( new Retention() )->apply( self::NOW )['activity'];
		remove_filter( 'query', $count );

		$this->assertSame( 12000, $deleted );
		$this->assertCount( 3, $statements, '5,000, 5,000 and 2,000 entries.' );
		$this->assertStringContainsString( 'LIMIT 5000', $statements[0] );
		$this->assertSame( array_fill( 0, 5, '2026-12-01 10:00:00' ), $this->activity_times() );
	}

	public function test_the_daily_cleanup_applies_both_times(): void {
		global $wpdb;

		$this->assertSame( 20, has_action( ScheduledEvents::PRUNE_BASELINES, array( Retention::class, 'run_daily' ) ) );

		// A real translation, with its record and current baseline.
		$this->work( $this->start_ai( array( self::factory()->post->create( array( 'post_title' => 'Herb spiral' ) ) ) ) );
		$current = $wpdb->get_row( $wpdb->prepare( 'SELECT baseline_id, record_id FROM %i WHERE state = %s', $wpdb->prefix . 'sitechorus_baselines', Baseline::CURRENT ), ARRAY_A );
		$this->assertIsArray( $current );

		// It replaced an older copy four months ago.
		$wpdb->update( $wpdb->prefix . 'sitechorus_baselines', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 120 * DAY_IN_SECONDS ) ), array( 'baseline_id' => $current['baseline_id'] ) );
		$previous = $this->baseline( (int) $current['record_id'], Baseline::PREVIOUS, gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) );

		$this->activity_at( 3, gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) );
		$recent = count( $this->activity_times() );

		// The defaults keep both a year.
		do_action( ScheduledEvents::PRUNE_BASELINES );
		$this->assertContains( $previous, $this->baselines() );
		$this->assertCount( $recent, $this->activity_times() );

		$this->keep( '90_days', '3_months' );
		do_action( ScheduledEvents::PRUNE_BASELINES );

		$this->assertSame( array( $current['baseline_id'] ), $this->baselines() );
		$this->assertCount( $recent - 3, $this->activity_times() );
	}

	public function test_a_tool_nobody_uses_any_more_forgets_where_it_registered_from(): void {
		$garden  = $this->registered_tool( 'Garden agent', '198.51.100.4', 'garden-agent/2.0' );
		$weather = $this->registered_tool( 'Weather station', '198.51.100.9', 'weather/1.4' );
		$admin   = $this->admin();

		foreach ( array( $garden, $weather ) as $client ) {
			$device = $this->start_device( 'read', $client );
			$this->assertNotNull( $this->decide_on_screen( $admin, $device['user_code'] ) );
			$this->assertSame( 200, $this->poll( $device['device_code'], $client )->get_status() );
		}

		// The garden agent's last login ends; the weather station stays logged in.
		$this->login_with_application_password( $admin );
		$connections = new OAuthConnectionsTable();
		$this->assertSame( 200, $this->api( 'DELETE', '/connections/' . $connections->ids_for_client( $garden )[0] )->get_status() );
		$this->assertSame( array(), $connections->ids_for_client( $garden ) );

		$this->assertSame( 1, ( new Retention() )->apply( self::NOW )['tool_registrations'] );

		$clients = new OAuthClientsTable();
		$this->assertSame( array( 'Garden agent', '', '' ), array( $clients->find( $garden )?->name, $clients->find( $garden )?->registered_ip, $clients->find( $garden )?->registered_user_agent ), 'The registration stays without where it came from.' );
		$this->assertSame( array( '198.51.100.9', 'weather/1.4' ), array( $clients->find( $weather )?->registered_ip, $clients->find( $weather )?->registered_user_agent ), 'A tool in use keeps them until an erasure.' );
		$this->assertSame( 0, ( new Retention() )->apply( self::NOW )['tool_registrations'], 'The next day finds nothing more.' );

		// A tool that registered a moment ago and waits for its first login keeps them.
		$waiting = $this->registered_tool( 'Seed counter', '198.51.100.12', 'seeds/0.9' );
		( new Retention() )->apply( self::NOW );
		$this->assertSame( '198.51.100.12', $clients->find( $waiting )?->registered_ip );
	}

	public function test_the_totals_of_an_erasure_whose_last_page_is_older_than_a_day_go(): void {
		$prefix = DataInventory::ERASURE_OPTIONS[0];
		$totals = array(
			'entries'  => 3,
			'runs'     => 0,
			'tools'    => 1,
			'personal' => 0,
			'other'    => 2,
		);

		// An erasure that stopped half-way two days ago, one whose last page was a moment
		// ago, an old one without a time, and an option that only starts with the prefix.
		update_option( $prefix . '7', array( 'at' => self::NOW - 2 * DAY_IN_SECONDS ) + $totals, false );
		update_option( $prefix . '8', array( 'at' => self::NOW - 600 ) + $totals, false );
		update_option( $prefix . '9', $totals, false );
		update_option( $prefix . 'notes', 'kept', false );

		$this->assertSame( 2, ( new Retention() )->apply( self::NOW )['erasure_totals'] );

		$this->assertFalse( get_option( $prefix . '7' ) );
		$this->assertFalse( get_option( $prefix . '9' ), 'Totals without a time count for nothing either.' );
		$this->assertIsArray( get_option( $prefix . '8' ), 'An erasure that may still go on keeps its totals.' );
		$this->assertSame( 'kept', get_option( $prefix . 'notes' ), 'Only the totals of a person.' );
		$this->assertSame( 0, ( new Retention() )->apply( self::NOW )['erasure_totals'], 'The next day finds nothing more.' );

		delete_option( $prefix . '8' );
		delete_option( $prefix . 'notes' );
	}

	public function test_the_marks_of_a_language_that_is_gone_go_and_the_others_stay(): void {
		$this->add_edition( 'fr', 'French' );
		$this->add_edition( 'it', 'Italian' );
		$posts   = array( self::factory()->post->create( array( 'post_title' => 'Imprint' ) ), self::factory()->post->create( array( 'post_title' => 'Shipping' ) ) );
		$term    = self::factory()->category->create( array( 'name' => 'Regional' ) );
		$marks   = new LeftUntranslated();
		$objects = array( ObjectRef::post( $posts[0] ), ObjectRef::post( $posts[1] ), ObjectRef::term( $term ) );

		foreach ( $objects as $ref ) {
			foreach ( array( 'de', 'fr', 'it' ) as $edition ) {
				$marks->set( Actor::system(), $ref, $edition, true );
			}
		}

		// A delete of French and Italian stopped after the languages were gone; an older one left Dutch.
		$store    = new EditionsStore();
		$document = $store->load();
		$this->assertNotNull( $document );
		$store->save( $document->without( 'fr' )->without( 'it' ) );
		add_post_meta( $posts[1], LeftUntranslated::META, 'nl' );

		$this->assertSame( 7, ( new Retention() )->apply( self::NOW )['left_untranslated'] );

		foreach ( $objects as $ref ) {
			$this->assertSame( array( 'de' ), LeftUntranslated::editions( $ref ), 'Only the marks of German stay.' );
		}

		$this->assertSame( 0, ( new Retention() )->apply( self::NOW )['left_untranslated'], 'The next day finds nothing more.' );
	}

	public function test_a_language_added_while_the_cleanup_runs_keeps_the_marks_set_in_it(): void {
		global $wpdb;

		$this->add_edition( 'fr', 'French' );
		$posts = array();
		foreach ( array( 'Imprint', 'Shipping', 'Returns' ) as $title ) {
			$posts[] = self::factory()->post->create( array( 'post_title' => $title ) );
		}

		// An older delete left two marks of Dutch behind.
		add_post_meta( $posts[0], LeftUntranslated::META, 'nl' );
		add_post_meta( $posts[1], LeftUntranslated::META, 'nl' );

		$store    = new EditionsStore();
		$document = $store->load();
		$this->assertNotNull( $document );
		$with_italian = EditionsStore::encode(
			$document->with(
				Edition::from_array(
					array(
						'id'       => 'it',
						'language' => 'it',
						'locale'   => 'it_IT',
						'name'     => 'Italian',
					)
				)
			)
		);

		// After the first page, another request adds Italian and an editor marks a post left
		// untranslated in it. Written straight into the option's row, so this process's option
		// cache keeps the old list, as in a WP-Cron process another request outran.
		$added = false;
		add_action(
			'deleted_post_meta',
			static function () use ( &$added, $wpdb, $with_italian, $posts ): void {
				if ( $added ) {
					return;
				}

				$added = true;
				$wpdb->update( $wpdb->options, array( 'option_value' => $with_italian ), array( 'option_name' => EditionsStore::OPTION ) );
				add_post_meta( $posts[2], LeftUntranslated::META, 'it' );
			}
		);

		$this->assertSame( 2, LeftUntranslated::forget_other_editions( microtime( true ) + Retention::TIME_LIMIT, 1 ), 'One mark a page: both marks of Dutch go.' );
		$this->assertTrue( $added );
		$this->assertSame( array( 'it' ), LeftUntranslated::editions( ObjectRef::post( $posts[2] ) ), 'The mark in the new language stays.' );
		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $posts[1] ) ) );
		$this->assertFalse( (bool) $store->load()?->has( 'it' ), 'The option cache still holds the list without Italian.' );
	}

	public function test_a_language_added_again_before_the_cleanup_starts_without_the_old_marks(): void {
		$this->add_edition( 'fr', 'French' );
		$post = self::factory()->post->create( array( 'post_title' => 'Imprint' ) );
		( new LeftUntranslated() )->set( Actor::system(), ObjectRef::post( $post ), 'fr', true );

		// French went in a delete that stopped before its marks, and comes back under the same ID.
		$store    = new EditionsStore();
		$document = $store->load();
		$this->assertNotNull( $document );
		$store->save( $document->without( 'fr' ) );
		$this->assertSame( array( 'fr' ), LeftUntranslated::editions( ObjectRef::post( $post ) ) );

		$this->add_edition( 'fr', 'French' );

		$this->assertSame( array(), LeftUntranslated::editions( ObjectRef::post( $post ) ), 'A new language has made no decisions yet.' );
	}

	/**
	 * A tool that registers itself from an address and with a user agent.
	 *
	 * @param string $name       Name.
	 * @param string $address    IP address.
	 * @param string $user_agent User agent.
	 * @return string Client ID.
	 */
	private function registered_tool( string $name, string $address, string $user_agent ): string {
		$_SERVER['REMOTE_ADDR']     = $address;
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;

		try {
			return (string) $this->data(
				$this->api(
					'POST',
					'/oauth/register',
					array(),
					array(
						'client_name' => $name,
						'grant_types' => array( Clients::GRANT_DEVICE_CODE ),
					)
				)
			)['client_id'];
		} finally {
			$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
			$_SERVER['HTTP_USER_AGENT'] = 'sitechorus-cli/0.1 (test)';
		}
	}
}
