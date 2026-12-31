<?php
/**
 * The SEO Framework's output per edition.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Indexability;
use SiteChorus\Seo\Integrations\SeoPlugin;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\Integrations\Tsf;
use SiteChorus\Seo\NoSeoPlugin;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use WP_Query;

/**
 * @group tsf
 */
final class TsfOutputTest extends PluginOutputTestCase {

	protected function sitemap_index(): string {
		return 'sitemap.xml';
	}

	protected function noindex_post( int $post_id ): void {
		update_post_meta( $post_id, '_genesis_noindex', 1 );
	}

	protected function plugin_noindex(): bool {
		$meta = (array) apply_filters( 'the_seo_framework_robots_meta_array', array(), null, 0 );

		return 'noindex' === ( $meta['noindex'] ?? '' );
	}

	protected function plugin_post_canonical( int $post_id ): string {
		return (string) \The_SEO_Framework\Meta\URI::get_canonical_url( array( 'id' => $post_id ) );
	}

	protected function plugin_canonical( string $canonical ): string {
		$tags = (array) apply_filters(
			'the_seo_framework_meta_render_data',
			array(
				'canonical' => array(
					'tag'        => 'link',
					'attributes' => array(
						'rel'  => 'canonical',
						'href' => $canonical,
					),
				),
			),
			array()
		);

		return (string) ( $tags['canonical']['attributes']['href'] ?? '' );
	}

	protected function plugin_open_graph_locales(): array {
		$tags = (array) apply_filters(
			'the_seo_framework_meta_render_data',
			array(
				'og:locale' => array(
					'attributes' => array(
						'property' => 'og:locale',
						'content'  => 'xx_XX',
					),
				),
			),
			array()
		);

		return array_values( array_map( static fn ( array $tag ): string => (string) $tag['attributes']['content'], $tags ) );
	}

	protected function plugin_schema_language(): string {
		$graph = (array) apply_filters(
			'the_seo_framework_schema_graph_data',
			array(
				array(
					'@type'      => 'WebSite',
					'inLanguage' => 'en-US',
				),
			),
			null
		);

		return (string) $graph[0]['inLanguage'];
	}

