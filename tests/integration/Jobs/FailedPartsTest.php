<?php
/**
 * A run with a part that could not be translated: how it reads in the API,
 * the Jobs screen and side by side, the draft it leaves, and the retry
 * that finishes it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\CompareScreen;
use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Tests\Support\FakeDeepL;
use SiteChorus\Tests\Support\JobsTestCase;

final class FailedPartsTest extends JobsTestCase {

	/**
	 * A published post with a linked paragraph, which loses its markers when
	 * the fake AI drops them, and a plain one.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function linked_post( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Read the <a href=\"https://garden.example/mulch\">mulch guide</a> first.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water the beds in the morning.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * A published post without links.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function plain_post( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Sow the beans in May.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * Run two posts where the first loses the markers of its linked part.
	 *
	 * @param array<string,mixed> $more More fields of the run.
	 * @return array{job:string,run:array<string,mixed>,linked:int,plain:int}
	 */
	private function run_with_a_failed_part( array $more = array() ): array {
		$linked          = $this->linked_post( 'Mulching beds' );
		$plain           = $this->plain_post( 'Sowing beans' );
		$this->ai->queue = array( 'drop_placeholders' );
		$job             = $this->start_ai( array( $linked, $plain ), array( 'de' ), $more );

		return array(
			'job'    => $job,
			'run'    => $this->work( $job ),
			'linked' => $linked,
			'plain'  => $plain,
		);
	}

	/**
	 * The item of a post in a run.
	 *
	 * @param array<string,mixed> $run  Run.
	 * @param int                 $post Post.
	 * @return array<string,mixed>
	 */
	private static function item_of( array $run, int $post ): array {
		foreach ( $run['items'] as $item ) {
			if ( $post === $item['object']['id'] ) {
				return $item;
			}
		}

		return array();
	}

	/**
	 * A screen's text.
	 *
	 * @param string              $page  Screen.
	 * @param array<string,mixed> $query Query.
	 * @return string
	 */
	private function screen( string $page, array $query ): string {
		$_GET = array( 'page' => $page ) + $query;
		ob_start();

		try {
			if ( Screens::JOBS === $page ) {
				JobsScreen::render();
			} else {
				CompareScreen::render();
			}
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	public function test_a_run_with_a_failed_part_is_done_says_so_everywhere_and_keeps_the_translation_a_draft(): void {
		$case   = $this->run_with_a_failed_part();
		$run    = $case['run'];
		$failed = self::item_of( $run, $case['linked'] );

		// The run finished, so every waiting tool stops; the failure shows in its counts and summary.
		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( 1, $run['counts']['failed'] );
		$this->assertSame( 1, $run['progress']['failed'] );
		$this->assertSame( '1 of 2 done, 1 failed.', $run['summary'] );

		// The new translation is a draft, whatever the run asked for, and its line says why.
		$this->assertSame( 'failed', $failed['status'] );
		$this->assertSame( 'sitechorus_placeholder_mismatch', $failed['error']['code'] );
		$this->assertTrue( $failed['error']['details']['saved_as_draft'] );
		$this->assertStringContainsString( 'Saved as a draft because 1 part could not be translated.', $failed['error']['message'] );
		$this->assertStringStartsWith( 'A link in 1 part got lost in the translation.', $failed['error']['message'] );
		$this->assertStringNotContainsString( 'marker', $failed['error']['message'], 'Markers are the plugin\'s own bookkeeping.' );
		$this->assertSame( 'draft', get_post_status( (int) $failed['translation'] ) );
		$this->assertSame( 'publish', get_post_status( (int) self::item_of( $run, $case['plain'] )['translation'] ), 'The other item was published as asked.' );

		// `status=failed` finds the run, and the Failed chip counts it.
		$listed = $this->data( $this->api( 'GET', '/jobs', array( 'status' => 'failed' ) ) );
		$this->assertContains( $case['job'], array_column( $listed['items'], 'id' ) );
		$this->assertSame( 1, ( new JobsTable() )->done_with_failed_items() );

		$list = $this->screen( Screens::JOBS, array() );
		$this->assertStringContainsString( 'Failed 1', $list );
		$this->assertStringContainsString( '1 of 2 done, 1 failed.', $list );

		// The sync state names the part the run could not translate.
		$key    = $this->key_of( $case['linked'], 'mulch guide' );
		$report = $this->sync_report( $case['linked'] );
		$parts  = array_merge( $report['change_set']['added'], $report['change_set']['changed'] );
		$found  = array_values( array_filter( $parts, static fn ( array $part ): bool => $part['key'] === $key ) );
		$this->assertCount( 1, $found );
		$this->assertTrue( $found[0]['failed'] );
		$this->assertSame( array( $key ), ( new JobItemsTable() )->failed_parts( 'post', $case['linked'], 'de' ) );

		// Side by side says the part could not be translated, not that the original changed.
		$compare = $this->screen(
			Screens::COMPARE,
			array(
				'kind'    => 'post',
				'id'      => (string) $case['linked'],
				'edition' => 'de',
			)
		);
		$this->assertStringContainsString( 'This part could not be translated.', $compare );
		$this->assertStringContainsString( 'The last run could not translate 1 part.', $compare );
		$this->assertStringNotContainsString( 'changed the original on', $compare );
		$this->assertStringNotContainsString( 'The original changed on', $compare );
		$this->assertStringNotContainsString( 'Paragraph · new', $compare );
	}

	public function test_a_call_that_lost_the_link_of_every_part_it_sent_says_what_got_lost_without_markers_or_part_keys(): void {
		$deepl = new FakeDeepL();
		$deepl->install();

		try {
			$saved = $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => FakeDeepL::FREE_KEY ) );
			$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
			FakeDeepL::let_a_minute_pass();

			foreach ( array( 'wordpress-ai', 'deepl' ) as $source ) {
				$post  = $this->linked_post( 'Mulching beds with ' . $source );
				$body  = array(
					'selection' => array( 'ids' => array( $post ) ),
					'editions'  => array( 'de' ),
					'source'    => $source,
				);
				$first = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
				$this->assertSame( 'done', $first['status'], $source );

				// Only the linked paragraph changes, so the update sends it alone, and the source drops its link.
				wp_update_post(
					array(
						'ID'           => $post,
						'post_content' => str_replace( '</a> first.', '</a> before you start.', (string) get_post( $post )->post_content ),
					)
				);
				$this->ai->queue  = array( 'drop_placeholders' );
				$deepl->drop_tags = true;
				$run              = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
				$deepl->drop_tags = false;
				$item             = self::item_of( $run, $post );

				$this->assertSame( 'failed', $item['status'], $source );
				$this->assertSame( 'sitechorus_placeholder_mismatch', $item['error']['code'], $source );
				$this->assertSame( 'A link in 1 part got lost in the translation.', $item['error']['message'], $source );
				$this->assertArrayNotHasKey( 'rejected', $item['error']['details'], $source );

				$screen = $this->screen( Screens::JOBS, array( 'job' => $run['id'] ) );
				$this->assertStringContainsString( 'A link in 1 part got lost in the translation.', $screen, $source );
				$this->assertStringNotContainsString( 'marker', $screen, $source . ': markers are the plugin\'s own bookkeeping.' );
				$this->assertDoesNotMatchRegularExpression( '#blocks/\d#', $screen, $source . ': no part key.' );
			}
		} finally {
			$deepl->uninstall();
			delete_option( Account::OPTION );
		}
	}

	public function test_a_part_that_lost_html_after_the_copy_was_made_leaves_a_draft_with_a_record(): void {
		$post = $this->linked_post( 'Mulching beds' );

		// Something on the site strips links from every save, after the original was written.
		$strip = static fn ( string $content ): string => (string) preg_replace( '#</?a\b[^>]*>#', '', $content );
		add_filter( 'content_save_pre', $strip, 20 );

		try {
			$run = $this->work( $this->start_ai( array( $post ) ) );
		} finally {
			remove_filter( 'content_save_pre', $strip, 20 );
		}

		$item        = $run['items'][0];
		$translation = (int) $item['translation'];
		$key         = $this->key_of( $post, 'mulch guide' );

		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		$this->assertSame( array( $key ), $item['error']['details']['parts'] );
		$this->assertSame( array( 'a' ), $item['error']['details']['tags'] );
		$this->assertFalse( $item['error']['details']['filtered'] );
		$this->assertSame( 1, $item['error']['details']['removed'] );
		$this->assertSame( 'WordPress removed <a> from 1 part when it saved the German page, so it stays a draft.', $item['error']['message'] );
		$this->assertGreaterThan( 0, $translation );
		$this->assertSame( 'draft', get_post_status( $translation ) );
		$this->assertNotNull( ( new RecordsTable() )->for_target( $translation ), 'The draft is tracked, so a retry can update it.' );
		$this->assertStringContainsString( 'DE Water the beds in the morning.', (string) get_post_field( 'post_content', $translation ) );
	}

	public function test_a_new_translation_sent_with_a_rejected_part_stays_a_draft(): void {
		$post  = $this->linked_post( 'Mulching beds' );
		$batch = $this->fetch_all( $post );
		$parts = $this->translated( $batch['segments'] );
		$key   = $this->key_of( $post, 'mulch guide' );

		foreach ( $parts as $index => $part ) {
			if ( $key === $part['key'] ) {
				// The link's markers are lost.
				$parts[ $index ]['text'] = 'DE Read the mulch guide first.';
			}
		}

		$response = $this->put_parts(
			$post,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $parts,
				'status'             => 'publish',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$answer      = $this->data( $response );
		$translation = (int) $answer['translation']['id'];

		$this->assertTrue( $answer['created'] );
		$this->assertSame( array( $key ), array_column( $answer['rejected'], 'key' ) );
		$this->assertSame( 'draft', get_post_status( $translation ), 'A new translation is public only once every part is written.' );
		$this->assertNotNull( ( new RecordsTable() )->for_target( $translation ) );

		// Sending the part again writes it and publishes the translation.
		$fresh = $this->fetch_all( $post );
		$fixed = array_values( array_filter( $this->translated( $fresh['segments'] ), static fn ( array $part ): bool => $key === $part['key'] ) );
		$again = $this->put_parts(
			$post,
			array(
				'batch_id'           => $fresh['pages'][0]['batch_id'],
				'source_fingerprint' => $fresh['pages'][0]['source_fingerprint'],
				'segments'           => $fixed,
				'status'             => 'publish',
			)
		);
		$this->assertSame( 200, $again->get_status(), (string) wp_json_encode( $again->get_data() ) );
		$this->assertSame( 'publish', get_post_status( $translation ) );
	}

	public function test_a_failed_item_that_is_up_to_date_now_is_settled_on_the_jobs_screen_and_in_a_retry(): void {
		$case = $this->run_with_a_failed_part();

		// The person repairs the part by hand and marks the translation as up to date.
		$this->assertSame( 200, $this->api( 'POST', '/content/post/' . $case['linked'] . '/mark-up-to-date', array(), array( 'edition' => 'de' ) )->get_status() );

		$screen = $this->screen( Screens::JOBS, array( 'job' => $case['job'] ) );
		$this->assertStringNotContainsString( 'Retry 1 failed item', $screen );
		$this->assertStringContainsString( 'It is up to date now.', $screen );
		$this->assertStringNotContainsString( 'A later run translated it.', $screen );

		$again = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'job_items_failed_of' => $case['job'] ),
				'dry_run'   => true,
			)
		);
		$this->assertSame( 0, (int) ( $this->data( $again )['estimate']['items']['total'] ?? 0 ), (string) wp_json_encode( $this->data( $again ) ) );
	}

	public function test_a_successful_retry_publishes_the_translation_and_the_old_run_stops_offering_it(): void {
		$case        = $this->run_with_a_failed_part();
		$translation = (int) self::item_of( $case['run'], $case['linked'] )['translation'];

		$before = $this->screen( Screens::JOBS, array( 'job' => $case['job'] ) );
		$this->assertStringContainsString( 'Retry 1 failed item', $before );

		// The retry reads the source and the publish choice from the run it retries.
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $case['job'] ) ) );
		$this->assertSame( 'wordpress-ai', $retry['job']['source'] );
		$this->assertSame( 'publish', $retry['job']['creation_status'] );

		$done = $this->work( (string) $retry['job']['id'] );
		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( '1 of 1 done.', $done['summary'] );
		$this->assertSame( 'publish', get_post_status( $translation ), 'Every part is translated now, so it gets the status the run asked for.' );
		$this->assertStringContainsString( 'got the status the first run asked for', (string) $done['items'][0]['note'] );
		$this->assertSame( 'up_to_date', $this->sync_report( $case['linked'] )['status'] );
		$this->assertSame( array(), ( new JobItemsTable() )->failed_parts( 'post', $case['linked'], 'de' ) );

		// The old run stays as it was, but no longer offers to retry what a later run translated.
		$this->assertSame( 1, $this->job( $case['job'] )['counts']['failed'] );
		$after = $this->screen( Screens::JOBS, array( 'job' => $case['job'] ) );
		$this->assertStringNotContainsString( 'Retry 1 failed item', $after );
		$this->assertStringContainsString( 'A later run translated it.', $after );

		$again = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'job_items_failed_of' => $case['job'] ),
				'dry_run'   => true,
			)
		);
		$this->assertSame( 0, (int) ( $this->data( $again )['estimate']['items']['total'] ?? 0 ), (string) wp_json_encode( $this->data( $again ) ) );
	}

	public function test_a_retry_of_a_run_that_asked_for_drafts_leaves_a_draft(): void {
		$case        = $this->run_with_a_failed_part( array( 'status' => 'draft' ) );
		$failed      = self::item_of( $case['run'], $case['linked'] );
		$translation = (int) $failed['translation'];

		$this->assertSame( 'draft', get_post_status( $translation ) );
		$this->assertArrayNotHasKey( 'saved_as_draft', $failed['error']['details'], 'A draft was asked for; the failure did not change it.' );
		$this->assertStringNotContainsString( 'Saved as a draft because', $failed['error']['message'] );

		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $case['job'] ) ) );
		$this->assertSame( 'done', $this->work( (string) $retry['job']['id'] )['status'] );
		$this->assertSame( 'draft', get_post_status( $translation ) );
	}

	public function test_an_update_of_a_published_translation_keeps_it_published_and_the_failed_part_as_it_was(): void {
		$post        = $this->linked_post( 'Mulching beds' );
		$first       = $this->work( $this->start_ai( array( $post ) ) );
		$translation = (int) $first['items'][0]['translation'];
		$this->assertSame( 'publish', get_post_status( $translation ) );

		$this->edit(
			$post,
			array(
				'mulch guide' => 'mulch and compost guide',
				'morning'     => 'early morning',
			)
		);
		$before = (string) get_post_field( 'post_content', $translation );

		$this->ai->queue = array( 'drop_placeholders' );
		$update          = $this->work( $this->start_ai( array( $post ) ) );

		$this->assertSame( 'failed', $update['items'][0]['status'] );
		$this->assertSame( 'publish', get_post_status( $translation ), 'An existing published translation stays published.' );

		$after = (string) get_post_field( 'post_content', $translation );
		$this->assertStringContainsString( 'DE Water the beds in the early morning.', $after, 'The part that worked is written.' );
		$this->assertStringContainsString( 'DE Read the <a href="https://garden.example/mulch">mulch guide</a> first.', $after, 'The failed part stays as it was.' );
		$this->assertNotSame( $before, $after );
	}

	public function test_a_retry_of_a_retry_that_failed_again_still_publishes_the_translation(): void {
		$case        = $this->run_with_a_failed_part();
		$translation = (int) self::item_of( $case['run'], $case['linked'] )['translation'];

		// The first retry loses the markers again.
		$this->ai->queue = array( 'drop_placeholders' );
		$second          = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $case['job'] ) ) );
		$again           = $this->work( (string) $second['job']['id'] );
		$this->assertSame( 'failed', $again['items'][0]['status'], (string) wp_json_encode( $again['items'] ) );
		$this->assertTrue( $again['items'][0]['error']['details']['saved_as_draft'], 'The reason for the draft is carried on.' );
		$this->assertSame( 'draft', get_post_status( $translation ) );

		// A retry of that retry translates the part and publishes the page.
		$third = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => (string) $second['job']['id'] ) ) );
		$done  = $this->work( (string) $third['job']['id'] );
		$this->assertSame( 'done', $done['status'], (string) wp_json_encode( $done['items'] ) );
		$this->assertSame( 'publish', get_post_status( $translation ) );
		$this->assertStringContainsString( 'got the status the first run asked for', (string) $done['items'][0]['note'] );
	}
}
