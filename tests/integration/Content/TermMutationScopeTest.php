<?php
/**
 * Term names and slugs shared across editions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TermMutationScope;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

final class TermMutationScopeTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->add_german();
	}

	/**
	 * Insert a term in an edition context.
	 *
	 * @param string              $edition  Edition ID.
	 * @param string              $name     Name.
	 * @param string              $taxonomy Taxonomy.
	 * @param array<string,mixed> $args     Insert arguments.
	 * @return array<string,int>|WP_Error
	 */
	private function insert_in( string $edition, string $name, string $taxonomy = 'category', array $args = array() ) {
		return EditionContext::creating_in( $edition, static fn () => wp_insert_term( $name, $taxonomy, $args ) );
	}

	public function test_the_same_name_and_slug_exist_in_two_editions_and_update_normally(): void {
		$english = $this->insert_in( 'en', 'Garten' );
		$german  = $this->insert_in( 'de', 'Garten' );

		$this->assertIsArray( $english );
		$this->assertIsArray( $german );
		$this->assertNotSame( $english['term_id'], $german['term_id'] );
		$this->assertSame( 'garten', get_term( $german['term_id'] )->slug );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $german['term_id'] ) ) );

		$this->assertIsArray( wp_update_term( $english['term_id'], 'category', array( 'description' => 'Beds and tools.' ) ) );
		$this->assertIsArray(
			wp_update_term(
				$german['term_id'],
				'category',
				array(
					'name'        => 'Garten',
					'description' => 'Beete und Werkzeug.',
				)
			)
		);
		$this->assertSame( 'garten', get_term( $english['term_id'] )->slug );
		$this->assertSame( 'garten', get_term( $german['term_id'] )->slug );
		$this->assertSame( 'Beete und Werkzeug.', get_term( $german['term_id'] )->description );
		$this->assertNull( TermMutationScope::active(), 'The scope ends when the term is saved.' );
	}

	public function test_inside_one_edition_duplicates_are_refused_as_before(): void {
		$this->insert_in( 'en', 'Garten' );
		$first = $this->insert_in( 'de', 'Garten' );
		$beete = $this->insert_in( 'de', 'Beete' );

		$again = $this->insert_in( 'de', 'Garten' );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'term_exists', $again->get_error_code() );
		$this->assertSame( $first['term_id'], $again->get_error_data( 'term_exists' ) );

		$renamed = wp_update_term( $beete['term_id'], 'category', array( 'slug' => 'garten' ) );
		$this->assertInstanceOf( WP_Error::class, $renamed );
		$this->assertSame( 'duplicate_term_slug', $renamed->get_error_code() );

		$named = $this->insert_in( 'de', 'Garten', 'category', array( 'slug' => 'garten-neu' ) );
		$this->assertIsArray( $named, 'A unique slug given explicitly allows the same name, as in WordPress.' );
	}

	public function test_a_term_with_a_taken_slug_gets_a_number_within_its_edition(): void {
		$this->insert_in( 'en', 'Beds', 'post_tag', array( 'slug' => 'beete' ) );
		$this->insert_in( 'en', 'More beds', 'post_tag', array( 'slug' => 'beete-2' ) );
		$this->insert_in( 'de', 'Beete' );
		$second = $this->insert_in( 'de', 'Hochbeete', 'category', array( 'slug' => 'beete' ) );

		$this->assertIsArray( $second );
		$this->assertSame( 'beete-2', get_term( $second['term_id'] )->slug, 'English slugs in another taxonomy do not count.' );
	}

	public function test_hierarchical_names_are_checked_among_siblings_of_the_edition(): void {
		$en_parent = $this->insert_in( 'en', 'Garden' );
		$de_parent = $this->insert_in( 'de', 'Garden' );
		$english   = $this->insert_in( 'en', 'Tools', 'category', array( 'parent' => $en_parent['term_id'] ) );
		$german    = $this->insert_in( 'de', 'Tools', 'category', array( 'parent' => $de_parent['term_id'] ) );

		$this->assertIsArray( $english );
		$this->assertIsArray( $german );
		$this->assertSame( 'tools', get_term( $german['term_id'] )->slug );

		$sibling = $this->insert_in( 'de', 'Tools', 'category', array( 'parent' => $de_parent['term_id'] ) );
		$this->assertInstanceOf( WP_Error::class, $sibling );
	}

	public function test_terms_created_through_core_rest_under_a_prefix_share_names(): void {
		$english = $this->insert_in( 'en', 'Garten' );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->visit( 'http://example.org/de/' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/categories' );
		$request->set_body_params( array( 'name' => 'Garten' ) );
		$created = rest_do_request( $request );

		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$german = (int) $created->get_data()['id'];
		$this->assertNotSame( $english['term_id'], $german );
		$this->assertSame( 'garten', $created->get_data()['slug'] );
		$this->assertSame( 'de', $this->edition_of( ObjectRef::term( $german ) ) );

		$update = new WP_REST_Request( 'POST', '/wp/v2/categories/' . $german );
		$update->set_body_params(
			array(
				'name'        => 'Garten',
				'description' => 'Beete.',
			)
		);
		$this->assertSame( 200, rest_do_request( $update )->get_status() );

		$duplicate = new WP_REST_Request( 'POST', '/wp/v2/categories' );
		$duplicate->set_body_params( array( 'name' => 'Garten' ) );
		$this->assertSame( 400, rest_do_request( $duplicate )->get_status(), 'A second German "Garten" is refused.' );

		$wp_rest_server = null;
	}

	public function test_the_scope_only_narrows_name_and_slug_lookups_in_its_taxonomy(): void {
		$english = $this->insert_in( 'en', 'Garten' );
		$this->insert_in( 'de', 'Garten' );

		// A failed insert leaves the scope open until the next mutation or the end of the request.
		$this->assertInstanceOf( WP_Error::class, $this->insert_in( 'de', 'Garten' ) );
		$this->assertNotNull( TermMutationScope::active() );

		$this->assertSame( $english['term_id'], get_term( $english['term_id'], 'category' )->term_id, 'Reads by ID stay unrestricted.' );
		$this->assertCount(
			2,
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'name__like' => 'Garten',
					'edition'    => 'all',
				)
			),
			'Lists stay unrestricted.'
		);
		$this->assertCount(
			1,
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'slug'       => 'garten',
					'edition'    => 'all',
				)
			),
			'Slug lookups in its taxonomy see its edition.'
		);

		self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Beete',
			)
		);
		$this->assertNull( TermMutationScope::active(), 'The next term mutation ends it.' );
		$this->assertCount(
			2,
			get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => false,
					'slug'       => 'garten',
					'edition'    => 'all',
				)
			)
		);

		$this->assertSame( 10, has_action( 'shutdown', array( TermMutationScope::class, 'end' ) ), 'It ends at the end of the request at the latest.' );
	}

	public function test_a_term_that_was_refused_narrows_no_other_lookup(): void {
		$this->insert_in( 'en', 'Garten' );
		$this->insert_in( 'de', 'Garten' );
		$beds = $this->insert_in( 'en', 'Beds' );
		$tags = $this->insert_in( 'en', 'Garten', 'post_tag' );
		$this->assertInstanceOf( WP_Error::class, $this->insert_in( 'de', 'Garten' ) );
		$this->assertNotNull( TermMutationScope::active() );

		$this->assertSame( $beds['term_id'], get_term_by( 'name', 'Beds', 'category' )->term_id );
		$this->assertSame( $beds['term_id'], get_term_by( 'slug', 'beds', 'category' )->term_id );
		$this->assertSame( (string) $beds['term_id'], term_exists( 'Beds', 'category', 0 )['term_id'], 'Asked for with a parent, as the list of siblings is.' );
		$this->assertSame( $tags['term_id'], get_term_by( 'name', 'Garten', 'post_tag' )->term_id );

		// The same for a slug refused in an update.
		$beete = $this->insert_in( 'de', 'Beete' );
		$this->assertInstanceOf( WP_Error::class, wp_update_term( $beete['term_id'], 'category', array( 'slug' => 'garten' ) ) );
		$this->assertNotNull( TermMutationScope::active() );
		$this->assertSame( $beds['term_id'], get_term_by( 'slug', 'beds', 'category' )->term_id );
	}

	/**
	 * Fails when a WordPress version moves a name or slug check of
	 * `wp_insert_term()` or `wp_update_term()` outside the scope.
	 */
	public function test_every_name_and_slug_check_runs_inside_the_scope(): void {
		$parent = $this->insert_in( 'de', 'Garden' );
		$this->insert_in( 'en', 'Tools', 'category', array( 'parent' => 0 ) );

		$checks = array();
		$probe  = static function ( $clauses, $taxonomies, $args ) use ( &$checks ) {
			if ( array( 'category' ) === array_values( (array) $taxonomies ) && ( ! empty( $args['name'] ) || ! empty( $args['slug'] ) || ( 'all' === ( $args['get'] ?? '' ) && isset( $args['parent'] ) && '' !== $args['parent'] ) ) && empty( $args['include'] ) ) {
				$checks[] = array(
					'lookup' => ! empty( $args['name'] ) ? 'name' : ( ! empty( $args['slug'] ) ? 'slug' : 'siblings' ),
					'scoped' => TermMutationScope::covers( $taxonomies, $args ),
				);
			}

			return $clauses;
		};
		add_filter( 'terms_clauses', $probe, 5, 3 );

		$this->insert_in( 'de', 'Tools', 'category', array( 'parent' => $parent['term_id'] ) );
		$this->insert_in( 'de', 'Tools', 'category', array( 'parent' => $parent['term_id'] ) );
		$tools                = get_term_by( 'slug', 'tools', 'category' );
		$checks_before_update = count( $checks );
		wp_update_term( (int) $tools->term_id, 'category', array( 'name' => 'Werkzeug' ) );

		remove_filter( 'terms_clauses', $probe, 5 );

		$lookups = array_unique( array_column( $checks, 'lookup' ) );
		sort( $lookups );
		$this->assertSame( array( 'name', 'siblings', 'slug' ), $lookups, 'WordPress still checks names, slugs and siblings.' );
		$this->assertGreaterThan( $checks_before_update, count( $checks ), 'wp_update_term() still looks the slug up.' );

		foreach ( $checks as $index => $check ) {
			if ( $index === $checks_before_update - 1 ) {
				continue; // The test's own get_term_by() between the two calls.
			}

			$this->assertTrue( $check['scoped'], 'The ' . $check['lookup'] . ' check ran outside the scope.' );
		}
	}
}
