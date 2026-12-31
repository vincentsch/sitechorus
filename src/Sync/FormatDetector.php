<?php
/**
 * Detects a post's content format.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use Closure;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * Picks a post's format from its markers: LiveCanvas's page marker, then
 * block markup, then Githuber MD's Markdown flag, else classic HTML. Templates,
 * template parts, synced patterns and navigation menus are block content
 * even while they are empty. The filter
 * `sitechorus_content_format` overrides the choice per post. A Markdown post
 * is refused while Githuber MD is not active, because nothing would render a
 * translated Markdown text, and so it is with a version of Githuber MD that
 * SiteChorus does not know.
 */
final class FormatDetector {

	/**
	 * Tells whether Githuber MD is active.
	 *
	 * @var Closure():bool
	 */
	private Closure $githuber_active;

	/**
	 * Create the detector.
	 *
	 * @param Closure|null $githuber_active Tells whether Githuber MD is active; defaults to looking for its classes.
	 */
	public function __construct( ?Closure $githuber_active = null ) {
		$this->githuber_active = $githuber_active ?? GithuberMarkdown::is_active( ... );
	}

	/**
	 * The format a post's markers point to: the one its page is edited in.
	 * A page that was written in Markdown once and then built with
	 * LiveCanvas or in the block editor keeps Githuber MD's flag and its old
	 * Markdown. Translating that, or saving it, would bring back a page from
	 * long ago.
	 *
	 * @param bool   $markdown   Whether the post carries Githuber MD's Markdown flag.
	 * @param bool   $livecanvas Whether the post carries LiveCanvas's page marker.
	 * @param string $content    The post content.
	 * @return ContentFormat
	 */
	public static function from_markers( bool $markdown, bool $livecanvas, string $content ): ContentFormat {
		if ( $livecanvas ) {
			return ContentFormat::LiveCanvas;
		}

		if ( str_contains( $content, '<!-- wp:' ) ) {
			return ContentFormat::Blocks;
		}

		return $markdown ? ContentFormat::Markdown : ContentFormat::Html;
	}

	/**
	 * The format of a post.
	 *
	 * @param WP_Post $post Post.
	 * @return ContentFormat
	 * @throws ServiceError `sitechorus_format_unavailable` for a Markdown post while Githuber MD is not active.
	 */
	public function detect( WP_Post $post ): ContentFormat {
		$format = $this->declared( $post );

		if ( ContentFormat::Markdown === $format && ! ( $this->githuber_active )() ) {
			$version = GithuberMarkdown::version();
			$refusal = ServiceError::refused(
				'sitechorus_format_unavailable',
				'' === $version
					/* translators: %d: Post ID. */
					? sprintf( __( 'Post %d is written in Markdown, but Githuber MD is not active, so nothing would show a translated text. Activate Githuber MD, then try again.', 'sitechorus' ), $post->ID )
					/* translators: 1: Post ID, 2: version number of Githuber MD. */
					: sprintf( __( 'Post %1$d is written in Markdown, but SiteChorus cannot save Markdown with version %2$s of Githuber MD yet. Update SiteChorus, then try again.', 'sitechorus' ), $post->ID, $version ),
				array(
					'format'    => ContentFormat::Markdown->value,
					'post'      => $post->ID,
					'next_step' => array( 'text' => '' === $version ? __( 'Activate Githuber MD, then try again.', 'sitechorus' ) : __( 'Update SiteChorus, then try again.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		return $format;
	}

	/**
	 * The format a post declares, by its markers and the filter, whether or
	 * not the plugin behind it is active.
	 *
	 * @param WP_Post $post Post.
	 * @return ContentFormat
	 */
	public function declared( WP_Post $post ): ContentFormat {
		$detected = self::from_markers(
			// Someone who moves a post, or all of its type, to the rich editor edits its HTML from then on; its Markdown stays behind, often for good.
			self::flag( get_post_meta( $post->ID, ContentFormat::MARKDOWN_META, true ) )
				&& 'no' !== get_post_meta( $post->ID, ContentFormat::MARKDOWN_EDITOR_META, true )
				&& ( ! GithuberMarkdown::is_active() || GithuberMarkdown::edits( $post->post_type ) )
				&& ( '' !== (string) $post->post_content_filtered || ! self::is_html( (string) $post->post_content ) ),
			self::flag( get_post_meta( $post->ID, ContentFormat::LIVECANVAS_META, true ) ),
			(string) $post->post_content
		);

		if ( ContentFormat::Blocks === $detected && ! has_blocks( $post->post_content ) ) {
			$detected = ContentFormat::Html;
		}

		if ( ContentFormat::Html === $detected && '' === trim( (string) $post->post_content ) && in_array( $post->post_type, TranslatableTypes::SITE_BUILDING_POST_TYPES, true ) ) {
			$detected = ContentFormat::Blocks;
		}

		/**
		 * Filters the content format SiteChorus reads and writes a post in.
		 *
		 * @param string  $format `blocks`, `markdown`, `livecanvas` or `html`.
		 * @param WP_Post $post   The post.
		 */
		$filtered = apply_filters( 'sitechorus_content_format', $detected->value, $post );

		return is_string( $filtered ) ? ( ContentFormat::tryFrom( $filtered ) ?? $detected ) : $detected;
	}

	/**
	 * Whether a content without a Markdown of its own is finished HTML, such
	 * as a tool writes it to a post with the flag, and not Markdown: every
	 * block of it outside code begins with a tag. Githuber MD would take the
	 * paragraphs after a heading or code for a part of it.
	 *
	 * @param string $content The post content.
	 * @return bool
	 */
	private static function is_html( string $content ): bool {
		$text = trim( preg_replace( '~<pre\b.*?</pre>~is', '<pre></pre>', $content ) ?? $content );

		return 1 === preg_match( '~^<(?:[a-z][a-z0-9-]*(?=[\s/>])|!--)~i', $text ) && 1 !== preg_match( '~\n[ \t\r]*\n[ \t]*[^<\s]~', $text );
	}

	/**
	 * Whether a stored marker value is set.
	 *
	 * @param mixed $value Meta value.
	 * @return bool
	 */
	private static function flag( mixed $value ): bool {
		return ! in_array( $value, array( '', '0', 0, false, null, 'no' ), true );
	}
}
