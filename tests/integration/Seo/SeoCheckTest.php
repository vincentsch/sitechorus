<?php
/**
 * The stored SEO check: its states, its background steps and its routes.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use ActionScheduler;
use ActionScheduler_Store;
use Exception;
use RuntimeException;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\QueueKick;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\HttpRecorder;
use WP_Post;
use WP_Term;

/**
 * An English site with German live and French hidden, an SEO plugin that
 * stores its fields as meta, and one German page it redirects.
 */
final class SeoCheckTest extends ApiTestCase {

	private int $german;

	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
		SeoPlugins::use( new FieldsSeoPlugin() );
		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->german = $this->german_version( 'About us', 'Über uns' );
		update_post_meta( $this->german, '_test_seo_redirect', 'https://elsewhere.example/neu/' );
		( new LinkIndex() )->run_to_end();
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		SeoPlugins::use( null );
		remove_all_filters( 'action_scheduler_allow_async_request_runner' );
		add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
		HttpRecorder::reset();
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * An English page with a German version.
	 *
	 * @param string $english English title.
	 * @param string $german  German title.
	 * @return int The German page.
	 */
	private function german_version( string $english, string $german ): int {
		$ids = array();

		foreach ( array(
			'en' => $english,
			'de' => $german,
		) as $edition => $title ) {
			$ids[ $edition ] = self::factory()->post->create(
				array(
					'post_type'  => 'page',
					'post_title' => $title,
				)
			);
		}

		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $ids['de'] ), 'de' );
		( new TranslationGroups() )->link( Actor::system(), 'post', array( array( 'id' => $ids['en'] ), array( 'id' => $ids['de'] ) ) );

		return $ids['de'];
	}

	/**
	 * `GET /seo/check`.
	 *
	 * @return array<string,mixed>
	 */
	private function stored(): array {
		$response = $this->api( 'GET', '/seo/check' );
		$this->assertSame( 200, $response->get_status() );

		return $this->data( $response );
	}

	/**
	 * Queue a check over the API and return its ID.
	 */
	private function queue(): string {
		$this->assertSame( 202, $this->api( 'POST', '/seo/check' )->get_status() );

		return $this->running_id();
	}

	/**
	 * The ID of the check that is queued or running.
	 */
	private function running_id(): string {
		$running = SeoCheckState::get()['running'];
		$this->assertNotNull( $running );

		return $running['id'];
	}

	/**
	 * Whether an action of a check waits in the queue.
	 *
	 * @param string $id Check ID.
	 */
	private static function waits( string $id ): bool {
		return false !== as_next_scheduled_action( SeoCheck::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP );
	}

	/**
	 * Run the waiting action of a check as Action Scheduler's asynchronous
	 * request does: through its hook, without a logged-in user.
	 *
	 * @param string $id Check ID.
	 */
	private function run_action( string $id ): void {
		$user = get_current_user_id();
		as_unschedule_all_actions( SeoCheck::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP );
		wp_set_current_user( 0 );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- SiteChorus's own action.
			do_action( SeoCheck::HOOK, $id );
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * Change a time in the stored state, as if that much time had passed.
	 *
	 * @param string $part    `running` or `last`.
	 * @param string $field   Field.
	 * @param int    $seconds Seconds ago.
	 */
	private static function happened_ago( string $part, string $field, int $seconds ): void {
		$state                    = get_option( SeoCheckState::OPTION );
		$state[ $part ][ $field ] = gmdate( 'Y-m-d\TH:i:s\Z', time() - $seconds );
		update_option( SeoCheckState::OPTION, $state, false );
	}

	/**
	 * The waiting Action Scheduler action of a check.
	 *
	 * @param string $id Check ID.
	 */
	private function action_of( string $id ): int {
		$actions = as_get_scheduled_actions(
			array(
				'hook'   => SeoCheck::HOOK,
				'args'   => array( $id ),
				'group'  => ScheduledEvents::ACTION_GROUP,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $actions );

		return (int) $actions[0];
	}

	/**
	 * Let Action Scheduler look as if its tables were not there, as on a
	 * site of a network where it never ran.
	 */
	private function without_action_scheduler_tables(): void {
		add_filter(
			'query',
			static fn ( string $query ): string => str_starts_with( $query, 'SHOW TABLES LIKE' ) && str_contains( $query, 'actionscheduler' ) ? "SHOW TABLES LIKE 'sitechorus_no_such_table'" : $query
		);
		$this->assertFalse( ScheduledEvents::action_scheduler_ready() );
	}

	/**
	 * The next step of a check that stopped before its end.
	 *
	 * @return array<string,mixed>
	 */
	private static function check_again(): array {
		return array(
			'text'   => 'Check again. If it stops again, look in the site\'s error log.',
			'wp_cli' => 'wp sitechorus seo check --again',
			'api'    => array(
				'method' => 'POST',
				'path'   => '/seo/check',
			),
			'docs'   => 'https://www.sitechorus.com/docs/seo-check/#failed',
			'link'   => array(
				'label' => 'Open the check',
				'url'   => admin_url( 'admin.php?page=sitechorus&view=seo-check' ),
			),
		);
	}

	public function test_before_the_first_check_the_answer_says_so_and_a_post_queues_one(): void {
		$none = array(
			'error'   => 0,
			'warning' => 0,
			'notice'  => 0,
		);

		$this->assertSame(
			array(
				'status'     => 'never',
				'checked_at' => null,
				'started_at' => null,
				'progress'   => null,
				'sentence'   => 'SiteChorus has not checked this site yet.',
				'counts'     => $none,
				'findings'   => null,
				'next_step'  => null,
			),
			$this->stored()
		);

		// A dry run only says what would happen.
		$dry = $this->api( 'POST', '/seo/check', array( 'dry_run' => 'true' ) );
		$this->assertSame( 200, $dry->get_status() );
		$this->assertSame( array( 'check_seo', true, true, array( 'SiteChorus would check what search engines see.' ), 'never' ), array_values( array_intersect_key( $this->data( $dry ), array_flip( array( 'action', 'dry_run', 'changed', 'summary', 'status' ) ) ) ) );
		$this->assertNull( SeoCheckState::get()['running'] );

		$started = $this->api( 'POST', '/seo/check' );
		$answer  = $this->data( $started );
		$this->assertSame( 202, $started->get_status() );
		$this->assertSame(
			array(
				'action'     => 'check_seo',
				'dry_run'    => false,
				'changed'    => true,
				'status'     => 'queued',
				'checked_at' => null,
				'started_at' => $answer['started_at'],
				'progress'   => null,
				'sentence'   => 'Checking your pages…',
				'counts'     => $none,
				'findings'   => null,
				'next_step'  => null,
			),
			$answer
		);
		$id = $this->running_id();
		$this->assertTrue( self::waits( $id ) );

		// One check at a time: the second start finds the first one.
		$again = $this->api( 'POST', '/seo/check' );
		$this->assertSame( 200, $again->get_status() );
		$this->assertFalse( $this->data( $again )['changed'] );
		$this->assertSame( $answer['started_at'], $this->data( $again )['started_at'] );
		$this->assertSame( $id, $this->running_id() );

		$dry = $this->data( $this->api( 'POST', '/seo/check', array( 'dry_run' => 'true' ) ) );
		$this->assertFalse( $dry['changed'] );
		$this->assertSame( array( 'A check is already running.' ), $dry['summary'] );
	}

	public function test_a_post_with_the_same_idempotency_key_starts_one_check(): void {
		$headers = array( 'Idempotency-Key' => 'check-once' );
		$first   = $this->api( 'POST', '/seo/check', array(), null, $headers );
		$id      = $this->running_id();
		$this->run_action( $id );
		$second = $this->api( 'POST', '/seo/check', array(), null, $headers );

		$this->assertSame( 202, $second->get_status() );
		$this->assertSame( $this->data( $first ), $this->data( $second ), 'The first answer again.' );
		$this->assertNull( SeoCheckState::get()['running'], 'No second check started.' );
	}

	public function test_an_action_without_a_logged_in_user_finishes_the_check_and_finds_what_hidden_languages_bring(): void {
		$french = self::factory()->post->create( array( 'post_title' => 'Le jardin' ) );
		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $french ), 'fr' );
		$linking = self::factory()->post->create( array( 'post_content' => '<p><a href="' . get_permalink( $french ) . '">x</a></p>' ) );
		( new LinkIndex() )->run_to_end();

		// While the check reads a page's SEO texts, the SEO plugin looks up a page of the hidden language.
		$plugin         = new FieldsSeoPlugin();
		$plugin->lookup = array(
			'edition'   => 'fr',
			'post_type' => 'post',
		);
		SeoPlugins::use( $plugin );
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$this->assertSame( array(), get_posts( array( 'fields' => 'ids' ) + $plugin->lookup ), 'A visitor does not find it.' );
		wp_set_current_user( $user );

		$this->run_action( $this->queue() );
		$done = $this->stored();

		// The action runs as background work, which sees hidden languages without a logged-in user.
		$this->assertNotSame( array(), $plugin->found, 'The check read SEO texts.' );
		$this->assertSame( array_fill( 0, count( $plugin->found ), array( $french ) ), $plugin->found );

		$this->assertSame( 'done', $done['status'] );
		$this->assertNull( $done['started_at'] );
		$this->assertNull( $done['progress'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $done['checked_at'] );
		$this->assertMatchesRegularExpression( '/^Checked (?:today|yesterday) at .+: 1 problem, 1 to look at\.$/', $done['sentence'] );
		$this->assertSame(
			array(
				array( 'alternate_redirects', 'de' ),
				array( 'hidden_language_linked', 'fr' ),
				array( 'edition_hidden', 'fr' ),
			),
			array_map( static fn ( array $finding ): array => array( $finding['code'], $finding['edition'] ), $done['findings'] )
		);
		$this->assertSame(
			array(
				'error'   => 1,
				'warning' => 1,
				'notice'  => 1,
			),
			$done['counts']
		);
		$this->assertSame( $linking, $done['findings'][1]['items'][0]['id'] );

		// Every finding has what the `sitechorus` CLI reads.
		foreach ( $done['findings'] as $finding ) {
			foreach ( array( 'code', 'severity', 'message' ) as $field ) {
				$this->assertIsString( $finding[ $field ] );
			}

			$this->assertArrayHasKey( 'edition', $finding );
			$this->assertIsString( $finding['next_step']['text'] );
		}

		$this->assertSame( 'sitechorus editions launch fr', $done['findings'][2]['next_step']['cli'] );

		// Reading or finishing it changed nothing on the site.
		$this->assertSame( 'https://elsewhere.example/neu/', get_post_meta( $this->german, '_test_seo_redirect', true ) );
		$this->assertSame( array(), HttpRecorder::urls() );
	}

	public function test_the_last_result_stays_readable_while_a_new_check_runs(): void {
		$this->run_action( $this->queue() );
		self::happened_ago( 'last', 'checked_at', HOUR_IN_SECONDS );
		$before = $this->stored();
		$this->assertSame( array( 'alternate_redirects', 'edition_hidden' ), array_column( $before['findings'], 'code' ) );

		delete_post_meta( $this->german, '_test_seo_redirect' );
		update_post_meta( $this->german, '_test_seo_canonical', get_permalink( $this->german ) );
		$id     = $this->queue();
		$queued = $this->stored();

		$this->assertSame( 'queued', $queued['status'] );
		$this->assertSame( 'Checking your pages…', $queued['sentence'] );
		$this->assertSame( array( $before['checked_at'], $before['counts'], $before['findings'] ), array( $queued['checked_at'], $queued['counts'], $queued['findings'] ) );

		// The site's settings and the pages with a canonical address, then the budget is used up.
		$this->assertSame( 'running', ( new SeoCheck( null, null, null, 0.0 ) )->step( $id ) );
		$this->assertSame( 'running', ( new SeoCheck( null, null, null, 0.0 ) )->step( $id ) );
		$running = $this->stored();

		$this->assertSame( 'running', $running['status'] );
		$this->assertIsString( $running['started_at'] );
		$this->assertSame( 1, $running['progress']['done'] );
		$this->assertGreaterThan( 1, $running['progress']['total'] );
		$this->assertSame( "Checking your pages… 1 of {$running['progress']['total']}.", $running['sentence'] );
		$this->assertSame( $before['findings'], $running['findings'] );

		$this->run_action( $id );
		$this->assertSame( array( 'edition_hidden' ), array_column( $this->stored()['findings'], 'code' ) );
	}

	public function test_a_large_site_takes_several_actions_that_stop_in_time_and_go_on_where_the_last_one_stopped(): void {
		global $wpdb;

		// More pages with a redirect than one piece of work takes, then one whose English page lists it.
		$now    = current_time( 'mysql' );
		$values = array_fill( 0, 205, $wpdb->prepare( '( %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s )', 'Filler', '', '', '', '', '', 'publish', 'page', $now, $now, $now, $now ) );
		$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered, post_status, post_type, post_date, post_date_gmt, post_modified, post_modified_gmt ) VALUES " . implode( ', ', $values ) );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) SELECT ID, %s, %s FROM {$wpdb->posts} WHERE post_title = %s", '_test_seo_redirect', 'https://elsewhere.example/', 'Filler' ) );
		$last = $this->german_version( 'Contact', 'Kontakt' );
		update_post_meta( $last, '_test_seo_redirect', 'https://elsewhere.example/' );

		// A clock that moves on by 8 seconds each time it is read.
		$time     = 1000.0;
		$clock    = static function () use ( &$time ): float {
			$time += 8.0;

			return $time;
		};
		$id       = $this->queue();
		$actions  = 0;
		$progress = array( 0 );

		do {
			as_unschedule_all_actions( SeoCheck::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP );
			$started = $time;
			$outcome = ( new SeoCheck( null, null, $clock ) )->step( $id );
			++$actions;

			$this->assertLessThanOrEqual( SeoCheck::BUDGET + 2 * 8.0, $time - $started, 'An action stops after its budget.' );

			if ( SeoCheckState::RUNNING === $outcome ) {
				$this->assertTrue( self::waits( $id ), 'It schedules the next one.' );
				$running    = SeoCheckState::get()['running'];
				$progress[] = $running['progress']['done'];
				$this->assertLessThanOrEqual( $running['progress']['total'], $running['progress']['done'] );
			}
		} while ( SeoCheckState::RUNNING === $outcome && $actions < 100 );

		$this->assertSame( SeoCheck::DONE, $outcome );
		$this->assertGreaterThan( 3, $actions );
		$sorted = $progress;
		sort( $sorted );
		$this->assertSame( $sorted, $progress, 'Progress only grows.' );
		$this->assertGreaterThan( 206, end( $progress ) );
		$this->assertFalse( self::waits( $id ), 'Nothing is left to do.' );

		$finding = $this->stored()['findings'][0];
		$this->assertSame( 'alternate_redirects', $finding['code'] );
		$this->assertSame( array( $this->german, $last ), array_column( $finding['items'], 'id' ) );
	}

	public function test_a_check_run_at_once_replaces_the_queued_one_whose_next_step_stops(): void {
		$id = $this->queue();
		$this->assertSame( 'running', ( new SeoCheck( null, null, null, 0.0 ) )->step( $id ) );

		$lines = array();
		$this->assertSame(
			SeoCheck::DONE,
			( new SeoCheck() )->run(
				Actor::command_line(),
				static function ( string $sentence ) use ( &$lines ): void {
					$lines[] = $sentence;
				}
			)
		);
		$this->assertStringStartsWith( 'Checking your pages… 0 of ', $lines[0] );

		$state = SeoCheckState::get();
		$this->assertNull( $state['running'] );
		$this->assertNotNull( $state['last'] );

		// The replaced check's waiting action changes nothing and schedules no other.
		$this->assertTrue( self::waits( $id ) );
		$this->run_action( $id );
		$this->assertSame( SeoCheck::REPLACED, ( new SeoCheck() )->step( $id ) );
		$this->assertSame( $state, SeoCheckState::get() );
		$this->assertFalse( self::waits( $id ) );
	}

	public function test_a_check_replaced_while_it_works_stores_nothing(): void {
		$replaced = false;
		$stored   = ( new SeoCheck() )->run(
			Actor::command_line(),
			static function () use ( &$replaced ): void {
				if ( ! $replaced ) {
					$replaced = true;
					SeoCheckState::begin( false, true );
				}
			}
		);

		$this->assertSame( SeoCheck::REPLACED, $stored );
		$state = SeoCheckState::get();
		$this->assertNull( $state['last'] );
		$this->assertSame( SeoCheckState::QUEUED, $state['running']['status'] ?? null, 'The other check is untouched.' );
	}

	public function test_a_check_whose_action_is_lost_fails_after_half_an_hour_and_stays_failed(): void {
		$stopped = $this->queue();

		// It never started, 29 minutes ago, and its action is lost: still in time, and a post schedules it again.
		as_unschedule_all_actions( SeoCheck::HOOK, array( $stopped ), ScheduledEvents::ACTION_GROUP );
		self::happened_ago( 'running', 'started_at', 29 * MINUTE_IN_SECONDS );
		$this->assertSame( 200, $this->api( 'POST', '/seo/check' )->get_status() );
		$this->assertTrue( self::waits( $stopped ) );

		// 31 minutes, with nothing that would run it: the read finds it failed and stores that.
		as_unschedule_all_actions( SeoCheck::HOOK, array( $stopped ), ScheduledEvents::ACTION_GROUP );
		self::happened_ago( 'running', 'started_at', 31 * MINUTE_IN_SECONDS );
		$failed = $this->stored();
		$this->assertSame( array( 'failed', 'The last check stopped before it was done.', null, self::check_again() ), array( $failed['status'], $failed['sentence'], $failed['findings'], $failed['next_step'] ) );
		$this->assertSame( SeoCheckState::FAILED, get_option( SeoCheckState::OPTION )['running']['status'], 'It is stored as failed.' );
		$this->assertFalse( self::waits( $stopped ), 'Reading a failed check schedules nothing.' );

		// An action of it that runs late after all changes nothing.
		$stored = get_option( SeoCheckState::OPTION );
		$this->assertSame( SeoCheck::REPLACED, ( new SeoCheck() )->step( $stopped ) );
		$this->assertSame( $stored, get_option( SeoCheckState::OPTION ) );
		$this->assertSame( 'failed', $this->stored()['status'] );
		$this->assertFalse( self::waits( $stopped ) );

		$next = $this->queue();
		$this->assertNotSame( $stopped, $next );

		// Its last step counts, not its start.
		$this->assertSame( 'running', ( new SeoCheck( null, null, null, 0.0 ) )->step( $next ) );
		as_unschedule_all_actions( SeoCheck::HOOK, array( $next ), ScheduledEvents::ACTION_GROUP );
		self::happened_ago( 'running', 'started_at', DAY_IN_SECONDS );
		$this->assertSame( 'running', $this->stored()['status'] );

		// The daily event may queue one then, too.
		as_unschedule_all_actions( SeoCheck::HOOK, array( $next ), ScheduledEvents::ACTION_GROUP );
		self::happened_ago( 'running', 'stepped_at', 31 * MINUTE_IN_SECONDS );
		SeoCheck::run_daily();
		$this->assertNotSame( $next, $this->running_id() );
		$this->assertTrue( self::waits( $this->running_id() ) );
	}

	public function test_a_check_whose_action_is_late_goes_on_when_it_runs(): void {
		$id = $this->queue();

		// The site's scheduled tasks run once an hour: 45 minutes on, its action still waits.
		self::happened_ago( 'running', 'started_at', 45 * MINUTE_IN_SECONDS );
		$late = $this->stored();
		$this->assertSame( array( 'queued', 'Checking your pages…', null ), array( $late['status'], $late['sentence'], $late['next_step'] ) );
		$this->assertSame( SeoCheckState::QUEUED, get_option( SeoCheckState::OPTION )['running']['status'], 'Nothing is stored as failed.' );
		$this->assertSame( 200, $this->api( 'POST', '/seo/check' )->get_status(), 'A post lets it go on.' );
		$this->assertSame( $id, $this->running_id() );

		$this->run_action( $id );
		$this->assertSame( 'done', $this->stored()['status'] );
	}

	public function test_a_step_of_wp_cli_that_comes_more_than_two_minutes_after_the_one_before_fails_the_check(): void {
		$this->run_action( $this->queue() );
		$before = $this->stored();

		// The progress callback runs after each saved step: from there on, the next save comes three minutes later.
		$outcome = ( new SeoCheck() )->run(
			Actor::command_line(),
			static function (): void {
				self::happened_ago( 'running', 'stepped_at', 3 * MINUTE_IN_SECONDS );
			}
		);

		$this->assertSame( SeoCheckState::FAILED, $outcome );
		$this->assertSame( SeoCheckState::FAILED, get_option( SeoCheckState::OPTION )['running']['status'], 'It is stored as failed.' );
		$failed = $this->stored();
		$this->assertSame( array( 'failed', self::check_again() ), array( $failed['status'], $failed['next_step'] ) );
		$this->assertSame( array( $before['checked_at'], $before['findings'] ), array( $failed['checked_at'], $failed['findings'] ), 'The last result stays.' );

		// A check whose saves come in time ends done, also over many short steps.
		$this->assertSame( SeoCheck::DONE, ( new SeoCheck( null, null, null, 0.0 ) )->run( Actor::command_line() ) );
		$this->assertSame( 'done', $this->stored()['status'] );
	}

	public function test_a_start_is_refused_and_nothing_stored_while_background_tasks_are_not_ready(): void {
		$this->without_action_scheduler_tables();

		foreach ( array( array(), array( 'dry_run' => 'true' ) ) as $params ) {
			$refused = $this->assert_error( $this->api( 'POST', '/seo/check', $params ), 409, 'sitechorus_seo_check_unavailable' );
			$this->assertSame( 'SiteChorus cannot check this site in the background right now, because WordPress\'s background tasks are not ready here. Nothing was started.', $refused['message'] );
			$this->assertSame( 'wp sitechorus seo check --again', $refused['data']['next_step']['wp_cli'] );
			$this->assertArrayNotHasKey( 'cli', $refused['data']['next_step'], 'The sitechorus tool would ask the same route.' );
		}

		$this->assertFalse( get_option( SeoCheckState::OPTION ) );
		$this->assertSame( 'never', $this->stored()['status'] );

		// The daily check stores nothing either.
		SeoCheck::run_daily();
		$this->assertFalse( get_option( SeoCheckState::OPTION ) );

		// WP-CLI checks in its own process all the same.
		$this->assertSame( SeoCheck::DONE, ( new SeoCheck() )->run( Actor::command_line() ) );
		$this->assertSame( 'done', $this->stored()['status'] );
	}

	public function test_a_step_that_throws_fails_the_check_which_keeps_the_last_result_and_says_what_to_do(): void {
		$this->run_action( $this->queue() );
		self::happened_ago( 'last', 'checked_at', HOUR_IN_SECONDS );
		$before = $this->stored();

		SeoPlugins::use(
			new class() extends FieldsSeoPlugin {
				public function redirect( WP_Post|WP_Term $item ): string {
					throw new RuntimeException( 'The SEO plugin broke.' );
				}
			}
		);
		$log      = (string) wp_tempnam( 'seo-check' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The test reads what the check logs.

		try {
			$id = $this->queue();
			$this->run_action( $id );
		} finally {
			ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores it.
		}

		$logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		wp_delete_file( $log );
		$this->assertStringContainsString( 'SiteChorus: the SEO check stopped (RuntimeException): The SEO plugin broke. in ' . __FILE__, $logged );

		$failed = $this->stored();
		$this->assertSame( 'failed', $failed['status'] );
		$this->assertMatchesRegularExpression( '/^The last check stopped before it was done\. These findings are from the check before, (?:today|yesterday) at .+\.$/', $failed['sentence'] );
		$this->assertSame( self::check_again(), $failed['next_step'] );
		$this->assertSame( array( $before['checked_at'], $before['counts'], $before['findings'] ), array( $failed['checked_at'], $failed['counts'], $failed['findings'] ) );
		$this->assertIsString( $failed['started_at'] );
		$this->assertNull( $failed['progress'] );
		$this->assertFalse( self::waits( $id ), 'Nothing goes on with it.' );
		$this->assertSame( SeoCheck::REPLACED, ( new SeoCheck() )->step( $id ), 'A step that was still on its way changes nothing.' );

		// The next check takes its place and ends done.
		SeoPlugins::use( new FieldsSeoPlugin() );
		$next = $this->queue();
		$this->assertNotSame( $id, $next );
		$this->run_action( $next );
		$done = $this->stored();
		$this->assertSame( array( 'done', null ), array( $done['status'], $done['next_step'] ) );
		$this->assertNotSame( $before['checked_at'], $done['checked_at'] );
	}

	public function test_a_check_fails_when_action_scheduler_gives_up_on_its_action(): void {
		$other = as_enqueue_async_action( 'another_plugin_job', array( 'x' ), 'another-plugin' );

		foreach ( array(
			'action_scheduler_failed_execution'    => static fn ( int $action ) => do_action( 'action_scheduler_failed_execution', $action, new Exception( 'Stopped.' ), 'WP Cron' ),
			'action_scheduler_unexpected_shutdown' => static fn ( int $action ) => do_action(
				'action_scheduler_unexpected_shutdown',
				$action,
				array(
					'type'    => E_ERROR,
					'message' => 'Allowed memory size exhausted',
					'file'    => __FILE__,
					'line'    => __LINE__,
				)
			),
		) as $hook => $report ) {
			$id = $this->queue();

			// Another plugin's action changes nothing.
			$report( $other );
			$this->assertSame( 'queued', $this->stored()['status'], $hook );

			$report( $this->action_of( $id ) );
			$this->assertSame( 'failed', $this->stored()['status'], $hook );
			$this->assertSame( self::check_again(), $this->stored()['next_step'] );
		}

		// A killed process: five minutes after its action began, Action Scheduler marks it as failed and says so, once.
		$timed_out = static function ( int $action ): void {
			ActionScheduler::store()->mark_failure( $action );
			do_action( 'action_scheduler_failed_action', $action, 300 );
		};
		$id        = $this->queue();
		$action    = $this->action_of( $id );
		$this->assertSame( 'running', ( new SeoCheck( null, null, null, 0.0 ) )->step( $id ) );

		// Another action goes on with the check: the one its step scheduled waits.
		$timed_out( $action );
		$this->assertSame( 'running', $this->stored()['status'] );

		// Nothing goes on with it: it fails, though its last step saved only seconds before.
		self::happened_ago( 'running', 'stepped_at', 10 );
		$timed_out( $this->action_of( $id ) );
		$this->assertSame( 'failed', $this->stored()['status'] );
		$this->assertFalse( self::waits( $id ) );
	}

	public function test_following_a_check_schedules_its_lost_action_again(): void {
		$id = $this->queue();
		as_unschedule_all_actions( SeoCheck::HOOK, array( $id ), ScheduledEvents::ACTION_GROUP );
		$this->assertFalse( self::waits( $id ) );

		$this->assertSame( 'queued', $this->stored()['status'] );
		$this->assertTrue( self::waits( $id ), 'Reading it scheduled its action again.' );
		$this->stored();
		$this->assertSame( 1, count( as_get_scheduled_actions( array( 'hook' => SeoCheck::HOOK, 'args' => array( $id ), 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ), 'Once.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short on purpose.

		$this->run_action( $id );
		$this->assertSame( 'done', $this->stored()['status'] );
	}

	public function test_a_check_wp_cli_left_behind_fails_after_two_minutes_and_a_post_starts_a_new_one(): void {
		$left = SeoCheckState::begin( false, true )['running']['id'];

		// Nothing goes on with it in the background, also when it is followed.
		$this->assertSame( 'queued', $this->stored()['status'] );
		$this->assertFalse( self::waits( $left ) );
		$this->assertSame( 200, $this->api( 'POST', '/seo/check' )->get_status() );
		$this->assertFalse( self::waits( $left ) );

		self::happened_ago( 'running', 'started_at', 2 * MINUTE_IN_SECONDS + 1 );
		$failed = $this->stored();
		$this->assertSame( array( 'failed', self::check_again() ), array( $failed['status'], $failed['next_step'] ) );

		$next = $this->queue();
		$this->assertNotSame( $left, $next );
		$this->assertTrue( self::waits( $next ) );
	}

	public function test_findings_leave_out_pages_unpublished_since_the_check(): void {
		$contact = $this->german_version( 'Contact', 'Kontakt' );
		update_post_meta( $contact, '_test_seo_redirect', 'https://elsewhere.example/kontakt/' );
		$address = (string) get_permalink( $this->german );
		$this->run_action( $this->queue() );

		$before = $this->stored()['findings'][0];
		$this->assertSame( array( 'alternate_redirects', 2, array( $this->german, $contact ) ), array( $before['code'], $before['count'], array_column( $before['items'], 'id' ) ) );
		$this->assertSame( admin_url( 'post.php?post=' . $this->german . '&action=edit' ), $before['next_step']['link']['url'] );

		wp_update_post(
			array(
				'ID'          => $this->german,
				'post_status' => 'draft',
			)
		);
		$after  = $this->stored();
		$answer = (string) wp_json_encode( $after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		$this->assertStringNotContainsString( 'Über uns', $answer );
		$this->assertStringNotContainsString( $address, $answer );
		$this->assertStringNotContainsString( 'post=' . $this->german . '&', $answer );
		$finding = $after['findings'][0];
		$this->assertSame( array( $contact ), array_column( $finding['items'], 'id' ) );
		$this->assertSame( array( 2, $before['message'] ), array( $finding['count'], $finding['message'] ), 'As counted.' );
		$this->assertSame(
			array(
				'label' => 'Edit the first page',
				'url'   => admin_url( 'post.php?post=' . $contact . '&action=edit' ),
			),
			$finding['next_step']['link'],
			'It opens the next page that is left.'
		);

		// Without a page left, nothing opens.
		wp_update_post(
			array(
				'ID'          => $contact,
				'post_status' => 'private',
			)
		);
		$finding = $this->stored()['findings'][0];
		$this->assertSame( array( array(), 2 ), array( $finding['items'], $finding['count'] ) );
		$this->assertArrayNotHasKey( 'link', $finding['next_step'] );
		$this->assertSame( $before['next_step']['text'], $finding['next_step']['text'] );
		$this->assertSame( $after['counts'], $this->stored()['counts'] );
	}

	public function test_the_daily_event_queues_a_check_when_the_last_one_is_old(): void {
		$this->assertSame( 30, has_action( ScheduledEvents::PRUNE_BASELINES, array( SeoCheck::class, 'run_daily' ) ) );

		// Never checked.
		SeoCheck::run_daily();
		$first = $this->running_id();
		$this->assertTrue( self::waits( $first ) );

		// One is queued.
		SeoCheck::run_daily();
		$this->assertSame( $first, $this->running_id() );

		$this->run_action( $first );
		self::happened_ago( 'last', 'checked_at', 19 * HOUR_IN_SECONDS );
		SeoCheck::run_daily();
		$this->assertNull( SeoCheckState::get()['running'] );

		self::happened_ago( 'last', 'checked_at', 21 * HOUR_IN_SECONDS );
		SeoCheck::run_daily();
		$this->assertTrue( self::waits( $this->running_id() ) );
	}

	public function test_the_daily_event_leaves_a_site_with_one_language_alone(): void {
		foreach ( array( 'de', 'fr' ) as $edition ) {
			( new EditionService() )->delete( Actor::system(), $edition, null, true );
		}

		SeoCheck::run_daily();
		$this->assertNull( SeoCheckState::get()['running'] );
	}

	public function test_starting_and_following_a_check_starts_the_queue_at_most_every_two_seconds(): void {
		$asked = 0;
		remove_all_filters( 'action_scheduler_allow_async_request_runner' );
		add_filter(
			'action_scheduler_allow_async_request_runner',
			static function ( $allow ) use ( &$asked ): bool {
				$asked += $allow ? 1 : 0;

				return false;
			}
		);

		$this->stored();
		$this->assertSame( 0, $asked, 'Nothing is queued.' );

		$id = $this->queue();
		$this->assertSame( 1, $asked, 'The start starts the queue.' );
		$this->stored();
		$this->api( 'POST', '/seo/check' );
		$this->assertSame( 1, $asked, 'Not again within two seconds.' );

		delete_transient( QueueKick::TRANSIENT_PREFIX . $id );
		$this->stored();
		$this->stored();
		$this->assertSame( 2, $asked, 'Whoever follows it keeps it going.' );

		$this->run_action( $id );
		delete_transient( QueueKick::TRANSIENT_PREFIX . $id );
		$this->assertSame( 'done', $this->stored()['status'] );
		$this->assertSame( 2, $asked, 'A finished check needs no queue.' );
	}

	public function test_the_queue_is_started_by_a_request_of_the_site_to_itself(): void {
		remove_all_filters( 'action_scheduler_allow_async_request_runner' );
		HttpRecorder::reset();
		$this->queue();

		$this->assertCount( 1, HttpRecorder::urls() );
		$this->assertStringStartsWith( admin_url( 'admin-ajax.php' ) . '?action=as_async_request_queue_runner', HttpRecorder::urls()[0] );
	}

	public function test_only_people_who_may_translate_read_and_start_it(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->login_with_application_password( $author );

		$this->assert_error( $this->api( 'GET', '/seo/check' ), 403, 'sitechorus_forbidden' );
		$refused = $this->assert_error( $this->api( 'POST', '/seo/check' ), 403, 'sitechorus_forbidden' );
		$this->assertSame( 'You do not have permission to check what search engines see.', $refused['message'] );
		$this->assertNull( SeoCheckState::get()['running'] );

		// A translator without the right to manage sees the stored result as it is, hidden languages included.
		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		$this->login_with_application_password( $author );
		$this->run_action( $this->queue() );
		$this->assertContains( 'edition_hidden', array_column( $this->stored()['findings'], 'code' ) );
	}

	public function test_the_sentence_names_the_day_of_the_last_check(): void {
		$this->run_action( $this->queue() );
		$midday = (int) strtotime( wp_date( 'Y-m-d' ) . ' 12:30:00 ' . wp_timezone_string() );

		foreach ( array(
			0 => 'today',
			1 => 'yesterday',
			5 => 'on ' . wp_date( (string) get_option( 'date_format' ), $midday - 5 * DAY_IN_SECONDS ),
		) as $days => $day ) {
			self::happened_ago( 'last', 'checked_at', time() - $midday + $days * DAY_IN_SECONDS );
			$this->assertSame( 'Checked ' . $day . ' at 12:30 pm: 1 problem.', $this->stored()['sentence'] );
		}
	}

	public function test_a_stored_state_that_cannot_be_read_counts_as_no_check(): void {
		foreach ( array( 'broken', array( 'running' => 'x', 'last' => array( 'findings' => 1 ) ) ) as $value ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short on purpose.
			update_option( SeoCheckState::OPTION, $value, false );
			$this->assertSame( 'never', $this->stored()['status'] );
			$this->assertNull( $this->stored()['findings'] );
		}
	}
}
