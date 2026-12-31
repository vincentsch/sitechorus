<?php
/**
 * The export of a site with many thousand pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Export;

use SiteChorus\Content\EditionTerms;
use SiteChorus\Export\Exporter;
use SiteChorus\Export\ExportReader;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\EditionsTestCase;

final class ExportSizeTest extends EditionsTestCase {

	private const PAGES    = 5000;
	private const EDITIONS = array( 'en', 'de', 'fr' );

	/**
	 * Write the pages with their two versions each straight into WordPress's
	 * tables, as a site has them: content, a parent, their language and the
	 * group meta. Every tenth page's parent is the last page of its language,
	 * so paths need parents that come much later.
	 *
	 * @return int ID of the first page.
	 */
	private function write_pages(): int {
		global $wpdb;

		$first   = 1 + (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
		$last    = self::PAGES - 1;
		$content = str_repeat( '<!-- wp:paragraph --><p>Water in the morning, and only at the roots.</p><!-- /wp:paragraph -->', 20 );
		$now     = current_time( 'mysql', true );

		foreach ( self::EDITIONS as $position => $edition ) {
			$term = get_term_by( 'slug', $edition, EditionTerms::POST_TAXONOMY );
			$this->assertInstanceOf( \WP_Term::class, $term );
			$offset = $first + $position * self::PAGES;

			foreach ( array_chunk( range( 0, self::PAGES - 1 ), 1000 ) as $numbers ) {
				$posts     = array();
				$meta      = array();
				$languages = array();

				foreach ( $numbers as $number ) {
					$id          = $offset + $number;
					$parent      = 0 === $number % 10 ? $offset + $last : ( $last === $number ? 0 : $offset + $number - $number % 10 );
					$group       = sprintf( '01KDXB2Q7M4Z9T6R8V0W%06d', $number );
					$posts[]     = $wpdb->prepare( "( %d, 'page', 'publish', %s, %s, %d, %s, %s, '', '', '', '', %s, %s, %s, %s )", $id, "A page about gardens, number {$number}", "a-page-about-gardens-number-{$number}-{$edition}", $parent, "https://www.example.org/?page_id={$id}", $content, $now, $now, $now, $now );
					$meta[]      = $wpdb->prepare( "( %d, '_sitechorus_group', %s ), ( %d, '_sitechorus_role', %s )", $id, $group, $id, 0 === $position ? 'original' : 'translation' );
					$languages[] = $wpdb->prepare( '( %d, %d )', $id, $term->term_taxonomy_id );

					if ( $position > 0 ) {
						$meta[] = $wpdb->prepare( "( %d, '_sitechorus_source_id', %d ), ( %d, '_sitechorus_origin', 'machine:wordpress-ai' )", $id, $first + $number, $id );
					}
				}

				$wpdb->query( "INSERT INTO {$wpdb->posts} ( ID, post_type, post_status, post_title, post_name, post_parent, guid, post_content, post_excerpt, to_ping, pinged, post_content_filtered, post_date, post_date_gmt, post_modified, post_modified_gmt ) VALUES " . implode( ', ', $posts ) );
				$wpdb->query( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES " . implode( ', ', $meta ) );
				$wpdb->query( "INSERT INTO {$wpdb->term_relationships} ( object_id, term_taxonomy_id ) VALUES " . implode( ', ', $languages ) );
			}//end foreach
		}//end foreach

		return $first;
	}

	public function test_fifteen_thousand_pages_take_little_memory_and_one_query_per_batch_and_kind(): void {
		global $wpdb;

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French' );
		$first = $this->write_pages();
		$posts = self::PAGES * count( self::EDITIONS );
		$this->assertSame( $posts, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID >= %d", $first ) ) );
		wp_cache_flush();

		$queries = $wpdb->num_queries;
		$used    = memory_get_usage();
		memory_reset_peak_usage();

		$document = ( new Exporter() )->export( Actor::system() );
		$this->assertGreaterThan( 5 * MB_IN_BYTES, strlen( Exporter::to_json( $document ) ) );

		// What the rest of the process held before does not count, such as earlier tests.
		$peak    = memory_get_peak_usage() - $used;
		$queries = $wpdb->num_queries - $queries;

		$this->assertLessThan( 96 * MB_IN_BYTES, $peak, 'The export and its JSON fit into a request with the default limit of 128 MB.' );

		// At most four queries per batch of posts (the posts, their meta, their languages, parents outside the batch) and some for everything else.
		$batches = intdiv( $posts, ExportReader::BATCH ) + 1;
		$this->assertLessThanOrEqual( 4 * $batches + 20, $queries );

		$this->assertCount( self::PAGES, $document['groups'] );
		$this->assertCount( 2 * self::PAGES, $document['provenance'] );
		$this->assertSame( $posts, array_sum( array_map( static fn ( array $group ): int => count( $group['members'] ), $document['groups'] ) ) );

		$members = $document['groups'][11]['members'];
		$slug    = static fn ( int $number, string $edition ): string => "a-page-about-gardens-number-{$number}-{$edition}";
		$this->assertSame( array( $first + 11, $first + self::PAGES + 11, $first + 2 * self::PAGES + 11 ), array_column( $members, 'id' ) );
		$this->assertSame( self::EDITIONS, array_column( $members, 'edition' ) );
		$this->assertSame(
			array_map( static fn ( string $edition ): string => implode( '/', array( $slug( self::PAGES - 1, $edition ), $slug( 10, $edition ), $slug( 11, $edition ) ) ), self::EDITIONS ),
			array_column( $members, 'path' ),
			'The topmost parent comes in a much later batch.'
		);
	}
}
