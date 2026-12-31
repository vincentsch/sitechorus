<?php
/**
 * An embed that WordPress takes from a new translation, on every way that
 * makes one: a run, a copy by hand, an agent's parts and WP-CLI.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Cli\SegmentsCommand;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

final class LostHtmlRunsTest extends JobsTestCase {

	private const EMBED = "<!-- wp:html -->\n<iframe src=\"https://maps.example/garden\"></iframe>\n<!-- /wp:html -->";

	private const SAVED = 'WordPress removed <iframe> when it saved the German page, because the person it was saved for may not publish that HTML, so it stays a draft. An update by someone who may publish any HTML puts it back.';

	private const NOTE = 'WordPress removed <iframe> when it saved the German page, because Lena Hartmann may not publish that HTML, so it stays a draft. Someone who may publish any HTML can retry it.';

	/** An administrator who may publish any HTML; on a network, a super admin. */
	private int $boss = 0;

	/** An administrator of the site who may not. */
	private int $lena = 0;

	public function set_up(): void {
		parent::set_up();

		$this->boss = $this->unrestricted_admin();
		$this->lena = $this->restricted_admin();
	}

	/**
	 * A published page with a map between two paragraphs.
	 *
	 * @return int
	 */
	private function page_with_a_map(): int {
		return HtmlFiltering::write(
			Actor::system(),
			static fn (): int => self::factory()->post->create(
				array(
					'post_title'   => 'Garden map',
					'post_status'  => 'publish',
					'post_content' => "<!-- wp:paragraph -->\n<p>Find your way.</p>\n<!-- /wp:paragraph -->\n\n" . self::EMBED . "\n\n<!-- wp:paragraph -->\n<p>Mind the beds.</p>\n<!-- /wp:paragraph -->",
				)
			)
		);
	}

	private function content_of( int $post ): string {
		clean_post_cache( $post );

		return (string) get_post_field( 'post_content', $post );
	}

	/**
	 * A retry of a run's failed items.
	 *
	 * @param string $job Run.
	 * @return array<string,mixed> The retry's one item.
	 */
	private function retry( string $job ): array {
		return $this->work_unattended( (string) $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) )['job']['id'] )['items'][0];
	}

	public function test_a_run_leaves_a_draft_and_a_retry_by_someone_else_publishes_it_whole(): void {
		$post = $this->page_with_a_map();

		$this->login_with_application_password( $this->lena );
		$job = $this->start_ai( array( $post ) );
		// Whoever's request works the queue, the run is Lena's.
		$this->login_with_application_password( $this->boss );
		$item   = $this->work_unattended( $job )['items'][0];
		$target = (int) $item['translation'];

		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		$this->assertSame( self::NOTE, $item['error']['message'] );
		$this->assertSame( array(), $item['error']['details']['parts'] );
		$this->assertSame( array( 'iframe' ), $item['error']['details']['tags'] );
		$this->assertSame( 0, $item['error']['details']['removed'] );
		$this->assertTrue( $item['error']['details']['saved_as_draft'] );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertStringContainsString( 'DE Mind the beds.', $this->content_of( $target ) );
		$this->assertTrue( $this->sync_report( $post )['needs_update'] );

		// Lena's own retry would lose it again, so it changes nothing.
		$calls  = count( $this->ai->calls );
		$before = $this->content_of( $target );
		$this->login_with_application_password( $this->lena );
		$again = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$item  = $this->work_unattended( (string) $again['job']['id'] )['items'][0];
		$this->assertSame( array( 'failed', 'sitechorus_html_removed' ), array( $item['status'], $item['error']['code'] ?? null ), (string) wp_json_encode( $item ) );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( $before, $this->content_of( $target ) );

		// The other administrator's puts it back and publishes the page, and pays nothing.
		$this->login_with_application_password( $this->boss );
		$item = $this->retry( (string) $again['job']['id'] );
		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertStringContainsString( 'got the status the first run asked for', (string) $item['note'] );
		$this->assertSame( $calls, count( $this->ai->calls ), 'The retry sends nothing to the source.' );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( str_replace( array( 'Find', 'Mind' ), array( 'DE Find', 'DE Mind' ), $this->content_of( $post ) ), $this->content_of( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_retry_publishes_only_once_a_checkbox_and_the_embed_of_an_excerpt_are_back(): void {
		$content = "<!-- wp:paragraph -->\n<p>Find your way.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Mind <input type=\"checkbox\"> the beds.</p>\n<!-- /wp:paragraph -->";
		$excerpt = '<iframe src="https://maps.example/garden"></iframe>';
		$post    = HtmlFiltering::write(
			Actor::system(),
			static fn (): int => self::factory()->post->create(
				array(
					'post_title'   => 'Garden list',
					'post_status'  => 'publish',
					'post_content' => $content,
					'post_excerpt' => $excerpt,
				)
			)
		);

		$this->login_with_application_password( $this->lena );
		$job    = $this->start_ai( array( $post ) );
		$item   = $this->work_unattended( $job )['items'][0];
		$target = (int) $item['translation'];
		$this->assertSame( array( 'failed', 'sitechorus_html_removed' ), array( $item['status'], $item['error']['code'] ?? null ), (string) wp_json_encode( $item ) );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( '', get_post_field( 'post_excerpt', $target ) );

		$again = (string) $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) )['job']['id'];
		$item  = $this->work_unattended( $again )['items'][0];
		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'draft', get_post_status( $target ) );

		$this->login_with_application_password( $this->boss );
		$item = $this->retry( $again );
		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( str_replace( array( 'Find', 'Mind' ), array( 'DE Find', 'DE Mind' ), $content ), $this->content_of( $target ) );
		$this->assertSame( $excerpt, get_post_field( 'post_excerpt', $target ) );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_retry_never_takes_what_someone_else_put_back(): void {
		$post = $this->page_with_a_map();

		$this->login_with_application_password( $this->lena );
		$job    = $this->start_ai( array( $post ) );
		$target = (int) $this->work_unattended( $job )['items'][0]['translation'];
		$retry  = (string) $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) )['job']['id'];

		// The map comes back while the retry waits for its turn.
		$this->login_with_application_password( $this->boss );
		$batch = $this->fetch_all( $post );
		$done  = $this->put_parts(
			$post,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => array(),
			)
		);
		$this->assertSame( 200, $done->get_status(), (string) wp_json_encode( $done->get_data() ) );
		$this->assertStringContainsString( self::EMBED, $this->content_of( $target ) );
		$this->assertSame( 'draft', get_post_status( $target ) );

		$item = $this->work_unattended( $retry )['items'][0];
		$this->assertStringContainsString( self::EMBED, $this->content_of( $target ), (string) wp_json_encode( $item ) );
		$this->assertSame( 'draft', get_post_status( $target ), (string) wp_json_encode( $item ) );
		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( '0 parts updated. It stays a draft: if this run published the German page, WordPress would remove <iframe>, because the person the run is for may not publish that HTML. Someone who may publish any HTML can publish it.', $item['note'] );
	}

	public function test_a_run_by_someone_who_may_publish_it_publishes_the_page(): void {
		$post = $this->page_with_a_map();

		$this->login_with_application_password( $this->boss );
		$item = $this->work_unattended( $this->start_ai( array( $post ) ) )['items'][0];

		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'publish', get_post_status( $item['translation'] ) );
		$this->assertStringContainsString( self::EMBED, $this->content_of( (int) $item['translation'] ) );
	}

	public function test_a_copy_by_hand_is_a_draft_that_says_what_is_missing(): void {
		$post = $this->page_with_a_map();
		$path = "/content/post/$post/translations";
		$body = array(
			'edition' => 'de',
			'status'  => 'publish',
		);

		$this->login_with_application_password( $this->lena );
		$dry = $this->data( $this->api( 'POST', $path, array(), $body + array( 'dry_run' => true ) ) );
		$this->assertSame( 'draft', $dry['status'] );
		$this->assertStringStartsWith( 'WordPress will remove <iframe> when it saves the German page', $dry['html_removed']['message'] );
		$this->assertContains( $dry['html_removed']['message'], $dry['summary'] );

		$response = $this->api( 'POST', $path, array(), $body );
		$copy     = $this->data( $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'draft', $copy['status'] );
		$this->assertSame(
			array(
				'code'    => 'sitechorus_html_removed',
				'message' => self::SAVED,
				'tags'    => array( 'iframe' ),
			),
			$copy['html_removed']
		);
		$this->assertSame( array( self::SAVED ), $copy['summary'] );
		$this->assertSame( 'draft', get_post_status( $copy['post_id'] ) );
		$this->assertTrue( $this->sync_report( $post )['needs_update'] );

		// Someone who may publish it sends the texts, and the map comes with them.
		$this->login_with_application_password( $this->boss );
		$batch  = $this->fetch_all( $post );
		$answer = $this->put_parts(
			$post,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $batch['segments'] ),
				'status'             => 'publish',
			)
		);
		$this->assertSame( 200, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$this->assertNull( $this->data( $answer )['html_removed'] );
		$this->assertSame( 'publish', get_post_status( $copy['post_id'] ) );
		$this->assertStringContainsString( self::EMBED, $this->content_of( $copy['post_id'] ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );

		// A copy WordPress takes nothing from is as public as asked.
		$whole = $this->data( $this->api( 'POST', '/content/post/' . $this->page_with_a_map() . '/translations', array(), $body ) );
		$this->assertNull( $whole['html_removed'] );
		$this->assertSame( 'publish', $whole['status'] );
	}

	public function test_an_adapted_version_gets_it_back_in_the_editor(): void {
		$post = $this->page_with_a_map();

		$this->login_with_application_password( $this->lena );
		$copy = $this->data(
			$this->api(
				'POST',
				"/content/post/$post/translations",
				array(),
				array(
					'edition' => 'de',
					'role'    => 'adaptation',
					'status'  => 'publish',
				)
			)
		);

		$this->assertSame( 'draft', $copy['status'] );
		$this->assertStringEndsWith( 'so it stays a draft. Someone who may publish any HTML can put it back in the editor.', $copy['html_removed']['message'] );
		$this->assertContains( $copy['html_removed']['message'], $copy['summary'] );
	}

	public function test_a_run_by_hand_says_it_too(): void {
		$post = $this->page_with_a_map();

		$this->login_with_application_password( $this->lena );
		$start = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $start->get_status(), (string) wp_json_encode( $start->get_data() ) );
		$job    = (string) $this->data( $start )['job']['id'];
		$item   = $this->work_unattended( $job )['items'][0];
		$target = (int) $item['translation'];

		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 'sitechorus_html_removed', $item['error']['code'] );
		// As after every copy by hand, what it could not take along follows.
		$this->assertSame( self::NOTE . ' The category Uncategorized has no German version yet. The post gets it as soon as it has one.', $item['error']['message'] );
		$this->assertSame( 'draft', get_post_status( $target ) );

		// The retry puts the map into the copy, which stays a draft for the person who translates it.
		$this->login_with_application_password( $this->boss );
		$retry = $this->api( 'POST', '/jobs', array(), array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$this->assertSame( 202, $retry->get_status(), (string) wp_json_encode( $retry->get_data() ) );
		$item = $this->work_unattended( (string) $this->data( $retry )['job']['id'] )['items'][0];
		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( $this->content_of( $post ), $this->content_of( $target ) );
		$this->assertSame( 'draft', get_post_status( $target ) );
	}

	public function test_an_agents_parts_make_a_draft_and_the_answer_says_why(): void {
		$post = $this->page_with_a_map();

		$this->login_with_application_password( $this->lena );
		$batch = $this->fetch_all( $post );
		$body  = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
			'status'             => 'publish',
		);

		$dry = $this->data( $this->put_parts( $post, $body, 'de', array( 'dry_run' => true ) ) );
		$this->assertStringStartsWith( 'WordPress will remove <iframe> when it saves the German page', $dry['html_removed']['message'] );
		$this->assertSame( 'Create a German draft of "Garden map" and link it as its translation.', $dry['summary'][0] );

		$made = $this->data( $this->put_parts( $post, $body ) );
		$this->assertTrue( $made['created'] );
		$this->assertCount( count( $body['segments'] ), $made['applied'] );
		$this->assertSame( array(), $made['rejected'] );
		$this->assertSame( self::SAVED, $made['html_removed']['message'] );
		$this->assertContains( self::SAVED, $made['summary'] );
		$this->assertTrue( $made['needs_update'] );
		$this->assertSame( 'draft', $made['translation']['post_status'] );
		$this->assertSame( 'Have someone who may publish any HTML update the German translation, which puts back what WordPress removed. Then publish it.', $made['next_step']['text'] );
		$this->assertSame(
			array(
				'method' => 'POST',
				'path'   => "/content/post/$post/sync",
			),
			$made['next_step']['api']
		);

		// That step, by someone who may, needs no source and no text.
		$this->login_with_application_password( $this->boss );
		$response = $this->api( 'POST', "/content/post/$post/sync", array(), array( 'edition' => 'de' ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'done', $this->work_unattended( (string) $this->data( $response )['job']['id'] )['items'][0]['status'] );
		$this->assertStringContainsString( self::EMBED, $this->content_of( $made['translation']['id'] ) );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_wp_cli_says_it_for_a_page_of_several_requests(): void {
		$post = $this->long_post( 205 );
		$this->write( $post, $this->content_of( $post ) . "\n\n<iframe src=\"https://maps.example/garden\"></iframe>" );

		wp_set_current_user( $this->lena );
		$file = SegmentsCommand::batch( $post, 'de', null );

		foreach ( $file['segments'] as $index => $part ) {
			$file['segments'][ $index ]['text'] = 'slug' === $part['key'] ? 'de-' . $part['text'] : 'DE ' . $part['text'];
		}

		$made = SegmentsCommand::apply_in_chunks( $post, 'de', $file + array( 'status' => 'publish' ), false );

		$this->assertCount( count( $file['segments'] ), $made['applied'], 'Those of the later requests too.' );
		$this->assertSame( array(), $made['rejected'] );
		$this->assertSame( self::SAVED, $made['html_removed']['message'] );
		$this->assertSame( array( 'Created a German draft of "A long post" and linked it as its translation.', sprintf( 'Applied %d parts.', count( $file['segments'] ) ), self::SAVED ), $made['summary'] );
		$this->assertSame( 'draft', get_post_status( $made['translation']['id'] ) );
		$this->assertTrue( ( new Sync() )->state( Actor::system(), $made['translation']['id'] )->needs_update );

		// The same file by someone who may publish it.
		wp_set_current_user( $this->boss );
		$done = SegmentsCommand::apply_in_chunks( $post, 'de', $file + array( 'status' => 'publish' ), false );
		$this->assertNull( $done['html_removed'] );
		$this->assertSame( 'publish', get_post_status( $made['translation']['id'] ) );
		$this->assertStringContainsString( '<iframe src="https://maps.example/garden"></iframe>', $this->content_of( $made['translation']['id'] ) );
	}
}
