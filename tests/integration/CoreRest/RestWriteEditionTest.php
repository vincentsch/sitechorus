<?php
/**
 * Core REST writes without a language of their own, in the language a site names.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\CoreRest;

use SiteChorus\Content\ObjectRef;
use SiteChorus\CoreRest\RestWriteEdition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\RequestsTestCase;
use stdClass;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

final class RestWriteEditionTest extends RequestsTestCase {

	/**
	 * What the filter was asked, oldest first.
	 *
	 * @var list<array{route:string,user:int}>
	 */
	private array $asked = array();

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
		$this->asked = array();
	}

	public function tear_down(): void {
		unset( $GLOBALS['wp_rest_application_password_uuid'] );

		parent::tear_down();
	}

	/**
	 * Answer the filter, and record each time it is asked.
	 *
	 * @param callable(WP_REST_Request,WP_User):mixed $answer Answer for a request and its user.
	 */
	private function answer( callable $answer ): void {
		add_filter(
			'sitechorus_rest_edition',
			function ( $edition, WP_REST_Request $request, WP_User $user ) use ( $answer ) {
				$this->asked[] = array(
					'route' => $request->get_route(),
					'user'  => $user->ID,
				);

				return $answer( $request, $user );
			},
			10,
			3
		);
	}

	/**
	 * Dispatch a core REST request as if it arrived at an address.
	 *
	 * @param string              $method  Method.
	 * @param string              $route   Route.
	 * @param array<string,mixed> $params  Parameters.
	 * @param string              $address Address it arrived at; by default the route below `/wp-json/` at the root.
	 */
	private function rest( string $method, string $route, array $params = array(), string $address = '' ): WP_REST_Response {
		$address = '' === $address ? 'http://' . WP_TESTS_DOMAIN . '/wp-json' . $route : $address;
		$query   = (string) wp_parse_url( $address, PHP_URL_QUERY );
		CurrentRequest::detect( (string) wp_parse_url( $address, PHP_URL_HOST ), (string) wp_parse_url( $address, PHP_URL_PATH ) . ( '' === $query ? '' : '?' . $query ) );

		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * Language of the post a response created.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function post_edition( WP_REST_Response $response ): string {
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$ref = ObjectRef::post( (int) $response->get_data()['id'] );
		$this->assertSame( $this->edition_of( $ref ), $this->index_row( $ref )['edition'] ?? null );

		return $this->edition_of( $ref );
	}

	/**
	 * Language of the term a response created.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function term_edition( WP_REST_Response $response ): string {
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$ref = ObjectRef::term( (int) $response->get_data()['id'] );
		$this->assertSame( $this->edition_of( $ref ), $this->index_row( $ref )['edition'] ?? null );

		return $this->edition_of( $ref );
	}

	/**
	 * Outside a request, new objects get the main language again.
	 */
	private function assert_nothing_entered(): void {
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/' );

		$this->assertSame( 'en', EditionContext::for_new_object( new EditionRegistry() ), 'No request left a language entered.' );
	}

	/**
	 * Add German (Austria) at /at/.
	 */
	private function add_austria(): void {
		$this->add_edition(
			'de-at',
			'German (Austria)',
			true,
			array(
				'language'         => 'de-AT',
				'locale'           => 'de_AT',
				'address'          => array(
					'mode'   => 'prefix',
					'prefix' => 'at',
				),
				'fallback_edition' => 'de',
			)
		);
	}

	public function test_posts_and_terms_created_without_a_prefix_get_the_named_language(): void {
		$this->answer( static fn (): string => 'de' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		$this->assertSame(
			'de',
			$this->post_edition(
				$this->rest(
					'POST',
					'/wp/v2/posts',
					array(
						'title'  => 'Apfelkuchen',
						'status' => 'publish',
					)
				)
			)
		);
		$this->assertSame( 'de', $this->post_edition( $this->rest( 'POST', '/wp/v2/pages', array( 'title' => 'Impressum' ) ) ) );
		$this->assertSame( 'de', $this->term_edition( $this->rest( 'POST', '/wp/v2/categories', array( 'name' => 'Kuchen' ) ) ) );
		$this->assertSame( 'de', $this->term_edition( $this->rest( 'POST', '/wp/v2/tags', array( 'name' => 'Hefe' ) ) ) );
		$this->assertSame( 'de', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Zwetschgendatschi' ), 'http://' . WP_TESTS_DOMAIN . '/?rest_route=/wp/v2/posts' ) ) );

		$this->assertSame( array( '/wp/v2/posts', '/wp/v2/pages', '/wp/v2/categories', '/wp/v2/tags', '/wp/v2/posts' ), array_column( $this->asked, 'route' ) );
		$this->assertSame( array( $editor ), array_values( array_unique( array_column( $this->asked, 'user' ) ) ) );
		$this->assert_nothing_entered();
	}

	public function test_a_user_the_filter_names_austria_for_creates_an_austrian_draft(): void {
		$this->add_austria();
		$publisher = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->answer( static fn ( WP_REST_Request $request, WP_User $user ): ?string => $publisher === $user->ID ? 'de-at' : null );

		wp_set_current_user( $publisher );
		$draft = $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Mahlgrad für Espresso' ) );

		$this->assertSame( 'de-at', $this->post_edition( $draft ) );
		$this->assertSame( 'draft', get_post_status( (int) $draft->get_data()['id'] ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Grind size for espresso' ) ) ) );
		$this->assert_nothing_entered();
	}

	public function test_an_application_password_can_stand_for_a_language(): void {
		$this->add_austria();
		$austria = wp_generate_uuid4();

		add_filter(
			'sitechorus_rest_edition',
			static function ( $edition ) use ( $austria ) {
				$languages = array( $austria => 'de-at' );
				$password  = rest_get_authenticated_app_password();

				return null === $edition && is_string( $password ) ? ( $languages[ $password ] ?? null ) : $edition;
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$GLOBALS['wp_rest_application_password_uuid'] = $austria;
		$this->assertSame( 'de-at', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Wiener Melange' ) ) ) );

		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
		$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Flat white' ) ) ) );

		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Cortado' ) ) ) );
	}

	/**
	 * Answers that name no language the user may write in.
	 *
	 * @return array<string,array{mixed}>
	 */
	public static function ignored_answers(): array {
		return array(
			'an unknown language'             => array( 'nl' ),
			'a language in capitals'          => array( 'DE' ),
			'a prefix instead of an ID'       => array( '/de/' ),
			'a hidden language for an author' => array( 'fr' ),
			'an empty string'                 => array( '' ),
			'a number'                        => array( 7 ),
			'a list'                          => array( array( 'de' ) ),
			'true'                            => array( true ),
			'an object'                       => array( new stdClass() ),
		);
	}

	/**
	 * @dataProvider ignored_answers
	 */
	public function test_answers_that_name_no_allowed_language_leave_the_main_language( mixed $answer ): void {
		$this->add_hidden_french();
		$this->answer( static fn (): mixed => $answer );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Rye bread' ) ) ) );
		$this->assertCount( 1, $this->asked );
		$this->assert_nothing_entered();
	}

	public function test_a_hidden_language_is_named_for_users_who_may_see_hidden_languages(): void {
		$this->add_hidden_french();
		$this->answer( static fn (): string => 'fr' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 'fr', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Pain de seigle' ) ) ) );
		$this->assertSame( 'fr', $this->term_edition( $this->rest( 'POST', '/wp/v2/categories', array( 'name' => 'Boulangerie' ) ) ) );
		$this->assert_nothing_entered();
	}

	public function test_wordpress_still_refuses_users_who_may_not_create(): void {
		$this->answer( static fn (): string => 'de' );

		foreach ( array( '', 'subscriber' ) as $role ) {
			$this->as_role(
				$role,
				function () use ( $role ): void {
					$post = $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Roggenbrot' ) );
					$this->assertSame( 'rest_cannot_create', $post->get_data()['code'] ?? null, $role );
					$this->assertContains( $post->get_status(), array( 401, 403 ), $role );
				}
			);
		}

		$this->as_role(
			'author',
			function (): void {
				$term = $this->rest( 'POST', '/wp/v2/categories', array( 'name' => 'Brot' ) );
				$this->assertSame( 'rest_cannot_create', $term->get_data()['code'] ?? null );
			}
		);

		$this->assertSame(
			array(),
			get_posts(
				array(
					'title'       => 'Roggenbrot',
					'post_status' => 'any',
				)
			)
		);
		$this->assertFalse( get_term_by( 'name', 'Brot', 'category' ) );
		$this->assertCount( 3, $this->asked, 'The filter is asked before WordPress checks the user.' );
		$this->assert_nothing_entered();
	}

	public function test_a_write_under_a_prefix_or_domain_ignores_the_filter(): void {
		$this->add_austria();
		$this->answer( static fn (): string => 'de-at' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 'de', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Roggenbrot' ), 'http://example.org/de/wp-json/wp/v2/posts' ) ) );
		$this->assertSame( 'de', $this->term_edition( $this->rest( 'POST', '/wp/v2/categories', array( 'name' => 'Brot' ), 'http://example.org/de/?rest_route=/wp/v2/categories' ) ) );

		$this->set_address(
			'de',
			array(
				'mode'   => 'domain',
				'domain' => 'example.de',
			)
		);
		$this->assertSame( 'de', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Brezel' ), 'http://example.de/wp-json/wp/v2/posts' ) ) );

		$this->assertSame( array(), $this->asked );
		$this->assert_nothing_entered();
	}

	public function test_an_update_never_moves_an_object(): void {
		$post_id = $this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$term_id = $this->term_in( 'en', 'category', array( 'name' => 'Baking' ) );
		$this->answer( static fn (): string => 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$post = $this->rest( 'POST', '/wp/v2/posts/' . $post_id, array( 'title' => 'Roggenbrot' ) );
		$term = $this->rest( 'POST', '/wp/v2/categories/' . $term_id, array( 'name' => 'Backen' ) );
		$put  = $this->rest( 'PUT', '/wp/v2/posts/' . $post_id, array( 'title' => 'Roggenbrot' ) );

		foreach ( array( $post, $term, $put ) as $response ) {
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		}
		$this->assertSame( 'Roggenbrot', get_the_title( $post_id ) );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( $post_id ) ) );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::term( $term_id ) ) );
		$this->assertSame( array(), $this->asked );
		$this->assert_nothing_entered();
	}

	public function test_the_filter_is_asked_once_per_creating_request_and_for_nothing_else(): void {
		$post_id = $this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->answer( static fn (): ?string => null );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		$this->rest( 'GET', '/wp/v2/posts' );
		$this->rest( 'GET', '/wp/v2/posts/' . $post_id );
		$this->rest( 'GET', '/wp/v2/categories' );
		$this->rest( 'HEAD', '/wp/v2/posts' );

		// WordPress's autosave controller defines DOING_AUTOSAVE for the rest of the process, which would stop every later test's revisions. The autosave is answered in its place (`rest_dispatch_request`), after SiteChorus had its turn.
		$in_place_of_autosave = static fn ( mixed $result, WP_REST_Request $request ): mixed => str_ends_with( $request->get_route(), '/autosaves' ) ? new WP_REST_Response( null, 200 ) : $result;
		add_filter( 'rest_dispatch_request', $in_place_of_autosave, 10, 2 );
		$this->rest( 'POST', '/wp/v2/posts/' . $post_id . '/autosaves', array( 'title' => 'Rye bread, saved' ) );
		remove_filter( 'rest_dispatch_request', $in_place_of_autosave );

		$this->rest( 'DELETE', '/wp/v2/posts/' . $post_id );
		$this->assertSame( array(), $this->asked );

		$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Apple cake' ) ) ) );
		$this->assertSame(
			array(
				array(
					'route' => '/wp/v2/posts',
					'user'  => $editor,
				),
			),
			$this->asked
		);
	}

	public function test_the_admin_and_wp_cron_are_not_asked(): void {
		$this->answer( static fn (): string => 'de' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		set_current_screen( 'edit' );
		try {
			$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'From the admin' ) ) ) );
		} finally {
			set_current_screen( 'front' );
		}

		add_filter( 'wp_doing_cron', '__return_true' );
		try {
			$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'From WP-Cron' ) ) ) );
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
		}

		$this->assertSame( array(), $this->asked );
	}

	public function test_the_sitechorus_api_is_not_asked(): void {
		$source = $this->post_in( 'en', array( 'post_title' => 'Rye bread' ) );
		$this->add_hidden_french();
		$this->answer( static fn (): string => 'fr' );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-json/sitechorus/v1/content/post/' . $source . '/translations' );

		$request = new WP_REST_Request( 'POST', '/sitechorus/v1/content/post/' . $source . '/translations' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'edition' => 'de' ) ) );
		$copy = rest_do_request( $request );

		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( (int) $copy->get_data()['post_id'] ) ) );
		$this->assertSame( array(), $this->asked );
		$this->assert_nothing_entered();
	}

	public function test_each_request_of_a_batch_is_asked_and_a_failed_write_leaves_no_language_behind(): void {
		$this->answer( static fn ( WP_REST_Request $request ): ?string => str_starts_with( (string) $request['title'], 'Roggen' ) ? 'de' : null );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-json/batch/v1' );

		$writes = array(
			// Fails in its callback: there is no such author.
			array(
				'title'  => 'Roggenbrot',
				'author' => PHP_INT_MAX,
			),
			array( 'title' => 'Rye bread' ),
			// Refused by WordPress's permission check: a create cannot name an ID.
			array(
				'title' => 'Roggenbrötchen',
				'id'    => 1,
			),
			array( 'title' => 'Rye roll' ),
			array( 'title' => 'Roggenmischbrot' ),
		);
		$batch = new WP_REST_Request( 'POST', '/batch/v1' );
		$batch->set_body_params(
			array(
				'requests' => array_map(
					static fn ( array $body ): array => array(
						'method' => 'POST',
						'path'   => '/wp/v2/posts',
						'body'   => $body,
					),
					$writes
				),
			)
		);

		$responses = rest_do_request( $batch )->get_data()['responses'];

		$this->assertSame( array( 400, 201, 400, 201, 201 ), array_column( $responses, 'status' ) );
		$this->assertSame( 'rest_invalid_author', $responses[0]['body']['code'] );
		$this->assertSame( 'rest_post_exists', $responses[2]['body']['code'] );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( (int) $responses[1]['body']['id'] ) ), 'A failed write leaves no language for the next request.' );
		$this->assertSame( 'en', $this->edition_of( ObjectRef::post( (int) $responses[3]['body']['id'] ) ), 'A refused write leaves no language for the next request.' );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::post( (int) $responses[4]['body']['id'] ) ) );
		$this->assertSame( array_fill( 0, 5, '/wp/v2/posts' ), array_column( $this->asked, 'route' ), 'Each request of the batch is asked on its own.' );
		$this->assert_nothing_entered();
	}

	public function test_requests_inside_a_creating_request_are_asked_on_their_own(): void {
		$this->add_hidden_french();
		$this->answer(
			static fn ( WP_REST_Request $request ): ?string => array(
				'/wp/v2/posts'      => 'de',
				'/wp/v2/categories' => 'fr',
			)[ $request->get_route() ] ?? null
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$inside = array();
		add_action(
			'rest_after_insert_post',
			static function () use ( &$inside ): void {
				$category = new WP_REST_Request( 'POST', '/wp/v2/categories' );
				$category->set_param( 'name', 'Gâteaux' );
				$tag = new WP_REST_Request( 'POST', '/wp/v2/tags' );
				$tag->set_param( 'name', 'Hefe' );

				$inside['category'] = (int) rest_do_request( $category )->get_data()['id'];
				$inside['tag']      = (int) rest_do_request( $tag )->get_data()['id'];
				$inside['after']    = (int) wp_insert_term( 'Backen', 'category' )['term_id'];
			}
		);

		$this->assertSame( 'de', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Apfelkuchen' ) ) ) );
		$this->assertSame( 'fr', $this->edition_of( ObjectRef::term( $inside['category'] ) ), 'The request inside names its own language.' );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $inside['tag'] ) ), 'An ignored answer keeps the language that applied already.' );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $inside['after'] ) ), 'The requests inside left only what they entered.' );
		$this->assertSame( array( '/wp/v2/posts', '/wp/v2/categories', '/wp/v2/tags' ), array_column( $this->asked, 'route' ) );
		$this->assert_nothing_entered();
	}

	public function test_a_custom_type_is_asked_at_its_own_collection(): void {
		register_post_type(
			'recipe',
			array(
				'public'         => true,
				'show_in_rest'   => true,
				'rest_base'      => 'recipes',
				'rest_namespace' => 'kitchen/v1',
			)
		);
		register_post_type(
			'kitchen_note',
			array(
				'public'       => false,
				'show_in_rest' => true,
			)
		);
		$GLOBALS['wp_rest_server'] = null;

		try {
			$this->answer( static fn (): string => 'de' );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

			$this->assertSame( 'de', $this->post_edition( $this->rest( 'POST', '/kitchen/v1/recipes', array( 'title' => 'Apfelstrudel' ) ) ) );
			$this->assertSame( 201, $this->rest( 'POST', '/wp/v2/kitchen_note', array( 'title' => 'Shopping list' ) )->get_status() );
			$this->assertSame( array( '/kitchen/v1/recipes' ), array_column( $this->asked, 'route' ), 'A type that is not translatable is not asked.' );
		} finally {
			unregister_post_type( 'recipe' );
			unregister_post_type( 'kitchen_note' );
			$GLOBALS['wp_rest_server'] = null;
		}
	}

	public function test_without_a_filter_nothing_changes_and_no_query_is_made(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/wp-json/wp/v2/posts' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$queries = $wpdb->num_queries;

		RestWriteEdition::enter( null, array(), $request );
		RestWriteEdition::leave( null, array(), $request );

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( 'en', $this->post_edition( $this->rest( 'POST', '/wp/v2/posts', array( 'title' => 'Apple cake' ) ) ) );
		$this->assert_nothing_entered();
	}
}
