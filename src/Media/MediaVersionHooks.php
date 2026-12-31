<?php
/**
 * Image versions on the front end.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

use WP_HTML_Tag_Processor;
use WP_Post;
use WP_Query;

/**
 * On a front-end page whose request language has a version of an image
 * (`MediaVersions`), WordPress shows the version's file wherever it shows
 * the image. The gate is `MediaHooks::edition()`: front-end pages of a
 * language other than the main one, hidden languages only for people who
 * may see them. The image's ID stays, and so do its texts, which
 * `MediaHooks` shows in that language.
 *
 * - `wp_get_attachment_url` and `wp_get_attachment_metadata` give the
 *   version's address and size data for the image, so every image
 *   WordPress builds from the image's ID shows the version's file, sizes
 *   and `srcset`: featured images, `wp_get_attachment_image()`,
 *   `[gallery]`, attachment pages, the custom logo, the site logo block,
 *   the site icon, and the images SEO plugins build from an ID.
 * - `wp_content_img_tag` rebuilds images in content, which WordPress has
 *   given their sizes from the image's (by then the version's) data and so
 *   none: the version's address, `width`, `height`, `srcset` and `sizes`,
 *   for the size of the image the address named, keeping the class
 *   `wp-image-<id>` and an alt text written in the content, and then the
 *   `loading` and `fetchpriority` WordPress gives sized images. Images
 *   without that class are found by their address and also get the image's
 *   alt text in that language when theirs is empty. A tag that already
 *   shows one of the version's files stays as it is: block themes filter
 *   the images of the whole template a second time.
 * - At `wp`, when the page is about to show an image with a version, one
 *   batch loads every image it is about to show (the logo, the site icon,
 *   the main query's featured images and the images in their content) with
 *   the versions, so WordPress's own loading of them finds them in memory.
 *
 * The admin, the editors, core REST, WP-Cron, WP-CLI, the main language
 * and languages without versions are left as WordPress makes them.
 */
final class MediaVersionHooks {

	/**
	 * Whether a version's own address or data is being read, so the filters
	 * leave that read alone.
	 *
	 * @var bool
	 */
	private static bool $reading = false;

	/**
	 * Register hooks. The file filters run late, so the version's address
	 * and data come back as WordPress and other plugins make them for the
	 * version, filtered once.
	 */
	public static function register_hooks(): void {
		add_filter( 'wp_get_attachment_url', array( self::class, 'url' ), 99, 2 );
		add_filter( 'wp_get_attachment_metadata', array( self::class, 'metadata' ), 99, 2 );
		add_filter( 'wp_content_img_tag', array( self::class, 'content_image' ), 11, 3 );
		add_action( 'wp', array( self::class, 'prime' ), 11, 0 );
	}

	/**
	 * The version a front-end page of the request language shows instead of
	 * an image, or null.
	 *
	 * @param int $image Attachment ID.
	 * @return int|null
	 */
	public static function version( int $image ): ?int {
		$edition = $image > 0 ? MediaHooks::edition() : null;

		return null === $edition ? null : MediaVersions::stored()->version_of( $image, $edition );
	}

	/**
	 * The version's address for an image.
	 *
	 * @param mixed $url           Address.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function url( mixed $url, mixed $attachment_id = 0 ): mixed {
		if ( self::$reading || ! is_numeric( $attachment_id ) ) {
			return $url;
		}

		$version = self::version( (int) $attachment_id );

		if ( null === $version ) {
			return $url;
		}

		self::$reading = true;

		try {
			$own = wp_get_attachment_url( $version );
		} finally {
			self::$reading = false;
		}

		return is_string( $own ) && '' !== $own ? $own : $url;
	}

	/**
	 * The version's size data for an image.
	 *
	 * @param mixed $data          Metadata.
	 * @param mixed $attachment_id Attachment ID.
	 * @return mixed
	 */
	public static function metadata( mixed $data, mixed $attachment_id = 0 ): mixed {
		if ( self::$reading || ! is_numeric( $attachment_id ) ) {
			return $data;
		}

		$version = self::version( (int) $attachment_id );

		if ( null === $version ) {
			return $data;
		}

		self::$reading = true;

		try {
			$own = wp_get_attachment_metadata( $version );
		} finally {
			self::$reading = false;
		}

		// A version without data of its own has none: WordPress then shows its file without sizes, never the image's sizes in the version's folder.
		return is_array( $own ) ? $own : false;
	}

