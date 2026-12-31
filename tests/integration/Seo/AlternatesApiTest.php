<?php
/**
 * `GET /seo/alternates` and the report behind it and WP-CLI.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Api\RestApi;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\PageReport;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\OpenApiContract;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class AlternatesApiTest extends SearchEngineTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;

		$wp_rest_server = null;
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		remove_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Ask the API as a user, and check the answer against the OpenAPI document.
	 *
	 * @param string $url     Address to report on.
	 * @param int    $user_id User, the administrator when 0.
	 * @return WP_REST_Response
	 */
	private function ask( string $url, int $user_id = 0, array $more = array() ): WP_REST_Response {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( 0 === $user_id ? $this->admin : $user_id );
		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();

		$request = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/seo/alternates' );
		$request->set_query_params( array( 'url' => $url ) + $more );

		$response = rest_ensure_response( rest_get_server()->dispatch( $request ) );
		$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
		$this->assertSame( array(), OpenApiContract::response_problems( 'GET', $request->get_route(), $response->get_status(), $response->get_data() ), (string) wp_json_encode( $response->get_data() ) );

		return $response;
	}

	/**
	 * The report of an address, as arrays.
	 *
	 * @param string $url Address.
	 * @return array<string,mixed>
	 */
	private function report( string $url ): array {
		$response = $this->ask( $url );
		$data     = json_decode( (string) wp_json_encode( $response->get_data() ), true );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );

		return $data;
	}

	public function test_a_translated_post_reports_its_hreflang_links(): void {
		$this->assertSame(
			array(
				'url'             => 'http://example.org/de/tomaten-2/',
				'edition'         => 'de',
				'request'         => 'singular',
				'page'            => 1,
				'indexable'       => true,
				'reason'          => null,
				'hreflang'        => true,
				'hreflang_reason' => null,
				'canonical'       => 'http://example.org/de/tomaten-2/',
				'alternates'      => array(
					array(
						'edition'  => 'en',
						'hreflang' => 'en',
						'url'      => 'http://example.org/tomatoes-2/',
					),
					array(
						'edition'  => 'de',
						'hreflang' => 'de',
						'url'      => 'http://example.org/de/tomaten-2/',
					),
				),
				'x_default'       => 'http://example.org/tomatoes-2/',
			),
			$this->report( 'http://example.org/de/tomaten-2/' )
		);
	}

	public function test_as_public_reports_the_links_a_site_that_is_not_public_would_carry_and_writes_nothing(): void {
		update_option( 'blog_public', '0' );

		$plain = $this->report( 'http://example.org/de/tomaten-2/' );
		$this->assertFalse( $plain['indexable'] );
		$this->assertSame( 'blog_not_public', $plain['reason'] );
		$this->assertSame( array(), $plain['alternates'] );
		$this->assertNull( $plain['x_default'] );

		$response = $this->ask( 'http://example.org/de/tomaten-2/', 0, array( 'as_public' => 'true' ) );
		$public   = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $public['indexable'] );
		$this->assertSame( array( 'http://example.org/tomatoes-2/', 'http://example.org/de/tomaten-2/' ), array_column( $public['alternates'], 'url' ) );
		$this->assertSame( 'http://example.org/tomatoes-2/', $public['x_default'] );
		$this->assertSame( 'http://example.org/de/tomaten-2/', $public['canonical'] );

		$this->assertSame( '0', (string) get_option( 'blog_public' ), 'Nothing is written.' );
		$this->assertFalse( has_filter( 'pre_option_blog_public' ), 'The site reads as not public again right after.' );

		// WP-CLI's --as-public is the same report.
		$this->assertSame( $public, ( new PageReport() )->for_url( Actor::command_line(), 'http://example.org/de/tomaten-2/', true ) );
		$this->assertSame( '0', (string) get_option( 'blog_public' ) );

		update_option( 'blog_public', '1' );
	}

	public function test_later_pages_date_and_search_pages_do_not_take_part_without_being_called_non_indexable(): void {
		$author = self::factory()->user->create( array( 'user_nicename' => 'gardener' ) );
		wp_update_post(
			array(
				'ID'          => $this->ids['post_de_1'],
				'post_author' => $author,
			)
		);

		$this->assertSame(
			array(
				'url'             => 'http://example.org/de/tagebuch/page/2/',
				'edition'         => 'de',
				'request'         => 'posts_page',
				'page'            => 2,
				'indexable'       => true,
				'reason'          => null,
				'hreflang'        => false,
				'hreflang_reason' => 'paginated',
				'canonical'       => 'http://example.org/de/tagebuch/page/2/',
				'alternates'      => array(),
				'x_default'       => null,
			),
			$this->report( 'http://example.org/de/tagebuch/page/2/' )
		);

		// The author wrote only a German post: their English archive is not indexable, so there is nothing to list.
		$report = $this->report( 'http://example.org/de/author/gardener/' );
		$this->assertSame( array( 'author', true, null, false, 'no_counterparts' ), array( $report['request'], $report['indexable'], $report['reason'], $report['hreflang'], $report['hreflang_reason'] ) );

		$report = $this->report( 'http://example.org/2026/01/' );
		$this->assertSame( array( 'date', true, false, 'request_type' ), array( $report['request'], $report['indexable'], $report['hreflang'], $report['hreflang_reason'] ) );

		$report = $this->report( 'http://example.org/de/?s=tomaten' );
		$this->assertSame( array( 'search', false, 'search', false, 'request_type', null ), array( $report['request'], $report['indexable'], $report['reason'], $report['hreflang'], $report['hreflang_reason'], $report['canonical'] ) );
	}

	public function test_an_author_with_posts_in_both_languages_lists_both_archives_on_page_one(): void {
		$author = self::factory()->user->create(
			array(
				'user_nicename' => 'gardener',
				'role'          => 'author',
			)
		);

		foreach ( array( 'post_en_1', 'post_de_1', 'post_en_2', 'post_de_2', 'french' ) as $key ) {
			wp_update_post(
				array(
					'ID'          => $this->ids[ $key ],
					'post_author' => $author,
				)
			);
		}

		$both = array(
			array(
				'edition'  => 'en',
				'hreflang' => 'en',
				'url'      => 'http://example.org/author/gardener/',
			),
			array(
				'edition'  => 'de',
				'hreflang' => 'de',
				'url'      => 'http://example.org/de/author/gardener/',
			),
		);

		foreach ( array( 'http://example.org/author/gardener/', 'http://example.org/de/author/gardener/' ) as $url ) {
			$report = $this->report( $url );

			$this->assertSame( array( 'author', 1, true, null, true, null ), array( $report['request'], $report['page'], $report['indexable'], $report['reason'], $report['hreflang'], $report['hreflang_reason'] ), $url );
			// The hidden French archive never appears, also not for the administrator, who may see French.
			$this->assertSame( $both, $report['alternates'], $url );
			$this->assertSame( 'http://example.org/author/gardener/', $report['x_default'], $url );

			$head  = $this->head( $url );
			$links = self::hreflang( $head );
			$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $links ), $url );
		}

		// A visitor gets the same links.
		wp_set_current_user( 0 );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( self::hreflang( $this->head( 'http://example.org/de/author/gardener/' ) ) ) );

		// Page 2 and later stay out, like every archive's.
		update_option( 'posts_per_page', 1 );
		$report = $this->report( 'http://example.org/de/author/gardener/page/2/' );
		$this->assertSame( array( 'author', 2, false, 'paginated' ), array( $report['request'], $report['page'], $report['hreflang'], $report['hreflang_reason'] ) );
		$this->assertSame( array(), self::hreflang( $this->head( 'http://example.org/de/author/gardener/page/2/' ) ) );
	}

	public function test_a_page_with_a_password_reports_its_reason(): void {
		$this->protect( 'post_de_2', 'garlic' );

		$report = $this->report( 'http://example.org/de/tomaten-2/' );
		$this->assertSame( array( false, 'password_protected', false, 'not_indexable' ), array( $report['indexable'], $report['reason'], $report['hreflang'], $report['hreflang_reason'] ) );
		$this->assertSame( 'http://example.org/de/tomaten-2/', $report['canonical'] );
		$this->assertSame( array(), $report['alternates'] );

		$english = $this->report( 'http://example.org/tomatoes-2/' );
		$this->assertSame( array( true, null, false, 'no_counterparts' ), array( $english['indexable'], $english['reason'], $english['hreflang'], $english['hreflang_reason'] ) );
	}

	public function test_it_agrees_with_the_head_of_every_page(): void {
		update_option( 'posts_per_page', 1 );
		$this->protect( 'post_de_3', 'garlic' );

		foreach ( array(
			'http://example.org/',
			'http://example.org/de/',
			'http://example.org/tomatoes-1/',
			'http://example.org/tomatoes-3/',
			'http://example.org/de/tomaten-3/',
			'http://example.org/de/ueber-uns/team/',
			'http://example.org/product/spade/',
			'http://example.org/blog/',
			'http://example.org/de/tagebuch/',
			'http://example.org/de/tagebuch/page/2/',
			'http://example.org/category/garden/',
			'http://example.org/de/category/garten/page/2/',
			'http://example.org/de/category/vorraete/',
			'http://example.org/category/preserves/',
			'http://example.org/products/',
			'http://example.org/de/products/',
			'http://example.org/2026/01/',
			'http://example.org/?s=tomatoes',
		) as $url ) {
			$report = $this->report( $url );
			$head   = $this->head( $url );
			$links  = self::hreflang( $head );
			$x      = $links['x-default'] ?? null;
			unset( $links['x-default'] );

			$this->assertSame( array_column( $report['alternates'], 'url', 'hreflang' ), $links, $url );
			$this->assertSame( $report['x_default'], $x, $url );
			$this->assertSame( null === $report['canonical'] ? array() : array( $report['canonical'] ), self::canonicals( $head ), $url );
			$this->assertSame( ! $report['indexable'] && in_array( $report['reason'], array( 'stand_in', 'no_own_content', 'hidden_edition', 'search' ), true ), str_contains( $head, 'noindex' ), $url );
		}
	}

	public function test_addresses_that_are_no_page_of_the_site_are_not_found(): void {
		foreach ( array(
			'https://elsewhere.example/tomatoes-2/'  => null,
			'http://example.org/no-such-page/'       => null,
			'http://example.org/feed/'               => null,
			'http://example.org/wp-sitemap.xml'      => null,
			'http://example.org/wp-json/wp/v2/posts' => null,
			'http://example.org/?rest_route=/'       => null,
			'http://example.org/wp-admin/'           => null,
			'not an address'                         => null,
			// An English post under the German prefix redirects to its own address.
			'http://example.org/de/tomatoes-2/'      => 'http://example.org/tomatoes-2/',
		) as $url => $redirect ) {
			$response = $this->ask( $url );
			$data     = json_decode( (string) wp_json_encode( $response->get_data() ), true );

			$this->assertSame( 404, $response->get_status(), $url );
			$this->assertSame( 'sitechorus_url_not_found', $data['code'], $url );
			$this->assertSame( $redirect, $data['data']['details']['redirect'], $url );
			$this->assertArrayHasKey( 'next_step', $data['data'] );
		}
	}

	public function test_the_request_is_left_as_it_was(): void {
		$state  = static fn (): array => array( home_url( '/' ), CurrentRequest::edition()->id, RequestContext::is_front(), $_SERVER['REQUEST_URI'] ?? null, $GLOBALS['wp_query'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared, never used.
		$before = $state();

		$this->report( 'http://example.org/de/tomaten-2/' );

		$this->assertSame( $before, $state() );
		$this->assertNull( RequestContext::page_run_viewer() );
	}

	public function test_hidden_editions_are_reported_only_to_people_who_may_see_them(): void {
		$report = $this->report( 'http://example.org/fr/tomates/' );
		$this->assertSame( array( 'fr', false, 'hidden_edition', 'not_indexable' ), array( $report['edition'], $report['indexable'], $report['reason'], $report['hreflang_reason'] ) );

		// French never appears in the hreflang links of its English original.
		$this->assertSame( array( 'en', 'de' ), array_column( $this->report( 'http://example.org/tomatoes-1/' )['alternates'], 'edition' ) );

		// The trusted command line sees it too.
		$this->assertSame( 'hidden_edition', ( new PageReport() )->for_url( Actor::command_line(), 'http://example.org/fr/tomates/' )['reason'] );

		// Someone who may not translate may not ask.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertSame( 403, $this->ask( 'http://example.org/tomatoes-1/', $author )->get_status() );

		try {
			( new PageReport() )->for_url( Actor::user( $author ), 'http://example.org/tomatoes-1/' );
			$this->fail( 'Reading content needs the translate capability.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden', $error->error_code );
		}
	}
}
