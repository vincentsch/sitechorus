<?php
/**
 * Writes the comparison benchmark's site with WordPress's own functions:
 * the content of one language, the featured images, the primary menu, the
 * footer widgets and the reading settings. Each lab's seed decides how a
 * post or term gets its language (through its plugin's own functions) and
 * how the German version is linked to the English one.
 *
 * @package SiteChorus\Tools
 */

// What the site holds.
require_once __DIR__ . '/content.php';

/**
 * The site writer. Posts and terms go through the inserters given to the
 * constructor (WordPress's `wp_insert_post()` and `wp_insert_term()` by
 * default), so a plugin can give each object its language as it is
 * created.
 */
final class SiteChorusBenchSite {

	/**
	 * Creates a post in a language: (array $postarr, string $language) => post ID.
	 *
	 * @var callable
	 */
	private $insert_post;

	/**
	 * Creates a term in a language: (string $name, string $taxonomy, string $slug, string $language) => term ID.
	 *
	 * @var callable
	 */
	private $insert_term;

	/**
	 * Set the inserters.
	 *
	 * @param callable|null $insert_post (array $postarr, string $language) => post ID or WP_Error.
	 * @param callable|null $insert_term (string $name, string $taxonomy, string $slug, string $language) => term array or WP_Error.
	 */
	public function __construct( ?callable $insert_post = null, ?callable $insert_term = null ) {
		$this->insert_post = $insert_post ?? static fn ( array $postarr ) => wp_insert_post( $postarr, true );
		$this->insert_term = $insert_term ?? static fn ( string $name, string $taxonomy, string $slug ) => wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) );
	}

	/**
	 * Remove what WordPress installs as sample content: the first post, the
	 * sample page and the draft privacy policy page.
	 */
	public static function clear_defaults(): void {
		foreach ( get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		) as $id ) {
			wp_delete_post( (int) $id, true );
		}

		update_option( 'wp_page_for_privacy_policy', 0 );
	}

	/**
	 * Write the categories, tags, pages and posts of one language.
	 *
	 * @param string $language `en` or `de`.
	 * @return array{category:array<string,int>,post_tag:array<string,int>,pages:array<string,int>,posts:array<string,int>}
	 */
	public function write( string $language ): array {
		$ids = array(
			'category' => array(),
			'post_tag' => array(),
			'pages'    => array(),
			'posts'    => array(),
		);

		foreach ( array(
			'category' => SiteChorusBenchContent::CATEGORIES,
			'post_tag' => SiteChorusBenchContent::TAGS,
		) as $taxonomy => $terms ) {
			foreach ( $terms as $key => $term ) {
				$ids[ $taxonomy ][ $key ] = $this->term( 'en' === $language ? $term[0] : $term[2], $taxonomy, 'en' === $language ? $term[1] : $term[3], $language );
			}
		}

		foreach ( SiteChorusBenchContent::PAGES as $key => $page ) {
			$english = 'en' === $language;

			$ids['pages'][ $key ] = $this->post(
				array(
					'post_type'    => 'page',
					'post_title'   => $english ? $page[0] : $page[2],
					'post_name'    => $english ? $page[1] : $page[3],
					'post_content' => SiteChorusBenchContent::page_content( $english ? $page[5] : $page[6] ),
					'post_parent'  => '' === $page[4] ? 0 : $ids['pages'][ $page[4] ],
					'menu_order'   => count( $ids['pages'] ),
				),
				$language
			);
		}

		foreach ( SiteChorusBenchContent::posts() as $key => $post ) {
			$fields = $post[ $language ];
			$id     = $this->post(
				array(
					'post_type'     => 'post',
					'post_title'    => $fields['title'],
					'post_name'     => $fields['slug'],
					'post_excerpt'  => $fields['excerpt'],
					'post_content'  => SiteChorusBenchContent::post_content( $fields ),
					'post_date'     => $post['date'],
					'post_date_gmt' => $post['date'],
				),
				$language
			);

			wp_set_object_terms( $id, array_map( static fn ( string $category ): int => $ids['category'][ $category ], $post['categories'] ), 'category' );
			wp_set_object_terms( $id, array_map( static fn ( string $tag ): int => $ids['post_tag'][ $tag ], $post['tags'] ), 'post_tag' );

			$ids['posts'][ $key ] = $id;
		}

		return $ids;
	}

	/**
	 * The featured images, as attachments with their files and the sizes
	 * WordPress makes, and the English alternative texts.
	 *
	 * @return array<string,int> Image key => attachment ID.
	 */
	public function images(): array {
		$ids = array();

		foreach ( SiteChorusBenchContent::IMAGES as $key => $image ) {
			$ids[ $key ] = self::image( $image[0], $image[1], $image[2], $image[4] );
		}

		return $ids;
	}

	/**
	 * Set the featured image of every post whose topic has one.
	 *
	 * @param array<string,int> $posts  Post key => post ID.
	 * @param array<string,int> $images Image key => attachment ID.
	 */
	public static function featured_images( array $posts, array $images ): void {
		foreach ( SiteChorusBenchContent::posts() as $key => $post ) {
			if ( '' !== $post['image'] && isset( $posts[ $key ], $images[ $post['image'] ] ) ) {
				set_post_thumbnail( $posts[ $key ], $images[ $post['image'] ] );
			}
		}
	}

	/**
	 * The primary menu in one language: its eight items point to that
	 * language's pages and categories.
	 *
	 * @param string                                                    $language `en` or `de`.
	 * @param array{category:array<string,int>,pages:array<string,int>} $ids      The language's objects.
	 * @return int Menu ID.
	 */
	public static function menu( string $language, array $ids ): int {
		$menu = wp_create_nav_menu( SiteChorusBenchContent::MENU_NAME[ $language ] );

		if ( ! is_int( $menu ) ) {
			throw new RuntimeException( 'The menu could not be created: ' . $menu->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$items = array();

		foreach ( SiteChorusBenchContent::MENU as list( $kind, $key, $parent ) ) {
			$item = wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'page' === $kind ? 'post_type' : 'taxonomy',
					'menu-item-object'    => $kind,
					'menu-item-object-id' => 'page' === $kind ? $ids['pages'][ $key ] : $ids['category'][ $key ],
					'menu-item-parent-id' => '' === $parent ? 0 : $items[ $parent ],
					'menu-item-status'    => 'publish',
				)
			);

			if ( ! is_int( $item ) ) {
				throw new RuntimeException( 'The menu item for ' . $key . ' could not be created.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
			}

			$items[ $key ] = $item;
		}

		return $menu;
	}

	/**
	 * A menu item that points to a post of another type, such as a
	 * plugin's language switcher entry.
	 *
	 * @param int    $menu      Menu ID.
	 * @param string $post_type Post type.
	 * @param int    $post_id   Post ID.
	 * @return int Item ID.
	 */
	public static function menu_post_item( int $menu, string $post_type, int $post_id ): int {
		$item = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => $post_type,
				'menu-item-object-id' => $post_id,
				'menu-item-status'    => 'publish',
			)
		);

		if ( ! is_int( $item ) ) {
			throw new RuntimeException( 'The menu item for ' . $post_type . ' ' . $post_id . ' could not be created.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $item;
	}

	/**
	 * Put a menu at Twenty Twenty-One's primary location.
	 *
	 * @param int $menu Menu ID.
	 */
	public static function locate_menu( int $menu ): void {
		$locations            = get_theme_mod( 'nav_menu_locations', array() );
		$locations            = is_array( $locations ) ? $locations : array();
		$locations['primary'] = $menu;
		set_theme_mod( 'nav_menu_locations', $locations );
	}

	/**
	 * The list of WordPress's translations, cached as WordPress caches the
	 * answer of WordPress.org. The labs answer WordPress.org with empty
	 * lists, which WordPress does not cache, so a plugin that reads the list
	 * (TranslatePress does, on every request) would ask for it on every
	 * request, which a site that reaches WordPress.org does only when the
	 * cache runs out. The lab's German entry is enough for what the plugins
	 * read; it is set after seeding, so no seed tries to download a
	 * language pack from it.
	 */
	public static function cache_translations_list(): void {
		$version = get_bloginfo( 'version' );

		set_site_transient(
			'available_translations',
			array(
				'de_DE' => array(
					'language'     => 'de_DE',
					'version'      => $version,
					'updated'      => gmdate( 'Y-m-d H:i:s' ),
					'english_name' => 'German',
					'native_name'  => 'Deutsch',
					'package'      => 'https://downloads.wordpress.org/translation/core/' . $version . '/de_DE.zip',
					'iso'          => array(
						1 => 'de',
					),
					'strings'      => array(
						'continue' => 'Weiter',
					),
				),
			),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Twenty Twenty-One's footer widgets: search, the five newest posts,
	 * the categories and the monthly archives, with their default titles.
	 */
	public static function widgets(): void {
		update_option(
			'widget_search',
			array(
				2              => array( 'title' => '' ),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_recent-posts',
			array(
				2              => array(
					'title'  => '',
					'number' => 5,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_categories',
			array(
				2              => array(
					'title'        => '',
					'count'        => 0,
					'hierarchical' => 0,
					'dropdown'     => 0,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_archives',
			array(
				2              => array(
					'title'    => '',
					'count'    => 0,
					'dropdown' => 0,
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'wp_inactive_widgets' => array(),
				'sidebar-1'           => array( 'search-2', 'recent-posts-2', 'categories-2', 'archives-2' ),
				'array_version'       => 3,
			)
		);
	}

	/**
	 * The English site title and tagline, the static front page and the
	 * posts page.
	 *
	 * @param array{pages:array<string,int>} $english The English objects.
	 */
	public static function reading( array $english ): void {
		update_option( 'blogname', SiteChorusBenchContent::SITE['title']['en'] );
		update_option( 'blogdescription', SiteChorusBenchContent::SITE['tagline']['en'] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $english['pages'][ SiteChorusBenchContent::FRONT_PAGE ] );
		update_option( 'page_for_posts', $english['pages'][ SiteChorusBenchContent::POSTS_PAGE ] );
	}

	/**
	 * The English addresses the benchmark measures, as paths.
	 *
	 * @param array{category:array<string,int>,posts:array<string,int>} $english The English objects.
	 * @return array{front:string,article:string,category:string}
	 */
	public static function english_addresses( array $english ): array {
		return array(
			'front'    => '/',
			'article'  => self::path( (string) get_permalink( $english['posts'][ SiteChorusBenchContent::MEASURED_POST ] ) ),
			'category' => self::path( (string) get_term_link( $english['category'][ SiteChorusBenchContent::MEASURED_CATEGORY ], 'category' ) ),
		);
	}

	/**
	 * The path and query of an address on this site.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function path( string $url ): string {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		return ( '' === $path ? '/' : $path ) . ( is_string( $query ) && '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Every published post, page and term of the site in one language as
	 * paths: what a plugin that registers its texts when a page is served
	 * renders once before the benchmark measures.
	 *
	 * @param array{category:array<string,int>,post_tag:array<string,int>,pages:array<string,int>,posts:array<string,int>} $ids The language's objects.
	 * @return list<string>
	 */
	public static function every_address( array $ids ): array {
		$paths = array();

		foreach ( array_merge( $ids['pages'], $ids['posts'] ) as $id ) {
			$paths[] = self::path( (string) get_permalink( $id ) );
		}

		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			foreach ( $ids[ $taxonomy ] as $id ) {
				$paths[] = self::path( (string) get_term_link( $id, $taxonomy ) );
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Create a post through the inserter.
	 *
	 * @param array<string,mixed> $postarr  Post fields.
	 * @param string              $language `en` or `de`.
	 * @return int
	 */
	private function post( array $postarr, string $language ): int {
		$id = ( $this->insert_post )(
			$postarr + array(
				'post_status' => 'publish',
				'post_author' => 1,
			),
			$language
		);

		if ( ! is_int( $id ) || 0 === $id ) {
			throw new RuntimeException( 'The post "' . $postarr['post_title'] . '" could not be created' . ( $id instanceof WP_Error ? ': ' . $id->get_error_message() : '.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return $id;
	}

	/**
	 * Create a term through the inserter.
	 *
	 * @param string $name     Name.
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Slug.
	 * @param string $language `en` or `de`.
	 * @return int
	 */
	private function term( string $name, string $taxonomy, string $slug, string $language ): int {
		$term = ( $this->insert_term )( $name, $taxonomy, $slug, $language );

		if ( ! is_array( $term ) || ! isset( $term['term_id'] ) ) {
			throw new RuntimeException( 'The term "' . $name . '" could not be created' . ( $term instanceof WP_Error ? ': ' . $term->get_error_message() : '.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		return (int) $term['term_id'];
	}

	/**
	 * An image attachment with its sizes: PNGs of one colour in the uploads
	 * directory, the full size and WordPress's default sizes, with the
	 * metadata WordPress would store. Written without an image library, so
	 * the site is the same on every PHP build.
	 *
	 * @param string $name  File name without extension.
	 * @param string $title Title.
	 * @param string $alt   Alternative text.
	 * @param array  $color Red, green and blue.
	 * @phpstan-param array{0:int,1:int,2:int} $color
	 * @return int
	 */
	private static function image( string $name, string $title, string $alt, array $color ): int {
		$width  = 1200;
		$height = 800;
		$upload = wp_upload_bits( $name . '.png', null, self::png( $width, $height, $color ) );

		if ( '' !== (string) $upload['error'] ) {
			throw new RuntimeException( 'The image ' . $name . ' could not be stored: ' . $upload['error'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $title,
				'post_status'    => 'inherit',
			),
			$upload['file'],
			0,
			true
		);

		if ( ! is_int( $id ) ) {
			throw new RuntimeException( 'The image ' . $name . ' could not be created: ' . $id->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Seed script output.
		}

		$base = pathinfo( $upload['file'], PATHINFO_FILENAME );
		$meta = array(
			'width'    => $width,
			'height'   => $height,
			'file'     => _wp_relative_upload_path( $upload['file'] ),
			'filesize' => (int) filesize( $upload['file'] ),
			'sizes'    => array(),
		);

		foreach ( array(
			'thumbnail'    => array( 150, 150, true ),
			'medium'       => array( 300, 300, false ),
			'medium_large' => array( 768, 0, false ),
			'large'        => array( 1024, 1024, false ),
		) as $size => list( $max_width, $max_height, $crop ) ) {
			$fits = $crop ? array( $max_width, $max_height ) : wp_constrain_dimensions( $width, $height, $max_width, $max_height );
			$file = $base . '-' . $fits[0] . 'x' . $fits[1] . '.png';
			$path = dirname( $upload['file'] ) . '/' . $file;

			file_put_contents( $path, self::png( (int) $fits[0], (int) $fits[1], $color ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed script: writes the image's sizes next to it.

			$meta['sizes'][ $size ] = array(
				'file'      => $file,
				'width'     => (int) $fits[0],
				'height'    => (int) $fits[1],
				'mime-type' => 'image/png',
				'filesize'  => (int) filesize( $path ),
			);
		}//end foreach

		wp_update_attachment_metadata( $id, $meta );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );

		return $id;
	}

	/**
	 * A PNG of one colour, made without an image library.
	 *
	 * @param int   $width  Width.
	 * @param int   $height Height.
	 * @param array $color  Red, green and blue.
	 * @phpstan-param array{0:int,1:int,2:int} $color
	 * @return string
	 */
	private static function png( int $width, int $height, array $color ): string {
		$chunk = static fn ( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		$row   = "\0" . str_repeat( pack( 'C3', $color[0], $color[1], $color[2] ), $width );

		return "\x89PNG\r\n\x1a\n"
			. $chunk( 'IHDR', pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 ) )
			. $chunk( 'IDAT', (string) gzcompress( str_repeat( $row, $height ), 6 ) )
			. $chunk( 'IEND', '' );
	}
}
