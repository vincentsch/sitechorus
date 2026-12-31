<?php
/**
 * WordPress's built-in sitemaps, per edition, with alternates.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Seo\Integrations\SitemapRenderer;
use SimpleXMLElement;

final class SitemapsTest extends SearchEngineTestCase {

	public function set_up(): void {
		parent::set_up();

		// The test suite gives every test a new WordPress environment without the sitemaps' query variables.
		wp_sitemaps_get_server()->register_rewrites();
	}

	/**
	 * The entries of a child sitemap, as WordPress's provider lists them at an address.
	 *
	 * @param string $url      Address the sitemap is served at.
	 * @param string $provider Provider name.
	 * @param string $subtype  Post type or taxonomy, empty for users.
	 * @return list<string>
	 */
	private function locations( string $url, string $provider, string $subtype = '' ): array {
		$this->visit( $url );

		$list = wp_sitemaps_get_server()->registry->get_provider( $provider )->get_url_list( 1, $subtype );

		return array_values( array_map( static fn ( array $entry ): string => (string) $entry['loc'], $list ) );
	}

	/**
	 * The XML of a child sitemap as WordPress renders it at an address.
	 *
	 * @param string $url      Address the sitemap is served at.
	 * @param string $provider Provider name.
	 * @param string $subtype  Post type or taxonomy.
	 * @return string
	 */
	private function xml( string $url, string $provider, string $subtype ): string {
		$this->visit( $url );

		$server = wp_sitemaps_get_server();
		$this->assertInstanceOf( SitemapRenderer::class, $server->renderer );

		return (string) $server->renderer->get_sitemap_xml( $server->registry->get_provider( $provider )->get_url_list( 1, $subtype ) );
	}

	/**
	 * The alternates of each entry of sitemap XML: address => language => address.
	 *
	 * @param string $xml Sitemap XML.
	 * @return array<string,array<string,string>>
	 */
	private static function alternates( string $xml ): array {
		$urlset = new SimpleXMLElement( $xml );
		$found  = array();

		foreach ( $urlset->url as $url ) {
			$links = array();

			foreach ( $url->children( 'http://www.w3.org/1999/xhtml' )->link as $link ) {
				$attributes                                = $link->attributes();
				$links[ (string) $attributes['hreflang'] ] = (string) $attributes['href'];
			}

			$found[ (string) $url->loc ] = $links;
		}

		return $found;
	}

	public function test_each_edition_lists_its_own_posts(): void {
		$english = $this->locations( 'http://example.org/wp-sitemap-posts-post-1.xml', 'posts', 'post' );
		$german  = $this->locations( 'http://example.org/de/wp-sitemap-posts-post-1.xml', 'posts', 'post' );

		sort( $english );
		sort( $german );

		$this->assertSame( array( 'http://example.org/pickles/', 'http://example.org/tomatoes-1/', 'http://example.org/tomatoes-2/', 'http://example.org/tomatoes-3/' ), $english );
		// The English original German listings show is not in the German sitemap.
		$this->assertSame( array( 'http://example.org/de/tomaten-1/', 'http://example.org/de/tomaten-2/', 'http://example.org/de/tomaten-3/' ), $german );

		$pages = $this->locations( 'http://example.org/de/wp-sitemap-posts-page-1.xml', 'posts', 'page' );
		sort( $pages );
		$this->assertSame( array( 'http://example.org/de/', 'http://example.org/de/tagebuch/', 'http://example.org/de/ueber-uns/', 'http://example.org/de/ueber-uns/team/' ), $pages );
	}

	public function test_each_edition_lists_its_terms_with_own_content(): void {
		$english = $this->locations( 'http://example.org/wp-sitemap-taxonomies-category-1.xml', 'taxonomies', 'category' );
		$german  = $this->locations( 'http://example.org/de/wp-sitemap-taxonomies-category-1.xml', 'taxonomies', 'category' );

		sort( $english );

		$this->assertSame( array( 'http://example.org/category/garden/', 'http://example.org/category/preserves/' ), $english );
		// The German category that lists only an English original is left out.
		$this->assertSame( array( 'http://example.org/de/category/garten/' ), $german );
	}

	public function test_each_edition_lists_its_authors(): void {
		$gardener = self::factory()->user->create( array( 'user_nicename' => 'gardener' ) );
		$baker    = self::factory()->user->create( array( 'user_nicename' => 'baker' ) );
		$this->post_in(
			'de',
			array(
				'post_title'  => 'Brot',
				'post_author' => $gardener,
			)
		);
		$this->post_in(
			'en',
			array(
				'post_title'  => 'Bread',
				'post_author' => $baker,
			)
		);

		$english = $this->locations( 'http://example.org/wp-sitemap-users-1.xml', 'users' );
		$german  = $this->locations( 'http://example.org/de/wp-sitemap-users-1.xml', 'users' );

		$this->assertContains( 'http://example.org/author/baker/', $english );
		$this->assertNotContains( 'http://example.org/author/gardener/', $english );
		$this->assertContains( 'http://example.org/de/author/gardener/', $german );
		$this->assertNotContains( 'http://example.org/de/author/baker/', $german );
	}

	public function test_entries_carry_their_alternates(): void {
		$english = self::alternates( $this->xml( 'http://example.org/wp-sitemap-posts-post-1.xml', 'posts', 'post' ) );

		$this->assertSame(
			array(
				'en'        => 'http://example.org/tomatoes-2/',
				'de'        => 'http://example.org/de/tomaten-2/',
				'x-default' => 'http://example.org/tomatoes-2/',
			),
			$english['http://example.org/tomatoes-2/']
		);
		// The hidden French version never appears; an English-only post has none.
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $english['http://example.org/tomatoes-1/'] ) );
		$this->assertSame( array(), $english['http://example.org/pickles/'] );

		$german = self::alternates( $this->xml( 'http://example.org/de/wp-sitemap-posts-post-1.xml', 'posts', 'post' ) );
		$this->assertSame( $english['http://example.org/tomatoes-2/'], $german['http://example.org/de/tomaten-2/'] );

		$terms = self::alternates( $this->xml( 'http://example.org/wp-sitemap-taxonomies-category-1.xml', 'taxonomies', 'category' ) );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $terms['http://example.org/category/garden/'] ) );
		// The German counterpart lists no posts of its own.
		$this->assertSame( array(), $terms['http://example.org/category/preserves/'] );

		$xml = $this->xml( 'http://example.org/wp-sitemap-posts-post-1.xml', 'posts', 'post' );
		$this->assertStringContainsString( 'xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xml );
		$this->assertStringContainsString( '<?xml-stylesheet', $xml );
	}

	public function test_a_post_with_a_password_is_nobodys_alternate_and_has_none(): void {
		$this->protect( 'post_de_2', 'garlic' );

		$english = self::alternates( $this->xml( 'http://example.org/wp-sitemap-posts-post-1.xml', 'posts', 'post' ) );
		$this->assertSame( array(), $english['http://example.org/tomatoes-2/'] );
		$this->assertSame( array( 'en', 'de', 'x-default' ), array_keys( $english['http://example.org/tomatoes-1/'] ) );

		// WordPress lists the post itself; SiteChorus adds no links to its entry.
		$german = self::alternates( $this->xml( 'http://example.org/de/wp-sitemap-posts-post-1.xml', 'posts', 'post' ) );
		$this->assertSame( array(), $german['http://example.org/de/tomaten-2/'] );
	}

	public function test_author_entries_carry_their_alternates_where_the_author_has_posts_of_their_own(): void {
		$gardener = self::factory()->user->create(
			array(
				'user_nicename' => 'gardener',
				'role'          => 'author',
			)
		);
		$baker    = self::factory()->user->create(
			array(
				'user_nicename' => 'baker',
				'role'          => 'author',
			)
		);

		// The gardener writes in both languages (and in the hidden French), the baker only in German.
		foreach ( array( 'post_en_1', 'post_de_1', 'french' ) as $key ) {
			wp_update_post(
				array(
					'ID'          => $this->ids[ $key ],
					'post_author' => $gardener,
				)
			);
		}

		wp_update_post(
			array(
				'ID'          => $this->ids['post_de_2'],
				'post_author' => $baker,
			)
		);

		$both = array(
			'en'        => 'http://example.org/author/gardener/',
			'de'        => 'http://example.org/de/author/gardener/',
			'x-default' => 'http://example.org/author/gardener/',
		);

		$english = self::alternates( $this->xml( 'http://example.org/wp-sitemap-users-1.xml', 'users', '' ) );
		$german  = self::alternates( $this->xml( 'http://example.org/de/wp-sitemap-users-1.xml', 'users', '' ) );

		$this->assertSame( $both, $english['http://example.org/author/gardener/'] );
		$this->assertSame( $both, $german['http://example.org/de/author/gardener/'] );
		$this->assertSame( array(), $german['http://example.org/de/author/baker/'] );
		$this->assertArrayNotHasKey( 'http://example.org/author/baker/', $english );
	}

	public function test_hidden_editions_have_no_sitemap(): void {
		foreach ( array( '', 'editor' ) as $role ) {
			$this->as_role(
				$role,
				function (): void {
					$this->visit( 'http://example.org/fr/wp-sitemap.xml' );
					$this->assertTrue( is_404() );
					$this->assertSame( '', get_query_var( 'sitemap' ) );
				}
			);
		}
	}

	public function test_robots_txt_lists_every_live_editions_sitemap(): void {
		$this->visit( 'http://example.org/robots.txt' );

		$robots = apply_filters( 'robots_txt', '', true );

		$this->assertStringContainsString( 'Sitemap: http://example.org/wp-sitemap.xml', $robots );
		$this->assertStringContainsString( 'Sitemap: http://example.org/de/wp-sitemap.xml', $robots );
		$this->assertStringNotContainsString( '/fr/', $robots );
		$this->assertSame( '', apply_filters( 'robots_txt', '', false ) );
	}

	public function test_a_home_listing_posts_carries_its_alternates(): void {
		update_option( 'show_on_front', 'posts' );

		$english = self::alternates( $this->xml( 'http://example.org/wp-sitemap-posts-page-1.xml', 'posts', 'page' ) );
		$german  = self::alternates( $this->xml( 'http://example.org/de/wp-sitemap-posts-page-1.xml', 'posts', 'page' ) );

		$expected = array(
			'en'        => 'http://example.org/',
			'de'        => 'http://example.org/de/',
			'x-default' => 'http://example.org/',
		);

		$this->assertSame( $expected, $english['http://example.org/'] );
		$this->assertSame( $expected, $german['http://example.org/de/'] );
	}
}
