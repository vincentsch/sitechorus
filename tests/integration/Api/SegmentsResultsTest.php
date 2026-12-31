<?php
/**
 * Per-part results of sending parts back.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Tests\Support\SegmentsApiTestCase;

final class SegmentsResultsTest extends SegmentsApiTestCase {

	public function test_each_problem_lands_in_its_list_with_its_code_and_the_rest_is_applied(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $source )['translation']['id'];

		// A person edits one part of the translation; the original's first paragraph changes later.
		$this->edit_parts( $target, array( 'blocks/2/0/li' => 'Eine Gießkanne mit sehr langem Hals' ) );
		$batch = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$parts = array_column( $batch['segments'], null, 'key' );
		$this->edit( $source, array( 'not at noon' => 'never at noon' ) );

		$this->assertTrue( $parts['blocks/2/0/li']['locked'] );

		$response = $this->put_parts(
			$source,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => array(
					array(
						'key'  => 'title',
						'hash' => $parts['title']['hash'],
						'text' => 'Tomaten richtig gießen',
					),
					array(
						'key'  => 'blocks/1/p',
						'hash' => $parts['blocks/1/p']['hash'],
						'text' => 'DE Gieße am <1>Morgen</1>.',
					),
					array(
						'key'  => 'blocks/0/h2',
						'hash' => $parts['blocks/0/h2']['hash'],
						'text' => 'Tomaten richtig gießen, ohne Markierung',
					),
					array(
						'key'  => 'blocks/2/0/li',
						'hash' => $parts['blocks/2/0/li']['hash'],
						'text' => 'Eine Gießkanne',
					),
					array(
						'key'         => 'blocks/2/2/li',
						'hash'        => $parts['blocks/2/2/li']['hash'],
						'text'        => 'Geduld',
						'target_hash' => 'sha256:' . str_repeat( '0', 64 ),
					),
					array(
						'key'  => 'blocks/99/p',
						'hash' => $parts['title']['hash'],
						'text' => 'Weg',
					),
				),
			)
		);
		$data     = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( 'title' ), $data['applied'] );
		$this->assertSame( array( 'blocks/2/0/li' ), array_column( $data['skipped'], 'key' ) );
		$this->assertSame( 'sitechorus_segment_locked', $data['skipped'][0]['code'] );
		$this->assertSame( 'Eine Gießkanne mit sehr langem Hals', $data['skipped'][0]['text'] );
		$this->assertStringContainsString( '--part blocks/2/0/li --keep', $data['skipped'][0]['next_step']['cli'] );

		$rejected = array_column( $data['rejected'], null, 'key' );
		$this->assertSame(
			array(
				'blocks/1/p'    => 'sitechorus_source_changed',
				'blocks/0/h2'   => 'sitechorus_placeholder_mismatch',
				'blocks/99/p'   => 'sitechorus_unknown_segment',
				'blocks/2/2/li' => 'sitechorus_target_changed',
			),
			array_column( $data['rejected'], 'code', 'key' )
		);
		$this->assertMatchesRegularExpression( '/^sha256:[0-9a-f]{64}$/', $rejected['blocks/1/p']['current_hash'] );
		$this->assertNotSame( $parts['blocks/1/p']['hash'], $rejected['blocks/1/p']['current_hash'] );
		$this->assertSame( 'missing', $rejected['blocks/0/h2']['problems'][0]['problem'] );
		$this->assertSame( $parts['blocks/2/2/li']['target_hash'], $rejected['blocks/2/2/li']['current_hash'] );
		$this->assertSame( "sitechorus segments get {$source} --edition de --only changed --json", $rejected['blocks/1/p']['next_step']['cli'] );
		$this->assertSame( 'https://www.sitechorus.com/docs/api/errors/#sitechorus_unknown_segment', $rejected['blocks/99/p']['next_step']['docs'] );
		$this->assertSame( 'stale', $data['structure'], 'The original changed after the batch was fetched.' );

		$this->assertSame( 'Tomaten richtig gießen', get_post_field( 'post_title', $target ) );
		$this->assertStringContainsString( 'Eine Gießkanne mit sehr langem Hals', (string) get_post_field( 'post_content', $target ) );
		$this->assertStringContainsString( 'DE Patience', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_a_slug_over_200_characters_is_rejected_and_the_rest_creates_the_translation(): void {
		$source = $this->format_post( 'classic-page.html' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$parts  = array_column( $batch['segments'], null, 'key' );

		$this->assertSame( 200, $parts['slug']['context']['max_length'] );

		$response = $this->put_parts(
			$source,
			array(
				'batch_id' => $batch['pages'][0]['batch_id'],
				'segments' => array(
					array(
						'key'  => 'title',
						'hash' => $parts['title']['hash'],
						'text' => 'Unser Kleingarten',
					),
					array(
						'key'  => 'slug',
						'hash' => $parts['slug']['hash'],
						'text' => str_repeat( 'a', 201 ),
					),
				),
			)
		);
		$data     = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertTrue( $data['created'] );
		$this->assertSame( array( 'title' ), $data['applied'] );
		$this->assertSame( 'sitechorus_text_too_long', $data['rejected'][0]['code'] );
		$this->assertSame( 200, $data['rejected'][0]['max_length'] );
		$this->assertSame( 'draft', $data['status'], 'A new translation is a draft unless it is published.' );
		$this->assertSame( 'none', $data['structure'] );
		$this->assertSame( 'Unser Kleingarten', get_post_field( 'post_title', (int) $data['translation']['id'] ) );
	}

	public function test_when_every_part_is_rejected_the_answer_is_a_409_with_the_details_and_nothing_changes(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$parts  = array_column( $batch['segments'], null, 'key' );
		$body   = array(
			'batch_id' => $batch['pages'][0]['batch_id'],
			'status'   => 'publish',
			'segments' => array(
				array(
					'key'  => 'title',
					'hash' => 'sha256:' . str_repeat( '1', 64 ),
					'text' => 'Tomaten',
				),
				array(
					'key'  => 'blocks/1/p',
					'hash' => $parts['blocks/1/p']['hash'],
					'text' => 'Ohne Link.',
				),
			),
		);

		$error = $this->assert_error( $this->put_parts( $source, $body ), 409, 'sitechorus_segments_rejected' );

		$this->assertSame( array(), $error['data']['details']['applied'] );
		$this->assertSame( array(), $error['data']['details']['skipped'] );
		$this->assertSame( array( 'sitechorus_source_changed', 'sitechorus_placeholder_mismatch' ), array_column( $error['data']['details']['rejected'], 'code' ) );
		$this->assertArrayHasKey( 'next_step', $error['data']['details']['rejected'][0] );
		$this->assertSame( 'none', $error['data']['details']['structure'] );
		$this->assertSame( 'missing', $this->sync_report( $source )['status'], 'No translation was created.' );

		// On an existing, published translation the status in the request is not applied either.
		$target         = (int) $this->translate_over_api( $source )['translation']['id'];
		$body['status'] = 'draft';
		$this->assert_error( $this->put_parts( $source, $body ), 409, 'sitechorus_segments_rejected' );
		$this->assertSame( 'publish', get_post_status( $target ) );

		// The same request as a dry run gives the same answer.
		$this->assert_error( $this->put_parts( $source, $body, 'de', array( 'dry_run' => true ) ), 409, 'sitechorus_segments_rejected' );
	}

	public function test_a_malformed_request_is_a_400_with_every_problem_and_nothing_is_checked_part_by_part(): void {
		$source = $this->format_post( 'blocks-post.html' );

		$error = $this->assert_error(
			$this->put_parts(
				$source,
				array(
					'segments'       => array(
						array( 'key' => 'title' ),
						array(
							'key'         => 'blocks/1/p',
							'hash'        => 'sha256:x',
							'text'        => 'x',
							'target_hash' => 5,
						),
					),
					'status'         => 'live',
					'edited_by_hand' => 'yes',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);

		$this->assertSame( array( 'batch_id', 'segments[0]', 'segments[1].target_hash', 'status', 'edited_by_hand' ), array_column( $error['data']['details']['errors'], 'field' ) );
		$this->assertSame( 'missing', $this->sync_report( $source )['status'] );

		$many  = array_fill(
			0,
			201,
			array(
				'key'  => 'title',
				'hash' => 'sha256:x',
				'text' => 'x',
			)
		);
		$error = $this->assert_error(
			$this->put_parts(
				$source,
				array(
					'batch_id' => 'b',
					'segments' => $many,
				)
			),
			400,
			'sitechorus_too_many_segments'
		);
		$this->assertSame( 200, $error['data']['details']['limit'] );
		$this->assertSame( 201, $error['data']['details']['sent'] );
	}

	public function test_a_dry_run_changes_nothing_and_returns_a_summary(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$body   = array(
			'batch_id' => $batch['pages'][0]['batch_id'],
			'segments' => $this->translated( $batch['segments'] ),
			'status'   => 'publish',
		);

		$response = $this->put_parts( $source, $body, 'de', array( 'dry_run' => true ) );
		$data     = $this->data( $response );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertTrue( $data['dry_run'] );
		$this->assertTrue( $data['created'] );
		$this->assertNull( $data['translation'] );
		$this->assertSame( array_column( $body['segments'], 'key' ), $data['applied'] );
		$this->assertSame( sprintf( 'Create a published German translation of "%s".', get_the_title( $source ) ), $data['summary'][0] );
		$this->assertSame( sprintf( 'Apply %d parts.', count( $body['segments'] ) ), $data['summary'][1] );
		$this->assertSame( 'missing', $this->sync_report( $source )['status'] );

		$target = (int) $this->translate_over_api( $source )['translation']['id'];
		$this->edit( $source, array( 'Patience' => 'Lots of patience' ) );
		$before = (string) get_post_field( 'post_content', $target );
		$fresh  = $this->fetch_all( $source, 'de', array( 'only' => 'changed' ) );

		$data = $this->data(
			$this->put_parts(
				$source,
				array(
					'batch_id'           => $fresh['pages'][0]['batch_id'],
					'source_fingerprint' => $fresh['pages'][0]['source_fingerprint'],
					'segments'           => $this->translated( $fresh['segments'] ),
				),
				'de',
				array( 'dry_run' => true )
			)
		);

		$this->assertSame( array( 'blocks/2/2/li' ), $data['applied'] );
		$this->assertSame( 'outdated', $data['status'] );
		$this->assertSame( $target, $data['translation']['id'] );
		$this->assertSame( array( 'Apply 1 part.' ), $data['summary'] );
		$this->assertSame( $before, (string) get_post_field( 'post_content', $target ) );
		$this->assertSame( 'outdated', $this->sync_report( $source )['status'] );
		$this->assertSame(
			ObjectRef::post( $target )->to_array(),
			array(
				'kind' => 'post',
				'id'   => $data['translation']['id'],
			)
		);
	}

	public function test_a_status_alone_is_a_change_and_the_dry_run_names_the_one_it_gets(): void {
		$source = $this->format_post( 'classic-page.html', 'Contact' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$body   = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		);
		$target = (int) $this->data( $this->put_parts( $source, $body ) )['translation']['id'];
		$send   = function ( string $status, bool $dry_run ) use ( $source, $body ): array {
			$answer = $this->put_parts( $source, array( 'segments' => array() ) + $body + array( 'status' => $status ), 'de', array( 'dry_run' => $dry_run ) );
			$this->assertSame( 200, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
			$data = $this->data( $answer );

			return array( $data['changed'], end( $data['summary'] ) );
		};

		// The original's status, the one asked for, the one the translation gets, and its name.
		$steps = array(
			array( 'publish', 'publish', 'publish', 'Published' ),
			array( 'publish', 'publish', 'publish', null ),
			array( 'publish', 'draft', 'draft', 'Draft' ),
			array( 'draft', 'publish', 'draft', null ),
			array( 'private', 'publish', 'private', 'Private' ),
		);

		foreach ( $steps as $number => list( $original, $asked, $gets, $name ) ) {
			wp_update_post(
				array(
					'ID'          => $source,
					'post_status' => $original,
				)
			);
			$before = get_post_status( $target );

			$this->assertSame( null === $name ? array( false, 'Apply 0 parts.' ) : array( true, "Change the status of the German translation to \"$name\"." ), $send( $asked, true ), "Step $number" );
			$this->assertSame( $before, get_post_status( $target ), "Step $number" );
			$this->assertSame( null === $name ? array( false, 'Applied 0 parts.' ) : array( true, "Changed the status of the German translation to \"$name\"." ), $send( $asked, false ), "Step $number" );
			$this->assertSame( $gets, get_post_status( $target ), "Step $number" );
		}
	}

	public function test_a_dry_run_of_a_new_translation_gives_it_no_more_than_its_original_has(): void {
		$source = $this->format_post( 'classic-page.html', 'Prices' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$body   = array(
			'batch_id' => $batch['pages'][0]['batch_id'],
			'segments' => $this->translated( $batch['segments'] ),
			'status'   => 'publish',
		);
		$dry    = fn (): array => $this->data( $this->put_parts( $source, $body, 'de', array( 'dry_run' => true ) ) );
		$set    = static fn ( string $status ): int => wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => $status,
			)
		);

		$set( 'private' );
		$this->assertSame( 'Create a German translation of "Prices" and link it as its translation. Its status will be "Private", like its original.', $dry()['summary'][0] );

		// A draft takes no right to publish, as in the real call.
		$set( 'draft' );
		$hold = static fn ( array $caps ): array => array( 'publish_posts' => false ) + $caps;
		add_filter( 'user_has_cap', $hold );
		$this->assertSame( 'Create a German draft of "Prices" and link it as its translation.', $dry()['summary'][0] ?? null );
		$made = $this->data( $this->put_parts( $source, $body ) );
		remove_filter( 'user_has_cap', $hold );
		$this->assertSame( 'Created a German draft of "Prices" and linked it as its translation.', $made['summary'][0] );
		$this->assertSame( 'draft', $made['translation']['post_status'] );
	}

	public function test_a_page_with_a_template_the_theme_does_not_offer_is_translated(): void {
		$source = $this->format_post( 'livecanvas-page.html', 'Gardens that grow with you', 'page' );
		update_post_meta( $source, '_wp_page_template', 'page-templates/empty.php' );

		$data = $this->translate_over_api( $source );

		$this->assertSame( 'up_to_date', $data['status'] );
		$this->assertSame( 'page-templates/empty.php', get_post_meta( (int) $data['translation']['id'], '_wp_page_template', true ), 'The template is kept.' );
	}

	public function test_when_the_new_translation_cannot_be_saved_no_copy_is_left_behind(): void {
		$source = $this->format_post( 'blocks-post.html' );
		$batch  = $this->fetch_all( $source, 'de', array( 'limit' => 200 ) );
		$refuse = static fn ( bool $refused, array $postarr ): bool => $refused || ! empty( $postarr['ID'] );

		add_filter( 'wp_insert_post_empty_content', $refuse, 10, 2 );
		$error = $this->assert_error(
			$this->put_parts(
				$source,
				array(
					'batch_id' => $batch['pages'][0]['batch_id'],
					'segments' => $this->translated( $batch['segments'] ),
				)
			),
			409,
			'sitechorus_save_failed'
		);
		remove_filter( 'wp_insert_post_empty_content', $refuse, 10 );

		$this->assertSame( 'empty_content', $error['data']['details']['reason'] );
		$this->assertSame( 'missing', $this->sync_report( $source )['status'], 'Nothing was changed.' );
	}
}
