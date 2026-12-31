<?php
/**
 * The segments workflow over the API, per content format.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Tests\Support\SegmentsApiTestCase;

final class SegmentsWorkflowTest extends SegmentsApiTestCase {

	/**
	 * Formats with an edit of their original. Markdown runs with Githuber
	 * MD active, in `MarkdownSegmentsWorkflowTest`.
	 *
	 * @return array<string,array{0:string,1:array<string,string>}>
	 */
	public function formats(): array {
		return array(
			'blocks'     => array( 'blocks-post.html', array( 'A watering can with a long spout' => 'A watering can with a very long spout' ) ),
			'classic'    => array( 'classic-page.html', array( 'Everyone is welcome on Saturdays.' => 'Everyone is welcome on Saturdays and Sundays.' ) ),
			'livecanvas' => array( 'livecanvas-page.html', array( 'We bring the plants and put them in the ground.' => 'We bring the plants and put them in the ground for you.' ) ),
		);
	}

	/**
	 * @dataProvider formats
	 *
	 * @param string               $fixture Fixture file.
	 * @param array<string,string> $edit    Edit of the original.
	 */
	public function test_the_documented_workflow_works_step_by_step( string $fixture, array $edit ): void {
		$this->run_workflow( $fixture, $edit );
	}

	public function test_parts_that_leave_a_new_translation_as_a_draft_say_how_to_publish_it(): void {
		$source = $this->format_post( 'blocks-post.html', 'Contact' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$body   = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		);
		$route  = array(
			'method' => 'PUT',
			'path'   => "/content/post/{$source}/translations/de/segments",
		);

		// The dry run says what visitors would get, after the summary that stays as it was.
		$dry = $this->data( $this->put_parts( $source, $body, 'de', array( 'dry_run' => 'true' ) ) );
		$this->assertTrue( $dry['created'] );
		$this->assertSame( 'Create a German draft of "Contact" and link it as its translation.', $dry['summary'][0] );
		$this->assertSame(
			array(
				'text' => 'Visitors do not see drafts. To publish the new German translation, send the parts with the status "publish" (on the command line: --status publish).',
				'api'  => $route,
			),
			$dry['next_step']
		);

		// The real call says it again for what it made, and names no command: the plugin does not know the file.
		$made = $this->data( $this->put_parts( $source, $body ) );
		$this->assertTrue( $made['created'] );
		$this->assertSame( 'draft', $made['translation']['post_status'] );
		$this->assertSame(
			array(
				'text' => 'Visitors do not see drafts. To publish it, send the same parts again with the status "publish" (on the command line: the same command with --status publish).',
				'api'  => $route,
			),
			$made['next_step']
		);

		// Parts for the translation that exists now add nothing.
		$this->assertNull( $this->data( $this->put_parts( $source, $body, 'de', array( 'dry_run' => 'true' ) ) )['next_step'] );

		// A request that names a status chose it, so there is nothing to add.
		foreach ( array( 'publish', 'draft' ) as $index => $status ) {
			$other = $this->format_post( 'classic-page.html', 'Visiting ' . $index );
			$parts = $this->fetch_all( $other, 'de', array( 'limit' => 200 ) );
			$sent  = array(
				'batch_id'           => $parts['pages'][0]['batch_id'],
				'source_fingerprint' => $parts['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $parts['segments'] ),
				'status'             => $status,
			);

			$this->assertNull( $this->data( $this->put_parts( $other, $sent, 'de', array( 'dry_run' => 'true' ) ) )['next_step'], $status );
			$this->assertNull( $this->data( $this->put_parts( $other, $sent ) )['next_step'], $status );
		}

		// An original that is not published gives a draft visitors could not see anyway.
		$unpublished = $this->format_post( 'classic-page.html', 'Prices' );
		wp_update_post(
			array(
				'ID'          => $unpublished,
				'post_status' => 'draft',
			)
		);
		$parts = $this->fetch_all( $unpublished, 'de', array( 'limit' => 200 ) );
		$this->assertNull(
			$this->data(
				$this->put_parts(
					$unpublished,
					array(
						'batch_id'           => $parts['pages'][0]['batch_id'],
						'source_fingerprint' => $parts['pages'][0]['source_fingerprint'],
						'segments'           => $this->translated( $parts['segments'] ),
					)
				)
			)['next_step']
		);
	}

	/**
	 * Every part of a post, translated, with its batch and fingerprint.
	 *
	 * @param int                 $source Original.
	 * @param array<string,mixed> $more   More request fields, such as `status`.
	 * @return array<string,mixed>
	 */
	private function all_parts( int $source, array $more = array() ): array {
		$batch = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );

		return array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		) + $more;
	}

	public function test_the_real_call_says_what_its_parts_did(): void {
		// A new draft: the request named no status. The dry run's sentences stay as they were.
		$contact = $this->format_post( 'classic-page.html', 'Contact' );
		$body    = $this->all_parts( $contact );
		$count   = count( $body['segments'] );
		$this->assertSame(
			array( 'Create a German draft of "Contact" and link it as its translation.', "Apply {$count} parts." ),
			$this->data( $this->put_parts( $contact, $body, 'de', array( 'dry_run' => 'true' ) ) )['summary']
		);
		$made = $this->data( $this->put_parts( $contact, $body ) );
		$this->assertSame( array( 'Created a German draft of "Contact" and linked it as its translation.', "Applied {$count} parts." ), $made['summary'] );
		$this->assertSame( 'DE Contact', $made['translation']['members']['de']['title'], 'The answer names the new version by its title.' );

		// A new published translation.
		$visiting = $this->format_post( 'classic-page.html', 'Visiting' );
		$body     = $this->all_parts( $visiting, array( 'status' => 'publish' ) );
		$this->assertSame( 'Create a published German translation of "Visiting".', $this->data( $this->put_parts( $visiting, $body, 'de', array( 'dry_run' => 'true' ) ) )['summary'][0] );
		$this->assertSame( array( 'Created a published German translation of "Visiting".', "Applied {$count} parts." ), $this->data( $this->put_parts( $visiting, $body ) )['summary'] );

		// A private original caps the new translation's status, and the sentence names it.
		$prices = $this->format_post( 'classic-page.html', 'Prices' );
		wp_update_post(
			array(
				'ID'          => $prices,
				'post_status' => 'private',
			)
		);
		$capped = $this->data( $this->put_parts( $prices, $this->all_parts( $prices, array( 'status' => 'publish' ) ) ) );
		$this->assertSame( 'private', $capped['translation']['post_status'] );
		$this->assertSame( 'Created a German translation of "Prices" and linked it as its translation. Its status is "Private", like its original.', $capped['summary'][0] );

		// An existing translation: a part edited by hand, a stale part, a changed part, one removed and two swapped in the original.
		$source = $this->format_post( 'blocks-post.html', 'Watering' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];
		$this->edit_parts( $target, array( 'blocks/2/0/li' => 'Eine Gießkanne mit langem Hals' ) );
		$this->edit(
			$source,
			array(
				'A watering can with a long spout' => 'A watering can with a very long spout',
				'Patience'                         => 'Lots of patience',
				'Top it up in July'                => 'Top it up in late July',
				"<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->" => "<!-- wp:paragraph -->\n<p>Your tomatoes will thank you.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->",
				"\n\n<!-- wp:paragraph -->\n<p>Questions? Write to <a href=\"mailto:beds@garden.example\">beds@garden.example</a> or read https://garden.example/faq.</p>\n<!-- /wp:paragraph -->" => '',
			)
		);

		$changed = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$batch   = $changed['pages'][0];
		$by_text = array_column( $changed['segments'], null, 'text' );
		$parts   = array(
			array(
				'key'  => $by_text['Lots of patience']['key'],
				'hash' => $by_text['Lots of patience']['hash'],
				'text' => 'Viel Geduld',
			),
			array(
				'key'  => $by_text['Top it up in late July']['key'],
				'hash' => 'sha256:' . str_repeat( 'a', 64 ),
				'text' => 'Ende Juli auffüllen',
			),
			array(
				'key'  => $by_text['A watering can with a very long spout']['key'],
				'hash' => $by_text['A watering can with a very long spout']['hash'],
				'text' => 'Eine Gießkanne mit sehr langem Hals',
			),
		);
		$body    = array(
			'batch_id'           => $batch['batch_id'],
			'source_fingerprint' => $batch['source_fingerprint'],
			'segments'           => $parts,
		);

		$dry = $this->data( $this->put_parts( $source, $body, 'de', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( 1, $dry['structure_changes']['removed'], (string) wp_json_encode( $dry ) );
		$moved = $dry['structure_changes']['moved'];
		$this->assertGreaterThan( 0, $moved );
		$this->assertSame(
			array(
				'Apply 1 part.',
				'Keep 1 part that was edited by hand.',
				'Reject 1 part; see rejected for why.',
				'Remove 1 part the original no longer has.',
				1 === $moved ? 'Move 1 part to where the original now has it.' : "Move {$moved} parts to where the original now has them.",
			),
			$dry['summary']
		);

		$done = $this->data( $this->put_parts( $source, $body ) );
		$this->assertSame( array( $parts[0]['key'] ), $done['applied'] );
		$this->assertSame( array( $parts[2]['key'] ), array_column( $done['skipped'], 'key' ) );
		$this->assertSame( array( $parts[1]['key'] ), array_column( $done['rejected'], 'key' ) );
		$this->assertSame( 'applied', $done['structure'] );
		$this->assertSame(
			array(
				'Applied 1 part.',
				'Kept 1 part that was edited by hand.',
				'Rejected 1 part; see rejected for why.',
				'Removed 1 part the original no longer has.',
				1 === $moved ? 'Moved 1 part to where the original now has it.' : "Moved {$moved} parts to where the original now has them.",
			),
			$done['summary']
		);
		$this->assertNull( $done['next_step'] );

		// Left for later without a fingerprint.
		$this->edit( $source, array( 'Spread it thinly' => 'Spread it very thinly' ) );
		$this->edit( $source, array( "\n\n<!-- wp:paragraph -->\n<p>Water the soil, not the plant.</p>\n<!-- /wp:paragraph -->" => '' ) );
		$later  = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$thinly = array_column( $later['segments'], null, 'text' )['Spread it very thinly'];
		$this->assertSame(
			array( 'Applied 1 part.', 'Left what was removed, moved or changed outside the texts for later: send source_fingerprint to apply it.' ),
			$this->data(
				$this->put_parts(
					$source,
					array(
						'batch_id' => $later['pages'][0]['batch_id'],
						'segments' => array(
							array(
								'key'  => $thinly['key'],
								'hash' => $thinly['hash'],
								'text' => 'Sehr dünn verteilen',
							),
						),
					)
				)
			)['summary']
		);
	}

	public function test_the_same_parts_sent_again_with_publish_publish_the_draft_and_its_slug_part_is_ignored(): void {
		$source = $this->format_post( 'blocks-post.html', 'Contact' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$parts  = array();

		foreach ( $this->translated( $batch['segments'] ) as $part ) {
			// A slug that the translated title would not give, so the draft must keep the one sent.
			$parts[] = 'slug' === $part['key'] ? array( 'text' => 'kontaktseite' ) + $part : $part;
		}

		$body = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $parts,
		);

		$this->assertContains( 'slug', array_column( $parts, 'key' ), 'A batch fetched before the translation exists has the slug.' );

		$made   = $this->data( $this->put_parts( $source, $body ) );
		$target = (int) $made['translation']['id'];
		$slug   = (string) get_post_field( 'post_name', $target );

		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertContains( 'slug', $made['applied'] );
		$this->assertSame( 'kontaktseite', $slug, 'A draft keeps the slug it was sent.' );

		// The dry run of sending them again with "publish" leaves the slug out quietly.
		$preview = $this->data( $this->put_parts( $source, $body + array( 'status' => 'publish' ), 'de', array( 'dry_run' => 'true' ) ) );
		$this->assertSame( array(), $preview['rejected'] );
		$this->assertSame( array(), $preview['skipped'] );
		$this->assertNotContains( 'slug', $preview['applied'] );
		$this->assertSame( 'draft', get_post_status( $target ) );

		$published = $this->data( $this->put_parts( $source, $body + array( 'status' => 'publish' ) ) );

		$this->assertSame( array(), $published['rejected'] );
		$this->assertSame( array(), $published['skipped'] );
		$this->assertNotContains( 'slug', $published['applied'] );
		$this->assertSame( count( $parts ) - 1, count( $published['applied'] ), 'Every other part is applied again.' );
		$this->assertFalse( $published['created'] );
		$this->assertNull( $published['next_step'] );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( 'up_to_date', $published['status'] );
		clean_post_cache( $target );
		$this->assertSame( $slug, (string) get_post_field( 'post_name', $target ), 'The translation keeps its address.' );

		// A slug part alone for an existing translation is no refused request: there is nothing to apply.
		$slug_only = $this->put_parts(
			$source,
			array(
				'batch_id' => $batch['pages'][0]['batch_id'],
				'segments' => array_values( array_filter( $parts, static fn ( array $part ): bool => 'slug' === $part['key'] ) ),
			)
		);
		$this->assertSame( 200, $slug_only->get_status(), (string) wp_json_encode( $slug_only->get_data() ) );
		$this->assertSame( array(), $this->data( $slug_only )['applied'] );
		$this->assertSame( array(), $this->data( $slug_only )['rejected'] );
		$this->assertSame( $slug, (string) get_post_field( 'post_name', $target ) );
	}

	public function test_term_parts_never_carry_a_next_step(): void {
		$term  = self::factory()->category->create( array( 'name' => 'Garden' ) );
		$batch = $this->data( $this->api( 'GET', "/content/term/{$term}/segments", array( 'edition' => 'de' ) ) );
		$body  = array(
			'batch_id' => $batch['batch_id'],
			'segments' => $this->translated( $batch['segments'] ),
		);

		$dry = $this->data( $this->api( 'PUT', "/content/term/{$term}/translations/de/segments", array( 'dry_run' => 'true' ), $body ) );
		$this->assertTrue( $dry['created'] );
		$this->assertArrayHasKey( 'next_step', $dry );
		$this->assertNull( $dry['next_step'] );

		$made = $this->data( $this->api( 'PUT', "/content/term/{$term}/translations/de/segments", array(), $body ) );
		$this->assertTrue( $made['created'] );
		$this->assertNull( $made['next_step'] );
	}

	public function test_a_term_has_parts_but_no_sync_state(): void {
		$term = self::factory()->category->create(
			array(
				'name'        => 'Garden',
				'description' => '',
			)
		);

		$batch = $this->data( $this->api( 'GET', "/content/term/{$term}/segments", array( 'edition' => 'de' ) ) );
		$this->assertSame( array( 'name', 'slug' ), array_column( $batch['segments'], 'key' ) );

		$error = $this->assert_error( $this->api( 'GET', "/content/term/{$term}/sync", array( 'edition' => 'de' ) ), 409, 'sitechorus_segments_unsupported' );
		$this->assertSame( 'GET', $error['data']['next_step']['api']['method'] );
	}

	public function test_a_source_change_between_pages_is_refused_with_the_restart_step(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$first  = $this->data(
			$this->api(
				'GET',
				"/content/post/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => 3,
				)
			)
		);

		$this->assertNotNull( $first['next_cursor'] );

		$this->edit( $source, array( 'Patience' => 'Lots of patience' ) );

		$error = $this->assert_error(
			$this->api(
				'GET',
				"/content/post/{$source}/segments",
				array(
					'edition' => 'de',
					'limit'   => 3,
					'cursor'  => $first['next_cursor'],
				)
			),
			409,
			'sitechorus_source_changed'
		);
		$this->assertSame( 'Fetch the parts again from the first page.', $error['data']['next_step']['text'] );
		$this->assertNotSame( $first['source_fingerprint'], $error['data']['details']['source_fingerprint'] );

		$this->assert_error(
			$this->api(
				'GET',
				"/content/post/{$source}/segments",
				array(
					'edition' => 'de',
					'only'    => 'changed',
					'cursor'  => $first['next_cursor'],
				)
			),
			400,
			'sitechorus_invalid_cursor'
		);
	}

	public function test_applying_each_page_before_fetching_the_next_skips_no_part(): void {
		$source = $this->format_post( 'classic-page.html' );
		$all    = array_column( $this->fetch_all( $source, 'de', array( 'limit' => 200 ) )['segments'], 'key' );
		$seen   = array();
		$cursor = null;

		do {
			$page = $this->data(
				$this->api(
					'GET',
					"/content/post/{$source}/segments",
					array(
						'edition' => 'de',
						'limit'   => 3,
					) + ( null === $cursor ? array() : array( 'cursor' => $cursor ) )
				)
			);
			$seen = array_merge( $seen, array_column( $page['segments'], 'key' ) );

			// The first page creates the translation, so the slug is no longer listed afterwards.
			$applied = $this->put_parts(
				$source,
				array(
					'batch_id'           => $page['batch_id'],
					'source_fingerprint' => $page['source_fingerprint'],
					'segments'           => $this->translated( $page['segments'] ),
					'status'             => 'publish',
				)
			);
			$this->assertSame( 200, $applied->get_status(), (string) wp_json_encode( $applied->get_data() ) );

			$cursor = $page['next_cursor'];
		} while ( null !== $cursor );

		$this->assertSame( $all, $seen, 'Every part came exactly once.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );

		// The same with a filter whose matches shrink as parts arrive.
		$other  = $this->format_post( 'blocks-post.html' );
		$all    = array_column( $this->fetch_all( $other, 'de', array( 'limit' => 200 ) )['segments'], 'key' );
		$seen   = array();
		$cursor = null;

		do {
			$page = $this->data(
				$this->api(
					'GET',
					"/content/post/{$other}/segments",
					array(
						'edition' => 'de',
						'limit'   => 4,
						'only'    => 'missing',
					) + ( null === $cursor ? array() : array( 'cursor' => $cursor ) )
				)
			);
			$seen = array_merge( $seen, array_column( $page['segments'], 'key' ) );
			$this->put_parts(
				$other,
				array(
					'batch_id'           => $page['batch_id'],
					'source_fingerprint' => $page['source_fingerprint'],
					'segments'           => $this->translated( $page['segments'] ),
					'status'             => 'publish',
				)
			);
			$cursor = $page['next_cursor'];
		} while ( null !== $cursor );

		$this->assertSame( $all, $seen );
		$this->assertSame( 'up_to_date', $this->sync_report( $other )['status'] );
	}

	public function test_a_post_with_windows_line_endings_is_up_to_date_after_one_apply_with_unix_line_endings(): void {
		$source = $this->format_post( 'classic-crlf-post.html', 'Our allotment' );
		$this->assertStringContainsString( "\r\n\r\n", (string) get_post_field( 'post_content', $source ) );

		$batch = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$parts = array();

		foreach ( $this->translated( $batch['segments'] ) as $part ) {
			// Agents and JSON tools write line breaks as "\n".
			$part['text'] = str_replace( "\r\n", "\n", $part['text'] );
			$parts[]      = $part;
		}

		$body    = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $parts,
			'status'             => 'publish',
		);
		$applied = $this->data( $this->put_parts( $source, $body ) );

		$this->assertSame( array(), $applied['rejected'] );
		$this->assertSame( 'up_to_date', $applied['status'], (string) wp_json_encode( $this->sync_report( $source ) ) );

		$target  = (int) $applied['translation']['id'];
		$content = (string) get_post_field( 'post_content', $target );

		$content_parts = array_filter( $parts, static fn ( array $part ): bool => str_contains( $part['key'], '/' ) );
		$this->assertSame( count( $content_parts ), substr_count( $content, 'DE ' ), 'Each part is in the translation once.' );

		foreach ( array( 'Our allotment opened in spring', 'Everyone is welcome on Saturdays.', 'Come by the shed at nine.', 'Bring gloves if you have them.' ) as $paragraph ) {
			$this->assertSame( 1, substr_count( $content, $paragraph ), $paragraph );
		}

		$this->assertSame( 0, preg_match( '/(?<!\r)\n/', $content ), 'The translation keeps the line endings of its original.' );

		$report = $this->sync_report( $source );
		$this->assertSame( 'up_to_date', $report['status'] );
		$this->assertSame( array(), $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) )['segments'] );

		// The same texts again change nothing.
		$again = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$this->put_parts(
			$source,
			array(
				'batch_id'           => $again['pages'][0]['batch_id'],
				'source_fingerprint' => $again['pages'][0]['source_fingerprint'],
				'segments'           => $parts,
			)
		);
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );
	}

	public function test_a_part_split_by_an_added_blank_line_is_reported_and_never_written_twice(): void {
		$source = $this->format_post( 'classic-page.html', 'Our allotment' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$parts  = $this->translated( $batch['segments'] );
		$split  = null;

		foreach ( $parts as $index => $part ) {
			if ( str_starts_with( $part['text'], 'DE We grow vegetables' ) ) {
				$parts[ $index ]['text'] = str_replace( ' Everyone', "\n\nEveryone", $part['text'] );
				$split                   = $part['key'];
			}
		}

		$this->assertNotNull( $split );

		$body    = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $parts,
			'status'             => 'publish',
		);
		$applied = $this->data( $this->put_parts( $source, $body ) );

		$this->assertNotContains( $split, $applied['applied'] );
		$this->assertSame( array( $split ), array_column( $applied['rejected'], 'key' ) );
		$this->assertSame( 'sitechorus_part_not_kept', $applied['rejected'][0]['code'] );
		$this->assertSame( 'outdated', $applied['status'] );

		$target  = (int) $applied['translation']['id'];
		$content = (string) get_post_field( 'post_content', $target );
		$this->assertSame( 1, substr_count( $content, 'Everyone is welcome on Saturdays.' ) );

		// Sending it again never adds it a second time.
		$again    = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );
		$body     = array(
			'batch_id'           => $again['pages'][0]['batch_id'],
			'source_fingerprint' => $again['pages'][0]['source_fingerprint'],
			'segments'           => array_values( array_filter( $parts, static fn ( array $part ): bool => $part['key'] === $split ) ),
		);
		$response = $this->put_parts( $source, $body );
		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 1, substr_count( (string) get_post_field( 'post_content', $target ), 'Everyone is welcome on Saturdays.' ) );

		// A status sent along is given, and the answer says so.
		$response = $this->put_parts( $source, $body + array( 'status' => 'draft' ) );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertTrue( $this->data( $response )['changed'] );
		$this->assertSame( array( 'sitechorus_part_not_kept' ), array_column( $this->data( $response )['rejected'], 'code' ) );
		$this->assertSame( $content, (string) get_post_field( 'post_content', $target ) );
	}
}
