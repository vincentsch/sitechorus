<?php
/**
 * Image versions on front-end pages.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Media;

use SiteChorus\Editions\EditionService;
use SiteChorus\Media\MediaHooks;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionHooks;
use SiteChorus\Media\MediaVersions;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\ImageFixtures;
use SiteChorus\Tests\Support\RequestsTestCase;

final class ImageVersionsTest extends RequestsTestCase {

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
				'title' => 'Poster',
				'alt'   => 'A poster about tomatoes',
			)
		);
		$this->plakat = $this->image_with_sizes( 'plakat', 1600, 900, array( 'title' => 'Plakat' ) );
		( new MediaTextsService() )->update( Actor::system(), $this->poster, 'de', array( 'alt' => 'Ein Plakat über Tomaten' ) );

		set_post_thumbnail( $this->post, $this->poster );
		set_post_thumbnail( $this->german, $this->poster );
	}

	public function tear_down(): void {
		remove_theme_mod( 'custom_logo' );
		delete_option( 'site_logo' );
		delete_option( 'site_icon' );

		parent::tear_down();
	}

	/**
	 * Show the German version on German pages.
	 *
	 * @param int $image   Image.
	 * @param int $version Version.
	 * @param string $edition Edition.
	 */
	private function version( int $image, int $version, string $edition = 'de' ): void {
		( new MediaVersionsService() )->set( Actor::system(), $image, $edition, $version );
	}

	public function test_a_featured_image_shows_the_versions_file_sizes_and_srcset_with_the_images_german_alt(): void {
		$this->version( $this->poster, $this->plakat );

		$this->visit( get_permalink( $this->german ) );
		$html = get_the_post_thumbnail( $this->german, 'large' );

		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/plakat-1024x576.png' ) . '"', $html );
		$this->assertStringContainsString( 'width="1024" height="576"', $html );
		$this->assertStringContainsString( self::upload_url( '2026/11/plakat-300x169.png' ) . ' 300w', $html );
		$this->assertStringContainsString( self::upload_url( '2026/11/plakat-768x432.png' ) . ' 768w', $html );
		$this->assertStringContainsString( self::upload_url( '2026/11/plakat.png' ) . ' 1600w', $html );
		$this->assertStringNotContainsString( 'poster', $html );
		$this->assertStringContainsString( 'alt="Ein Plakat über Tomaten"', $html, 'The image\'s German texts come with the version.' );
		$this->assertStringContainsString( 'wp-post-image', $html );
		$this->assertSame( self::upload_url( '2026/11/plakat.png' ), get_the_post_thumbnail_url( $this->german, 'full' ) );
		$this->assertSame( $this->poster, get_post_thumbnail_id( $this->german ), 'The image\'s ID stays.' );

		$this->visit( get_permalink( $this->post ) );
		$english = get_the_post_thumbnail( $this->post, 'large' );

		$this->assertStringContainsString( self::upload_url( '2026/11/poster-1024x683.png' ), $english );
		$this->assertStringNotContainsString( 'plakat', $english );
		$this->assertStringContainsString( 'alt="A poster about tomatoes"', $english );
	}

	public function test_a_translations_own_featured_image_wins_and_shows_its_own_version(): void {
		$this->version( $this->poster, $this->plakat );
		$own = $this->image_with_sizes( 'tomaten-foto', 1200, 800, array( 'title' => 'Tomatenfoto' ) );
		set_post_thumbnail( $this->german, $own );

		$this->visit( get_permalink( $this->german ) );
		$html = get_the_post_thumbnail( $this->german, 'medium' );

		$this->assertStringContainsString( 'tomaten-foto-300x200.png', $html );
		$this->assertStringNotContainsString( 'plakat', $html );

		$own_version = $this->image_with_sizes( 'tomaten-grafik', 900, 900 );
		$this->version( $own, $own_version );

		$this->assertStringContainsString( 'tomaten-grafik-300x300.png', get_the_post_thumbnail( $this->german, 'medium' ) );
	}

	public function test_content_images_are_rebuilt_from_the_version_by_class_and_by_address(): void {
		$this->version( $this->poster, $this->plakat );

		$by_class   = sprintf( '<!-- wp:image {"id":%1$d,"sizeSlug":"medium_large"} --><figure class="wp-block-image size-medium_large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->poster, self::upload_url( '2026/11/poster-768x512.png' ) );
		$classic    = sprintf( '<p><img class="alignnone size-medium wp-image-%1$d" src="%2$s" alt="Unser Plakat" width="300" height="200" /></p>', $this->poster, self::upload_url( '2026/11/poster-300x200.png' ) );
		$by_address = sprintf( '<p><img src="%s" alt=""></p>', self::upload_url( '2026/11/poster-300x200.png' ) );
		$relative   = '<p><img src="/wp-content/uploads/2026/11/poster.png"></p>';

		$this->visit( get_permalink( $this->german ) );

		$html = apply_filters( 'the_content', $by_class );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/plakat-768x432.png' ) . '"', $html, 'The size of the src stays.' );
		$this->assertStringContainsString( 'width="768"', $html );
		$this->assertStringContainsString( 'height="432"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringContainsString( self::upload_url( '2026/11/plakat-1024x576.png' ) . ' 1024w', $html );
		$this->assertMatchesRegularExpression( '/sizes="(auto, )?\(max-width: 768px\) 100vw, 768px"/', $html );
		$this->assertStringContainsString( 'class="wp-image-' . $this->poster . '"', $html, 'The class keeps the image\'s ID.' );
		$this->assertStringContainsString( 'alt="Ein Plakat über Tomaten"', $html );
		$this->assertStringNotContainsString( 'poster', $html );

		$html = apply_filters( 'the_content', $classic );
		$this->assertStringContainsString( 'plakat-300x169.png', $html );
		$this->assertStringContainsString( 'width="300"', $html );
		$this->assertStringContainsString( 'height="169"', $html );
		$this->assertStringContainsString( 'alt="Unser Plakat"', $html, 'An alt text written in the content is the post\'s own.' );

		$html = apply_filters( 'the_content', $by_address );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/plakat-300x169.png' ) . '"', $html );
		$this->assertStringContainsString( 'width="300"', $html );
		$this->assertStringContainsString( 'height="169"', $html );
		$this->assertStringContainsString( 'srcset="', $html );
		$this->assertStringContainsString( 'alt="Ein Plakat über Tomaten"', $html, 'An image found by its address gets the image\'s German alt text.' );

		$html = apply_filters( 'the_content', $relative );
		$this->assertStringContainsString( self::upload_url( '2026/11/plakat.png' ), $html, 'The full size, from an address without a host.' );
		$this->assertStringContainsString( 'width="1600"', $html );
		$this->assertStringContainsString( 'height="900"', $html );

		$this->visit( get_permalink( $this->post ) );

		$this->assertStringContainsString( 'poster-768x512.png', apply_filters( 'the_content', $by_class ) );
		$this->assertStringContainsString( 'poster-300x200.png', apply_filters( 'the_content', $by_address ) );
		$this->assertStringNotContainsString( 'plakat', apply_filters( 'the_content', $by_address . $classic ) );
	}

	public function test_a_content_image_keeps_a_width_given_by_hand_and_takes_the_versions_own_size(): void {
		global $content_width;

		$this->version( $this->poster, $this->plakat );
		$resized = sprintf( '<p><img class="alignleft size-large wp-image-%1$d" src="%2$s" alt="" width="400" height="267" /></p>', $this->poster, self::upload_url( '2026/11/poster-1024x683.png' ) );
		$large   = sprintf( '<!-- wp:image {"id":%1$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->poster, self::upload_url( '2026/11/poster-1024x683.png' ) );
		$before  = $content_width;

		// A theme's content width, as Twenty Twenty-One sets it, caps what image_downsize() answers for the large size, but not how WordPress sizes images in content.
		$content_width = 750; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test sets the theme's content width.

		try {
			$this->visit( get_permalink( $this->post ) );
			$this->assertStringContainsString( 'width="400"', apply_filters( 'the_content', $resized ), 'WordPress keeps a width given by hand.' );
			$this->assertStringContainsString( 'width="1024"', apply_filters( 'the_content', $large ), 'WordPress sizes a content image from its file.' );

			$this->visit( get_permalink( $this->german ) );

			$html = apply_filters( 'the_content', $resized );
			$this->assertStringContainsString( self::upload_url( '2026/11/plakat-1024x576.png' ), $html );
			$this->assertStringContainsString( 'width="400"', $html, 'The width given by hand stays.' );
			$this->assertStringContainsString( 'height="225"', $html, 'The height follows the version\'s shape.' );
			$this->assertMatchesRegularExpression( '/sizes="(auto, )?\(max-width: 400px\) 100vw, 400px"/', $html );

			$html = apply_filters( 'the_content', $large );
			$this->assertStringContainsString( 'width="1024"', $html, 'The version\'s own size, not capped at the content width.' );
			$this->assertStringContainsString( 'height="576"', $html );
			$this->assertMatchesRegularExpression( '/sizes="(auto, )?\(max-width: 1024px\) 100vw, 1024px"/', $html );
		} finally {
			$content_width = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the theme's content width.
		}
	}

	public function test_a_version_without_data_of_its_own_shows_its_file_without_sizes(): void {
		// A version in another folder whose metadata is missing, as after an import that did not make its sizes.
		$bare = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/12/bare.png',
				'post_title'     => 'Bare',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
			)
		);
		$this->version( $this->poster, $bare );

		$this->visit( get_permalink( $this->german ) );
		$html    = get_the_post_thumbnail( $this->german, 'medium' );
		$content = apply_filters( 'the_content', sprintf( '<!-- wp:image {"id":%1$d,"sizeSlug":"medium"} --><figure class="wp-block-image size-medium"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->poster, self::upload_url( '2026/11/poster-300x200.png' ) ) );

		foreach ( array( $html, $content ) as $shown ) {
			$this->assertStringContainsString( 'src="' . self::upload_url( '2026/12/bare.png' ) . '"', $shown, 'The version\'s own file.' );
			$this->assertStringNotContainsString( '2026/12/poster', $shown, 'Never the image\'s sizes in the version\'s folder, which do not exist.' );
		}
	}

	public function test_an_unrelated_image_whose_name_looks_like_a_size_stays_as_it_is(): void {
		$logo    = $this->image_with_sizes( 'logo', 600, 200 );
		$logo_de = $this->image_with_sizes( 'logo-de', 600, 200 );
		$this->image_with_sizes( 'logo-640x480', 640, 480 );
		$this->version( $logo, $logo_de );

		// Another image, imported with its own name: the address looks like a size of the logo, which the logo's data does not have.
		$this->visit( get_permalink( $this->german ) );
		$html = apply_filters( 'the_content', sprintf( '<p><img src="%s" alt="A photo"></p>', self::upload_url( '2026/11/logo-640x480.png' ) ) );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/logo-640x480.png' ) . '"', $html, 'Another image stays.' );
		$this->assertStringNotContainsString( 'logo-de', $html );

		// The logo's own address is still found.
		$html = apply_filters( 'the_content', sprintf( '<p><img src="%s" alt=""></p>', self::upload_url( '2026/11/logo.png' ) ) );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/logo-de.png' ) . '"', $html );
	}

	public function test_a_block_themes_second_pass_over_the_template_keeps_the_versions_size(): void {
		$this->version( $this->poster, $this->plakat );

		$block   = sprintf( '<!-- wp:image {"id":%1$d,"sizeSlug":"medium_large"} --><figure class="wp-block-image size-medium_large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->poster, self::upload_url( '2026/11/poster-768x512.png' ) );
		$classic = sprintf( '<p><img class="alignnone size-medium wp-image-%1$d" src="%2$s" alt="Unser Plakat" width="300" height="200" /></p>', $this->poster, self::upload_url( '2026/11/poster-300x200.png' ) );

		$this->visit( get_permalink( $this->german ) );

		// The post's content, then the template around it, as block themes render a page.
		$content  = apply_filters( 'the_content', $block . $classic );
		$template = wp_filter_content_tags( '<main class="wp-block-group">' . $content . '</main>', 'template' );

		$this->assertSame( '<main class="wp-block-group">' . $content . '</main>', $template, 'The second pass changes nothing.' );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/plakat-768x432.png' ) . '"', $template );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/11/plakat-300x169.png' ) . '"', $template );
		$this->assertStringNotContainsString( 'src="' . self::upload_url( '2026/11/plakat.png' ) . '"', $template, 'Never the full size instead.' );

		// A version whose file has the image's name in another folder: the folder tells them apart.
		$twin = $this->image_with_sizes( 'poster', 1200, 800, array( 'folder' => '2026/12' ) );
		$this->version( $this->poster, $twin );

		$content = apply_filters( 'the_content', $block );
		$this->assertStringContainsString( 'src="' . self::upload_url( '2026/12/poster-768x512.png' ) . '"', $content );
		$this->assertSame( '<div>' . $content . '</div>', wp_filter_content_tags( '<div>' . $content . '</div>', 'template' ) );

		// A plugin that serves uploads from another host: the folder and the file still tell.
		$cdn = static fn ( string $url ): string => str_replace( 'http://example.org/', 'https://cdn.example.net/', $url );
		add_filter( 'wp_get_attachment_url', $cdn, 100 );
		$this->version( $this->poster, $this->plakat );

		try {
			$content = apply_filters( 'the_content', $block );
			$this->assertStringContainsString( 'src="https://cdn.example.net/wp-content/uploads/2026/11/plakat-768x432.png"', $content );
			$this->assertSame( '<div>' . $content . '</div>', wp_filter_content_tags( '<div>' . $content . '</div>', 'template' ) );
		} finally {
			remove_filter( 'wp_get_attachment_url', $cdn, 100 );
		}
	}

	public function test_a_content_image_sized_from_its_version_is_lazy_loaded_as_wordpress_does(): void {
		$this->version( $this->poster, $this->plakat );

		// A block image has no width or height, so WordPress could size it only from the version's data, which names other files.
		$block = sprintf( '<!-- wp:image {"id":%1$d,"sizeSlug":"medium_large"} --><figure class="wp-block-image size-medium_large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $this->poster, self::upload_url( '2026/11/poster-768x512.png' ) );

		$this->visit( get_permalink( $this->post ) );
		$english = apply_filters( 'the_content', $block );
		$this->assertStringContainsString( 'loading="lazy"', $english, 'WordPress lazy-loads the image itself.' );

		$this->visit( get_permalink( $this->german ) );
		$german = apply_filters( 'the_content', $block );
		$this->assertStringContainsString( 'plakat-768x432.png', $german );
		$this->assertStringContainsString( 'width="768"', $german );
		$this->assertStringContainsString( 'loading="lazy"', $german, 'The version is lazy-loaded the same way.' );
		$this->assertSame( 1, substr_count( $german, 'loading=' ) );
		$this->assertSame( 1, substr_count( $german, 'decoding=' ) );
		$this->assertMatchesRegularExpression( '/sizes="auto, \(max-width: 768px\) 100vw, 768px"/', $german, 'Lazy images get "auto" sizes, as WordPress gives them.' );
	}

	public function test_a_scaled_image_is_found_by_its_scaled_file_its_original_and_its_sizes(): void {
		$infographic = $this->image_with_sizes( 'infographic', 2560, 5120, array( 'scaled' => true ) );
		$infografik  = $this->image_with_sizes( 'infografik', 1000, 2000 );
		$this->version( $infographic, $infografik );

		$this->visit( get_permalink( $this->german ) );

		$sized = apply_filters( 'the_content', sprintf( '<p><img src="%s" alt=""></p>', self::upload_url( '2026/11/infographic-512x1024.png' ) ) );
		$this->assertStringContainsString( 'infografik-512x1024.png', $sized, 'Its sizes keep the original name.' );

		$scaled = apply_filters( 'the_content', sprintf( '<p><img src="%s" alt=""></p>', self::upload_url( '2026/11/infographic-scaled.png' ) ) );
		$this->assertStringContainsString( self::upload_url( '2026/11/infografik.png' ), $scaled );
		$this->assertStringContainsString( 'width="1000"', $scaled );
		$this->assertStringContainsString( 'height="2000"', $scaled );

		$original = apply_filters( 'the_content', sprintf( '<p><img src="%s" alt=""></p>', self::upload_url( '2026/11/infographic.png' ) ) );
		$this->assertStringContainsString( self::upload_url( '2026/11/infografik.png' ), $original );

		$this->assertStringContainsString( 'infographic-scaled.png', apply_filters( 'the_content', sprintf( '<p><img src="%s" alt=""></p>', 'https://elsewhere.example/wp-content/uploads/2026/11/infographic-scaled.png' ) ), 'Another site\'s file stays.' );
	}

	public function test_galleries_and_cover_blocks_show_the_version(): void {
		$this->version( $this->poster, $this->plakat );
		$second = $this->image_with_sizes( 'beet', 1200, 800 );

		$block_gallery = sprintf(
			'<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default"><!-- wp:image {"id":%1$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image --><!-- wp:image {"id":%3$d,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="%4$s" alt="" class="wp-image-%3$d"/></figure><!-- /wp:image --></figure><!-- /wp:gallery -->',
			$this->poster,
			self::upload_url( '2026/11/poster-1024x683.png' ),
			$second,
			self::upload_url( '2026/11/beet-1024x683.png' )
		);
		$cover         = sprintf( '<!-- wp:cover {"url":"%2$s","id":%1$d,"dimRatio":50} --><div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-%1$d" alt="" src="%2$s" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Tomaten</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->', $this->poster, self::upload_url( '2026/11/poster.png' ) );

		$this->visit( get_permalink( $this->german ) );

		$gallery = apply_filters( 'the_content', $block_gallery );
		$this->assertStringContainsString( 'plakat-1024x576.png', $gallery );
		$this->assertStringContainsString( 'beet-1024x683.png', $gallery, 'An image without a version stays.' );
		$this->assertStringNotContainsString( 'poster', $gallery );

		$shortcode = do_shortcode( sprintf( '[gallery ids="%d,%d" size="medium"]', $this->poster, $second ) );
		$this->assertStringContainsString( 'plakat-300x169.png', $shortcode );
		$this->assertStringContainsString( 'beet-300x200.png', $shortcode );
		$this->assertStringContainsString( 'alt="Ein Plakat über Tomaten"', $shortcode );

		$covered = apply_filters( 'the_content', $cover );
		$this->assertStringContainsString( self::upload_url( '2026/11/plakat.png' ), $covered );
		$this->assertStringContainsString( 'wp-block-cover__image-background wp-image-' . $this->poster, $covered );
		$this->assertStringNotContainsString( 'poster', $covered );
	}

	public function test_the_custom_logo_the_site_logo_block_and_the_site_icon_show_their_versions(): void {
		$logo                               = $this->image_with_sizes( 'logo', 600, 200, array( 'alt' => 'Garden club' ) );
		$logo_de                            = $this->image_with_sizes( 'logo-de', 600, 200 );
		$icon                               = $this->image_with_sizes( 'icon', 512, 512 );
		$icon_de                            = $this->image_with_sizes( 'icon-de', 512, 512 );
		$icon_meta                          = wp_get_attachment_metadata( $icon_de );
		$icon_meta['sizes']['site_icon-32'] = array(
			'file'      => 'icon-de-32x32.png',
			'width'     => 32,
			'height'    => 32,
			'mime-type' => 'image/png',
		);
		wp_update_attachment_metadata( $icon_de, $icon_meta );

		set_theme_mod( 'custom_logo', $logo );
		update_option( 'site_logo', $logo );
		update_option( 'site_icon', $icon );
		$this->version( $logo, $logo_de );
		$this->version( $icon, $icon_de );

		$this->visit( get_permalink( $this->german ) );

		$classic = get_custom_logo();
		$this->assertStringContainsString( self::upload_url( '2026/11/logo-de.png' ), $classic );
		$this->assertStringNotContainsString( '/logo.png', $classic );

		$block = render_block( parse_blocks( '<!-- wp:site-logo /-->' )[0] );
		$this->assertStringContainsString( 'logo-de', $block );
		$this->assertStringNotContainsString( '/logo.png', $block );

		$this->assertSame( self::upload_url( '2026/11/icon-de-32x32.png' ), get_site_icon_url( 32 ) );
		$this->assertSame( self::upload_url( '2026/11/icon-de.png' ), get_site_icon_url( 512 ) );

		$this->visit( get_permalink( $this->post ) );

		$this->assertStringContainsString( self::upload_url( '2026/11/logo.png' ), get_custom_logo() );
		$this->assertSame( self::upload_url( '2026/11/icon.png' ), get_site_icon_url( 512 ) );
	}

	public function test_the_main_language_the_admin_rest_and_hidden_languages_for_visitors_are_left_alone(): void {
		$this->version( $this->poster, $this->plakat );
		$this->add_hidden_french();
		$affiche = $this->image_with_sizes( 'affiche', 1600, 900 );
		$this->version( $this->poster, $affiche, 'fr' );

		$this->visit( get_permalink( $this->german ) );

		set_current_screen( 'upload' );
		try {
			$this->assertSame( self::upload_url( '2026/11/poster.png' ), wp_get_attachment_url( $this->poster ) );
			$this->assertSame( 1200, wp_get_attachment_metadata( $this->poster )['width'] );
		} finally {
			set_current_screen( 'front' );
		}

		RequestContext::enter_rest( null );
		try {
			$this->assertSame( self::upload_url( '2026/11/poster.png' ), wp_get_attachment_url( $this->poster ) );
		} finally {
			RequestContext::leave_rest( null );
		}

		$this->assertSame( self::upload_url( '2026/11/plakat.png' ), wp_get_attachment_url( $this->poster ) );
		$this->assertSame( 1600, wp_get_attachment_metadata( $this->poster )['width'] );
		$this->assertSame( 1200, wp_get_attachment_metadata( $this->poster, true )['width'], 'The stored data stays the image\'s own.' );
		$this->assertSame( '2026/11/poster.png', get_post_meta( $this->poster, '_wp_attached_file', true ) );

		$this->visit( 'http://' . WP_TESTS_DOMAIN . '/' );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/fr/' );
		$this->assertNull( MediaHooks::edition(), 'Visitors of a hidden language get the main language.' );
		$this->assertSame( self::upload_url( '2026/11/poster.png' ), wp_get_attachment_url( $this->poster ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		CurrentRequest::detect( WP_TESTS_DOMAIN, '/fr/' );
		$this->assertSame( self::upload_url( '2026/11/affiche.png' ), wp_get_attachment_url( $this->poster ) );
	}

	public function test_a_language_without_versions_on_a_site_without_the_option_makes_no_extra_query(): void {
		$this->assertArrayNotHasKey( MediaVersions::OPTION, wp_load_alloptions() );

		$content = sprintf( '<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image --><p><img src="%3$s" alt=""></p>', $this->poster, self::upload_url( '2026/11/poster-300x200.png' ), self::upload_url( '2026/11/poster.png' ) );

		$this->visit( get_permalink( $this->german ) );

		$with    = $this->queries_to_render( $content );
		$html    = $this->rendered;
		$without = $this->without_version_hooks( fn (): int => $this->queries_to_render( $content ) );

		$this->assertSame( $without, $with );
		$this->assertSame( $this->rendered, $html, 'Nothing changes without versions.' );
		$this->assertStringContainsString( 'poster-300x200.png', $html );
	}

	public function test_the_batch_loads_the_images_the_page_shows_with_their_versions_in_one_go(): void {
		global $wpdb;

		$logo    = $this->image_with_sizes( 'logo', 600, 200 );
		$logo_de = $this->image_with_sizes( 'logo-de', 600, 200 );
		$beet    = $this->image_with_sizes( 'beet', 1200, 800 );
		set_theme_mod( 'custom_logo', $logo );
		$this->version( $this->poster, $this->plakat );
		$this->version( $logo, $logo_de );
		wp_update_post(
			array(
				'ID'           => $this->german,
				'post_content' => sprintf( '<!-- wp:image {"id":%1$d} --><figure class="wp-block-image"><img src="%2$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->', $beet, self::upload_url( '2026/11/beet.png' ) ),
			)
		);

		$this->visit( get_permalink( $this->german ) );
		wp_cache_flush();
		get_option( 'siteurl' );
		$GLOBALS['wp_the_query']->posts = array( get_post( $this->german ) );
		update_postmeta_cache( array( $this->german ) );

		$before = $wpdb->num_queries;
		MediaVersionHooks::prime();
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before, 'One batch: the images and their meta.' );

		$before = $wpdb->num_queries;
		$html   = get_the_post_thumbnail( $this->german ) . get_custom_logo() . apply_filters( 'the_content', get_post( $this->german )->post_content );
		$this->assertSame( 0, $wpdb->num_queries - $before, 'Everything the page shows was in the batch.' );
		$this->assertStringContainsString( 'plakat', $html );
		$this->assertStringContainsString( 'logo-de', $html );
		$this->assertStringContainsString( 'beet', $html );
	}

	public function test_deleting_the_image_the_version_or_the_language_and_a_changed_file_keep_the_record_in_step(): void {
		$this->version( $this->poster, $this->plakat );
		$beet    = $this->image_with_sizes( 'beet', 1200, 800 );
		$beet_de = $this->image_with_sizes( 'beet-de', 1200, 800 );
		$this->version( $beet, $beet_de );

		update_attached_file( $beet, '2026/12/beet-edited.png' );
		$this->assertSame( '2026/12/beet-edited.png', MediaVersions::stored()->file( $beet ) );
		$this->assertSame( $beet, MediaVersions::stored()->match( '2026/12/beet-edited-300x200.png' ) );

		wp_delete_attachment( $this->plakat, true );
		$this->assertNull( MediaVersions::stored()->version_of( $this->poster, 'de' ) );
		$this->assertNull( MediaVersions::stored()->file( $this->poster ) );

		wp_delete_attachment( $beet, true );
		$this->assertTrue( MediaVersions::stored()->is_empty() );
		$this->assertFalse( get_option( MediaVersions::OPTION ), 'The option goes with the last version.' );

		$this->version( $this->poster, $beet_de );
		( new EditionService() )->delete( Actor::system(), 'de', 'en' );
		$this->assertFalse( get_option( MediaVersions::OPTION ), 'A deleted language takes its versions along.' );
	}

	public function test_a_change_keeps_the_other_versions_while_the_record_is_not_autoloaded(): void {
		$this->version( $this->poster, $this->plakat );
		$beet    = $this->image_with_sizes( 'beet', 1200, 800 );
		$beet_de = $this->image_with_sizes( 'beet-de', 1200, 800 );

		// A performance tool or a person stops autoloading the record: pages then read no versions, and a change must not start from nothing.
		wp_set_option_autoload( MediaVersions::OPTION, false );
		wp_cache_delete( 'alloptions', 'options' );
		MediaVersions::forget();
		$this->assertTrue( MediaVersions::stored()->is_empty(), 'Pages read only the autoloaded options.' );

		$this->assertSame( $this->plakat, ( new MediaVersionsService() )->get( Actor::system(), $this->poster )['versions'][0]['image']['id'] ?? null, 'Reading the versions finds the record.' );
		$this->version( $beet, $beet_de );

		$stored = MediaVersions::from_option( get_option( MediaVersions::OPTION ) );
		$this->assertSame( $this->plakat, $stored->version_of( $this->poster, 'de' ), 'The earlier version stays.' );
		$this->assertSame( $beet_de, $stored->version_of( $beet, 'de' ) );

		// The change stores the record autoloaded again, so pages read it without a query.
		wp_cache_delete( 'alloptions', 'options' );
		MediaVersions::forget();
		$this->assertSame( $this->plakat, MediaVersions::stored()->version_of( $this->poster, 'de' ) );
	}

	public function test_a_feed_of_the_language_shows_its_versions(): void {
		$this->version( $this->poster, $this->plakat );
		wp_update_post(
			array(
				'ID'           => $this->german,
				'post_content' => sprintf( '<p><img class="wp-image-%1$d" src="%2$s" alt=""></p>', $this->poster, self::upload_url( '2026/11/poster.png' ) ),
			)
		);

		$this->visit( 'http://' . WP_TESTS_DOMAIN . '/de/feed/' );
		$this->assertTrue( is_feed() );

		$this->assertStringContainsString( 'plakat.png', apply_filters( 'the_content', get_post( $this->german )->post_content ) );
	}

	/**
	 * Output of the last measured render.
	 *
	 * @var string
	 */
	private string $rendered = '';

	/**
	 * Queries a featured image and content images cost on a cold cache.
	 *
	 * @param string $content Content.
	 * @return int
	 */
	private function queries_to_render( string $content ): int {
		global $wpdb;

		wp_cache_flush();
		get_option( 'siteurl' );
		$before = $wpdb->num_queries;

		MediaVersionHooks::prime();
		$this->rendered = get_the_post_thumbnail( $this->german ) . apply_filters( 'the_content', $content ) . get_site_icon_url();

		return $wpdb->num_queries - $before;
	}

	/**
	 * Run a callback with the image version hooks taken off.
	 *
	 * @template T
	 * @param callable(): T $callback Callback.
	 * @return T
	 */
	private function without_version_hooks( callable $callback ) {
		remove_filter( 'wp_get_attachment_url', array( MediaVersionHooks::class, 'url' ), 99 );
		remove_filter( 'wp_get_attachment_metadata', array( MediaVersionHooks::class, 'metadata' ), 99 );
		remove_filter( 'wp_content_img_tag', array( MediaVersionHooks::class, 'content_image' ), 11 );
		remove_action( 'wp', array( MediaVersionHooks::class, 'prime' ), 11 );

		try {
			return $callback();
		} finally {
			MediaVersionHooks::register_hooks();
		}
	}
}
