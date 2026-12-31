<?php
/**
 * `GET /media/{id}/texts` and `PUT /media/{id}/texts/{edition}`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\Caller;
use SiteChorus\Api\RestApi;
use SiteChorus\Api\Routes;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Error;

final class MediaTextsApiTest extends ApiTestCase {

	private int $image;

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		$this->admin = $this->admin();
		$this->image = self::factory()->attachment->create_object(
			array(
				'file'           => 'tomatoes.jpg',
				'post_title'     => 'tomatoes',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $this->admin,
			)
		);
		update_post_meta( $this->image, '_wp_attachment_image_alt', 'Tomato plants' );

		add_role( 'sitechorus_test_media_translator', 'Translator', get_role( 'author' )->capabilities + array( Capabilities::TRANSLATE => true ) );
	}

	public function tear_down(): void {
		remove_role( 'sitechorus_test_media_translator' );

		parent::tear_down();
	}

	/**
	 * Change texts as the logged-in user.
	 *
	 * @param array<string,mixed> $body    Body.
	 * @param string              $edition Edition.
	 * @param array<string,mixed> $query   Query.
	 * @param array<string,string> $headers Headers.
	 */
	private function put( array $body, string $edition = 'de', array $query = array(), array $headers = array() ): \WP_REST_Response {
		return $this->api( 'PUT', '/media/' . $this->image . '/texts/' . $edition, $query, $body, $headers );
	}

	public function test_the_texts_list_the_main_edition_and_every_other_edition_with_what_comes_from_main(): void {
		$this->login_with_application_password( $this->admin );

		$this->assertSame( 200, $this->put( array( 'alt' => 'Tomatenpflanzen' ) )->get_status() );

		$data = $this->data( $this->api( 'GET', '/media/' . $this->image . '/texts' ) );

		$this->assertSame(
			array(
				'id'       => $this->image,
				'main'     => array(
					'edition'     => 'en',
					'alt'         => 'Tomato plants',
					'caption'     => '',
					'title'       => 'tomatoes',
					'description' => '',
				),
				'editions' => array(
					'de' => array(
						'alt'         => 'Tomatenpflanzen',
						'caption'     => null,
						'title'       => null,
						'description' => null,
						'from_main'   => array( 'caption', 'title', 'description' ),
					),
					'fr' => array(
						'alt'         => null,
						'caption'     => null,
						'title'       => null,
						'description' => null,
						'from_main'   => array( 'alt', 'caption', 'title', 'description' ),
					),
				),
			),
			$data
		);
	}

	public function test_null_removes_an_omitted_text_stays_and_the_last_removal_deletes_the_meta(): void {
		$this->login_with_application_password( $this->admin );

		$first = $this->data(
			$this->put(
				array(
					'alt'     => 'Tomatenpflanzen',
					'caption' => 'Im Hochbeet',
				)
			)
		);
		$this->assertSame( 'update_media_texts', $first['action'] );
		$this->assertFalse( $first['dry_run'] );
		$this->assertTrue( $first['changed'] );

		$second = $this->data(
			$this->put(
				array(
					'alt'     => 'Tomatenpflanzen im Hochbeet',
					'caption' => null,
				)
			)
		);
		$this->assertTrue( $second['changed'] );
		$this->assertSame( 'Tomatenpflanzen im Hochbeet', $second['media']['editions']['de']['alt'] );
		$this->assertNull( $second['media']['editions']['de']['caption'] );

		$same = $this->data( $this->put( array( 'title' => null ) ) );
		$this->assertFalse( $same['changed'] );
		$this->assertSame( 'Tomatenpflanzen im Hochbeet', $same['media']['editions']['de']['alt'], 'An omitted text stays.' );

		$this->assertSame( array( 'de' => array( 'alt' => 'Tomatenpflanzen im Hochbeet' ) ), get_post_meta( $this->image, MediaTexts::META, true ) );

		$this->assertTrue( $this->data( $this->put( array( 'alt' => '' ) ) )['changed'] );
		$this->assertSame( array(), get_post_meta( $this->image, MediaTexts::META, false ), 'No texts, no meta.' );
	}

	public function test_changes_are_logged_with_the_fields_but_not_the_texts(): void {
		$this->login_with_application_password( $this->admin );

		$this->put(
			array(
				'alt'   => 'Tomatenpflanzen',
				'title' => 'Tomaten',
			)
		);

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];

		$this->assertSame( 'media_texts_updated', $entry['action'] );
		$this->assertSame(
			array(
				'kind' => 'post',
				'id'   => $this->image,
			),
			$entry['object']
		);
		$this->assertSame( 'de', $entry['edition'] );
		$this->assertSame( array( 'fields' => array( 'alt', 'title' ) ), $entry['details'] );
		$this->assertStringNotContainsString( 'Tomatenpflanzen', (string) wp_json_encode( $entry ) );
	}

	public function test_a_dry_run_reports_the_texts_it_would_set_and_changes_nothing(): void {
		$this->login_with_application_password( $this->admin );

		$data = $this->data( $this->put( array( 'alt' => 'Tomatenpflanzen' ), 'de', array( 'dry_run' => true ) ) );

		$this->assertTrue( $data['dry_run'] );
		$this->assertTrue( $data['changed'] );
		$this->assertSame( 'Tomatenpflanzen', $data['media']['editions']['de']['alt'] );
		$this->assertSame( array( 'Change the alt text of the media file "tomatoes" in German.' ), $data['summary'] );
		$this->assertSame( '', get_post_meta( $this->image, MediaTexts::META, true ) );
		$this->assertNotContains( 'media_texts_updated', array_column( ( new ActivityLog() )->recent( Actor::system(), 5 ), 'action' ) );
	}

	public function test_a_repeated_idempotency_key_replays_the_answer(): void {
		$this->login_with_application_password( $this->admin );

		$headers = array( 'Idempotency-Key' => 'media-texts-1' );
		$first   = $this->data( $this->put( array( 'alt' => 'Tomatenpflanzen' ), 'de', array(), $headers ) );
		$again   = $this->data( $this->put( array( 'alt' => 'Tomatenpflanzen' ), 'de', array(), $headers ) );

		$this->assertTrue( $first['changed'] );
		$this->assertSame( $first, $again );
	}

	public function test_texts_are_checked_and_every_problem_is_listed(): void {
		$this->login_with_application_password( $this->admin );

		$error = $this->assert_error(
			$this->put(
				array(
					'alt'     => str_repeat( 'a', 1001 ),
					'caption' => 42,
					'colour'  => 'red',
				)
			),
			400,
			'sitechorus_text_too_long'
		);

		$this->assertSame(
			array(
				array( 'sitechorus_text_too_long', 'alt' ),
				array( 'sitechorus_invalid_parameter', 'caption' ),
				array( 'sitechorus_invalid_parameter', 'colour' ),
			),
			array_map( static fn ( array $problem ): array => array( $problem['code'], $problem['field'] ), $error['data']['details']['errors'] )
		);
		$this->assertSame( '', get_post_meta( $this->image, MediaTexts::META, true ) );

		$this->assertSame( 200, $this->put( array( 'alt' => str_repeat( 'ä', 1000 ) ) )->get_status(), '1,000 characters, not bytes.' );
	}

	public function test_texts_are_cleaned_as_wordpress_cleans_the_fields(): void {
		$translator  = self::factory()->user->create( array( 'role' => 'sitechorus_test_media_translator' ) );
		$own         = self::factory()->attachment->create_object(
			array(
				'file'        => 'own.jpg',
				'post_status' => 'inherit',
				'post_author' => $translator,
			)
		);
		$this->image = $own;
		$this->login_with_application_password( $translator );

		$data = $this->data(
			$this->put(
				array(
					'alt'         => '<b>Tomaten</b>pflanzen',
					'title'       => "Tomaten\n<i>2026</i>",
					'caption'     => 'Im <em>Hochbeet</em><script>alert(1)</script>',
					'description' => '<p onclick="x()">Drei Pflanzen</p>',
				)
			)
		);

		$this->assertSame(
			array(
				'alt'         => 'Tomatenpflanzen',
				'caption'     => 'Im <em>Hochbeet</em>alert(1)',
				'title'       => 'Tomaten 2026',
				'description' => '<p>Drei Pflanzen</p>',
				'from_main'   => array(),
			),
			$data['media']['editions']['de']
		);

		// Someone who may post unfiltered HTML keeps it, as in WordPress.
		$this->login_with_application_password( $this->admin );
		$this->image = self::factory()->attachment->create_object(
			array(
				'file'        => 'admin.jpg',
				'post_status' => 'inherit',
			)
		);
		grant_super_admin( $this->admin );
		$caption = $this->data( $this->put( array( 'caption' => '<span data-x="1">Im Hochbeet</span>' ) ) )['media']['editions']['de']['caption'];
		$this->assertSame( '<span data-x="1">Im Hochbeet</span>', $caption );
	}

	public function test_the_main_edition_is_refused_and_pointed_to_the_media_library(): void {
		$this->login_with_application_password( $this->admin );

		$error = $this->assert_error( $this->put( array( 'alt' => 'Tomato plants' ), 'en' ), 409, 'sitechorus_main_edition_media_texts' );

		$this->assertStringContainsString( 'post.php?post=' . $this->image . '&action=edit', $error['data']['details']['edit_url'] );
		$this->assertSame( "Change the main language's texts of the file in the WordPress media library.", $error['data']['next_step']['text'] );
	}

	public function test_unknown_editions_and_files_that_are_not_media_are_not_found(): void {
		$this->login_with_application_password( $this->admin );

		$this->assert_error( $this->put( array( 'alt' => 'x' ), 'it' ), 404, 'sitechorus_edition_not_found' );

		$post = self::factory()->post->create();
		$this->assert_error( $this->api( 'GET', '/media/' . $post . '/texts' ), 404, 'sitechorus_object_not_found' );
		$this->assert_error( $this->api( 'PUT', '/media/' . $post . '/texts/de', array(), array( 'alt' => 'x' ) ), 404, 'sitechorus_object_not_found' );
		$this->assert_error( $this->api( 'GET', '/media/999999/texts' ), 404, 'sitechorus_object_not_found' );
	}

	public function test_hidden_editions_are_listed_and_changed_by_translators(): void {
		$translator  = self::factory()->user->create( array( 'role' => 'sitechorus_test_media_translator' ) );
		$this->image = self::factory()->attachment->create_object(
			array(
				'file'        => 'own.jpg',
				'post_status' => 'inherit',
				'post_author' => $translator,
			)
		);
		$this->login_with_application_password( $translator );

		$this->assertSame( 200, $this->put( array( 'alt' => 'Plants de tomates' ), 'fr' )->get_status() );
		$this->assertSame( 'Plants de tomates', $this->data( $this->api( 'GET', '/media/' . $this->image . '/texts' ) )['editions']['fr']['alt'] );
	}

	public function test_reading_and_changing_need_the_translate_capability_and_the_files_rights(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->login_with_application_password( $author );

		$this->assert_error( $this->api( 'GET', '/media/' . $this->image . '/texts' ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->put( array( 'alt' => 'x' ) ), 403, 'sitechorus_forbidden' );

		// A translator may read a public file, but not change someone else's.
		$translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_media_translator' ) );
		$this->login_with_application_password( $translator );

		$this->assertSame( 200, $this->api( 'GET', '/media/' . $this->image . '/texts' )->get_status() );
		$error = $this->assert_error( $this->put( array( 'alt' => 'x' ) ), 403, 'sitechorus_forbidden_objects' );
		$this->assertSame(
			array(
				array(
					'kind' => 'post',
					'id'   => $this->image,
				),
			),
			$error['data']['details']['objects']
		);

		// A file attached to someone else's draft is not public.
		$draft   = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->admin,
			)
		);
		$private = self::factory()->attachment->create_object(
			array(
				'file'        => 'draft.jpg',
				'post_status' => 'inherit',
				'post_parent' => $draft,
				'post_author' => $this->admin,
			)
		);
		$this->assert_error( $this->api( 'GET', '/media/' . $private . '/texts' ), 403, 'sitechorus_forbidden' );
	}

	public function test_tokens_need_the_read_scope_to_read_and_the_write_scope_to_change(): void {
		$routes = array();
		foreach ( Routes::all() as $route ) {
			$routes[ $route->method . ' ' . $route->path ] = $route;
		}

		$reader = Caller::token( $this->admin, array( 'read' ), 'sitechorus-cli', '01JC0000000000000000000000' );
		$this->assertTrue( RestApi::authorize( $routes['GET /media/{id}/texts'], $reader ) );

		$refusal = RestApi::authorize( $routes['PUT /media/{id}/texts/{edition}'], $reader );
		$this->assertInstanceOf( WP_Error::class, $refusal );
		$this->assertSame( 'sitechorus_insufficient_scope', $refusal->get_error_code() );

		$writer = Caller::token( $this->admin, array( 'write' ), 'sitechorus-cli', '01JC0000000000000000000001' );
		$this->assertTrue( RestApi::authorize( $routes['PUT /media/{id}/texts/{edition}'], $writer ) );
	}
}
