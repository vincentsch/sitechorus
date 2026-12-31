<?php
/**
 * Rank Math's output per edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- Rank Math's own hook names.

use RankMath\Helper;
use RankMath\OpenGraph\Facebook;
use RankMath\Paper\Paper;
use RankMath\Sitemap\Providers\Author;
use RankMath\Sitemap\Providers\Post_Type;
use RankMath\Sitemap\Providers\Taxonomy;
use SiteChorus\Seo\Integrations\RankMath;

/**
 * @group rank-math
 */
final class RankMathOutputTest extends PluginOutputTestCase {

	protected function sitemap_index(): string {
		return 'sitemap_index.xml';
	}

	protected function noindex_post( int $post_id ): void {
		update_post_meta( $post_id, 'rank_math_robots', array( 'noindex' ) );
	}

	protected function plugin_noindex(): bool {
		$robots = (array) apply_filters(
			'rank_math/frontend/robots',
			array(
				'index'  => 'index',
				'follow' => 'follow',
			)
		);

		return 'noindex' === ( $robots['index'] ?? '' );
	}

	protected function plugin_canonical( string $canonical ): string {
		return (string) apply_filters( 'rank_math/frontend/canonical', $canonical );
	}

	protected function plugin_open_graph_locales(): array {
		$this->assertSame( 2, has_action( 'rank_math/opengraph/facebook', array( RankMath::class, 'og_locale_alternates' ) ) );

		$printer = new class() {
			/**
			 * Tags printed.
			 *
			 * @var list<string>
			 */
			public array $printed = array();

			public function tag( string $property, string $content ): void {
				$this->printed[] = $content;
			}
		};

		RankMath::og_locale_alternates( $printer );

		return array_merge( array( (string) apply_filters( 'rank_math/opengraph/facebook/og_locale', 'xx_XX' ) ), $printer->printed );
	}

	protected function plugin_schema_language(): string {
		return (string) apply_filters( 'rank_math/schema/language', 'en-US' );
	}

	protected function sitemap_posts(): array {
		$links = ( new Post_Type() )->get_sitemap_links( 'post', 100, 1 );
		$posts = array();

		// The provider lists the posts page first; its posts are those with a post's address.
		$addresses = array_flip(
			array_map(
				static fn ( int $id ): string => (string) get_permalink( $id ),
				get_posts(
					array(
						'post_type'   => 'post',
						'post_status' => 'publish',
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				)
			)
		);

		foreach ( $links as $link ) {
			if ( isset( $addresses[ (string) $link['loc'] ] ) ) {
				$posts[] = (string) $link['loc'];
			}
		}

		return $posts;
	}

	protected function plugin_post_canonical( int $post_id ): string {
		$canonical = (string) Paper::reset()->get_canonical();

		$this->assertSame( $post_id, get_queried_object_id(), 'Rank Math works the canonical out for the page visited last.' );

		return $canonical;
	}

	protected function home_title_key(): string {
		return 'rank-math-options-titles/homepage_title';
	}

	protected function plugin_home_title(): string {
		RankMath::read_settings_again();

		return (string) Helper::get_settings( 'titles.homepage_title' );
	}

	public function test_og_url_names_the_main_address_of_content_that_is_not_translated(): void {
		$this->translate_only_pages();

		foreach ( array( 'pickles/', 'category/garden/page/2/' ) as $path ) {
			$this->visit( 'http://example.org/de/' . $path );
			Paper::reset();
			ob_start();
			( new Facebook() )->url();

			$this->assertStringContainsString( 'content="http://example.org/' . $path . '"', (string) ob_get_clean() );
		}
	}

	public function test_the_sitemaps_of_other_languages_leave_out_terms_and_authors_that_are_not_translated(): void {
		$this->translate_only_pages();
		$author = self::factory()->user->create(
			array(
				'user_nicename' => 'baker',
				'role'          => 'author',
			)
		);
		wp_update_post(
			array(
				'ID'          => $this->ids['pickles'],
				'post_author' => $author,
			)
		);
		$listed = function ( string $home, object $provider, string $type ): array {
			$this->visit( $home );
			set_query_var( 'sitemap', $type );

			return array_map( static fn ( array $link ): string => (string) $link['loc'], $provider->get_sitemap_links( $type, 100, 1 ) );
		};

		$this->assertContains( 'http://example.org/category/garden/', $listed( 'http://example.org/', new Taxonomy(), 'category' ) );
		$this->assertSame( array(), $listed( 'http://example.org/de/', new Taxonomy(), 'category' ) );
		$this->assertContains( 'http://example.org/author/baker/', $listed( 'http://example.org/', new Author(), 'author' ) );
		$this->assertSame( array(), $listed( 'http://example.org/de/', new Author(), 'author' ) );
	}

	public function test_a_stand_in_posts_page_is_left_out_of_the_sitemap(): void {
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( '', (string) apply_filters( 'rank_math/sitemap/url', "<url><loc>http://example.org/blog/</loc></url>\n", array( 'loc' => 'http://example.org/blog/' ) ), 'The English posts page is not German.' );
		$this->assertNotSame( '', (string) apply_filters( 'rank_math/sitemap/url', "<url><loc>http://example.org/de/tagebuch/</loc></url>\n", array( 'loc' => 'http://example.org/de/tagebuch/' ) ) );
		$this->assertFalse( apply_filters( 'rank_math/sitemap/enable_caching', true ) );
	}
}
