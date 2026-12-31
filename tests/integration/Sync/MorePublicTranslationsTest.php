<?php
/**
 * No new text goes into a translation that is more public than its
 * original, whichever way it comes: parts over the API and from side by
 * side, an update now, decisions, runs and their estimates, and waiting
 * updates. Translations that are not more public are updated as before.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\PartScreensTestCase;
use WP_REST_Response;

final class MorePublicTranslationsTest extends PartScreensTestCase {

	/**
	 * A published German translation whose original then changed and went
	 * back to draft: outdated, and more public than its original.
	 *
	 * @return array{0:int,1:int} The original and the translation.
	 */
	private function published_translation_of_a_draft(): array {
		list( $source, $target ) = $this->translated_post();
		$this->assertSame( 'publish', get_post_status( $target ) );

		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => 'draft',
			)
		);
		$this->change_original( $source, 'Tomatoes need a lot of water in summer.', 'Tomatoes get our secret fertiliser.' );

		return array( $source, $target );
	}

	/**
	 * The changed parts of the original, translated ("DE " in front).
	 *
	 * @param int $source The original.
	 * @return array{batch_id:string,segments:list<array{key:string,hash:string,text:string}>}
	 */
	private function changed_parts( int $source ): array {
		$batch = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$parts = $this->translated( $batch['segments'] );
		$this->assertNotSame( array(), $parts );

		return array(
			'batch_id' => (string) $batch['pages'][0]['batch_id'],
			'segments' => $parts,
		);
	}

	/**
	 * Check a refusal of a translation that is more public than its original.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param string           $reason   Expected reason.
	 * @param int              $target   The translation.
	 * @param int              $source   The original.
	 * @return array<string,mixed> The error.
	 */
	private function assert_not_public( WP_REST_Response $response, string $reason, int $target, int $source ): array {
		$error = $this->assert_error( $response, 409, 'sitechorus_original_not_public' );

		$this->assertSame( $reason, $error['data']['details']['reason'] ?? null );
		$this->assertSame( $target, $error['data']['details']['post'] ?? null );
		$this->assertSame( $source, $error['data']['details']['source'] ?? null );
		$this->assertSame(
			'not_published' === $reason ? 'Publish the original first, then update the translation.' : 'Give the translation the original\'s password, then update it again.',
			$error['data']['next_step']['text'] ?? null
		);
		$this->assertArrayNotHasKey( 'next_step', $error['data']['details'], 'The next step moves out of the details.' );

		return $error;
	}

	public function test_parts_for_a_published_translation_of_a_draft_are_refused_also_as_a_dry_run(): void {
		list( $source, $target ) = $this->published_translation_of_a_draft();
		$before                  = (string) get_post_field( 'post_content', $target );
		$baseline                = ( new RecordsTable() )->for_target( $target )?->baseline_id;
		$parts                   = $this->changed_parts( $source );

		$dry = $this->put_parts( $source, $parts + array( 'dry_run' => true ) );
		$this->assert_not_public( $dry, 'not_published', $target, $source );
		$this->assertSame( 'The original is not published, so its translation was not changed.', $this->data( $dry )['message'] );

		$this->assert_not_public( $this->put_parts( $source, $parts ), 'not_published', $target, $source );
		$this->assert_not_public( $this->put_parts( $source, $parts + array( 'status' => 'publish' ) ), 'not_published', $target, $source );
		$this->assert_not_public( $this->put_parts( $source, $parts + array( 'edited_by_hand' => true ) ), 'not_published', $target, $source );

		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ), 'Nothing was written.' );
		$this->assertStringNotContainsString( 'secret', (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( $baseline, ( new RecordsTable() )->for_target( $target )?->baseline_id, 'No baseline was written.' );
		$this->assertSame( 'outdated', $this->sync_report( $source )['status'] );
	}

	public function test_a_part_saved_on_side_by_side_is_refused_with_the_sentence_and_its_next_step(): void {
		list( $source, $target ) = $this->published_translation_of_a_draft();
		$key                     = $this->key_of( $source, 'secret fertiliser' );
		$fields                  = $this->editor_fields( $this->render( Screens::COMPARE, $this->query( $source ) ), $key );

		// A person's own text gets no exception.
		$this->assertNull( $this->submit( Screens::COMPARE, $this->query( $source ), $fields + array( 'text' => 'Tomaten bekommen unseren Geheimdünger.' ) ) );
		$this->assertStringNotContainsString( 'Geheimdünger', (string) get_post_field( 'post_content', $target ) );

		$this->assertStringContainsString(
			'The original is not published, so its translation was not changed. Publish the original first, then update the translation.',
			$this->text( $this->render( Screens::COMPARE, $this->query( $source ) ) )
		);

		// The same through the service Side by side's script reaches over the API.
		try {
			( new TranslationActions() )->apply_segments(
				Actor::user( $this->person ),
				$source,
				'de',
				array(
					'segments'       => array(
						array(
							'key'  => $key,
							'hash' => $fields['hash'],
							'text' => 'Tomaten bekommen unseren Geheimdünger.',
						),
					),
					'edited_by_hand' => true,
				),
				false
			);
			$this->fail( 'A part saved by hand is refused too.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_original_not_public', $error->error_code );
		}
	}

	public function test_an_update_now_and_a_take_are_refused_also_as_dry_runs_and_keep_still_works(): void {
		list( $source, $target ) = $this->translated_post();

		// A German part edited by hand whose original then changes needs a decision; another part changes too.
		$this->edit_parts( $target, array( $this->key_of( $target, 'Water the roots' ) => 'Gieße die Wurzeln von Hand.' ) );
		$this->change_original( $source, 'Water the roots, never the leaves.', 'Water the roots at our secret hour.' );
		$this->change_original( $source, 'Tomatoes need a lot of water in summer.', 'Tomatoes need our secret fertiliser.' );
		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => 'draft',
			)
		);
		$decision = $this->sync_report( $source )['conflicts'][0]['key'] ?? '';
		$this->assertNotSame( '', $decision );
		$this->ai->calls = array();

		$update = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
		);
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/sync', array(), $update + array( 'dry_run' => true ) ), 'not_published', $target, $source );
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/sync', array(), $update ), 'not_published', $target, $source );

		$take = array(
			'edition'    => 'de',
			'key'        => $decision,
			'resolution' => 'take',
			'source'     => 'wordpress-ai',
		);
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take + array( 'dry_run' => true ) ), 'not_published', $target, $source );
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $take ), 'not_published', $target, $source );

		$text = array(
			'edition'    => 'de',
			'key'        => $decision,
			'resolution' => 'text',
			'text'       => 'Gieße die Wurzeln zur geheimen Stunde.',
		);
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $text + array( 'dry_run' => true ) ), 'not_published', $target, $source );
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/conflicts', array(), $text ), 'not_published', $target, $source );

		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent to a source.' );
		$this->assertSame( array(), $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'No run was started.' );
		$this->assertStringNotContainsString( 'geheimen', (string) get_post_field( 'post_content', $target ) );

		// Keeping the person's text writes nothing, so it still settles the decision.
		$kept = $this->api(
			'POST',
			'/content/post/' . $source . '/conflicts',
			array(),
			array(
				'edition'    => 'de',
				'key'        => $decision,
				'resolution' => 'keep',
			)
		);
		$this->assertSame( 200, $kept->get_status(), (string) wp_json_encode( $kept->get_data() ) );
		$this->assertStringContainsString( 'Gieße die Wurzeln von Hand.', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_an_estimate_counts_the_pair_as_skipped_and_the_run_skips_it_without_sending(): void {
		list( $source, $target ) = $this->published_translation_of_a_draft();
		$before                  = (string) get_post_field( 'post_content', $target );
		$this->ai->calls         = array();
		$body                    = array(
			'selection' => array( 'ids' => array( $source ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);

		$estimate = $this->estimate( $body )['estimate'];
		$this->assertSame( 1, $estimate['items']['skipped'] );
		$this->assertSame( 0, $estimate['items']['update'] );
		$this->assertSame( 0, $estimate['words'], 'Nothing is reserved for the pair.' );

		$run  = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$item = $run['items'][0];

		$this->assertSame( 'skipped', $item['status'] );
		$this->assertSame( 'sitechorus_original_not_public', $item['error']['code'] ?? null );
		$this->assertSame( 'not_published', $item['error']['details']['reason'] ?? null );
		$this->assertSame( $target, $item['translation'] );
		$this->assertSame( 'The original is not published, so its translation was not changed.', $item['note'] );
		$this->assertSame( 'Publish the original first, then update the translation.', $item['error']['next_step']['text'] ?? null );
		$this->assertSame( 0, $run['reserved'] );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );

		// The Job screen prints the sentence, and the next step on its own line under it.
		$_GET = array(
			'page' => Screens::JOBS,
			'job'  => (string) $run['id'],
		);
		ob_start();

		try {
			JobsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		$this->assertStringContainsString( '<span>The original is not published, so its translation was not changed.</span><div class="sc-muted sc-small">Publish the original first, then update the translation.', $html );
	}

	public function test_no_waiting_update_is_prepared_from_an_original_that_is_not_public(): void {
		list( $source, $target ) = $this->published_translation_of_a_draft();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );
		$record = ( new RecordsTable() )->for_target( $target );
		$this->assertNotNull( $record );

		// A run that names the pair skips it.
		$run = $this->work( $this->start_ai( array( $source ) ) );
		$this->assertSame( 'skipped', $run['items'][0]['status'] );
		$this->assertSame( 'sitechorus_original_not_public', $run['items'][0]['error']['code'] ?? null );
		$this->assertNull( $this->sync_report( $source )['pending_update'] );

		// An update planned from the original as it is now is refused under the lock before it could wait.
		$sync = new Sync();
		$plan = $sync->plan_update( Actor::system(), $target, true );
		$key  = $this->key_of( $source, 'secret fertiliser' );

		try {
			$sync->apply(
				Actor::system(),
				$plan,
				array( $key => 'DE Tomaten bekommen unseren Geheimdünger.' ),
				array(
					'use_rule' => true,
					'source'   => 'wordpress-ai',
				)
			);
			$this->fail( 'The update is refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_original_not_public', $error->error_code );
		}

		$this->assertNull( $sync->tracking()->baselines()->pending( $record->id ), 'No waiting update was stored.' );
		$this->assertNull( $this->sync_report( $source )['pending_update'] );
	}

	public function test_an_update_waiting_from_before_the_original_went_back_to_draft_is_dropped(): void {
		list( $source, $target ) = $this->translated_post();
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'draft' ) );
		$this->change_original( $source, 'Tomatoes need a lot of water in summer.', 'Tomatoes need water every evening.' );

		$run = $this->work( $this->start_ai( array( $source ) ) );
		$this->assertSame( 'pending_update', $run['items'][0]['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertNotNull( $this->sync_report( $source )['pending_update'] );
		$before = (string) get_post_field( 'post_content', $target );

		// The original goes back to draft with new text: the waiting update is stale and is dropped, not applied.
		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => 'draft',
			)
		);
		$this->change_original( $source, 'Tomatoes need water every evening.', 'Tomatoes get our secret fertiliser.' );

		$this->assert_error(
			$this->api(
				'POST',
				'/content/post/' . $source . '/sync',
				array(),
				array(
					'edition' => 'de',
					'pending' => 'apply',
				)
			),
			409,
			'sitechorus_source_changed'
		);
		$this->assertNull( $this->sync_report( $source )['pending_update'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'publish', get_post_status( $target ) );
	}

	public function test_each_reason_is_named_and_a_draft_translation_of_a_draft_is_still_updated(): void {
		$update = array(
			'edition' => 'de',
			'source'  => 'wordpress-ai',
			'dry_run' => true,
		);

		// A protected original with an open published translation.
		list( $source, $target ) = $this->translated_post();
		wp_update_post(
			array(
				'ID'            => $source,
				'post_password' => 'tomato-club',
			)
		);
		$this->change_original( $source, 'Tomatoes need a lot of water in summer.', 'Tomatoes need water for members.' );
		$error = $this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/sync', array(), $update ), 'password', $target, $source );
		$this->assertSame( 'The original has a password and its translation does not, so the translation was not changed.', $error['message'] );
		$this->assertStringNotContainsString( 'tomato-club', (string) wp_json_encode( $error ), 'The password never appears.' );

		// An original both unpublished and protected says it is not published.
		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => 'draft',
			)
		);
		$this->assert_not_public( $this->api( 'POST', '/content/post/' . $source . '/sync', array(), $update ), 'not_published', $target, $source );

		// A draft translation of a draft original is updated as before.
		$draft = self::factory()->post->create(
			array(
				'post_title'   => 'Seed swap',
				'post_status'  => 'draft',
				'post_content' => "<!-- wp:paragraph -->\n<p>Bring seeds in paper bags.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $draft ) ) )['status'] );
		$copy = (int) ( new Sync() )->member_for( $draft, 'de' )?->ref->id;
		$this->assertSame( 'draft', get_post_status( $copy ) );

		$this->change_original( $draft, 'Bring seeds in paper bags.', 'Bring seeds in labelled paper bags.' );
		$run = $this->work( $this->start_ai( array( $draft ) ) );

		$this->assertSame( 'done', $run['items'][0]['status'] ?? null, (string) wp_json_encode( $run ) );
		$this->assertStringContainsString( 'DE Bring seeds in labelled paper bags.', (string) get_post_field( 'post_content', $copy ) );
	}

	public function test_parts_for_a_translation_not_checked_yet_are_refused_before_anything_is_written(): void {
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Compost corner',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Turn the heap every week.</p>\n<!-- /wp:paragraph -->",
			)
		);
		// A translation that is not checked yet, such as one taken over from another plugin.
		$target = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de', 'publish', false, false )['post_id'];
		$this->assertNull( ( new RecordsTable() )->for_target( $target ) );
		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => 'draft',
			)
		);

		$batch = $this->fetch_all( $source );
		$parts = $this->translated( $batch['segments'] );

		$this->assert_not_public(
			$this->put_parts(
				$source,
				array(
					'batch_id' => $batch['pages'][0]['batch_id'],
					'segments' => $parts,
				)
			),
			'not_published',
			$target,
			$source
		);
		$this->assertNull( ( new RecordsTable() )->for_target( $target ), 'Not even its record was written.' );
		$this->assertStringNotContainsString( 'DE ', (string) get_post_field( 'post_content', $target ) );
	}
}
