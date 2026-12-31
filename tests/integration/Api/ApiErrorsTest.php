<?php
/**
 * Dry runs and error codes through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\RestApi;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Error;
use WP_REST_Request;

final class ApiErrorsTest extends ApiTestCase {

	private int $english;

	private int $german;

	private string $group;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$this->login_with_application_password( $this->admin() );

		$this->english = self::factory()->post->create();
		$this->german  = self::factory()->post->create();
		$this->group   = $this->data( $this->api( 'POST', '/groups', array(), $this->members( 'post', $this->english, $this->german ) ) )['group'];
	}

	/**
	 * Link request body; the second member goes to German.
	 *
	 * @return array<string,mixed>
	 */
	private function members( string $kind, int $first, int $second, string $edition = 'de' ): array {
		return array(
			'members' => array(
				array(
					'kind' => $kind,
					'id'   => $first,
				),
				array(
					'kind'    => $kind,
					'id'      => $second,
					'edition' => $edition,
				),
			),
		);
	}

	public function test_dry_runs_change_nothing(): void {
		$loose  = self::factory()->post->create();
		$other  = self::factory()->post->create();
		$before = $this->snapshot();

		$writes = array(
			array(
				'POST',
				'/editions',
				array(
					'id'       => 'it',
					'language' => 'it',
					'locale'   => 'it_IT',
					'name'     => 'Italian',
				),
			),
			array( 'PATCH', '/editions/de', array( 'name' => 'Deutsch' ) ),
			array( 'POST', '/editions/fr/launch', null ),
			array( 'POST', '/editions/de/hide', null ),
			array( 'POST', '/editions/reorder', array( 'editions' => array( 'fr', 'de', 'en' ) ) ),
			array( 'POST', "/content/post/{$loose}/translations", array( 'edition' => 'de' ) ),
			array( 'POST', '/groups', $this->members( 'post', $loose, $other, 'fr' ) ),
			array( 'DELETE', "/groups/{$this->group}/members/post/{$this->german}", null ),
			array( 'PATCH', '/settings', array( 'delete_data_on_uninstall' => true ) ),
		);

		foreach ( $writes as $write ) {
			$response = $this->api( $write[0], $write[1], array( 'dry_run' => 'true' ), $write[2] );
			$this->assertSame( 200, $response->get_status(), "{$write[0]} {$write[1]}" );
			$this->assertTrue( $this->data( $response )['dry_run'], "{$write[0]} {$write[1]}" );
		}

		// Also as a flag in the JSON body, which the documented request schemas allow.
		$body_writes = array(
			array( 'PATCH', '/settings', array( 'delete_data_on_uninstall' => true ) ),
			array( 'POST', '/editions/reorder', array( 'editions' => array( 'fr', 'de', 'en' ) ) ),
			array( 'POST', "/content/post/{$loose}/translations", array( 'edition' => 'de' ) ),
			array( 'POST', '/groups', $this->members( 'post', $loose, $other, 'fr' ) ),
			array(
				'POST',
				'/editions',
				array(
					'id'       => 'it',
					'language' => 'it',
					'locale'   => 'it_IT',
					'name'     => 'Italian',
				),
			),
		);

		foreach ( $body_writes as $write ) {
			$response = $this->api( $write[0], $write[1], array(), $write[2] + array( 'dry_run' => true ) );
			$this->assertSame( 200, $response->get_status(), "{$write[0]} {$write[1]}" );
			$this->assertTrue( $this->data( $response )['dry_run'], "{$write[0]} {$write[1]}" );
		}

		$this->assertTrue(
			$this->data(
				$this->api(
					'DELETE',
					'/editions/de',
					array(
						'reassign_to' => 'fr',
						'dry_run'     => 'true',
					)
				)
			)['dry_run']
		);
		$report = $this->data(
			$this->api(
				'DELETE',
				'/editions/de',
				array(
					'delete_content' => 'true',
					'dry_run'        => '1',
				)
			)
		);
		$this->assertSame( array( $this->german ), array_column( $report['trashed'], 'id' ) );

		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_edition_refusals_come_back_with_their_documented_codes(): void {
		$cases = array(
			array(
				'POST',
				'/editions',
				array(
					'id'       => 'de',
					'language' => 'de-AT',
					'locale'   => 'de_AT',
					'name'     => 'Austrian',
				),
				409,
				'sitechorus_edition_exists',
			),
			array(
				'POST',
				'/editions',
				array(
					'id'       => 'it',
					'language' => 'it',
					'locale'   => 'it_IT',
					'name'     => 'Italian',
					'state'    => 'live',
				),
				409,
				'sitechorus_new_edition_hidden',
			),
			array(
				'POST',
				'/editions',
				array(
					'id'       => 'it',
					'language' => 'not a tag!',
					'locale'   => 'it_IT',
					'name'     => 'Italian',
				),
				400,
				'sitechorus_invalid_language',
			),
			array( 'PATCH', '/editions/de', array( 'main' => true ), 409, 'sitechorus_main_edition_change_refused' ),
			array( 'PATCH', '/editions/de', array( 'address' => array( 'mode' => 'root' ) ), 400, 'sitechorus_root_address_not_main' ),
			array( 'PATCH', '/editions/it', array( 'name' => 'Italian' ), 404, 'sitechorus_edition_not_found' ),
			array( 'POST', '/editions/en/hide', null, 400, 'sitechorus_main_edition_must_be_live' ),
			array( 'POST', '/editions/reorder', array( 'editions' => array( 'de', 'en' ) ), 400, 'sitechorus_invalid_order' ),
		);

		foreach ( $cases as $case ) {
			$this->assert_error( $this->api( $case[0], $case[1], array(), $case[2] ), $case[3], $case[4] );
		}

		$validation = $this->assert_error(
			$this->api(
				'POST',
				'/editions',
				array(),
				array(
					'id'       => 'Bad ID',
					'language' => '',
					'locale'   => 'x',
					'name'     => 'X',
				)
			),
			400,
			'sitechorus_invalid_edition_id'
		);
		$this->assertGreaterThan( 1, count( $validation['data']['details']['errors'] ), 'Every problem is listed.' );

		$this->assert_error( $this->api( 'DELETE', '/editions/en', array( 'reassign_to' => 'de' ) ), 409, 'sitechorus_main_edition_delete_refused' );
		$this->assert_error( $this->api( 'DELETE', '/editions/de' ), 409, 'sitechorus_edition_has_content' );
		$this->assert_error( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'de' ) ), 400, 'sitechorus_reassign_to_same' );
		$this->assert_error(
			$this->api(
				'DELETE',
				'/editions/de',
				array(
					'reassign_to'    => 'fr',
					'delete_content' => 'true',
				)
			),
			400,
			'sitechorus_delete_options_conflict'
		);
		$this->assert_error( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'it' ) ), 404, 'sitechorus_edition_not_found' );

		$this->api( 'PATCH', '/editions/fr', array(), array( 'fallback_edition' => 'de' ) );
		$this->assert_error( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'en' ) ), 409, 'sitechorus_edition_is_fallback' );
	}

	public function test_content_and_group_refusals_come_back_with_their_documented_codes(): void {
		$loose      = self::factory()->post->create();
		$page       = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$attachment = self::factory()->attachment->create();
		$category   = self::factory()->category->create();
		$other      = array( self::factory()->post->create(), self::factory()->post->create() );
		$this->api( 'POST', '/groups', array(), $this->members( 'post', $other[0], $other[1], 'fr' ) );

		$groups = array(
			array( $this->members( 'post', $loose, $page ), 409, 'sitechorus_group_type_mismatch' ),
			array( $this->members( 'post', $this->english, $other[0] ), 409, 'sitechorus_groups_would_merge' ),
			array( $this->members( 'post', $this->english, $loose ), 409, 'sitechorus_edition_taken' ),
			array( $this->members( 'post', $loose, $this->german, 'fr' ), 409, 'sitechorus_object_linked' ),
			array( $this->members( 'post', $loose, $attachment ), 409, 'sitechorus_type_not_translatable' ),
			array( $this->members( 'post', $loose, 999999 ), 404, 'sitechorus_object_not_found' ),
			array( $this->members( 'post', $loose, $loose ), 400, 'sitechorus_duplicate_member' ),
			array(
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => $loose,
						),
					),
				),
				400,
				'sitechorus_link_needs_two',
			),
			array(
				array(
					'members' => array(
						array(
							'kind' => 'post',
							'id'   => $loose,
						),
						array(
							'kind' => 'term',
							'id'   => $category,
						),
					),
				),
				409,
				'sitechorus_group_type_mismatch',
			),
			array(
				array(
					'members' => array(
						array(
							'kind' => 'page',
							'id'   => $loose,
						),
					),
				),
				400,
				'sitechorus_invalid_parameter',
			),
		);

		foreach ( $groups as $case ) {
			$this->assert_error( $this->api( 'POST', '/groups', array(), $case[0] ), $case[1], $case[2] );
		}

		$this->assert_error( $this->api( 'DELETE', "/groups/{$this->group}/members/post/{$loose}" ), 404, 'sitechorus_not_in_group' );
		$this->assert_error( $this->api( 'DELETE', "/groups/{$this->group}/members/post/{$other[0]}" ), 404, 'sitechorus_not_in_group' );

		$copy = "/content/post/{$this->english}/translations";
		$this->assert_error( $this->api( 'POST', $copy, array(), array( 'edition' => 'de' ) ), 409, 'sitechorus_edition_taken' );
		$this->assert_error( $this->api( 'POST', $copy, array(), array( 'edition' => 'it' ) ), 404, 'sitechorus_edition_not_found' );
		$this->assert_error(
			$this->api(
				'POST',
				$copy,
				array(),
				array(
					'edition' => 'fr',
					'method'  => 'translate',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assert_error(
			$this->api(
				'POST',
				$copy,
				array(),
				array(
					'edition' => 'fr',
					'method'  => 'translate',
					'source'  => 'babelfish',
				)
			),
			404,
			'sitechorus_source_not_found'
		);
		$this->assert_error(
			$this->api(
				'POST',
				$copy,
				array(),
				array(
					'edition' => 'fr',
					'status'  => 'pending',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assert_error( $this->api( 'POST', $copy, array(), array() ), 400, 'sitechorus_invalid_parameter' );
		$this->assert_error(
			$this->api(
				'POST',
				"/content/term/{$category}/translations",
				array(),
				array(
					'edition' => 'de',
					'method'  => 'translate',
				)
			),
			400,
			'sitechorus_invalid_parameter'
		);
		$this->assert_error( $this->api( 'POST', "/content/post/{$attachment}/translations", array(), array( 'edition' => 'de' ) ), 409, 'sitechorus_type_not_translatable' );
		$this->assert_error( $this->api( 'POST', '/content/post/999999/translations', array(), array( 'edition' => 'de' ) ), 404, 'sitechorus_object_not_found' );
	}

	public function test_settings_refusals_come_back_with_their_documented_codes(): void {
		$this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'colour' => 'red' ) ), 400, 'sitechorus_unknown_field' );
		$this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'delete_data_on_uninstall' => 'yes' ) ), 400, 'sitechorus_invalid_setting' );
		$this->assert_error( $this->api( 'PATCH', '/settings', array(), array( 'translatable_post_types' => array( 'post', 'attachment' ) ) ), 400, 'sitechorus_type_not_translatable' );
	}

	public function test_errors_wordpress_raises_get_sitechorus_codes(): void {
		$request = new WP_REST_Request( 'POST', '/sitechorus/v1/groups' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{"members": [' );
		$this->assertSame( 'sitechorus_invalid_json', $this->dispatch_error_code( $request ) );

		$this->assertSame( 'sitechorus_route_not_found', $this->dispatch_error_code( new WP_REST_Request( 'GET', '/sitechorus/v1/nothing-here' ) ) );
		$this->assertSame( 'sitechorus_route_not_found', $this->dispatch_error_code( new WP_REST_Request( 'PUT', '/sitechorus/v1/editions/de/nothing-here' ) ) );

		// Failed logins and expired nonces never reach a route; WordPress answers them in serve_request().
		$failed = RestApi::map_dispatch_error( rest_convert_error_to_response( new WP_Error( 'incorrect_password', 'Wrong.', array( 'status' => 401 ) ) ), $this->server, new WP_REST_Request( 'GET', '/sitechorus/v1/me' ) );
		$this->assertSame( 'sitechorus_authentication_failed', $failed->get_data()['code'] );
		$this->assertSame( 401, $failed->get_status() );
		$this->assertSame( 'incorrect_password', $failed->get_data()['data']['details']->wordpress_code );

		$nonce = RestApi::map_dispatch_error( rest_convert_error_to_response( new WP_Error( 'rest_cookie_invalid_nonce', 'Cookie check failed', array( 'status' => 403 ) ) ), $this->server, new WP_REST_Request( 'GET', '/sitechorus/v1/me' ) );
		$this->assertSame( 'sitechorus_invalid_nonce', $nonce->get_data()['code'] );

		// Other namespaces keep WordPress's codes.
		$core = RestApi::map_dispatch_error( rest_convert_error_to_response( new WP_Error( 'incorrect_password', 'Wrong.', array( 'status' => 401 ) ) ), $this->server, new WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( 'incorrect_password', $core->get_data()['code'] );
	}

	/**
	 * Dispatch a request as serve_request() does and return the error code.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function dispatch_error_code( WP_REST_Request $request ): string {
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $this->server->dispatch( $request ) ), $this->server, $request );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );

		return (string) $this->data( $response )['code'];
	}
}
