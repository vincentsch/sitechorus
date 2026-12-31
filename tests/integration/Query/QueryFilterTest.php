<?php
/**
 * Listings limited to the request edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Query;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\RequestsTestCase;
use WP_Query;

final class QueryFilterTest extends RequestsTestCase {

	private int $en_category;
	private int $de_category;

	public function set_up(): void {
		parent::set_up();
		$this->add_german();

		$this->en_category = $this->term_in( 'en', 'category', array( 'name' => 'Baking' ) );
		$this->de_category = $this->term_in( 'de', 'category', array( 'name' => 'Backen' ) );
		$this->post_in(
			'en',
			array(
				'post_title'    => 'Rye bread',
				'post_category' => array( $this->en_category ),
			)
		);
		$this->post_in(
			'de',
			array(
				'post_title'    => 'Roggenbrot',
				'post_category' => array( $this->de_category ),
			)
		);
		$this->post_in(
			'en',
			array(
				'post_title' => 'Plum cake',
				'post_type'  => 'page',
			)
		);
	}

	/**
	 * Titles of a query's posts, sorted.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 * @return list<string>
	 */
	private function titles( array $args ): array {
		$titles = array_map( static fn ( $post ): string => $post->post_title, ( new WP_Query( $args + array( 'posts_per_page' => -1 ) ) )->posts );
		sort( $titles );

		return $titles;
	}

	/**
	 * Names of the terms a query finds, sorted.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 * @return list<string>
	 */
	private function term_names( array $args ): array {
		$names = get_terms(
			$args + array(
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);
		$names = is_array( $names ) ? array_values( array_diff( $names, array( 'Uncategorized' ) ) ) : array();
		sort( $names );

		return $names;
	}

	public function test_main_queries_list_the_request_edition(): void {
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/' );
		$this->assertSame( array( 'Rye bread' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/feed/' );
		$this->assertTrue( is_feed() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/de/?s=o' );
		$this->assertTrue( is_search() );
		$this->assertSame( array( 'Roggenbrot' ), $this->main_query_titles() );

		$this->visit( 'http://example.org/?s=e' );
		$this->assertSame( array( 'Plum cake', 'Rye bread' ), $this->main_query_titles() );
	}

	public function test_secondary_queries_list_the_request_edition_unless_they_name_one(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( array( 'Roggenbrot' ), $this->titles( array() ) );
		$this->assertSame( array( 'Rye bread' ), $this->titles( array( 'edition' => 'en' ) ) );
		$this->assertSame( array( 'Rye bread' ), $this->titles( array( 'lang' => 'en' ) ) );
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $this->titles( array( 'edition' => 'all' ) ) );
		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $this->titles( array( 'edition' => array( 'de', 'en' ) ) ) );
		$this->assertSame( array(), $this->titles( array( 'edition' => 'xx' ) ) );
	}

	public function test_a_query_argument_does_not_change_the_request_edition(): void {
		$this->visit( 'http://example.org/de/' );
		$this->titles( array( 'edition' => 'en' ) );

		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( 'de_DE', determine_locale() );
	}

	public function test_suppressed_filters_are_not_limited(): void {
		$this->visit( 'http://example.org/de/' );

		$titles = wp_list_pluck( get_posts( array( 'numberposts' => -1 ) ), 'post_title' );
		sort( $titles );

		$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $titles );
		$this->assertCount( 1, get_posts( array( 'suppress_filters' => false ) ) );
	}

	public function test_mixed_queries_keep_types_that_are_not_translatable(): void {
		$attachment = self::factory()->attachment->create_object(
			array(
				'file'        => 'loaf.jpg',
				'post_title'  => 'Loaf photo',
				'post_status' => 'inherit',
			)
		);
		$this->assertGreaterThan( 0, $attachment );

		$this->visit( 'http://example.org/de/' );

		$this->assertSame(
			array( 'Loaf photo', 'Roggenbrot' ),
			$this->titles(
				array(
					'post_type'   => 'any',
					'post_status' => array( 'publish', 'inherit' ),
				)
			)
		);
		$this->assertSame(
			array( 'Loaf photo', 'Roggenbrot' ),
			$this->titles(
				array(
					'post_type'   => array( 'post', 'attachment' ),
					'post_status' => array( 'publish', 'inherit' ),
				)
			)
		);
		$this->assertSame(
			array( 'Loaf photo' ),
			$this->titles(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				)
			)
		);
	}

	public function test_term_queries_list_the_request_edition(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( array( 'Backen' ), $this->term_names( array( 'taxonomy' => 'category' ) ) );
		$this->assertSame(
			array( 'Backen', 'Baking' ),
			$this->term_names(
				array(
					'taxonomy' => 'category',
					'edition'  => 'all',
				)
			)
		);
		$this->assertSame(
			array( 'Baking' ),
			$this->term_names(
				array(
					'taxonomy' => 'category',
					'edition'  => 'en',
				)
			)
		);
		$this->assertStringContainsString(
			'Backen',
			wp_list_categories(
				array(
					'echo'       => false,
					'hide_empty' => false,
				)
			)
		);
		$this->assertStringNotContainsString(
			'Baking',
			wp_list_categories(
				array(
					'echo'       => false,
					'hide_empty' => false,
				)
			)
		);

		$this->visit( 'http://example.org/' );
		$this->assertSame( array( 'Baking' ), $this->term_names( array( 'taxonomy' => 'category' ) ) );
	}

	public function test_term_lookups_and_post_terms_are_not_limited(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( $this->en_category, get_term_by( 'slug', 'baking', 'category' )->term_id ?? null );
		$this->assertSame(
			array( 'Baking' ),
			wp_list_pluck(
				get_the_category(
					(int) get_posts(
						array(
							'title'     => 'Rye bread',
							'post_type' => 'post',
						)
					)[0]->ID
				),
				'name'
			)
		);
	}

	public function test_mixed_term_queries_keep_taxonomies_that_are_not_translatable(): void {
		$this->visit( 'http://example.org/de/' );

		$names = $this->term_names( array( 'taxonomy' => array( 'category', EditionTerms::POST_TAXONOMY ) ) );

		$this->assertSame( array( 'Backen', 'de', 'en' ), $names );
	}

	public function test_admin_lists_are_not_limited_unless_a_query_names_an_edition(): void {
		set_current_screen( 'edit' );

		try {
			$this->assertSame( array( 'Roggenbrot', 'Rye bread' ), $this->titles( array() ) );
			$this->assertSame( array( 'Roggenbrot' ), $this->titles( array( 'edition' => 'de' ) ) );
			$this->assertSame( array( 'Backen', 'Baking' ), $this->term_names( array( 'taxonomy' => 'category' ) ) );
		} finally {
			set_current_screen( 'front' );
		}
	}

	public function test_previous_and_next_post_links_stay_in_the_edition(): void {
		$older = $this->post_in(
			'de',
			array(
				'post_title' => 'Apfelstrudel',
				'post_date'  => '2020-01-01 10:00:00',
			)
		);
		$this->post_in(
			'en',
			array(
				'post_title' => 'Apple pie',
				'post_date'  => '2021-01-01 10:00:00',
			)
		);
		$newer = $this->post_in(
			'de',
			array(
				'post_title' => 'Zwetschgendatschi',
				'post_date'  => '2022-01-01 10:00:00',
			)
		);

		$this->visit( get_permalink( $newer ) );

		$this->assertSame( $older, get_previous_post()->ID ?? null );
	}

	public function test_date_archives_count_the_request_edition(): void {
		$this->post_in(
			'en',
			array(
				'post_title' => 'Old loaf',
				'post_date'  => '2019-03-01 10:00:00',
			)
		);

		$this->visit( 'http://example.org/de/' );
		$this->assertStringNotContainsString(
			'2019',
			wp_get_archives(
				array(
					'echo' => false,
					'type' => 'yearly',
				)
			)
		);

		$this->visit( 'http://example.org/' );
		$this->assertStringContainsString(
			'2019',
			wp_get_archives(
				array(
					'echo' => false,
					'type' => 'yearly',
				)
			)
		);
	}

	public function test_content_without_an_edition_stays_in_the_main_edition_while_the_assignment_is_paused(): void {
		$post_ids = self::factory()->post->create_many( Backfill::BATCH_SIZE + 5, array( 'post_title' => 'Existing post' ) );
		$term_ids = self::factory()->category->create_many( 3 );
		$this->forget_editions( $post_ids, $term_ids );

		$backfill = new Backfill();
		$backfill->start_for_new_types();
		$this->assertGreaterThan( Backfill::BATCH_SIZE, $backfill->remaining() );

		// Paused: nothing assigned yet.
		$this->assert_existing_content_in_main_edition( count( $post_ids ), count( $term_ids ) );

		// One partial batch: some objects have an edition and an index row now, the rest do not.
		$this->assertSame( Backfill::BATCH_SIZE, $backfill->run_batch() );
		$this->assertGreaterThan( 0, $backfill->remaining() );
		$this->assert_existing_content_in_main_edition( count( $post_ids ), count( $term_ids ) );

		while ( $backfill->run_batch() > 0 ) {
			continue;
		}

		$this->assertSame( 0, $backfill->remaining() );
		$this->assert_existing_content_in_main_edition( count( $post_ids ), count( $term_ids ) );
	}

	/**
	 * Remove the edition and index row of objects, as on a site that had
	 * them before SiteChorus.
	 *
	 * @param list<int> $post_ids Posts.
	 * @param list<int> $term_ids Terms.
	 */
	private function forget_editions( array $post_ids, array $term_ids ): void {
		$terms = new EditionTerms();
		$index = new IndexTable();

		foreach ( $post_ids as $post_id ) {
			$terms->forget_post( $post_id );
			$index->remove( ObjectRef::post( $post_id ) );
		}

		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id );
			$terms->forget_term( (int) $term->term_taxonomy_id );
			$index->remove( ObjectRef::term( $term_id ) );
		}

		delete_option( Backfill::STATE_OPTION );
		wp_cache_flush();
	}

	private function assert_existing_content_in_main_edition( int $posts, int $terms ): void {
		$this->visit( 'http://example.org/' );
		$this->assertCount( $posts, $this->titles( array( 'title' => 'Existing post' ) ) );
		$this->assertCount( $terms, array_diff( $this->term_names( array( 'taxonomy' => 'category' ) ), array( 'Baking' ) ) );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( array(), $this->titles( array( 'title' => 'Existing post' ) ) );
		$this->assertSame( array( 'Backen' ), $this->term_names( array( 'taxonomy' => 'category' ) ) );
	}
}
