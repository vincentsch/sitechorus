<?php
/**
 * Media texts on the front end.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Registers the media texts meta and, on front-end pages in an edition
 * other than the main one, puts the edition's texts where WordPress outputs
 * an attachment's own:
 *
 * - the `alt` of images WordPress builds (`wp_get_attachment_image()`, so
 *   featured images and gallery images too), unless the caller gave an alt
 *   of its own, such as a linked featured image's post title;
 * - images in content (image blocks and classic images, `wp-image-<id>`)
 *   without an alt text of their own (`wp_content_img_tag`, which runs after
 *   WordPress loaded the images' meta);
 * - captions (`wp_get_attachment_caption()`, the attachment's excerpt, and
 *   the captions the `[gallery]` shortcode shows);
 * - the attachment's title (`the_title`, `single_post_title`) and its
 *   description on its attachment page (`the_content`).
 *
 * A text the edition does not have falls back to the main edition's, that
 * is WordPress's own field. The texts come from the attachment's meta,
 * which WordPress has loaded with the image, so no query is added. Admin
 * screens, REST, WP-Cron, WP-CLI, the main edition and sites with one
 * edition are left as WordPress makes them.
 */
final class MediaHooks {

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_meta' ), 10, 0 );
		add_filter( 'wp_get_attachment_image_attributes', array( self::class, 'image_attributes' ), 10, 2 );
		add_filter( 'get_post_metadata', array( self::class, 'alt_meta' ), 10, 3 );
		add_filter( 'wp_content_img_tag', array( self::class, 'content_image' ), 10, 3 );
		add_filter( 'wp_get_attachment_caption', array( self::class, 'caption' ), 10, 2 );
		add_filter( 'get_the_excerpt', array( self::class, 'excerpt' ), 1, 2 );
		add_filter( 'the_title', array( self::class, 'title' ), 1, 2 );
		add_filter( 'single_post_title', array( self::class, 'single_title' ), 1, 2 );
		add_filter( 'the_content', array( self::class, 'description' ), 1, 1 );
		add_filter( 'do_shortcode_tag', array( self::class, 'gallery' ), 10, 2 );
	}

	/**
	 * Register the meta: protected (it starts with an underscore), and
	 * neither shown nor writable through the core REST API. Only the media
	 * texts service writes it.
	 */
	public static function register_meta(): void {
		register_post_meta(
			'attachment',
			MediaTexts::META,
			array(
				'type'              => 'object',
				'single'            => true,
				'show_in_rest'      => false,
				'auth_callback'     => '__return_false',
				'sanitize_callback' => static fn ( mixed $value ): array => MediaTexts::from_meta( $value )->to_meta(),
				'description'       => __( 'Alt text, caption, title and description of a media file in other languages.', 'sitechorus' ),
			)
		);
	}

	/**
	 * The alt text of an image WordPress builds, when it is the attachment's own.
	 *
	 * @param mixed $attr       Attributes.
	 * @param mixed $attachment Attachment.
	 * @return mixed
	 */
	public static function image_attributes( mixed $attr, mixed $attachment ): mixed {
		if ( ! is_array( $attr ) || ! $attachment instanceof WP_Post ) {
			return $attr;
		}

		$edition = self::edition();

		if ( null === $edition ) {
			return $attr;
		}

		$own = trim( wp_strip_all_tags( (string) get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true ) ) );

		if ( ( $attr['alt'] ?? '' ) !== $own ) {
			return $attr;
		}

		$alt = self::text( $attachment->ID, $edition, MediaTexts::ALT );

		if ( null !== $alt ) {
			$attr['alt'] = trim( wp_strip_all_tags( $alt ) );
		}

		return $attr;
	}

	/**
	 * An image in content without an alt text of its own gets the edition's.
	 *
	 * @param mixed $image         The `<img>` tag.
	 * @param mixed $context       Where the content is shown.
	 * @param mixed $attachment_id Attachment ID, 0 when unknown.
	 * @return mixed
	 */
	public static function content_image( mixed $image, mixed $context = '', mixed $attachment_id = 0 ): mixed {
		if ( ! is_string( $image ) || ! is_int( $attachment_id ) || $attachment_id <= 0 ) {
			return $image;
		}

		$edition = self::edition();

		if ( null === $edition ) {
			return $image;
		}

		$tag = new WP_HTML_Tag_Processor( $image );

		if ( ! $tag->next_tag( array( 'tag_name' => 'img' ) ) ) {
			return $image;
		}

		$current = $tag->get_attribute( 'alt' );

		if ( is_string( $current ) && '' !== trim( $current ) ) {
			return $image;
		}

		$alt = self::text( $attachment_id, $edition, MediaTexts::ALT );

		if ( null === $alt ) {
			return $image;
		}

		$tag->set_attribute( 'alt', trim( wp_strip_all_tags( $alt ) ) );

		return $tag->get_updated_html();
	}

	/**
	 * The alt text an attachment's meta holds, read as the edition's text,
	 * for code that reads it directly (such as an SEO plugin's Open Graph
	 * image description).
	 *
	 * @param mixed $value         Value so far (null to read the stored one).
	 * @param mixed $attachment_id Post ID.
	 * @param mixed $meta_key      Meta key.
	 * @return mixed
	 */
	public static function alt_meta( mixed $value, mixed $attachment_id, mixed $meta_key ): mixed {
		if ( null !== $value || '_wp_attachment_image_alt' !== $meta_key || ! is_numeric( $attachment_id ) ) {
			return $value;
		}

		$edition = self::edition();
		$alt     = null === $edition ? null : self::text( (int) $attachment_id, $edition, MediaTexts::ALT );

		return null === $alt ? $value : array( $alt );
	}

	/**
	 * The caption of an attachment.
	 *
	 * @param mixed $caption Caption.
	 * @param mixed $post_id Attachment ID.
	 * @return mixed
	 */
	public static function caption( mixed $caption, mixed $post_id = 0 ): mixed {
		$edition = is_string( $caption ) && is_numeric( $post_id ) ? self::edition() : null;

		if ( null === $edition ) {
			return $caption;
		}

		return self::text( (int) $post_id, $edition, MediaTexts::CAPTION ) ?? $caption;
	}

	/**
	 * The excerpt of an attachment is its caption, as on attachment pages.
	 *
	 * @param mixed $excerpt Excerpt, the post's own before other filters.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public static function excerpt( mixed $excerpt, mixed $post = null ): mixed {
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || $excerpt !== $post->post_excerpt ) {
			return $excerpt;
		}

		$edition = self::edition();

		return null === $edition ? $excerpt : ( self::text( $post->ID, $edition, MediaTexts::CAPTION ) ?? $excerpt );
	}

	/**
	 * The title of an attachment, when it is the attachment's own (without
	 * the prefixes of private or protected posts).
	 *
	 * @param mixed $title   Title.
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public static function title( mixed $title, mixed $post_id = 0 ): mixed {
		if ( ! is_string( $title ) || ! is_numeric( $post_id ) ) {
			return $title;
		}

		return self::attachment_title( $title, get_post( (int) $post_id ) );
	}

	/**
	 * The title of an attachment page in the document title.
	 *
	 * @param mixed $title Title.
	 * @param mixed $post  Post.
	 * @return mixed
	 */
	public static function single_title( mixed $title, mixed $post = null ): mixed {
		return is_string( $title ) && $post instanceof WP_Post ? self::attachment_title( $title, $post ) : $title;
	}

	/**
	 * The description of an attachment on its attachment page: the content
	 * of the current post when it is an attachment's own description.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function description( mixed $content ): mixed {
		$post = get_post();

		if ( ! is_string( $content ) || ! $post instanceof WP_Post || 'attachment' !== $post->post_type || $content !== $post->post_content ) {
			return $content;
		}

		$edition = self::edition();

		return null === $edition ? $content : ( self::text( $post->ID, $edition, MediaTexts::DESCRIPTION ) ?? $content );
	}

	/**
	 * Captions of the `[gallery]` shortcode, which reads the attachments'
	 * own captions. A caption is replaced where the gallery shows one, that
	 * is where the attachment has a caption in the main edition.
	 *
	 * @param mixed $output Shortcode output.
	 * @param mixed $tag    Shortcode name.
	 * @return mixed
	 */
	public static function gallery( mixed $output, mixed $tag = '' ): mixed {
		if ( 'gallery' !== $tag || ! is_string( $output ) || ! str_contains( $output, 'gallery-caption' ) ) {
			return $output;
		}

		$edition = self::edition();

		if ( null === $edition ) {
			return $output;
		}

		$replaced = preg_replace_callback(
			"/(<([a-z0-9]+) class='wp-caption-text gallery-caption' id='gallery-[0-9]+-([0-9]+)'>)(.*?)(<\/\\2>)/s",
			static function ( array $found ) use ( $edition ): string {
				$caption = self::text( (int) $found[3], $edition, MediaTexts::CAPTION );

				return null === $caption ? $found[0] : $found[1] . "\n\t\t\t\t" . wptexturize( $caption ) . "\n\t\t\t\t" . $found[5];
			},
			$output
		);

		return null === $replaced ? $output : $replaced;
	}

	/**
	 * The edition whose texts replace the attachments' own, and whose image
	 * versions replace the images' files (`MediaVersionHooks`): the request
	 * edition of a front-end page, unless it is the main edition. A hidden
	 * edition is a request edition only for people who may see it.
	 *
	 * @return string|null
	 */
	public static function edition(): ?string {
		if ( ! RequestContext::is_front() ) {
			return null;
		}

		$edition = CurrentRequest::edition()->id;

		return EditionUrls::current()->document()->is_main( $edition ) ? null : $edition;
	}

	/**
	 * An attachment's title in the request edition, when the title given is its own.
	 *
	 * @param string       $title Title.
	 * @param WP_Post|null $post  Post.
	 * @return string
	 */
	private static function attachment_title( string $title, ?WP_Post $post ): string {
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || $title !== $post->post_title ) {
			return $title;
		}

		$edition = self::edition();

		return null === $edition ? $title : ( self::text( $post->ID, $edition, MediaTexts::TITLE ) ?? $title );
	}

	/**
	 * One text of an attachment in an edition, or null.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $edition       Edition ID.
	 * @param string $field         Field.
	 * @return string|null
	 */
	private static function text( int $attachment_id, string $edition, string $field ): ?string {
		return $attachment_id > 0 ? MediaTextsService::stored( $attachment_id )->text( $edition, $field ) : null;
	}
}
