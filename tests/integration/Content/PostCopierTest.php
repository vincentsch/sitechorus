<?php
/**
 * Adding a translation by copying a post.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Content\WaitingTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\EditionsTestCase;

final class PostCopierTest extends EditionsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		register_taxonomy( 'sitechorus_test_mood', 'post', array( 'public' => false ) );
	}

	public function tear_down(): void {
		unregister_taxonomy( 'sitechorus_test_mood' );
		parent::tear_down();
	}

	public function test_a_copy_carries_the_content_and_maps_terms_to_their_translations(): void {
		global $wpdb;

		$walks    = self::factory()->category->create( array( 'name' => 'Walks' ) );
		$walks_de = self::factory()->category->create( array( 'name' => 'Spaziergänge' ) );
		$weather  = self::factory()->category->create( array( 'name' => 'Weather' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'term',
			array(
				array( 'id' => $walks ),
				array(
					'id'      => $walks_de,
					'edition' => 'de',
				),
			)
		);

		$image   = self::factory()->attachment->create_object( 'harbour.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		$content = "<!-- wp:paragraph {\"className\":\"intro\"} -->\n<p>Start at the \\\"old\\\" pier &amp; walk north.</p>\n<!-- /wp:paragraph -->";
		$source  = self::factory()->post->create(
			array(
				'post_title'     => 'Harbour walk',
				'post_content'   => $content,
				'post_excerpt'   => 'A short walk.',
				'post_status'    => 'publish',
				'menu_order'     => 4,
				'comment_status' => 'closed',
				'post_category'  => array( $walks, $weather ),
			)
		);
		// Store the content as an editor would have saved it; the test factory does not slash its input.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $source ) );
		clean_post_cache( $source );
		set_post_thumbnail( $source, $image );
		update_post_meta( $source, 'reading_time', '4' );
		wp_set_object_terms( $source, array( 'calm' ), 'sitechorus_test_mood' );

		$result = ( new PostCopier() )->copy( Actor::system(), $source, 'de' );
		$copy   = get_post( (int) $result['post_id'] );

		$this->assertSame( 'Harbour walk', $copy->post_title );
		$this->assertSame( $content, $copy->post_content, 'Content is copied exactly, backslashes included.' );
		$this->assertSame( 'A short walk.', $copy->post_excerpt );
		$this->assertSame( 'draft', $copy->post_status );
		$this->assertSame( 4, (int) $copy->menu_order );
		$this->assertSame( 'closed', $copy->comment_status );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $copy ) );
		$this->assertSame( '', get_post_meta( $copy->ID, 'reading_time', true ), 'Custom fields are not copied.' );

		$this->assertSame( array( $walks_de ), wp_get_object_terms( $copy->ID, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array( 'calm' ), wp_get_object_terms( $copy->ID, 'sitechorus_test_mood', array( 'fields' => 'names' ) ), 'Terms of other taxonomies are copied as they are.' );
		$this->assertSame(
			array(
				array(
					'taxonomy' => 'category',
					'term'     => $weather,
					'name'     => 'Weather',
				),
			),
			$result['terms']['left_off']
		);
		$this->assertSame( array( (string) $weather ), get_post_meta( $copy->ID, WaitingTerms::META, false ), 'Only the term left off waits, not the one mapped or the ones copied.' );

		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $copy->ID ) ) );
		$this->assertSame(
			array(
				'group'     => $result['group'],
				'role'      => 'translation',
				'source_id' => $source,
				'origin'    => 'human',
			),
			$this->group_meta( ObjectRef::post( $copy->ID ) )
		);
		$this->assertSame( 'original', $this->group_meta( ObjectRef::post( $source ) )['role'] );
		$this->assert_consistent( ObjectRef::post( $source ) );
		$this->assert_consistent( ObjectRef::post( $copy->ID ) );
		$this->assertContains( 'copied', $this->activity_actions() );
	}

	public function test_a_dry_run_of_a_copy_writes_no_waiting_terms(): void {
		global $wpdb;

		$weather = self::factory()->category->create( array( 'name' => 'Weather' ) );
		$source  = self::factory()->post->create( array( 'post_category' => array( $weather ) ) );

		$result = ( new PostCopier() )->copy( Actor::system(), $source, 'de', 'draft', true );

		$this->assertSame( $weather, $result['terms']['left_off'][0]['term'], 'The dry run names the term that would wait.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key = %s', $wpdb->postmeta, WaitingTerms::META ) ) );
	}

	public function test_a_page_template_is_copied_and_the_copy_can_be_published(): void {
		$source = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $source, '_wp_page_template', 'templates/full-width.php' );

		$result = ( new PostCopier() )->copy( Actor::system(), $source, 'de', 'publish' );

		$this->assertSame( 'templates/full-width.php', get_page_template_slug( (int) $result['post_id'] ) );
		$this->assertSame( 'publish', get_post_status( (int) $result['post_id'] ) );
	}

	public function test_a_parent_without_a_translation_gives_the_copy_no_parent(): void {
		$parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$child  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);

		$result = ( new PostCopier() )->copy( Actor::system(), $child, 'de' );

		$this->assertSame( 0, (int) get_post( (int) $result['post_id'] )->post_parent );
		$this->assertSame(
			array(
				'source'              => $parent,
				'copy'                => 0,
				'missing_translation' => true,
			),
			$result['parent']
		);

		// Once the parent has a German translation, the next copy uses it.
		$parent_de = ( new PostCopier() )->copy( Actor::system(), $parent, 'de' )['post_id'];
		$other     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);
		$mapped    = ( new PostCopier() )->copy( Actor::system(), $other, 'de' );

		$this->assertSame( $parent_de, (int) get_post( (int) $mapped['post_id'] )->post_parent );
		$this->assertFalse( $mapped['parent']['missing_translation'] );
	}

	public function test_a_copy_joins_the_existing_group_and_is_refused_when_the_edition_is_taken(): void {
		$this->add_edition( 'fr', 'French' );

		$source = self::factory()->post->create( array( 'post_content' => '<p>Start at the old pier.</p>' ) );
		$german = ( new PostCopier() )->copy( Actor::system(), $source, 'de', 'publish' );
		$french = ( new PostCopier() )->copy( Actor::system(), (int) $german['post_id'], 'fr', 'publish' );

		$this->assertSame( $german['group'], $french['group'] );
		$this->assertSame( (int) $german['post_id'], $this->group_meta( ObjectRef::post( (int) $french['post_id'] ) )['source_id'] );

		// French tracks German, the post it was copied from, not the group's original.
		$french_id = (int) $french['post_id'];
		$german_id = (int) $german['post_id'];
		$this->assertSame( $german_id, ( new RecordsTable() )->for_target( $french_id )?->source_id );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, ( new Sync() )->state( Actor::system(), $french_id )->status );

		wp_update_post(
			array(
				'ID'           => $source,
				'post_content' => '<p>Start at the new pier.</p>',
			)
		);
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, ( new Sync() )->state( Actor::system(), $french_id )->status, 'A change of English does not reach French.' );
		$this->assertSame( SyncState::STATUS_OUTDATED, ( new Sync() )->state( Actor::system(), $german_id )->status );

		wp_update_post(
			array(
				'ID'           => $german_id,
				'post_content' => '<p>Am alten Steg beginnen.</p>',
			)
		);
		$this->assertSame( SyncState::STATUS_OUTDATED, ( new Sync() )->state( Actor::system(), $french_id )->status, 'A change of German does.' );
		$this->assertSame( SyncState::STATUS_OUTDATED, ( new RecordsTable() )->for_target( $french_id )?->status );

		try {
			( new PostCopier() )->copy( Actor::system(), $source, 'de' );
			$this->fail( 'A second German member was allowed.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_edition_taken', $error->error_code );
		}

		try {
			( new PostCopier() )->copy( Actor::system(), $source, 'en' );
			$this->fail( 'A copy into the source\'s own language was allowed.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_edition_taken', $error->error_code );
		}
	}

	public function test_a_copy_is_tracked_from_the_start_and_keeps_its_format(): void {
		$source = self::factory()->post->create(
			array(
				'post_title'   => 'Gardens',
				'post_content' => '<section><p>We plan small gardens.</p></section>',
			)
		);
		update_post_meta( $source, ContentFormat::LIVECANVAS_META, '1' );

		$copy   = (int) ( new PostCopier() )->copy( Actor::system(), $source, 'de', 'publish' )['post_id'];
		$record = ( new RecordsTable() )->for_target( $copy );

		$this->assertSame( '1', get_post_meta( $copy, ContentFormat::LIVECANVAS_META, true ), 'The LiveCanvas marker travels with the copy.' );
		$this->assertNotNull( $record );
		$this->assertTrue( $record->has_baseline() );
		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $record->status );
		$this->assertSame( 'manual', $record->updated_by );

		// A Markdown copy carries its Markdown and flags even while Githuber MD is inactive; it stays untracked then.
		$markdown = self::factory()->post->create(
			array(
				'post_content'          => '<p>Rye needs <em>time</em>.</p>',
				'post_content_filtered' => 'Rye needs *time*.',
			)
		);
		update_post_meta( $markdown, ContentFormat::MARKDOWN_META, '1' );
		update_post_meta( $markdown, ContentFormat::MARKDOWN_EDITOR_META, 'yes' );

		$md_copy = (int) ( new PostCopier() )->copy( Actor::system(), $markdown, 'de' )['post_id'];

		$this->assertSame( 'Rye needs *time*.', get_post_field( 'post_content_filtered', $md_copy ) );
		$this->assertSame( '<p>Rye needs <em>time</em>.</p>', get_post_field( 'post_content', $md_copy ) );
		$this->assertSame( '1', get_post_meta( $md_copy, ContentFormat::MARKDOWN_META, true ) );
		$this->assertSame( 'yes', get_post_meta( $md_copy, ContentFormat::MARKDOWN_EDITOR_META, true ) );
		$this->assertNull( ( new RecordsTable() )->for_target( $md_copy ), 'Without Githuber MD the copy cannot be read, so it is not tracked.' );
	}

	public function test_a_copy_of_a_password_protected_post_asks_for_the_same_password(): void {
		global $wpdb;

		foreach ( array( 'publish', 'draft' ) as $status ) {
			$source = self::factory()->post->create(
				array(
					'post_title'    => 'Members\' garden ' . $status,
					'post_status'   => 'publish',
					'post_password' => 'Grün & "Beet"',
					'post_content'  => "<!-- wp:paragraph -->\n<p>The gate code is 4711.</p>\n<!-- /wp:paragraph -->",
				)
			);

			$result = ( new PostCopier() )->copy( Actor::system(), $source, 'de', $status );
			$copy   = (int) $result['post_id'];

			$this->assertSame( $status, get_post_status( $copy ) );
			$this->assertSame( 'Grün & "Beet"', get_post_field( 'post_password', $copy ), 'A ' . $status . ' copy keeps the password, so it is protected once it is public.' );
			$this->assertStringNotContainsString( 'Beet', (string) wp_json_encode( $result ), 'The password is not in the answer.' );
		}

		$activity = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT message, details FROM %i', $wpdb->prefix . 'sitechorus_activity' ), ARRAY_A ) );
		$this->assertStringContainsString( 'Copied', $activity );
		$this->assertStringNotContainsString( 'Beet', $activity, 'The password is not in the activity log.' );

		// An open post gives an open copy.
		$open = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertSame( '', get_post_field( 'post_password', (int) ( new PostCopier() )->copy( Actor::system(), $open, 'de', 'publish' )['post_id'] ) );
	}

	public function test_a_dry_run_reports_and_changes_nothing(): void {
		$parent = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$source = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);
		$before = $this->snapshot();

		$result = ( new PostCopier() )->copy( Actor::system(), $source, 'de', 'draft', true );

		$this->assertTrue( $result['dry_run'] );
		$this->assertNull( $result['post_id'] );
		$this->assertTrue( $result['parent']['missing_translation'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_a_copy_that_cannot_take_the_place_of_the_version_in_the_trash_leaves_everything_as_it_was(): void {
		global $wpdb;

		$actor  = Actor::user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source = self::factory()->post->create(
			array(
				'post_title'  => 'Harbour walk',
				'post_status' => 'publish',
			)
		);
		$old    = (int) ( new PostCopier() )->copy( $actor, $source, 'de' )['post_id'];
		wp_trash_post( $old );
		( new LeftUntranslated() )->set( $actor, ObjectRef::post( $source ), 'de', true );
		$this->assertSame( array( 'de' ), LeftUntranslated::editions( ObjectRef::post( $source ) ) );

		// Once the copy has joined the group, the person may no longer edit the version in the trash, so it cannot take its place.
		$joined = false;
		$join   = static function ( mixed $meta_ids, mixed $object_id, mixed $meta_key ) use ( $source, &$joined ): void {
			$joined = $joined || ( $source === (int) $object_id && LeftUntranslated::META === $meta_key );
		};
		$locked = static function ( array $caps, string $cap, int $user, array $args ) use ( $old, &$joined ): array {
			$post = (int) ( $args[0] ?? 0 );

			return $joined && 'edit_post' === $cap && $old === $post ? array( 'do_not_allow' ) : $caps;
		};
		add_action( 'deleted_post_meta', $join, 10, 3 );
		add_filter( 'map_meta_cap', $locked, 10, 4 );
		$activity = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new ActivityLog() )->name() ) );

		try {
			( new PostCopier() )->copy( $actor, $source, 'de' );
			$this->fail( 'The copy cannot take the place of the version in the trash.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden_objects', $error->error_code );
		} finally {
			remove_action( 'deleted_post_meta', $join, 10 );
			remove_filter( 'map_meta_cap', $locked, 10 );
		}

		$this->assertTrue( $joined, 'The copy had joined the group.' );
		$this->assertSame( array( 'de' ), LeftUntranslated::editions( ObjectRef::post( $source ) ), 'The page is left untranslated in German again.' );
		$this->assertSame( array(), array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND ID NOT IN (%d, %d)', $wpdb->posts, 'post', $source, $old ) ) ), 'The copy is gone.' );
		$this->assertSame( $activity, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ( new ActivityLog() )->name() ) ), 'Activity has no line about it.' );
		$this->assertSame( 'trash', get_post_status( $old ) );
	}
}
