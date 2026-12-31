<?php
/**
 * Runs with UnSpar fill the texts of their posts' images as items of their
 * own, in the same estimate, and keep a checklist post whole when nobody is
 * logged in while UnSpar's results are applied.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\UnSparRunsTestCase;

final class UnSparImageTextsTest extends UnSparRunsTestCase {

	/**
	 * An image with its own alt text and title in the main language.
	 *
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @return int
	 */
	private function image( string $title, string $description = '' ): int {
		$id = self::factory()->attachment->create_object(
			sanitize_title( $title ) . '.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => $title,
				'post_content'   => $description,
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', 'Hands packing bread and fruit into a lunch box' );

		return $id;
	}

	/**
	 * Work through a run with every poll due at once, as Action Scheduler
	 * does when WP-Cron or the command line starts the queue: without a
	 * logged-in user.
	 *
	 * @param string $job_id Run ID.
	 * @return array<string,mixed>
	 */
	private function work_unspar_unattended( string $job_id ): array {
		global $wpdb;

		$job     = $this->job( $job_id );
		$actions = 60;

		while ( in_array( $job['status'], array( 'queued', 'running' ), true ) && $actions-- > 0 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_poll_at = NULL WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', $job_id ) );
			$user = get_current_user_id();
			wp_set_current_user( 0 );

			try {
				\SiteChorus\Jobs\Runner::run_scheduled( $job_id );
			} finally {
				wp_set_current_user( $user );
			}

			$this->clear_retry_waits( $job_id );
			$job = $this->job( $job_id );
		}

		return $job;
	}

	public function test_the_proof_a_run_of_everything_missing_fills_the_texts_of_the_posts_image(): void {
		$this->unspar->set_balance( 25, 0 );
		$image = $this->image( 'Lunch box' );
		$post  = self::factory()->post->create(
			array(
				'post_title'   => 'Packing a lunch box',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Pack wholegrain bread and fruit.</p><!-- /wp:paragraph -->',
			)
		);
		set_post_thumbnail( $post, $image );

		$body     = array(
			'selection' => array( 'filter' => array( 'status' => 'missing' ) ),
			'editions'  => array( 'de' ),
			'source'    => 'unspar',
		);
		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body ) );

		$this->assertSame( 1, $estimate['posts'] );
		$this->assertSame( 1, $estimate['media'] );
		$this->assertSame( 1, $estimate['outside_coverage']['images'] );
		$this->assertGreaterThan( 0, $estimate['outside_coverage']['words'] );

		$started = $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$run = $this->work_unspar_unattended( (string) $this->data( $started )['job']['id'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$kinds = array_count_values( array_column( array_column( $run['items'], 'object' ), 'kind' ) );
		$this->assertSame( 1, $kinds['media'] );
		$this->assertGreaterThanOrEqual( 1, $kinds['post'] );
		$this->assertCount( 1, $this->submissions(), 'The image travels in the same UnSpar job as the post.' );
		$this->assertIsInt( ( new Sync() )->member_for( $post, 'de' )?->ref->id, 'The German post is created.' );

		wp_cache_delete( $image, 'post_meta' );
		$german = MediaTextsService::stored( $image )->of( 'de' );
		$this->assertStringStartsWith( '[German] ', $german[ MediaTexts::ALT ] );
		$this->assertStringContainsString( 'lunch box', $german[ MediaTexts::ALT ] );
		$this->assertStringStartsWith( '[German] ', $german[ MediaTexts::TITLE ] );
		$this->assertSame( 'Hands packing bread and fruit into a lunch box', get_post_meta( $image, '_wp_attachment_image_alt', true ), 'The main language\'s texts are unchanged.' );
		$this->assertSame( 'Lunch box', get_post_field( 'post_title', $image ) );
	}

	public function test_the_free_start_counts_a_posts_images_with_the_post(): void {
		$this->unspar->set_balance( 0, 400 );

		$posts = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$posts[] = self::factory()->post->create(
				array(
					'post_title'    => 'Note ' . $i,
					'post_status'   => 'publish',
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 5 - $i ) * DAY_IN_SECONDS ),
					'post_content'  => '<!-- wp:paragraph --><p>' . trim( str_repeat( 'garden ', 150 ) ) . ' ' . $i . '</p><!-- /wp:paragraph -->',
				)
			);

			// Each post's image adds about 60 words, so two posts no longer fit 400 free words.
			set_post_thumbnail( end( $posts ), $this->image( 'Bed ' . $i, '<p>' . trim( str_repeat( 'compost ', 60 ) ) . '</p>' ) );
		}

		$estimate = $this->unspar_estimate( $posts );

		$this->assertSame( 4, $estimate['media'] );
		$this->assertIsArray( $estimate['free_run'] );
		$this->assertSame( 1, $estimate['free_run']['items'], 'One post with its image fits 400 free words.' );
		$this->assertSame( array( $posts[3] ), array_column( $estimate['free_run']['selection']['objects'], 'id' ) );
		$this->assertSame( 1, $estimate['free_run']['estimate']['media'], 'The free part takes the post\'s image along.' );
	}

	public function test_a_checklist_post_polled_without_a_logged_in_user_keeps_its_checkboxes(): void {
		$this->unspar->set_balance( 25, 0 );
		$checkbox = '<input disabled type="checkbox">';
		$post     = HtmlFiltering::write(
			Actor::system(),
			fn (): int => self::factory()->post->create(
				array(
					'post_title'   => 'Packing list',
					'post_status'  => 'publish',
					'post_content' => "<ul>\n<li>{$checkbox} Bread</li>\n<li>{$checkbox} Apples</li>\n</ul>",
				)
			)
		);

		// On a network only super admins may post unfiltered HTML.
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$run = $this->work_unspar_unattended( $this->start_unspar( array( $post ) )['job'] );

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( 'done', $run['items'][0]['status'], (string) wp_json_encode( $run['items'] ) );
		$translation = (int) $run['items'][0]['translation'];
		$content     = (string) get_post_field( 'post_content', $translation );

		$this->assertSame( 'publish', get_post_status( $translation ) );
		$this->assertSame( 2, substr_count( $content, $checkbox ), $content );
		$this->assertStringContainsString( 'Bread', $content );
		$this->assertStringContainsString( '[German]', $content );
	}
}
