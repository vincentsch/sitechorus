<?php
/**
 * Image versions in the images SEO plugins print.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Seo\Plugins;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- The plugins' own hook names.

use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\ImageFixtures;
use SiteChorus\Tests\Support\RequestsTestCase;

/**
 * On a German page, the Open Graph and X images an SEO plugin prints from
 * an image with a German version show the version's file, size and type;
 * English pages keep the image. Each test runs in its plugin's pass.
 */
final class PluginImagesTest extends RequestsTestCase {

	use ImageFixtures;

	private int $poster;

	private int $plakat;

	private int $post;

	private int $german;

	public function set_up(): void {
		parent::set_up();

		$this->add_german();

		$this->post   = $this->post_in( 'en', array( 'post_title' => 'Tomatoes' ) );
		$this->german = $this->post_in( 'de', array( 'post_title' => 'Tomaten' ) );
		$this->link( 'post', $this->post, $this->german );

		$this->poster = $this->image_with_sizes(
			'poster',
			1200,
			800,
			array(
				'mime'  => 'image/jpeg',
				'title' => 'Poster',
			)
		);
		$this->plakat = $this->image_with_sizes( 'plakat', 1600, 900, array( 'title' => 'Plakat' ) );
		( new MediaVersionsService() )->set( Actor::system(), $this->poster, 'de', $this->plakat );

		set_post_thumbnail( $this->post, $this->poster );
		set_post_thumbnail( $this->german, $this->poster );
	}

	/**
	 * @group yoast
	 */
	public function test_yoast_prints_the_versions_open_graph_and_x_images(): void {
		// What Yoast stores for the post's image and prints back: the image's own file.
		$stored = array(
			'url'    => self::upload_url( '2026/11/poster.jpg' ),
			'width'  => 1200,
			'height' => 800,
			'type'   => 'image/jpeg',
		);

		$this->visit( get_permalink( $this->german ) );

		$open_graph               = new \Yoast\WP\SEO\Presenters\Open_Graph\Image_Presenter();
		$open_graph->presentation = (object) array( 'open_graph_images' => array( $stored ) );
		$html                     = $open_graph->present();

		$this->assertStringContainsString( '<meta property="og:image" content="' . self::upload_url( '2026/11/plakat.png' ) . '"', $html );
		$this->assertStringContainsString( '<meta property="og:image:width" content="1600"', $html );
		$this->assertStringContainsString( '<meta property="og:image:height" content="900"', $html );
		$this->assertStringContainsString( '<meta property="og:image:type" content="image/png"', $html );
		$this->assertStringNotContainsString( 'poster', $html );

		// It prints twitter:image only for an image a person set, here a size of the image.
		$twitter               = new \Yoast\WP\SEO\Presenters\Twitter\Image_Presenter();
		$twitter->presentation = (object) array( 'twitter_image' => self::upload_url( '2026/11/poster-1024x683.jpg' ) );

		$this->assertSame( self::upload_url( '2026/11/plakat-1024x576.png' ), $twitter->get() );

		// An image without a version keeps its own type, width and height.
		$other                    = $stored;
		$other['url']             = self::upload_url( '2026/11/elsewhere.jpg' );
		$open_graph->presentation = (object) array( 'open_graph_images' => array( $other ) );
		$this->assertStringContainsString( '<meta property="og:image:width" content="1200"', $open_graph->present() );

		$this->visit( get_permalink( $this->post ) );
		$open_graph->presentation = (object) array( 'open_graph_images' => array( $stored ) );
		$english                  = $open_graph->present();

		$this->assertStringContainsString( 'content="' . self::upload_url( '2026/11/poster.jpg' ) . '"', $english );
		$this->assertStringContainsString( '<meta property="og:image:type" content="image/jpeg"', $english );
		$this->assertSame( self::upload_url( '2026/11/poster-1024x683.jpg' ), $twitter->get() );
	}

	/**
	 * The `og:image` tag Yoast prints for the current page, from the record
	 * it reads or builds for it.
	 *
	 * @return string
	 */
	private function yoast_og_image(): string {
		$memoizer = YoastSEO()->classes->get( \Yoast\WP\SEO\Memoizers\Meta_Tags_Context_Memoizer::class );
		$memoizer->clear();
		$presenter               = new \Yoast\WP\SEO\Presenters\Open_Graph\Image_Presenter();
		$presenter->presentation = $memoizer->for_current_page()->presentation;

		return $presenter->present();
	}

