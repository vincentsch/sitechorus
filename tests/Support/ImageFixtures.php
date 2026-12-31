<?php
/**
 * Images with sizes, without an image library.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

/**
 * Makes image attachments whose metadata lists WordPress's default sizes
 * (thumbnail, medium, medium_large, large) as `wp_generate_attachment_metadata()`
 * makes them, so `srcset`, sizes and their addresses work in the tests on
 * every PHP build, also without GD or Imagick. The files themselves are not
 * written: WordPress builds addresses and `srcset` from the metadata alone.
 */
trait ImageFixtures {

	/**
	 * An image attachment with its sizes.
	 *
	 * @param string              $name   File name without extension, such as `poster`.
	 * @param int                 $width  Width of the full size.
	 * @param int                 $height Height of the full size.
	 * @param array<string,mixed> $args   `title`, `alt`, `folder` (default `2026/11`), `scaled` (stored as `<name>-scaled.png` with the original kept), `mime` (default `image/png`), `parent`.
	 * @return int Attachment ID.
	 */
	protected function image_with_sizes( string $name, int $width, int $height, array $args = array() ): int {
		$folder    = is_string( $args['folder'] ?? null ) ? $args['folder'] : '2026/11';
		$mime      = is_string( $args['mime'] ?? null ) ? $args['mime'] : 'image/png';
		$extension = 'image/jpeg' === $mime ? 'jpg' : 'png';
		$scaled    = true === ( $args['scaled'] ?? false );
		$file      = $folder . '/' . $name . ( $scaled ? '-scaled' : '' ) . '.' . $extension;

		$id = self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_title'     => is_string( $args['title'] ?? null ) ? $args['title'] : $name,
				'post_status'    => 'inherit',
				'post_mime_type' => $mime,
				'post_parent'    => is_int( $args['parent'] ?? null ) ? $args['parent'] : 0,
			)
		);

		$sizes = array();

		foreach ( self::default_sizes() as $size => $box ) {
			list( $max_width, $max_height, $crop ) = $box;

			if ( $crop ) {
				if ( $width <= $max_width || $height <= $max_height ) {
					continue;
				}

				$size_width  = $max_width;
				$size_height = $max_height;
			} else {
				$ratio = min( $max_width > 0 ? $max_width / $width : INF, $max_height > 0 ? $max_height / $height : INF );

				if ( $ratio >= 1 ) {
					continue;
				}

				$size_width  = (int) round( $width * $ratio );
				$size_height = (int) round( $height * $ratio );
			}

			$sizes[ $size ] = array(
				'file'      => $name . '-' . $size_width . 'x' . $size_height . '.' . $extension,
				'width'     => $size_width,
				'height'    => $size_height,
				'mime-type' => $mime,
				'filesize'  => 1000,
			);
		}//end foreach

		$meta = array(
			'width'    => $width,
			'height'   => $height,
			'file'     => $file,
			'filesize' => 5000,
			'sizes'    => $sizes,
		);

		if ( $scaled ) {
			$meta['original_image'] = $name . '.' . $extension;
		}

		wp_update_attachment_metadata( $id, $meta );

		if ( is_string( $args['alt'] ?? null ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $args['alt'] );
		}

		return $id;
	}

	/**
	 * The address of one of an image's files in the uploads folder.
	 *
	 * @param string $file File name with its folder, such as `2026/11/poster-300x200.png`.
	 * @return string
	 */
	protected static function upload_url( string $file ): string {
		return wp_get_upload_dir()['baseurl'] . '/' . $file;
	}

	/**
	 * WordPress's default sizes: width, height and whether they are cropped.
	 *
	 * @return array<string,array{0:int,1:int,2:bool}>
	 */
	private static function default_sizes(): array {
		return array(
			'thumbnail'    => array( 150, 150, true ),
			'medium'       => array( 300, 300, false ),
			'medium_large' => array( 768, 0, false ),
			'large'        => array( 1024, 1024, false ),
		);
	}
}
