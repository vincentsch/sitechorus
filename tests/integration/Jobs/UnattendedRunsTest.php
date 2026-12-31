<?php
/**
 * Runs that work without a logged-in user, as Action Scheduler runs them
 * when WP-Cron, the command line or an automatic feature starts the queue:
 * every write gets the HTML filtering of the person the run is for, a new
 * translation is public only once every part is written, and a part that
 * lost HTML waits for someone who may publish it, at no new cost.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Jobs\FailedItems;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Tests\Support\JobsTestCase;

final class UnattendedRunsTest extends JobsTestCase {

	/**
	 * The checkbox of every list item.
	 */
	private const CHECKBOX = '<input disabled type="checkbox">';

	/**
	 * An administrator who may post any HTML (on a network, a super admin).
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Status changes of posts, in order.
	 *
	 * @var list<array{id:int,from:string,to:string}>
	 */
	private array $transitions = array();

	public function set_up(): void {
		parent::set_up();

		$this->admin = $this->admin();

		// On a network only super admins may post unfiltered HTML.
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}

		$this->login_with_application_password( $this->admin );
		add_action( 'transition_post_status', array( $this, 'record_transition' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_action( 'transition_post_status', array( $this, 'record_transition' ) );

		parent::tear_down();
	}

	/**
	 * Record a status change.
	 *
	 * @param string   $to   New status.
	 * @param string   $from Old status.
	 * @param \WP_Post $post Post.
	 */
	public function record_transition( string $to, string $from, \WP_Post $post ): void {
		$this->transitions[] = array(
			'id'   => (int) $post->ID,
			'from' => $from,
			'to'   => $to,
		);
	}

	/**
	 * A published checklist post: a paragraph and list items with disabled
	 * checkboxes, saved by someone who may post them.
	 *
	 * @return int
	 */
	private function checklist_post(): int {
		return HtmlFiltering::write(
			Actor::system(),
			fn (): int => self::factory()->post->create(
				array(
					'post_title'   => 'Packing list',
					'post_status'  => 'publish',
					'post_content' => "<p>Pack these the night before.</p>\n<ul>\n<li>" . self::CHECKBOX . " Bread</li>\n<li>" . self::CHECKBOX . " Apples</li>\n</ul>",
				)
			)
		);
	}

	/**
	 * The translation an item made.
	 *
	 * @param array<string,mixed> $run Run.
	 * @return int
	 */
	private static function translation_of( array $run ): int {
		return (int) $run['items'][0]['translation'];
	}

	public function test_an_administrators_run_without_a_logged_in_user_keeps_the_checkboxes_and_publishes(): void {
		$post = $this->checklist_post();

		$run = $this->work_unattended( $this->start_ai( array( $post ) ) );

		$this->assertSame( 'done', $run['items'][0]['status'], (string) wp_json_encode( $run['items'] ) );
		$translation = self::translation_of( $run );
		$content     = (string) get_post_field( 'post_content', $translation );

		$this->assertSame( 'publish', get_post_status( $translation ) );
		$this->assertSame( 2, substr_count( $content, self::CHECKBOX ), $content );
		$this->assertStringContainsString( 'DE ' . self::CHECKBOX . ' Bread', $content );
		$this->assertStringContainsString( 'DE ' . self::CHECKBOX . ' Apples', $content );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_run_for_someone_who_may_not_post_that_html_stays_a_draft_and_an_administrators_retry_costs_nothing(): void {
		$post = $this->checklist_post();
		$lena = $this->restricted_admin();

		$this->login_with_application_password( $lena );
		$job = $this->start_ai( array( $post ) );
		$this->login_with_application_password( $this->admin );

		$run  = $this->work_unattended( $job );
		$item = $run['items'][0];

		// The list items lost their checkboxes when WordPress saved the copy for Lena.
		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		$this->assertEqualsCanonicalizing( array( $this->key_of( $post, 'Bread' ), $this->key_of( $post, 'Apples' ) ), $item['error']['details']['parts'] );
		$this->assertSame( array( 'input' ), $item['error']['details']['tags'] );
		$this->assertTrue( $item['error']['details']['saved_as_draft'] );
		// Enough to build the sentence again without her name, and never her user ID.
		$this->assertTrue( $item['error']['details']['filtered'] );
		$this->assertSame( 2, $item['error']['details']['removed'] );
		// And the language the note is written in, which an erasure in another language builds it again in.
		$this->assertSame( 'en_US', $item['error']['details']['locale'] );
		$this->assertEqualsCanonicalizing( array( 'parts', 'tags', 'filtered', 'removed', 'locale', 'saved_as_draft' ), array_keys( $item['error']['details'] ) );
		$this->assertSame( 'WordPress removed <input> from 2 parts when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', $item['error']['message'] );

		// A draft that was never public, with a record and a baseline, and the other parts written.
		$translation = self::translation_of( $run );
		$this->assertGreaterThan( 0, $translation );
		$this->assertSame( 'draft', get_post_status( $translation ) );
		$this->assertSame( array(), array_values( array_filter( $this->transitions, static fn ( array $change ): bool => $change['id'] === $translation && 'publish' === $change['to'] ) ) );
		$record = ( new RecordsTable() )->for_target( $translation );
		$this->assertNotNull( $record );
		$this->assertTrue( $record->has_baseline() );
		$this->assertSame( 'DE Packing list', get_the_title( $translation ) );
		$this->assertStringContainsString( 'DE Pack these the night before.', (string) get_post_field( 'post_content', $translation ) );
		$this->assertStringNotContainsString( 'DE Bread', (string) get_post_field( 'post_content', $translation ) );

		// An administrator's retry writes the texts already paid for, with the checkboxes, and publishes the page.
		$calls = count( $this->ai->calls );
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$done  = $this->work_unattended( (string) $retry['job']['id'] );

		$this->assertSame( 'done', $done['items'][0]['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( $calls, count( $this->ai->calls ), 'The retry sends nothing to the source.' );
		$this->assertSame( 'publish', get_post_status( $translation ) );

		$content = (string) get_post_field( 'post_content', $translation );
		$this->assertSame( 2, substr_count( $content, self::CHECKBOX ), $content );
		$this->assertStringContainsString( 'DE ' . self::CHECKBOX . ' Bread', $content );
		$this->assertStringContainsString( 'DE ' . self::CHECKBOX . ' Apples', $content );
		$this->assertStringContainsString( 'got the status the first run asked for', (string) $done['items'][0]['note'] );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_retry_by_someone_who_may_not_post_that_html_leaves_the_translation_a_draft(): void {
		$post = $this->checklist_post();
		$lena = $this->restricted_admin();

		$this->login_with_application_password( $lena );
		$job         = $this->start_ai( array( $post ) );
		$run         = $this->work_unattended( $job );
		$translation = self::translation_of( $run );

		$this->assertSame( 'sitechorus_html_removed', $run['items'][0]['error']['code'], (string) wp_json_encode( $run['items'] ) );

		// Lena retries herself. WordPress would remove the checkboxes from her save again, so those parts are not written, the draft is not published, and nothing is sent again.
		$calls = count( $this->ai->calls );
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$again = $this->work_unattended( (string) $retry['job']['id'] );
		$item  = $again['items'][0];

		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		$this->assertSame( array( 'input' ), $item['error']['details']['tags'] );
		$this->assertTrue( $item['error']['details']['saved_as_draft'] );
		$this->assertSame( 'WordPress removed <input> from 2 parts when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', $item['error']['message'] );
		$this->assertSame( $calls, count( $this->ai->calls ), 'The retry sends nothing to the source.' );
		$this->assertSame( 'draft', get_post_status( $translation ) );
		$this->assertSame( array(), array_values( array_filter( $this->transitions, static fn ( array $change ): bool => $change['id'] === $translation && 'publish' === $change['to'] ) ) );
		$this->assertStringNotContainsString( 'DE Bread', (string) get_post_field( 'post_content', $translation ) );
		$this->assertSame( array(), ( new FailedItems() )->settled( (string) $retry['job']['id'] ), 'The failure stays in Needs attention.' );

		// An administrator's retry of that retry still pays nothing, writes the parts with their checkboxes and publishes the page.
		$this->login_with_application_password( $this->admin );
		$last = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => (string) $retry['job']['id'] ) ) );
		$done = $this->work_unattended( (string) $last['job']['id'] );

		$this->assertSame( 'done', $done['items'][0]['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( $calls, count( $this->ai->calls ), 'Still nothing sent to the source.' );
		$this->assertSame( 'publish', get_post_status( $translation ) );
		$this->assertSame( 2, substr_count( (string) get_post_field( 'post_content', $translation ), self::CHECKBOX ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_parts_sent_to_publish_a_draft_whose_html_the_persons_save_would_remove_leave_it_a_draft(): void {
		$post = $this->checklist_post();
		$lena = $this->restricted_admin();

		$this->login_with_application_password( $lena );
		$run         = $this->work_unattended( $this->start_ai( array( $post ) ) );
		$translation = self::translation_of( $run );
		$this->assertSame( 'draft', get_post_status( $translation ) );

		// Lena sends the two parts herself and asks to publish: WordPress would remove the checkboxes from her save.
		$batch = $this->fetch_all( $post );
		$keys  = array( $this->key_of( $post, 'Bread' ), $this->key_of( $post, 'Apples' ) );
		$parts = array_values( array_filter( $this->translated( $batch['segments'] ), static fn ( array $part ): bool => in_array( $part['key'], $keys, true ) ) );

		$this->assertCount( 2, $parts );

		$response = $this->put_parts(
			$post,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $parts,
				'status'             => 'publish',
			)
		);
		// None of the parts could be written, so nothing changed, and the translation stays a draft.
		$error = (array) json_decode( (string) wp_json_encode( $response->get_data() ), true );

		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $error ) );
		$this->assertSame( 'sitechorus_segments_rejected', $error['code'] );
		$this->assertEqualsCanonicalizing( $keys, array_column( $error['data']['details']['rejected'], 'key' ) );
		$this->assertSame( array( 'sitechorus_html_removed' ), array_values( array_unique( array_column( $error['data']['details']['rejected'], 'code' ) ) ) );
		$this->assertSame( 'draft', get_post_status( $translation ) );
		$this->assertStringNotContainsString( 'DE Bread', (string) get_post_field( 'post_content', $translation ) );
	}

	public function test_a_part_whose_element_wordpress_removed_keeps_the_translation_a_draft(): void {
		$post = HtmlFiltering::write(
			Actor::system(),
			fn (): int => self::factory()->post->create(
				array(
					'post_title'   => 'Garden map',
					'post_status'  => 'publish',
					'post_content' => "<p>Find your way around the beds.</p>\n<iframe title=\"Map of the garden\" src=\"https://maps.example/garden\"></iframe>",
				)
			)
		);
		$lena = $this->restricted_admin();

		$this->login_with_application_password( $lena );
		$job = $this->start_ai( array( $post ) );
		$this->login_with_application_password( $this->admin );

		$run  = $this->work_unattended( $job );
		$item = $run['items'][0];

		// WordPress removed the map, and its title part with it, when it saved the copy for Lena.
		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		$this->assertSame( array( $this->key_of( $post, 'Map of the garden' ) ), $item['error']['details']['parts'] );
		$this->assertSame( array( 'iframe' ), $item['error']['details']['tags'] );
		$this->assertTrue( $item['error']['details']['saved_as_draft'] );
		$this->assertSame( 'WordPress removed <iframe> from 1 part when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.', $item['error']['message'] );

		$translation = self::translation_of( $run );
		$this->assertSame( 'draft', get_post_status( $translation ) );
		$this->assertSame( array(), array_values( array_filter( $this->transitions, static fn ( array $change ): bool => $change['id'] === $translation && 'publish' === $change['to'] ) ) );
		$this->assertStringContainsString( 'DE Find your way around the beds.', (string) get_post_field( 'post_content', $translation ) );

		// An administrator's retry writes the title already paid for, with the map, and publishes the page.
		$calls = count( $this->ai->calls );
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$done  = $this->work_unattended( (string) $retry['job']['id'] );

		$this->assertSame( 'done', $done['items'][0]['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( $calls, count( $this->ai->calls ), 'The retry sends nothing to the source.' );
		$this->assertSame( 'publish', get_post_status( $translation ) );
		$this->assertStringContainsString( '<iframe title="DE Map of the garden" src="https://maps.example/garden"></iframe>', (string) get_post_field( 'post_content', $translation ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_write_gets_the_filtering_of_the_person_it_is_for_and_leaves_the_request_as_it_was(): void {
		$post = $this->checklist_post();
		$lena = $this->restricted_admin();

		// A request without a logged-in user, as WP-Cron's: WordPress filters it.
		wp_set_current_user( 0 );
		$before = HtmlFiltering::state();
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );

		$content = (string) get_post_field( 'post_content', $post );
		( new FormatWriter() )->save( Actor::user( $this->admin ), $post, ContentFormat::Html, array( 'post_content' => $content . "\n<p>More.</p>" ) );
		$this->assertSame( 2, substr_count( (string) get_post_field( 'post_content', $post ), self::CHECKBOX ), 'The administrator may post the checkboxes.' );
		$this->assertSame( $before, HtmlFiltering::state() );

		( new FormatWriter() )->save( Actor::user( $lena ), $post, ContentFormat::Html, array( 'post_content' => $content ) );
		$this->assertSame( 0, substr_count( (string) get_post_field( 'post_content', $post ), self::CHECKBOX ), 'WordPress removes them from Lena\'s save.' );
		$this->assertSame( $before, HtmlFiltering::state() );

		// A save WordPress refuses leaves the filters as they were too.
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		try {
			( new FormatWriter() )->save( Actor::user( $this->admin ), $post, ContentFormat::Html, array( 'post_content' => $content ) );
			$this->fail( 'The save was refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_save_failed', $error->error_code );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		}

		$this->assertSame( $before, HtmlFiltering::state() );
		wp_set_current_user( $this->admin );
	}
}