	/**
	 * An image in content rebuilt from its version: by its `wp-image-<id>`
	 * class, or by its address when it has none.
	 *
	 * @param mixed $image         The `<img>` tag.
	 * @param mixed $context       Where the content is shown.
	 * @param mixed $attachment_id Attachment ID, 0 when unknown.
	 * @return mixed
	 */
	public static function content_image( mixed $image, mixed $context = '', mixed $attachment_id = 0 ): mixed {
		if ( ! is_string( $image ) ) {
			return $image;
		}

		$edition  = MediaHooks::edition();
		$versions = null === $edition ? null : MediaVersions::stored();

		if ( null === $edition || null === $versions || ! $versions->has_edition( $edition ) ) {
			return $image;
		}

		$tag = new WP_HTML_Tag_Processor( $image );

		if ( ! $tag->next_tag( array( 'tag_name' => 'img' ) ) ) {
			return $image;
		}

		$src = $tag->get_attribute( 'src' );

		if ( ! is_string( $src ) || '' === $src ) {
			return $image;
		}

		$id         = is_int( $attachment_id ) ? $attachment_id : 0;
		$by_address = $id <= 0;

		if ( $by_address ) {
			$path = self::relative_path( $src );
			$id   = null === $path ? 0 : ( $versions->match( $path ) ?? 0 );
		}

		$version = $id > 0 ? $versions->version_of( $id, $edition ) : null;

		// Block themes filter the whole template's images once more: a tag that already shows one of the version's files stays as it is.
		if ( null === $version || self::is_file_of( $version, $src ) ) {
			return $image;
		}

		$found = self::version_file( $id, $src, $by_address );

		if ( null === $found ) {
			return $image;
		}

		// WordPress adds `loading` and `fetchpriority` only to images that have a width and a height.
		$given_width  = $tag->get_attribute( 'width' );
		$given_height = $tag->get_attribute( 'height' );
		$sized        = is_string( $given_width ) && is_string( $given_height );
		$width        = $found['width'];
		$height       = $found['height'];

		// A width the content gives by hand, other than the image's own for that file, stays, with the height of the version's shape.
		if ( $width > 0 && $height > 0 && is_string( $given_width ) && ctype_digit( $given_width ) && (int) $given_width > 0 ) {
			$own  = wp_get_attachment_metadata( $id, true );
			$file = is_array( $own ) ? wp_image_src_get_dimensions( $src, $own, $id ) : false;

			if ( ! is_array( $file ) || (int) $file[0] !== (int) $given_width || ( is_string( $given_height ) && (int) $file[1] !== (int) $given_height ) ) {
				$height = max( 1, (int) round( (int) $given_width * $height / $width ) );
				$width  = (int) $given_width;
			}
		}

		$tag->set_attribute( 'src', $found['url'] );

		if ( $width > 0 && $height > 0 ) {
			$tag->set_attribute( 'width', (string) $width );
			$tag->set_attribute( 'height', (string) $height );
		} else {
			$tag->remove_attribute( 'width' );
			$tag->remove_attribute( 'height' );
		}

		$size   = array( $width, $height );
		$meta   = wp_get_attachment_metadata( $id );
		$srcset = is_array( $meta ) && $width > 0 ? wp_calculate_image_srcset( $size, $found['url'], $meta, $id ) : false;
		$sizes  = is_string( $srcset ) && '' !== $srcset ? wp_calculate_image_sizes( $size, $found['url'], $meta, $id ) : false;

		if ( is_string( $srcset ) && '' !== $srcset && is_string( $sizes ) && '' !== $sizes ) {
			$tag->set_attribute( 'srcset', $srcset );
			$tag->set_attribute( 'sizes', $sizes );
		} else {
			$tag->remove_attribute( 'srcset' );
			$tag->remove_attribute( 'sizes' );
		}

		$alt = $tag->get_attribute( 'alt' );

		if ( $by_address && ( ! is_string( $alt ) || '' === trim( $alt ) ) ) {
			$text = MediaTextsService::stored( $id )->text( $edition, MediaTexts::ALT );

			if ( null !== $text ) {
				$tag->set_attribute( 'alt', trim( wp_strip_all_tags( $text ) ) );
			}
		}

		$html = $tag->get_updated_html();

		// An image WordPress could not size (its address names no file of the version's data) missed `loading` and `fetchpriority`; it gets them now, as WordPress decides them for its place on the page.
		if ( ! $sized && $width > 0 && $height > 0 && function_exists( 'wp_img_tag_add_loading_optimization_attrs' ) ) {
			$html = wp_img_tag_add_loading_optimization_attrs( $html, is_string( $context ) ? $context : '' );
		}

		// WordPress adds `auto` to the sizes of lazy images; the new sizes get it the same way.
		return function_exists( 'wp_img_tag_add_auto_sizes' ) ? wp_img_tag_add_auto_sizes( $html ) : $html;
	}

