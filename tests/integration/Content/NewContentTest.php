<?php
/**
 * Which edition new and existing content belongs to.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentHooks;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Tests\Support\EditionsTestCase;

final class NewContentTest extends EditionsTestCase {

	public function test_new_posts_and_terms_get_the_main_edition(): void {
		$post = self::factory()->post->create();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$term = self::factory()->category->create();

		foreach ( array( ObjectRef::post( $post ), ObjectRef::post( $page ), ObjectRef::term( $term ) ) as $ref ) {
			$this->assertSame( 'en', $this->stored_edition( $ref ), $ref->key() );
			$this->assert_consistent( $ref );
		}

		$this->assertSame( array( EditionTerms::POST_TAXONOMY ), array_values( array_intersect( get_object_taxonomies( 'post' ), array( EditionTerms::POST_TAXONOMY ) ) ), 'Exports carry the edition of posts.' );
	}

	public function test_the_request_edition_comes_before_the_main_edition(): void {
		$this->add_edition( 'de', 'German' );

		EditionContext::set_request_edition( 'de' );
		$post = self::factory()->post->create();
		EditionContext::set_request_edition( 'unknown' );
		$other = self::factory()->post->create();

		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $post ) ) );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $other ) ) );
	}

	public function test_attachments_and_other_types_get_no_edition(): void {
		$attachment = self::factory()->attachment->create();
		register_post_type( 'sitechorus_test_note', array( 'public' => false ) );
		$note = self::factory()->post->create( array( 'post_type' => 'sitechorus_test_note' ) );
		unregister_post_type( 'sitechorus_test_note' );

		$this->assertSame( array(), wp_get_object_terms( $attachment, EditionTerms::POST_TAXONOMY ) );
		$this->assertSame( array(), wp_get_object_terms( $note, EditionTerms::POST_TAXONOMY ) );
		$this->assertNull( $this->index_row( ObjectRef::post( $attachment ) ) );
	}

	public function test_a_type_that_becomes_translatable_is_assigned_in_the_background(): void {
		register_post_type( 'sc_test_recipe', array( 'public' => false ) );

		$recipes = self::factory()->post->create_many( 3, array( 'post_type' => 'sc_test_recipe' ) );
		$this->assertSame( array(), wp_get_object_terms( $recipes[0], EditionTerms::POST_TAXONOMY ) );

		// Drain what activation queued, so only the new type is pending below.
		$backfill = new Backfill();
		while ( array() !== $backfill->pending() ) {
			$backfill->run_batch();
		}

		$result = ( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'post', 'page', 'sc_test_recipe' ) ) );

		$this->assertSame( array( 'translatable_post_types' ), $result['fields'] );
		$this->assertContains( 'sc_test_recipe', $result['settings']['translated_now']['post_types'] );
		$this->assertSame( array( 'post:sc_test_recipe' ), $backfill->pending() );
		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );

		// Not assigned yet, but read as the main edition.
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $recipes[0] ) ) );

		$this->assertSame( 3, $backfill->run_batch() );
		$this->assertSame( array(), $backfill->pending() );

		foreach ( $recipes as $recipe ) {
			$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $recipe ) ) );
			$this->assert_consistent( ObjectRef::post( $recipe ) );
		}

		unregister_post_type( 'sc_test_recipe' );
	}

	public function test_settings_refuse_attachments(): void {
		try {
			( new SettingsService() )->update( Actor::system(), array( 'translatable_post_types' => array( 'post', 'attachment' ) ) );
			$this->fail( 'Attachments were accepted.' );
		} catch ( \SiteChorus\Support\ServiceError $error ) {
			$this->assertSame( 'sitechorus_type_not_translatable', $error->error_code );
		}
	}

	public function test_hooks_are_registered(): void {
		$this->assertSame( 10, has_action( 'wp_insert_post', array( ContentHooks::class, 'post_saved' ) ) );
		$this->assertSame( 10, has_action( 'delete_term', array( ContentHooks::class, 'term_deleted' ) ) );
		$this->assertSame( 10, has_action( Backfill::HOOK, array( Backfill::class, 'run_scheduled_batch' ) ) );
	}
}