	protected function sitemap_posts(): array {
		$args = (array) apply_filters(
			'the_seo_framework_sitemap_nhpt_query_args',
			array(
				'posts_per_page' => 100,
				'post_type'      => array( 'post' ),
				'post_status'    => 'publish',
				'has_password'   => false,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return array_map( static fn ( $id ): string => (string) get_permalink( (int) $id ), ( new WP_Query( $args ) )->posts );
	}

	protected function robots_txt(): string {
		// The plugin keeps its sitemap address for the rest of the request; ask its section filter with the main edition's.
		$sections = (array) apply_filters(
			'the_seo_framework_robots_txt_sections',
			array(
				'sitemaps' => array(
					'sitemaps' => array( 'http://example.org/sitemap.xml' ),
					'priority' => 1000,
				),
			),
			''
		);

		return implode( '', array_map( static fn ( string $url ): string => 'Sitemap: ' . $url . "\n", $sections['sitemaps']['sitemaps'] ) );
	}

	protected function home_title_key(): string {
		return 'autodescription-site-settings/homepage_title';
	}

	protected function plugin_home_title(): string {
		Tsf::read_options_again();

		return (string) tsf()->data()->plugin()->get_option( 'homepage_title' );
	}

	public function test_a_front_page_with_its_own_title_replaces_the_main_languages_homepage_texts(): void {
		tsf()->data()->plugin()->update_option(
			array(
				'homepage_title'       => 'Kitchen and garden notes',
				'homepage_description' => 'A journal about baking and gardening.',
			)
		);
		update_post_meta( $this->ids['startseite'], '_genesis_title', 'Notizen aus Küche und Garten' );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'Kitchen and garden notes', $this->plugin_home_title() );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( '', $this->plugin_home_title(), 'Emptied, the plugin reads the German front page\'s own title.' );
		$this->assertSame( 'A journal about baking and gardening.', (string) tsf()->data()->plugin()->get_option( 'homepage_description' ), 'The front page has no description of its own.' );

		( new SiteTextsService() )->update( Actor::system(), 'de', array( 'texts' => array( $this->home_title_key() => 'Unser Garten' ) ) );
		SiteTextFilters::register_option_filters();
		$this->visit( 'http://example.org/de/' );
		$this->assertSame( 'Unser Garten', $this->plugin_home_title(), 'A German homepage text always wins.' );

		// The plugin keeps its options for the rest of the process; the next test starts in English.
		tsf()->data()->plugin()->flush_cache();
	}

	public function test_generated_descriptions_leave_out_what_the_page_does_not_show(): void {
		$page = $this->post_in(
			'en',
			array(
				'post_type'    => 'page',
				'post_name'    => 'garden-team',
				'post_title'   => 'The garden team',
				'post_content' => '<!-- wp:paragraph --><p>Three people and a wheelbarrow.</p><!-- /wp:paragraph --><!-- wp:sitechorus/show-in {"editions":["de"]} --><!-- wp:paragraph --><p>Legal note for German readers.</p><!-- /wp:paragraph --><!-- /wp:sitechorus/show-in -->',
			)
		);

		$this->visit( (string) get_permalink( $page ) );
		$description = \The_SEO_Framework\Meta\Description::get_generated_description( array( 'id' => $page ) );

		$this->assertStringContainsString( 'Three people and a wheelbarrow.', $description );
		$this->assertStringNotContainsString( 'Legal note', $description, 'The plugin reads the raw content; the German note is not on the English page.' );
	}

	public function test_og_url_and_the_schema_name_the_main_address_of_content_that_is_not_translated(): void {
		$this->translate_only_pages();
		$this->visit( 'http://example.org/de/pickles/' );
		$url = $this->plugin_post_canonical( $this->ids['pickles'] );
		$this->assertSame( 'http://example.org/de/pickles/', $url, 'What the plugin works out itself.' );

		$tags = (array) apply_filters(
			'the_seo_framework_meta_render_data',
			array(
				'og:url' => array(
					'attributes' => array(
						'property' => 'og:url',
						'content'  => $url,
					),
				),
			),
			array()
		);
		$this->assertSame( 'http://example.org/pickles/', $tags['og:url']['attributes']['content'] );

		$graph = (array) apply_filters( 'the_seo_framework_schema_graph_data', array( \The_SEO_Framework\Meta\Schema\Entities\WebPage::build( array( 'id' => $this->ids['pickles'] ) ) ), null );
		$this->assertSame( array( 'http://example.org/pickles/', 'http://example.org/pickles/', 'http://example.org/pickles/', 'de' ), array( $graph[0]['@id'], $graph[0]['url'], $graph[0]['potentialAction']['target'], $graph[0]['inLanguage'] ) );

		// Types that are translated stay in the sitemap next to them.
		$this->visit( 'http://example.org/de/' );
		$args = (array) apply_filters( 'the_seo_framework_sitemap_nhpt_query_args', array( 'post_type' => array( 'post', 'page' ) ) );
		$this->assertSame( array( 'page' ), $args['post_type'] );
	}

	public function test_a_hidden_editions_sitemaps_have_no_address(): void {
		$endpoints = array( 'base' => array( 'endpoint' => 'sitemap.xml' ) );

		$this->as_role(
			'administrator',
			function () use ( $endpoints ): void {
				$this->visit( 'http://example.org/fr/' );
				$this->assertSame( array(), Tsf::endpoints( $endpoints ), 'Not even people who may see French get its sitemap.' );
			}
		);

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( $endpoints, Tsf::endpoints( $endpoints ) );
	}

	public function test_a_version_without_the_api_turns_the_adapter_off(): void {
		$working = SeoPlugins::active();
		$this->assertInstanceOf( SeoPlugin::class, $working );

		$older = new class() extends FieldsSeoPlugin {
			public function missing(): array {
				return array( 'The_SEO_Framework\\Sitemap\\Cache::delete_sitemap_transients_for_locales' );
			}
		};

		try {
			SeoPlugins::choose( array( $older ) );

			$this->assertNull( SeoPlugins::active() );
			$this->assertInstanceOf( NoSeoPlugin::class, Indexability::adapter(), 'The site behaves as without the integration.' );
			$this->assertNull( SeoPlugins::feature()['integration'] );

			$health = SeoPlugins::health();
			$this->assertSame( 'recommended', $health['status'] );
			$this->assertStringContainsString( 'delete_sitemap_transients_for_locales', (string) $health['description'] );

			$head = $this->head( 'http://example.org/de/category/garten/' );
			$this->assertSame( array( 'http://example.org/de/category/garten/' ), self::canonicals( $head ), 'SiteChorus prints the canonical address itself again.' );
		} finally {
			SeoPlugins::choose( array( $working ) );
		}
	}
}