	/**
	 * Whether an address is one of an attachment's own files: its file, the
	 * original of a `-scaled` file or one of its sizes, in its folder. The
	 * folder counts, so a file of the same name in another folder is not
	 * the attachment's. The address's path is compared from its end, so an
	 * address a plugin moved to another host (a CDN) is still recognised.
	 *
	 * @param int    $attachment Attachment ID.
	 * @param string $src        Address.
	 * @return bool
	 */
	private static function is_file_of( int $attachment, string $src ): bool {
		$path = wp_parse_url( $src, PHP_URL_PATH );
		$file = get_post_meta( $attachment, '_wp_attached_file', true );

		if ( ! is_string( $path ) || '' === $path || ! is_string( $file ) || '' === $file ) {
			return false;
		}

		$path   = rawurldecode( $path );
		$name   = MediaVersions::basename( $path );
		$slash  = strrpos( $file, '/' );
		$folder = false === $slash ? '' : substr( $file, 0, $slash + 1 );

		if ( '' === $name || ! str_ends_with( $path, '/' . ltrim( $folder, '/' ) . $name ) ) {
			return false;
		}

		$meta = wp_get_attachment_metadata( $attachment, true );

		return MediaVersions::basename( $file ) === $name || ( is_array( $meta ) && null !== MediaVersions::size_of( $meta, $name ) );
	}

	/**
	 * Right after the main query: when the page is about to show an image
	 * with a version in the request language, load every image it is about
	 * to show, with their versions, in one batch (two queries without an
	 * object cache, none with one). WordPress loads a query's featured
	 * images, and two or more images of one content, in one call each; with
	 * all of them in memory those calls cost nothing, so a batch of only the
	 * versioned ones would not do.
	 */
	public static function prime(): void {
		global $wp_the_query;

		$edition = MediaHooks::edition();

		// Sitemaps, robots.txt and the favicon show no images.
		if ( null === $edition || ! $wp_the_query instanceof WP_Query || '' !== (string) $wp_the_query->get( 'sitemap' ) || '' !== (string) $wp_the_query->get( 'sitemap-stylesheet' ) || $wp_the_query->is_robots() || $wp_the_query->is_favicon() ) {
			return;
		}

		$versions = MediaVersions::stored();

		if ( ! $versions->has_edition( $edition ) ) {
			return;
		}

		$ids   = self::shown( $wp_the_query, $versions );
		$extra = array();

		foreach ( $ids as $id ) {
			$version = $versions->version_of( $id, $edition );

			if ( null !== $version ) {
				$extra[] = $version;
			}
		}

		if ( array() !== $extra ) {
			_prime_post_caches( array_values( array_unique( array_merge( $ids, $extra ) ) ), false, true );
		}
	}

	/**
	 * The version's file for an address of an image: in the size the
	 * address names in the image's own data, else the full size. For SEO
	 * plugins that print an image's address they stored, and for images in
	 * content. Null when the request language shows the image itself.
	 *
	 * @param string $url Address of an image's file.
	 * @return array{image:int,version:int,url:string,width:int,height:int,type:string}|null
	 */
	public static function address( string $url ): ?array {
		$edition = MediaHooks::edition();

		if ( null === $edition ) {
			return null;
		}

		$versions = MediaVersions::stored();

		if ( ! $versions->has_edition( $edition ) ) {
			return null;
		}

		$path  = self::relative_path( $url );
		$image = null === $path ? null : $versions->match( $path );

		if ( null === $image ) {
			return null;
		}

		$version = $versions->version_of( $image, $edition );
		$found   = null === $version ? null : self::version_file( $image, $url, true );

		if ( null === $version || null === $found ) {
			return null;
		}

		return array(
			'image'   => $image,
			'version' => $version,
		) + $found;
	}

	/**
	 * An address's path inside the uploads folder, or null for an address
	 * outside it (or on another host).
	 *
	 * @param string $url Address.
	 * @return string|null
	 */
	public static function relative_path( string $url ): ?string {
		$uploads = wp_get_upload_dir();

		if ( ! is_string( $uploads['baseurl'] ?? null ) || '' === $uploads['baseurl'] ) {
			return null;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$base = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}

		if ( is_string( $host ) && '' !== $host ) {
			$hosts = array_filter(
				array(
					wp_parse_url( $uploads['baseurl'], PHP_URL_HOST ),
					wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ),
					wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_HOST ),
				),
				'is_string'
			);

