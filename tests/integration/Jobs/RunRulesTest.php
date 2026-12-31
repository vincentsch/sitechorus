<?php
/**
 * Spending caps, selections, rights, drafts and update rules of runs.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\JobsTestCase;

final class RunRulesTest extends JobsTestCase {

	public function test_two_runs_near_the_cap_cannot_pass_it_together(): void {
		$first  = $this->format_post( 'blocks-post.html', 'Watering tomatoes' );
		$second = $this->format_post( 'blocks-post.html', 'Watering peppers' );
		$words  = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $first ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate']['words'];

		$capped = $this->data( $this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => 2 * $words - 1 ) ) );
		$this->assertTrue( $capped['changed'] );
		$this->assertSame( 2 * $words - 1, $capped['source']['usage']['cap'] );

		$this->start_ai( array( $first ) );

		$body    = array(
			'selection' => array( 'ids' => array( $second ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$dry     = $this->estimate( $body );
		$refused = $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) );
		$error   = $this->assert_error( $refused, 409, 'sitechorus_spending_cap_reached' );

		$this->assertSame( $words, $error['data']['details']['reserved'], 'The queued run\'s reservation counts.' );
		$this->assertSame(
			sprintf(
				'This run would pass your monthly cap of %1$s words. Used or reserved this month: %2$s words. This run needs %2$s words. Nothing was started.',
				number_format_i18n( 2 * $words - 1 ),
				number_format_i18n( $words )
			),
			$error['message'],
			'Amounts carry their unit with the right plural.'
		);
		$this->assertSame( $words, $error['data']['details']['needed'] );
		$this->assertSame( '/sources/wordpress-ai', $error['data']['next_step']['api']['path'] );

		$usage = $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['usage'];
		$this->assertSame( array( 0, $words, 2 * $words - 1, $words - 1 ), array( $usage['spent'], $usage['reserved'], $usage['cap'], $usage['remaining'] ) );

		// The refused start did not use the estimate: once the cap allows it, it starts.
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => null ) );
		$this->assertSame( 202, $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $dry['estimate']['id'] ) )->get_status() );
	}

	public function test_spend_on_a_chunk_before_another_failed_stays_counted_and_the_rest_is_released(): void {
		$post = $this->long_post( 60 );
		$body = array(
			'selection' => array( 'ids' => array( $post ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);

		// The cap holds exactly this post's words.
		$words = $this->estimate( $body )['estimate']['words'];
		$this->api( 'PATCH', '/sources/wordpress-ai', array(), array( 'monthly_cap' => $words ) );
		$job_id = (string) $this->start_confirmed( $body )['job']['id'];

		// The first call answers, the second is refused.
		$this->ai->queue = array( 'text', 'http_error' );

		$job = $this->work( $job_id );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'sitechorus_source_failed', $job['items'][0]['error']['code'] );
		$this->assertCount( 2, $this->ai->calls );
		$this->assertGreaterThan( 0, $job['spent'] );
		$this->assertLessThan( $job['reserved'], $job['spent'] );
		$this->assertSame( $job['reserved'] - $job['spent'], $job['released'] );

		$usage = $this->data( $this->api( 'GET', '/sources' ) )['items'][2]['usage'];
		$this->assertSame( $job['spent'], $usage['spent'], 'What was dispatched stays counted.' );
		$this->assertSame( 0, $usage['reserved'], 'The rest is released.' );

		// A retry sends only the parts that never arrived; the received ones are reused,
		// so its estimate counts only those, and it fits in what the cap has left.
		$retry = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job_id ) ) );
		$this->assertSame( 1, $retry['estimate']['items']['create'] );
		$this->assertSame( $words - $job['spent'], $retry['estimate']['words'], 'The texts already received are not counted again.' );
		$this->assertSame( $words - $job['spent'], $retry['reserved'] );

		$done = $this->work( (string) $retry['job']['id'] );
		$this->assertSame( 'done', $done['status'] );
		$this->assertCount( 3, $this->ai->calls, 'One more call for the parts that never arrived.' );

		$keys = array_map( static fn ( array $call ): array => array_column( json_decode( $call['prompt'], true )['parts'], 'key' ), $this->ai->calls );
		$this->assertSame( $keys[1], $keys[2], 'The retry asked again for exactly the refused chunk.' );
		$this->assertSame( array(), array_intersect( $keys[0], $keys[2] ), 'The received parts were not paid for again.' );
		$this->assertSame( count( ( new \SiteChorus\Sync\PostSegmenter() )->segment( get_post( $post ), true )->segments() ), count( $keys[0] ) + count( $keys[2] ), 'Every part was sent once.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $post )['status'] );
	}

	public function test_a_selection_makes_one_item_per_post_and_edition_and_takes_terms_in(): void {
		$post = $this->format_post( 'blocks-post.html' );
		self::factory()->category->create( array( 'name' => 'Vegetables' ) );

		$duplicate = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post, $post ) ),
				'editions'  => array( 'de', 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 1, $duplicate['estimate']['items']['total'] );

		$filtered = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'missing',
					),
				),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 0, $filtered['estimate']['skipped_unsupported'], 'Terms are translated, so none is unsupported.' );
		$this->assertGreaterThan( 0, $filtered['estimate']['terms'] );
		$this->assertSame( $filtered['estimate']['items']['create'], $filtered['estimate']['items']['total'] );

		// A post already in German, and the original's member that tracks another post.
		$german = self::factory()->post->create(
			array(
				'post_title'  => 'Schon deutsch',
				'post_status' => 'publish',
			)
		);
		( new \SiteChorus\Content\EditionAssignments() )->assign( Actor::system(), \SiteChorus\Content\ObjectRef::post( $german ), 'de' );
		$skipped = $this->start_confirmed(
			array(
				'selection' => array( 'ids' => array( $german ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$item    = $this->job( (string) $skipped['job']['id'] )['items'][0];
		$this->assertSame( 'skipped', $item['status'] );
		$this->assertSame( 'sitechorus_edition_taken', $item['error']['code'] );
		$this->assertSame( 'done', $this->job( (string) $skipped['job']['id'] )['status'], 'A run without work ends at once.' );

		// Retries take no editions.
		$this->assert_error(
			$this->api(
				'POST',
				'/jobs',
				array( 'dry_run' => true ),
				array(
					'selection' => array( 'job_items_failed_of' => (string) $skipped['job']['id'] ),
					'editions'  => array( 'de' ),
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
	}

	public function test_a_retry_selects_exactly_the_failed_pairs(): void {
		$this->add_edition( 'fr', 'French' );
		$first  = $this->format_post( 'blocks-post.html', 'First' );
		$second = $this->format_post( 'blocks-post.html', 'Second' );
		$job_id = $this->start_ai( array( $first, $second ), array( 'de', 'fr' ) );

		// The second call (first post into French) is refused.
		$this->ai->queue = array( 'text', 'http_error' );
		$job             = $this->work( $job_id );

		$this->assertSame( array( 'done', 'failed', 'done', 'done' ), array_column( $job['items'], 'status' ) );

		$retry = $this->estimate( array( 'selection' => array( 'job_items_failed_of' => $job_id ) ) );
		$this->assertSame( 1, $retry['estimate']['items']['total'] );
		$this->assertSame( 1, $retry['estimate']['items']['create'] );

		$started = $this->start_confirmed( array( 'selection' => array( 'job_items_failed_of' => $job_id ) ) );
		$this->assertSame( array( 'fr' ), $started['job']['editions'] );
		$this->assertSame( 'wordpress-ai', $started['job']['source'], 'A retry keeps the run\'s source.' );

		$items = $this->work( (string) $started['job']['id'] )['items'];
		$this->assertSame( array( array( $first, 'fr', 'done' ) ), array_map( static fn ( array $item ): array => array( $item['post'], $item['edition'], $item['status'] ), $items ) );

		// A run without failed items has nothing to retry: no run starts.
		$nothing = $this->api( 'POST', '/jobs', array(), array( 'selection' => array( 'job_items_failed_of' => (string) $started['job']['id'] ) ) );
		$this->assertSame( 200, $nothing->get_status() );
		$this->assertNull( $this->data( $nothing )['job'] );
		$this->assertFalse( $this->data( $nothing )['changed'] );
		$this->assertSame( 'Nothing matches the selection, so no run was started.', $this->data( $nothing )['note'] );
	}

	public function test_a_person_who_loses_the_right_to_edit_gets_the_remaining_items_failed(): void {
		$first   = $this->format_post( 'blocks-post.html', 'First' );
		$second  = $this->format_post( 'blocks-post.html', 'Second' );
		$targets = array();

		foreach ( array( $first, $second ) as $post ) {
			$targets[] = (int) $this->translate_over_api( $post )['translation']['id'];
			$this->edit( $post, array( 'A watering can with a long spout' => 'A watering can with a short spout' ) );
		}

		$owner  = get_current_user_id();
		$job_id = $this->start_ai( array( $first, $second ), array( 'de' ) );

		$this->action( $job_id, 0.0 );
		$this->assertSame( 'done', $this->job( $job_id )['items'][0]['status'] );

		// The person may no longer edit the second translation.
		$deny = static function ( array $caps, string $cap, int $user, array $args ) use ( $owner, $targets ): array {
			return 'edit_post' === $cap && $user === $owner && (int) ( $args[0] ?? 0 ) === $targets[1] ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );

		$job = $this->work( $job_id );
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertSame( array( 'done', 'failed' ), array_column( $job['items'], 'status' ) );
		$this->assertSame( 'sitechorus_forbidden', $job['items'][1]['error']['code'] );
		$this->assertCount( 1, $this->ai->calls, 'Nothing was sent for the item the person may no longer change.' );
		$this->assertSame( 'outdated', $this->sync_report( $second )['status'] );
		$this->assertSame( 'api', $job['by']['channel'] );
		$this->assertSame( $owner, $job['by']['user'], 'The run acts as the person who started it.' );
	}

	public function test_a_draft_copied_by_hand_is_updated_by_a_run_and_stays_a_draft(): void {
		$post = $this->format_post( 'blocks-post.html' );

		// A run by hand copies the missing translation as a draft.
		$copied = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $copied->get_status(), (string) wp_json_encode( $copied->get_data() ) );
		$job = $this->work( (string) $this->data( $copied )['job']['id'] );

		$this->assertSame( 'done', $job['items'][0]['status'] );
		$target = (int) $job['items'][0]['translation'];
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( array(), $this->ai->calls );

		// The original changes; by hand leaves it for a person.
		$this->edit( $post, array( 'A watering can with a long spout' => 'A watering can with a short spout' ) );
		$report = $this->sync_report( $post );
		$this->assertSame( 'draft', $report['status'] );
		$this->assertTrue( $report['needs_update'] );

		$by_hand = $this->api(
			'POST',
			'/content/post/' . $post . '/sync',
			array(),
			array(
				'edition' => 'de',
				'source'  => 'manual',
			)
		);
		$this->assertSame( 200, $by_hand->get_status() );
		$this->assertNull( $this->data( $by_hand )['job'] );
		$this->assertSame( 'Update it by hand.', $this->data( $by_hand )['note'] );

		// A WordPress AI update keeps it a draft.
		$dry     = $this->data(
			$this->api(
				'POST',
				'/content/post/' . $post . '/sync',
				array(),
				array(
					'edition' => 'de',
					'source'  => 'wordpress-ai',
					'dry_run' => true,
				)
			)
		);
		$updated = $this->api(
			'POST',
			'/content/post/' . $post . '/sync',
			array(),
			array(
				'edition'          => 'de',
				'source'           => 'wordpress-ai',
				'confirm_estimate' => $dry['estimate']['id'],
			)
		);
		$this->assertSame( 202, $updated->get_status() );
		$item = $this->work( (string) $this->data( $updated )['job']['id'] )['items'][0];

		$this->assertSame( 'done', $item['status'] );
		$this->assertSame( 1, $item['parts_updated'] );
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertFalse( $this->sync_report( $post )['needs_update'] );
		$this->assertCount( 1, $this->ai->calls );
		$this->assertSame( array( 'A watering can with a short spout' ), array_column( json_decode( $this->ai->calls[0]['prompt'], true )['parts'], 'text' ), 'Only the changed part was sent.' );
	}

	public function test_formatting_added_in_the_original_is_translated_once_and_applied(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];

		$this->edit(
			$post,
			array(
				'not at noon, and' => 'not at <strong>noon</strong>, and',
				'<td>Two</td>'     => '<td><strong>Two</strong></td>',
			)
		);
		$this->assertTrue( $this->sync_report( $post )['needs_update'] );

		$job  = $this->work( $this->start_ai( array( $post ) ) );
		$item = $job['items'][0];

		$this->assertSame( 'done', $item['status'], (string) wp_json_encode( $item ) );
		$this->assertSame( 2, $item['parts_updated'] );
		$this->assertCount( 2, $this->ai->keys_sent(), 'Only the two reformatted parts were sent.' );

		$content = (string) get_post_field( 'post_content', $target );
		$this->assertStringContainsString( '<strong>noon</strong>', $content );
		$this->assertStringContainsString( '<strong>Two</strong>', $content );

		$report = $this->sync_report( $post );
		$this->assertFalse( $report['needs_update'], 'Nothing is left to translate again.' );
		$this->assertSame( 'up_to_date', $report['status'] );
		$this->assertSame( 'publish', get_post_status( $target ) );
	}

	public function test_only_mark_as_outdated_leaves_the_item_outdated_before_anything_is_sent_or_reserved(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];

		( new EditionService() )->update( Actor::system(), 'de', array( 'update_rule' => 'flag_only' ) );
		$this->edit( $post, array( 'A watering can with a long spout' => 'A watering can with a short spout' ) );

		$started = $this->start_confirmed(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);

		$this->assertSame( 0, $started['reserved'] );
		$this->assertSame( 1, $started['estimate']['items']['left_outdated'] );

		$job = $this->job( (string) $started['job']['id'] );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( 'left_outdated', $job['items'][0]['status'] );
		$this->assertSame( 0, $job['items'][0]['reserved'] );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertStringContainsString( 'DE A watering can with a long spout', (string) get_post_field( 'post_content', $target ) );
	}

	public function test_a_translation_not_checked_yet_fails_with_its_next_step(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$german = self::factory()->post->create(
			array(
				'post_title'  => 'Tomaten gießen',
				'post_status' => 'publish',
			)
		);
		( new \SiteChorus\Content\TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $post ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$refused = $this->api(
			'POST',
			'/content/post/' . $post . '/sync',
			array(),
			array(
				'edition' => 'de',
				'source'  => 'wordpress-ai',
				'dry_run' => true,
			)
		);
		$this->assert_error( $refused, 409, 'sitechorus_baseline_unknown' );

		$started = $this->start_confirmed(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$item    = $this->job( (string) $started['job']['id'] )['items'][0];
		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( 'sitechorus_baseline_unknown', $item['error']['code'] );
		$this->assertStringContainsString( 'mark-up-to-date', (string) $item['error']['next_step']['cli'] );
	}

	public function test_item_titles_show_only_for_posts_the_reader_may_read(): void {
		$public  = $this->format_post( 'blocks-post.html', 'Watering tomatoes' );
		$private = $this->format_post( 'blocks-post.html', 'Our private plans' );
		wp_update_post(
			array(
				'ID'          => $private,
				'post_status' => 'private',
			)
		);

		$job_id = $this->start_ai( array( $public, $private ) );

		$this->login_with_application_password( $this->translator() );
		$items = $this->job( $job_id )['items'];

		$this->assertSame( array( 'Watering tomatoes', null ), array_column( $items, 'title' ) );
		$this->assertSame( array( $public, null ), array_column( $items, 'post' ), 'Another item does not name its post by ID either.' );

		// A run of the private post alone: neither the run's title nor its estimate's names it to the translator.
		$this->login_with_application_password( $this->admin() );
		$alone = $this->start_ai( array( $private ) );
		$this->assertStringContainsString( 'Our private plans" into German with WordPress AI', $this->job( $alone )['estimate']['title'], 'Its maker may read it.' );

		$this->login_with_application_password( $this->translator() );
		$run    = $this->job( $alone );
		$listed = array_column( $this->data( $this->api( 'GET', '/jobs' ) )['items'], null, 'id' )[ $alone ];

		foreach ( array( $run, $listed ) as $view ) {
			$this->assertSame( '1 post into German with WordPress AI', $view['title'] );
			$this->assertSame( $view['title'], $view['estimate']['title'] );
			$this->assertStringNotContainsString( 'Our private plans', (string) wp_json_encode( $view ) );
		}
	}
}
