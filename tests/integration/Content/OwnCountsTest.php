<?php
/**
 * Published posts of a term's own edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Index;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class OwnCountsTest extends RequestsTestCase {

	private int $garten;
	private int $gemuese;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();

		$this->garten  = $this->term_in( 'de', 'category', array( 'name' => 'Garten' ) );
		$this->gemuese = $this->term_in(
			'de',
			'category',
			array(
				'name'   => 'Gemüse',
				'parent' => $this->garten,
			)
		);
	}

	public function test_publishing_and_unpublishing_change_the_count(): void {
		$post = $this->post_in(
			'de',
			array(
				'post_status'   => 'draft',
				'post_category' => array( $this->garten ),
			)
		);
		$this->assertSame( 0, OwnCounts::of( $this->garten ) );

		wp_publish_post( $post );
		$this->assertSame( 1, OwnCounts::of( $this->garten ) );

		$this->post_in( 'de', array( 'post_category' => array( $this->garten ) ) );
		$this->assertSame( 2, OwnCounts::of( $this->garten ) );

		wp_trash_post( $post );
		$this->assertSame( 1, OwnCounts::of( $this->garten ) );
	}

	public function test_only_posts_of_the_terms_edition_count(): void {
		$english = $this->post_in( 'en', array( 'post_category' => array( $this->garten ) ) );
		$this->assertSame( 0, OwnCounts::of( $this->garten ) );

		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $english ), 'de' );
		$this->assertSame( 1, OwnCounts::of( $this->garten ) );

		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::post( $english ), 'en' );
		$this->assertSame( 0, OwnCounts::of( $this->garten ) );
	}

	public function test_term_relationship_changes_and_term_edition_changes_recount(): void {
		$post = $this->post_in( 'de', array( 'post_category' => array( $this->garten ) ) );
		$this->assertSame( 1, OwnCounts::of( $this->garten ) );

		wp_set_post_categories( $post, array( $this->gemuese ) );
		$this->assertSame( 0, OwnCounts::of( $this->garten ) );
		$this->assertSame( 1, OwnCounts::of( $this->gemuese ) );

		$english = $this->term_in( 'en', 'category', array( 'name' => 'Beds' ) );
		wp_set_post_categories( $post, array( $english ), true );
		$this->assertSame( 0, OwnCounts::of( $english ) );

		( new EditionAssignments() )->assign( Actor::system(), ObjectRef::term( $english ), 'de' );
		$this->assertSame( 1, OwnCounts::of( $english ) );

		wp_delete_post( $post, true );
		$this->assertSame( 0, OwnCounts::of( $this->gemuese ) );
		$this->assertSame( 0, OwnCounts::of( $english ) );
	}

	public function test_descendants_count_for_the_archive_unless_left_out(): void {
		$this->post_in( 'de', array( 'post_category' => array( $this->gemuese ) ) );

		$this->assertSame( 0, OwnCounts::of( $this->garten ) );
		$this->assertTrue( OwnCounts::has_own( $this->garten ) );
		$this->assertFalse( OwnCounts::has_own( $this->garten, false ) );
		$this->assertTrue( OwnCounts::has_own( get_term( $this->gemuese ) ) );
	}

	public function test_the_index_rebuild_recomputes_every_count(): void {
		$this->post_in( 'de', array( 'post_category' => array( $this->garten ) ) );
		$this->post_in( 'de', array( 'post_category' => array( $this->gemuese ) ) );
		delete_term_meta( $this->garten, OwnCounts::META );
		update_term_meta( $this->gemuese, OwnCounts::META, 7 );
		$tag = $this->term_in( 'de', 'post_tag', array( 'name' => 'Leer' ) );
		update_term_meta( $tag, OwnCounts::META, 3 );

		( new Index() )->rebuild( Actor::system(), true );
		$this->assertSame( 7, OwnCounts::of( $this->gemuese ), 'A dry run changes nothing.' );

		( new Index() )->rebuild( Actor::system() );

		$this->assertSame( 1, OwnCounts::of( $this->garten ) );
		$this->assertSame( 1, OwnCounts::of( $this->gemuese ) );
		$this->assertSame( 0, OwnCounts::of( $tag ) );
		$this->assertSame( '', get_term_meta( $tag, OwnCounts::META, true ) );
	}
}
