<?php
/**
 * Changing the language of an unlinked post or term through the API and
 * WP-CLI, and what one object's members tell the editor screens.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Cli\Output;
use SiteChorus\Cli\SetLanguageCommand;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Jobs\Job;
use SiteChorus\Jobs\JobItem;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\ApiTestCase;

final class ContentLanguageApiTest extends ApiTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
		$this->login_with_application_password( $this->admin() );
	}

	/**
	 * Link two posts, the second in German.
	 *
	 * @param int $original Original.
	 * @param int $german   Post that becomes German.
	 * @return string Group ID.
	 */
	private function link( int $original, int $german ): string {
		return $this->data(
			$this->api(
				'POST',
				'/groups',
				array(),
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => $original,
						),
						array(
							'kind'    => 'post',
							'id'      => $german,
							'edition' => 'de',
						),
					),
				)
			)
		)['group'];
	}

	public function test_an_unlinked_post_changes_its_language_and_a_dry_run_says_what_it_would_do(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Tomaten richtig gießen' ) );

		$dry = $this->data( $this->api( 'PATCH', '/content/post/' . $post, array( 'dry_run' => 'true' ), array( 'edition' => 'de' ) ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertTrue( $dry['changed'] );
		$this->assertSame( array( 'Move "Tomaten richtig gießen" from English to German.' ), $dry['summary'], 'Titles and language names, no IDs.' );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post ) ) );

		$response = $this->api( 'PATCH', '/content/post/' . $post, array(), array( 'edition' => 'de' ) );
		$this->assertSame( 200, $response->get_status() );

		$report = $this->data( $response );
		$this->assertSame( 'assign_edition', $report['action'] );
		$this->assertSame( 'en', $report['from'] );
		$this->assertSame( 'de', $report['to'] );
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $post,
			),
			$report['object']
		);
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $post ) ) );
		$this->assertContains( 'edition_assigned', $this->activity_actions() );

		// The same language again changes nothing.
		$this->assertFalse( $this->data( $this->api( 'PATCH', '/content/post/' . $post, array(), array( 'edition' => 'de' ) ) )['changed'] );
	}

	public function test_a_post_with_two_languages_given_a_third_says_where_it_was(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Tomaten richtig gießen' ) );

		// Two requests gave the post a language each at the same moment; visitors see English.
		wp_set_object_terms( $post, array( 'en', 'fr' ), EditionTerms::POST_TAXONOMY, false );

		$report = $this->data( $this->api( 'PATCH', '/content/post/' . $post, array(), array( 'edition' => 'de' ) ) );
		$this->assertTrue( $report['changed'] );
		$this->assertSame( 'en', $report['from'] );
		$this->assertSame( 'de', $report['to'] );
		$this->assertSame( array( 'de' ), wp_get_object_terms( $post, EditionTerms::POST_TAXONOMY, array( 'fields' => 'slugs' ) ) );

		$entries = $this->data( $this->api( 'GET', '/activity', array( 'object' => 'post:' . $post ) ) )['items'];
		$this->assertSame( array( 'extra_language_removed' ), array_column( $entries, 'action' ), 'One line for the change.' );
		$this->assertSame( 'Moved the post "Tomaten richtig gießen" to German (it was in English). It had two languages.', $entries[0]['message'] );
		$this->assertSame( 'en', $entries[0]['details']['from'] ?? null );
		$this->assertSame( 'de', $entries[0]['details']['to'] ?? null );
	}

	public function test_a_term_changes_its_language(): void {
		$term = self::factory()->category->create( array( 'name' => 'Gemüse' ) );

		$this->assertSame( 200, $this->api( 'PATCH', '/content/term/' . $term, array(), array( 'edition' => 'de' ) )->get_status() );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $term ) ) );
	}

	public function test_a_linked_post_is_refused_with_the_unlink_step_even_for_its_own_language(): void {
		$original = self::factory()->post->create( array( 'post_title' => 'Watering tomatoes' ) );
		$german   = self::factory()->post->create( array( 'post_title' => 'Tomaten gießen' ) );
		$group    = $this->link( $original, $german );

		foreach ( array( 'fr', 'de' ) as $edition ) {
			$error = $this->assert_error( $this->api( 'PATCH', '/content/post/' . $german, array(), array( 'edition' => $edition ) ), 409, 'sitechorus_object_linked' );

			$this->assertSame( 'Unlink the object first, then change its language.', $error['data']['next_step']['text'] );
			$this->assertSame(
				array(
					'method' => 'DELETE',
					'path'   => '/groups/' . $group . '/members/post/' . $german,
				),
				$error['data']['next_step']['api']
			);
		}

		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $german ) ) );
	}

	public function test_a_post_that_would_share_an_address_is_refused_and_nothing_changes(): void {
		self::factory()->post->create(
			array(
				'post_title' => 'Tomatoes',
				'post_name'  => 'tomatoes',
			)
		);
		$german = self::factory()->post->create(
			array(
				'post_title' => 'Tomaten',
				'post_name'  => 'tomatoes-2',
			)
		);
		$this->api( 'PATCH', '/content/post/' . $german, array(), array( 'edition' => 'de' ) );
		wp_update_post(
			array(
				'ID'        => $german,
				'post_name' => 'tomatoes',
			)
		);
		$this->assertSame( 'tomatoes', get_post_field( 'post_name', $german ) );

		$error = $this->assert_error( $this->api( 'PATCH', '/content/post/' . $german, array( 'dry_run' => 'true' ), array( 'edition' => 'en' ) ), 409, 'sitechorus_slug_taken' );
		$this->assertNotEmpty( $error['data']['details']['conflicts'] );

		$this->assert_error( $this->api( 'PATCH', '/content/post/' . $german, array(), array( 'edition' => 'en' ) ), 409, 'sitechorus_slug_taken' );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $german ) ) );
	}

	public function test_people_who_may_not_edit_the_post_or_translate_are_refused(): void {
		$post   = self::factory()->post->create( array( 'post_author' => $this->admin() ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'sitechorus_translate' );

		$this->login_with_application_password( $author );
		$this->assert_error( $this->api( 'PATCH', '/content/post/' . $post, array(), array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden_objects' );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->login_with_application_password( $subscriber );
		$this->assertSame( 403, $this->api( 'PATCH', '/content/post/' . $post, array(), array( 'edition' => 'de' ) )->get_status() );

		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post ) ) );
		$this->assert_error( $this->api( 'PATCH', '/content/post/999999', array(), array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_unknown_objects_and_languages_are_not_found(): void {
		$post = self::factory()->post->create();

		$this->assert_error( $this->api( 'PATCH', '/content/post/999999', array(), array( 'edition' => 'de' ) ), 404, 'sitechorus_object_not_found' );
		$this->assert_error( $this->api( 'PATCH', '/content/post/' . $post, array(), array( 'edition' => 'it' ) ), 404, 'sitechorus_edition_not_found' );
	}

	public function test_the_command_gives_the_api_result_and_refuses_the_same_way(): void {
		$post = self::factory()->post->create();

		$dry = SetLanguageCommand::change( Actor::command_line(), ObjectRef::post( $post ), 'de', true );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array( 'Move "' . get_the_title( $post ) . '" from English to German.' ), $dry['summary'] );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post ) ) );

		$done = SetLanguageCommand::change( Actor::command_line(), ObjectRef::post( $post ), 'de', false );
		$this->assertSame( 'de', $done['to'] );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( $post ) ) );

		$original = self::factory()->post->create();
		$this->link( $original, $post );

		try {
			SetLanguageCommand::change( Actor::command_line(), ObjectRef::post( $post ), 'fr', false );
			$this->fail( 'Changed a linked post.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_object_linked', $error->error_code );
			$this->assertSame( 2, Output::exit_code( $error ) );
		}
	}

	public function test_members_carry_the_source_the_parts_a_run_and_the_page_address(): void {
		$original = self::factory()->post->create(
			array(
				'post_title'   => 'Watering tomatoes',
				'post_content' => '<!-- wp:paragraph --><p>Water in the morning.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Not in the evening.</p><!-- /wp:paragraph -->',
			)
		);
		$german   = $this->data(
			$this->api(
				'POST',
				'/content/post/' . $original . '/translations',
				array(),
				array(
					'edition' => 'de',
					'status'  => 'publish',
				)
			)
		)['post_id'];

		$members = $this->data( $this->api( 'GET', '/content/post/' . $original ) )['members'];
		$this->assertSame( 'up_to_date', $members['de']['status'] );
		$this->assertSame( 'manual', $members['de']['source'] );
		$this->assertNull( $members['de']['changed_parts'] );
		$this->assertSame( get_permalink( $german ), $members['de']['view'] );
		$this->assertNull( $members['en']['source'], 'The original has no record.' );
		$this->assertSame( 'missing', $members['fr']['status'] );
		$this->assertNull( $members['fr']['view'] );

		wp_update_post(
			array(
				'ID'           => $original,
				'post_content' => '<!-- wp:paragraph --><p>Water early in the morning.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Not in the evening.</p><!-- /wp:paragraph -->',
			)
		);

		$members = $this->data( $this->api( 'GET', '/content/post/' . $german ) )['members'];
		$this->assertSame( 'outdated', $members['de']['status'] );
		$this->assertSame( 1, $members['de']['changed_parts'] );
		$this->assertFalse( $members['fr']['translating'] );

		// A queued run into French.
		global $wpdb;

		$job = Ulid::generate()->to_string();
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			$wpdb->prefix . 'sitechorus_jobs',
			array(
				'job_id'     => $job,
				'status'     => Job::QUEUED,
				'source'     => 'manual',
				'editions'   => '["fr"]',
				'selection'  => '{}',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'sitechorus_job_items',
			array(
				'item_id'     => Ulid::generate()->to_string(),
				'job_id'      => $job,
				'object_kind' => ObjectRef::POST,
				'source_post' => $original,
				'edition'     => 'fr',
				'status'      => JobItem::WAITING,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);

		$members = $this->data( $this->api( 'GET', '/content/post/' . $german ) )['members'];
		$this->assertTrue( $members['fr']['translating'] );
		$this->assertFalse( $members['de']['translating'] );
	}
}
