<?php
/**
 * A translation in the trash no longer counts when its page is translated.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Jobs\FailedItems;
use SiteChorus\Jobs\ItemPlanner;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Jobs\RunRequest;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Sources\Registry;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\WordCounts;
use SiteChorus\Tests\Support\JobsTestCase;

final class TrashedTranslationsTest extends JobsTestCase {

	private const REPLACED = 'The earlier German version was in the trash. It is no longer linked to this page and stays in the trash.';

	private const UPDATE_ONLY = 'The German version is in the trash. Restore it to update it, or translate the page to make a new one.';

	private const NOT_ALLOWED = 'The German version is in the trash, and you do not have permission to edit it, so you cannot make a new one.';

	/**
	 * A published page or post whose German version, a copy with the
	 * English text, is in the trash.
	 *
	 * @param string $type Post type.
	 * @return array{0:int,1:int} The page and its version in the trash.
	 */
	private function page_with_version_in_trash( string $type = 'page' ): array {
		$page = self::factory()->post->create(
			array(
				'post_type'    => $type,
				'post_title'   => 'Planting guide',
				'post_name'    => 'planting-guide',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Plant the bulbs in autumn.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Water them once.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$old  = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de' )['post_id'];

		wp_trash_post( $old );
		$this->assertSame( 'trash', get_post_status( $old ) );

		return array( $page, $old );
	}

	/**
	 * Check that a post in the trash left its page's translations and
	 * kept its language.
	 *
	 * @param int $old  The post in the trash.
	 * @param int $page The page.
	 * @param int $fresh The page's new German version.
	 */
	private function assert_replaced( int $old, int $page, int $fresh ): void {
		$this->assertNotSame( $old, $fresh );
		$this->assertSame( $fresh, ( new Sync() )->member_for( $page, 'de' )?->ref->id, 'The new translation is the page\'s German version.' );
		$this->assertSame( 'trash', get_post_status( $old ), 'Nothing is deleted.' );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $old ) )['group'], 'The post in the trash is no longer linked.' );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $old ) ), 'It keeps its language.' );
		$this->assertContains( 'unlinked', $this->activity_actions(), 'Activity records the unlink.' );
	}

	/**
	 * Check that a post in the trash is still its page's German version,
	 * with what SiteChorus knows about it, and that the page has no other.
	 *
	 * @param int $old  The post in the trash.
	 * @param int $page The page.
	 */
	private function assert_still_linked( int $old, int $page ): void {
		$this->assertSame( $old, ( new Sync() )->member_for( $page, 'de' )?->ref->id, 'The version in the trash is still linked.' );
		$this->assertNotNull( ( new Sync() )->tracking()->record( $old )?->baseline_id, 'Its record stays.' );
		$this->assertSame( array( $old ), $this->german_posts(), 'No new translation was made.' );
		$this->assertNotContains( 'unlinked', $this->activity_actions() );
	}

	/**
	 * The posts in German, whatever their status.
	 *
	 * @return list<int>
	 */
	private function german_posts(): array {
		$ids = get_posts(
			array(
				'post_type'        => array( 'page', 'post' ),
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);

		return array_values( array_filter( array_map( 'intval', $ids ), fn ( int $id ): bool => 'de' === $this->stored_edition( ObjectRef::post( $id ) ) ) );
	}

	/**
	 * The runs with failed items that Needs attention lists.
	 *
	 * @return list<string> Run IDs.
	 */
	private function runs_that_need_attention(): array {
		$rows = array_filter( $this->data( $this->api( 'GET', '/status' ) )['attention'], static fn ( array $row ): bool => in_array( $row['kind'], array( 'run_stopped', 'run_failed_items' ), true ) );

		return array_values( array_map( static fn ( array $row ): string => basename( (string) $row['action']['api'] ), $rows ) );
	}

	/**
	 * Go on as an author who was given the right to translate: someone who
	 * may translate and write posts, and edit nobody else's.
	 */
	private function go_on_as_an_author_who_translates(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );

		get_userdata( $author )->add_cap( Capabilities::TRANSLATE );
		$this->login_with_application_password( $author );
	}

	public function test_a_run_translates_a_page_afresh_whose_version_is_in_the_trash(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();

		$run  = $this->work( $this->start_ai( array( $page ) ) );
		$item = $run['items'][0];

		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( JobItem::ACTION_CREATE, $item['action'] );
		$this->assertStringEndsWith( self::REPLACED, (string) $item['note'] );
		$this->assert_replaced( $old, $page, (int) $item['translation'] );
		$this->assertStringStartsWith( 'DE ', (string) get_post_field( 'post_title', (int) $item['translation'] ) );
	}

	public function test_a_new_translation_in_place_of_the_only_one_keeps_the_group(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();
		$group              = GroupMeta::read( ObjectRef::post( $page ) )['group'];
		$this->assertNotNull( $group );

		// What the original's group is each time a post leaves a group.
		$seen  = array();
		$watch = static function ( $meta_ids, int $object_id, string $meta_key ) use ( $page, &$seen ): void {
			if ( GroupMeta::GROUP === $meta_key ) {
				$seen[] = GroupMeta::read( ObjectRef::post( $page ) )['group'];
			}
		};
		add_action( 'deleted_post_meta', $watch, 10, 3 );
		$fresh = (int) $this->work( $this->start_ai( array( $page ) ) )['items'][0]['translation'];
		remove_action( 'deleted_post_meta', $watch, 10 );

		$this->assert_replaced( $old, $page, $fresh );
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $page ) )['group'], 'The original keeps its group.' );
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $fresh ) )['group'], 'The new translation joins it.' );
		$this->assertSame( array( $group ), array_values( array_unique( $seen ) ), 'The original is never without its group.' );

		$entries  = ( new ActivityLog() )->recent( Actor::system(), 200 );
		$unlinked = array_values( array_filter( $entries, static fn ( array $entry ): bool => 'unlinked' === $entry['action'] ) );
		$this->assertCount( 1, $unlinked );
		$this->assertSame( $group, $unlinked[0]['group'] );
		$this->assertFalse( $unlinked[0]['details']['dissolved'] );
		foreach ( array_column( $entries, 'message' ) as $message ) {
			$this->assertStringNotContainsString( 'group was removed', (string) $message );
		}
	}

	public function test_coverage_the_missing_selection_the_estimate_and_the_run_agree(): void {
		list( $page ) = $this->page_with_version_in_trash();

		$rows = array();
		foreach ( $this->data( $this->api( 'GET', '/coverage' ) )['items'] as $row ) {
			$rows[ $row['edition'] . '/' . $row['kind'] ] = $row;
		}
		$this->assertSame( 1, $rows['de/post']['missing'], 'Coverage counts the page as missing in German.' );
		$this->assertSame( 0, $rows['de/post']['draft'] );

		$listed = $this->data(
			$this->api(
				'GET',
				'/content',
				array(
					'edition' => 'de',
					'status'  => 'missing',
					'kind'    => 'post',
				)
			)
		);
		$this->assertSame( array( $page ), array_column( $listed['items'], 'id' ), 'The content list finds it missing in German.' );
		$this->assertSame( 'missing', $this->data( $this->api( 'GET', '/content/post/' . $page ) )['translations']['de']['status'] );

		$body     = array(
			'selection' => array(
				'filter' => array(
					'status'  => 'missing',
					'edition' => 'de',
					'kind'    => 'post',
				),
			),
			'editions'  => array( 'de' ),
			'source'    => 'wordpress-ai',
		);
		$estimate = $this->estimate( $body )['estimate'];
		$this->assertSame( 1, $estimate['items'][ JobItem::ACTION_CREATE ], (string) wp_json_encode( $estimate['items'] ) );
		$this->assertSame( 0, $estimate['items'][ JobItem::ACTION_UPDATE ] );

		$run = $this->work( (string) $this->start_confirmed( $body )['job']['id'] );
		$this->assertSame( 'done', $run['status'], (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array( JobItem::ACTION_CREATE ), array_column( $run['items'], 'action' ) );
		$this->assertSame(
			array( $page ),
			array_column(
				$this->data(
					$this->api(
						'GET',
						'/content',
						array(
							'edition' => 'de',
							'status'  => 'up_to_date',
							'kind'    => 'post',
						)
					)
				)['items'],
				'id'
			),
			'The page has a German version again.'
		);
	}

	public function test_a_failed_new_translation_stays_open_until_a_retry_makes_it(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();
		$this->ai->queue    = array( 'http_error' );

		$run = $this->work( $this->start_ai( array( $page ) ) );
		$job = (string) $run['id'];
		$this->assertSame( array( JobItem::FAILED ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( array(), ( new FailedItems() )->settled( $job ), 'The version in the trash puts nothing in order.' );
		$this->assertSame( array( $job ), $this->runs_that_need_attention() );
		$this->assert_still_linked( $old, $page );

		$retry = array( 'selection' => array( 'job_items_failed_of' => $job ) );
		$this->assertSame( 1, $this->estimate( $retry )['estimate']['items'][ JobItem::ACTION_CREATE ] );

		$done = $this->work( (string) $this->start_confirmed( $retry )['job']['id'] );
		$this->assertSame( array( JobItem::DONE ), array_column( $done['items'], 'status' ), (string) wp_json_encode( $done['items'] ) );
		$this->assert_replaced( $old, $page, (int) $done['items'][0]['translation'] );
		$this->assertSame( array( FailedItems::LATER_RUN ), array_values( ( new FailedItems() )->settled( $job ) ) );
		$this->assertSame( array(), $this->runs_that_need_attention() );
	}

	public function test_a_run_brings_along_every_image_the_new_translation_shows(): void {
		list( $page ) = $this->page_with_version_in_trash();

		// The page got its image after the version now in the trash was made.
		$image = self::factory()->attachment->create_object(
			'tulip-bulbs.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
				'post_title'     => 'Tulip bulbs',
			)
		);
		set_post_thumbnail( $page, $image );
		( new WordCounts() )->count( get_post( $page ) );

		$estimates = array();
		foreach ( array(
			'the page'             => array( 'ids' => array( $page ) ),
			'images without texts' => array(
				'media' => array(
					'filter' => array(
						'edition' => 'de',
						'status'  => 'missing',
					),
				),
			),
		) as $label => $selection ) {
			$estimates[ $label ] = $this->estimate(
				array(
					'selection' => $selection,
					'editions'  => array( 'de' ),
					'source'    => 'wordpress-ai',
				)
			)['estimate']['media'];
		}
		$this->assertSame(
			array(
				'the page'             => 1,
				'images without texts' => 1,
			),
			$estimates,
			'The run and coverage count the same image.'
		);

		$run = $this->work( $this->start_ai( array( $page ) ) );
		$this->assertSame( array( JobItem::DONE, JobItem::DONE ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( $image, (int) get_post_thumbnail_id( (int) $run['items'][0]['translation'] ), 'The new translation shows the image.' );
		wp_cache_delete( $image, 'post_meta' );
		$this->assertSame( 'DE Tulip bulbs', MediaTextsService::stored( $image )->of( 'de' )[ MediaTexts::TITLE ] ?? null );
	}

	public function test_child_pages_and_menus_made_first_do_not_lead_to_the_version_in_the_trash(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();

		$child = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Tulips',
				'post_status'  => 'publish',
				'post_parent'  => $page,
				'post_content' => "<!-- wp:paragraph -->\n<p>Tulips need a cold winter.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$menu  = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_title'   => 'Main menu',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:navigation-link {"label":"Planting guide","type":"page","id":' . $page . ',"url":"/planting-guide/","kind":"post-type"} /-->',
			)
		);

		$run = $this->work( $this->start_ai( array( $child, $menu, $page ) ) );
		$this->assertSame( array( JobItem::DONE, JobItem::DONE, JobItem::DONE ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );

		$german = array_column( $run['items'], 'translation', 'post' );
		$this->assertSame( 0, wp_get_post_parent_id( (int) $german[ $child ] ), 'The child page goes to the top level, as below a page without a version.' );
		$this->assertStringContainsString( '"id":' . $page . ',', (string) get_post_field( 'post_content', (int) $german[ $menu ] ), 'The link still names the original, so it follows the new version.' );
		$this->assert_replaced( $old, $page, (int) $german[ $page ] );

		// The new version counts as the parent.
		$next = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_parent' => $page,
			)
		);
		$this->assertSame(
			array(
				'source'              => $page,
				'copy'                => (int) $german[ $page ],
				'missing_translation' => false,
			),
			( new PostCopier() )->copy( Actor::system(), $next, 'de' )['parent']
		);
	}

	public function test_a_copy_takes_the_place_of_a_version_in_the_trash_and_its_dry_run_changes_nothing(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();
		$group              = GroupMeta::read( ObjectRef::post( $old ) )['group'];

		$dry = $this->data(
			$this->api(
				'POST',
				'/content/post/' . $page . '/translations',
				array(),
				array(
					'edition' => 'de',
					'dry_run' => true,
				)
			)
		);
		$this->assertSame( $old, $dry['unlinked_id'] );
		$this->assertContains( 'Unlink the German version in the trash from "Planting guide". It stays in the trash.', $dry['summary'] );
		$this->assertSame( $group, GroupMeta::read( ObjectRef::post( $old ) )['group'], 'A dry run unlinks nothing.' );
		$this->assertNotContains( 'unlinked', $this->activity_actions() );

		$response = $this->api( 'POST', '/content/post/' . $page . '/translations', array(), array( 'edition' => 'de' ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$copy = $this->data( $response );
		$this->assertSame( $old, $copy['unlinked_id'] );
		$this->assert_replaced( $old, $page, (int) $copy['post_id'] );
	}

	public function test_a_copy_of_a_page_without_a_version_in_the_trash_unlinks_nothing(): void {
		$page = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$copy = $this->data( $this->api( 'POST', '/content/post/' . $page . '/translations', array(), array( 'edition' => 'de' ) ) );

		$this->assertNull( $copy['unlinked_id'] );
		$this->assertNotContains( 'unlinked', $this->activity_actions() );
	}

	public function test_the_segments_routes_make_a_new_translation_in_place_of_a_version_in_the_trash(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();

		$batch = $this->fetch_all( $page, 'de', array( 'limit' => 200 ) );
		$this->assertContains( 'slug', array_column( $batch['segments'], 'key' ), 'The batch is for a new translation, which gets an address.' );
		$this->assertSame( array( 'missing' ), array_values( array_unique( array_column( $batch['segments'], 'status' ) ) ) );

		$body = array(
			'batch_id'           => $batch['pages'][0]['batch_id'],
			'source_fingerprint' => $batch['pages'][0]['source_fingerprint'],
			'segments'           => $this->translated( $batch['segments'] ),
		);

		$dry = $this->data( $this->put_parts( $page, $body + array( 'dry_run' => true ) ) );
		$this->assertTrue( $dry['created'] );
		$this->assertContains( 'Unlink the German version in the trash from "Planting guide". It stays in the trash.', $dry['summary'] );
		$this->assertSame( $old, ( new Sync() )->member_for( $page, 'de' )?->ref->id, 'A dry run unlinks nothing.' );

		$response = $this->put_parts( $page, $body );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$answer = $this->data( $response );
		$this->assertTrue( $answer['created'] );
		$this->assertContains( 'Unlinked the German version in the trash from "Planting guide". It stays in the trash.', $answer['summary'] );
		$this->assert_replaced( $old, $page, (int) $answer['translation']['id'] );
	}

	public function test_a_version_in_the_trash_made_from_another_page_does_not_count_either(): void {
		$this->add_edition( 'fr', 'French' );

		$page   = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Planting guide',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Plant the bulbs in autumn.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$german = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'de', 'publish' )['post_id'];
		$old    = (int) ( new PostCopier() )->copy( Actor::system(), $page, 'fr' )['post_id'];

		// While the French version exists, the German page does not translate it: it comes from the English one.
		$this->assertSame( 'sitechorus_tracks_other_source', $this->code( $this->api( 'GET', '/content/post/' . $german . '/segments', array( 'edition' => 'fr' ) ) ) );
		wp_trash_post( $old );

		// An agent's parts: the batch is for a new translation, and the dry run says what it replaces.
		$batch = $this->fetch_all( $german, 'fr', array( 'limit' => 200 ) );
		$this->assertSame( array( 'missing' ), array_values( array_unique( array_column( $batch['segments'], 'status' ) ) ) );

		$dry = $this->put_parts(
			$german,
			array(
				'batch_id' => $batch['pages'][0]['batch_id'],
				'segments' => $this->translated( $batch['segments'] ),
				'dry_run'  => true,
			),
			'fr'
		);
		$this->assertSame( 200, $dry->get_status(), (string) wp_json_encode( $dry->get_data() ) );
		$this->assertContains( 'Unlink the French version in the trash from "Planting guide". It stays in the trash.', $this->data( $dry )['summary'] );

		// A run from the German page.
		$run  = $this->work( $this->start_ai( array( $german ), array( 'fr' ) ) );
		$item = $run['items'][0];
		$this->assertSame( array( JobItem::ACTION_CREATE, JobItem::DONE ), array( $item['action'], $item['status'] ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( (int) $item['translation'], ( new Sync() )->member_for( $german, 'fr' )?->ref->id, 'The new French version comes from the German page.' );
		$this->assertSame( 'trash', get_post_status( $old ) );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $old ) )['group'], 'The old one is no longer linked.' );
	}

	public function test_runs_that_only_update_skip_a_version_in_the_trash(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();
		$planner            = new ItemPlanner();
		$source             = ( new Registry() )->get( 'wordpress-ai' );
		$actor              = Actor::current();

		foreach ( array(
			'automatic update' => array( Job::OPERATION_RUN, RunRequest::AUTOMATIC_UPDATE ),
			'translate again'  => array( Job::OPERATION_AGAIN, RunRequest::STARTED ),
			'take'             => array( Job::OPERATION_TAKE, RunRequest::STARTED ),
		) as $label => list( $operation, $automatic ) ) {
			$item = $planner->plan( $actor, $source, $page, 'de', 'draft', $operation, '', $automatic );

			$this->assertSame( JobItem::SKIPPED, $item->status, $label );
			$this->assertSame( self::UPDATE_ONLY, $item->note, $label );
		}

		foreach ( array(
			'person\'s run'      => RunRequest::STARTED,
			'automatic new page' => RunRequest::AUTOMATIC_NEW,
		) as $label => $automatic ) {
			$item = $planner->plan( $actor, $source, $page, 'de', 'draft', Job::OPERATION_RUN, '', $automatic );

			$this->assertSame( JobItem::ACTION_CREATE, $item->action, $label );
			$this->assertSame( JobItem::WAITING, $item->status, $label );
		}

		$run = $this->work(
			$this->start_ai(
				array( $page ),
				array( 'de' ),
				array( 'again' => true )
			)
		);
		$this->assertSame( array( self::UPDATE_ONLY ), array_column( $run['items'], 'note' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( $old, ( new Sync() )->member_for( $page, 'de' )?->ref->id, 'Translating again changes nothing.' );

		$update = $this->api(
			'POST',
			'/content/post/' . $page . '/sync',
			array(),
			array(
				'edition' => 'de',
				'source'  => 'wordpress-ai',
				'dry_run' => true,
			)
		);
		$error  = $this->assert_error( $update, 409, 'sitechorus_translation_missing' );
		$this->assertSame( self::UPDATE_ONLY, $error['message'] );
	}

	public function test_a_person_who_may_not_edit_the_version_in_the_trash_is_told_before_anything_is_sent(): void {
		list( $post, $old ) = $this->page_with_version_in_trash( 'post' );
		$this->go_on_as_an_author_who_translates();

		$answer = $this->estimate(
			array(
				'selection' => array( 'ids' => array( $post ) ),
				'editions'  => array( 'de' ),
				'source'    => 'wordpress-ai',
			)
		);
		$this->assertSame( 0, $answer['estimate']['items'][ JobItem::ACTION_CREATE ], (string) wp_json_encode( $answer['estimate'] ) );
		$this->assertSame( 1, $answer['estimate']['items']['failed'] );
		$this->assertSame( 0, $answer['estimate']['words'], 'It asks no price for a translation the person may not save.' );
		$this->assertSame( self::NOT_ALLOWED, $answer['estimate']['left_out'][0]['error']['message'] );
		$this->assertSame( 'sitechorus_forbidden', $answer['estimate']['left_out'][0]['error']['code'] );
		$this->assertContains( 'Leave out "Planting guide" in German: ' . self::NOT_ALLOWED, $answer['summary'] );

		$run = $this->work( $this->start_ai( array( $post ) ) );
		$this->assertSame( array( JobItem::FAILED ), array_column( $run['items'], 'status' ), (string) wp_json_encode( $run['items'] ) );
		$this->assertSame( self::NOT_ALLOWED, $run['items'][0]['error']['message'] );

		// Translating this one post says the same right away.
		$one = $this->api(
			'POST',
			'/content/post/' . $post . '/translations',
			array(),
			array(
				'edition' => 'de',
				'method'  => 'translate',
				'source'  => 'wordpress-ai',
				'dry_run' => true,
			)
		);
		$this->assertSame( self::NOT_ALLOWED, $this->assert_error( $one, 403, 'sitechorus_forbidden' )['message'] );

		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
		$this->assert_still_linked( $old, $post );
	}

	public function test_a_run_checks_the_right_to_edit_the_version_in_the_trash_again_before_it_sends_anything(): void {
		list( $post, $old ) = $this->page_with_version_in_trash( 'post' );

		$run   = $this->start_ai( array( $post ) );
		$owner = get_current_user_id();

		// The person who started the run may no longer edit the old version.
		$deny = static fn ( array $caps, string $cap, int $user, array $args ): array => 'edit_post' === $cap && $user === $owner && (int) ( $args[0] ?? 0 ) === $old ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 10, 4 );
		$job  = $this->work( $run );
		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertSame( array( JobItem::FAILED ), array_column( $job['items'], 'status' ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( 'sitechorus_forbidden', $job['items'][0]['error']['code'] );
		$this->assertSame( self::NOT_ALLOWED, $job['items'][0]['error']['message'] );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
		$this->assert_still_linked( $old, $post );
	}

	public function test_a_copy_and_the_segments_routes_say_the_same_to_a_person_who_may_not_edit_it(): void {
		list( $post, $old ) = $this->page_with_version_in_trash( 'post' );
		$this->go_on_as_an_author_who_translates();

		$batch = $this->fetch_all( $post, 'de', array( 'limit' => 200 ) );

		foreach ( array( true, false ) as $dry_run ) {
			$answers = array(
				'copy'     => $this->api(
					'POST',
					'/content/post/' . $post . '/translations',
					array(),
					array(
						'edition' => 'de',
						'dry_run' => $dry_run,
					)
				),
				'segments' => $this->put_parts(
					$post,
					array(
						'batch_id' => $batch['pages'][0]['batch_id'],
						'segments' => $this->translated( $batch['segments'] ),
						'dry_run'  => $dry_run,
					)
				),
			);

			foreach ( $answers as $route => $answer ) {
				$error = $this->assert_error( $answer, 403, 'sitechorus_forbidden_objects' );
				$this->assertSame( self::NOT_ALLOWED, $error['message'], $route );
				$this->assertSame( array( array( 'hidden' => true ) ), $error['data']['details']['objects'], $route . ': they may not see it, so it is not named.' );
			}
		}

		$this->assert_still_linked( $old, $post );
	}

	public function test_an_update_whose_version_moved_to_the_trash_while_it_waited_sends_and_writes_nothing(): void {
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Planting guide',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Plant the bulbs in autumn.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$old  = (int) $this->translate_over_api( $page )['translation']['id'];
		$this->edit( $page, array( 'in autumn' => 'in October' ) );

		$run = $this->start_ai( array( $page ) );
		wp_trash_post( $old );
		$text = (string) get_post_field( 'post_content', $old );
		$job  = $this->work( $run );

		$this->assertSame( array( JobItem::SKIPPED ), array_column( $job['items'], 'status' ), (string) wp_json_encode( $job['items'] ) );
		$this->assertSame( self::UPDATE_ONLY, $job['items'][0]['note'] );
		$this->assertNull( $job['items'][0]['error'] );
		$this->assertSame( array(), $this->ai->calls, 'Nothing was sent.' );
		$this->assertSame( $text, get_post_field( 'post_content', $old ), 'Nothing was written.' );
		$this->assert_still_linked( $old, $page );
	}

	public function test_a_new_translation_wordpress_does_not_save_leaves_the_version_in_the_trash_as_it_was(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();

		$batch   = $this->fetch_all( $page, 'de', array( 'limit' => 200 ) );
		$send    = fn () => $this->put_parts(
			$page,
			array(
				'batch_id' => $batch['pages'][0]['batch_id'],
				'segments' => $this->translated( $batch['segments'] ),
			)
		);
		$refused = array(
			'a copy'                => array( true, 'sitechorus_copy_failed', fn () => $this->api( 'POST', '/content/post/' . $page . '/translations', array(), array( 'edition' => 'de' ) ) ),
			'texts, the new post'   => array( true, 'sitechorus_copy_failed', $send ),
			'texts, the texts then' => array( false, 'sitechorus_save_failed', $send ),
		);

		foreach ( $refused as $label => list( $new_post, $code, $call ) ) {
			$lines  = $this->activity_actions();
			$refuse = static fn ( bool $is_refused, array $postarr ): bool => $is_refused || empty( $postarr['ID'] ) === $new_post;

			add_filter( 'wp_insert_post_empty_content', $refuse, 10, 2 );
			$error = $this->assert_error( $call(), 409, $code );
			remove_filter( 'wp_insert_post_empty_content', $refuse, 10 );

			$this->assertStringEndsWith( 'Nothing was changed.', $error['message'], $label );
			$this->assert_still_linked( $old, $page );
			$this->assertSame( $lines, $this->activity_actions(), $label . ': Activity tells of nothing.' );
		}

		$saved = $this->data( $send() );
		$this->assert_replaced( $old, $page, (int) $saved['translation']['id'] );
	}

	public function test_restoring_the_old_version_gives_a_separate_page(): void {
		list( $page, $old ) = $this->page_with_version_in_trash();

		$fresh = (int) $this->work( $this->start_ai( array( $page ) ) )['items'][0]['translation'];
		wp_untrash_post( $old );

		$this->assertSame( $fresh, ( new Sync() )->member_for( $page, 'de' )?->ref->id, 'Nothing links it back by itself.' );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $old ) )['group'] );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $old ) ) );
	}
}
