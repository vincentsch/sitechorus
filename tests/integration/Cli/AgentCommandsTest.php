<?php
/**
 * The WP-CLI commands of the agent workflow give the API's results.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\SegmentsCommand;
use SiteChorus\Cli\StatusCommand;
use SiteChorus\Content\Coverage;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\SegmentsApiTestCase;

final class AgentCommandsTest extends SegmentsApiTestCase {

	public function test_segments_get_and_apply_give_the_same_results_as_the_api(): void {
		$this->add_edition( 'fr', 'French' );
		$source = $this->format_post( 'blocks-post.html' );

		$api   = $this->fetch_all( $source, 'fr', array( 'limit' => 3 ) );
		$batch = SegmentsCommand::batch( $source, 'de', null );

		$this->assertSame( count( $api['segments'] ), count( $batch['segments'] ), 'Every page joined.' );
		$this->assertSame( array_column( $api['segments'], 'hash', 'key' ), array_column( $batch['segments'], 'hash', 'key' ) );
		$this->assertSame( $api['pages'][0]['source_fingerprint'], $batch['source_fingerprint'] );
		$this->assertNull( $batch['next_cursor'] );

		// The batch file sent back with its texts translated.
		$file = $batch;
		foreach ( $file['segments'] as $index => $part ) {
			$file['segments'][ $index ]['text'] = 'slug' === $part['key'] ? 'de-' . $part['text'] : 'DE ' . $part['text'];
		}
		$file['status'] = 'publish';

		$cli = SegmentsCommand::apply_in_chunks( $source, 'de', $file, false );
		$via = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $api['pages'][0]['batch_id'],
					'source_fingerprint' => $api['pages'][0]['source_fingerprint'],
					'segments'           => $this->translated( $api['segments'] ),
					'status'             => 'publish',
				),
				'fr'
			)
		);

		foreach ( array( 'action', 'created', 'applied', 'skipped', 'rejected', 'structure', 'structure_changes', 'status', 'needs_update' ) as $field ) {
			$this->assertSame( $via[ $field ], $cli[ $field ], $field );
		}

		$this->assertSame( 'up_to_date', $cli['status'] );
	}

	public function test_apply_sends_more_than_200_parts_in_chunks_of_one_batch(): void {
		$blocks = '';
		for ( $i = 1; $i <= 210; $i++ ) {
			$blocks .= "<!-- wp:paragraph -->\n<p>Paragraph number {$i}.</p>\n<!-- /wp:paragraph -->\n\n";
		}

		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Long',
				'post_status'  => 'publish',
				'post_content' => $blocks,
			)
		);

		$batch = SegmentsCommand::batch( $source, 'de', null );
		$this->assertGreaterThan( 200, count( $batch['segments'] ) );

		foreach ( $batch['segments'] as $index => $part ) {
			$batch['segments'][ $index ]['text'] = 'slug' === $part['key'] ? 'lang' : 'DE ' . $part['text'];
		}

		$all = count( $batch['segments'] );
		$dry = SegmentsCommand::apply_in_chunks( $source, 'de', $batch + array( 'status' => 'publish' ), true );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( 'missing', $this->sync_report( $source )['status'] );
		$this->assertSame( array( 'Create a published German translation of "Long".', "Apply {$all} parts." ), $dry['summary'], 'One summary that counts every chunk.' );

		$result = SegmentsCommand::apply_in_chunks( $source, 'de', $batch + array( 'status' => 'publish' ), false );

		$this->assertTrue( $result['created'] );
		$this->assertCount( $all, $result['applied'] );
		$this->assertSame( array(), $result['rejected'] );
		$this->assertSame( 'up_to_date', $result['status'] );
		$this->assertNull( $result['next_step'], 'Published as asked.' );
		$this->assertSame( array( 'Created a published German translation of "Long".', "Applied {$all} parts." ), $result['summary'] );

		// The original loses a paragraph: every part sent again counts that removal once, in a dry run too.
		$this->edit( $source, array( "<!-- wp:paragraph -->\n<p>Paragraph number 210.</p>\n<!-- /wp:paragraph -->\n\n" => '' ) );
		$again = SegmentsCommand::batch( $source, 'de', null );
		$this->assertGreaterThan( 200, count( $again['segments'] ) );
		foreach ( $again['segments'] as $index => $part ) {
			$again['segments'][ $index ]['text'] = 'DE ' . $part['text'];
		}
		$sent = count( $again['segments'] );

		$dry = SegmentsCommand::apply_in_chunks( $source, 'de', $again, true );
		$this->assertSame(
			array(
				'removed' => 1,
				'moved'   => 0,
				'markup'  => 0,
			),
			$dry['structure_changes']
		);
		$this->assertSame( array( "Apply {$sent} parts.", 'Remove 1 part the original no longer has.' ), $dry['summary'] );

		$updated = SegmentsCommand::apply_in_chunks( $source, 'de', $again, false );
		$this->assertSame( 1, $updated['structure_changes']['removed'] );
		$this->assertSame( array( "Applied {$sent} parts.", 'Removed 1 part the original no longer has.' ), $updated['summary'] );
		$this->assertSame( 'up_to_date', $updated['status'] );

		// Without a status the first chunk creates a draft, and the joined answer keeps its next step.
		$other = self::factory()->post->create(
			array(
				'post_title'   => 'Longer',
				'post_status'  => 'publish',
				'post_content' => $blocks,
			)
		);
		$parts = SegmentsCommand::batch( $other, 'de', null );

		foreach ( $parts['segments'] as $index => $part ) {
			$parts['segments'][ $index ]['text'] = 'slug' === $part['key'] ? 'laenger' : 'DE ' . $part['text'];
		}

		$draft = SegmentsCommand::apply_in_chunks( $other, 'de', $parts, false );
		$this->assertTrue( $draft['created'] );
		$this->assertSame( 'draft', $draft['translation']['post_status'] );
		$this->assertSame( array( 'Created a German draft of "Longer" and linked it as its translation.', sprintf( 'Applied %d parts.', count( $parts['segments'] ) ) ), $draft['summary'] );
		$this->assertStringStartsWith( 'Visitors do not see drafts.', (string) ( $draft['next_step']['text'] ?? '' ) );
		$this->assertSame( array(), $draft['rejected'], 'The second chunk applies to the draft the first made.' );

		// A status for what exists is a change, named once, however many chunks there are.
		$dry = SegmentsCommand::apply_in_chunks( $other, 'de', $parts + array( 'status' => 'publish' ), true );
		$this->assertSame( array( true, array( 'Change the status of the German translation to "Published".' ) ), array( $dry['changed'], array_slice( $dry['summary'], 1 ) ) );
		$public = SegmentsCommand::apply_in_chunks( $other, 'de', $parts + array( 'status' => 'publish' ), false );
		$this->assertSame( array( true, array( 'Changed the status of the German translation to "Published".' ) ), array( $public['changed'], array_slice( $public['summary'], 1 ) ) );
		$back = SegmentsCommand::apply_in_chunks(
			$other,
			'de',
			array(
				'segments' => array(),
				'status'   => 'draft',
			),
			false
		);
		$this->assertSame( array( true, array( 'Applied 0 parts.', 'Changed the status of the German translation to "Draft".' ) ), array( $back['changed'], $back['summary'] ) );
	}

	public function test_a_file_whose_parts_all_fail_is_refused_like_the_api(): void {
		$source = $this->format_post( 'blocks-post.html' );

		try {
			SegmentsCommand::apply_in_chunks(
				$source,
				'de',
				array(
					'batch_id' => 'x',
					'segments' => array(
						array(
							'key'  => 'title',
							'hash' => 'sha256:' . str_repeat( '2', 64 ),
							'text' => 'Tomaten',
						),
					),
				),
				false
			);
			$this->fail( 'Applied.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_segments_rejected', $error->error_code );
			$this->assertSame( 'sitechorus_source_changed', $error->details['rejected'][0]['code'] );
		}
	}

	public function test_a_malformed_file_is_refused_with_every_problem_and_changes_nothing(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$batch  = SegmentsCommand::batch( $source, 'de', null );
		$valid  = array(
			'key'  => 'title',
			'hash' => $batch['segments'][0]['hash'],
			'text' => 'Tomaten',
		);

		$files = array(
			'segments not a list'  => array( 'segments' => 'invalid' ),
			'no segments'          => array( 'batch_id' => 'x' ),
			'a part not an object' => array( 'segments' => array( $valid, 'x' ) ),
			'a bad status'         => array(
				'segments' => array( $valid ),
				'status'   => 'live',
			),
		);

		foreach ( $files as $name => $file ) {
			try {
				SegmentsCommand::apply_in_chunks( $source, 'de', $file, false );
				$this->fail( "Applied: {$name}." );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_invalid_parameter', $error->error_code, $name );
				$this->assertNotEmpty( $error->details['errors'], $name );
			}
		}

		// A file of more than one request: a problem in the second chunk stops the first too.
		$many = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$many[] = array( 'key' => 'part-' . $i ) + $valid;
		}
		$many[] = array( 'key' => 'excerpt' );

		try {
			SegmentsCommand::apply_in_chunks( $source, 'de', array( 'segments' => $many ), false );
			$this->fail( 'Applied.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( array( 'segments[200]' ), array_column( $error->details['errors'], 'field' ) );
		}

		$this->assertSame( 'missing', $this->sync_report( $source )['status'], 'No translation was created.' );
	}

	public function test_status_sums_the_coverage_per_language(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$this->translate_over_api( $source );
		$this->format_post( 'classic-page.html', 'Our allotment', 'page' );

		$editions = array_column( StatusCommand::editions( ( new Coverage() )->rows( Actor::command_line() ) ), null, 'edition' );

		$this->assertSame( 1, $editions['de']['up_to_date'] );
		$this->assertSame( 1, $editions['de']['missing'] - $this->terms_missing() );
		$this->assertStringStartsWith( 'German (live): 1 up to date, 0 outdated, ', $editions['de']['summary'] );
		$this->assertTrue( $editions['en']['main'] );
	}

	public function test_mark_all_and_coverage_on_the_command_line_give_the_new_fields(): void {
		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}

		foreach ( array( 'Watering tomatoes', 'Sowing beans' ) as $title ) {
			$original = self::factory()->post->create(
				array(
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			);
			$german   = \SiteChorus\Editions\EditionContext::creating_in( 'de', fn () => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
			( new \SiteChorus\Content\TranslationGroups() )->link(
				Actor::system(),
				'post',
				array(
					array( 'id' => $original ),
					array( 'id' => $german ),
				)
			);
		}

		$marked = $this->printed(
			static fn () => ( new \SiteChorus\Cli\MarkUpToDateCommand() )(
				array(),
				array(
					'edition'         => 'de',
					'all-not-checked' => true,
				)
			)
		);
		$this->assertSame( 2, $marked['marked'] );
		$this->assertArrayHasKey( 'translation_id', $marked['items'][0] );

		$lines = array_values( array_filter( ( new \SiteChorus\Storage\ActivityLog() )->recent( Actor::system(), 20 ), static fn ( array $entry ): bool => in_array( $entry['action'], array( 'marked_up_to_date', 'marked_all_up_to_date' ), true ) ) );
		$this->assertSame( array( 'marked_all_up_to_date' ), array_column( $lines, 'action' ), 'One line for the whole command.' );
		$this->assertSame( 'cli', $lines[0]['channel'] );

		$coverage = $this->printed( static fn () => ( new \SiteChorus\Cli\CoverageCommand() )( array(), array() ) );
		$this->assertSame( ( new Coverage() )->counted(), $coverage['counted'] );
	}

	/**
	 * Run a command and decode the JSON it printed.
	 *
	 * @param callable $command The command.
	 * @return array<string,mixed>
	 */
	private function printed( callable $command ): array {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		$data = json_decode( $output, true );
		$this->assertIsArray( $data, $output );

		return $data;
	}

	/**
	 * Terms without a German translation.
	 *
	 * @return int
	 */
	private function terms_missing(): int {
		foreach ( ( new Coverage() )->rows( Actor::command_line() ) as $row ) {
			if ( 'de' === $row['edition'] && 'term' === $row['kind'] ) {
				return $row['missing'];
			}
		}

		return 0;
	}
}
