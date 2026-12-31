<?php
/**
 * Automatic updates and automatic translation of new posts with DeepL: a
 * changed paragraph is updated while a paragraph edited by hand stays, a
 * new post is translated a few minutes after it is published, and without
 * a usable key nothing starts and "Needs attention" asks for one.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use ActionScheduler;
use ActionScheduler_Store;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\SiteStatus;
use SiteChorus\Jobs\AutoTranslations;
use SiteChorus\Jobs\AutoUpdateProblems;
use SiteChorus\Jobs\AutoUpdateQueue;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\Runner;
use SiteChorus\Security\Actor;
use SiteChorus\Sources\DeepL\Request;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeDeepL;
use SiteChorus\Tests\Support\HttpRecorder;

final class DeepLAutomaticRunsTest extends DeepLTestCase {

	/**
	 * The administrator logged in, named Lena Hartmann.
	 *
	 * @var int
	 */
	private int $me;

	public function set_up(): void {
		parent::set_up();

		$this->me = get_current_user_id();

		add_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		add_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		delete_option( AutoUpdateQueue::OPTION );
		delete_option( AutoUpdateProblems::OPTION );
		delete_option( AutoTranslations::OPTION );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		as_unschedule_all_actions( AutoTranslations::HOOK );
		wp_update_user(
			array(
				'ID'           => $this->me,
				'display_name' => 'Lena Hartmann',
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'sitechorus_auto_update_delay', '__return_zero' );
		remove_filter( 'sitechorus_auto_translate_new_delay', '__return_zero' );
		as_unschedule_all_actions( AutoUpdates::HOOK );
		as_unschedule_all_actions( AutoTranslations::HOOK );

		parent::tear_down();
	}

	/**
	 * A published post of three paragraphs.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function three_paragraphs( string $title ): int {
		$content = '';

		foreach ( array( 'Water the beds in the morning.', 'Mulch keeps the soil moist.', 'Harvest the herbs before they flower.' ) as $text ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
		}

		return (int) wp_insert_post(
			array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_author'  => $this->me,
			)
		);
	}

	/**
	 * Run DeepL's automatic update of a language as its action would, then
	 * work through the run as Action Scheduler does.
	 *
	 * @param string $edition Edition.
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function automatic_update( string $edition ): ?array {
		$job = ( new AutoUpdates() )->run( 'deepl', $edition );

		if ( null === $job ) {
			return null;
		}

		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return $this->work_unattended( $job );
	}

	/**
	 * Run the one waiting action of DeepL's automatic translation into
	 * German as Action Scheduler does, then work through the run it started.
	 *
	 * @return array<string,mixed>|null The run, null when none started.
	 */
	private function run_due_translation(): ?array {
		global $wpdb;

		$pending = as_get_scheduled_actions(
			array(
				'hook'   => AutoTranslations::HOOK,
				'args'   => array( 'deepl', 'de' ),
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $pending, 'One action for the source and language.' );

		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'sitechorus_jobs' ) );
		ActionScheduler::runner()->process_action( (int) reset( $pending ), 'tests' );

		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'sitechorus_jobs' ) ) === $before ) {
			return null;
		}

		$jobs = $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE channel = %s ORDER BY job_id', $wpdb->prefix . 'sitechorus_jobs', 'automatic' ) );
		$job  = (string) end( $jobs );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );

		return $this->work_unattended( $job );
	}

	/**
	 * Rows of automatic runs on "Needs attention".
	 *
	 * @param string $kind `auto_update` or `auto_translate`.
	 * @return list<array<string,mixed>>
	 */
	private function attention( string $kind ): array {
		return array_values( array_filter( ( new SiteStatus() )->attention( Actor::user( $this->me ) ), static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], $kind ) ) );
	}

	/**
	 * The texts DeepL was asked to translate.
	 *
	 * @return list<string>
	 */
	private function sent(): array {
		$texts = array();

		foreach ( $this->translations() as $request ) {
			foreach ( $request['body']['text'] as $text ) {
				$texts[] = Request::from_xml( $text );
			}
		}

		return $texts;
	}

	public function test_an_automatic_update_sends_only_the_changed_paragraph_and_keeps_the_one_edited_by_hand(): void {
		$this->save_key();
		$post   = $this->three_paragraphs( 'Herb spiral' );
		$run    = $this->work( $this->start_deepl( array( $post ) ) );
		$target = (int) $run['items'][0]['translation'];
		$this->assertSame( 'machine:deepl', get_post_meta( $target, GroupMeta::ORIGIN, true ) );

		$turned = $this->data( $this->api( 'PATCH', '/sources/deepl', array(), array( 'auto_update' => true ) ) );
		$this->assertSame( 'Lena Hartmann', $turned['source']['auto_update']['by']['name'] );

		// A person corrects one paragraph of the German translation.
		$segments  = array_column( $this->fetch_all( $post )['segments'], null, 'text' );
		$corrected = $segments['Mulch keeps the soil moist.'];
		( new TranslationActions() )->apply_segments(
			Actor::user( $this->me ),
			$post,
			'de',
			array(
				'segments'       => array(
					array(
						'key'  => $corrected['key'],
						'hash' => $corrected['hash'],
						'text' => 'Mulch hält den Boden feucht.',
					),
				),
				'edited_by_hand' => true,
			),
			false
		);

		// The original changes in both paragraphs; saving contacts nobody.
		$this->deepl->requests = array();
		HttpRecorder::reset();
		$this->write(
			$post,
			strtr(
				(string) get_post_field( 'post_content', $post ),
				array(
					'Water the beds in the morning.' => 'Water the beds early in the morning.',
					'Mulch keeps the soil moist.'    => 'Mulch keeps the soil moist for days.',
				)
			)
		);
		$this->assertSame( array(), HttpRecorder::urls(), 'Saving makes no outside request.' );
		$this->assertSame( array(), $this->deepl->requests );

		$auto = $this->automatic_update( 'de' );

		$this->assertNotNull( $auto );
		$this->assertSame( 'done', $auto['status'], (string) wp_json_encode( $auto['items'] ) );
		$this->assertSame( 'automatic', $auto['by']['channel'] );
		$this->assertSame( 'Automatic update of "Herb spiral" in German with DeepL', $auto['title'] );
		$this->assertSame( array( 'Water the beds early in the morning.' ), $this->sent(), 'Only the changed paragraph not edited by hand.' );
		$this->assertSame( mb_strlen( 'Water the beds early in the morning.' ), $auto['spent'] );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( '[DE] Water the beds early in the morning.', $content );
		$this->assertStringContainsString( 'Mulch hält den Boden feucht.', $content, 'The paragraph edited by hand is unchanged.' );
		$this->assertSame( array( $corrected['key'] ), array_column( $this->sync_report( $post )['conflicts'], 'key' ), 'It is a decision on What changed.' );
	}

	public function test_a_new_post_is_translated_by_itself_a_few_minutes_after_it_is_published(): void {
		$this->save_key();
		$turned = $this->data( $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'deepl' ) ) );
		$this->assertSame( 'New pages and posts in English are translated into German with DeepL a few minutes after they are published.', $turned['edition']['auto_translate_new']['sentence'] );
		HttpRecorder::reset();

		$post = $this->three_paragraphs( 'Insulin pumps' );

		$this->assertSame( array(), HttpRecorder::urls(), 'Publishing makes no outside request.' );
		$this->assertSame( array(), $this->deepl->requests, 'DeepL heard nothing yet.' );

		$run = $this->run_due_translation();

		$this->assertNotNull( $run );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'new', $run['by']['automatic'] );
		$this->assertSame( $this->me, $run['by']['user'] );
		$this->assertSame( 'Automatic translation of 1 new post and 1 category into German with DeepL', $run['title'], 'Its category has no German version yet.' );
		$this->assertSame( array( 'GET /v2/usage', 'POST /v2/translate', 'POST /v2/translate' ), $this->calls(), 'One check of the plan, one translation per item.' );
		$this->assertSame( $run['reserved'], $run['spent'] );

		$target = ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->assertIsInt( $target );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( '[DE] Insulin pumps', get_post_field( 'post_title', $target ) );
		$this->assertSame( 'machine:deepl', get_post_meta( $target, GroupMeta::ORIGIN, true ) );
		$this->assertSame( array(), AutoTranslations::queue_store()->all() );
	}

	public function test_a_tag_that_may_have_been_paid_for_does_not_come_along_again(): void {
		$this->save_key();
		( new LeftUntranslated() )->set( Actor::user( $this->me ), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de', true );
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'deepl' ) );
		$tag  = self::factory()->tag->create( array( 'name' => 'Seedlings' ) );
		$post = $this->three_paragraphs( 'Insulin pumps' );
		wp_set_post_tags( $post, array( $tag ) );

		// DeepL answers the tag with a 504, and is down for a day when the post comes.
		$this->deepl->fail( '#^/v2/translate$#', 504 );
		$job = ( new AutoTranslations() )->run( 'deepl', 'de' );
		$this->assertIsString( $job );
		as_unschedule_all_actions( Runner::HOOK, array( $job ), 'sitechorus' );
		$this->action( $job, 0.0 );
		$this->deepl->go_down( 500 );
		$this->action( $job );
		$this->assertNotNull( $this->pause_of( $job ) );
		$this->pass_time( $job, DAY_IN_SECONDS );
		$run = $this->work( $job );
		$this->assertSame( array( 'unclear', 'no' ), array_map( static fn ( array $item ): ?string => $item['error']['details']['charged'] ?? null, $run['items'] ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( $post ), array_keys( AutoTranslations::queue_store()->all()['deepl']['de'] ?? array() ), 'Nothing was charged for the post, so it is tried once more.' );

		$this->deepl->come_back();
		$this->deepl->requests = array();
		$run                   = $this->run_due_translation();
		$this->assertSame( array( 'post:' . $post ), array_map( static fn ( array $item ): string => $item['object']['kind'] . ':' . $item['object']['id'], $run['items'] ?? array() ) );
		$this->assertSame( 'done', $run['status'] ?? null );
		$this->assertNotContains( 'Seedlings', $this->sent() );

		// Another new post with the tag does not send it either; the person's retry does.
		$this->deepl->requests = array();
		wp_set_post_tags( $this->three_paragraphs( 'Glucose sensors' ), array( $tag ) );
		$this->assertSame( 'done', $this->run_due_translation()['status'] ?? null );
		$this->assertNotContains( 'Seedlings', $this->sent() );

		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) );
		$this->assertSame( 'done', $this->work( (string) $retry['job']['id'] )['status'] );
		$this->assertContains( 'Seedlings', $this->sent() );
	}

	public function test_an_image_whose_text_may_have_been_paid_for_does_not_come_along(): void {
		$this->save_key();
		$image = self::factory()->attachment->create_object(
			'raised-bed.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => '',
			)
		);
		update_post_meta( $image, '_wp_attachment_image_alt', 'A raised bed with young lettuce' );
		$before = $this->three_paragraphs( 'Herb spiral' );
		set_post_thumbnail( $before, $image );

		// DeepL answers the image with a 504, when someone translates it alone.
		$this->deepl->fail( '#^/v2/translate$#', 504 );
		$run = $this->start_confirmed(
			array(
				'selection' => array( 'media' => array( 'ids' => array( $image ) ) ),
				'editions'  => array( 'de' ),
				'source'    => 'deepl',
			)
		);
		$this->assertSame( 'unclear', $this->work( (string) $run['job']['id'] )['items'][0]['error']['details']['charged'] ?? null );

		// Neither an automatic translation of a new post with the image sends it again …
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'deepl' ) );
		$this->deepl->requests = array();
		$post                  = $this->three_paragraphs( 'Insulin pumps' );
		set_post_thumbnail( $post, $image );
		$run = $this->run_due_translation();
		$this->assertSame( 'done', $run['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertNotContains( 'media', array_column( array_column( $run['items'], 'object' ), 'kind' ) );

		// … nor an automatic update of the post.
		$this->api( 'PATCH', '/sources/deepl', array(), array( 'auto_update' => true ) );
		$this->edit( $post, array( 'Water the beds in the morning.' => 'Water the beds at dawn.' ) );
		$run = $this->automatic_update( 'de' );
		$this->assertSame( array( 'post' ), array_column( array_column( $run['items'] ?? array(), 'object' ), 'kind' ) );
		$this->assertNotContains( 'A raised bed with young lettuce', $this->sent() );

		// A run a person starts takes it along as always.
		$this->assertSame( 'done', $this->work( $this->start_deepl( array( $before ) ) )['status'] );
		$this->assertContains( 'A raised bed with young lettuce', $this->sent() );
	}

	public function test_a_draft_that_may_have_been_paid_for_is_named_once_published_and_not_sent(): void {
		$this->save_key();
		$post = $this->three_paragraphs( 'Insulin pumps' );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);
		$this->deepl->fail( '#^/v2/translate$#', 504 );
		$this->assertSame( 'failed', $this->work( $this->start_deepl( array( $post ) ) )['status'] );
		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'deepl' ) );
		$this->deepl->requests = array();

		wp_publish_post( $post );
		$this->assertNull( $this->run_due_translation() );

		$this->assertSame( array(), $this->translations() );
		$this->assertSame( array(), AutoTranslations::queue_store()->all() );
		$rows = $this->attention( 'auto_translate' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[0]['sentence'] );
		$this->assertSame( 'Translate it', $rows[0]['action']['label'] );
	}

	public function test_a_draft_whose_run_was_stopped_after_a_paid_request_is_named_and_its_texts_are_used(): void {
		$this->save_key();
		( new LeftUntranslated() )->set( Actor::user( $this->me ), ObjectRef::term( (int) get_option( 'default_category' ) ), 'de', true );
		$post = $this->long_post( 60 );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);

		// The post takes two requests. Someone stops the run when DeepL has answered, and charged, the first.
		$stopped = $this->start_deepl( array( $post ) );
		$this->action( $stopped, 0.0 );
		$this->assertCount( 1, $this->translations() );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $stopped . '/cancel' )->get_status() );
		$this->assertSame( array( 'cancelled' ), array_column( $this->job( $stopped )['items'], 'status' ) );
		$paid = $this->sent();

		$this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'deepl' ) );
		$this->deepl->requests = array();
		wp_publish_post( $post );
		$this->assertNull( $this->run_due_translation() );

		$this->assertSame( array(), $this->translations(), 'Never sent again by itself.' );
		$this->assertSame( array(), AutoTranslations::queue_store()->all() );
		$rows = $this->attention( 'auto_translate' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically.', $rows[0]['sentence'] );

		// The run a person starts uses what was paid for, and sends only the rest.
		$run = $this->work( $this->start_deepl( array( $post ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertNotSame( array(), $this->sent() );
		$this->assertSame( array(), array_values( array_intersect( $this->sent(), $paid ) ) );
		$content = (string) get_post_field( 'post_content', (int) $run['items'][0]['translation'] );
		$this->assertStringContainsString( '[DE] Paragraph number 1 about the garden.', $content );
		$this->assertStringContainsString( '[DE] Paragraph number 60 about the garden.', $content );
		$this->assertSame( array(), $this->attention( 'auto_translate' ) );
	}

	public function test_an_update_a_person_may_have_paid_for_is_named_and_not_sent_again(): void {
		$this->save_key();
		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->assertSame( 'done', $this->work( $this->start_deepl( array( $post ) ) )['status'] );
		$this->api( 'PATCH', '/sources/deepl', array(), array( 'auto_update' => true ) );
		$this->edit( $post, array( 'Water the beds in the morning.' => 'Water the beds at dawn.' ) );
		( new AutoUpdateQueue() )->add( 'deepl', 'de', array( $post => time() - MINUTE_IN_SECONDS ) );

		// A person updates it at once, and DeepL answers with a 504.
		$this->deepl->fail( '#^/v2/translate$#', 504 );
		$this->assertSame( 'unclear', $this->work( $this->start_deepl( array( $post ) ) )['items'][0]['error']['details']['charged'] ?? null );
		$this->deepl->requests = array();

		$this->assertNull( $this->automatic_update( 'de' ) );
		$this->assertSame( array(), $this->translations() );
		$this->assertSame( array(), ( new AutoUpdateQueue() )->all() );
		$rows = $this->attention( 'auto_update' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 post in German was not updated automatically.', $rows[0]['sentence'] );
		$this->assertSame( 'Update it', $rows[0]['action']['label'] );

		// A later change of the original is updated by itself as always.
		$this->edit( $post, array( 'Mulch keeps the soil moist.' => 'Mulch keeps the soil moist for days.' ) );
		$this->assertSame( 'done', $this->automatic_update( 'de' )['status'] ?? null );
		$this->assertSame( array(), $this->attention( 'auto_update' ) );
	}

	public function test_without_a_usable_key_nothing_starts_and_needs_attention_asks_for_one(): void {
		// Automatic translation of new posts, then the key is removed.
		$this->save_key();
		$this->assertSame( 200, $this->api( 'PATCH', '/editions/de', array(), array( 'auto_translate_new' => 'deepl' ) )->get_status() );
		$this->assertSame( 200, $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => null ) )->get_status() );
		$this->three_paragraphs( 'Insulin pumps' );

		$this->assertNull( ( new AutoTranslations() )->run( 'deepl', 'de' ) );
		$this->assertSame( array(), $this->deepl->requests, 'Nothing is sent without a key.' );

		$rows = $this->attention( 'auto_translate' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '1 new post was not translated into German automatically. No DeepL key is saved.', $rows[0]['sentence'] );
		$this->assertSame( 'Add a DeepL key', $rows[0]['action']['label'] );
		$this->assertSame( 'PATCH /sources/deepl', $rows[0]['action']['api'] );

		// Automatic updates, then DeepL stops accepting the key.
		$this->save_key();
		$post = $this->three_paragraphs( 'Herb spiral' );
		$this->assertSame( 'done', $this->work( $this->start_deepl( array( $post ) ) )['status'] );
		$this->api( 'PATCH', '/sources/deepl', array(), array( 'auto_update' => true ) );
		$this->deepl->revoke_key( FakeDeepL::FREE_KEY );
		$this->edit( $post, array( 'Water the beds in the morning.' => 'Water the beds at dawn.' ) );
		$this->let_a_minute_pass();
		$this->deepl->requests = array();

		$this->assertNull( ( new AutoUpdates() )->run( 'deepl', 'de' ) );
		$this->assertSame( array( 'GET /v2/usage' ), $this->calls(), 'Only the check that found the key refused.' );

		$rows = $this->attention( 'auto_update' );
		$this->assertCount( 1, $rows );
		$this->assertStringStartsWith( '1 post in German was not updated automatically. DeepL no longer accepts the saved key.', $rows[0]['sentence'] );
		$this->assertSame( 'Replace the DeepL key', $rows[0]['action']['label'] );
		$this->assertSame( 'PATCH /sources/deepl', $rows[0]['action']['api'] );
		$this->assertTrue( $this->data( $this->api( 'GET', '/sources/deepl' ) )['auto_update']['on'], 'Automatic updates stay on.' );
	}
}
