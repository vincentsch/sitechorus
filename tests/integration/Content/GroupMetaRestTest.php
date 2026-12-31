<?php
/**
 * Group meta in the core REST API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\EditionsTestCase;
use WP_REST_Request;

final class GroupMetaRestTest extends EditionsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		// The test framework resets registered meta between tests; WordPress registers it on every request.
		GroupMeta::register();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	private function update_post( int $post_id, array $meta ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_body_params(
			array(
				'title' => 'Saved by an editor script',
				'meta'  => $meta,
			)
		);

		return rest_get_server()->dispatch( $request );
	}

	public function test_the_meta_is_readable(): void {
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		$group   = ( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		)['group'];

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $german ) );
		$meta     = $response->get_data()['meta'];

		$this->assertSame( $group, $meta[ GroupMeta::GROUP ] );
		$this->assertSame( 'translation', $meta[ GroupMeta::ROLE ] );
		$this->assertSame( $english, $meta[ GroupMeta::SOURCE_ID ] );
	}

	public function test_saving_with_every_meta_key_sent_back_still_works(): void {
		$post = self::factory()->post->create();
		$sent = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ) )->get_data()['meta'];

		$this->assertArrayHasKey( GroupMeta::GROUP, $sent );

		$response = $this->update_post( $post, $sent );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Saved by an editor script', get_post( $post )->post_title );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $post ) )['group'] );
	}

	public function test_a_linked_post_saves_with_its_own_values_sent_back(): void {
		$english = self::factory()->post->create();
		$german  = self::factory()->post->create();
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $english ),
				array(
					'id'      => $german,
					'edition' => 'de',
				),
			)
		);

		$sent     = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $german ) )->get_data()['meta'];
		$response = $this->update_post( $german, $sent );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assert_consistent( ObjectRef::post( $german ) );
	}

	public function test_changing_the_meta_through_rest_is_refused(): void {
		$post = self::factory()->post->create();

		$response = $this->update_post( $post, array( GroupMeta::GROUP => '01JC0000000000000000000001' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNull( GroupMeta::read( ObjectRef::post( $post ) )['group'] );
	}
}
