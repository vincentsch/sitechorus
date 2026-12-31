<?php
/**
 * Translated bases of an edition: request paths and links.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Routing;

use PHPUnit\Framework\TestCase;
use SiteChorus\Routing\BaseMap;

final class BaseMapTest extends TestCase {

	/**
	 * German bases: categories at c (earlier kategorie), tags at t, products
	 * (single base product, archive base products) at produkte, the author
	 * base kept, and seite for pages (earlier s).
	 */
	private function german(): BaseMap {
		return new BaseMap(
			array(
				array(
					'group'              => 'taxonomies',
					'name'               => 'category',
					'single'             => 'category',
					'archive'            => '',
					'single_translated'  => 'c',
					'archive_translated' => '',
					'single_previous'    => array( 'kategorie' ),
					'archive_previous'   => array(),
				),
				array(
					'group'              => 'taxonomies',
					'name'               => 'post_tag',
					'single'             => 'tag',
					'archive'            => '',
					'single_translated'  => 't',
					'archive_translated' => '',
					'single_previous'    => array(),
					'archive_previous'   => array(),
				),
				array(
					'group'              => 'post_types',
					'name'               => 'product',
					'single'             => 'product',
					'archive'            => 'products',
					'single_translated'  => 'produkte',
					'archive_translated' => 'produkte',
					'single_previous'    => array(),
					'archive_previous'   => array(),
				),
			),
			array(
				'main'       => 'page',
				'translated' => 'seite',
				'previous'   => array( 's' ),
			)
		);
	}

	public function test_translated_bases_map_back_to_the_main_bases(): void {
		$map = $this->german();

		$this->assertSame( 'category/garten/', $map->to_main( 'c/garten/' ) );
		$this->assertSame( 'category/garten/feed/', $map->to_main( 'c/garten/feed/' ) );
		$this->assertSame( 'category/garten/page/2/', $map->to_main( 'c/garten/seite/2/' ) );
		$this->assertSame( 'tag/beete/', $map->to_main( 't/beete/' ) );
		$this->assertSame( 'page/3/', $map->to_main( 'seite/3/' ) );
		$this->assertSame( 'startseite/', $map->to_main( 'startseite/' ) );
		$this->assertSame( 'cat/', $map->to_main( 'cat/' ), 'Only whole segments are bases.' );
		$this->assertSame( 'c/', $map->to_main( 'c/' ), 'A single base on its own is an ordinary address, such as a page.' );
		$this->assertSame( 'kategorie/', $map->to_main( 'kategorie/' ) );
		$this->assertSame( 'c/', $map->to_translated( $map->to_main( 'c/' ) ) );
	}

	public function test_a_post_type_base_maps_to_its_archive_or_its_single_base(): void {
		$map = $this->german();

		$this->assertSame( 'products/', $map->to_main( 'produkte/' ) );
		$this->assertSame( 'products', $map->to_main( 'produkte' ) );
		$this->assertSame( 'products/page/2/', $map->to_main( 'produkte/seite/2/' ) );
		$this->assertSame( 'products/feed/', $map->to_main( 'produkte/feed/' ) );
		$this->assertSame( 'products/feed/atom/', $map->to_main( 'produkte/feed/atom/' ) );
		$this->assertSame( 'product/gartenschere/', $map->to_main( 'produkte/gartenschere/' ) );
		$this->assertSame( 'product/gartenschere/feed/', $map->to_main( 'produkte/gartenschere/feed/' ) );
		$this->assertSame( 'product/gartenschere/embed/', $map->to_main( 'produkte/gartenschere/embed/' ) );
	}

	public function test_earlier_bases_map_back_too(): void {
		$map = $this->german();

		$this->assertSame( 'category/garten/', $map->to_main( 'kategorie/garten/' ) );
		$this->assertSame( 'category/garten/page/2/', $map->to_main( 'kategorie/garten/s/2/' ) );
	}

	public function test_main_and_earlier_bases_translate_to_the_current_ones(): void {
		$map = $this->german();

		$this->assertSame( 'c/garten/', $map->to_translated( 'category/garten/' ) );
		$this->assertSame( 'c/garten/seite/2/', $map->to_translated( 'category/garten/page/2/' ) );
		$this->assertSame( 'produkte/', $map->to_translated( 'products/' ) );
		$this->assertSame( 'produkte/gartenschere/', $map->to_translated( 'product/gartenschere/' ) );
		$this->assertSame( 'category/', $map->to_translated( 'category/' ), 'A post named like a single base stays.' );

		foreach ( array( 'c/garten/', 'produkte/', 'produkte/gartenschere/', 't/beete/seite/2/', 'ueber-uns/' ) as $current ) {
			$this->assertSame( $current, $map->to_translated( $map->to_main( $current ) ), $current );
		}

		$this->assertSame( 'c/garten/', $map->to_translated( $map->to_main( 'kategorie/garten/' ) ) );
	}

	public function test_links_translate_only_the_base_of_their_kind(): void {
		$map = $this->german();

		$this->assertSame( 'c/garten/', $map->link_path( 'category/garten/', 'taxonomies', 'category' ) );
		$this->assertSame( 'category/garten/', $map->link_path( 'category/garten/', 'taxonomies', 'post_tag' ) );
		$this->assertSame( 'produkte/gartenschere/', $map->link_path( 'product/gartenschere/', 'post_types', 'product' ) );
		$this->assertSame( 'produkte/', $map->link_path( 'products/', 'post_types', 'product', BaseMap::ARCHIVE ) );
		$this->assertSame( 'author/anna/', $map->link_path( 'author/anna/', 'author', '' ) );
	}

	public function test_pagination_links_use_the_translated_word_once(): void {
		$map = $this->german();

		$this->assertSame( 'c/garten/seite/3/', $map->page_link_path( 'c/garten/seite/2/page/3/', 3 ) );
		$this->assertSame( 'c/garten/', $map->page_link_path( 'c/garten/seite/2/', 1 ) );
		$this->assertSame( 'seite/2/', $map->page_link_path( 'page/2/', 2 ) );
		$this->assertSame( 'c/garten/seite/4/', $map->page_link_path( 'c/garten/page/4/' ) );
		$this->assertSame( 'c/garten/', $map->page_link_path( 'c/garten/' ) );
	}

	public function test_an_empty_map_changes_nothing(): void {
		$map = BaseMap::none();

		$this->assertTrue( $map->is_empty() );
		$this->assertSame( 'category/garten/', $map->to_main( 'category/garten/' ) );
		$this->assertSame( 'category/garten/page/2/', $map->to_translated( 'category/garten/page/2/' ) );
		$this->assertSame( 'page/2/', $map->page_link_path( 'page/2/', 2 ) );
	}

	/**
	 * German bases under the permalink structure /thema/%postname%/: the
	 * front translated to artikel (earlier beitrag), categories under the
	 * front at kategorie (earlier rubrik), the author base kept, a product
	 * type at the root (with_front off) at produkte, the search word
	 * artikel/finden, and seite for pages.
	 */
	private function german_with_front(): BaseMap {
		return new BaseMap(
			array(
				array(
					'group'              => 'taxonomies',
					'name'               => 'category',
					'single'             => 'thema/category',
					'archive'            => '',
					'single_translated'  => 'thema/kategorie',
					'archive_translated' => '',
					'single_previous'    => array( 'thema/rubrik' ),
					'archive_previous'   => array(),
				),
				array(
					'group'              => 'post_types',
					'name'               => 'product',
					'single'             => 'produkt',
					'archive'            => 'produkt',
					'single_translated'  => 'produkte',
					'archive_translated' => 'produkte',
					'single_previous'    => array(),
					'archive_previous'   => array(),
				),
				array(
					'group'              => 'search',
					'name'               => '',
					'single'             => 'search',
					'archive'            => '',
					'single_translated'  => 'artikel/finden',
					'archive_translated' => '',
					'single_previous'    => array(),
					'archive_previous'   => array(),
				),
			),
			array(
				'main'       => 'page',
				'translated' => 'seite',
				'previous'   => array(),
			),
			array(
				'main'       => 'thema',
				'translated' => 'artikel',
				'previous'   => array( 'beitrag' ),
			)
		);
	}

	public function test_the_translated_and_earlier_fronts_map_back_to_the_main_front(): void {
		$map = $this->german_with_front();

		$this->assertSame( 'thema/garten-tipps/', $map->to_main( 'artikel/garten-tipps/' ) );
		$this->assertSame( 'thema/garten-tipps', $map->to_main( 'artikel/garten-tipps' ), 'A structure without a trailing slash keeps it so.' );
		$this->assertSame( 'thema/garten-tipps/', $map->to_main( 'beitrag/garten-tipps/' ) );
		$this->assertSame( 'thema/garten-tipps/', $map->to_main( 'thema/garten-tipps/' ), 'The main front stays, and redirects.' );
		$this->assertSame( 'thema/2026/01/', $map->to_main( 'artikel/2026/01/' ) );
		$this->assertSame( 'thema/garten-tipps/feed/', $map->to_main( 'artikel/garten-tipps/feed/' ) );
		$this->assertSame( 'thema/author/anna/', $map->to_main( 'artikel/author/anna/' ), 'A part without a translation of its own follows the front.' );
		$this->assertSame( 'thema/page/2/', $map->to_main( 'artikel/seite/2/' ) );
		$this->assertSame( 'artikel/', $map->to_main( 'artikel/' ), 'The front on its own is an ordinary address, such as a page.' );
		$this->assertSame( 'artikelserie/', $map->to_main( 'artikelserie/' ), 'Only whole segments are the front.' );
	}

	public function test_a_front_that_is_the_first_part_of_the_main_front_leaves_the_old_addresses_to_redirect(): void {
		// The structure /blog/artikel/%postname%/, with English posts at /en/blog/<slug>/.
		$map = new BaseMap(
			array(),
			array(
				'main'       => 'page',
				'translated' => '',
				'previous'   => array(),
			),
			array(
				'main'       => 'blog/artikel',
				'translated' => 'blog',
				'previous'   => array(),
			)
		);

		$this->assertSame( 'blog/artikel/garden-tips/', $map->to_main( 'blog/garden-tips/' ) );
		$this->assertSame( 'blog/artikel/author/anna/', $map->to_main( 'blog/author/anna/' ) );
		$this->assertSame( 'blog/artikel/garden-tips/', $map->to_main( 'blog/artikel/garden-tips/' ), 'The old address stays a main path, which WordPress finds and redirects.' );
		$this->assertSame( 'blog/artikel/artikel/', $map->to_main( 'blog/artikel/' ), 'A post with the slug "artikel" under the new front.' );
		$this->assertSame( 'blog/garden-tips/', $map->to_translated( 'blog/artikel/garden-tips/' ) );
	}

	public function test_bases_under_the_front_map_back_with_any_front(): void {
		$map = $this->german_with_front();

		$this->assertSame( 'thema/category/garten/', $map->to_main( 'artikel/kategorie/garten/' ) );
		$this->assertSame( 'thema/category/garten/', $map->to_main( 'thema/kategorie/garten/' ), 'The address from before the front was translated.' );
		$this->assertSame( 'thema/category/garten/', $map->to_main( 'beitrag/rubrik/garten/' ), 'An earlier front with an earlier base, in one step.' );
		$this->assertSame( 'thema/category/garten/page/2/', $map->to_main( 'artikel/kategorie/garten/seite/2/' ) );
		$this->assertSame( 'produkt/gartenschere/', $map->to_main( 'produkte/gartenschere/' ), 'A base at the root is no part of the front.' );
		$this->assertSame( 'search/rosen/', $map->to_main( 'artikel/finden/rosen/' ), 'A base of its own that is longer than the front wins.' );
	}

	public function test_main_paths_below_the_front_get_the_translated_front(): void {
		$map = $this->german_with_front();

		$this->assertSame( 'artikel/garten-tipps/', $map->to_translated( 'thema/garten-tipps/' ) );
		$this->assertSame( 'artikel/2026/01/02/', $map->to_translated( 'thema/2026/01/02/' ) );
		$this->assertSame( 'artikel/kategorie/garten/seite/2/', $map->to_translated( 'thema/category/garten/page/2/' ) );
		$this->assertSame( 'artikel/author/anna/', $map->to_translated( 'thema/author/anna/' ) );
		$this->assertSame( 'thema/', $map->to_translated( 'thema/' ) );
		$this->assertSame( 'produkte/gartenschere/', $map->to_translated( 'produkt/gartenschere/' ) );
		$this->assertSame( 'artikel/finden/rosen/', $map->to_translated( 'search/rosen/' ) );
		$this->assertSame( 'ueber-uns/', $map->to_translated( 'ueber-uns/' ) );

		foreach ( array( 'artikel/garten-tipps/', 'artikel/garten-tipps', 'artikel/kategorie/garten/', 'artikel/author/anna/', 'artikel/2026/', 'produkte/', 'artikel/finden/rosen/', 'ueber-uns/', 'artikel/' ) as $current ) {
			$this->assertSame( $current, $map->to_translated( $map->to_main( $current ) ), $current );
		}

		foreach ( array( 'thema/garten-tipps/', 'beitrag/garten-tipps/', 'thema/kategorie/garten/', 'beitrag/rubrik/garten/' ) as $old ) {
			$this->assertNotSame( $old, $map->to_translated( $map->to_main( $old ) ), $old . ' redirects.' );
		}
	}

	public function test_links_get_the_front_also_without_a_base_of_their_own(): void {
		$map = $this->german_with_front();

		$this->assertSame( 'artikel/garten-tipps/', $map->front_path( 'thema/garten-tipps/' ) );
		$this->assertSame( 'artikel/%postname%/', $map->front_path( 'thema/%postname%/' ), 'The editor\'s placeholder stays.' );
		$this->assertSame( 'artikel/2026/01/', $map->front_path( 'thema/2026/01/' ) );
		$this->assertSame( 'artikel/kategorie/garten/', $map->link_path( 'thema/category/garten/', 'taxonomies', 'category' ) );
		$this->assertSame( 'artikel/tag/beete/', $map->link_path( 'thema/tag/beete/', 'taxonomies', 'post_tag' ), 'A kind without an item falls back to the front.' );
		$this->assertSame( 'artikel/author/anna/', $map->link_path( 'thema/author/anna/', 'author', '' ) );
		$this->assertSame( 'produkte/gartenschere/', $map->link_path( 'produkt/gartenschere/', 'post_types', 'product' ) );
		$this->assertSame( 'artikel/finden/rosen/', $map->link_path( 'search/rosen/', 'search', '' ) );
		$this->assertSame( 'ueber-uns/', $map->front_path( 'ueber-uns/' ), 'Pages never carry the front.' );
		$this->assertSame( 'artikel', $map->front() );
	}

	public function test_a_front_back_at_the_main_word_keeps_redirecting_its_earlier_value(): void {
		$map = new BaseMap(
			array(),
			array(
				'main'       => 'page',
				'translated' => '',
				'previous'   => array(),
			),
			array(
				'main'       => 'thema',
				'translated' => '',
				'previous'   => array( 'artikel' ),
			)
		);

		$this->assertFalse( $map->is_empty() );
		$this->assertSame( 'thema/garten-tipps/', $map->to_main( 'artikel/garten-tipps/' ) );
		$this->assertSame( 'thema/garten-tipps/', $map->to_translated( 'thema/garten-tipps/' ) );
		$this->assertSame( 'thema/garten-tipps/', $map->front_path( 'thema/garten-tipps/' ) );
		$this->assertSame( '', $map->front() );
	}

	public function test_a_front_without_fixed_words_in_the_structure_does_nothing(): void {
		$map = new BaseMap(
			array(),
			array(
				'main'       => 'page',
				'translated' => '',
				'previous'   => array(),
			),
			array(
				'main'       => '',
				'translated' => 'artikel',
				'previous'   => array( 'beitrag' ),
			)
		);

		$this->assertTrue( $map->is_empty() );
		$this->assertSame( 'garten-tipps/', $map->front_path( 'garten-tipps/' ) );
		$this->assertSame( 'artikel/garten-tipps/', $map->to_main( 'artikel/garten-tipps/' ) );
	}
}
