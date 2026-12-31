<?php
/**
 * Media texts on front-end pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Media;

use SiteChorus\Media\MediaHooks;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;

final class MediaTextsFrontEndTest extends RequestsTestCase {

	private int $image;

	private int $post;

	private int $german;

	public function set_up(): void {
		parent::set_up();

		$this->add_german();

		$this->post   = $this->post_in( 'en', array( 'post_title' => 'Tomatoes' ) );
		$this->german = $this->post_in( 'de', array( 'post_title' => 'Tomaten' ) );
		$this->link( 'post', $this->post, $this->german );

		$this->image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $this->post );
		wp_update_post(
			array(
				'ID'           => $this->image,
				'post_title'   => 'Tomato plants',
				'post_excerpt' => 'Grown in a raised bed.',
				'post_content' => 'Three plants in June.',
			)
		);
		update_post_meta( $this->image, '_wp_attachment_image_alt', 'Tomato plants in a raised bed' );

		set_post_thumbnail( $this->post, $this->image );
		set_post_thumbnail( $this->german, $this->image );
	}

	/**
	 * Give the image German texts.
	 *
	 * @param array<string,string|null> $texts Texts by field.
	 */
	private function german_texts( array $texts ): void {
		( new MediaTextsService() )->update( Actor::system(), $this->image, 'de', $texts );
	}

	public function test_a_featured_image_shows_the_german_alt_text_and_caption_on_german_pages(): void {
		$this->german_texts(
			array(
				'alt'     => 'Tomatenpflanzen im Hochbeet',
				'caption' => 'Im Hochbeet gezogen.',
			)
		);

		$this->visit( get_permalink( $this->german ) );
		$this->assertTrue( is_singular() );

		$this->assertStringContainsString( 'alt="Tomatenpflanzen im Hochbeet"', get_the_post_thumbnail( $this->german ) );
		$this->assertSame( 'Im Hochbeet gezogen.', get_the_post_thumbnail_caption( $this->german ) );
		$this->assertSame( 'Im Hochbeet gezogen.', wp_get_attachment_caption( $this->image ) );

		$this->visit( get_permalink( $this->post ) );

		$this->assertStringContainsString( 'alt="Tomato plants in a raised bed"', get_the_post_thumbnail( $this->post ) );
		$this->assertSame( 'Grown in a raised bed.', get_the_post_thumbnail_caption( $this->post ) );
	}

	public function test_code_reading_the_alt_meta_gets_the_german_alt_text(): void {
		$this->german_texts( array( 'alt' => 'Tomatenpflanzen im Hochbeet' ) );

		// SEO plugins read the alt text meta themselves for their Open Graph and X image description.
		$this->visit( get_permalink( $this->german ) );
		$this->assertSame( 'Tomatenpflanzen im Hochbeet', get_post_meta( $this->image, '_wp_attachment_image_alt', true ) );
		$this->assertSame( array( 'Tomatenpflanzen im Hochbeet' ), get_post_meta( $this->image, '_wp_attachment_image_alt', false ) );

		$this->visit( get_permalink( $this->post ) );
		$this->assertSame( 'Tomato plants in a raised bed', get_post_meta( $this->image, '_wp_attachment_image_alt', true ) );
	}

	public function test_a_missing_german_text_shows_the_main_text(): void {
		$this->german_texts( array( 'caption' => 'Im Hochbeet gezogen.' ) );

		$this->visit( get_permalink( $this->german ) );

		$this->assertStringContainsString( 'alt="Tomato plants in a raised bed"', get_the_post_thumbnail( $this->german ) );
		$this->assertSame( 'Im Hochbeet gezogen.', get_the_post_thumbnail_caption( $this->german ) );
		$this->assertSame( 'Tomato plants', get_the_title( $this->image ) );
	}

	public function test_an_alt_the_caller_gives_is_kept(): void {
		$this->german_texts( array( 'alt' => 'Tomatenpflanzen' ) );

		$this->visit( get_permalink( $this->german ) );

		$this->assertStringContainsString( 'alt="Tomaten"', wp_get_attachment_image( $this->image, 'medium', false, array( 'alt' => 'Tomaten' ) ) );
		$this->assertStringContainsString( 'alt="Tomatenpflanzen"', wp_get_attachment_image( $this->image, 'medium' ) );
	}

	public function test_images_in_content_without_an_alt_text_get_the_german_one(): void {
		$this->german_texts( array( 'alt' => 'Tomatenpflanzen' ) );

		$url     = (string) wp_get_attachment_url( $this->image );
		$block   = static fn ( string $alt ): string => '<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="' . $url . '" alt="' . $alt . '" class="wp-image-%1$d"/></figure><!-- /wp:image -->';
		$without = sprintf( $block( '' ), $this->image );
		$own     = sprintf( $block( 'Unsere Tomaten' ), $this->image );
		$classic = sprintf( '<p><img src="%s" class="alignnone wp-image-%d"></p>', $url, $this->image );

		$this->visit( get_permalink( $this->german ) );

		$this->assertStringContainsString( 'alt="Tomatenpflanzen"', apply_filters( 'the_content', $without ) );
		$this->assertStringContainsString( 'alt="Tomatenpflanzen"', apply_filters( 'the_content', $classic ) );

		$kept = apply_filters( 'the_content', $own );
		$this->assertStringContainsString( 'alt="Unsere Tomaten"', $kept );
		$this->assertStringNotContainsString( 'Tomatenpflanzen', $kept );

		$this->visit( get_permalink( $this->post ) );

		$this->assertStringContainsString( 'alt=""', apply_filters( 'the_content', $without ), 'The main edition is left as WordPress makes it.' );
	}

	public function test_german_texts_are_escaped_where_they_are_shown(): void {
		$this->german_texts( array( 'alt' => 'Beet "Süd" <b>' ) );
		$translator = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $translator )->add_cap( 'sitechorus_translate' );
		get_user_by( 'id', $translator )->add_cap( 'unfiltered_html', false );
		( new MediaTextsService() )->update( Actor::user( $translator ), $this->image, 'de', array( 'caption' => 'Im Beet<script>alert(1)</script>' ) );

		$url     = (string) wp_get_attachment_url( $this->image );
		$content = sprintf( '<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->image, $url );

		$this->visit( get_permalink( $this->german ) );

		$this->assertStringContainsString( 'alt="Beet &quot;Süd&quot;"', get_the_post_thumbnail( $this->german ) );
		$this->assertStringContainsString( 'alt="Beet &quot;Süd&quot;"', apply_filters( 'the_content', $content ) );
		$this->assertStringNotContainsString( '<script', (string) get_the_post_thumbnail_caption( $this->german ) );
		$this->assertStringContainsString( 'Im Beet', (string) get_the_post_thumbnail_caption( $this->german ) );
	}

	public function test_the_attachment_page_shows_the_german_title_and_description(): void {
		$this->german_texts(
			array(
				'title'       => 'Tomatenpflanzen',
				'description' => 'Drei Pflanzen im Juni.',
				'caption'     => 'Im Hochbeet gezogen.',
			)
		);

		$this->visit( 'http://' . WP_TESTS_DOMAIN . '/de/?attachment_id=' . $this->image );
		$this->assertTrue( is_attachment() );
		$this->assertSame( 'de', \SiteChorus\Routing\CurrentRequest::edition()->id );

		$this->go_to_post_in_loop();

		$this->assertSame( 'Tomatenpflanzen', get_the_title() );
		$this->assertSame( 'Tomatenpflanzen', single_post_title( '', false ) );
		$this->assertStringContainsString( 'Drei Pflanzen im Juni.', apply_filters( 'the_content', get_the_content() ) );
		$this->assertSame( 'Im Hochbeet gezogen.', get_the_excerpt() );

		$this->visit( 'http://' . WP_TESTS_DOMAIN . '/?attachment_id=' . $this->image );
		$this->go_to_post_in_loop();

		$this->assertSame( 'Tomato plants', get_the_title() );
		$this->assertStringContainsString( 'Three plants in June.', apply_filters( 'the_content', get_the_content() ) );
		$this->assertSame( 'Grown in a raised bed.', get_the_excerpt() );
	}

	public function test_gallery_captions_are_german_where_the_gallery_shows_a_caption(): void {
		$second = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $this->post );
		$this->german_texts( array( 'caption' => 'Im Hochbeet gezogen.' ) );

		$this->visit( get_permalink( $this->german ) );

		$gallery = do_shortcode( sprintf( '[gallery ids="%d,%d"]', $this->image, $second ) );

		$this->assertStringContainsString( 'Im Hochbeet gezogen.', $gallery );
		$this->assertStringNotContainsString( 'Grown in a raised bed.', $gallery );
	}

	public function test_admin_rest_and_the_main_edition_are_left_alone(): void {
		$this->german_texts(
			array(
				'alt'     => 'Tomatenpflanzen',
				'caption' => 'Im Hochbeet gezogen.',
				'title'   => 'Tomatenpflanzen',
			)
		);

		$this->visit( get_permalink( $this->german ) );

		set_current_screen( 'upload' );
		try {
			$this->assertStringContainsString( 'alt="Tomato plants in a raised bed"', wp_get_attachment_image( $this->image ) );
			$this->assertSame( 'Grown in a raised bed.', wp_get_attachment_caption( $this->image ) );
			$this->assertSame( 'Tomato plants', get_the_title( $this->image ) );
		} finally {
			set_current_screen( 'front' );
		}

		\SiteChorus\Routing\RequestContext::enter_rest( null );
		try {
			$this->assertSame( 'Grown in a raised bed.', wp_get_attachment_caption( $this->image ) );
		} finally {
			\SiteChorus\Routing\RequestContext::leave_rest( null );
		}

		$this->assertSame( 'Im Hochbeet gezogen.', wp_get_attachment_caption( $this->image ) );
	}

	public function test_visitors_of_a_hidden_edition_get_the_main_texts(): void {
		$this->add_hidden_french();
		( new MediaTextsService() )->update( Actor::system(), $this->image, 'fr', array( 'alt' => 'Plants de tomates' ) );

		$this->visit( 'http://' . WP_TESTS_DOMAIN . '/' );
		\SiteChorus\Routing\CurrentRequest::detect( WP_TESTS_DOMAIN, '/fr/' );

		$this->assertStringContainsString( 'alt="Tomato plants in a raised bed"', wp_get_attachment_image( $this->image ) );

		wp_set_current_user( $this->admin_user() );
		\SiteChorus\Routing\CurrentRequest::detect( WP_TESTS_DOMAIN, '/fr/' );

		$this->assertStringContainsString( 'alt="Plants de tomates"', wp_get_attachment_image( $this->image ) );
	}

	public function test_a_site_with_one_edition_is_left_as_it_was(): void {
		$this->german_texts( array( 'alt' => 'Tomatenpflanzen' ) );
		( new \SiteChorus\Editions\EditionService() )->delete( Actor::system(), 'de', 'en' );

		$this->visit( get_permalink( $this->post ) );

		$this->assertStringContainsString( 'alt="Tomato plants in a raised bed"', get_the_post_thumbnail( $this->post ) );
	}

	public function test_the_texts_add_no_query(): void {
		$this->german_texts(
			array(
				'alt'     => 'Tomatenpflanzen',
				'caption' => 'Im Hochbeet gezogen.',
			)
		);

		$this->visit( get_permalink( $this->german ) );

		$with    = $this->queries_to_render();
		$html    = $this->rendered;
		$without = $this->without_media_hooks( fn (): int => $this->queries_to_render() );

		$this->assertStringContainsString( 'alt="Tomatenpflanzen"', $html );
		$this->assertStringContainsString( 'Im Hochbeet gezogen.', $html );
		$this->assertStringNotContainsString( 'Tomatenpflanzen', $this->rendered, 'Without the hooks the English texts show.' );
		$this->assertSame( $without, $with );
	}

	/**
	 * Output of the last measured render.
	 *
	 * @var string
	 */
	private string $rendered = '';

	/**
	 * Queries a featured image with its caption and an image block cost on a cold cache.
	 */
	private function queries_to_render(): int {
		global $wpdb;

		$url   = (string) wp_get_attachment_url( $this->image );
		$block = sprintf( '<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->image, $url );

		wp_cache_flush();
		get_option( 'siteurl' );
		$before = $wpdb->num_queries;

		$this->rendered = get_the_post_thumbnail( $this->german ) . get_the_post_thumbnail_caption( $this->german ) . apply_filters( 'the_content', $block );

		return $wpdb->num_queries - $before;
	}

	/**
	 * Run a callback with the media hooks taken off.
	 *
	 * @template T
	 * @param callable(): T $callback Callback.
	 * @return T
	 */
	private function without_media_hooks( callable $callback ) {
		$hooks = array(
			array( 'wp_get_attachment_image_attributes', 'image_attributes', 10 ),
			array( 'get_post_metadata', 'alt_meta', 10 ),
			array( 'wp_content_img_tag', 'content_image', 10 ),
			array( 'wp_get_attachment_caption', 'caption', 10 ),
			array( 'get_the_excerpt', 'excerpt', 1 ),
			array( 'the_title', 'title', 1 ),
			array( 'single_post_title', 'single_title', 1 ),
			array( 'the_content', 'description', 1 ),
			array( 'do_shortcode_tag', 'gallery', 10 ),
		);

		foreach ( $hooks as $hook ) {
			remove_filter( $hook[0], array( MediaHooks::class, $hook[1] ), $hook[2] );
		}

		try {
			return $callback();
		} finally {
			MediaHooks::register_hooks();
		}
	}

	/**
	 * Set up the queried attachment as the current post, as the loop does.
	 */
	private function go_to_post_in_loop(): void {
		global $wp_query;

		$wp_query->the_post();
	}

	/**
	 * An administrator.
	 */
	private function admin_user(): int {
		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}
}
