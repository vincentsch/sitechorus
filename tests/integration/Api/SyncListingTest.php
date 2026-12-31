<?php
/**
 * Up to date and outdated translations in the content list.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\ApiTestCase;

final class SyncListingTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->login_with_application_password( $this->admin() );
	}

	/**
	 * A published post with a published German translation from the segments workflow.
	 *
	 * @param string $title Title.
	 * @return array{source:int,target:int}
	 */
	private function translated( string $title ): array {
		$source = self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_content' => "<p>Sow in spring.</p>\n<p>Water in summer.</p>",
			)
		);
		$parts  = array();

		foreach ( ( new PostSegmenter() )->segment( get_post( $source ), false )->segments() as $segment ) {
			$parts[] = array(
				'key'  => $segment->key,
				'hash' => $segment->hash,
				'text' => 'DE ' . $segment->text,
			);
		}

		$target = ( new Sync() )->apply_parts( Actor::system(), $source, 'de', $parts, array( 'status' => 'publish' ) )['post_id'];

		return array(
			'source' => $source,
			'target' => $target,
		);
	}

	public function test_outdated_and_up_to_date_translations_are_listed_with_their_outstanding_work(): void {
		$current  = $this->translated( 'Beans' );
		$behind   = $this->translated( 'Peas' );
		$by_hand  = self::factory()->post->create( array( 'post_title' => 'Copied' ) );
		$draft_de = ( new PostCopier() )->copy( Actor::system(), $by_hand, 'de' )['post_id'];

		wp_update_post(
			array(
				'ID'           => $behind['target'],
				'post_content' => "<p>Im Frühling säen.</p>\n<p>DE Water in summer.</p>",
			)
		);
		wp_update_post(
			array(
				'ID'           => $behind['source'],
				'post_content' => "<p>Sow in early spring.</p>\n<p>Water in summer.</p>",
				'post_title'   => 'Peas and more',
			)
		);

		$outdated = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'outdated',
				)
			)
		);
		$this->assertSame( array( $behind['source'] ), array_column( $outdated['items'], 'id' ) );
		$this->assertSame(
			array(
				'id'                   => $behind['target'],
				'role'                 => 'translation',
				'status'               => 'outdated',
				'needs_update'         => true,
				'conflicts'            => 1,
				'left_untranslated_by' => null,
				'market_reason'        => null,
				'taken_by'             => null,
				'url'                  => null,
				// The changed title; the edited paragraph waits for a decision instead.
				'changed_parts'        => 1,
			),
			$outdated['items'][0]['translations']['de']
		);

		$up_to_date = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'up_to_date',
				)
			)
		);
		$this->assertSame( array( $current['source'] ), array_column( $up_to_date['items'], 'id' ) );
		$this->assertFalse( $up_to_date['items'][0]['translations']['de']['needs_update'] );

		$drafts = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'draft',
				)
			)
		);
		$this->assertSame( array( $by_hand ), array_column( $drafts['items'], 'id' ) );
		$this->assertSame(
			array(),
			array_column(
				$this->data(
					$this->api(
						'GET',
						'/content',
						array(
							'edition' => 'de',
							'status'  => 'unknown_baseline',
						)
					)
				)['items'],
				'id'
			)
		);

		$detail = $this->data( $this->api( 'GET', '/content/post/' . $current['target'] ) );
		$this->assertSame( 'up_to_date', $detail['status'] );
		$this->assertSame( 'agent', $detail['baseline']['source'] );
		$this->assertSame( array( 'user', 'channel' ), array_keys( $detail['baseline']['by'] ) );
		$this->assertNull( $detail['baseline']['by']['user'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $detail['baseline']['created_at'] );
		$this->assertSame( 26, strlen( $detail['baseline']['id'] ) );

		$copy = $this->data( $this->api( 'GET', '/content/post/' . $draft_de ) );
		$this->assertSame( 'draft', $copy['status'] );
		$this->assertSame( 'manual', $copy['baseline']['source'] );

		$original = $this->data( $this->api( 'GET', '/content/post/' . $behind['source'] ) );
		$this->assertNull( $original['baseline'], 'An original has no baseline.' );
		$this->assertSame( 1, $original['members']['de']['conflicts'] );
	}

	public function test_words_come_from_the_cached_count_and_are_counted_the_same_way_before_it(): void {
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'Garlic',
				'post_excerpt' => '',
				'post_content' => '<p>Plant it in autumn.</p><img src="https://garden.example/garlic.jpg" alt="Garlic bulbs">',
			)
		);

		$words = fn (): int => $this->data( $this->api( 'GET', '/content', array( 'kind' => 'post' ) ) )['items'][0]['words'];

		// The words a new translation sends: its parts and its slug ("garlic").
		$this->assertSame( 8, $words(), 'Cached on save: the words of every part, image texts included, and the slug.' );

		delete_post_meta( $post, '_sitechorus_words' );
		$this->assertSame( 8, $words(), 'Without a cached count, the parts are counted on the spot as the background count will, so the number stays the same.' );
	}
}