			if ( ! in_array( strtolower( $host ), array_map( 'strtolower', $hosts ), true ) ) {
				return null;
			}
		}

		$prefix = rtrim( is_string( $base ) ? $base : '', '/' ) . '/';

		if ( ! str_starts_with( $path, $prefix ) ) {
			return null;
		}

		$relative = rawurldecode( substr( $path, strlen( $prefix ) ) );

		return '' === $relative ? null : $relative;
	}

	/**
	 * The version's address and size for an image, in the size an address
	 * of the image names: the size whose file is the address's file in the
	 * image's own data, else the full size. An address found only by its
	 * name ($confirm) must be one of the image's own files, so an unrelated
	 * upload whose name merely looks like one of its sizes stays as it is.
	 *
	 * @param int    $image   Attachment ID of the image.
	 * @param string $src     Address of one of the image's files.
	 * @param bool   $confirm Whether the address was found only by its name.
	 * @return array{url:string,width:int,height:int,type:string}|null
	 */
	private static function version_file( int $image, string $src, bool $confirm = false ): ?array {
		$own  = wp_get_attachment_metadata( $image, true );
		$path = wp_parse_url( $src, PHP_URL_PATH );
		$name = MediaVersions::basename( rawurldecode( is_string( $path ) ? $path : $src ) );
		$size = is_array( $own ) ? MediaVersions::size_of( $own, $name ) : null;

		if ( null === $size && $confirm && MediaVersions::basename( (string) MediaVersions::stored()->file( $image ) ) !== $name ) {
			return null;
		}

		$size = $size ?? 'full';

		// With the filters above, the image's data is the version's.
		$found = image_downsize( $image, $size );

		if ( ! is_array( $found ) || ! is_string( $found[0] ?? null ) || '' === $found[0] ) {
			return null;
		}

		$meta    = wp_get_attachment_metadata( $image );
		$version = self::version( $image );
		$type    = is_array( $meta ) && 'full' !== $size && is_string( $meta['sizes'][ $size ]['mime-type'] ?? null ) ? $meta['sizes'][ $size ]['mime-type'] : (string) get_post_mime_type( (int) $version );

		// The file's own dimensions, as WordPress sizes images in content; image_downsize() caps large sizes at the theme's content width.
		$dimensions = is_array( $meta ) ? wp_image_src_get_dimensions( $found[0], $meta, $image ) : false;

		return array(
			'url'    => $found[0],
			'width'  => is_array( $dimensions ) ? (int) $dimensions[0] : (int) ( $found[1] ?? 0 ),
			'height' => is_array( $dimensions ) ? (int) $dimensions[1] : (int) ( $found[2] ?? 0 ),
			'type'   => $type,
		);
	}

	/**
	 * The images a page is about to show: the logo and the site icon, the
	 * featured images of the main query's posts, their `[gallery ids]`, and
	 * the images in their content by their `wp-image-<id>` class or by the
	 * file of an image with versions. Read from data WordPress has loaded:
	 * the autoloaded options and the main query's posts with their meta.
	 *
	 * @param WP_Query      $query    The main query.
	 * @param MediaVersions $versions Record.
	 * @return list<int>
	 */
	private static function shown( WP_Query $query, MediaVersions $versions ): array {
		$ids  = array();
		$all  = wp_load_alloptions();
		$mods = maybe_unserialize( $all[ 'theme_mods_' . get_stylesheet() ] ?? '' );

		foreach ( array( $all['site_logo'] ?? 0, is_array( $mods ) ? ( $mods['custom_logo'] ?? 0 ) : 0, $all['site_icon'] ?? 0 ) as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}

		$files = array();

		foreach ( $versions->files() as $image => $file ) {
			$files[ $image ] = (string) preg_replace( '/(?:-scaled)?\.[A-Za-z0-9]+$/', '', $file );
		}

		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$thumbnail = (int) get_post_meta( $post->ID, '_thumbnail_id', true );

			if ( $thumbnail > 0 ) {
				$ids[] = $thumbnail;
			}

			$content = (string) $post->post_content;

			if ( str_contains( $content, '[gallery' ) ) {
				$ids = array_merge( $ids, MediaReferences::gallery_ids( $content ) );
			}

			if ( str_contains( $content, 'wp-image-' ) && preg_match_all( '/wp-image-([0-9]+)/', $content, $found ) > 0 ) {
				$ids = array_merge( $ids, array_map( 'intval', $found[1] ) );
			}

			foreach ( $files as $image => $stem ) {
				if ( '' !== $stem && str_contains( $content, $stem ) ) {
					$ids[] = $image;
				}
			}
		}//end foreach

		return array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );
	}
}
