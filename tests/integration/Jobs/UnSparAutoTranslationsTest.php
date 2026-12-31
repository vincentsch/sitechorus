<?php
/**
 * The proof of automatic translation with the fake UnSpar: a German post
 * published with a new tag is translated into a hidden language by one run
 * a few minutes later, priced at UnSpar and reserved against the cap; and
 * what happens when the cap, the credits or the connection stop it.
 *
 * The test site's main language is English and its other language German,
 * so the proof reads "into German" where the project's scenario says "into
 * English": the main language is where new posts are written.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ActionScheduler;
use ActionScheduler_Store;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\Runner;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TermParts;
use SiteChorus\Tests\Support\HttpRecorder;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class UnSparAutoTranslationsTest extends UnSparRunsTestCase {

	/**
	 * The administrator logged in, named Lena Hartmann.
	 *
	 * @var int
	 */
	private int $me;

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();

		add_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		delete_option( AutoTranslations::OPTION );
		delete_option( AutoUpdateProblems::OPTION );
		as_unschedule_all_actions( AutoTranslations::HOOK );
		wp_update_user(
			array(
				'ID'           => $this->me,
				'display_name' => 'Lena Hartmann',
			)
		);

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
		as_unschedule_all_actions( AutoTranslations::HOOK );

		parent::tear_down();
	}

	/**
	 * A published post of two paragraphs, with tags.
	 *
	 * @param string    $title Title.
	 * @param list<int> $tags  Tag IDs.
	 * @return int
	 */
	private function publish( string $title, array $tags = array() ): int {
		return (int) wp_insert_post(
			array(
				'post_title'    => $title,
				'post_status'   => 'publish',
				'post_author'   => $this->me,
				'post_date'     => '2026-11-21 07:15:00',
				'post_date_gmt' => '2026-11-21 06:15:00',
				'post_content'  => "<!-- wp:paragraph -->\n<p>Check the pump every morning.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Carry a spare set of batteries.</p>\n<!-- /wp:paragraph -->",
				'tags_input'    => $tags,
			)
		);
	}

	/**
	 * Run the pair's one waiting action as Action Scheduler does, then work
	 * through the run it started without a logged-in user, every poll due at
	 * once.
	 *
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function run_due_action(): ?array {
		$pending = as_get_scheduled_actions(
			array(
				'hook'   => AutoTranslations::HOOK,
				'args'   => array( 'unspar', 'de' ),
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $pending, 'One action for the source and language.' );

		global $wpdb;
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'sitechorus_jobs' ) );
		ActionScheduler::runner()->process_action( (int) reset( $pending ), 'tests' );
		$jobs = $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE channel = %s ORDER BY job_id', $wpdb->prefix . 'sitechorus_jobs', 'automatic' ) );

		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'sitechorus_jobs' ) ) === $before ) {
			return null;
		}

		$job = (string) end( $jobs );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		$actions = 60;

		while ( $actions-- > 0 && in_array( $this->job( $job )['status'], array( 'queued', 'running' ), true ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_poll_at = NULL WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', $job ) );
			$this->clear_retry_waits( $job );
			$user = get_current_user_id();
			wp_set_current_user( 0 );

			try {
				Runner::run_scheduled( $job );
			} finally {
				wp_set_current_user( $user );
			}
		}

		return $this->job( $job );
	}

	/**
	 * Rows of automatic translations on "Needs attention".
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attention(): array {
		return array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $this->me ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'auto_translate' ) ) );
	}

	/**
	 * The activity messages of an action, newest first.
	 *
	 * @param string $action Action.
	 * @return list<string>
	 */
	private function activity( string $action ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT message FROM %i WHERE action = %s ORDER BY id DESC', $wpdb->prefix . 'sitechorus_activity', $action ) ) );
	}

	public function test_the_proof_a_published_post_with_a_new_tag_is_translated_by_one_run_a_few_minutes_later(): void {
		// A hidden German, translated with UnSpar automatically; a cap that the run fits in.
		( new EditionService() )->hide( Actor::system(), 'de' );
		$this->unspar->set_balance( 25, 0 );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'monthly_cap' => 20 ) )->get_status() );
		$turned = $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'unspar' ) ) );
		$this->assertSame( 'New pages and posts in English are translated into German with UnSpar a few minutes after they are published.', $turned['edition']['auto_translate_new']['sentence'] );

		$tag = self::factory()->tag->create( array( 'name' => 'Insulin' ) );
		HttpRecorder::reset();
		$this->unspar->requests = array();

		$post = $this->publish( 'Insulin pumps', array( $tag ) );

		$this->assertSame( array(), HttpRecorder::urls(), 'Publishing makes no outside request.' );
		$this->assertSame( array(), $this->unspar->requests, 'UnSpar heard nothing yet.' );

		$run = $this->run_due_action();

		$this->assertNotNull( $run );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'automatic', $run['by']['channel'] );
		$this->assertSame( 'new', $run['by']['automatic'] );
		$this->assertSame( $this->me, $run['by']['user'] );
		$this->assertSame( 'Automatic translation of 1 new post and 1 tag into German with UnSpar', $run['title'] );
		$this->assertNotEmpty( $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'Priced at UnSpar.' );
		$this->assertCount( 1, $this->submissions(), 'One UnSpar job.' );
		$this->assertGreaterThan( 0, $run['reserved'], 'Reserved against the cap.' );
		$this->assertLessThanOrEqual( 20, $run['reserved'] );

		// The tag first, then the post.
		$this->assertSame( array( 'term:' . $tag, 'post:' . $post ), array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $run['items'] ) );
		$german_tag = ( new TermParts() )->member_for( $tag, 'de' )?->ref->id;
		$target     = ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->assertIsInt( $german_tag );
		$this->assertIsInt( $target );
		$this->assertSame( 'publish', get_post_status( $target ), 'Published like its original.' );
		$this->assertSame( '2026-11-21 07:15:00', get_post_field( 'post_date', $target ), 'With the original\'s date.' );
		$this->assertSame( (string) $this->me, (string) get_post_field( 'post_author', $target ), 'And author.' );
		$this->assertSame( array( $german_tag ), wp_get_post_tags( $target, array( 'fields' => 'ids' ) ), 'Carrying the German tag.' );
		$this->assertSame( 'machine:unspar', get_post_meta( $target, GroupMeta::ORIGIN, true ) );

		$lines = $this->activity( 'run_finished' );
		$this->assertCount( 1, $lines, 'One finished line.' );
		$this->assertMatchesRegularExpression( '/^UnSpar translated 1 new post and 1 tag into German\. [\d,]+ words, \d+ credits?\.$/', $lines[0] );

		// Nothing is left for a second run.
		$this->assertSame( array(), AutoTranslations::queue_store()->all() );
	}

	public function test_a_reached_cap_starts_nothing_and_offers_to_change_it(): void {
		$this->unspar->set_balance( 25, 0 );
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'unspar' ) );
		$this->api( 'PATCH', '/sources/unspar', array(), array( 'monthly_cap' => 0 ) );
		$first  = $this->publish( 'Insulin pumps' );
		$second = $this->publish( 'Glucose sensors' );
		$before = count( $this->submissions() );

		$this->assertNull( ( new AutoTranslations() )->run( 'unspar', 'de' ) );
		$this->assertCount( $before, $this->submissions(), 'Nothing was sent to UnSpar.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'auto_translate_blocked', $rows[0]['kind'] );
		$this->assertSame( '2 new posts were not translated into German automatically. The run would have gone over the monthly cap of 0 credits for UnSpar.', $rows[0]['sentence'] );
		$this->assertSame( 'Change the cap', $rows[0]['action']['label'] );
		$this->assertSame( 'PATCH /sources/unspar', $rows[0]['action']['api'] );
		$this->assertSame( 'Translate them', $rows[0]['secondary']['label'] );
		$this->assertStringContainsString( 'objects=post%3A' . $first . '%2Cpost%3A' . $second, $rows[0]['secondary']['url'] );
		$this->assertNull( ( new Sync() )->member_for( $first, 'de' ), 'They stay missing.' );
	}

	public function test_missing_credits_start_nothing_and_ask_to_buy_credits(): void {
		// UnSpar names personal teams "<name>'s Team"; the sentence names it on its own.
		$this->unspar->state['team']['name'] = "Vincent's Team";
		$connection                          = new Connection();
		$connection->store_facts( array( 'team' => "Vincent's Team" ) + (array) $connection->facts() );
		$this->unspar->set_balance( 0, 0 );
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'unspar' ) );
		$this->publish( 'Insulin pumps' );
		$before = count( $this->submissions() );

		$this->assertNull( ( new AutoTranslations() )->run( 'unspar', 'de' ) );
		$this->assertCount( $before, $this->submissions(), 'Nothing was sent to UnSpar.' );
		$this->assertNotEmpty( $this->unspar->requests_to( '#^/api/v1/translation-jobs/estimate$#' ), 'The estimate was still asked for.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertMatchesRegularExpression( '/^1 new post was not translated into German automatically\. Vincent\'s Team needs \d+ more UnSpar credits?\.$/', $rows[0]['sentence'] );
		$this->assertSame( 'Buy credits', $rows[0]['action']['label'] );
		$this->assertNull( $rows[0]['action']['api'] );
		$this->assertStringStartsWith( 'https://app.unspar.com/credits/purchase', $rows[0]['action']['url'] );
		$this->assertSame( 'Translate it', $rows[0]['secondary']['label'], 'One new post is "it".' );
	}

	public function test_unspar_not_connected_starts_nothing_and_asks_to_connect_again(): void {
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'unspar' ) );
		$this->publish( 'Insulin pumps' );
		delete_option( Connection::OPTION );
		$this->unspar->requests = array();

		$this->assertNull( ( new AutoTranslations() )->run( 'unspar', 'de' ) );
		$this->assertSame( array(), $this->unspar->requests, 'Nothing is sent without a connection.' );

		$rows = $this->attention();
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically. UnSpar is not connected.', $rows[0]['sentence'] );
		$this->assertSame( 'Connect again', $rows[0]['action']['label'] );
		$this->assertSame( 'POST /sources/unspar/connect', $rows[0]['action']['api'] );

		// Switching UnSpar's automatic updates off and on keeps the row: it belongs to the other feature.
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => true ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/unspar', array(), array( 'auto_update' => false ) )->get_status() );
		$this->assertSame( array( 'auto_translate_blocked' ), array_column( $this->attention(), 'kind' ) );
	}
}
