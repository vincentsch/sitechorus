<?php
/**
 * An estimate says why its run would translate nothing, in the sentence a
 * start with nothing to do answers, so a client need not read
 * `items.total` to tell the person.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Tests\Support\JobsTestCase;

final class NothingToDoNoteTest extends JobsTestCase {

	private const NOTHING_MATCHES = 'Nothing matches the selection, so no run was started.';

	public function test_an_estimate_for_a_selection_that_matches_nothing_says_so(): void {
		$body = array(
			'selection' => array( 'filter' => array( 'search' => 'No page has this title' ) ),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);

		$stored = $this->api( 'POST', '/jobs/estimate', array(), $body );
		$this->assertSame( 201, $stored->get_status() );
		$estimate = $this->data( $stored );
		$this->assertSame( 0, $estimate['items']['total'] );
		$this->assertSame( self::NOTHING_MATCHES, $estimate['note'] );
		$this->assertNotNull( $estimate['id'], 'POST /jobs/estimate stores the estimate, also one with nothing to do.' );
		$this->assertSame( self::NOTHING_MATCHES, $this->data( $this->api( 'GET', '/jobs/' . $estimate['id'] ) )['estimate']['note'] );

		$preview = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body + array( 'dry_run' => true ) ) );
		$this->assertSame( self::NOTHING_MATCHES, $preview['note'] );
		$this->assertNull( $preview['id'] );

		// POST /jobs answers the same sentence, on the dry run and on the real call.
		foreach ( array( true, false ) as $dry_run ) {
			$response = $this->api( 'POST', '/jobs', array(), $body + array( 'dry_run' => $dry_run ) );
			$this->assertSame( 200, $response->get_status() );
			$started = $this->data( $response );

			$this->assertNull( $started['job'] );
			$this->assertSame( self::NOTHING_MATCHES, $started['note'] );
			$this->assertSame( array( self::NOTHING_MATCHES ), $started['summary'] );
			$this->assertSame( self::NOTHING_MATCHES, $started['estimate']['note'] );
			$this->assertNull( $started['estimate']['id'], 'Nothing is stored for a start with nothing to do, also for a paid source.' );
		}
	}

	public function test_an_estimate_of_one_page_with_nothing_to_do_gives_its_reason(): void {
		$post = $this->format_post( 'blocks-post.html' );
		$this->translate_over_api( $post );

		$estimate = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array(),
				array(
					'selection' => array( 'ids' => array( $post ) ),
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)
		);
		$this->assertSame( 1, $estimate['items']['total'] );
		$this->assertSame( 'Already up to date.', $estimate['note'] );

		// The run of that one post answers the same reason, and its estimate says it too.
		$sync = $this->data(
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
		$this->assertNull( $sync['job'] );
		$this->assertSame( 'Already up to date.', $sync['note'] );
		$this->assertSame( 'Already up to date.', $sync['estimate']['note'] );
	}

	public function test_an_estimate_with_work_or_with_several_items_left_out_has_no_note(): void {
		$first  = $this->format_post( 'blocks-post.html', 'First' );
		$second = $this->format_post( 'blocks-post.html', 'Second' );
		$third  = $this->format_post( 'blocks-post.html', 'Third' );
		$this->translate_over_api( $second );
		$this->translate_over_api( $third );

		foreach ( array( array( $first ), array( $first, $second ), array( $second, $third ) ) as $ids ) {
			$body     = array(
				'selection' => array( 'ids' => $ids ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			);
			$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body ) );

			$this->assertNull( $estimate['note'], wp_json_encode( $ids ) . ': ' . wp_json_encode( $estimate['left_out'] ) );
			$this->assertNull( $this->estimate( $body )['estimate']['note'] );
		}
	}
}
