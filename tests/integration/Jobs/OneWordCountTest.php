<?php
/**
 * One word count for a post, which is what its first translation sends:
 * the same in the Translations list before and after the background count
 * reaches it, in the estimate of its first translation, in Activity and the
 * Overview's words of the month (also for an item kept for a decision),
 * while the offer to translate it again counts what that run sends. The
 * post is one the background count has not reached, as after an upgrade,
 * because a counted post already reads the same everywhere.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\OverviewScreen;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_Post;

final class OneWordCountTest extends JobsTestCase {

	/**
	 * A published post the background count has not reached yet. Its
	 * image's alt text is one of its parts, which a count of the raw
	 * fields misses.
	 *
	 * @return int
	 */
	private function uncounted_post(): int {
		$content = '';

		foreach ( array( 'Water the beds in the morning.', 'Mulch keeps the soil moist.', 'Harvest the herbs before they flower.' ) as $text ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
		}

		$content .= "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.org/herb-spiral.jpg\" alt=\"A spiral of stones planted with thyme and sage\"/></figure>\n<!-- /wp:image -->";
		$post     = self::factory()->post->create(
			array(
				'post_title'   => 'Herb spiral',
				'post_name'    => 'herb-spiral',
				'post_excerpt' => '',
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
		$this->forget_count( $post );

		return $post;
	}

	/**
	 * The post as the background count has not reached it yet.
	 *
	 * @param int $post Post ID.
	 */
	private function forget_count( int $post ): void {
		delete_post_meta( $post, WordCounts::META );
		$this->assertSame( '', get_post_meta( $post, WordCounts::META, true ) );
	}

	/**
	 * The words the Translations list shows for a post (`GET /content`).
	 *
	 * @param int $post Post ID.
	 * @return int
	 */
	private function listed( int $post ): int {
		$items = $this->data( $this->api( 'GET', '/content', array( 'search' => 'Herb spiral' ) ) )['items'];

		foreach ( $items as $item ) {
			if ( $post === $item['id'] ) {
				return (int) $item['words'];
			}
		}

		$this->fail( 'The list shows the post.' );
	}

	/**
	 * The words of each run's Activity line, oldest first.
	 *
	 * @return list<int>
	 */
	private function activity_words(): array {
		$entries = array_reverse( ( new ActivityLog() )->recent( Actor::system(), 200 ) );

		return array_values( array_map( static fn ( array $entry ): int => (int) ( $entry['details']['words'] ?? 0 ), array_filter( $entries, static fn ( array $entry ): bool => 'run_finished' === $entry['action'] ) ) );
	}

	/**
	 * The Overview's words of the month (`GET /status`).
	 *
	 * @return int
	 */
	private function words_this_month(): int {
		return (int) $this->data( $this->api( 'GET', '/status' ) )['stats']['words_this_month'];
	}

	/**
	 * German's notes change through the API, which offers to translate its
	 * pages again.
	 *
	 * @param string $readers Where the readers live.
	 */
	private function change_notes( string $readers ): void {
		$response = $this->api( 'PATCH', '/settings', array(), array( 'translation_notes' => array( 'de' => array( 'readers' => $readers ) ) ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertNotNull( TranslateAgainOffers::of( 'de' ) );
	}

	/**
	 * The sentence of German's offer in `GET /status`.
	 *
	 * @return string
	 */
	private function offer_sentence(): string {
		foreach ( $this->data( $this->api( 'GET', '/status' ) )['attention'] as $row ) {
			if ( 'notes_changed' === $row['kind'] && 'de' === $row['edition'] ) {
				return (string) $row['sentence'];
			}
		}

		$this->fail( 'German\'s offer is under Needs attention.' );
	}

	/**
	 * The posts segmented while a callback runs, by ID (each segmenting
	 * reads the post's translatable custom fields once).
	 *
	 * @param callable():void $work What runs.
	 * @return list<int>
	 */
	private static function segmented_during( callable $work ): array {
		$segmented = array();
		$probe     = static function ( mixed $keys, string $type, \WP_Post $post ) use ( &$segmented ): mixed {
			unset( $type );
			$segmented[] = (int) $post->ID;

			return $keys;
		};
		add_filter( 'sitechorus_translatable_meta_keys', $probe, 10, 3 );

		try {
			$work();
		} finally {
			remove_filter( 'sitechorus_translatable_meta_keys', $probe, 10 );
		}

		return $segmented;
	}

	/**
	 * The Overview, rendered.
	 */
	private static function overview(): void {
		ob_start();

		try {
			OverviewScreen::render();
		} finally {
			ob_end_clean();
		}
	}

	public function test_a_post_not_counted_yet_reads_the_same_words_in_the_list_the_estimate_activity_and_the_month(): void {
		$post = $this->uncounted_post();
		$raw  = get_post( $post );
		$this->assertInstanceOf( WP_Post::class, $raw );
		$this->assertNotSame( ContentCatalog::count_words( $raw->post_title . "\n" . $raw->post_excerpt . "\n" . $raw->post_content ), WordCounts::parts_of( $raw ), 'The raw fields count other words than the parts.' );

		// The list before and after the background count.
		$before = $this->listed( $post );
		( new WordCounts() )->count( $raw );
		$this->assertNotSame( '', get_post_meta( $post, WordCounts::META, true ) );
		$this->assertSame( $before, $this->listed( $post ), 'The number does not change when the background count arrives.' );

		// The estimate of its first translation.
		$this->forget_count( $post );
		$estimate = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];
		$this->assertSame( $before, (int) $estimate['words'] );

		// Activity and the words of the month after the run.
		$run = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( $before ), $this->activity_words() );
		$this->assertSame( $before, $this->words_this_month() );

		// The offer to translate it again counts what that run sends: every part but the address.
		$this->forget_count( $post );
		$again = $this->estimate(
			array(
				'selection' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'any',
					),
				),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
				'again'     => true,
			)
		)['estimate'];
		$facts = TranslateAgainOffers::facts( 'de' );
		$this->assertSame( 1, $facts['pages'] );
		$this->assertGreaterThan( 0, $facts['words'] );
		$this->assertSame( (int) $again['words'], $facts['words'], 'The offer counts the words of the run it starts.' );
		$this->assertSame( $before - WordCounts::slug_words( 'herb-spiral', 'post' ), $facts['words'], 'No address is translated again.' );

		// An update whose item is kept for a decision: Activity and the words of the month count it the same way.
		$target = (int) ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->edit_parts( $target, array( $this->key_of( $post, 'Mulch keeps the soil moist.' ) => 'Mulch hält den Boden feucht.' ) );
		$this->edit(
			$post,
			array(
				'Water the beds in the morning.' => 'Water the beds early in the morning.',
				'Mulch keeps the soil moist.'    => 'Mulch keeps the soil moist for days.',
			)
		);
		$update = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( 'kept_for_decision', $update['items'][0]['status'], (string) wp_json_encode( $update['items'] ) );
		$this->assertGreaterThan( 0, (int) $update['items'][0]['words'] );

		$lines = $this->activity_words();
		$this->assertSame( array( $before, (int) $update['items'][0]['words'] ), $lines );
		$this->assertSame( array_sum( $lines ), $this->words_this_month(), 'The words of the month count the item kept for a decision, as Activity does.' );
	}

	public function test_the_offer_says_the_words_of_the_run_it_starts_or_up_to_about_them_while_parts_edited_by_hand_stay(): void {
		$post = $this->uncounted_post();
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$again = array(
			'selection' => array(
				'filter' => array(
					'edition' => 'de',
					'status'  => 'any',
				),
			),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
			'again'     => true,
		);

		// No part edited by hand: the offer says the words of the run it starts.
		$this->change_notes( 'Austria' );
		$this->forget_count( $post );
		$sentence = $this->offer_sentence();
		$run      = (int) $this->estimate( $again )['estimate']['words'];
		$this->assertStringContainsString( 'Translate it again? About ' . number_format_i18n( Labels::rounded( $run ) ) . ' words.', $sentence );
		$this->assertStringNotContainsString( 'Up to', $sentence );
		$this->assertNotContains( $post, self::segmented_during( static fn () => self::overview() ), 'A second Overview load segments no original.' );

		// One part edited by hand in the German translation, which the run keeps: the offer counts every part, as the most the run takes.
		$target = (int) ( new Sync() )->member_for( $post, 'de' )?->ref->id;
		$this->edit_parts( $target, array( $this->key_of( $post, 'Mulch keeps the soil moist.' ) => 'Mulch hält den Boden feucht.' ) );
		$this->forget_count( $post );
		$all      = WordCounts::parts_of( get_post( $post ) );
		$sentence = $this->offer_sentence();
		$run      = $this->estimate( $again )['estimate'];
		$this->assertLessThan( $all, (int) $run['words'], 'The run leaves the part edited by hand out.' );
		$this->assertStringContainsString( '1 part you edited by hand stays as it is.', (string) $run['sentence'] );
		$this->assertSame( $all, TranslateAgainOffers::facts( 'de' )['words'] );
		$this->assertStringContainsString( 'Translate it again? Up to about ' . number_format_i18n( Labels::rounded( $all ) ) . ' words.', $sentence );
		$this->assertNotContains( $post, self::segmented_during( static fn () => self::overview() ), 'A second Overview load segments no original.' );

		// With no time left for segmenting, the words are the raw fields' count, which can be lower than the parts', so they are no most: the sentence says "About", also with the part edited by hand.
		$this->forget_count( $post );
		$raw = WordCounts::raw_parts_of( get_post( $post ) );
		$this->assertLessThan( $all, $raw, 'The raw fields miss the image\'s alternative text.' );
		add_filter( 'sitechorus_word_count_budget', '__return_zero' );

		try {
			$facts    = TranslateAgainOffers::facts( 'de' );
			$sentence = $this->offer_sentence();
		} finally {
			remove_filter( 'sitechorus_word_count_budget', '__return_zero' );
		}

		$this->assertTrue( $facts['edited'] ?? false );
		$this->assertTrue( $facts['estimated'] ?? false );
		$this->assertSame( $raw, $facts['words'] );
		$this->assertStringContainsString( 'Translate it again? About ' . number_format_i18n( Labels::rounded( $raw ) ) . ' words.', $sentence );
		$this->assertStringNotContainsString( 'Up to', $sentence );
	}

	public function test_words_counted_on_the_spot_are_stored_so_the_next_status_segments_nothing(): void {
		$post = $this->uncounted_post();
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$this->change_notes( 'Austria' );
		$this->forget_count( $post );
		$words = WordCounts::parts_of( get_post( $post ) );
		$this->forget_count( $post );

		// The first `GET /status` counts the original for the offer, as the background count would, and stores it.
		$this->assertContains( $post, self::segmented_during( fn () => $this->offer_sentence() ) );
		$this->assertSame(
			array(
				'words'   => $words,
				'version' => WordCounts::VERSION,
			),
			get_post_meta( $post, WordCounts::META, true )
		);

		// The second segments nothing.
		$this->assertSame( array(), self::segmented_during( fn () => $this->offer_sentence() ) );

		// Lists that never show words do not count them.
		$this->forget_count( $post );
		$items = array();
		$this->assertSame(
			array(),
			self::segmented_during(
				static function () use ( &$items ): void {
					$items = ( new ContentCatalog() )->list( Actor::system(), array( 'search' => 'Herb spiral' ), 20, null, false )['items'];
				}
			)
		);
		$this->assertSame( array( null ), array_values( array_unique( array_column( $items, 'words' ) ) ) );
		$this->assertSame( '', get_post_meta( $post, WordCounts::META, true ) );
	}

	public function test_counting_for_the_offer_takes_limited_time_and_a_change_of_the_notes_counts_no_words(): void {
		$post = $this->uncounted_post();
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$parts = WordCounts::parts_of( get_post( $post ) );
		$raw   = WordCounts::raw_parts_of( get_post( $post ) );
		$this->forget_count( $post );
		$this->assertLessThan( $parts, $raw, 'The raw fields miss the image\'s alternative text.' );

		// A change of the notes says how many pages it would offer, which needs no words: a dry run and the real change segment and store nothing.
		$summary   = array();
		$segmented = self::segmented_during(
			function () use ( &$summary ): void {
				$response = $this->api( 'PATCH', '/settings', array( 'dry_run' => 'true' ), array( 'translation_notes' => array( 'de' => array( 'readers' => 'Austria' ) ) ) );
				$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
				$summary = $this->data( $response )['summary'];
			}
		);
		$this->assertSame( array(), $segmented );
		$this->assertContains( 'From now on, German pages would be translated with the new instructions, and SiteChorus would offer to translate their 1 page again.', $summary );
		$this->assertNull( TranslateAgainOffers::of( 'de' ) );
		$this->assertSame( array(), self::segmented_during( fn () => $this->change_notes( 'Austria' ) ) );
		$this->assertSame( '', get_post_meta( $post, WordCounts::META, true ) );

		// With no time left for segmenting, the offer counts the raw fields and stores nothing. That count can be lower than the parts', so the sentence still says "About".
		$sentence = '';
		add_filter( 'sitechorus_word_count_budget', '__return_zero' );

		try {
			$segmented = self::segmented_during(
				function () use ( &$sentence ): void {
					$sentence = $this->offer_sentence();
				}
			);
		} finally {
			remove_filter( 'sitechorus_word_count_budget', '__return_zero' );
		}

		$this->assertSame( array(), $segmented );
		$this->assertStringContainsString( 'Translate it again? About ' . number_format_i18n( Labels::rounded( $raw ) ) . ' words.', $sentence );
		$this->assertSame( '', get_post_meta( $post, WordCounts::META, true ), 'The raw count is stored nowhere.' );

		// The next read with time for it counts the parts and stores them, as before.
		$this->assertContains(
			$post,
			self::segmented_during(
				function () use ( &$sentence ): void {
					$sentence = $this->offer_sentence();
				}
			)
		);
		$this->assertStringContainsString( 'Translate it again? About ' . number_format_i18n( Labels::rounded( $parts ) ) . ' words.', $sentence );
		$this->assertSame(
			array(
				'words'   => $parts,
				'version' => WordCounts::VERSION,
			),
			get_post_meta( $post, WordCounts::META, true )
		);
	}

	public function test_an_estimate_of_an_update_says_its_words_are_those_that_changed(): void {
		$post = $this->uncounted_post();
		$this->assertSame( 'done', $this->work( $this->start_ai( array( $post ) ) )['status'] );
		$this->edit( $post, array( 'Water the beds in the morning.' => 'Water the beds early in the morning.' ) );

		$estimate = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		)['estimate'];

		$this->assertSame( 1, $estimate['items']['update'] );
		$this->assertMatchesRegularExpression( '/^1 post, about \d+ words? that changed\. Runs with your key;/', $estimate['sentence'] );
	}
}
