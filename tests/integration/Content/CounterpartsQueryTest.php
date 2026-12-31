<?php
/**
 * The versions of many pages and terms come in one query, with their
 * parents, and the database reads each of them by its key.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Content;

use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Tests\Support\EditionsTestCase;

final class CounterpartsQueryTest extends EditionsTestCase {

	public function test_many_pages_and_terms_come_with_their_versions_and_parents_each_read_by_its_key(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German' );

		$groups = new TranslationGroups();
		$page   = fn ( array $args = array() ): int => self::factory()->post->create( $args + array( 'post_type' => 'page' ) );
		$german = fn ( array $args = array() ): int => EditionContext::creating_in( 'de', fn (): int => $page( $args ) );

		$parent        = $page();
		$german_parent = $german();
		$child         = $page( array( 'post_parent' => $parent ) );
		$german_child  = $german( array( 'post_parent' => $german_parent ) );
		$groups->link( Actor::system(), 'post', array( array( 'id' => $parent ), array( 'id' => $german_parent ) ) );
		$groups->link( Actor::system(), 'post', array( array( 'id' => $child ), array( 'id' => $german_child ) ) );

		$category        = fn ( string $name, int $above = 0 ): int => (int) wp_insert_term( $name, 'category', array( 'parent' => $above ) )['term_id'];
		$topic           = $category( 'Garden' );
		$german_topic    = (int) EditionContext::creating_in( 'de', fn (): int => $category( 'Garten' ) );
		$subtopic        = $category( 'Beds', $topic );
		$german_subtopic = (int) EditionContext::creating_in( 'de', fn (): int => $category( 'Beete', $german_topic ) );
		$groups->link( Actor::system(), 'term', array( array( 'id' => $subtopic ), array( 'id' => $german_subtopic ) ) );

		// A batch as the SEO check and the reports ask for: many pages at once.
		$posts = array( $child );

		for ( $i = 0; $i < 40; $i++ ) {
			$original = self::factory()->post->create();
			$groups->link( Actor::system(), 'post', array( array( 'id' => $original ), array( 'id' => EditionContext::creating_in( 'de', fn (): int => self::factory()->post->create() ) ) ) );
			$posts[] = $original;
		}

		$sql     = '';
		$capture = static function ( string $query ) use ( &$sql ): string {
			$sql = str_contains( $query, 'sitechorus_kind' ) ? $query : $sql;
			return $query;
		};

		add_filter( 'query', $capture );
		$rows = ( new IndexTable() )->counterparts( $posts, array( $subtopic ) );
		remove_filter( 'query', $capture );

		$of = static function ( string $kind, int $id ) use ( $rows ): array {
			$found = array();

			foreach ( $rows as $row ) {
				if ( $kind === $row['sitechorus_kind'] && $id === (int) $row['sitechorus_of'] ) {
					$found[] = array( (int) ( 'post' === $kind ? $row['ID'] : $row['term_id'] ), (int) $row['sitechorus_member'], (string) $row['sitechorus_edition'] );
				}
			}

			sort( $found );
			return $found;
		};

		// Members are marked 1 with their edition; parents come along, marked 0, so addresses need no more lookups.
		$this->assertSame( self::sorted( array( array( $child, 1, 'en' ), array( $german_child, 1, 'de' ), array( $parent, 0, 'en' ), array( $german_parent, 0, 'de' ) ) ), $of( 'post', $child ) );
		$this->assertSame( self::sorted( array( array( $subtopic, 1, 'en' ), array( $german_subtopic, 1, 'de' ), array( $topic, 0, 'en' ), array( $german_topic, 0, 'de' ) ) ), $of( 'term', $subtopic ) );
		$this->assertCount( 2, $of( 'post', $posts[40] ), 'A post without a parent comes with its version only.' );

		$this->assert_read_by_keys( $sql );

		// Twenty more linked categories, asked for with the pages: enough for MariaDB 10.11 to pair the terms of a taxonomy if it could look them up by taxonomy.
		$categories = array( $subtopic );

		for ( $i = 1; $i <= 20; $i++ ) {
			$bed = $category( "Bed {$i}", $topic );
			$groups->link( Actor::system(), 'term', array( array( 'id' => $bed ), array( 'id' => (int) EditionContext::creating_in( 'de', fn (): int => $category( "Beet {$i}", $german_topic ) ) ) ) );
			$categories[] = $bed;
		}

		add_filter( 'query', $capture );
		( new IndexTable() )->counterparts( $posts, $categories );
		remove_filter( 'query', $capture );

		$this->assert_read_by_keys( $sql );
	}

	/**
	 * Check the plan of a counterparts statement for posts and terms.
	 *
	 * Joined on IN ( id, parent ), MySQL reads the whole posts table for
	 * each member once a batch has about a hundred pages: 15 seconds for 200
	 * pages of a site with 15,000. Taxonomies are compared with STRCMP, so
	 * neither read of the term taxonomy table can go through its taxonomy
	 * index: with a plain equality MariaDB 10.11 scans the terms and reads
	 * every term of each one's taxonomy for it (6.5 s instead of 0.1 s for
	 * 1,000 terms of a site with 3,000). Each is read by its term ID, or
	 * once for all members.
	 *
	 * @param string $sql Statement.
	 */
	private function assert_read_by_keys( string $sql ): void {
		global $wpdb;

		$steps = array();
		$first = array();

		foreach ( $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $step ) {
			if ( null === $step['table'] ) {
				// A derived table of constants reads no table.
				continue;
			}

			// A table is read once when the database starts with it or keeps it in a join buffer.
			$id                      = (string) $step['id'];
			$first[ $id ]          ??= $step['table'];
			$steps[ $step['table'] ] = array(
				'type' => (string) $step['type'],
				'key'  => (string) $step['key'],
				'once' => $first[ $id ] === $step['table'] || str_contains( (string) ( $step['Extra'] ?? '' ), 'join buffer' ),
			);
		}

		$this->assertSame( 'eq_ref', $steps['p']['type'] ?? null, 'Each member and parent post is read by its ID.' );
		$this->assertSame( array( 'eq_ref', 'PRIMARY' ), array( $steps['t']['type'] ?? null, $steps['t']['key'] ?? null ), 'Each member and parent term is read by its ID.' );

		foreach ( array( 'mtt', 'tt' ) as $alias ) {
			$this->assertArrayHasKey( $alias, $steps );
			$this->assertNotSame( 'taxonomy', $steps[ $alias ]['key'], "The terms ({$alias}) are never looked up by their taxonomy." );
			$this->assertTrue( 'term_id_taxonomy' === $steps[ $alias ]['key'] || $steps[ $alias ]['once'], "The terms ({$alias}) are read by their term ID, or once for all members: {$steps[ $alias ]['type']}" );
		}
	}

	/**
	 * Rows sorted as the test compares them.
	 *
	 * @param list<array{int,int,string}> $rows Rows.
	 * @return list<array{int,int,string}>
	 */
	private static function sorted( array $rows ): array {
		sort( $rows );
		return $rows;
	}
}
