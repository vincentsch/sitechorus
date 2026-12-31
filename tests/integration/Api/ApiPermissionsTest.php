<?php
/**
 * Logins, scopes and the permission policy through the API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Api;

use SiteChorus\Api\Caller;
use SiteChorus\Api\RestApi;
use SiteChorus\Api\Routes;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Capabilities;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Error;

final class ApiPermissionsTest extends ApiTestCase {

	private int $translator;

	private int $author;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );

		add_role( 'sitechorus_test_translator', 'Translator', get_role( 'contributor' )->capabilities + array( Capabilities::TRANSLATE => true ) );

		$this->translator = self::factory()->user->create( array( 'role' => 'sitechorus_test_translator' ) );
		$this->author     = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	/**
	 * Link request body.
	 *
	 * @param int $first  First post.
	 * @param int $german Post to move to German.
	 * @return array<string,mixed>
	 */
	private function members( int $first, int $german ): array {
		return array(
			'members' => array(
				array(
					'kind' => 'post',
					'id'   => $first,
				),
				array(
					'kind'    => 'post',
					'id'      => $german,
					'edition' => 'de',
				),
			),
		);
	}

	public function test_a_translator_can_link_their_own_posts_but_not_someone_elses(): void {
		$draft     = array(
			'post_author' => $this->translator,
			'post_status' => 'draft',
		);
		$own       = self::factory()->post->create( $draft );
		$own_de    = self::factory()->post->create( $draft );
		$other     = self::factory()->post->create( $draft );
		$published = self::factory()->post->create( array( 'post_author' => $this->author ) );

		$this->login_with_application_password( $this->translator );

		$this->assertSame( 201, $this->api( 'POST', '/groups', array(), $this->members( $own, $own_de ) )->get_status() );
		$this->assertSame( 'de', $this->stored_edition( ObjectRef::post( $own_de ) ) );

		$before = $this->snapshot();
		$error  = $this->assert_error( $this->api( 'POST', '/groups', array(), $this->members( $published, $other ) ), 403, 'sitechorus_forbidden_objects' );
		$this->assertSame(
			array(
				array(
					'kind' => 'post',
					'id'   => $published,
				),
			),
			$error['data']['details']['objects']
		);
		$this->assertSame( $before, $this->snapshot(), 'Nothing changed.' );

		// Unlinking needs edit rights on the leaving member.
		wp_set_current_user( $this->admin() );
		$group = $this->data( $this->api( 'POST', '/groups', array(), $this->members( $published, $other ) ) )['group'];

		$this->login_with_application_password( $this->translator );
		$this->assert_error( $this->api( 'DELETE', "/groups/{$group}/members/post/{$published}" ), 403, 'sitechorus_forbidden_objects' );
		$this->assertSame( 200, $this->api( 'DELETE', "/groups/{$group}/members/post/{$other}" )->get_status() );
		$this->assertNull( $this->group_meta( ObjectRef::post( $other ) )['group'] );
	}

	public function test_a_translator_can_copy_into_a_draft_but_not_publish(): void {
		$source  = self::factory()->post->create( array( 'post_author' => $this->author ) );
		$private = self::factory()->post->create(
			array(
				'post_author' => $this->author,
				'post_status' => 'private',
			)
		);

		$this->login_with_application_password( $this->translator );

		$this->assert_error(
			$this->api(
				'POST',
				"/content/post/{$source}/translations",
				array(),
				array(
					'edition' => 'de',
					'status'  => 'publish',
				)
			),
			403,
			'sitechorus_forbidden'
		);

		$copy = $this->data( $this->api( 'POST', "/content/post/{$source}/translations", array(), array( 'edition' => 'de' ) ) );
		$this->assertSame( 'draft', get_post_status( (int) $copy['post_id'] ) );
		$this->assertSame( $this->translator, (int) get_post( (int) $copy['post_id'] )->post_author );

		// Someone else's private post cannot be read, so it cannot be copied.
		$this->assert_error( $this->api( 'POST', "/content/post/{$private}/translations", array(), array( 'edition' => 'de' ) ), 403, 'sitechorus_forbidden' );
	}

	public function test_a_translator_cannot_change_editions_settings_or_read_activity(): void {
		$this->login_with_application_password( $this->translator );

		$this->assertSame( array( 'en', 'de', 'fr' ), array_column( $this->data( $this->api( 'GET', '/editions' ) )['items'], 'id' ), 'Translators see hidden languages too.' );
		$this->assertArrayHasKey( 'translatable_post_types', $this->data( $this->api( 'GET', '/settings' ) ) );

		$refused = array(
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
			array( 'POST', '/editions/de/hide', null ),
			array( 'POST', '/editions/fr/launch', null ),
			array( 'POST', '/editions/reorder', array( 'editions' => array( 'de', 'en', 'fr' ) ) ),
			array( 'PATCH', '/settings', array( 'delete_data_on_uninstall' => true ) ),
		);

		$before = $this->snapshot();
		foreach ( $refused as $request ) {
			$this->assert_error( $this->api( $request[0], $request[1], array(), $request[2] ), 403, 'sitechorus_forbidden' );
		}
		$this->assert_error( $this->api( 'DELETE', '/editions/de', array( 'reassign_to' => 'en' ) ), 403, 'sitechorus_forbidden' );
		$this->assert_error( $this->api( 'GET', '/activity' ), 403, 'sitechorus_forbidden' );
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_deleting_an_edition_lists_every_object_the_user_may_not_change(): void {
		add_role(
			'sitechorus_test_manager',
			'Language manager',
			array(
				'read'               => true,
				Capabilities::MANAGE => true,
			)
		);
		$manager = self::factory()->user->create( array( 'role' => 'sitechorus_test_manager' ) );
		$post    = self::factory()->post->create();

		$this->login_with_application_password( $this->admin() );
		$this->api( 'POST', '/groups', array(), $this->members( self::factory()->post->create(), $post ) );

		$this->login_with_application_password( $manager );
		$before = $this->snapshot();
		$error  = $this->assert_error( $this->api( 'DELETE', '/editions/de', array( 'delete_content' => 'true' ) ), 403, 'sitechorus_forbidden_objects' );

		$this->assertSame(
			array(
				array(
					'kind'  => 'post',
					'id'    => $post,
					'needs' => 'delete_post',
				),
			),
			$error['data']['details']['objects']
		);
		$this->assertSame( $before, $this->snapshot() );
	}

	public function test_without_a_login_only_discovery_and_the_document_are_open(): void {
		wp_set_current_user( 0 );

		foreach ( Routes::all() as $route ) {
			if ( $route->is_public() ) {
				continue;
			}

			$path = strtr(
				$route->path,
				array(
					'{id}'      => match ( true ) {
						str_contains( $route->path, '{kind}' ), str_starts_with( $route->path, '/content/post/' ), str_starts_with( $route->path, '/media/' ), str_starts_with( $route->path, '/menus/' ), str_starts_with( $route->path, '/strings/' ) => '1',
						str_starts_with( $route->path, '/connections/' ), str_starts_with( $route->path, '/jobs/' ), str_starts_with( $route->path, '/imports/' ) => str_repeat( 'A', 26 ),
						str_starts_with( $route->path, '/sources/' ) => 'wordpress-ai',
						default => 'de',
					},
					'{kind}'    => 'post',
					'{group}'   => str_repeat( 'A', 26 ),
					'{edition}' => 'de',
				)
			);

			$this->assert_error( $this->api( $route->method, $path ), 401, 'sitechorus_authentication_required' );
		}

		$this->assertSame( 200, $this->api( 'GET', '/openapi.json' )->get_status() );
	}

	public function test_discovery_leaves_hidden_editions_out_for_callers_who_may_not_see_them(): void {
		wp_set_current_user( 0 );
		$anonymous = $this->data( $this->api( 'GET', '/' ) );
		$this->assertSame( array( 'en', 'de' ), array_column( $anonymous['editions'], 'id' ) );
		$this->assertFalse( $anonymous['authentication']['authenticated'] );
		$this->assertStringNotContainsString( 'fr', (string) wp_json_encode( array_column( $anonymous['editions'], 'url' ) ) );

		$this->login_with_application_password( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array( 'en', 'de' ), array_column( $this->data( $this->api( 'GET', '/' ) )['editions'], 'id' ) );

		$this->login_with_application_password( $this->translator );
		$editions = $this->data( $this->api( 'GET', '/' ) )['editions'];
		$this->assertSame( array( 'en', 'de', 'fr' ), array_column( $editions, 'id' ) );
		$this->assertSame( array( 'live', 'live', 'hidden' ), array_column( $editions, 'state' ) );
		$this->assertSame( array( true, false, false ), array_column( $editions, 'main' ) );
	}

	public function test_scopes_are_checked_before_the_policy_and_never_exceed_the_user(): void {
		$routes = array();
		foreach ( Routes::all() as $route ) {
			$routes[ $route->method . ' ' . $route->path ] = $route;
		}

		$admin = $this->admin();

		// A connected tool with only `read` may read, not manage.
		$reader = Caller::token( $admin, array( 'read' ), 'sitechorus-cli', '01JC0000000000000000000000' );
		$this->assertTrue( RestApi::authorize( $routes['GET /editions'], $reader ) );

		$refusal = RestApi::authorize( $routes['POST /editions'], $reader );
		$this->assertInstanceOf( WP_Error::class, $refusal );
		$this->assertSame( 'sitechorus_insufficient_scope', $refusal->get_error_code() );
		$this->assertSame( 'manage', $refusal->get_error_data()['details']->scope );

		// Every scope still stops at the user's capabilities.
		$token = Caller::token( $this->translator, array( 'read', 'write', 'translate', 'manage' ), 'sitechorus-cli', '01JC0000000000000000000001' );
		$this->assertSame( 'sitechorus_forbidden', RestApi::authorize( $routes['POST /editions'], $token )->get_error_code() );
		$this->assertTrue( RestApi::authorize( $routes['POST /groups'], $token ) );

		// A WordPress login holds every scope.
		$this->assertTrue( RestApi::authorize( $routes['DELETE /editions/{id}'], Caller::wordpress_login( $admin, Caller::METHOD_COOKIE ) ) );
		$this->assertTrue( RestApi::authorize( $routes['GET /'], Caller::anonymous() ) );
	}

	public function test_me_reports_the_login_method(): void {
		$this->login_with_application_password( $this->translator );
		$me = $this->data( $this->api( 'GET', '/me' ) );
		$this->assertSame( array( 'sitechorus_translate' ), $me['capabilities'] );
		$this->assertSame( 'application_password', $me['authentication']['method'] );

		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$GLOBALS['wp_rest_auth_cookie'] = true;

		try {
			$this->assertSame( 'cookie', $this->data( $this->api( 'GET', '/me' ) )['authentication']['method'] );
		} finally {
			unset( $GLOBALS['wp_rest_auth_cookie'] );
		}
	}
}
