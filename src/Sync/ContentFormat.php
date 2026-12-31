<?php
/**
 * The formats SiteChorus segments.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use WP_Post;

/**
 * A post's content format: which field holds the text of record, which
 * markers identify it and travel to its translations, and how a rebuilt text
 * is saved (see `FormatWriter`).
 *
 * | Format       | Text of record                 | Carried to translations          |
 * | ------------ | ------------------------------ | -------------------------------- |
 * | `blocks`     | `post_content`                 | nothing                          |
 * | `markdown`   | `post_content_filtered`        | Githuber MD's Markdown flags     |
 * | `livecanvas` | `post_content`                 | LiveCanvas's page marker         |
 * | `html`       | `post_content`                 | nothing                          |
 *
 * Githuber MD's flag stays on a page that is edited in another way by now,
 * with its old Markdown. So a page of LiveCanvas, one with blocks, one moved
 * to the rich editor and one of a type that Githuber MD no longer edits are
 * read by their content.
 */
enum ContentFormat: string {

	case Blocks     = 'blocks';
	case Markdown   = 'markdown';
	case LiveCanvas = 'livecanvas';
	case Html       = 'html';

	/**
	 * Githuber MD's per-post flag: the post is written in Markdown.
	 */
	public const MARKDOWN_META = '_is_githuber_markdown';

	/**
	 * Githuber MD's per-post editor choice: "yes" opens the Markdown editor,
	 * "no" WordPress's own.
	 */
	public const MARKDOWN_EDITOR_META = '_is_githuber_markdown_enabled';

	/**
	 * LiveCanvas's page marker: the page is edited with LiveCanvas.
	 */
	public const LIVECANVAS_META = '_lc_livecanvas_enabled';

	/**
	 * The post field that holds the text of record.
	 *
	 * @return string
	 */
	public function text_field(): string {
		return self::Markdown === $this ? 'post_content_filtered' : 'post_content';
	}

	/**
	 * WordPress's filter that the Markdown of a post goes through when it is
	 * saved, by the field it is in (`text_of()`).
	 *
	 * @param string $filtered The post's `post_content_filtered`.
	 * @return string Empty for the other formats.
	 */
	public function markdown_filter( string $filtered ): string {
		return match ( true ) {
			self::Markdown !== $this => '',
			'' === $filtered => 'content_save_pre',
			default => 'content_filtered_save_pre',
		};
	}

	/**
	 * The post meta that marks the format and is carried to translations.
	 *
	 * @return list<string>
	 */
	public function carried_meta(): array {
		return match ( $this ) {
			self::Markdown => array( self::MARKDOWN_META, self::MARKDOWN_EDITOR_META ),
			self::LiveCanvas => array( self::LIVECANVAS_META ),
			default => array(),
		};
	}

	/**
	 * Whether a page in this format can hold what one in another format
	 * holds and more. A translation follows its original into such a format
	 * when the original was converted, from classic text or Markdown to
	 * blocks or from any of them to LiveCanvas. A translation in a richer
	 * format than its original was built that way by someone and keeps it.
	 *
	 * @param ContentFormat $other The other format.
	 * @return bool
	 */
	public function is_richer_than( ContentFormat $other ): bool {
		$rank = static fn ( ContentFormat $format ): int => match ( $format ) {
			self::LiveCanvas => 2,
			self::Blocks => 1,
			default => 0,
		};

		return $rank( $this ) > $rank( $other );
	}

	/**
	 * The text of record of a post in this format. Githuber MD keeps the
	 * Markdown in `post_content_filtered`; when that is empty, its editor
	 * opens `post_content` as the Markdown, and so does SiteChorus.
	 *
	 * WordPress writes `&gt;` for the `>` in front of a quote when it saves
	 * for someone who may not publish any HTML. Githuber MD reads one at the
	 * start of a line as the `>` it was, and so does SiteChorus.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public function text_of( WP_Post $post ): string {
		if ( self::Markdown === $this && '' !== (string) $post->post_content_filtered ) {
			return (string) preg_replace( '/^&gt;/m', '>', (string) $post->post_content_filtered );
		}

		return (string) $post->post_content;
	}
}
