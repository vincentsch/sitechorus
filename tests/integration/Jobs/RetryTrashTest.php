<?php
/**
 * A retry leaves out the failed items whose original is in the trash, as
 * it leaves out those whose original was deleted: nothing is estimated,
 * sent or charged for them, and the Runs screen says why. Restored, the
 * original is in the next retry again. Checking which failed items are in
 * order reads no post meta it does not need.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Admin\JobsScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Jobs\FailedItems;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;

final class RetryTrashTest extends JobsTestCase {

	/**
	 * The post, language and status of each item of a run.
	 *
	 * @param array<string,mixed> $job Run.
	 * @return list<array{0:int,1:string,2:string}>
	 */
	private static function pairs( array $job ): array {
		return array_map( static fn ( array $item ): array => array( (int) $item['post'], (string) $item['edition'], (string) $item['status'] ), $job['items'] );
	}

	public function test_a_retry_leaves_out_an_original_in_the_trash_until_it_is_restored(): void {
		$first  = $this->format_post( 'blocks-post.html', 'First' );
		$second = $this->format_post( 'blocks-post.html', 'Second' );
		$job_id = $this->start_ai( array( $first, $second ) );

		// The fake source refuses both.
		$this->ai->queue = array( 'http_error', 'http_error' );
		$this->assertSame( array( array( $first, 'de', 'failed' ), array( $second, 'de', 'failed' ) ), self::pairs( $this->work( $job_id ) ) );

		$retry  = array( 'selection' => array( 'job_items_failed_of' => $job_id ) );
		$before = $this->estimate( $retry )['estimate'];
		$this->assertSame( 2, $before['items']['total'] );

		wp_trash_post( $first );

		$estimate = $this->estimate( $retry )['estimate'];
		$this->assertSame( 1, $estimate['items']['total'], 'The original in the trash is left out.' );
		$this->assertSame( intdiv( (int) $before['words'], 2 ), $estimate['words'], 'Its words are not counted.' );
		$this->assertSame( array(), $estimate['left_out'], 'It is not an item at all, as for a deleted original.' );

		$this->ai->calls = array();
		$started         = $this->start_confirmed( $retry );
		$this->assertSame( array( array( $second, 'de', 'done' ) ), self::pairs( $this->work( (string) $started['job']['id'] ) ) );
		$this->assertNotEmpty( $this->ai->calls );
		$this->assertSame( array(), array_filter( $this->ai->calls, static fn ( array $call ): bool => str_contains( $call['prompt'], 'First' ) ), 'Nothing of the original in the trash was sent.' );
		$this->assertSame( 'trash', get_post_status( $first ) );

		// Restored, it is in the next retry of the first run again.
		wp_untrash_post( $first );

		$again = $this->estimate( $retry )['estimate'];
		$this->assertSame( 1, $again['items']['total'] );
		$this->assertSame( array( array( $first, 'de', 'done' ) ), self::pairs( $this->work( (string) $this->start_confirmed( $retry )['job']['id'] ) ) );
	}

	public function test_a_retry_leaves_out_a_failed_update_whose_original_is_in_the_trash(): void {
		$first  = $this->format_post( 'blocks-post.html', 'First' );
		$second = $this->format_post( 'blocks-post.html', 'Second' );

		// Both have a German translation, and both originals change afterwards.
		$this->assertSame( array( array( $first, 'de', 'done' ), array( $second, 'de', 'done' ) ), self::pairs( $this->work( $this->start_ai( array( $first, $second ) ) ) ) );

		foreach ( array( $first, $second ) as $post ) {
			$change = $first === $post ? ' Only the first page says this.' : ' Changed since.';

			wp_update_post(
				wp_slash(
					array(
						'ID'           => $post,
						'post_content' => str_replace( '</p>', $change . '</p>', (string) get_post_field( 'post_content', $post ) ),
					)
				)
			);
		}

		// The updates fail.
		$job_id          = $this->start_ai( array( $first, $second ) );
		$this->ai->queue = array( 'http_error', 'http_error' );
		$this->assertSame( array( array( $first, 'de', 'failed' ), array( $second, 'de', 'failed' ) ), self::pairs( $this->work( $job_id ) ) );

		$retry  = array( 'selection' => array( 'job_items_failed_of' => $job_id ) );
		$before = $this->estimate( $retry )['estimate'];
		$this->assertSame( 2, $before['items']['total'] );

		// The original goes to the trash; its German version stays where it is.
		$german = (int) ( new Sync() )->member_for( $first, 'de' )?->ref->id;
		$text   = (string) get_post_field( 'post_content', $german );
		wp_trash_post( $first );
		$this->assertNotSame( 'trash', get_post_status( $german ) );

		$estimate = $this->estimate( $retry )['estimate'];
		$this->assertSame( 1, $estimate['items']['total'], 'The update of the original in the trash is left out.' );
		$this->assertSame( array(), $estimate['left_out'] );

		// Restored as it was, its update is in the retry again.
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		wp_untrash_post( $first );
		remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		$this->assertSame( 'publish', get_post_status( $first ) );
		$this->assertSame( 2, $this->estimate( $retry )['estimate']['items']['total'] );
		wp_trash_post( $first );

		$this->ai->calls = array();
		$started         = $this->start_confirmed( $retry );
		$this->assertSame( array( array( $second, 'de', 'done' ) ), self::pairs( $this->work( (string) $started['job']['id'] ) ) );
		$this->assertNotEmpty( array_filter( $this->ai->calls, static fn ( array $call ): bool => str_contains( $call['prompt'], 'Changed since.' ) ), 'The other update was sent.' );
		$this->assertSame( array(), array_filter( $this->ai->calls, static fn ( array $call ): bool => str_contains( $call['prompt'], 'Only the first page says this.' ) ), 'Nothing of the original in the trash was sent.' );
		$this->assertSame( $text, (string) get_post_field( 'post_content', $german ), 'Its version was not written.' );

		// The Runs screen says why the failed update needs nothing, and that a later run translated the other.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'page' => Screens::JOBS,
			'job'  => $job_id,
		);
		ob_start();

		try {
			JobsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
			$_GET = array();
		}

		$this->assertSame( 1, substr_count( $html, 'Its original is gone or in the trash.' ) );
		$this->assertSame( 1, substr_count( $html, 'A later run translated it.' ) );
		$this->assertStringNotContainsString( 'It is up to date now.', $html );
	}

	public function test_checking_which_failed_items_are_in_order_reads_no_post_meta_of_their_originals(): void {
		global $wpdb;

		$pages = array();

		for ( $number = 1; $number <= 10; $number++ ) {
			$pages[] = $this->format_post( 'blocks-post.html', 'Page ' . $number );
		}

		$this->assertSame( 'done', $this->work( $this->start_ai( $pages ) )['status'] );

		// Ten runs whose update failed, one of them for an original in the trash since.
		$runs = array();

		foreach ( $pages as $page ) {
			$this->edit( $page, array( '</p>' => ' Changed since.</p>' ) );
			$runs[]          = $this->start_ai( array( $page ) );
			$this->ai->queue = array( 'http_error' );
			$this->assertSame( 'failed', $this->work( end( $runs ) )['status'] );
		}

		wp_trash_post( $pages[0] );

		foreach ( $pages as $page ) {
			clean_post_cache( $page );
		}

		$queries = array();
		$listen  = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;

			return $query;
		};
		add_filter( 'query', $listen );

		try {
			$settled = ( new FailedItems() )->settled_in( $runs );
		} finally {
			remove_filter( 'query', $listen );
		}

		$this->assertSame( array( FailedItems::IN_ORDER ), array_values( $settled[ $runs[0] ] ?? array() ), 'The update of the original in the trash is in order.' );
		// Loading a post's meta reads the post meta table itself; the groups' query only looks up the market marks in it.
		$reads = '/^\s*SELECT\s[^()]*\sFROM\s+`?' . preg_quote( $wpdb->postmeta, '/' ) . '\b/i';
		$this->assertSame( array(), array_values( array_filter( $queries, static fn ( string $query ): bool => 1 === preg_match( $reads, $query ) ) ), 'No query of the post meta table ran.' );

		foreach ( $pages as $page ) {
			$this->assertFalse( wp_cache_get( $page, 'post_meta' ), 'No original\'s post meta is in the cache.' );
		}
	}
}
