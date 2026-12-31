<?php
/**
 * Post slugs shared across editions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class SharedSlugsTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
	}

	/**
	 * Create a post the way a new post in an edition is created.
	 *
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $args    Post fields.
	 * @return int
	 */
	private function create_in( string $edition, array $args ): int {
		return EditionContext::creating_in(
			$edition,
			fn (): int => self::factory()->post->create( $args + array( 'post_status' => 'publish' ) )
		);
	}

	public function test_posts_in_different_editions_share_a_slug(): void {
		$english = $this->create_in( 'en', array( 'post_name' => 'tomatoes' ) );
		$german  = $this->create_in( 'de', array( 'post_name' => 'tomatoes' ) );

		$this->assertSame( 'tomatoes', get_post( $english )->post_name );
		$this->assertSame( 'tomatoes', get_post( $german )->post_name );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $german ) ) );
	}

	public function test_inside_one_edition_wordpress_rules_stay(): void {
		$this->create_in( 'de', array( 'post_name' => 'tomatoes' ) );
		$second = $this->create_in( 'de', array( 'post_name' => 'tomatoes' ) );
		$this->create_in( 'en', array( 'post_name' => 'tomatoes-2' ) );
		$third = $this->create_in( 'de', array( 'post_name' => 'tomatoes' ) );

		$this->assertSame( 'tomatoes-2', get_post( $second )->post_name );
		$this->assertSame( 'tomatoes-3', get_post( $third )->post_name, 'Only German posts count for the number.' );

		$feed = $this->create_in( 'de', array( 'post_name' => 'feed' ) );
		$this->assertSame( 'feed-2', get_post( $feed )->post_name, 'Feed words stay refused.' );
	}

	public function test_updating_a_post_keeps_its_shared_slug(): void {
		$this->create_in( 'en', array( 'post_name' => 'tomatoes' ) );
		$german = $this->create_in( 'de', array( 'post_name' => 'tomatoes' ) );

		wp_update_post(
			array(
				'ID'         => $german,
				'post_title' => 'Tomaten',
			)
		);

		$this->assertSame( 'tomatoes', get_post( $german )->post_name );
	}

	public function test_pages_share_a_slug_per_edition_and_parent(): void {
		$en_parent = $this->create_in(
			'en',
			array(
				'post_type' => 'page',
				'post_name' => 'garden',
			)
		);
		$de_parent = $this->create_in(
			'de',
			array(
				'post_type' => 'page',
				'post_name' => 'garden',
			)
		);
		$en_child  = $this->create_in(
			'en',
			array(
				'post_type'   => 'page',
				'post_name'   => 'beds',
				'post_parent' => $en_parent,
			)
		);
		$de_child  = $this->create_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'beds',
				'post_parent' => $de_parent,
			)
		);
		$attached  = self::factory()->attachment->create(
			array(
				'post_name'   => 'tools',
				'post_parent' => $de_parent,
			)
		);
		$tools     = $this->create_in(
			'de',
			array(
				'post_type'   => 'page',
				'post_name'   => 'tools',
				'post_parent' => $de_parent,
			)
		);

		$this->assertSame( 'garden', get_post( $de_parent )->post_name );
		$this->assertSame( 'beds', get_post( $en_child )->post_name );
		$this->assertSame( 'beds', get_post( $de_child )->post_name );
		$this->assertSame( 'tools', get_post( $attached )->post_name );
		$this->assertSame( 'tools-2', get_post( $tools )->post_name, 'Attachments belong to no edition and collide with every one.' );
	}

	public function test_posts_created_under_a_prefix_share_slugs(): void {
		$this->create_in( 'en', array( 'post_name' => 'tomatoes' ) );
		EditionContext::set_request_edition( 'de' );

		try {
			$german = self::factory()->post->create(
				array(
					'post_name'   => 'tomatoes',
					'post_status' => 'publish',
				)
			);
		} finally {
			EditionContext::set_request_edition( null );
		}

		$this->assertSame( 'tomatoes', get_post( $german )->post_name );
	}

	public function test_a_copy_gets_the_same_slug_in_its_edition(): void {
		$english = $this->create_in(
			'en',
			array(
				'post_title' => 'Tomatoes',
				'post_name'  => 'tomatoes',
			)
		);

		$report = ( new PostCopier() )->copy( Actor::system(), $english, 'de', 'publish' );

		$this->assertSame( 'tomatoes', get_post( (int) $report['post_id'] )->post_name );
	}
}
