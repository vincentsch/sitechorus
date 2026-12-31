<?php
/**
 * The background assignment next to other writers.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Import\Polylang\PolylangDetector;
use SiteChorus\Import\Polylang\PolylangReader;
use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Tests\Support\EditionsTestCase;

final class BackfillTest extends EditionsTestCase {

	/**
	 * Queries a batch of ten pages made for each page when it still read
	 * each page's language again before writing it (WordPress 6.9); writing
	 * only where no language is must not need more.
	 */
	private const QUERIES_PER_PAGE = 10.5;

	public function tear_down(): void {
		unregister_taxonomy( PolylangReader::LANGUAGE_TAXONOMY );
		PolylangDetector::forget();
		PolylangDetector::stop_waiting();

		parent::tear_down();
	}

	/**
	 * Leave one page without a language, its type pending and no batch queued.
	 *
	 * @return int The page.
	 */
	private function page_without_a_language(): int {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		( new EditionTerms() )->forget_post( $page );
		clean_post_cache( $page );
		update_option(
			Backfill::STATE_OPTION,
			array(
				'covered' => array( 'post:page' ),
				'pending' => array( 'post:page' ),
			),
			false
		);
		as_unschedule_all_actions( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP );

		return $page;
	}

	public function test_a_batch_keeps_a_language_another_request_set_after_it_read_its_list(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German' );

		$first  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$second = self::factory()->post->create( array( 'post_type' => 'page' ) );

		// Both pages are older than SiteChorus on this site: no language yet.
		( new EditionTerms() )->forget_post( $first );
		( new EditionTerms() )->forget_post( $second );
		clean_post_cache( $first );
		clean_post_cache( $second );
		update_option(
			Backfill::STATE_OPTION,
			array(
				'covered' => array( 'post:page' ),
				'pending' => array( 'post:page' ),
			),
			false
		);

		// While the batch writes its first page, another request (an import, an editor, the API) puts the second one in German.
		$done    = false;
		$another = static function ( int $object_id, array $terms, array $tt_ids, string $taxonomy ) use ( $first, $second, &$done ): void {
			if ( $done || $object_id !== $first || EditionTerms::POST_TAXONOMY !== $taxonomy ) {
				return;
			}

			$done = true;
			( new EditionAssignments() )->set( ( new ContentObjects() )->get( ObjectRef::post( $second ) ), ( new EditionRegistry() )->get( 'de' ) );
		};
		add_action( 'set_object_terms', $another, 10, 4 );

		( new Backfill() )->run_batch();

		remove_action( 'set_object_terms', $another, 10 );

		$this->assertTrue( $done, 'The other request wrote while the batch was working.' );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $first ) ) );

		$slugs = $wpdb->get_col( $wpdb->prepare( 'SELECT t.slug FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $second, EditionTerms::POST_TAXONOMY ) );
		$this->assertSame( array( 'de' ), $slugs, 'The batch does not put a page back into the main language, nor give it a second one.' );
		$this->assertSame( 'de', $this->index_row( ObjectRef::post( $second ) )['edition'] ?? null );
	}

	public function test_a_language_written_just_before_the_batch_writes_stays_the_only_one(): void {
		global $wpdb;

		$this->add_edition( 'fr', 'French' );
		$pages = array( $this->page_without_a_language(), $this->page_without_a_language(), $this->page_without_a_language() );
		$race  = $pages[1];

		// Another request puts the middle page in French a moment before the batch writes its language.
		$done    = false;
		$pattern = '/^INSERT INTO `?' . preg_quote( $wpdb->term_relationships, '/' ) . '`? \\(`?object_id`?, `?term_taxonomy_id`?\\) (VALUES \\(|SELECT )' . $race . '\\b/';
		$another = static function ( string $query ) use ( $pattern, $race, &$done ): string {
			if ( ! $done && 1 === preg_match( $pattern, $query ) ) {
				$done = true;
				( new EditionAssignments() )->set( ( new ContentObjects() )->get( ObjectRef::post( $race ) ), ( new EditionRegistry() )->get( 'fr' ) );
			}

			return $query;
		};
		add_filter( 'query', $another );

		try {
			$assigned = ( new Backfill() )->run_batch();
		} finally {
			remove_filter( 'query', $another );
		}

		$this->assertTrue( $done, 'The other request wrote while the batch was working.' );
		$this->assertSame( array( 'fr' ), $this->stored_slugs( $race ), 'The page keeps French and gets no second language.' );
		$this->assertSame( 'fr', $this->index_row( ObjectRef::post( $race ) )['edition'] ?? null );
		$this->assertSame( array( 'en' ), $this->stored_slugs( $pages[0] ) );
		$this->assertSame( array( 'en' ), $this->stored_slugs( $pages[2] ) );
		$this->assertSame( 'en', $this->index_row( ObjectRef::post( $pages[2] ) )['edition'] ?? null );
		$this->assertSame( 2, $assigned, 'Only the pages it gave a language count.' );
	}

	public function test_a_batch_tells_wordpress_and_the_index_what_it_wrote_and_costs_no_more_per_page(): void {
		global $wpdb;

		$pages = array();

		for ( $i = 0; $i < 10; $i++ ) {
			$pages[] = $this->page_without_a_language();
		}

		$main = ( new EditionRegistry() )->main();
		$term = get_term_by( 'slug', $main->id, EditionTerms::POST_TAXONOMY );
		$this->assertInstanceOf( \WP_Term::class, $term );
		$count = (int) $term->count;

		// What WordPress's own writes announce, with its arguments.
		$announced = array();
		$added     = static function ( int $object_id, int $tt_id, string $taxonomy ) use ( &$announced ): void {
			$announced[] = array( 'added', $object_id, $tt_id, $taxonomy );
		};
		$set       = static function ( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ) use ( &$announced ): void {
			$announced[] = array( 'set', $object_id, array_map( 'intval', $terms ), array_map( 'intval', $tt_ids ), $taxonomy, $append, array_map( 'intval', $old_tt_ids ) );
		};
		add_action( 'added_term_relationship', $added, 10, 3 );
		add_action( 'set_object_terms', $set, 10, 6 );

		// Each page's relationships are cached as having no language, as a list of pages leaves them.
		foreach ( $pages as $page ) {
			$this->assertNull( $this->stored_edition( ObjectRef::post( $page ) ) );
			$this->assertSame( array(), wp_cache_get( $page, EditionTerms::POST_TAXONOMY . '_relationships' ) );
		}

		$queries = $wpdb->num_queries;

		try {
			$this->assertSame( 10, ( new Backfill() )->run_batch() );
		} finally {
			remove_action( 'added_term_relationship', $added, 10 );
			remove_action( 'set_object_terms', $set, 10 );
		}

		$per_page = ( $wpdb->num_queries - $queries ) / 10;

		foreach ( $pages as $index => $page ) {
			$this->assertContains( array( 'added', $page, (int) $term->term_taxonomy_id, EditionTerms::POST_TAXONOMY ), $announced );
			$this->assertContains( array( 'set', $page, array( (int) $term->term_id ), array( (int) $term->term_taxonomy_id ), EditionTerms::POST_TAXONOMY, false, array() ), $announced );
			$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $page ) ), 'The cached relationships of the page say it now.' );
			$this->assertSame( 'en', $this->index_row( ObjectRef::post( $page ) )['edition'] ?? null, "Page {$index} has its index row." );
		}

		clean_term_cache( (int) $term->term_id, EditionTerms::POST_TAXONOMY );
		$this->assertSame( $count + 10, (int) get_term( (int) $term->term_id, EditionTerms::POST_TAXONOMY )->count, 'The language counts its new pages.' );
		$this->assertLessThanOrEqual( self::QUERIES_PER_PAGE, $per_page, 'A page costs no more queries than before.' );
	}

	/**
	 * The language slugs stored for a post, read past every cache.
	 *
	 * @param int $post_id Post.
	 * @return list<string>
	 */
	private function stored_slugs( int $post_id ): array {
		global $wpdb;

		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT t.slug FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY t.slug', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $post_id, EditionTerms::POST_TAXONOMY ) ) );
	}

	public function test_the_site_at_hand_decides_not_what_the_request_remembered_at_boot(): void {
		$page     = $this->page_without_a_language();
		$backfill = new Backfill();
		$active   = get_option( 'active_plugins' );

		// The request booted on a site that does not wait (the network's main site); this one runs Polylang with languages nobody imported.
		PolylangDetector::stop_waiting();
		register_taxonomy( PolylangReader::LANGUAGE_TAXONOMY, 'post' );
		self::factory()->term->create(
			array(
				'taxonomy' => PolylangReader::LANGUAGE_TAXONOMY,
				'slug'     => 'de',
			)
		);
		update_option( 'active_plugins', array( 'polylang/polylang.php' ) );
		PolylangDetector::forget();

		$backfill->start_for_new_types();
		$this->assertFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ), 'No batch is queued for a site that waits for the import.' );
		$this->assertSame( 0, $backfill->run_batch() );
		$this->assertNull( $this->stored_edition( ObjectRef::post( $page ) ) );
		$this->assertContains( 'post:page', $backfill->pending() );

		// The other way round: the request remembers a waiting site, this one has Polylang switched off.
		$this->assertTrue( PolylangDetector::decide_waiting() );
		update_option( 'active_plugins', $active );

		$backfill->start_for_new_types();
		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );
		$this->assertGreaterThan( 0, $backfill->run_batch() );
		$this->assertSame( 'en', $this->stored_edition( ObjectRef::post( $page ) ) );
	}

	public function test_the_hourly_upkeep_queues_a_batch_for_work_that_waits(): void {
		$this->page_without_a_language();

		$this->assertSame( 10, has_action( ScheduledEvents::RUN_UPKEEP, array( Backfill::class, 'upkeep' ) ) );
		$this->assertFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ) );

		Backfill::upkeep();

		$this->assertNotFalse( as_next_scheduled_action( Backfill::HOOK, array(), ScheduledEvents::ACTION_GROUP ), 'Nobody needs to open the admin for the batches to go on.' );
	}
}
