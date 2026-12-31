<?php
/**
 * An estimate's ID binds a free source as it binds a paid one: a start
 * that names it runs exactly the estimate's items, or is refused when
 * they changed. Without it, a free source starts with what the selection
 * gives at that moment.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Tests\Support\JobsTestCase;

final class FreeSourceEstimateTest extends JobsTestCase {

	/**
	 * A By hand run of the posts whose title names a fence.
	 *
	 * @return array<string,mixed>
	 */
	private static function body(): array {
		return array(
			'selection' => array( 'filter' => array( 'search' => 'Fence' ) ),
			'editions'  => array( 'de' ),
			'source'    => 'manual',
		);
	}

	/**
	 * The posts of a run's items.
	 *
	 * @param array<string,mixed> $job Run.
	 * @return list<int>
	 */
	private static function posts_of( array $job ): array {
		$posts = array_map( 'intval', array_column( $job['items'], 'post' ) );
		sort( $posts );

		return $posts;
	}

	public function test_an_estimate_whose_selection_grew_is_refused_and_a_start_without_it_takes_the_new_page(): void {
		$first    = $this->format_post( 'blocks-post.html', 'Fence one' );
		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), self::body() ) );
		$this->assertSame( 1, $estimate['items']['total'] );

		$second  = $this->format_post( 'blocks-post.html', 'Fence two' );
		$refused = $this->assert_error( $this->api( 'POST', '/jobs', array(), self::body() + array( 'confirm_estimate' => $estimate['id'] ) ), 409, 'sitechorus_estimate_changed' );

		$this->assertSame( 2, $refused['data']['details']['new_estimate']['items']['total'] );
		$this->assertSame( array(), $this->data( $this->api( 'GET', '/jobs' ) )['items'], 'Nothing was started.' );

		// Without the estimate's ID, By hand starts with what the selection gives now.
		$started = $this->api( 'POST', '/jobs', array(), self::body() );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$this->assertSame( array( $first, $second ), self::posts_of( $this->work( (string) $this->data( $started )['job']['id'] ) ) );
	}

	public function test_an_unchanged_estimate_starts_exactly_its_items_under_its_id(): void {
		$first    = $this->format_post( 'blocks-post.html', 'Fence one' );
		$second   = $this->format_post( 'blocks-post.html', 'Fence two' );
		$estimate = $this->data( $this->api( 'POST', '/jobs/estimate', array(), self::body() ) );

		$started = $this->api( 'POST', '/jobs', array(), self::body() + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $started->get_status(), (string) wp_json_encode( $started->get_data() ) );
		$job = $this->data( $started )['job'];

		$this->assertSame( $estimate['id'], $job['id'], 'The run is the estimate.' );
		$this->assertSame( array( $first, $second ), self::posts_of( $this->work( (string) $job['id'] ) ) );

		// One estimate starts one run.
		$this->assert_error( $this->api( 'POST', '/jobs', array(), self::body() + array( 'confirm_estimate' => $estimate['id'] ) ), 409, 'sitechorus_estimate_used' );

		// An estimate made for another source does not start a By hand run.
		$other = $this->data( $this->api( 'POST', '/jobs/estimate', array(), array( 'source' => 'wordpress-ai' ) + self::body() ) );
		$this->assertContains( 'source', $this->assert_error( $this->api( 'POST', '/jobs', array(), self::body() + array( 'confirm_estimate' => $other['id'] ) ), 409, 'sitechorus_estimate_mismatch' )['data']['details']['mismatched'] );
	}
}
