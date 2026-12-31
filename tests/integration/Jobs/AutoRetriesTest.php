<?php
/**
 * Automatic translations and updates that cannot start: what passes by
 * itself is tried again and loses no post, and what a person has to solve
 * keeps naming the posts until each is in order.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ActionScheduler;
use ActionScheduler_Store;
use RuntimeException;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Runner;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\UnSparRunsTestCase;
use WP_Error;

final class AutoRetriesTest extends UnSparRunsTestCase {

	/**
	 * UnSpar's route a start asks for the price.
	 */
	private const ESTIMATE = '#^/api/v1/translation-jobs/estimate$#';

	/**
	 * The administrator logged in, who turns the settings on.
	 *
	 * @var int
	 */
	private int $me;

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();

		add_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		add_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		delete_option( AutoTranslations::OPTION );
		delete_option( AutoUpdateQueue::OPTION );
		delete_option( AutoTranslations::queue_store()->tries_option() );
		delete_option( ( new AutoUpdateQueue() )->tries_option() );
		delete_option( AutoUpdateProblems::OPTION );
		as_unschedule_all_actions( AutoTranslations::HOOK );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		$this->unspar->set_balance( 25, 0 );

		// WordPress's default category has a German version already, as on a site whose German edition exists.
		$copy = $this->api(
			'POST',
			'/content/term/' . (int) get_option( 'default_category' ) . '/translations',
			array(),
			array(
				'edition' => 'de',
				'method'  => 'copy',
			)
		);
		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		as_unschedule_all_actions( AutoTranslations::HOOK );
		as_unschedule_all_actions( AutoUpdates::HOOK );

		parent::tear_down();
	}

	/**
	 * Set German's automatic translation over the API.
	 *
	 * @param string|null $source Source, null for off.
	 */
	private function translate_new_with( ?string $source ): void {
		$response = $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => $source ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * A published post of two paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function publish( string $title ): int {
		return (int) wp_insert_post(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_author'  => $this->me,
				'post_content' => "<!-- wp:paragraph -->\n<p>Check the pump every morning.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Carry a spare set of batteries.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * UnSpar cannot be reached when a run starts, until `outage_over()`.
	 *
	 * @param string|int $with `timeout`, or an HTTP status.
	 */
	private function outage( string|int $with = 'timeout' ): void {
		$this->unspar->fail( self::ESTIMATE, $with, 1000 );
	}

	/**
	 * UnSpar answers again.
	 */
	private function outage_over(): void {
		$this->unspar->failures = array();
	}

	/**
	 * How often a start asked UnSpar for a price.
	 *
	 * @return int
	 */
	private function asked(): int {
		return count( $this->unspar->requests_to( self::ESTIMATE ) );
	}

	/**
	 * Run the automatic translation into German as its action would, then
	 * work through the run.
	 *
	 * @param bool $retry Whether to take the posts that are tried again.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function translate( bool $retry = false ): ?array {
		return $this->worked( ( new AutoTranslations() )->run( 'unspar', 'de', $retry ) );
	}

	/**
	 * Run the automatic update of German as its action would, then work
	 * through the run.
	 *
	 * @param bool $retry Whether to take the originals that are tried again.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function update( bool $retry = false ): ?array {
		return $this->worked( ( new AutoUpdates() )->run( 'unspar', 'de', $retry ) );
	}

	/**
	 * Work through a run that started.
	 *
	 * @param string|null $job Run ID, null when none started.
	 * @return array<string,mixed>|null
	 */
	private function worked( ?string $job ): ?array {
		if ( null === $job ) {
			return null;
		}

		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return $this->work_unspar( $job );
	}

	/**
	 * Let time pass for the posts that wait for their next try.
	 *
	 * @param int $seconds Seconds.
	 */
	private function pass( int $seconds ): void {
		foreach ( array( AutoTranslations::queue_store(), new AutoUpdateQueue() ) as $queue ) {
			$tries = get_option( $queue->tries_option(), array() );

			foreach ( $tries as $source => $editions ) {
				foreach ( $editions as $edition => $posts ) {
					foreach ( $posts as $post => $entry ) {
						$tries[ $source ][ $edition ][ $post ] = array(
							'since' => $entry['since'] - $seconds,
							'next'  => $entry['next'] - $seconds,
						) + $entry;
					}
				}
			}

			if ( array() !== $tries ) {
				update_option( $queue->tries_option(), $tries, false );
			}
		}
	}

	/**
	 * What the queue of new posts holds for UnSpar and German.
	 *
	 * @return array<int,int|array{queued:int,since:int,tries:int,next:int}>
	 */
	private function queued(): array {
		return AutoTranslations::queue_store()->all()['unspar']['de'] ?? array();
	}

	/**
	 * The pending action that tries posts again.
	 *
	 * @param string $hook Hook.
	 * @return list<int>
	 */
	private function planned_tries( string $hook = AutoTranslations::HOOK ): array {
		return array_values(
			array_map(
				'intval',
				as_get_scheduled_actions(
					array(
						'hook'   => $hook,
						'args'   => array( 'unspar', 'de', 'retry' ),
						'status' => ActionScheduler_Store::STATUS_PENDING,
					),
					'ids'
				)
			)
		);
	}

	/**
	 * The IDs of the automatic runs so far.
	 *
	 * @return list<string>
	 */
	private function automatic_runs(): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE channel = %s ORDER BY job_id', $wpdb->prefix . 'sitechorus_jobs', 'automatic' ) ) );
	}

	/**
	 * The "Needs attention" rows of both automatic features for the admin.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attention(): array {
		return array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $this->me ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_' ) ) );
	}

	/**
	 * The German version of a post, null when it has none.
	 *
	 * @param int $post Original.
	 * @return int|null
	 */
	private function german( int $post ): ?int {
		return ( new Sync() )->member_for( $post, 'de' )?->ref->id;
	}

	/**
	 * Copy a post into German by hand.
	 *
	 * @param int $post Original.
	 */
	private function translate_by_hand( int $post ): void {
		$copy = $this->api(
			'POST',
			'/content/post/' . $post . '/translations',
			array(),
			array(
				'edition' => 'de',
				'method'  => 'copy',
			)
		);
		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
	}

	/**
	 * Change a paragraph of an original.
	 *
	 * @param int    $post Original.
	 * @param string $when What "every morning" becomes.
	 */
	private function change( int $post, string $when ): void {
		$this->write( $post, str_replace( 'every morning', $when, (string) get_post_field( 'post_content', $post ) ) );
	}

	/**
	 * Failures that pass by themselves.
	 *
	 * @return array<string,array{0:string|int}>
	 */
	public static function outages(): array {
		return array(
			'no answer'         => array( 'timeout' ),
			'a server error'    => array( 500 ),
			'unavailable'       => array( 503 ),
			'asks to slow down' => array( 429 ),
		);
	}

	/**
	 * @dataProvider outages
	 *
	 * @param string|int $with How UnSpar fails.
	 */
	public function test_a_post_whose_run_met_an_outage_is_translated_once_when_unspar_is_back( string|int $with ): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage( $with );

		$this->assertNull( $this->translate() );

		$this->assertSame( array( $post ), array_keys( $this->queued() ), 'The post is not lost.' );
		$this->assertSame( 1, $this->asked() );
		$this->assertSame( array(), $this->attention(), 'Most outages are over by the second try.' );
		$tries = $this->planned_tries();
		$this->assertCount( 1, $tries );
		$at = ActionScheduler::store()->fetch_action( (string) $tries[0] )->get_schedule()->get_date()?->getTimestamp() ?? 0;
		$this->assertGreaterThanOrEqual( time() + 290, $at, 'About five minutes later.' );
		$this->assertLessThanOrEqual( time() + 301, $at );

		// Nothing is asked before that, whichever action comes.
		$this->assertNull( $this->translate() );
		$this->assertNull( $this->translate( true ) );
		$this->assertSame( 1, $this->asked() );

		$this->outage_over();
		$this->pass( 301 );
		ActionScheduler::runner()->process_action( $this->planned_tries()[0], 'tests' );

		$runs = $this->automatic_runs();
		$this->assertCount( 1, $runs );
		$run = $this->worked( $runs[0] );
		$this->assertSame( 'done', $run['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertSame( 'new', $run['by']['automatic'] );
		$this->assertIsInt( $this->german( $post ) );
		$this->assertSame( array(), $this->queued() );
		$this->assertSame( array(), $this->attention() );

		// Translated once: nothing is left for another try.
		$this->assertNull( $this->translate( true ) );
		$this->assertNull( $this->translate() );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_the_pauses_grow_and_after_a_day_the_post_is_named_instead(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );

		$pauses = array();

		for ( $try = 2; $try < 60; $try++ ) {
			$waiting = $this->queued()[ $post ] ?? null;

			if ( null === $waiting ) {
				break;
			}

			$pause    = $waiting['next'] - time();
			$pauses[] = (int) round( $pause / 60 );
			$this->pass( $pause );
			$this->assertNull( $this->translate( true ) );

			if ( 2 === $try ) {
				$rows = $this->attention();
				$this->assertCount( 1, $rows );
				$this->assertSame( 'auto_translate_blocked', $rows[0]['kind'] );
				$this->assertSame( '1 new post was not translated into German automatically. UnSpar cannot translate right now. SiteChorus tries again by itself.', $rows[0]['sentence'] );
				$this->assertSame( 'Translate it', $rows[0]['action']['label'] );
				$this->assertNull( $rows[0]['secondary'] );
			}
		}

		$this->assertSame( array_merge( array( 5, 15, 30 ), array_fill( 0, 24, 60 ) ), $pauses, 'The first try after a day is the last.' );
		$this->assertSame( 28, $this->asked(), 'One request per try.' );
		$this->assertSame( array(), $this->queued() );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically. UnSpar could not translate for a day, so SiteChorus stopped trying.', $rows[0]['sentence'] );
		$this->assertSame( 'Translate it', $rows[0]['action']['label'] );
		$this->assertSame( 'POST /jobs/estimate', $rows[0]['action']['api'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['action']['url'] );
		$this->assertNull( $rows[0]['secondary'] );

		$this->outage_over();
		$this->assertNull( $this->translate( true ), 'Nothing tries again by itself after that.' );
	}

	public function test_a_last_try_that_works_leaves_no_row(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );

		$this->outage_over();
		$this->pass( DAY_IN_SECONDS );

		$this->assertSame( 'done', $this->translate( true )['status'] ?? null );
		$this->assertIsInt( $this->german( $post ) );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_new_post_neither_waits_for_the_ones_that_are_tried_again_nor_hurries_them(): void {
		$this->translate_new_with( 'unspar' );
		$first = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$waiting = $this->queued()[ $first ];

		// UnSpar is back, and another post is published before the first one's next try.
		$this->outage_over();
		$second = $this->publish( 'Glucose sensors' );
		$this->assertSame( $waiting, $this->queued()[ $first ] );

		$run = $this->translate();
		$this->assertSame( array( $second ), array_column( $run['items'] ?? array(), 'post' ), 'The new post goes on its own.' );
		$this->assertIsInt( $this->german( $second ) );
		$this->assertSame( array( $first => $waiting ), $this->queued(), 'The first post keeps its time.' );
		$this->assertCount( 1, $this->planned_tries() );

		// More posts published into an outage do not try the first one more often.
		$this->outage();
		$this->publish( 'Test strips' );
		$this->publish( 'Lancets' );
		$this->assertNull( $this->translate() );
		$this->assertSame( $waiting, $this->queued()[ $first ] );
		$this->assertCount( 1, $this->planned_tries(), 'One action for all that are tried again.' );

		$before = $this->asked();
		$this->pass( 301 );
		$this->assertNull( $this->translate( true ) );
		$this->assertSame( $before + 2, $this->asked(), 'Three posts, two requests.' );
	}

	public function test_a_post_unspar_cannot_take_does_not_hold_back_the_other(): void {
		$this->translate_new_with( 'unspar' );
		$broken = $this->publish( 'Broken pump' );
		$fine   = $this->publish( 'Glucose sensors' );
		$refuse = static fn ( mixed $answer, mixed $args, mixed $url ): mixed => str_ends_with( (string) $url, '/translation-jobs/estimate' ) && str_contains( (string) ( $args['body'] ?? '' ), 'Broken pump' )
			? new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
			: $answer;
		add_filter( 'pre_http_request', $refuse, 20, 3 );

		try {
			$this->assertNull( $this->translate(), 'Published together, they are tried together.' );
			$this->pass( 301 );
			$run = $this->translate( true );

			$this->assertCount( 1, $this->automatic_runs() );
			$this->assertSame( array( $fine ), array_column( $run['items'] ?? array(), 'post' ) );
			$this->assertIsInt( $this->german( $fine ) );
			$this->assertSame( array( $broken ), array_keys( $this->queued() ) );
			$this->assertSame( 2, $this->queued()[ $broken ]['tries'] );
		} finally {
			remove_filter( 'pre_http_request', $refuse, 20 );
		}

		$this->pass( 901 );
		$this->assertSame( array( $broken ), array_column( $this->translate( true )['items'] ?? array(), 'post' ) );
		$this->assertIsInt( $this->german( $broken ) );
		$this->assertCount( 2, $this->submissions(), 'Each post is sent once.' );
	}

	public function test_what_someone_settled_while_it_waited_is_not_tried_again(): void {
		$this->translate_new_with( 'unspar' );
		$by_hand = $this->publish( 'Translated by hand' );
		$trashed = $this->publish( 'Trashed' );
		$left    = $this->publish( 'Left in English' );
		$draft   = $this->publish( 'Taken back' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->assertCount( 4, $this->queued() );

		$this->translate_by_hand( $by_hand );
		wp_trash_post( $trashed );
		( new LeftUntranslated() )->set( Actor::user( $this->me ), ObjectRef::post( $left ), 'de', true );
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);
		$version = $this->german( $by_hand );

		$this->outage_over();
		$this->pass( 301 );
		$asked = $this->asked();

		$this->assertNull( $this->translate( true ) );
		$this->assertSame( $asked, $this->asked(), 'UnSpar is not asked for them.' );
		$this->assertSame( array(), $this->queued() );
		$this->assertSame( array(), $this->automatic_runs() );
		$this->assertSame( $version, $this->german( $by_hand ) );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_post_a_person_translates_meanwhile_is_not_sent_twice(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->outage_over();

		// A person starts a run, which has not finished when the next try comes.
		$run = $this->start_unspar( array( $post ) )['job'];
		$this->pass( 301 );
		$this->assertNull( $this->translate( true ) );
		$this->assertSame( array( $post ), array_keys( $this->queued() ), 'Only the end of that run shows whether it is translated.' );

		$this->assertSame( 'done', $this->work_unspar( $run )['status'] );
		$this->assertSame( array(), $this->attention() );
		$this->pass( 301 );
		$this->assertNull( $this->translate( true ) );
		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_a_post_whose_other_run_was_stopped_is_translated_by_the_next_try(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->outage_over();

		$run = $this->start_unspar( array( $post ) )['job'];
		$this->pass( 301 );
		$this->assertNull( $this->translate( true ) );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $run . '/cancel' )->get_status() );
		$this->assertCount( 1, $this->attention(), 'It is still missing.' );

		$this->pass( 301 );
		$this->assertSame( 'done', $this->translate( true )['status'] ?? null );
		$this->assertIsInt( $this->german( $post ) );
		$this->assertCount( 1, $this->submissions(), 'The stopped run had sent nothing.' );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_post_named_after_its_last_try_stays_named_while_another_run_works_on_it(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );

		// Its last try comes while the run of a person has not finished, which is stopped then.
		$this->outage_over();
		$run = $this->start_unspar( array( $post ) )['job'];
		$this->pass( DAY_IN_SECONDS );
		$this->assertNull( $this->translate( true ) );
		$this->assertSame( array(), $this->queued() );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $run . '/cancel' )->get_status() );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['action']['url'] );
		$this->assertStringNotContainsString( 'could not translate for a day', $rows[0]['sentence'], 'It was there again, and another run had the post.' );
	}

	public function test_an_update_whose_other_run_was_stopped_is_made_by_the_next_try(): void {
		[ $first ] = $this->two_kept_current();
		$this->change( $first, 'at dawn' );
		$this->outage();
		$this->assertNull( $this->update() );
		$this->outage_over();

		$run = $this->start_unspar( array( $first ) )['job'];
		$this->pass( 301 );
		$this->assertNull( $this->update( true ) );
		$this->assertSame( array( $first ), array_keys( ( new AutoUpdateQueue() )->all()['unspar']['de'] ?? array() ) );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $run . '/cancel' )->get_status() );
		$this->assertCount( 1, $this->attention() );

		$this->pass( 301 );
		$this->assertSame( 'done', $this->update( true )['status'] ?? null );
		$this->assertSame( 'up_to_date', $this->sync_report( $first )['status'] );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_try_that_breaks_off_loses_nothing(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$stop = static function ( mixed $answer, mixed $args, mixed $url ): mixed {
			if ( str_ends_with( (string) $url, '/translation-jobs/estimate' ) ) {
				throw new RuntimeException( 'The request ends here.' );
			}

			return $answer;
		};
		add_filter( 'pre_http_request', $stop, 20, 3 );

		try {
			$this->translate();
			$this->fail( 'The try should have broken off.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'The request ends here.', $error->getMessage() );
		} finally {
			remove_filter( 'pre_http_request', $stop, 20 );
		}

		$this->assertSame( array( $post ), array_keys( $this->queued() ) );
		$this->assertCount( 1, $this->planned_tries() );

		// Broken off harder, as when the server ends the process, the hourly upkeep gives it its next try.
		as_unschedule_all_actions( AutoTranslations::HOOK );
		AutoTranslations::upkeep();
		$this->assertCount( 1, $this->planned_tries() );
		$this->pass( 301 );
		$this->assertSame( 'done', $this->translate( true )['status'] ?? null );
		$this->assertIsInt( $this->german( $post ) );
	}

	public function test_nothing_stays_queued_past_its_day_whatever_breaks_off(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->outage_over();
		$this->pass( DAY_IN_SECONDS );

		// Broken by another plugin's filter, long before anything is estimated.
		$stop = static function (): never {
			throw new RuntimeException( 'The request ends here.' );
		};
		add_filter( 'sitechorus_sources', $stop );
		as_unschedule_all_actions( AutoTranslations::HOOK );

		try {
			$this->translate( true );
			$this->fail( 'The try should have broken off.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'The request ends here.', $error->getMessage(), 'The action still fails, so its log says why.' );
		} finally {
			remove_filter( 'sitechorus_sources', $stop );
		}

		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->planned_tries() );
		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( 'UnSpar could not translate for a day, so SiteChorus stopped trying.', $rows[0]['sentence'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['action']['url'] );
	}

	public function test_a_post_that_needs_nothing_at_its_last_try_is_not_named(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->pass( DAY_IN_SECONDS );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);

		$this->assertNull( $this->translate( true ) );
		$this->assertSame( array(), $this->queued() );
		$this->assertFalse( get_option( AutoUpdateProblems::OPTION ) );
	}

	public function test_a_cap_message_ends_with_its_month(): void {
		$this->translate_new_with( 'unspar' );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'monthly_cap' => 0 ) );
		$post = $this->publish( 'Insulin pumps' );
		$this->assertNull( $this->translate() );
		$this->assertSame( 'Change the cap', $this->attention()[0]['action']['label'] ?? null );

		// Blocked in the last second of the month before.
		$stored = get_option( AutoUpdateProblems::OPTION );
		foreach ( $stored as $key => $problem ) {
			$stored[ $key ]['at'] = (int) strtotime( gmdate( 'Y-m-01 00:00:00' ) . ' UTC' ) - 1;
		}
		update_option( AutoUpdateProblems::OPTION, $stored, false );

		$rows = $this->attention();
		$this->assertCount( 1, $rows, 'The post is still missing.' );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[0]['sentence'] );
		$this->assertSame( 'Translate it', $rows[0]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[0]['action']['url'] );
		$this->assertNull( $rows[0]['secondary'] );
	}

	public function test_more_posts_than_one_run_takes_all_stay_named_and_all_get_their_run(): void {
		$posts = array();

		for ( $number = 1; $number <= 501; $number++ ) {
			$posts[] = (int) wp_insert_post(
				array(
					'post_title'   => 'Note ' . $number,
					'post_content' => 'Check the pump.',
					'post_status'  => 'publish',
					'post_author'  => $this->me,
				)
			);
		}

		$this->translate_new_with( 'unspar' );
		( new AutoUpdateProblems() )->translation_blocked( 'unspar', 'de', $posts, AutoUpdateProblems::CAUSE_EARLIER, '' );

		$rows = $this->attention();
		$this->assertSame( '501 new posts were not translated into German automatically.', $rows[0]['sentence'] );
		$this->assertSame( 'Translate the first 500', $rows[0]['action']['label'] );
		$this->assertSame( 500, substr_count( $rows[0]['action']['url'], 'post%3A' ) );
		$this->assertStringNotContainsString( 'post%3A' . $posts[500], $rows[0]['action']['url'] );

		// Once those are translated, the row offers the last one.
		( new AutoUpdateProblems() )->settle( AutoUpdateProblems::TRANSLATIONS, null, 'de', array_slice( $posts, 0, 500 ) );
		$rows = $this->attention();
		$this->assertSame( 'Translate it', $rows[0]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $posts[500], $rows[0]['action']['url'] );

		// An automatic update of as many starts with what one run takes, and the last one comes a minute later.
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) )->get_status() );
		( new AutoUpdates() )->queue( 'unspar', 'de', $posts );
		$run = ( new AutoUpdates() )->run( 'unspar', 'de' );
		$this->assertIsString( $run );
		as_unschedule_all_actions( Runner::HOOK, array( $run ), 'sitechorus' );
		$this->assertSame( array( $posts[500] ), array_keys( ( new AutoUpdateQueue() )->all()['unspar']['de'] ?? array() ) );
		$this->assertSame( array(), array_values( array_filter( $this->attention(), static fn ( array $row ): bool => 'auto_update_blocked' === $row['kind'] ) ) );
	}

	public function test_turning_the_setting_off_drops_what_waits(): void {
		$this->translate_new_with( 'unspar' );
		$this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->pass( 301 );
		$this->assertCount( 1, $this->attention() );

		$this->translate_new_with( null );

		$this->assertSame( array(), AutoTranslations::queue_store()->all() );
		$this->assertCount( 0, $this->planned_tries() );
		$this->assertSame( array(), $this->attention() );
		$this->outage_over();
		$this->assertNull( $this->translate( true ) );
	}

	public function test_another_source_takes_over_what_waits(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );

		// The person does not want to wait for UnSpar.
		$this->translate_new_with( 'wordpress-ai' );

		$this->assertSame( array(), $this->queued() );
		$this->assertCount( 0, $this->planned_tries() );
		$this->assertSame( array( $post ), array_keys( AutoTranslations::queue_store()->all()['wordpress-ai']['de'] ?? array() ) );

		$job = ( new AutoTranslations() )->run( 'wordpress-ai', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$this->assertSame( 'done', $this->work_unattended( $job )['status'] );
		$this->assertIsInt( $this->german( $post ) );
		$this->assertCount( 0, $this->submissions(), 'UnSpar gets nothing any more.' );
	}

	public function test_a_later_run_clears_only_the_posts_it_covered(): void {
		$this->translate_new_with( 'unspar' );
		$this->unspar->set_balance( 0, 0 );
		$first  = $this->publish( 'Insulin pumps' );
		$second = $this->publish( 'Glucose sensors' );
		$third  = $this->publish( 'Test strips' );
		$fourth = $this->publish( 'Lancets' );

		$this->assertNull( $this->translate() );
		$this->assertSame( array(), $this->queued(), 'What a person has to solve is not tried again.' );
		$this->assertCount( 0, $this->planned_tries() );
		$this->assertSame( 'Buy credits', $this->attention()[0]['action']['label'] ?? null );

		// Credits are there again, and the next new post is translated.
		$this->unspar->set_balance( 25, 0 );
		$later = $this->publish( 'Pen needles' );
		$run   = $this->translate();
		$this->assertSame( array( $later ), array_column( $run['items'] ?? array(), 'post' ) );

		$rows = $this->attention();
		$this->assertCount( 1, $rows, 'The four posts are still missing.' );
		$this->assertSame( 'auto_translate_blocked', $rows[0]['kind'] );
		$this->assertSame( '4 new posts were not translated into German automatically.', $rows[0]['sentence'], 'Missing credits are no longer the reason.' );
		$this->assertSame( 'Translate them', $rows[0]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $first . '%2Cpost%3A' . $second . '%2Cpost%3A' . $third . '%2Cpost%3A' . $fourth, $rows[0]['action']['url'] );
		$this->assertNull( $rows[0]['secondary'] );

		// The row names only what is still untranslated.
		$this->translate_by_hand( $second );
		wp_trash_post( $third );
		( new LeftUntranslated() )->set( Actor::user( $this->me ), ObjectRef::post( $fourth ), 'de', true );
		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[0]['sentence'] );
		$this->assertStringContainsString( 'objects=post%3A' . $first, $rows[0]['action']['url'] );
		$this->assertStringNotContainsString( 'post%3A' . $second, $rows[0]['action']['url'] );

		// Months later it is still missing, and still named.
		$stored = get_option( AutoUpdateProblems::OPTION );
		foreach ( $stored as $key => $problem ) {
			$stored[ $key ]['at'] = time() - 90 * DAY_IN_SECONDS;
		}
		update_option( AutoUpdateProblems::OPTION, $stored, false );
		AutoUpdates::upkeep();
		$this->assertCount( 1, $this->attention() );

		// "Translate it" settles the last one, and the upkeep forgets them all.
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( array( $first ) )['job'] )['status'] );
		$this->assertSame( array(), $this->attention() );
		AutoUpdates::upkeep();
		$this->assertFalse( get_option( AutoUpdateProblems::OPTION ) );
		wp_trash_post( (int) $this->german( $second ) );
		$this->assertSame( array(), $this->attention(), 'A translation someone removes later is not missing by accident.' );
	}

	public function test_what_the_release_before_stored_is_taken_over(): void {
		$this->translate_new_with( 'unspar' );
		$dropped = $this->publish( 'Insulin pumps' );
		$queued  = $this->publish( 'Glucose sensors' );

		// It dropped a post at an outage, hid the row after seven days, and left another post queued with its time alone.
		update_option(
			AutoUpdateProblems::OPTION,
			array(
				'auto_translate_blocked:unspar:de' => array(
					'kind'     => 'auto_translate_blocked',
					'cause'    => 'other',
					'source'   => 'unspar',
					'edition'  => 'de',
					'posts'    => array( $dropped ),
					'sentence' => 'UnSpar did not answer.',
					'details'  => array(),
					'at'       => time() - 10 * DAY_IN_SECONDS,
				),
			),
			false
		);
		update_option( AutoTranslations::OPTION, array( 'unspar' => array( 'de' => array( $queued => time() - 600 ) ) ), false );

		$this->assertSame( array( '1 new post was not translated into German automatically. UnSpar did not answer.' ), array_column( $this->attention(), 'sentence' ) );

		$this->assertSame( array( $queued ), array_column( $this->translate()['items'] ?? array(), 'post' ) );
		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( 'objects=post%3A' . $dropped, $rows[0]['action']['url'] );
	}

	public function test_a_person_who_may_no_longer_start_runs_leaves_the_waiting_posts_named(): void {
		$lena = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$this->login_with_application_password( $lena );
		$this->translate_new_with( 'unspar' );
		$this->login_with_application_password( $this->me );
		$post = $this->publish( 'Insulin pumps' );
		$this->outage();
		$this->assertNull( $this->translate() );
		$this->outage_over();

		get_userdata( $lena )->add_cap( 'sitechorus_translate', false );
		$this->pass( 301 );
		$asked = $this->asked();
		$this->assertNull( $this->translate( true ) );

		$this->assertSame( $asked, $this->asked() );
		$this->assertNull( ( new EditionRegistry() )->get( 'de' )->auto_translate_new, 'The setting turned itself off.' );
		$this->assertSame( array(), $this->queued() );
		$rows = $this->attention();
		$this->assertSame( array( 'auto_translate_stopped', 'auto_translate_blocked' ), array_column( $rows, 'kind' ) );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[1]['sentence'] );
		$this->assertStringContainsString( 'objects=post%3A' . $post, $rows[1]['action']['url'] );

		// Turned on again by someone who may, the stop goes and the post stays named.
		$this->translate_new_with( 'unspar' );
		$this->assertSame( array( 'auto_translate_blocked' ), array_column( $this->attention(), 'kind' ) );
	}

	/**
	 * Let the request of a run stay at UnSpar without progress for a day,
	 * and work through the run.
	 *
	 * @param string|null $job Run ID.
	 * @return array<string,mixed>
	 */
	private function no_answer_for_a_day( ?string $job ): array {
		$this->assertIsString( $job, 'The run started.' );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $job );
		$this->let_requests_age( $job, DAY_IN_SECONDS + 60 );
		$run = $this->work_unspar( $job );
		$this->unspar->script( array( 'stall' => false ) );

		$this->assertSame( 'failed', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'no_answer', $run['items'][0]['error']['details']['reason'] ?? null );
		$this->assertSame( 'no', $run['items'][0]['error']['details']['charged'] ?? null, 'UnSpar charges nothing for a job it was stopped at.' );

		return $run;
	}

	public function test_an_automatic_run_unspar_did_not_answer_is_repeated_once(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );

		$run = $this->no_answer_for_a_day( ( new AutoTranslations() )->run( 'unspar', 'de' ) );
		$this->assertSame( 0, $run['spent'] );
		$this->assertSame( array( $post ), array_keys( $this->queued() ), 'It is tried once more by itself.' );

		$this->assertSame( 'done', $this->translate()['status'] ?? null );
		$this->assertIsInt( $this->german( $post ) );
		$this->assertCount( 2, $this->automatic_runs() );
	}

	public function test_a_second_run_unspar_did_not_answer_is_left_to_a_person(): void {
		$this->translate_new_with( 'unspar' );
		$post = $this->publish( 'Insulin pumps' );

		$this->no_answer_for_a_day( ( new AutoTranslations() )->run( 'unspar', 'de' ) );
		$this->no_answer_for_a_day( ( new AutoTranslations() )->run( 'unspar', 'de' ) );

		$this->assertSame( array(), $this->queued() );
		$this->assertNull( $this->german( $post ) );
	}

	/**
	 * Change what UnSpar's answers about a job say.
	 *
	 * @param callable $change Gets and returns the job as UnSpar answers it.
	 * @return callable The filter, to take it off again.
	 */
	private function changes_the_answers( callable $change ): callable {
		$filter = static function ( mixed $answer, mixed $args, mixed $url ) use ( $change ): mixed {
			$body = is_array( $answer ) && 1 === preg_match( '#/translation-jobs/job_[^/]+(/cancel)?$#', (string) $url ) ? json_decode( (string) $answer['body'], true ) : null;

			if ( is_array( $body['data'] ?? null ) ) {
				$body['data']   = $change( $body['data'] );
				$answer['body'] = (string) wp_json_encode( $body );
			}

			return $answer;
		};
		add_filter( 'pre_http_request', $filter, 20, 3 );

		return $filter;
	}

	/**
	 * UnSpar settles every finished job without handing back a batch.
	 *
	 * @return callable The filter, to take it off again.
	 */
	private function loses_the_results(): callable {
		return $this->changes_the_answers( static fn ( array $job ): array => true === $job['credits']['settled'] ? array( 'batches' => array() ) + $job : $job );
	}

	/**
	 * A settled job whose first part is missing from the answer, and
	 * charged, while every other part ended as an error.
	 *
	 * @param array<string,mixed> $job  Job as UnSpar answers it.
	 * @param string              $code Error of the other parts.
	 * @return array<string,mixed>
	 */
	private static function with_only_the_free_parts( array $job, string $code ): array {
		if ( true !== $job['credits']['settled'] ) {
			return $job;
		}

		$job['credits']['charged']     = 1;
		$job['batches'][0]['segments'] = array_map(
			static fn ( array $part ): array => array(
				'key'    => $part['key'],
				'hash'   => $part['hash'],
				'status' => 'error',
				'error'  => array(
					'code'    => $code,
					'message' => 'Nothing was translated.',
				),
			),
			array_slice( $job['batches'][0]['segments'], 1 )
		);

		return $job;
	}

	/**
	 * Let time pass for the requests of a run.
	 *
	 * @param string $job     Run ID.
	 * @param int    $seconds Seconds.
	 */
	private function let_requests_age( string $job, int $seconds ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = DATE_SUB( created_at, INTERVAL %d SECOND ), submitted_at = DATE_SUB( submitted_at, INTERVAL %d SECOND ), last_progress_at = DATE_SUB( last_progress_at, INTERVAL %d SECOND ) WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', $seconds, $seconds, $seconds, $job ) );
	}

	/**
	 * Start the automatic translation into German, and send its request to
	 * an UnSpar that does not get to it.
	 *
	 * @return string Run ID.
	 */
	private function sent_and_not_begun(): string {
		$job = ( new AutoTranslations() )->run( 'unspar', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $job );

		return $job;
	}

	/**
	 * A run that ended with an unclear charge: nothing of it is sent again
	 * by itself.
	 *
	 * @param array<string,mixed>|null $run Run.
	 */
	private function assert_ended_unclear( ?array $run ): void {
		$this->assertSame( 'failed', $run['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertSame( 'unclear', $run['items'][0]['error']['details']['charged'] ?? null );
		$this->assertGreaterThan( 0, $run['spent'] );
		$this->assertSame( array(), $this->queued() );
		$this->assertNull( $this->translate() );
		$this->assertNull( $this->translate( true ) );
		$this->assertCount( 1, $this->submissions() );
	}

	public function test_an_answer_that_misses_a_paid_part_is_never_taken_for_an_outage(): void {
		$this->translate_new_with( 'unspar' );
		$this->publish( 'Insulin pumps' );
		$filter = $this->changes_the_answers( static fn ( array $job ): array => self::with_only_the_free_parts( $job, 'provider_unavailable' ) );

		try {
			$this->assert_ended_unclear( $this->translate() );
		} finally {
			remove_filter( 'pre_http_request', $filter, 20 );
		}
	}

	public function test_a_stopped_request_whose_answer_misses_a_paid_part_is_not_repeated(): void {
		$this->translate_new_with( 'unspar' );
		$this->publish( 'Insulin pumps' );
		$job = $this->sent_and_not_begun();
		$this->let_requests_age( $job, DAY_IN_SECONDS + 60 );
		$filter = $this->changes_the_answers( static fn ( array $job ): array => self::with_only_the_free_parts( $job, 'cancelled' ) );

		try {
			$this->assert_ended_unclear( $this->work_unspar( $job ) );
		} finally {
			remove_filter( 'pre_http_request', $filter, 20 );
		}
	}

	public function test_a_part_missing_from_a_finished_answer_is_reported_and_the_others_are_used(): void {
		$post   = $this->publish( 'Insulin pumps' );
		$lost   = $this->key_of( $post, 'Carry a spare set' );
		$filter = $this->changes_the_answers(
			static function ( array $job ) use ( $lost ): array {
				foreach ( $job['batches'] as $index => $batch ) {
					$job['batches'][ $index ]['segments'] = array_values( array_filter( $batch['segments'], static fn ( array $part ): bool => $lost !== $part['key'] ) );
				}

				return $job;
			}
		);

		try {
			$run = $this->work_unspar( $this->start_unspar( array( $post ) )['job'] );
		} finally {
			remove_filter( 'pre_http_request', $filter, 20 );
		}

		$this->assertSame( 'failed', $run['status'], (string) wp_json_encode( $run ) );
		$this->assertSame( array( $lost ), $run['items'][0]['error']['details']['parts'] ?? null );
		$content = (string) get_post_field( 'post_content', (int) $this->german( $post ) );
		$this->assertStringContainsString( '[German] Check the pump every morning.', $content );
		$this->assertStringNotContainsString( '[German] Carry a spare set', $content );
	}

	public function test_a_request_unspar_neither_answers_nor_stops_for_ends_after_another_day(): void {
		$this->translate_new_with( 'unspar' );
		$this->publish( 'Insulin pumps' );
		$job = $this->sent_and_not_begun();
		$this->unspar->fail( '#/translation-jobs/job_#', 'timeout', 1000 );

		$this->let_requests_age( $job, DAY_IN_SECONDS + 60 );
		$this->poll_now( $job );
		$this->assertSame( 'timeout', $this->requests_of( $job )[0]['stop'] );

		// UnSpar still has most of a day to answer or to stop it.
		$this->let_requests_age( $job, DAY_IN_SECONDS - 60 );
		$this->poll_now( $job );
		$this->assertSame( 'running', $this->job( $job )['status'] );
		$this->assertSame( 'submitted', $this->requests_of( $job )[0]['status'] );

		$this->let_requests_age( $job, 120 );
		$run = $this->work_unspar( $job );
		$this->assertSame( 'UnSpar did not finish these items within a day. Retry failed items.', $run['items'][0]['note'] ?? null );
		$this->assertSame( 'failed', $this->requests_of( $job )[0]['status'] );
		$this->assertSame( (int) $this->requests_of( $job )[0]['reserved'], $run['spent'], 'What it may have cost stays counted.' );
		$this->assertSame( $run['reserved'] - $run['spent'], $run['released'], 'Nothing stays reserved.' );
		$this->assert_ended_unclear( $run );
	}

	public function test_a_stopped_request_that_never_settles_ends_after_a_day(): void {
		$this->translate_new_with( 'unspar' );
		$this->publish( 'Insulin pumps' );
		$job    = $this->sent_and_not_begun();
		$as_was = null;
		$filter = $this->changes_the_answers(
			static function ( array $job ) use ( &$as_was ): array {
				$as_was ??= $job;

				return $as_was;
			}
		);

		try {
			$this->poll_now( $job );
			$this->let_requests_age( $job, DAY_IN_SECONDS + 60 );
			$this->poll_now( $job );
			$this->assertSame( 'running', $this->job( $job )['status'] );
			$this->let_requests_age( $job, DAY_IN_SECONDS + 60 );
			$this->assert_ended_unclear( $this->work_unspar( $job ) );
		} finally {
			remove_filter( 'pre_http_request', $filter, 20 );
		}
	}

	public function test_a_run_a_person_stopped_ends_although_unspar_never_answers(): void {
		$job = $this->start_unspar( array( $this->publish( 'Insulin pumps' ) ) )['job'];
		$this->unspar->script( array( 'stall' => true ) );
		$this->action( $job );
		$this->unspar->fail( '#/translation-jobs/job_#', 'timeout', 1000 );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $job . '/cancel' )->get_status() );
		$this->poll_now( $job );
		$this->let_requests_age( $job, DAY_IN_SECONDS - 60 );
		$this->poll_now( $job );
		$this->assertSame( 'running', $this->job( $job )['status'] );

		$this->let_requests_age( $job, 120 );
		$run = $this->work_unspar( $job );
		$this->assertSame( 'cancelled', $run['status'], (string) wp_json_encode( $run ) );
		$this->assertSame( 'unclear', $run['items'][0]['error']['details']['charged'] ?? null );
		$this->assertSame( (int) $this->requests_of( $job )[0]['reserved'], $run['spent'] );
	}

	public function test_a_post_whose_result_is_missing_is_repeated_only_when_unspar_charged_nothing(): void {
		$this->translate_new_with( 'unspar' );
		$paid = $this->publish( 'Insulin pumps' );
		$lose = $this->loses_the_results();

		try {
			$run = $this->translate();
			$this->assertSame( 'failed', $run['status'] ?? null, (string) wp_json_encode( $run ) );
			$this->assertGreaterThan( 0, $run['spent'] );
			$this->assertSame( 'no_answer', $run['items'][0]['error']['details']['reason'] ?? null );
			$this->assertSame( 'unclear', $run['items'][0]['error']['details']['charged'] ?? null );
			$this->assertSame( array(), $this->queued(), 'Never sent again by itself.' );

			$this->unspar->waive_charges();
			$free = $this->publish( 'Glucose sensors' );
			$run  = $this->translate();
			$this->assertSame( 0, $run['spent'] ?? null, (string) wp_json_encode( $run ) );
			$this->assertSame( 'no', $run['items'][0]['error']['details']['charged'] ?? null );
			$this->assertSame( array( $free ), array_keys( $this->queued() ) );
		} finally {
			remove_filter( 'pre_http_request', $lose, 20 );
		}

		$this->assertSame( array( $free ), array_column( $this->translate()['items'] ?? array(), 'post' ) );
		$this->assertNull( $this->german( $paid ) );
	}

	public function test_a_run_a_person_started_is_never_repeated_by_itself(): void {
		$post = $this->publish( 'Insulin pumps' );
		$this->translate_new_with( 'unspar' );

		$this->no_answer_for_a_day( $this->start_unspar( array( $post ) )['job'] );

		$this->assertSame( array(), $this->queued() );
	}

	/**
	 * Two posts translated into German with UnSpar, with its automatic
	 * updates on.
	 *
	 * @return array{0:int,1:int}
	 */
	private function two_kept_current(): array {
		$posts = array( $this->publish( 'Insulin pumps' ), $this->publish( 'Glucose sensors' ) );
		$this->assertSame( 'done', $this->work_unspar( $this->start_unspar( $posts )['job'] )['status'] );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) )->get_status() );
		$this->unspar->set_balance( 25, 0 );
		$this->unspar->requests = array();

		return $posts;
	}

	public function test_an_update_that_met_an_outage_is_tried_again(): void {
		[ $first, $second ] = $this->two_kept_current();
		$this->change( $first, 'at dawn' );
		$this->change( $second, 'at noon' );
		$this->outage();

		$this->assertNull( $this->update() );
		$this->assertSame( array( $first, $second ), array_keys( ( new AutoUpdateQueue() )->all()['unspar']['de'] ?? array() ) );
		$this->assertCount( 1, $this->planned_tries( AutoUpdates::HOOK ) );
		$this->assertTrue( $this->data( $this->api( 'GET', '/content/post/' . $first ) )['members']['de']['auto_update_queued'], 'The editor still says that it updates by itself.' );
		$this->assertSame( array(), $this->attention() );

		// A person says meanwhile that the second one needs no update.
		$this->assertSame( 200, $this->api( 'POST', '/content/post/' . $second . '/mark-up-to-date', array(), array( 'edition' => 'de' ) )->get_status() );
		$this->pass( 301 );
		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 post in German was not updated automatically. UnSpar cannot translate right now. SiteChorus tries again by itself.', $rows[0]['sentence'] );
		$this->assertSame( 'Update it', $rows[0]['action']['label'] );

		$this->outage_over();
		$run = $this->update( true );
		$this->assertCount( 1, $this->automatic_runs() );
		$this->assertSame( array( $first ), array_column( $run['items'] ?? array(), 'post' ), 'Only the first one still has to be updated.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $first )['status'] );
		$this->assertCount( 1, $this->submissions() );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_an_update_that_has_no_translation_any_more_leaves_the_queue_and_the_others_go_on(): void {
		[ $moved, $kept ] = $this->two_kept_current();
		$this->change( $moved, 'at dawn' );
		$this->change( $kept, 'at noon' );
		$this->outage();
		$this->assertNull( $this->update() );
		$this->outage_over();

		// Someone unlinks the pages while they wait, and says that the first one is a German page itself.
		$german = (int) $this->german( $moved );
		( new TranslationGroups() )->unlink( Actor::user( $this->me ), ObjectRef::post( $german ) );
		( new EditionAssignments() )->set( ( new ContentObjects() )->get( ObjectRef::post( $moved ) ), ( new EditionRegistry() )->get( 'de' ) );

		$this->pass( 301 );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		$run = $this->update( true );
		$this->assertSame( array( $kept ), array_column( $run['items'] ?? array(), 'post' ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $kept )['status'] );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
		$this->assertCount( 0, $this->planned_tries( AutoUpdates::HOOK ) );
		$this->assertSame( array(), $this->attention() );
	}

	public function test_a_later_update_clears_only_the_posts_it_covered(): void {
		[ $first, $second ] = $this->two_kept_current();
		$this->unspar->set_balance( 0, 0 );
		$this->change( $first, 'at dawn' );
		$this->assertNull( $this->update() );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
		$this->assertSame( 'Buy credits', $this->attention()[0]['action']['label'] ?? null );

		$this->unspar->set_balance( 25, 0 );
		$this->change( $second, 'at noon' );
		$this->assertSame( array( $second ), array_column( $this->update()['items'] ?? array(), 'post' ) );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'auto_update_blocked', $rows[0]['kind'] );
		$this->assertSame( '1 post in German was not updated automatically.', $rows[0]['sentence'] );
		$this->assertSame( 'Update it', $rows[0]['action']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $first, $rows[0]['action']['url'] );
		$this->assertNull( $rows[0]['secondary'] );

		$this->assertSame( 200, $this->api( 'POST', '/content/post/' . $first . '/mark-up-to-date', array(), array( 'edition' => 'de' ) )->get_status() );
		$this->assertSame( array(), $this->attention(), 'It needs no update any more.' );
	}

	public function test_an_automatic_update_unspar_did_not_answer_is_repeated_once(): void {
		[ $first ] = $this->two_kept_current();
		$this->change( $first, 'at dawn' );

		$this->no_answer_for_a_day( ( new AutoUpdates() )->run( 'unspar', 'de' ) );
		$this->assertSame( array( $first ), array_keys( ( new AutoUpdateQueue() )->all()['unspar']['de'] ?? array() ) );

		$this->no_answer_for_a_day( ( new AutoUpdates() )->run( 'unspar', 'de' ) );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
	}
}
