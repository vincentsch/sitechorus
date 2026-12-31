<?php
/**
 * List cursors and API callers.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Api;

use SiteChorus\Api\Caller;
use SiteChorus\Api\Cursor;
use SiteChorus\Api\Route;
use SiteChorus\Api\Routes;
use SiteChorus\Api\Scope;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class CursorAndCallerTest extends TestCase {

	public function test_a_cursor_round_trips_and_is_opaque_url_safe_text(): void {
		$cursor = Cursor::encode(
			'content',
			array(
				'kind' => 'term',
				'id'   => 42,
			)
		);

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $cursor );
		$this->assertSame(
			array(
				'kind' => 'term',
				'id'   => 42,
			),
			Cursor::decode( $cursor, 'content', array( 'kind', 'id' ) )
		);
	}

	public function test_a_cursor_holds_a_long_title_in_any_script(): void {
		$title  = str_repeat( 'Ремонт квартиры под ключ ', 10 );
		$cursor = Cursor::encode( 'seo_titles', array( 'title' => $title ) );

		$this->assertSame( array( 'title' => $title ), Cursor::decode( $cursor, 'seo_titles', array( 'title' ) ) );
	}

	public function test_a_cursor_holds_a_title_of_several_hundred_characters_in_any_script(): void {
		foreach ( array( str_repeat( 'Ремонт квартиры под ключ ', 24 ), str_repeat( '東京の古い家を直す方法と費用', 60 ), str_repeat( 'Type 1/type 2 ', 200 ) ) as $title ) {
			$cursor = Cursor::encode( 'seo_titles', array( 'title' => $title ) );

			$this->assertSame( array( 'title' => $title ), Cursor::decode( $cursor, 'seo_titles', array( 'title' ) ), mb_substr( $title, 0, 20 ) );
		}
	}

	/**
	 * @dataProvider invalid_cursors
	 */
	public function test_a_cursor_of_another_list_or_garbage_is_refused( string $cursor ): void {
		try {
			Cursor::decode( $cursor, 'content', array( 'kind', 'id' ) );
			$this->fail( 'The cursor was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_invalid_cursor', $error->error_code );
		}
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function invalid_cursors(): array {
		return array(
			'other list'  => array( Cursor::encode( 'activity', array( 'before' => 3 ) ) ),
			'missing key' => array( Cursor::encode( 'content', array( 'kind' => 'post' ) ) ),
			'not base64'  => array( 'not a cursor!' ),
			'not json'    => array( rtrim( strtr( base64_encode( 'hello' ), '+/', '-_' ), '=' ) ),
			'empty'       => array( '' ),
		);
	}

	public function test_a_wordpress_login_holds_every_scope_and_a_token_only_its_own(): void {
		$login = Caller::wordpress_login( 5, Caller::METHOD_APPLICATION_PASSWORD );

		$this->assertTrue( $login->has_scope( Scope::Manage ) );
		$this->assertSame( array( 'read', 'write', 'translate', 'manage' ), $login->scopes() );
		$this->assertSame( 'user:5', $login->idempotency_owner() );
		$this->assertSame( Actor::CHANNEL_API, $login->actor()->channel );
		$this->assertFalse( $login->actor()->trusted );
		$this->assertSame( Actor::CHANNEL_ADMIN, Caller::wordpress_login( 5, Caller::METHOD_COOKIE )->actor()->channel, 'A cookie login acts from wp-admin.' );

		$token = Caller::token( 5, array( 'read', 'unknown' ), 'sitechorus-cli', '01JC0000000000000000000000' );

		$this->assertTrue( $token->has_scope( Scope::Read ) );
		$this->assertFalse( $token->has_scope( Scope::Write ) );
		$this->assertSame( array( 'read' ), $token->scopes() );
		$this->assertSame( 'user:5:connection:01JC0000000000000000000000', $token->idempotency_owner(), 'Keys from token requests belong to the connection.' );
		$this->assertSame( 'sitechorus-cli', $token->actor()->client );
		$this->assertSame( '01JC0000000000000000000000', $token->actor()->connection );
		$this->assertNull( $login->token_scopes() );
		$this->assertSame( array( 'read' ), $token->token_scopes() );

		$personal = Caller::token( 5, array( 'read' ), '', '01JC0000000000000000000001', 1_800_000_000 );
		$this->assertSame( '01JC0000000000000000000001', $personal->actor()->connection, 'Personal access tokens record their connection too.' );
		$this->assertSame( '', $personal->actor()->client );
		$this->assertSame( 1_800_000_000, $personal->expires_at );
		$this->assertTrue( $personal->is_token() );

		$anonymous = Caller::anonymous();
		$this->assertFalse( $anonymous->is_logged_in() );
		$this->assertFalse( $anonymous->has_scope( Scope::Read ) );
		$this->assertSame( array(), $anonymous->scopes() );
	}

	public function test_routes_become_wordpress_patterns_and_arguments(): void {
		$routes = array();
		foreach ( Routes::all() as $route ) {
			$routes[ $route->method . ' ' . $route->path ] = $route;
		}

		$this->assertSame( '/editions/(?P<id>[a-z0-9]+(?:-[a-z0-9]+)*)', $routes['GET /editions/{id}']->wordpress_path() );
		$this->assertSame( '/groups/(?P<group>[0-9A-Za-z]{26})/members/(?P<kind>post|term)/(?P<id>[1-9][0-9]*)', $routes['DELETE /groups/{group}/members/{kind}/{id}']->wordpress_path() );
		$this->assertSame( '/openapi\.json', $routes['GET /openapi.json']->wordpress_path() );

		$delete = $routes['DELETE /editions/{id}']->wordpress_args();
		$this->assertSame( 'boolean', $delete['dry_run']['type'] );
		$this->assertFalse( $delete['dry_run']['default'] );
		$this->assertTrue( $delete['id']['required'] );
		$this->assertArrayHasKey( 'reassign_to', $delete );

		$list = $routes['GET /content']->wordpress_args();
		$this->assertArrayNotHasKey( 'dry_run', $list );
		$this->assertSame( 200, $list['limit']['maximum'] );
		$this->assertSame( 50, $list['limit']['default'] );

		$this->assertTrue( $routes['GET /']->is_public() );
		$this->assertFalse( $routes['GET /me']->is_public() );
		$this->assertInstanceOf( Route::class, $routes['GET /openapi.json'] );
	}
}
