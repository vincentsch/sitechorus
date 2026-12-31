<?php
/**
 * Base class for tests of the SiteChorus API.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Api\RestApi;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Sends requests through WordPress's REST server, as `serve_request()`
 * does (including `rest_post_dispatch`), and checks every response, and
 * every request body the API accepted, against the OpenAPI document.
 */
abstract class ApiTestCase extends EditionsTestCase {

	/**
	 * Operations exercised, `METHOD /path`.
	 *
	 * @var array<string,bool>
	 */
	protected static array $exercised = array();

	protected WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init', $this->server );
	}

	public function tear_down(): void {
		global $wp_rest_server;

		$wp_rest_server = null;
		unset( $GLOBALS['wp_rest_application_password_uuid'] );

		parent::tear_down();
	}

	/**
	 * Log in as a user with an application password, as the API sees it.
	 *
	 * @param int $user_id User ID.
	 */
	protected function login_with_application_password( int $user_id ): void {
		// WordPress offers application passwords on HTTPS and local sites; the test site is neither.
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( $user_id );
		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
	}

	/**
	 * Send a request and check the response against the OpenAPI document.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path below the namespace, such as `/editions/de`.
	 * @param array<string,mixed>       $query   Query parameters.
	 * @param array<string,mixed>|null  $body    JSON body.
	 * @param array<string,string>      $headers Headers.
	 */
	protected function api( string $method, string $path, array $query = array(), ?array $body = null, array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . RestApi::NAMESPACE . ( '/' === $path ? '' : $path ) );
		$request->set_query_params( $query );

		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return $this->send( $request, $body );
	}

	/**
	 * Send a form-encoded POST, as OAuth clients do, and check the response
	 * against the OpenAPI document.
	 *
	 * @param string               $path    Path below the namespace, such as `/oauth/token`.
	 * @param array<string,string> $fields  Form fields.
	 * @param array<string,string> $headers Headers.
	 */
	protected function form( string $path, array $fields, array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . RestApi::NAMESPACE . $path );
		$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		$request->set_body_params( $fields );
		$request->set_body( http_build_query( $fields ) );

		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return $this->send( $request, null );
	}

	/**
	 * Dispatch a request as `serve_request()` does and check the response.
	 *
	 * @param WP_REST_Request          $request Request.
	 * @param array<string,mixed>|null $body    JSON body as sent, for the request check.
	 */
	protected function send( WP_REST_Request $request, ?array $body ): WP_REST_Response {
		$method   = $request->get_method();
		$path     = $request->get_route();
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $this->server->dispatch( $request ) ), $this->server, $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );

		$problems = OpenApiContract::response_problems( $method, $request->get_route(), $response->get_status(), $response->get_data() );
		$this->assertSame( array(), $problems, "{$method} {$path} answered " . wp_json_encode( $response->get_data() ) );

		// A body the API accepted must be one the document allows; refused ones may be invalid on purpose.
		if ( null !== $body && $response->get_status() < 400 ) {
			$this->assertSame( array(), OpenApiContract::request_problems( $method, $request->get_route(), $body ) );
		}

		$route = OpenApiContract::route_for( $method, $request->get_route() );
		if ( null !== $route ) {
			self::$exercised[ $method . ' ' . $route->path ] = true;
		}

		return $response;
	}

	/**
	 * Response data as arrays.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string,mixed>
	 */
	protected function data( WP_REST_Response $response ): array {
		return json_decode( (string) wp_json_encode( $response->get_data() ), true );
	}

	/**
	 * Check a response's status and error code.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param int              $status   Expected status.
	 * @param string           $code     Expected error code.
	 * @return array<string,mixed> Error data.
	 */
	protected function assert_error( WP_REST_Response $response, int $status, string $code ): array {
		$data = $this->data( $response );

		$this->assertSame( $status, $response->get_status(), wp_json_encode( $data ) );
		$this->assertSame( $code, $data['code'] ?? null, wp_json_encode( $data ) );
		$this->assertSame( $status, $data['data']['status'] );
		$this->assertIsString( $data['message'] );

		return $data;
	}

	/**
	 * An administrator.
	 */
	protected function admin(): int {
		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}
}