	/**
	 * @group yoast
	 */
	public function test_yoast_keeps_no_image_version_in_the_records_it_builds_on_a_page_that_shows_one(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'yoast_indexable';

		// The home page's social image has a German version, and its record is built while someone visits the German home first.
		\WPSEO_Options::set( 'open_graph_frontpage_image_id', $this->poster );
		\WPSEO_Options::set( 'open_graph_frontpage_image', self::upload_url( '2026/11/poster.jpg' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE object_type = 'home-page'", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test empties Yoast's table.
		wp_cache_flush();
		$this->visit( 'http://example.org/de/' );
		YoastSEO()->classes->get( \Yoast\WP\SEO\Repositories\Indexable_Repository::class )->find_for_home_page();

		$this->visit( 'http://example.org/' );
		$this->assertStringNotContainsString( 'plakat', $this->yoast_og_image(), 'The main language\'s home shows the image itself.' );

		// The German post's record is built again on its German page, as after a permalink change.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET version = 0', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test outdates Yoast's records.
		wp_cache_flush();
		$this->visit( get_permalink( $this->german ) );
		$this->assertStringContainsString( 'plakat', $this->yoast_og_image(), 'The German page shows the version.' );

		// Once the version is removed, the German page shows the image itself: the record never kept the version.
		( new MediaVersionsService() )->remove( Actor::system(), $this->poster, 'de' );
		wp_cache_flush();
		$this->visit( get_permalink( $this->german ) );
		$this->assertStringNotContainsString( 'plakat', $this->yoast_og_image(), 'A removed version stays out of the record.' );
	}

	/**
	 * @group rank-math
	 */
	public function test_rank_math_builds_its_images_from_the_version_with_its_type(): void {
		$this->visit( get_permalink( $this->german ) );

		$images = $this->rank_math_images( 'facebook' );

		$this->assertCount( 1, $images );
		$this->assertSame( self::upload_url( '2026/11/plakat.png' ), $images[0]['url'] );
		$this->assertSame( 1600, $images[0]['width'] );
		$this->assertSame( 900, $images[0]['height'] );
		$this->assertSame( 'image/png', $images[0]['type'] );
		$this->assertSame( 'image/png', $this->rank_math_images( 'twitter' )[0]['type'] );

		$this->visit( get_permalink( $this->post ) );

		$english = $this->rank_math_images( 'facebook' );
		$this->assertSame( self::upload_url( '2026/11/poster.jpg' ), $english[0]['url'] );
		$this->assertSame( 'image/jpeg', $english[0]['type'] );
	}

	/**
	 * @group tsf
	 */
	public function test_the_seo_framework_shows_the_versions_custom_and_featured_image(): void {
		// A custom image keeps its stored address in the plugin, which shows the version's.
		$custom_en = $this->post_in( 'en', array( 'post_title' => 'Beans' ) );
		$custom_de = $this->post_in( 'de', array( 'post_title' => 'Bohnen' ) );
		$this->link( 'post', $custom_en, $custom_de );

		foreach ( array( $custom_en, $custom_de ) as $post ) {
			update_post_meta( $post, '_social_image_url', self::upload_url( '2026/11/poster.jpg' ) );
			update_post_meta( $post, '_social_image_id', $this->poster );
		}

		$this->visit( get_permalink( $this->german ) );

		// It keeps what it read of the query for the whole request, so each page names its post.
		$generated = \The_SEO_Framework\Meta\Image::get_image_details( array( 'id' => $this->german ), true );
		$this->assertSame( self::upload_url( '2026/11/plakat.png' ), $generated[0]['url'], 'The featured image.' );
		$this->assertSame( 1600, $generated[0]['width'] );

		$this->visit( get_permalink( $custom_de ) );

		$custom = \The_SEO_Framework\Meta\Image::get_custom_image_details( array( 'id' => $custom_de ), true );
		$this->assertSame( self::upload_url( '2026/11/plakat.png' ), $custom[0]['url'] );
		$this->assertSame( 1600, $custom[0]['width'] );
		$this->assertSame( 900, $custom[0]['height'] );

		$this->visit( get_permalink( $custom_en ) );

		$english = \The_SEO_Framework\Meta\Image::get_custom_image_details( array( 'id' => $custom_en ), true );
		$this->assertSame( self::upload_url( '2026/11/poster.jpg' ), $english[0]['url'] );
		$this->assertSame( 1200, $english[0]['width'] );
	}

	/**
	 * The images Rank Math would print on the page visited last.
	 *
	 * @param string $network `facebook` or `twitter`.
	 * @return list<array<string,mixed>>
	 */
	private function rank_math_images( string $network ): array {
		$open_graph = new class( $network ) {
			/**
			 * Network.
			 *
			 * @var string
			 */
			public string $network;

			/**
			 * Meta prefix of the network.
			 *
			 * @var string
			 */
			public string $prefix;

			/**
			 * Create the stand-in.
			 *
			 * @param string $network Network.
			 */
			public function __construct( string $network ) {
				$this->network = $network;
				$this->prefix  = $network;
			}

			/**
			 * No overlay.
			 *
			 * @return string
			 */
			public function get_overlay_image(): string {
				return '';
			}
		};

		return array_values( ( new \RankMath\OpenGraph\Image( false, $open_graph ) )->get_images() );
	}
}
