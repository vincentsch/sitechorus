<?php
/**
 * A stopped automatic run whose item failed after it had saved a linked
 * draft with every part still in the original's language needs a person:
 * Needs attention lists it, in `GET /status` and on the command line, until
 * someone retries or dismisses it. A later automatic run that skipped the
 * same post without a translation of its own settles nothing.
 *
 * A full outage no longer leaves such a draft (the items wait and the run
 * pauses), so a run with UnSpar saves the draft while every part comes
 * back empty, and the test then stores that run and the later one as the
 * outage left them.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Cli\StatusCommand;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\RunProblems;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Storage\Ulid;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class StoppedRunWithDraftAttentionTest extends UnSparRunsTestCase {

	/**
	 * The original, the stopped run and its draft, as an outage left them.
	 *
	 * @return array{post:int,draft:int,run:string}
	 */
	private function stopped_run(): array {
		global $wpdb;

		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Storing insulin',
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Keep unopened pens in the fridge.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>A pen in use keeps for four weeks at room temperature.</p>\n<!-- /wp:paragraph -->",
			)
		);

		// A run saves the draft, but writes none of its parts: every one comes back empty.
		$started = $this->start_unspar( array( $post ) );
		$this->unspar->fail_segment( '#.#', 'empty_output', (int) $started['estimate']['segments'] );
		$run   = $this->work_unspar( $started['job'] );
		$item  = $run['items'][0];
		$draft = (int) $item['translation'];

		$this->assertSame( 'failed', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertGreaterThan( 0, $draft, 'The draft was saved.' );
		$this->assertSame( 'draft', get_post_status( $draft ) );
		$this->assertStringContainsString( 'Keep unopened pens in the fridge.', (string) get_post_field( 'post_content', $draft ), 'Its parts are still in English.' );
		$this->assertTrue( ( new RecordsTable() )->for_target( $draft )?->needs_update, 'Its parts are stored as added.' );

		// As the outage left it: an automatic run with UnSpar that stopped, its item failed after saving the draft.
		$finished = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		$wpdb->update(
			( new JobsTable() )->name(),
			array(
				'status'      => Job::FAILED,
				'source'      => 'unspar',
				'channel'     => Actor::CHANNEL_AUTOMATIC,
				'finished_at' => $finished,
				'updated_at'  => $finished,
			),
			array( 'job_id' => $run['id'] )
		);
		$wpdb->update(
			( new JobItemsTable() )->name(),
			array(
				'error' => (string) wp_json_encode(
					array(
						'code'    => 'sitechorus_source_failed',
						'message' => 'This part could not be translated this time. It was not charged.',
					)
				),
			),
			array( 'item_id' => $item['id'] )
		);

		// A day later an automatic run skipped the same post without a translation of its own.
		$later = (string) Ulid::generate();
		$this->assertGreaterThan( $run['id'], $later, 'The later run has the higher ID.' );
		$wpdb->insert(
			( new JobsTable() )->name(),
			array(
				'job_id'      => $later,
				'status'      => Job::DONE,
				'source'      => 'unspar',
				'channel'     => Actor::CHANNEL_AUTOMATIC,
				'editions'    => '["de"]',
				'selection'   => (string) wp_json_encode( array( 'ids' => array( $post ) ) ),
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'finished_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);
		$wpdb->insert(
			( new JobItemsTable() )->name(),
			array(
				'item_id'     => substr( $later, 0, 20 ) . '000001',
				'job_id'      => $later,
				'object_kind' => 'post',
				'source_post' => $post,
				'edition'     => 'de',
				'target_post' => 0,
				'action'      => JobItem::ACTION_NONE,
				'status'      => JobItem::SKIPPED,
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);

		return array(
			'post'  => $post,
			'draft' => $draft,
			'run'   => (string) $run['id'],
		);
	}

	/**
	 * Needs attention's rows about runs, in `GET /status` and on the
	 * command line, which must agree.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function run_rows(): array {
		$rows = static fn ( array $attention ): array => array_values( array_filter( $attention, static fn ( array $row ): bool => str_starts_with( (string) $row['kind'], 'run' ) ) );
		$api  = $rows( $this->data( $this->api( 'GET', '/status' ) )['attention'] );
		$user = get_current_user_id();

		wp_set_current_user( 0 );
		$cli = $rows( StatusCommand::report( Actor::command_line() )['attention'] );
		wp_set_current_user( $user );

		$this->assertSame( array_column( $api, 'kind' ), array_column( $cli, 'kind' ), 'WP-CLI sees the same rows.' );

		return $api;
	}

	/**
	 * Assert that Needs attention lists the run as stopped, with its item.
	 *
	 * @param string $run Run ID.
	 */
	private function assert_listed( string $run ): void {
		$rows = $this->run_rows();

		$this->assertCount( 1, $rows, (string) wp_json_encode( $rows ) );
		$this->assertSame( 'run_stopped', $rows[0]['kind'] );
		$this->assertSame( 'A run into German stopped. 1 item was not translated.', $rows[0]['sentence'] );
		$this->assertSame( 'GET /jobs/' . $run, $rows[0]['action']['api'] );
		$this->assertSame( array( $run ), array_map( static fn ( array $row ): string => $row['job']->id, ( new RunProblems() )->open() ) );
	}

	public function test_it_is_listed_until_it_is_retried(): void {
		$stopped = $this->stopped_run();

		$this->assert_listed( $stopped['run'] );

		// UnSpar is back: the retry translates the draft's parts.
		$retry = $this->work_unspar( (string) $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $stopped['run'] ) ) )['job']['id'] );

		$this->assertSame( 'done', $retry['status'], (string) wp_json_encode( $retry['items'] ) );
		$this->assertSame( $stopped['draft'], (int) $retry['items'][0]['translation'], 'The retry fills the draft the run saved.' );
		$this->assertFalse( ( new RecordsTable() )->for_target( $stopped['draft'] )?->needs_update );
		$this->assertSame( array(), $this->run_rows() );
	}

	public function test_it_is_listed_until_it_is_dismissed(): void {
		$stopped = $this->stopped_run();

		$this->assert_listed( $stopped['run'] );

		$this->assertTrue( $this->data( $this->api( 'POST', '/jobs/' . $stopped['run'] . '/dismiss', array( 'dry_run' => 'true' ) ) )['changed'] );
		$this->assert_listed( $stopped['run'] );

		$this->assertTrue( $this->data( $this->api( 'POST', '/jobs/' . $stopped['run'] . '/dismiss' ) )['changed'] );
		$this->assertSame( array(), $this->run_rows() );
		$this->assertTrue( ( new RecordsTable() )->for_target( $stopped['draft'] )?->needs_update, 'Dismissing changes nothing on the draft.' );
	}
}
