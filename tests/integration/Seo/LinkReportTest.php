<?php
/**
 * `GET /seo/links` and the report behind it and WP-CLI.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Api\RestApi;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\LinkReport;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\OpenApiContract;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class LinkReportTest extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	private int $admin;

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}

		$this->add_german();

		$this->ids['with']    = $this->post_in(
			'en',
			array(
				'post_title' => 'Tomatoes',
				'post_name'  => 'tomatoes',
			)
		);
		$this->ids['with_de'] = $this->post_in(
			'de',
			array(
				'post_title' => 'Tomaten',
				'post_name'  => 'tomaten',
			)
		);
		$this->ids['alone']   = $this->post_in(
			'en',
			array(
				'post_title' => 'Only English',
				'post_name'  => 'only-english',
			)
		);
		$this->ids['own']     = $this->post_in(
			'de',
			array(
				'post_title' => 'Beete',
				'post_name'  => 'beete',
			)
		);
		$this->link( 'post', $this->ids['with'], $this->ids['with_de'] );

		$this->ids['linking'] = $this->post_in(
			'de',
			array(
				'post_title'   => 'Links',
				'post_name'    => 'links',
				'post_content' => '<p><a href="http://example.org/de/beete/">own</a> <a href="http://example.org/tomatoes/#saat">mapped</a> <a href="http://example.org/only-english/">other language</a> <a href="http://example.org/wp-content/uploads/plan.pdf">file</a> <a href="http://example.org/de/kommt-noch/">not there</a> <a href="https://elsewhere.example/de/">another site</a></p>',
			)
		);
		// Drafts and English pages do not count for German.
		$this->ids['draft']   = $this->post_in(
			'de',
			array(
				'post_title'   => 'Entwurf',
				'post_name'    => 'entwurf',
				'post_status'  => 'draft',
				'post_content' => '<p><a href="http://example.org/tomatoes/">mapped</a></p>',
			)
		);
		$this->ids['english'] = $this->post_in(
			'en',
			array(
				'post_title'   => 'English links',
				'post_name'    => 'english-links',
				'post_content' => '<p><a href="http://example.org/de/beete/">German</a></p>',
			)
		);

		( new LinkIndex() )->run_to_end();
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
	 * @param string $edition Edition ID.
	 * @param int    $user_id User, the administrator when 0.
	 * @return WP_REST_Response
	 */
	private function ask( string $edition, int $user_id = 0 ): WP_REST_Response {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		wp_set_current_user( 0 === $user_id ? $this->admin : $user_id );
		$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();

		$request = new WP_REST_Request( 'GET', '/' . RestApi::NAMESPACE . '/seo/links' );
		$request->set_query_params( array( 'edition' => $edition ) );

		$response = rest_ensure_response( rest_get_server()->dispatch( $request ) );
		$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
		$this->assertSame( array(), OpenApiContract::response_problems( 'GET', $request->get_route(), $response->get_status(), $response->get_data() ), (string) wp_json_encode( $response->get_data() ) );

		return $response;
	}

	public function test_it_counts_where_a_languages_links_lead(): void {
		// A link added after the last background run waits.
		wp_update_post(
			array(
				'ID'           => $this->ids['linking'],
				'post_content' => get_post( $this->ids['linking'] )->post_content . '<p><a href="http://example.org/de/neu/">new</a></p>',
			)
		);

		$expected = array(
			'edition'         => 'de',
			'links'           => 6,
			'own_language'    => 1,
			'mapped'          => 1,
			'other_language'  => 1,
			'other_addresses' => 1,
			'not_checked'     => 2,
			'index'           => array(
				'state' => 'building',
				'left'  => 1,
			),
			'sentence'        => 'SiteChorus is still reading the links of 1 page, so these counts are not complete yet. German pages and posts hold 6 links to pages of this site. 1 leads to a page in German. 1 points to a page in English that has a version in German, and visitors get the version in German. 1 leads to a page in English without a version in German. 1 leads to an address that shows no page, post or category, such as a file. 2 are not checked yet, or led to no page when they were last checked.',
		);

		$response = $this->ask( 'de' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $response->get_data() );

		// WP-CLI reports the same.
		$this->assertSame( $expected, ( new LinkReport() )->for_edition( Actor::command_line(), 'de' ) );

		// English pages hold one link, to a German page without an English version.
		$english = $this->ask( 'en' )->get_data();
		$this->assertSame( array( 1, 0, 0, 1, 0, 0 ), array( $english['links'], $english['own_language'], $english['mapped'], $english['other_language'], $english['other_addresses'], $english['not_checked'] ) );
	}

	public function test_while_the_index_is_being_built_the_report_says_so_before_any_count(): void {
		$this->assertSame(
			array(
				'state' => 'done',
				'left'  => 0,
			),
			$this->ask( 'de' )->get_data()['index']
		);

		// After an update: the posts that existed before are not even marked yet, so there is no number to name.
		( new LinkIndex() )->start_backfill();
		$report = $this->ask( 'de' )->get_data();

		$this->assertSame(
			array(
				'state' => 'building',
				'left'  => null,
			),
			$report['index']
		);
		$this->assertStringStartsWith( 'SiteChorus has not read the links of your pages yet, so these counts are not complete. German pages and posts hold 5 links', $report['sentence'] );

		// The first batch marks them: now posts wait, and the report counts them.
		update_option( LinkIndex::STATE_OPTION, 'pending', false );
		update_post_meta( $this->ids['linking'], LinkIndex::PENDING_META, '1' );
		update_post_meta( $this->ids['english'], LinkIndex::PENDING_META, '1' );
		$report = $this->ask( 'de' )->get_data();

		$this->assertSame(
			array(
				'state' => 'building',
				'left'  => 2,
			),
			$report['index']
		);
		$this->assertStringStartsWith( 'SiteChorus is still reading the links of 2 pages, so these counts are not complete yet. German', $report['sentence'] );

		// A language without links: "no links" would not be known yet.
		wp_delete_post( $this->ids['linking'], true );
		$this->assertSame( 'SiteChorus is still reading the links of 1 page, so these counts are not complete yet.', $this->ask( 'de' )->get_data()['sentence'] );

		( new LinkIndex() )->run_to_end();
		$report = $this->ask( 'de' )->get_data();

		$this->assertSame( 'done', $report['index']['state'] );
		$this->assertSame( 'German pages and posts hold no links to pages of this site.', $report['sentence'] );
	}

	public function test_links_of_synced_patterns_and_other_site_parts_are_left_out(): void {
		$before = $this->ask( 'de' )->get_data();

		// A German synced pattern links to an English page with a German version. Its links show inside the pages that use it, which never map them, so the report leaves them out.
		$pattern = $this->post_in(
			'de',
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Muster',
				'post_content' => '<!-- wp:paragraph --><p><a href="http://example.org/tomatoes/">mapped?</a></p><!-- /wp:paragraph -->',
			)
		);
		( new LinkIndex() )->run_to_end();

		$this->assertNotNull( LinkIndex::read( $pattern ), 'The pattern has an index of its own.' );
		$this->assertSame( $before, $this->ask( 'de' )->get_data() );
	}

	public function test_visitors_get_what_the_report_counts_as_mapped(): void {
		$this->visit( (string) get_permalink( $this->ids['linking'] ) );
		$content = (string) apply_filters( 'the_content', get_post( $this->ids['linking'] )->post_content );

		$this->assertStringContainsString( 'href="http://example.org/de/tomaten/#saat"', $content );
		$this->assertStringContainsString( 'href="http://example.org/only-english/"', $content );
		$this->assertSame( 1, ( new LinkReport() )->for_edition( Actor::command_line(), 'de' )['mapped'] );

		// Once the English-only page has a German version, both count as mapped and lead there.
		$german = $this->post_in(
			'de',
			array(
				'post_title' => 'Nur Englisch',
				'post_name'  => 'nur-englisch',
			)
		);
		$this->link( 'post', $this->ids['alone'], $german );

		// A new request.
		CurrentRequest::forget();
		$report = ( new LinkReport() )->for_edition( Actor::command_line(), 'de' );
		$this->assertSame( array( 2, 0 ), array( $report['mapped'], $report['other_language'] ) );

		$this->visit( (string) get_permalink( $this->ids['linking'] ) );
		$this->assertStringContainsString( 'href="http://example.org/de/nur-englisch/"', (string) apply_filters( 'the_content', get_post( $this->ids['linking'] )->post_content ) );
	}

	public function test_a_language_without_links_says_so_and_unknown_languages_and_people_without_rights_are_refused(): void {
		wp_delete_post( $this->ids['linking'], true );

		$this->assertSame( 'German pages and posts hold no links to pages of this site.', $this->ask( 'de' )->get_data()['sentence'] );

		$response = $this->ask( 'xx' );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'sitechorus_edition_not_found', $response->get_data()['code'] );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertSame( 403, $this->ask( 'de', $author )->get_status() );

		try {
			( new LinkReport() )->for_edition( Actor::user( $author ), 'de' );
			$this->fail( 'Reading the report needs the translate capability.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_forbidden', $error->error_code );
		}
	}
}
