<?php
/**
 * Search engine output of a site with one language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo;

use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\HeadTags;
use SiteChorus\Tests\Support\RequestsTestCase;

final class SingleEditionTest extends RequestsTestCase {

	public function test_pages_print_no_hreflang_and_the_sitemap_is_wordpress_own(): void {
		// The test suite gives every test a new WordPress environment without the sitemaps' query variables,
		// and the server made at startup knows the permalinks of that moment.
		$GLOBALS['wp_sitemaps'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Made anew with this test's permalinks.
		wp_sitemaps_get_server()->register_rewrites();
		$category = self::factory()->category->create( array( 'name' => 'Garden' ) );
		self::factory()->post->create(
			array(
				'post_title'    => 'Tomatoes',
				'post_name'     => 'tomatoes',
				'post_category' => array( $category ),
			)
		);

		foreach ( array( 'http://example.org/tomatoes/', 'http://example.org/category/garden/', 'http://example.org/' ) as $url ) {
			$this->visit( $url );
			do_action( 'wp' );

			ob_start();
			HeadTags::alternates();
			$head = (string) ob_get_clean();

			$this->assertStringNotContainsString( 'hreflang', $head, $url );
			$this->assertStringNotContainsString( 'og:locale', $head, $url );
			$this->assertSame( 'no_counterparts', Alternates::current()->exclusion(), $url );
		}

		$this->visit( 'http://example.org/wp-sitemap-posts-post-1.xml' );
		$server = wp_sitemaps_get_server();
		$list   = $server->registry->get_provider( 'posts' )->get_url_list( 1, 'post' );

		$this->assertSame( array( 'http://example.org/tomatoes/' ), wp_list_pluck( $list, 'loc' ) );
		$this->assertSame( ( new \WP_Sitemaps_Renderer() )->get_sitemap_xml( $list ), $server->renderer->get_sitemap_xml( $list ) );
		// robots.txt names only the one sitemap.
		preg_match_all( '/^Sitemap: (.+)$/m', (string) apply_filters( 'robots_txt', '', true ), $sitemaps );
		$this->assertSame( array( 'http://example.org/wp-sitemap.xml' ), array_values( array_unique( $sitemaps[1] ) ) );
	}
}
