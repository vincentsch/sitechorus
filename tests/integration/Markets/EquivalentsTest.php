<?php
/**
 * Equivalents of posts: the route, the way back, the checks, the rights,
 * the cleanup after a delete, and what visitors and search engines get.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Alternates;
use SiteChorus\Tests\Support\MarketsApiTestCase;

final class EquivalentsTest extends MarketsApiTestCase {

	/**
	 * The German shop's review.
	 *
	 * @var int
	 */
	private int $german;

	/**
	 * The Austrian shop's review.
	 *
	 * @var int
	 */
	private int $austrian;

	public function set_up(): void {
		parent::set_up();

		$this->german   = $this->page_in(
			'de',
			'Händler A im Test',
			array(
				'post_type' => 'post',
				'post_name' => 'haendler-a',
			)
		);
		$this->austrian = $this->page_in(
			'de-at',
			'Händler B im Test',
			array(
				'post_type' => 'post',
				'post_name' => 'haendler-b',
			)
		);
	}

	/**
	 * Set equivalents over the API.
	 *
	 * @param int                 $id    Post ID.
	 * @param array<string,mixed> $map   Body.
	 * @param array<string,mixed> $query Query parameters.
	 * @return array<string,mixed>
	 */
	private function set_equivalents( int $id, array $map, array $query = array() ): array {
		$response = $this->api( 'PUT', "/content/post/{$id}/equivalents", $query, $map );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * A post's equivalents as the detail view lists them.
	 *
	 * @param int $id Post ID.
	 * @return array<string,array<string,mixed>>
	 */
	private function listed( int $id ): array {
		Counterparts::forget();

		return $this->data( $this->api( 'GET', "/content/post/{$id}" ) )['equivalents'];
	}

	public function test_a_dry_run_in_the_query_or_the_body_says_both_sides_and_changes_nothing(): void {
		$before = $this->snapshot();
		$query  = $this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ), array( 'dry_run' => 'true' ) );
		$body   = $this->set_equivalents(
			$this->german,
			array(
				'de-at'   => $this->austrian,
				'dry_run' => true,
			)
		);

		foreach ( array( $query, $body ) as $dry ) {
			$this->assertSame(
				array(
					'action'      => 'set_equivalents',
					'dry_run'     => true,
					'changed'     => true,
					'object'      => array(
						'kind' => 'post',
						'id'   => $this->german,
					),
					'equivalents' => array( 'de-at' => $this->austrian ),
					'linked_back' => array(
						array(
							'object'  => array(
								'kind' => 'post',
								'id'   => $this->austrian,
							),
							'edition' => 'de-at',
						),
					),
					'summary'     => array(
						'Set "Händler B im Test" as the equivalent of "Händler A im Test" in German (Austria).',
						'"Händler B im Test" gets "Händler A im Test" as its equivalent in German.',
					),
				),
				$dry
			);
		}

		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_setting_one_sets_both_sides_in_one_activity_line(): void {
		$done = $this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );

		$this->assertSame(
			array(
				'Set "Händler B im Test" as the equivalent of "Händler A im Test" in German (Austria).',
				'"Händler B im Test" now has "Händler A im Test" as its equivalent in German.',
			),
			$done['summary']
		);
		$this->assertSame(
			array(
				'de-at' => array(
					'id'       => $this->austrian,
					'title'    => 'Händler B im Test',
					'status'   => 'publish',
					'url'      => 'http://example.org/at/haendler-b/',
					'editable' => true,
				),
			),
			$this->listed( $this->german )
		);
		$this->assertSame( array( 'de' ), array_keys( $this->listed( $this->austrian ) ) );
		$this->assertSame( $this->german, $this->listed( $this->austrian )['de']['id'] );

		$line = $this->latest_activity();
		$this->assertSame( 'equivalents_set', $line['action'] );
		$this->assertSame( 'translations', $line['kind'] );
		$this->assertSame( 'Set "Händler B im Test" as the equivalent of "Händler A im Test" in German (Austria).', $line['message'] );
		$this->assertSame( array( $this->austrian ), $line['details']['linked_back'] );
		$this->assertCount( 1, array_keys( $this->activity_actions(), 'equivalents_set', true ) );

		$again = $this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( array(), $again['linked_back'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );
	}

	public function test_languages_the_request_does_not_name_stay_and_null_removes_both_sides(): void {
		$english = $this->page_in(
			'en',
			'Shop C reviewed',
			array(
				'post_type' => 'post',
				'post_name' => 'shop-c',
			)
		);
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );

		$done = $this->set_equivalents( $this->german, array( 'en' => $english ) );
		$this->assertSame(
			array(
				'en'    => $english,
				'de-at' => $this->austrian,
			),
			$done['equivalents'],
			'In the order of the languages.'
		);

		$done = $this->set_equivalents( $this->german, array( 'de-at' => null ) );
		$this->assertTrue( $done['changed'] );
		$this->assertSame( array( 'en' => $english ), $done['equivalents'] );
		$this->assertSame(
			array(
				'Removed the equivalent of "Händler A im Test" in German (Austria).',
				'"Händler B im Test" no longer leads back to "Händler A im Test".',
			),
			$done['summary']
		);
		$this->assertSame( array(), $this->listed( $this->austrian ) );
		$this->assertSame( '', get_post_meta( $this->austrian, Equivalents::META, true ), 'An empty map is no meta.' );

		$done = $this->set_equivalents( $this->german, array( 'de-at' => null ) );
		$this->assertFalse( $done['changed'] );

		// The last one gone: the map is an empty object, not a list.
		$raw = $this->api( 'PUT', "/content/post/{$this->german}/equivalents", array(), array( 'en' => null ) );
		$this->assertStringContainsString( '"equivalents":{}', (string) wp_json_encode( $raw->get_data() ) );
	}

	public function test_an_existing_way_back_is_never_replaced_and_only_one_that_points_here_is_removed(): void {
		$other = $this->page_in(
			'de',
			'Händler D im Test',
			array(
				'post_type' => 'post',
				'post_name' => 'haendler-d',
			)
		);
		$this->set_equivalents( $other, array( 'de-at' => $this->austrian ) );

		$done = $this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );
		$this->assertSame( array(), $done['linked_back'] );
		$this->assertSame( '"Händler B im Test" keeps the equivalent it already has in German.', $done['summary'][1] );
		$this->assertSame( $other, $this->listed( $this->austrian )['de']['id'] );

		$done = $this->set_equivalents( $this->german, array( 'de-at' => null ) );
		$this->assertCount( 1, $done['summary'], 'The other side pointed elsewhere, so it stays.' );
		$this->assertSame( $other, $this->listed( $this->austrian )['de']['id'] );
	}

	public function test_replacing_one_takes_the_way_back_of_the_former_one(): void {
		$second = $this->page_in(
			'de-at',
			'Händler E im Test',
			array(
				'post_type' => 'post',
				'post_name' => 'haendler-e',
			)
		);
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );

		$done = $this->set_equivalents( $this->german, array( 'de-at' => $second ) );
		$this->assertSame( array( 'de-at' => $second ), $done['equivalents'] );
		$this->assertContains( '"Händler B im Test" no longer leads back to "Händler A im Test".', $done['summary'] );
		$this->assertSame( array(), $this->listed( $this->austrian ) );
		$this->assertSame( $this->german, $this->listed( $second )['de']['id'] );
	}

	public function test_languages_and_posts_that_cannot_be_used_are_refused_and_nothing_changes(): void {
		$path   = "/content/post/{$this->german}/equivalents";
		$before = $this->snapshot();

		$this->assert_error( $this->api( 'PUT', $path, array(), array( 'fr' => $this->austrian ) ), 404, 'sitechorus_edition_not_found' );
		$this->assert_error( $this->api( 'PUT', $path, array(), array( 'de-at' => 999999 ) ), 404, 'sitechorus_object_not_found' );
		$this->assert_error( $this->api( 'PUT', $path, array(), array( 'de' => $this->austrian ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'PUT', $path, array(), array() ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error( $this->api( 'PUT', $path, array(), array( 'dry_run' => true ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertSame( 400, $this->api( 'PUT', $path, array(), array( 'de-at' => 'b' ) )->get_status() );
		$this->assertSame( $before, $this->snapshot() );

		$german = $this->page_in( 'de', 'Noch einer', array( 'post_type' => 'post' ) );
		$error  = $this->assert_error( $this->api( 'PUT', $path, array(), array( 'de-at' => $german ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertSame( "Post {$german} is in German, not German (Austria).", $error['message'] );

		$version = $this->adapt( $this->german )['post_id'];
		$error   = $this->assert_error( $this->api( 'PUT', $path, array(), array( 'de-at' => $version ) ), 400, 'sitechorus_invalid_parameter' );
		$this->assertSame( 'That post is a version of this page. Equivalents are other pages.', $error['message'] );

		$term  = self::factory()->category->create();
		$error = $this->assert_error( $this->api( 'PUT', "/content/term/{$term}/equivalents", array(), array( 'de-at' => $term ) ), 409, 'sitechorus_posts_only' );
		$this->assertStringContainsString( 'Only pages and posts have equivalents.', $error['message'] );

		$this->assertSame( array(), $this->listed( $this->german ) );
	}

	public function test_the_other_side_needs_the_right_to_edit_it(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_update_post(
			array(
				'ID'          => $this->german,
				'post_author' => $author,
			)
		);

		$this->login_with_application_password( $author );
		$done = $this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );
		$this->assertTrue( $done['changed'] );
		$this->assertSame( array(), $done['linked_back'] );
		$this->assertSame( '"Händler B im Test" does not lead back to "Händler A im Test", because you may not edit it.', $done['summary'][1] );
		$this->assertSame( array(), $this->listed( $this->austrian ) );

		// The way back exists, and the person may still not take it.
		update_post_meta( $this->austrian, Equivalents::META, array( 'de' => $this->german ) );
		$done = $this->set_equivalents( $this->german, array( 'de-at' => null ) );
		$this->assertSame( '"Händler B im Test" still leads to "Händler A im Test", because you may not edit it.', $done['summary'][1] );
		$this->assertSame( array( 'de' ), array_keys( $this->listed( $this->austrian ) ) );

		// Not their own post: refused.
		$this->assertSame( 403, $this->api( 'PUT', "/content/post/{$this->austrian}/equivalents", array(), array( 'de' => $this->german ) )->get_status() );
	}

	public function test_the_detail_says_whether_the_caller_may_edit_each_equivalent(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_update_post(
			array(
				'ID'          => $this->german,
				'post_author' => $author,
			)
		);
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );

		// The author of the German review may not edit the Austrian one, which visitors see at its address.
		$this->login_with_application_password( $author );
		$this->assertSame(
			array(
				'id'       => $this->austrian,
				'title'    => 'Händler B im Test',
				'status'   => 'publish',
				'url'      => 'http://example.org/at/haendler-b/',
				'editable' => false,
			),
			$this->listed( $this->german )['de-at']
		);
		$this->assertTrue( $this->listed( $this->austrian )['de']['editable'], 'Their own review, from the other side.' );

		// An editor may edit both.
		$this->login_with_application_password( $editor );
		$this->assertTrue( $this->listed( $this->german )['de-at']['editable'] );
		$this->assertTrue( $this->listed( $this->austrian )['de']['editable'] );
	}

	public function test_deleting_a_post_takes_it_out_of_every_map_and_the_trash_does_not(): void {
		$other = $this->page_in( 'en', 'Shop C reviewed', array( 'post_type' => 'post' ) );
		$this->set_equivalents(
			$this->german,
			array(
				'de-at' => $this->austrian,
				'en'    => $other,
			)
		);

		wp_trash_post( $this->austrian );
		$this->assertSame(
			array(
				'en'    => $other,
				'de-at' => $this->austrian,
			),
			array_map( 'intval', array_replace( array( 'en' => 0 ), (array) get_post_meta( $this->german, Equivalents::META, true ) ) )
		);
		wp_untrash_post( $this->austrian );

		wp_delete_post( $this->austrian, true );
		$this->assertSame( array( 'en' => $other ), get_post_meta( $this->german, Equivalents::META, true ) );
		$this->assertSame( array( 'en' ), array_keys( $this->listed( $this->german ) ) );

		// Deleting a revision of a post leaves its equivalents alone.
		$this->rewrite( $other, 'eins', 'one' );
		$revisions = wp_get_post_revisions( $other );
		$this->assertNotSame( array(), $revisions );
		wp_delete_post_revision( array_key_first( $revisions ) );
		$this->assertSame( array( 'en' => $other ), get_post_meta( $this->german, Equivalents::META, true ) );
	}

	public function test_deleting_a_language_takes_its_entries_out(): void {
		$other = $this->page_in( 'en', 'Shop C reviewed', array( 'post_type' => 'post' ) );
		$this->set_equivalents(
			$this->german,
			array(
				'de-at' => $this->austrian,
				'en'    => $other,
			)
		);

		( new EditionService() )->delete( Actor::system(), 'de-at', 'de' );
		$this->assertSame( array( 'en' => $other ), get_post_meta( $this->german, Equivalents::META, true ) );
	}

	public function test_an_entry_whose_post_changed_language_or_became_a_version_is_skipped(): void {
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );

		$object = ( new ContentObjects() )->get( ObjectRef::post( $this->austrian ) );
		( new EditionAssignments() )->set( $object, ( new EditionRegistry() )->get( 'en' ) );
		$this->assertSame( array(), $this->listed( $this->german ), 'It is an English post now.' );

		( new EditionAssignments() )->set( $object, ( new EditionRegistry() )->get( 'de-at' ) );
		$this->assertSame( array( 'de-at' ), array_keys( $this->listed( $this->german ) ) );

		$this->link( $this->german, $this->austrian );
		$this->assertSame( array(), $this->listed( $this->german ), 'A version needs no equivalent.' );
	}

	public function test_an_entry_that_no_longer_counts_can_be_removed_or_replaced_with_its_way_back(): void {
		$this->add_market( 'de-ch', 'German (Switzerland)', 'ch', 'CH' );
		$move = function ( string $edition ): void {
			( new EditionAssignments() )->set( ( new ContentObjects() )->get( ObjectRef::post( $this->austrian ) ), ( new EditionRegistry() )->get( $edition ) );
		};

		// Removed while its post is in another language: it does not come back with the post.
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );
		$move( 'de-ch' );
		$this->assertSame( array(), $this->listed( $this->german ) );
		$done = $this->set_equivalents( $this->german, array( 'de-at' => null ) );
		$this->assertTrue( $done['changed'] );
		$this->assertSame( array(), $done['equivalents'] );
		$this->assertSame(
			array(
				'Removed the equivalent of "Händler A im Test" in German (Austria).',
				'"Händler B im Test" no longer leads back to "Händler A im Test".',
			),
			$done['summary']
		);
		$move( 'de-at' );
		$this->assertSame( array(), $this->listed( $this->german ) );
		$this->assertSame( array(), $this->listed( $this->austrian ) );

		// Replaced, the former one no longer leads here.
		$second = $this->page_in( 'de-at', 'Händler E im Test', array( 'post_type' => 'post' ) );
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );
		$move( 'de-ch' );
		$done = $this->set_equivalents( $this->german, array( 'de-at' => $second ) );
		$this->assertContains( '"Händler B im Test" no longer leads back to "Händler A im Test".', $done['summary'] );
		$this->assertSame( array(), $this->listed( $this->austrian ) );
		$this->assertSame( $this->german, $this->listed( $second )['de']['id'] );
	}

	public function test_a_post_the_person_may_not_read_is_answered_as_one_that_does_not_exist(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );
		wp_update_post(
			array(
				'ID'          => $this->german,
				'post_author' => $author,
			)
		);
		$drafts = array(
			$this->page_in(
				'de-at',
				'Geheim',
				array(
					'post_type'   => 'post',
					'post_status' => 'draft',
				)
			),
			$this->page_in(
				'en',
				'Secret',
				array(
					'post_type'   => 'post',
					'post_status' => 'private',
				)
			),
			999999,
		);

		$this->login_with_application_password( $author );

		foreach ( $drafts as $id ) {
			$error = $this->assert_error( $this->api( 'PUT', "/content/post/{$this->german}/equivalents", array(), array( 'de-at' => $id ) ), 404, 'sitechorus_object_not_found' );
			$this->assertSame( "There is no post with the ID {$id}.", $error['message'] );
		}

		$this->assertFalse( metadata_exists( 'post', $this->german, Equivalents::META ) );
	}

	public function test_sitemaps_and_hreflang_never_join_the_two(): void {
		$this->set_equivalents( $this->german, array( 'de-at' => $this->austrian ) );
		Counterparts::forget();

		$versions = ( new Alternates() )->for_objects( array( ObjectRef::post( $this->german ), ObjectRef::post( $this->austrian ) ) );

		$this->assertSame(
			array(
				'de'    => 'http://example.org/de/haendler-a/',
				'de-at' => 'http://example.org/at/haendler-a/',
			),
			self::addresses( $versions[ 'post:' . $this->german ] ),
			'The German review and its own market page, not the Austrian review.'
		);
		$this->assertSame( array( 'de-at' => 'http://example.org/at/haendler-b/' ), self::addresses( $versions[ 'post:' . $this->austrian ] ) );
	}

	/**
	 * Addresses of a list of versions, by language.
	 *
	 * @param list<\SiteChorus\Seo\Alternate> $versions Versions.
	 * @return array<string,string>
	 */
	private static function addresses( array $versions ): array {
		$addresses = array();

		foreach ( $versions as $version ) {
			$addresses[ $version->edition->id ] = $version->url;
		}

		return $addresses;
	}
}
