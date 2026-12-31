<?php
/**
 * The decision, author, any-status and ID filters of the content list, and
 * the same filters as run selections.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Editions\EditionContext;
use SiteChorus\Tests\Support\JobsTestCase;

final class ContentFiltersTest extends JobsTestCase {

	/**
	 * A post whose German translation needs a decision.
	 *
	 * @var int
	 */
	private int $decision;

	/**
	 * A post with an up-to-date German translation.
	 *
	 * @var int
	 */
	private int $calm;

	/**
	 * A post without a German translation, by another author.
	 *
	 * @var int
	 */
	private int $missing;

	/**
	 * The other author.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		parent::set_up();

		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->decision = $this->format_post( 'blocks-post.html', 'Watering tomatoes' );
		$this->calm     = $this->format_post( 'blocks-post.html', 'Sowing beans' );
		$this->missing  = self::factory()->post->create(
			array(
				'post_title'   => 'Pruning roses',
				'post_status'  => 'publish',
				'post_author'  => $this->author,
				'post_content' => '<!-- wp:paragraph --><p>Cut above an outward bud.</p><!-- /wp:paragraph -->',
			)
		);

		$translation = (int) $this->translate_over_api( $this->decision )['translation']['id'];
		$this->translate_over_api( $this->calm );
		$this->mark_decision( $translation );
	}

	/**
	 * Give a tracked translation an open decision, as a hand edit whose
	 * original changed leaves it.
	 *
	 * @param int $translation Translation post.
	 */
	private function mark_decision( int $translation ): void {
		global $wpdb;

		$wpdb->update( $wpdb->prefix . 'sitechorus_records', array( 'conflicts' => 1 ), array( 'target_id' => $translation ) );
	}

	/**
	 * IDs of a content list.
	 *
	 * @param array<string,string> $query Filters.
	 * @return list<int>
	 */
	private function ids( array $query ): array {
		$response = $this->api( 'GET', '/content', $query );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_map( 'intval', array_column( $this->data( $response )['items'], 'id' ) );
	}

	public function test_conflicts_lists_the_originals_whose_translation_needs_a_decision(): void {
		$this->assertSame(
			array( $this->decision ),
			$this->ids(
				array(
					'edition'   => 'de',
					'conflicts' => 'true',
				)
			)
		);

		// With a status both apply: the translation with the decision is up to date in its cached state.
		$this->assertSame(
			array(),
			$this->ids(
				array(
					'edition'   => 'de',
					'status'    => 'missing',
					'conflicts' => 'true',
				)
			)
		);

		// `false` is no filter: `edition` alone lists objects in German.
		$german = $this->ids(
			array(
				'edition'   => 'de',
				'conflicts' => 'false',
			)
		);
		$this->assertNotContains( $this->decision, $german );
		$this->assertCount( 2, $german );
	}

	public function test_conflicts_needs_a_language_and_works_for_posts_only(): void {
		$this->assert_error( $this->api( 'GET', '/content', array( 'conflicts' => 'true' ) ), 400, 'sitechorus_invalid_filter' );
		$this->assert_error(
			$this->api(
				'GET',
				'/content',
				array(
					'edition'   => 'de',
					'conflicts' => 'true',
					'kind'      => 'term',
				)
			),
			400,
			'sitechorus_filter_unsupported'
		);
		$this->assert_error(
			$this->api(
				'GET',
				'/content',
				array(
					'edition'   => 'de',
					'conflicts' => 'true',
					'taxonomy'  => 'category',
				)
			),
			400,
			'sitechorus_filter_unsupported'
		);
		$this->assertSame(
			400,
			$this->api(
				'GET',
				'/content',
				array(
					'edition'   => 'de',
					'conflicts' => 'maybe',
				)
			)->get_status()
		);
	}

	public function test_author_lists_posts_by_one_person(): void {
		$this->assertSame(
			array( $this->missing ),
			$this->ids(
				array(
					'author'  => (string) $this->author,
					'edition' => 'de',
					'status'  => 'any',
				)
			)
		);
		$this->assertSame( array( $this->missing ), $this->ids( array( 'author' => (string) $this->author ) ), 'Without a kind the list holds posts only.' );

		$this->assert_error(
			$this->api(
				'GET',
				'/content',
				array(
					'author' => (string) $this->author,
					'kind'   => 'term',
				)
			),
			400,
			'sitechorus_filter_unsupported'
		);
		$this->assertSame( 400, $this->api( 'GET', '/content', array( 'author' => 'lena' ) )->get_status() );
		$this->assertSame( 400, $this->api( 'GET', '/content', array( 'author' => '0' ) )->get_status() );
	}

	public function test_status_any_lists_every_original_and_include_narrows_to_ids(): void {
		$all = $this->ids(
			array(
				'edition' => 'de',
				'status'  => 'any',
				'kind'    => 'post',
			)
		);

		$this->assertSame( array( $this->decision, $this->calm, $this->missing ), $all, 'Every English original, whatever its German status; no German post.' );
		$this->assertSame(
			array( $this->calm, $this->missing ),
			$this->ids(
				array(
					'edition' => 'de',
					'status'  => 'any',
					'include' => $this->missing . ',' . $this->calm,
				)
			)
		);

		$this->assertSame( 400, $this->api( 'GET', '/content', array( 'include' => 'one,two' ) )->get_status() );
		$this->assert_error( $this->api( 'GET', '/content', array( 'include' => implode( ',', range( 1, 101 ) ) ) ), 400, 'sitechorus_invalid_filter' );
	}

	public function test_status_any_also_lists_unlinked_posts_of_the_language_and_runs_leave_them_out(): void {
		$german = EditionContext::creating_in(
			'de',
			fn () => self::factory()->post->create(
				array(
					'post_title'   => 'Kräuterspirale',
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:paragraph --><p>Eine Spirale aus Steinen.</p><!-- /wp:paragraph -->',
				)
			)
		);

		$all = $this->ids(
			array(
				'edition' => 'de',
				'status'  => 'any',
				'kind'    => 'post',
			)
		);
		$this->assertContains( $german, $all, 'An unlinked German post is listed, so it can be linked.' );
		$this->assertCount( 4, $all );

		$this->assertNotContains(
			$german,
			$this->ids(
				array(
					'edition' => 'de',
					'status'  => 'missing',
				)
			)
		);

		// A run into German from the same list leaves the German post out: it is no source for its own language.
		$estimate = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array( 'dry_run' => 'true' ),
				array(
					'selection' => array(
						'filter' => array(
							'edition' => 'de',
							'status'  => 'any',
							'kind'    => 'post',
						),
					),
					'editions'  => array( 'de' ),
					'source'    => 'manual',
				)
			)
		);
		$this->assertSame( 3, $estimate['posts'], (string) wp_json_encode( $estimate ) );
		$this->assertSame( 3, $estimate['items']['total'] );
	}

	public function test_a_run_can_be_estimated_from_each_filter(): void {
		$estimate = static fn ( array $filter ): array => array(
			'selection' => array( 'filter' => $filter ),
			'editions'  => array( 'de' ),
			'source'    => 'manual',
		);

		$decisions = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array( 'dry_run' => 'true' ),
				$estimate(
					array(
						'edition'   => 'de',
						'conflicts' => 'true',
					)
				)
			)
		);
		$this->assertSame( 1, $decisions['posts'], (string) wp_json_encode( $decisions ) );
		$this->assertSame( 1, $decisions['items']['total'] );

		$by_author = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array( 'dry_run' => 'true' ),
				$estimate(
					array(
						'edition' => 'de',
						'status'  => 'missing',
						'author'  => (string) $this->author,
					)
				)
			)
		);
		$this->assertSame( 1, $by_author['posts'], (string) wp_json_encode( $by_author ) );
		$this->assertSame( 1, $by_author['items']['create'] );

		$everything = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array( 'dry_run' => 'true' ),
				$estimate(
					array(
						'edition' => 'de',
						'status'  => 'any',
						'kind'    => 'post',
					)
				)
			)
		);
		$this->assertSame( 3, $everything['posts'] );
	}

	public function test_a_status_filter_without_a_language_asks_about_each_target_language(): void {
		$this->add_edition( 'fr', 'French' );

		$answer = $this->data(
			$this->api(
				'POST',
				'/jobs/estimate',
				array( 'dry_run' => 'true' ),
				array(
					'selection' => array(
						'filter' => array(
							'status' => 'missing',
							'kind'   => 'post',
						),
					),
					'editions'  => array( 'de', 'fr' ),
					'source'    => 'manual',
				)
			)
		);

		// Missing in German: one post; missing in French: all three.
		$this->assertSame( 4, $answer['items']['create'], (string) wp_json_encode( $answer ) );
		$this->assertSame( 3, $answer['posts'] );
	}
}
