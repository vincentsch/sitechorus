<?php
/**
 * `lang => ''` and explicit languages in queries that skip filters.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Query;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Query;

final class LanguageArgumentsTest extends RequestsTestCase {

	/**
	 * Fixture IDs.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * The rewrite rules added with `add_rewrite_rule()` before the test.
	 *
	 * @var array<string,string>
	 */
	private array $rules_before = array();

	public function set_up(): void {
		parent::set_up();
		$this->rules_before = $GLOBALS['wp_rewrite']->extra_rules_top;
		$this->add_german();
		$this->add_hidden_french();

		$this->ids['baking']  = $this->term_in( 'en', 'category', array( 'name' => 'Baking' ) );
		$this->ids['backen']  = $this->term_in( 'de', 'category', array( 'name' => 'Backen' ) );
		$this->ids['cuisine'] = $this->term_in( 'fr', 'category', array( 'name' => 'Cuisine' ) );
		$this->ids['rye']     = $this->post_in(
			'en',
			array(
				'post_title'    => 'Rye bread',
				'post_category' => array( $this->ids['baking'] ),
			)
		);
		$this->ids['roggen']  = $this->post_in(
			'de',
			array(
				'post_title'    => 'Roggenbrot',
				'post_category' => array( $this->ids['backen'] ),
			)
		);
		$this->ids['pain']    = $this->post_in( 'fr', array( 'post_title' => 'Pain de seigle' ) );
		$this->ids['cake']    = $this->post_in(
			'en',
			array(
				'post_title' => 'Plum cake',
				'post_type'  => 'page',
			)
		);
	}

	public function tear_down(): void {
		// A theme's rule for /de/blog/ must not serve this test's page to later tests.
		$GLOBALS['wp_rewrite']->extra_rules_top = $this->rules_before;
		flush_rewrite_rules( false );

		parent::tear_down();
	}

	/**
	 * Sorted titles of posts.
	 *
	 * @param array<mixed> $posts Posts.
	 * @return list<string>
	 */
	private static function titles( array $posts ): array {
		$titles = array_map( static fn ( $post ): string => get_the_title( $post ), $posts );
		sort( $titles );

		return $titles;
	}

	/**
	 * Sorted names of terms, without WordPress's default category.
	 *
	 * @param mixed $terms Terms.
	 * @return list<string>
	 */
	private static function names( mixed $terms ): array {
		$names = array_values( array_diff( wp_list_pluck( is_array( $terms ) ? $terms : array(), 'name' ), array( 'Uncategorized' ) ) );
		sort( $names );

		return $names;
	}

	public function test_an_empty_lang_lists_every_language_the_visitor_may_see_in_every_listing_function(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), self::titles( ( new WP_Query( array( 'lang' => '' ) ) )->posts ), 'WP_Query; the hidden French post stays out.' );
		$this->assertSame(
			array( 'Roggenbrot', 'Rye bread' ),
			self::titles(
				get_posts(
					array(
						'lang'             => '',
						'suppress_filters' => false,
					)
				)
			)
		);
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), self::titles( get_posts( array( 'lang' => '' ) ) ), 'get_posts() with its default suppress_filters.' );
		$this->assertSame(
			array( 'Backen', 'Baking' ),
			self::names(
				get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'lang'       => '',
					)
				)
			)
		);
		$this->assertSame(
			array( 'Backen', 'Baking' ),
			self::names(
				get_categories(
					array(
						'hide_empty' => false,
						'lang'       => '',
					)
				)
			)
		);

		$this->assertSame( array( 'Roggenbrot' ), self::titles( ( new WP_Query( array( 'edition' => '' ) ) )->posts ), 'An empty edition argument still means no argument.' );
		$this->assertSame( array( 'Roggenbrot' ), self::titles( ( new WP_Query( array( 'post_type' => 'post' ) ) )->posts ) );
		$this->assertSame(
			array( 'Backen' ),
			self::names(
				get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'edition'    => '',
					)
				)
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'Pain de seigle', 'Roggenbrot', 'Rye bread' ), self::titles( get_posts( array( 'lang' => '' ) ) ), 'People who may see the hidden language get it.' );
	}

	public function test_a_lang_wordpress_filled_in_by_itself_does_not_count(): void {
		// A plugin that makes `lang` a public query variable: WordPress knows it, but the address does not name it.
		add_filter( 'query_vars', static fn ( array $vars ): array => array_merge( $vars, array( 'lang' ) ) );

		$this->visit( 'http://example.org/de/' );

		$this->assertSame( '', get_query_var( 'lang' ) );
		$this->assertSame( array( 'Roggenbrot' ), self::titles( $GLOBALS['wp_query']->posts ) );
	}

	public function test_get_terms_with_english_on_a_german_page(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame(
			array( 'Baking' ),
			self::names(
				get_terms(
					array(
						'taxonomy'   => 'category',
						'hide_empty' => false,
						'lang'       => 'en',
					)
				)
			)
		);
		$this->assertSame(
			array( $this->ids['baking'] ),
			wp_list_pluck(
				get_terms(
					array(
						'taxonomy' => 'category',
						'slug'     => 'baking',
						'lang'     => 'en',
					)
				),
				'term_id'
			),
			'A lookup by slug in the language it names.'
		);
	}

	public function test_an_explicit_language_limits_get_posts_with_its_defaults(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( array( 'Roggenbrot' ), self::titles( get_posts( array( 'lang' => 'de' ) ) ) );
		$this->assertSame( array( 'Rye bread' ), self::titles( get_posts( array( 'lang' => 'en' ) ) ) );
		$this->assertSame( array( 'Rye bread' ), self::titles( get_posts( array( 'edition' => 'en' ) ) ) );
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), self::titles( get_posts( array( 'edition' => array( 'en', 'de' ) ) ) ) );
		$this->assertSame(
			array( 'Plum cake' ),
			self::titles(
				get_posts(
					array(
						'lang'      => 'en',
						'post_type' => 'page',
					)
				)
			)
		);
		$this->assertSame( array(), get_posts( array( 'lang' => 'fr' ) ), 'The hidden language for a visitor who may not see it.' );
		$this->assertSame( array(), get_posts( array( 'lang' => 'xx' ) ) );
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), self::titles( get_posts( array( 'edition' => 'all' ) ) ) );

		// The query's own taxonomy conditions still apply, also with OR.
		$this->assertSame(
			array( 'Rye bread' ),
			self::titles(
				get_posts(
					array(
						'lang'      => 'en',
						'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The case under test.
							'relation' => 'OR',
							array(
								'taxonomy' => 'category',
								'terms'    => array( $this->ids['baking'] ),
							),
							array(
								'taxonomy' => 'category',
								'terms'    => array( $this->ids['backen'] ),
							),
						),
					)
				)
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'Pain de seigle' ), self::titles( get_posts( array( 'lang' => 'fr' ) ) ) );
	}

	public function test_suppressed_filters_without_a_language_stay_unlimited(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( array( 'Pain de seigle', 'Roggenbrot', 'Rye bread' ), self::titles( get_posts() ), 'As before: no language named, no limit.' );
		$this->assertNull( ( new WP_Query( array( 'suppress_filters' => true ) ) )->get( 'tax_query', null ) );
	}

	public function test_the_taxonomy_path_has_the_two_documented_differences(): void {
		$attachment = self::factory()->attachment->create_object(
			array(
				'file'           => 'loaf.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Loaf',
				'post_status'    => 'inherit',
			)
		);
		$this->visit( 'http://example.org/de/' );

		$this->assertNotContains(
			$attachment,
			get_posts(
				array(
					'lang'        => 'en',
					'post_type'   => 'any',
					'post_status' => 'any',
					'fields'      => 'ids',
				)
			),
			'Types that are not translatable have no language term.'
		);

		// A post the background assignment has not reached yet.
		wp_delete_object_term_relationships( $this->ids['rye'], EditionTerms::POST_TAXONOMY );
		clean_object_term_cache( $this->ids['rye'], 'post' );
		$this->assertSame( array(), get_posts( array( 'lang' => 'en' ) ) );
		$this->assertSame(
			array( 'Rye bread' ),
			self::titles(
				get_posts(
					array(
						'lang'             => 'en',
						'suppress_filters' => false,
					)
				)
			),
			'The index join counts it as the main language.'
		);
	}

	public function test_lang_in_a_rewrite_target_names_the_language(): void {
		$journal = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'blog',
				'post_title' => 'Tagebuch',
			)
		);

		// As a theme written for Polylang adds it.
		add_rewrite_rule( '^de/blog/?$', 'index.php?page_id=' . $journal . '&lang=de', 'top' );
		flush_rewrite_rules( false );

		$this->visit( 'http://example.org/de/blog/' );
		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( $journal, get_queried_object_id() );

		// The rule's target as an address of its own.
		$this->visit( 'http://example.org/?page_id=' . $journal . '&lang=de' );
		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( 'de_DE', determine_locale() );
		$this->assertSame( $journal, get_queried_object_id() );
	}

	public function test_a_rule_written_with_the_prefix_serves_a_page_whose_slug_differs(): void {
		$blog    = $this->post_in(
			'en',
			array(
				'post_type'  => 'page',
				'post_name'  => 'blog',
				'post_title' => 'Journal',
			)
		);
		$journal = $this->post_in(
			'de',
			array(
				'post_type'  => 'page',
				'post_name'  => 'blog-2',
				'post_title' => 'Tagebuch',
			)
		);

		// A German page stored as `blog-2` before slugs could be shared, served at /de/blog/ by the theme.
		add_rewrite_rule( '^de/blog/?$', 'index.php?page_id=' . $journal . '&lang=de', 'top' );
		flush_rewrite_rules( false );

		$this->assertNull( $this->request( 'http://example.org/de/blog/' ), 'Served where the theme serves it, without a redirect.' );
		$this->assertSame( $journal, get_queried_object_id() );
		$this->assertSame( 'de', CurrentRequest::edition()->id );

		$this->assertNull( $this->request( 'http://example.org/blog/' ) );
		$this->assertSame( $blog, get_queried_object_id(), 'English addresses never read the German rule.' );
		$stored = (array) get_option( 'rewrite_rules' );
		$this->assertArrayHasKey( '^de/blog/?$', $stored, 'The stored rules stay as they are.' );
		$this->assertArrayNotHasKey( '^blog/?$', $stored );
	}
}
