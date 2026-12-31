<?php
/**
 * One count per run: the estimate's sentence, the button, the run's title,
 * its summary, the screens, the terminal and Activity name the same number
 * of things, those the run works on, also when images come along or some
 * of what was selected has nothing to translate.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\TranslatePage;
use SiteChorus\Jobs\JobView;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\JobsTestCase;

final class RunCountsTest extends JobsTestCase {

	/**
	 * A published post or page with one paragraph.
	 *
	 * @param string $title Title.
	 * @param string $type  Post type.
	 * @return int
	 */
	private function post( string $title, string $type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_excerpt' => '',
				'post_content' => "<!-- wp:paragraph -->\n<p>Spread it thinly.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * A run request into German with WordPress AI.
	 *
	 * @param int[]               $ids  Posts.
	 * @phpstan-param list<int> $ids
	 * @param array<string,mixed> $more More fields.
	 * @return array<string,mixed>
	 */
	private static function body( array $ids, array $more = array() ): array {
		return $more + array(
			'selection' => array( 'ids' => $ids ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
	}

	/**
	 * The last Activity message of an action.
	 *
	 * @param string $action Action.
	 * @return string
	 */
	private function message( string $action ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM %i WHERE action = %s ORDER BY id DESC LIMIT 1', ( new ActivityLog() )->name(), $action ) );
	}

	public function test_images_that_come_along_are_named_beside_the_count_the_progress_adds_them_to(): void {
		$ids = array( $this->post( 'Mulching beds' ), $this->post( 'Sowing beans' ), $this->post( 'Contact', 'page' ) );

		foreach ( array( 'A raised bed', 'A row of beans' ) as $index => $alt ) {
			$image = self::factory()->attachment->create_object(
				'garden-' . $index . '.jpg',
				0,
				array(
					'post_mime_type' => 'image/jpeg',
					'post_type'      => 'attachment',
					'post_title'     => '',
				)
			);
			update_post_meta( $image, '_wp_attachment_image_alt', $alt );
			set_post_thumbnail( $ids[ $index ], $image );
		}

		$started  = $this->start_confirmed( self::body( $ids ) );
		$estimate = $started['estimate'];
		$this->assertStringStartsWith( '2 posts and 1 page, about ', $estimate['sentence'] );
		$this->assertSame( 'Also the texts of 2 images they use.', JobView::estimate_images_sentence( $estimate ) );
		$this->assertSame( '', JobView::left_as_is_sentence( $estimate ) );
		$this->assertSame( 'Translate 3 items', TranslatePage::primary_label( 'wordpress-ai', $estimate ) );
		$this->assertSame( '3 items and 2 images into German with WordPress AI', $estimate['title'] );
		$this->assertSame( '3 items and 2 images into German with WordPress AI', $started['job']['title'] );
		$this->assertSame( '0 of 5 done.', $started['job']['summary'] );

		$run = $this->work( (string) $started['job']['id'] );
		$this->assertSame( 5, $run['progress']['total'] );
		$this->assertSame( '5 of 5 done.', $run['summary'] );

		// One page names the run also when its image comes along.
		$one = $this->post( 'Straw' );
		set_post_thumbnail( $one, (int) get_post_thumbnail_id( $ids[0] ) );
		$this->assertSame( '"Straw" into German with WordPress AI', $this->estimate( self::body( array( $one ) ) )['estimate']['title'] );
	}

	public function test_a_page_edited_fully_by_hand_is_not_counted_when_translating_again(): void {
		$ids = array( $this->post( 'Mulching beds' ), $this->post( 'Straw' ), $this->post( 'Contact', 'page' ) );
		$run = $this->work( $this->start_ai( $ids ) );
		$own = 0;

		foreach ( $run['items'] as $item ) {
			$own = $ids[1] === $item['object']['id'] ? (int) $item['translation'] : $own;
		}

		wp_update_post(
			array(
				'ID'           => $own,
				'post_title'   => 'Stroh',
				'post_content' => str_replace( 'DE Spread it thinly.', 'Dünn verteilen.', (string) get_post_field( 'post_content', $own ) ),
			)
		);

		$started  = $this->start_confirmed( self::body( $ids, array( 'again' => true ) ) );
		$estimate = $started['estimate'];

		// The API's counts keep their meaning: what was selected, and what of it has work.
		$this->assertSame( array( 3, 2 ), array( $estimate['posts'], $estimate['work_objects'] ) );
		$this->assertStringStartsWith( '2 items, about ', $estimate['sentence'] );
		$this->assertSame( '1 other item is left as it is.', JobView::left_as_is_sentence( $estimate ) );
		$this->assertSame( 'Translate 2 items again', TranslatePage::primary_label( 'wordpress-ai', $estimate, false, true ) );
		$this->assertSame( 'Translate again: 2 items into German with WordPress AI', $started['job']['title'] );
		$this->assertSame( '0 of 2 done.', $started['job']['summary'] );
		$this->assertSame( 1, $started['job']['progress']['done'], 'The item left as it is ended with the plan.' );

		$run = $this->work( (string) $started['job']['id'] );
		$this->assertSame(
			array(
				'done'   => 3,
				'total'  => 3,
				'failed' => 0,
			),
			$run['progress']
		);
		$this->assertSame( '2 of 2 done.', $run['summary'] );
		$this->assertStringContainsString( '2 items translated.', JobsScreen::intro( $run ) );
	}

	public function test_only_the_selected_posts_with_work_are_counted(): void {
		$ids = array( $this->post( 'Mulching beds' ), $this->post( 'Straw' ) );
		$this->work( $this->start_ai( array( $ids[0] ) ) );

		$started  = $this->start_confirmed( self::body( $ids ) );
		$estimate = $started['estimate'];
		$this->assertSame( array( 2, 1 ), array( $estimate['posts'], $estimate['work_objects'] ) );
		$this->assertStringStartsWith( '1 post, about ', $estimate['sentence'] );
		$this->assertSame( 'Translate 1 post', TranslatePage::primary_label( 'wordpress-ai', $estimate ) );
		$this->assertSame( '1 post into German with WordPress AI', $started['job']['title'] );
		$this->assertSame( '1 of 1 done.', $this->work( (string) $started['job']['id'] )['summary'] );
		$this->assertSame( 'Started a run: 1 post into German with WordPress AI.', $this->message( 'run_started' ) );
	}

	public function test_a_translation_that_waited_for_a_person_is_not_counted_as_translated(): void {
		$ids = array( $this->post( 'Mulching beds' ), $this->post( 'Straw' ), $this->post( 'Sowing beans' ) );
		$run = $this->work( $this->start_ai( $ids ) );
		$own = 0;

		foreach ( $run['items'] as $item ) {
			$own = $ids[1] === $item['object']['id'] ? (int) $item['translation'] : $own;
		}

		// The only part that changes was edited by hand, so the update waits for a person.
		wp_update_post(
			array(
				'ID'           => $own,
				'post_content' => str_replace( 'DE Spread it thinly.', 'Dünn verteilen.', (string) get_post_field( 'post_content', $own ) ),
			)
		);

		foreach ( $ids as $id ) {
			wp_update_post(
				array(
					'ID'           => $id,
					'post_content' => "<!-- wp:paragraph -->\n<p>Spread it thickly.</p>\n<!-- /wp:paragraph -->",
				)
			);
		}

		$started = $this->start_confirmed( self::body( $ids ) );
		$this->assertSame( 1, $started['estimate']['items']['kept_for_decision'] );
		$this->assertStringStartsWith( '2 posts, about ', $started['estimate']['sentence'] );

		$run = $this->work( (string) $started['job']['id'] );
		$this->assertSame( '2 of 2 done.', $run['summary'] );
		$this->assertStringContainsString( '2 items translated.', JobsScreen::intro( $run ) );
		$this->assertStringContainsString( 'WordPress AI translated 2 items into German.', $this->message( 'run_finished' ) );
		$this->assertStringEndsWith( '1 item was left out.', $this->message( 'run_finished' ) );
	}

	public function test_items_stopped_before_they_started_are_not_done(): void {
		$job = $this->start_ai( array( $this->post( 'Mulching beds' ), $this->post( 'Straw' ) ) );
		$this->assertSame( 200, $this->api( 'POST', '/jobs/' . $job . '/cancel' )->get_status() );

		$run = $this->job( $job );
		$this->assertSame( 'cancelled', $run['status'] );
		$this->assertSame( 2, $run['progress']['done'], 'Items that ended, as the field says.' );
		$this->assertSame( '0 of 2 done.', $run['summary'] );
	}
}
