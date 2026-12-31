<?php
/**
 * Structure-only updates, decisions and the sync writes over the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Cli\ConflictsCommand;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\SegmentsApiTestCase;

final class StructureAndDecisionsTest extends SegmentsApiTestCase {

	public function test_a_deletion_only_change_is_applied_with_no_parts_and_the_current_fingerprint(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit( $source, array( "\n\n<!-- wp:list-item -->\n<li>Patience</li>\n<!-- /wp:list-item -->" => '' ) );

		$changed = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$batch   = $changed['pages'][0];

		$this->assertSame( array(), $changed['segments'], 'Nothing needs text.' );
		$this->assertSame( array( 'blocks/2/2/li' ), $batch['structure']['removed'] );
		$this->assertSame( 'outdated', $batch['translation']['status'] );

		// Without a fingerprint, or with a stale one, the structure is not applied.
		$pending = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id' => $batch['batch_id'],
					'segments' => array(),
				)
			)
		);
		$this->assertSame( 'pending', $pending['structure'] );
		$this->assertFalse( $pending['changed'] );
		$this->assertSame( 'outdated', $pending['status'] );

		$stale = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $batch['batch_id'],
					'source_fingerprint' => 'sha256:' . str_repeat( 'f', 64 ),
					'segments'           => array(),
				)
			)
		);
		$this->assertSame( 'stale', $stale['structure'] );
		$this->assertSame( 'outdated', $stale['status'] );
		$this->assertStringContainsString( 'DE Patience', (string) get_post_field( 'post_content', $target ) );

		$applied = $this->put_parts(
			$source,
			array(
				'batch_id'           => $batch['batch_id'],
				'source_fingerprint' => $batch['source_fingerprint'],
				'status'             => 'publish',
				'segments'           => array(),
			)
		);
		$data    = $this->data( $applied );

		$this->assertSame( 200, $applied->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'applied', $data['structure'] );
		$this->assertSame(
			array(
				'removed' => 1,
				'moved'   => 0,
				'markup'  => 0,
			),
			$data['structure_changes']
		);
		$this->assertSame( 'up_to_date', $data['status'] );
		$this->assertStringNotContainsString( 'DE Patience', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_a_movement_only_change_is_applied_with_no_parts_and_the_current_fingerprint(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit(
			$source,
			array(
				"<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => "<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->",
			)
		);

		$batch = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) )['pages'][0];
		$this->assertSame( array(), $batch['segments'] );
		$this->assertNotSame( array(), $batch['structure']['moved'] );

		$stale = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $batch['batch_id'],
					'source_fingerprint' => 'sha256:' . str_repeat( 'e', 64 ),
					'segments'           => array(),
				)
			)
		);
		$this->assertSame( 'stale', $stale['structure'] );
		$this->assertSame( 'outdated', $stale['status'] );

		$data = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $batch['batch_id'],
					'source_fingerprint' => $batch['source_fingerprint'],
					'segments'           => array(),
				)
			)
		);

		$this->assertSame( 'applied', $data['structure'], (string) wp_json_encode( $data ) );
		$this->assertGreaterThan( 0, $data['structure_changes']['moved'] );
		$this->assertSame( 0, $data['structure_changes']['removed'] );
		$this->assertSame( 'up_to_date', $data['status'] );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertLessThan( strpos( $content, 'DE Water the soil' ), strpos( $content, 'DE Your tomatoes will thank you.' ), 'The translation follows the new order.' );
	}

	public function test_an_update_shows_the_decisions_it_raises_and_they_are_settled_over_the_api(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		// A person edits two parts; the original then changes one and removes the other.
		$this->edit_parts(
			$target,
			array(
				'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals',
				'blocks/4/1/p'  => 'Deine Tomaten danken es dir.',
			)
		);
		$this->edit(
			$source,
			array(
				'A watering can with a long spout' => 'A watering can with a very long spout',
				'Patience'                         => 'Lots of patience',
				"\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => '',
			)
		);

		$changed = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) )['segments'];
		$by_key  = array_column( $changed, null, 'key' );

		$this->assertSame( array( 'blocks/2/0/li', 'blocks/2/2/li', 'removed/blocks/4/1/p' ), array_keys( $by_key ) );
		$this->assertSame( 'conflict', $by_key['blocks/2/0/li']['status'] );
		$this->assertTrue( $by_key['blocks/2/0/li']['locked'] );
		$this->assertSame( 'changed', $by_key['blocks/2/0/li']['reason'] );
		$this->assertSame(
			array(
				'before' => 'A watering can with a long spout',
				'after'  => 'A watering can with a very long spout',
			),
			$by_key['blocks/2/0/li']['change']
		);
		$this->assertSame( 'Eine Gießkanne mit langem Hals', $by_key['blocks/2/0/li']['existing_translation'] );
		$this->assertSame( 'changed', $by_key['blocks/2/2/li']['status'] );
		$this->assertFalse( $by_key['blocks/2/2/li']['locked'] );

		$removed = $by_key['removed/blocks/4/1/p'];
		$this->assertSame( 'removed_in_original', $removed['reason'] );
		$this->assertNull( $removed['hash'] );
		$this->assertNull( $removed['text'] );
		$this->assertSame( 'Your tomatoes will thank you.', $removed['change']['before'] );
		$this->assertSame( 'Deine Tomaten danken es dir.', $removed['existing_translation'] );

		$conflicts = $this->fetch_all( $source, 'de', array( 'only' => 'conflicts' ) )['segments'];
		$this->assertSame( array( 'blocks/2/0/li', 'removed/blocks/4/1/p' ), array_column( $conflicts, 'key' ) );

		$report = $this->sync_report( $source );
		$this->assertSame( array( 'blocks/2/0/li', 'removed/blocks/4/1/p' ), array_column( $report['conflicts'], 'key' ) );

		// A dry run of a decision changes nothing.
		$dry = $this->data(
			$this->api(
				'POST',
				"/content/post/{$source}/conflicts",
				array( 'dry_run' => true ),
				array(
					'edition'    => 'de',
					'key'        => 'blocks/2/0/li',
					'resolution' => 'keep',
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'removed/blocks/4/1/p' ), array_column( $dry['conflicts'], 'key' ), 'The dry run answers the decisions that would stay open.' );
		$this->assertSame( 'outdated', $dry['status'] );
		$this->assertTrue( $dry['needs_update'] );
		$this->assertStringStartsWith( 'Keep the text of this part in the German translation of "', $dry['summary'][0] );
		$this->assertSame( 'The German translation of "Watering tomatoes" then stays outdated, because 1 more decision is open and other parts of the original changed too.', $dry['summary'][1] );
		$this->assertSame( array( 'blocks/2/0/li', 'removed/blocks/4/1/p' ), array_column( $this->sync_report( $source )['conflicts'], 'key' ), 'A dry run changes nothing.' );

		// Keep one, take (remove) the other.
		$kept = $this->api(
			'POST',
			"/content/post/{$source}/conflicts",
			array(),
			array(
				'edition'    => 'de',
				'key'        => 'blocks/2/0/li',
				'resolution' => 'keep',
			)
		);
		$this->assertSame( 200, $kept->get_status(), (string) wp_json_encode( $kept->get_data() ) );
		$this->assertSame( array( 'removed/blocks/4/1/p' ), array_column( $this->data( $kept )['conflicts'], 'key' ) );
		$this->assert_same_standing( $dry, $this->data( $kept ) );
		$this->assertSame( 'The German translation of "Watering tomatoes" is still outdated, because 1 more decision is open and other parts of the original changed too.', $this->data( $kept )['summary'][1] );

		$taken = $this->data(
			$this->api(
				'POST',
				"/content/post/{$source}/conflicts",
				array(),
				array(
					'edition'    => 'de',
					'key'        => 'removed/blocks/4/1/p',
					'resolution' => 'take',
				)
			)
		);
		$this->assertSame( array(), $taken['conflicts'] );
		$this->assertSame( 'The German translation of "Watering tomatoes" is still outdated, because other parts of the original changed too.', $taken['summary'][1] );
		$this->assertStringNotContainsString( 'Deine Tomaten danken es dir.', (string) get_post_field( 'post_content', $target ) );

		// The changed part is translated as usual.
		$rest = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$done = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $rest['pages'][0]['batch_id'],
					'source_fingerprint' => $rest['pages'][0]['source_fingerprint'],
					'segments'           => $this->translated( $rest['segments'] ),
				)
			)
		);
		$this->assertSame( 'up_to_date', $done['status'], (string) wp_json_encode( $done ) );
		$this->assertStringContainsString( 'Eine Gießkanne mit langem Hals', (string) get_post_field( 'post_content', $target ) );

		$this->assert_error(
			$this->api(
				'POST',
				"/content/post/{$source}/conflicts",
				array(),
				array(
					'edition'    => 'de',
					'key'        => 'blocks/2/0/li',
					'resolution' => 'keep',
				)
			),
			404,
			'sitechorus_conflict_not_found'
		);
	}

	public function test_a_write_only_token_can_keep_but_not_take(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit_parts( $target, array( 'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals' ) );
		$this->edit( $source, array( 'A watering can with a long spout' => 'A watering can with a very long spout' ) );

		$tokens = $this->device_login( $this->admin(), 'write' );
		$body   = array(
			'edition'    => 'de',
			'key'        => 'blocks/2/0/li',
			'resolution' => 'take',
		);

		$error = $this->assert_error( $this->bearer( $tokens['access_token'], 'POST', "/content/post/{$source}/conflicts", array(), $body, array( 'Idempotency-Key' => 'take-1' ) ), 403, 'sitechorus_insufficient_scope' );
		$this->assertSame( 'translate', $error['data']['details']['scope'] );
		$this->assertSame( 'Log in again and allow the translate permission.', $error['data']['next_step']['text'] );

		// Pending updates need write; an update with a source would need translate.
		$this->assert_error( $this->bearer( $tokens['access_token'], 'POST', "/content/post/{$source}/sync", array(), array( 'edition' => 'de' ) ), 403, 'sitechorus_insufficient_scope' );
		$this->assert_error(
			$this->bearer(
				$tokens['access_token'],
				'POST',
				"/content/post/{$source}/sync",
				array(),
				array(
					'edition' => 'de',
					'pending' => 'apply',
				)
			),
			404,
			'sitechorus_no_pending_update'
		);

		$body['resolution'] = 'keep';
		$kept               = $this->bearer( $tokens['access_token'], 'POST', "/content/post/{$source}/conflicts", array(), $body );
		$this->assertSame( 200, $kept->get_status(), (string) wp_json_encode( $kept->get_data() ) );
		$this->assertSame( array(), $this->data( $kept )['conflicts'] );

		// A full login may take, which needs a translation source for a part the original still has:
		// a person made the translation last, so it names one.
		$all = $this->device_login( $this->admin() );
		$this->edit_parts( $target, array( 'blocks/2/2/li' => 'Viel Geduld' ) );
		$this->edit( $source, array( 'Patience' => 'Lots of patience' ) );
		$body['key']        = 'blocks/2/2/li';
		$body['resolution'] = 'take';
		$this->assert_error( $this->bearer( $all['access_token'], 'POST', "/content/post/{$source}/conflicts", array(), $body ), 400, 'sitechorus_source_required' );
	}

	public function test_mark_up_to_date_and_pending_updates_over_the_api(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$linked = self::factory()->post->create(
			array(
				'post_title'   => 'Tomaten gießen',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Hand made.</p><!-- /wp:paragraph -->',
			)
		);

		$this->api(
			'POST',
			'/groups',
			array(),
			array(
				'members' => array(
					array(
						'kind' => 'post',
						'id'   => $source,
					),
					array(
						'kind'    => 'post',
						'id'      => $linked,
						'edition' => 'de',
					),
				),
			)
		);

		$this->assertSame( 'unknown_baseline', $this->sync_report( $source )['status'] );
		$this->assertNull( $this->sync_report( $source )['diff'] );

		// A translation not checked yet: every part is unknown, matched by key where it can be.
		$parts = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) )['segments'];
		$this->assertSame( array( 'unknown' ), array_values( array_unique( array_column( $parts, 'status' ) ) ) );
		$this->assertSame( 'Tomaten gießen', $parts[0]['existing_translation'] );
		$this->assertFalse( $parts[0]['locked'] );

		$dry = $this->data(
			$this->api(
				'POST',
				"/content/post/{$source}/mark-up-to-date",
				array(),
				array(
					'edition' => 'de',
					'dry_run' => true,
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( 'unknown_baseline', $dry['status'] );
		$this->assertCount( 2, $dry['summary'], 'What would be done, then what later changes of the original do.' );

		$marked = $this->data( $this->api( 'POST', "/content/post/{$source}/mark-up-to-date", array(), array( 'edition' => 'de' ) ) );
		$this->assertSame( 'mark_up_to_date', $marked['action'] );
		$this->assertSame( 'up_to_date', $marked['status'] );
		$this->assertSame( $linked, $marked['translation']['id'] );

		$this->add_edition( 'fr', 'French' );
		$this->assert_error( $this->api( 'POST', "/content/post/{$source}/mark-up-to-date", array(), array( 'edition' => 'fr' ) ), 409, 'sitechorus_translation_missing' );

		// "Save updates as drafts" keeps a pending update for a published translation.
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];
		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => Edition::UPDATE_DRAFT ) );
		$this->edit( $source, array( 'Patience' => 'Lots of patience' ) );
		$sync = new Sync();
		$plan = $sync->plan_update( Actor::system(), $target, true );
		$sync->apply( Actor::system(), $plan, array_fill_keys( $plan->translate, 'Viel Geduld' ), array( 'use_rule' => true ) );

		$report = $this->sync_report( $source );
		$this->assertSame( 1, $report['pending_update']['parts'] );

		// The waiting update can be read before it is applied: the prepared text next to the text now.
		$this->assertCount( 1, $report['pending_update']['texts'] );
		$this->assertSame( $plan->translate[0], $report['pending_update']['texts'][0]['key'] );
		$this->assertSame( 'Viel Geduld', $report['pending_update']['texts'][0]['text'] );
		$this->assertIsString( $report['pending_update']['texts'][0]['current'] );
		$this->assertNotSame( 'Viel Geduld', $report['pending_update']['texts'][0]['current'] );

		// Updating now needs a source: the agent made the translation last.
		$this->assert_error( $this->api( 'POST', "/content/post/{$source}/sync", array(), array( 'edition' => 'de' ) ), 400, 'sitechorus_source_required' );

		$dry = $this->data(
			$this->api(
				'POST',
				"/content/post/{$source}/sync",
				array( 'dry_run' => true ),
				array(
					'edition' => 'de',
					'pending' => 'discard',
				)
			)
		);
		$this->assertTrue( $dry['dry_run'] );
		$this->assertNotNull( $this->sync_report( $source )['pending_update'] );

		$discarded = $this->data(
			$this->api(
				'POST',
				"/content/post/{$source}/sync",
				array(),
				array(
					'edition' => 'de',
					'pending' => 'discard',
				)
			)
		);
		$this->assertSame( 'discard_pending', $discarded['action'] );
		$this->assertNull( $this->sync_report( $source )['pending_update'] );
		$this->assert_error(
			$this->api(
				'POST',
				"/content/post/{$source}/sync",
				array(),
				array(
					'edition' => 'de',
					'pending' => 'apply',
				)
			),
			404,
			'sitechorus_no_pending_update'
		);
	}
	public function test_a_decisions_dry_run_answers_where_the_translation_then_stands_as_the_real_call_does(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		// Three parts edited by hand whose original then changed: three decisions and nothing else.
		$this->edit_parts(
			$target,
			array(
				'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals',
				'blocks/2/2/li' => 'Viel Geduld',
				'blocks/4/0/p'  => 'Gieß den Boden, nicht die Pflanze.',
			)
		);
		$this->edit(
			$source,
			array(
				'A watering can with a long spout' => 'A watering can with a very long spout',
				'Patience'                         => 'Lots of patience',
				'Water the soil, not the plant.'   => 'Water the soil, never the plant.',
			)
		);
		$this->assertSame( array( 'blocks/2/0/li', 'blocks/2/2/li', 'blocks/4/0/p' ), array_column( $this->sync_report( $source )['conflicts'], 'key' ) );

		// Keeping the first leaves two decisions open.
		$dry = $this->settle( $source, 'blocks/2/0/li', 'keep', true );
		$this->assertSame( 'outdated', $dry['status'] );
		$this->assertTrue( $dry['needs_update'] );
		$this->assertSame( array( 'blocks/2/2/li', 'blocks/4/0/p' ), array_column( $dry['conflicts'], 'key' ) );
		$this->assertSame( 2, $dry['translation']['members']['de']['conflicts'] );
		$this->assertCount( 3, $dry['summary'], 'What would be done, where the translation then stands, and what the next change does.' );
		$this->assertSame( 'The German translation of "Watering tomatoes" then stays outdated, because 2 more decisions are open.', $dry['summary'][1] );
		$this->assertSame( $dry['next_change'], $dry['summary'][2] );

		$real = $this->settle( $source, 'blocks/2/0/li', 'keep', false );
		$this->assert_same_standing( $dry, $real );
		$this->assertSame( 'The German translation of "Watering tomatoes" is still outdated, because 2 more decisions are open.', $real['summary'][1] );
		$this->assertSame( $real['next_change'], $real['summary'][2] );

		// A new text for the second leaves one.
		$dry = $this->settle( $source, 'blocks/2/2/li', 'text', true, array( 'text' => 'Sehr viel Geduld' ) );
		$this->assertSame( 'The German translation of "Watering tomatoes" then stays outdated, because 1 more decision is open.', $dry['summary'][1] );

		$real = $this->settle( $source, 'blocks/2/2/li', 'text', false, array( 'text' => 'Sehr viel Geduld' ) );
		$this->assert_same_standing( $dry, $real );
		$this->assertSame( 'The German translation of "Watering tomatoes" is still outdated, because 1 more decision is open.', $real['summary'][1] );

		// The last decision of a published translation with nothing else changed: up to date.
		$dry = $this->settle( $source, 'blocks/4/0/p', 'keep', true );
		$this->assertSame( 'up_to_date', $dry['status'] );
		$this->assertFalse( $dry['needs_update'] );
		$this->assertSame( array(), $dry['conflicts'] );
		$this->assertSame( 'up_to_date', $dry['translation']['status'] );
		$this->assertSame(
			array(
				'status'        => 'up_to_date',
				'needs_update'  => false,
				'conflicts'     => 0,
				'changed_parts' => null,
			),
			array_intersect_key( $dry['translation']['members']['de'], array_flip( array( 'status', 'needs_update', 'conflicts', 'changed_parts' ) ) )
		);
		$this->assertSame( 'The German translation of "Watering tomatoes" is then up to date.', $dry['summary'][1] );
		$this->assertSame( 'outdated', $this->sync_report( $source )['status'], 'The dry run stores nothing.' );

		// WP-CLI answers the same.
		$cli = $this->conflicts_command( $source, 'blocks/4/0/p', true );
		foreach ( array( 'status', 'needs_update', 'conflicts', 'summary' ) as $field ) {
			$this->assertSame( $dry[ $field ], $cli[ $field ], $field );
		}

		$real = $this->settle( $source, 'blocks/4/0/p', 'keep', false );
		$this->assert_same_standing( $dry, $real );
		$this->assertSame( 'The German translation of "Watering tomatoes" is now up to date.', $real['summary'][1] );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );
	}

	public function test_a_draft_stays_a_draft_and_says_whether_it_still_needs_work(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$draft  = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $batch['pages'][0]['batch_id'],
					'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
					'segments'           => $this->translated( $batch['segments'] ),
				)
			)
		);
		$target = (int) $draft['translation']['id'];
		$this->assertSame( 'draft', $draft['status'] );

		// A decision and another change of the original.
		$this->edit_parts( $target, array( 'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals' ) );
		$this->edit(
			$source,
			array(
				'A watering can with a long spout' => 'A watering can with a very long spout',
				'Patience'                         => 'Lots of patience',
			)
		);

		$dry = $this->settle( $source, 'blocks/2/0/li', 'keep', true );
		$this->assertSame( 'draft', $dry['status'] );
		$this->assertTrue( $dry['needs_update'] );
		$this->assertSame( 'draft', $dry['translation']['members']['de']['status'] );
		$this->assertNull( $dry['translation']['members']['de']['changed_parts'] );
		$this->assertSame( 'The German translation of "Watering tomatoes" is a draft and then still needs work, because other parts of the original changed too.', $dry['summary'][1] );

		$real = $this->settle( $source, 'blocks/2/0/li', 'keep', false );
		$this->assert_same_standing( $dry, $real );
		$this->assertSame( 'The German translation of "Watering tomatoes" is a draft and still needs work, because other parts of the original changed too.', $real['summary'][1] );

		// The other change sent, then a new decision: the draft then matches its original.
		$changed = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$this->put_parts(
			$source,
			array(
				'batch_id'           => $changed['pages'][0]['batch_id'],
				'source_fingerprint' => $changed['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $changed['segments'] ),
			)
		);
		$this->edit_parts( $target, array( 'blocks/4/0/p' => 'Gieß den Boden, nicht die Pflanze.' ) );
		$this->edit( $source, array( 'Water the soil, not the plant.' => 'Water the soil, never the plant.' ) );

		$dry = $this->settle( $source, 'blocks/4/0/p', 'keep', true );
		$this->assertSame( 'draft', $dry['status'] );
		$this->assertFalse( $dry['needs_update'] );
		$this->assertSame( 'The German translation of "Watering tomatoes" then matches the original, but it is a draft, so visitors do not see it yet.', $dry['summary'][1] );

		$real = $this->settle( $source, 'blocks/4/0/p', 'keep', false );
		$this->assert_same_standing( $dry, $real );
		$this->assertSame( 'The German translation of "Watering tomatoes" now matches the original, but it is a draft, so visitors do not see it yet.', $real['summary'][1] );
	}

	public function test_a_removed_part_with_the_decided_parts_key_still_needs_work(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		// The first quote paragraph is removed, so the second, edited by hand and changed, takes its key.
		$this->edit_parts( $target, array( 'blocks/4/1/p' => 'Deine Tomaten danken es dir.' ) );
		$this->edit(
			$source,
			array(
				"<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->\n\n" => '',
				'Your tomatoes will thank you.' => 'Your tomatoes will really thank you.',
			)
		);

		$report = $this->sync_report( $source );
		$this->assertSame( array( 'blocks/4/0/p' ), array_column( $report['conflicts'], 'key' ) );
		$this->assertSame( array( 'blocks/4/0/p' ), array_column( $report['change_set']['removed'], 'key' ), 'The removed part had the key the decided part has now.' );

		$dry = $this->settle( $source, 'blocks/4/0/p', 'keep', true );
		$this->assertSame( 'outdated', $dry['status'] );
		$this->assertTrue( $dry['needs_update'] );
		$this->assertSame( array(), $dry['conflicts'] );
		$this->assertSame( 'The German translation of "Watering tomatoes" then stays outdated, because other parts of the original changed too.', $dry['summary'][1] );

		$real = $this->settle( $source, 'blocks/4/0/p', 'keep', false );
		$this->assert_same_standing( $dry, $real );
	}

	public function test_a_part_the_original_no_longer_has_says_where_the_translation_then_stands(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		$this->edit_parts( $target, array( 'blocks/4/1/p' => 'Deine Tomaten danken es dir.' ) );
		$this->edit( $source, array( "\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => '' ) );

		// Keeping it, and removing it with take, both settle the last decision.
		$keep = $this->settle( $source, 'removed/blocks/4/1/p', 'keep', true );
		$this->assertSame( 'up_to_date', $keep['status'] );
		$this->assertSame( 'The German translation of "Watering tomatoes" is then up to date.', $keep['summary'][1] );

		$take = $this->settle( $source, 'removed/blocks/4/1/p', 'take', true );
		$this->assertSame( 'up_to_date', $take['status'] );
		$this->assertSame( array(), $take['conflicts'] );
		$this->assertStringStartsWith( 'Remove this part from the German translation of "Watering tomatoes"', $take['summary'][0] );
		$this->assertSame( 'The German translation of "Watering tomatoes" is then up to date.', $take['summary'][1] );

		$taken = $this->settle( $source, 'removed/blocks/4/1/p', 'take', false );
		$this->assert_same_standing( $take, $taken );
		$this->assertSame( 'The German translation of "Watering tomatoes" is now up to date.', $taken['summary'][1] );
		$this->assertStringNotContainsString( 'Deine Tomaten danken es dir.', (string) get_post_field( 'post_content', $target ) );
	}

	/**
	 * Settle a decision over the API.
	 *
	 * @param int                 $source     Source post.
	 * @param string              $key        Decision key.
	 * @param string              $resolution Resolution.
	 * @param bool                $dry_run    Only report.
	 * @param array<string,mixed> $more       More fields.
	 * @return array<string,mixed>
	 */
	private function settle( int $source, string $key, string $resolution, bool $dry_run, array $more = array() ): array {
		$response = $this->api(
			'POST',
			"/content/post/{$source}/conflicts",
			$dry_run ? array( 'dry_run' => true ) : array(),
			$more + array(
				'edition'    => 'de',
				'key'        => $key,
				'resolution' => $resolution,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * A dry run of a decision answers the translation's state as its real call then does.
	 *
	 * @param array<string,mixed> $dry  Dry run.
	 * @param array<string,mixed> $real Real call.
	 */
	private function assert_same_standing( array $dry, array $real ): void {
		$this->assertTrue( $dry['dry_run'] );
		$this->assertFalse( $real['dry_run'] );
		$this->assertSame( $real['status'], $dry['status'], 'status' );
		$this->assertSame( $real['needs_update'], $dry['needs_update'], 'needs_update' );
		$this->assertSame( array_column( $real['conflicts'], 'key' ), array_column( $dry['conflicts'], 'key' ), 'conflicts' );
		$this->assertSame( $real['translation']['status'], $dry['translation']['status'], 'translation.status' );

		foreach ( array( 'status', 'needs_update', 'conflicts', 'changed_parts' ) as $field ) {
			$this->assertSame( $real['translation']['members']['de'][ $field ], $dry['translation']['members']['de'][ $field ], 'translation.members.de.' . $field );
		}
	}

	/**
	 * `wp sitechorus conflicts resolve` with `--keep`, as JSON.
	 *
	 * @param int    $source  Source post.
	 * @param string $key     Decision key.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed>
	 */
	private function conflicts_command( int $source, string $key, bool $dry_run ): array {
		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}

		ob_start();

		try {
			( new ConflictsCommand() )->resolve(
				array( (string) $source ),
				array(
					'edition' => 'de',
					'part'    => $key,
					'keep'    => true,
				) + ( $dry_run ? array( 'dry-run' => true ) : array() )
			);
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return $data;
	}
}
