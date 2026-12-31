<?php
/**
 * What runs write into the activity log: one line per language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\JobsTestCase;

final class RunActivityTest extends JobsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'fr', 'French' );
	}

	/**
	 * Entries of the log, oldest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function entries(): array {
		return array_reverse( ( new ActivityLog() )->recent( Actor::system(), 200 ) );
	}

	/**
	 * Entries of one action, oldest first.
	 *
	 * @param string $action Action.
	 * @return list<array<string,mixed>>
	 */
	private function entries_of( string $action ): array {
		return array_values( array_filter( $this->entries(), static fn ( array $entry ): bool => $action === $entry['action'] ) );
	}

	/**
	 * A published page.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function page( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_content' => '<!-- wp:paragraph --><p>Write to us about ' . $title . '.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);
	}

	public function test_a_run_writes_one_line_per_language_with_its_words_and_no_line_per_item(): void {
		$pages = array( $this->page( 'Contact' ), $this->page( 'About us' ), $this->page( 'Opening hours' ) );

		$run = $this->work( $this->start_ai( $pages, array( 'de', 'fr' ) ) );
		$this->assertSame( 'done', $run['status'] );

		$this->assertSame( array(), $this->entries_of( 'copied' ), 'A run writes no line per item.' );

		$finished = $this->entries_of( 'run_finished' );
		$this->assertCount( 2, $finished, 'One line per language.' );
		$this->assertSame( array( 'de', 'fr' ), array_column( $finished, 'edition' ) );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated 3 items into German\. [\d,]+ words\.$/', $finished[0]['message'] );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated 3 items into French\. [\d,]+ words\.$/', $finished[1]['message'] );
		$this->assertSame( $run['id'], $finished[0]['details']['job'] );
		$this->assertSame( 'source', $finished[0]['details']['subject'] );
		$this->assertGreaterThan( 0, $finished[0]['details']['words'] );

		// The screen shows the line as it is: the source did the work.
		$this->assertSame( $finished[0]['message'], Labels::activity_sentence( $finished[0] ) );
	}

	public function test_a_run_of_one_item_names_it_and_failed_items_are_said(): void {
		$contact = $this->page( 'Contact' );
		$about   = $this->page( 'About us' );

		$this->ai->queue = array( 'text', 'http_error', 'http_error', 'http_error', 'http_error' );
		$run             = $this->work( $this->start_ai( array( $contact, $about ) ) );

		$this->assertSame( 'done', $run['status'] );
		$this->assertSame( 1, $run['progress']['failed'] );

		$finished = $this->entries_of( 'run_finished' );
		$this->assertCount( 1, $finished );
		$this->assertMatchesRegularExpression( '/^WordPress AI translated "(Contact|About us)" into German\. \d+ words\. 1 item could not be translated\.$/', $finished[0]['message'] );
	}

	public function test_a_run_by_hand_names_the_person_and_the_drafts(): void {
		$pages = array( $this->page( 'Contact' ), $this->page( 'About us' ) );

		$response = $this->api(
			'POST',
			'/jobs',
			array(),
			array(
				'selection' => array( 'ids' => $pages ),
				'editions'  => array( 'de' ),
				'source'    => 'manual',
			)
		);
		$this->assertSame( 202, $response->get_status() );
		$this->work( (string) $this->data( $response )['job']['id'] );

		$this->assertSame( array(), $this->entries_of( 'copied' ) );

		$finished = $this->entries_of( 'run_finished' );
		$this->assertCount( 1, $finished );
		$this->assertSame( 'Copied 2 items into German as drafts.', $finished[0]['message'] );
		$this->assertArrayNotHasKey( 'subject', $finished[0]['details'] );
		$this->assertSame( wp_get_current_user()->display_name . ' copied 2 items into German as drafts.', Labels::activity_sentence( $finished[0] ) );
	}

	public function test_copies_outside_runs_are_still_logged(): void {
		$contact = $this->page( 'Contact' );

		$this->assertContains( $this->api( 'POST', '/content/post/' . $contact . '/translations', array(), array( 'edition' => 'de' ) )->get_status(), array( 200, 201 ) );
		$this->assertCount( 1, $this->entries_of( 'copied' ) );
	}

	public function test_an_automatic_run_names_the_person_who_turned_it_on(): void {
		$entry = array(
			'user_id' => get_current_user_id(),
			'channel' => Actor::CHANNEL_AUTOMATIC,
			'client'  => '',
			'action'  => 'run_started',
			'message' => 'Automatic update of "Contact" in German with UnSpar.',
			'details' => array(),
		);
		$name  = wp_get_current_user()->display_name;

		$this->assertSame( 'Automatic update of "Contact" in German with UnSpar (turned on by ' . $name . ').', Labels::activity_sentence( $entry ) );
		$this->assertSame( 'Automatic update of "Contact" in German with UnSpar.', Labels::activity_sentence( array( 'user_id' => 0 ) + $entry ), 'Without the person, the title stays alone.' );

		$stopped = array(
			'action'  => 'run_cancelled',
			'message' => 'Finished a run: Automatic update of "Contact" in German with UnSpar. 1 done, 0 failed, 2 left out.',
		) + $entry;

		$this->assertSame( 'SiteChorus finished a run: Automatic update of "Contact" in German with UnSpar. 1 done, 0 failed, 2 left out.', Labels::activity_sentence( $stopped ) );
	}
}
