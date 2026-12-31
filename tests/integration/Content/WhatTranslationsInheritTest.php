<?php
/**
 * What a translation inherits from its original: never a more public
 * status, the original's date and author, for copies, parts and runs; and
 * originals the owner has not published are not counted as missing and
 * not taken by "everything missing" unless asked.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

final class WhatTranslationsInheritTest extends JobsTestCase {

	/**
	 * The author of the originals.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		parent::set_up();

		$this->author = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Jonas Weber',
			)
		);
	}

	/**
	 * An original with a status, written in October by its author.
	 *
	 * @param string $status Post status.
	 * @param string $title  Title.
	 * @param string $date   Local date.
	 * @return int
	 */
	private function original( string $status, string $title = 'Planting garlic', string $date = '2026-10-04 09:30:00' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_status'  => $status,
				'post_author'  => $this->author,
				'post_date'    => $date,
				'post_content' => "<!-- wp:paragraph -->\n<p>Put the cloves in the ground before the frost.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * The German translation of a post.
	 *
	 * @param int $post Original.
	 * @return \WP_Post
	 */
	private function german_of( int $post ): \WP_Post {
		$member = ( new \SiteChorus\Sync\Sync() )->member_for( $post, 'de' );
		$this->assertNotNull( $member );
		$translation = get_post( $member->ref->id );
		$this->assertInstanceOf( \WP_Post::class, $translation );

		return $translation;
	}

	/**
	 * Translate a post through the parts workflow, asking to publish.
	 *
	 * @param int $post Original.
	 * @return array<string,mixed>
	 */
	private function translate_parts( int $post ): array {
		$batch    = $this->fetch_all( $post, 'de', array( 'limit' => 200 ) );
		$response = $this->put_parts(
			$post,
			array(
				'batch_id'           => $batch['pages'][0]['batch_id'],
				'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
				'segments'           => $this->translated( $batch['segments'] ),
				'status'             => 'publish',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	public function test_a_copy_is_never_more_public_than_its_original_and_keeps_its_date_and_author(): void {
		$copier = new PostCopier();

		foreach ( array(
			'publish' => 'publish',
			'draft'   => 'draft',
			'pending' => 'pending',
			'private' => 'private',
		) as $original => $expected ) {
			$post   = $this->original( $original, 'Planting garlic ' . $original );
			$report = $copier->copy( Actor::current(), $post, 'de', 'publish' );

			$this->assertSame( $expected, $report['status'], $original );
			$this->assertSame( $expected, get_post_status( (int) $report['post_id'] ), $original );
		}

		// A draft asked for stays a draft.
		$report = $copier->copy( Actor::current(), $this->original( 'publish', 'Harvest' ), 'de', 'draft' );
		$this->assertSame( 'draft', get_post_status( (int) $report['post_id'] ) );

		// Date and author are the original's, not today and not the person copying.
		$post   = $this->original( 'publish', 'Old garlic notes', '2025-10-04 09:30:00' );
		$copy   = get_post( (int) $copier->copy( Actor::current(), $post, 'de', 'publish' )['post_id'] );
		$source = get_post( $post );
		$this->assertInstanceOf( \WP_Post::class, $copy );
		$this->assertInstanceOf( \WP_Post::class, $source );
		$this->assertNotSame( $this->author, get_current_user_id() );
		$this->assertSame( $source->post_date, $copy->post_date );
		$this->assertSame( $source->post_date_gmt, $copy->post_date_gmt );
		$this->assertSame( (int) $source->post_author, (int) $copy->post_author );
	}

	public function test_a_scheduled_original_gives_a_translation_scheduled_for_the_same_moment(): void {
		$moment = gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS );
		$post   = $this->original( 'future', 'Spring planting', get_date_from_gmt( $moment ) );
		$this->assertSame( 'future', get_post_status( $post ) );

		$copy = get_post( (int) ( new PostCopier() )->copy( Actor::current(), $post, 'de', 'publish' )['post_id'] );

		$this->assertInstanceOf( \WP_Post::class, $copy );
		$this->assertSame( 'future', $copy->post_status );
		$this->assertSame( $moment, $copy->post_date_gmt );
		$this->assertSame( wp_next_scheduled( 'publish_future_post', array( $copy->ID ) ), wp_next_scheduled( 'publish_future_post', array( $post ) ), 'Both go live at the same moment.' );
	}

	public function test_parts_and_runs_asked_to_publish_the_translation_of_a_draft_create_a_draft(): void {
		// Parts, through the agent workflow.
		$parts  = $this->original( 'draft', 'Garlic by parts' );
		$answer = $this->translate_parts( $parts );
		$this->assertSame( 'draft', $answer['translation']['post_status'] );
		$this->assertSame( (int) $this->author, (int) $this->german_of( $parts )->post_author );

		// Sending parts with "publish" again does not publish it either.
		$this->translate_parts( $parts );
		$this->assertSame( 'draft', $this->german_of( $parts )->post_status );

		// A run with WordPress AI.
		$ai  = $this->original( 'draft', 'Garlic by AI' );
		$run = $this->work( $this->start_ai( array( $ai ), array( 'de' ), array( 'status' => 'publish' ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'draft', $this->german_of( $ai )->post_status );
		$this->assertStringStartsWith( 'Translated and saved as a draft, because the original is not published.', $run['items'][0]['note'] );

		$source = get_post( $ai );
		$this->assertInstanceOf( \WP_Post::class, $source );
		$this->assertSame( $source->post_date, $this->german_of( $ai )->post_date );
		$this->assertSame( (int) $source->post_author, (int) $this->german_of( $ai )->post_author );

		// A run by hand.
		$hand    = $this->original( 'draft', 'Garlic by hand' );
		$started = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $hand ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->work( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'draft', $this->german_of( $hand )->post_status );
		$this->assertSame( (string) get_post_field( 'post_date', $hand ), $this->german_of( $hand )->post_date );
	}

	public function test_a_translation_stays_as_it_is_when_its_original_is_published_later(): void {
		$post = $this->original( 'draft' );
		$this->translate_parts( $post );
		$this->assertSame( 'draft', $this->german_of( $post )->post_status );

		wp_publish_post( $post );

		$this->assertSame( 'draft', $this->german_of( $post )->post_status, 'SiteChorus does not publish by itself.' );
	}

	public function test_unpublished_originals_are_not_missing_and_everything_missing_leaves_them_out_unless_included(): void {
		$published = $this->original( 'publish', 'Published garlic' );
		$draft     = $this->original( 'draft', 'Privacy policy' );

		$coverage = array_values( array_filter( $this->data( $this->api( 'GET', '/coverage' ) )['items'], static fn ( array $row ): bool => 'de' === $row['edition'] && 'post' === $row['kind'] ) );
		$this->assertSame( 1, $coverage[0]['missing'], 'Only the published original is missing.' );
		$this->assertSame( 1, $coverage[0]['total'] );

		// The content list still lists the draft for people who may edit it.
		$listed = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);
		$this->assertContains( $draft, array_column( $listed['items'], 'id' ) );

		// "Everything missing" leaves the draft out and says so.
		$body     = array(
			'selection' => array(
				'filter' => array(
					'kind'    => 'post',
					'edition' => 'de',
					'status'  => 'missing',
				),
			),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$estimate = $this->estimate( $body )['estimate'];
		$this->assertSame( 1, $estimate['items']['create'] );
		$this->assertSame( 1, $estimate['unpublished_left_out'] );

		// Included on purpose, its translation stays a draft.
		$body['selection']['filter']['include_unpublished'] = true;
		$included = $this->start_confirmed( $body + array( 'status' => 'publish' ) );
		$this->assertSame( 0, $included['job']['estimate']['unpublished_left_out'] );
		$this->assertSame( 2, $included['job']['progress']['total'] );
		$this->assertTrue( $included['job']['selection']['filter']['include_unpublished'] );
		$this->work( (string) $included['job']['id'] );

		$this->assertSame( 'draft', $this->german_of( $draft )->post_status );
		$this->assertSame( 'publish', $this->german_of( $published )->post_status );

		// A run that names items explicitly takes them as they are.
		$named = $this->original( 'draft', 'Named draft' );
		$this->assertSame(
			1,
			$this->estimate(
				array(
					'selection' => array( 'ids' => array( $named ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['estimate']['items']['create']
		);

		$this->assertSame(
			'sitechorus_invalid_selection',
			$this->code(
				$this->api(
					'POST',
					'/jobs/estimate',
					array(),
					array(
						'selection' => array( 'filter' => array( 'include_unpublished' => 'yes' ) ),
						'editions'  => array( 'de' ),
						'source'    => 'wordpress-ai',
					)
				)
			)
		);
	}

	/**
	 * A published original with a password.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function protected_original( string $title ): int {
		$post = $this->original( 'publish', $title );
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => 'garlic & "chives"',
			)
		);
		$this->assertSame( 'garlic & "chives"', get_post_field( 'post_password', $post ) );

		return $post;
	}

	/**
	 * Every activity entry and its details, as stored.
	 *
	 * @return string
	 */
	private function stored_activity(): string {
		global $wpdb;

		return (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT message, details FROM %i', $wpdb->prefix . 'sitechorus_activity' ), ARRAY_A ) );
	}

	public function test_a_copy_parts_and_runs_of_a_protected_original_ask_for_the_same_password(): void {
		$answers = array();

		// A copy over the API, published and as a draft.
		foreach ( array( 'publish', 'draft' ) as $status ) {
			$post     = $this->protected_original( 'Copied garlic ' . $status );
			$response = $this->api(
				'POST',
				'/content/post/' . $post . '/translations',
				array(),
				array(
					'edition' => 'de',
					'method'  => 'copy',
					'status'  => $status,
				)
			);
			$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$answers[] = $response->get_data();
			$this->assertSame( $status, $this->german_of( $post )->post_status );
			$this->assertSame( 'garlic & "chives"', $this->german_of( $post )->post_password, 'Copied ' . $status );
		}

		// Parts that create the translation, published and as a draft.
		foreach ( array( 'publish', 'draft' ) as $status ) {
			$post      = $this->protected_original( 'Garlic by parts ' . $status );
			$batch     = $this->fetch_all( $post, 'de', array( 'limit' => 200 ) );
			$response  = $this->put_parts(
				$post,
				array(
					'batch_id' => $batch['pages'][0]['batch_id'],
					'segments' => $this->translated( $batch['segments'] ),
					'status'   => $status,
				)
			);
			$answers[] = $response->get_data();
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( $status, $this->german_of( $post )->post_status );
			$this->assertSame( 'garlic & "chives"', $this->german_of( $post )->post_password, 'Parts ' . $status );
		}

		// A run with WordPress AI, published and as a draft, and a run by hand.
		foreach ( array( 'publish', 'draft' ) as $status ) {
			$post      = $this->protected_original( 'Garlic by AI ' . $status );
			$run       = $this->work( $this->start_ai( array( $post ), array( 'de' ), array( 'status' => $status ) ) );
			$answers[] = $run;
			$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
			$this->assertSame( $status, $this->german_of( $post )->post_status );
			$this->assertSame( 'garlic & "chives"', $this->german_of( $post )->post_password, 'Run ' . $status );
		}

		$hand    = $this->protected_original( 'Garlic by hand' );
		$started = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $hand ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$answers[] = $this->work( (string) $this->data( $started )['job']['id'] );
		$this->assertSame( 'draft', $this->german_of( $hand )->post_status );
		$this->assertSame( 'garlic & "chives"', $this->german_of( $hand )->post_password, 'By hand' );

		// The password itself never appears in an answer, a run item or the activity log.
		$this->assertStringNotContainsString( 'chives', (string) wp_json_encode( $answers ) );
		$this->assertStringNotContainsString( 'chives', $this->stored_activity() );
	}

	public function test_a_translation_made_public_later_gets_the_password_the_original_got_meanwhile(): void {
		// Parts applied with "publish" to a draft translation without a password.
		$post = $this->original( 'publish', 'Garlic beds' );
		$this->translate_parts_as( $post, 'draft' );
		$this->assertSame( '', $this->german_of( $post )->post_password );
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => 'garlic & "chives"',
			)
		);

		$this->translate_parts_as( $post, 'publish' );
		$this->assertSame( 'publish', $this->german_of( $post )->post_status );
		$this->assertSame( 'garlic & "chives"', $this->german_of( $post )->post_password, 'Made public with the original\'s password in the same write.' );

		// A translation with a password of its own keeps it.
		$own = $this->original( 'publish', 'Garlic rows' );
		$this->translate_parts_as( $own, 'draft' );
		wp_update_post(
			array(
				'ID'            => $own,
				'post_password' => 'garlic & "chives"',
			)
		);
		wp_update_post(
			array(
				'ID'            => $this->german_of( $own )->ID,
				'post_password' => 'Schnittlauch',
			)
		);
		$this->translate_parts_as( $own, 'publish' );
		$this->assertSame( 'publish', $this->german_of( $own )->post_status );
		$this->assertSame( 'Schnittlauch', $this->german_of( $own )->post_password );

		// A translation not checked yet that parts publish.
		$unchecked = $this->original( 'publish', 'Garlic harvest' );
		$draft     = (int) ( new PostCopier() )->copy( Actor::current(), $unchecked, 'de', 'draft', false, false )['post_id'];
		wp_update_post(
			array(
				'ID'            => $unchecked,
				'post_password' => 'garlic & "chives"',
			)
		);
		$this->assertSame( '', get_post_field( 'post_password', $draft ), 'Copied before the original had a password.' );
		$this->translate_parts_as( $unchecked, 'publish' );
		$this->assertSame( 'publish', get_post_status( $draft ) );
		$this->assertSame( 'garlic & "chives"', get_post_field( 'post_password', $draft ) );

		// The original losing its password later takes none away.
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => '',
			)
		);
		$this->edit( $post, array( 'Put the cloves' => 'Push the cloves' ) );
		$this->translate_parts_as( $post, 'publish' );
		$this->assertSame( 'garlic & "chives"', $this->german_of( $post )->post_password, 'Until a person removes it.' );
	}

	public function test_a_retry_that_publishes_a_drafted_translation_gives_it_the_original_password(): void {
		$post            = self::factory()->post->create(
			array(
				'post_title'   => 'Garlic and mulch',
				'post_status'  => 'publish',
				'post_author'  => $this->author,
				'post_content' => "<!-- wp:paragraph -->\n<p>Read the <a href=\"https://garden.example/mulch\">mulch guide</a> first.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Put the cloves in the ground before the frost.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$this->ai->queue = array( 'drop_placeholders' );
		$job             = $this->start_ai( array( $post ) );
		$first           = $this->work( $job );
		$this->assertTrue( $first['items'][0]['error']['details']['saved_as_draft'] ?? false, (string) wp_json_encode( $first['items'] ) );
		$this->assertSame( 'draft', $this->german_of( $post )->post_status );

		// The original gets its password after the first run, so the draft does not have it.
		wp_update_post(
			array(
				'ID'            => $post,
				'post_password' => 'garlic & "chives"',
			)
		);
		$this->assertSame( '', $this->german_of( $post )->post_password );

		$retry = $this->work( (string) $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job ) ) )['job']['id'] );

		$this->assertSame( 'done', $retry['items'][0]['status'] ?? null, (string) wp_json_encode( $retry ) );
		$this->assertSame( 'publish', $this->german_of( $post )->post_status );
		$this->assertSame( 'garlic & "chives"', $this->german_of( $post )->post_password );
		$this->assertStringNotContainsString( 'chives', (string) wp_json_encode( $retry ) );
	}

	/**
	 * Send every part of a post with a status.
	 *
	 * @param int    $post   Original.
	 * @param string $status `draft` or `publish`.
	 */
	private function translate_parts_as( int $post, string $status ): void {
		$batch    = $this->fetch_all( $post, 'de', array( 'limit' => 200 ) );
		$response = $this->put_parts(
			$post,
			array(
				'batch_id' => $batch['pages'][0]['batch_id'],
				'segments' => $this->translated( $batch['segments'] ),
				'status'   => $status,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( 'chives', (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_scheduling_or_making_a_translation_private_needs_the_right_to_publish(): void {
		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) );
		$actor      = Actor::user( $translator, Actor::CHANNEL_API );

		try {
			foreach ( array(
				'future'  => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ) ),
				'private' => '2026-10-04 09:30:00',
			) as $original_status => $date ) {
				$post = self::factory()->post->create(
					array(
						'post_title'   => 'Garlic ' . $original_status,
						'post_status'  => $original_status,
						'post_author'  => $translator,
						'post_date'    => $date,
						'post_content' => "<!-- wp:paragraph -->\n<p>Put the cloves in the ground.</p>\n<!-- /wp:paragraph -->",
					)
				);

				// A copy asked to publish would be scheduled or private: refused like publishing.
				try {
					( new PostCopier() )->copy( $actor, $post, 'de', 'publish' );
					$this->fail( 'A ' . $original_status . ' copy needs the right to publish.' );
				} catch ( ServiceError $error ) {
					$this->assertSame( 'sitechorus_forbidden', $error->error_code );
				}

				// A draft copy is fine; publishing it through its parts is refused and leaves it a draft.
				$copy  = (int) ( new PostCopier() )->copy( $actor, $post, 'de', 'draft' )['post_id'];
				$parts = array(
					array(
						'key'  => 'title',
						'hash' => \SiteChorus\Sync\SegmentHash::of( 'Garlic ' . $original_status ),
						'text' => 'Knoblauch',
					),
				);

				try {
					( new Sync() )->apply_parts( $actor, $post, 'de', $parts, array( 'status' => 'publish' ) );
					$this->fail( 'Giving the translation of a ' . $original_status . ' post its status needs the right to publish.' );
				} catch ( ServiceError $error ) {
					$this->assertSame( 'sitechorus_forbidden', $error->error_code );
				}

				$this->assertSame( 'draft', get_post_status( $copy ), $original_status );

				// The same parts without a status are the translator's to write.
				$this->assertSame( array( 'title' ), ( new Sync() )->apply_parts( $actor, $post, 'de', $parts )['applied'] );
				$this->assertSame( 'draft', get_post_status( $copy ) );
			}
		} finally {
			remove_role( 'sitechorus_test_translator' );
		}
	}
}
