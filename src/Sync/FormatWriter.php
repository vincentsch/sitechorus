<?php
/**
 * Saves rebuilt texts in a post's format.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\LinkIndex;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Support\ServiceError;
use WP_Error;
use WP_Post;

/**
 * Saves a rebuilt post so it stays in its format and editable in the same
 * tool:
 *
 * - blocks and classic HTML: a normal `wp_update_post()`;
 * - LiveCanvas: the same, with LiveCanvas's page marker carried over;
 * - Markdown: the Markdown in `post_content_filtered` and the HTML Githuber
 *   MD makes of it in `post_content` (`GithuberMarkdown`). A post that gets a
 *   text in another format loses the Markdown it had before, and opens in
 *   WordPress's own editor: Githuber MD's would open the old Markdown, or
 *   take the page for Markdown, and save it over the page.
 *
 * Every save gets the HTML filtering WordPress gives the person it is for
 * (`Security\HtmlFiltering`), whatever request runs it: trusted callers and
 * people who may post unfiltered HTML save content exactly, everyone else
 * gets WordPress's usual filtering, as when they save in the editor. A save
 * never changes the post's date, also not for a draft without a fixed date,
 * which WordPress would otherwise move to today.
 */
final class FormatWriter {

	/**
	 * Save fields of a post. The format's text of record is passed under its
	 * field name (`post_content`, or `post_content_filtered` for Markdown).
	 *
	 * @param Actor                $actor   Who the save is for; their rights decide the HTML filtering.
	 * @param int                  $post_id Post ID.
	 * @param ContentFormat        $format  The post's format.
	 * @param array<string,string> $fields  Post fields to change: `post_title`, `post_name`, `post_excerpt`, `post_status`, `post_password`, the text field, and `post_content_filtered` to clear for a post that is no longer Markdown.
	 * @param array<string,string> $meta    Custom fields to change.
	 * @param array<string,string> $seo     SEO plugin fields to change, by name (`title`, `description`, …); an empty text clears one.
	 * @throws ServiceError `sitechorus_save_failed` when WordPress refuses the post.
	 */
	public function save( Actor $actor, int $post_id, ContentFormat $format, array $fields, array $meta = array(), array $seo = array() ): void {
		$data = array( 'ID' => $post_id );

		if ( isset( $fields['post_title'] ) ) {
			$data['post_title'] = $fields['post_title'];
		}

		if ( isset( $fields['post_name'] ) ) {
			$data['post_name'] = $fields['post_name'];
		}

		if ( isset( $fields['post_excerpt'] ) ) {
			$data['post_excerpt'] = $fields['post_excerpt'];
		}

		if ( isset( $fields['post_status'] ) ) {
			$data['post_status'] = $fields['post_status'];
		}

		if ( isset( $fields['post_password'] ) ) {
			// Given with the status that makes the translation of a protected original public (`InheritedStatus::password_for()`).
			$data['post_password'] = $fields['post_password'];
		}

		$text     = $fields[ $format->text_field() ] ?? null;
		$markdown = null !== $text && ContentFormat::Markdown === $format;
		$stale    = null !== $text && ! $markdown && '' !== get_post_meta( $post_id, ContentFormat::MARKDOWN_META, true );

		if ( $markdown ) {
			$data = GithuberMarkdown::fields( $post_id, $text, $actor ) + $data;
		} elseif ( null !== $text ) {
			$data['post_content'] = $text;
		}

		if ( $stale ) {
			$data['post_content_filtered'] = '';
		} elseif ( ContentFormat::Markdown !== $format && isset( $fields['post_content_filtered'] ) ) {
			// The Markdown a converted post leaves behind.
			$data['post_content_filtered'] = $fields['post_content_filtered'];
		}

		if ( count( $data ) > 1 ) {
			// The template is never changed here; leaving it out of the save keeps WordPress from refusing a template the active theme does not offer (such as a page builder's).
			$data['page_template'] = '';
			$current               = get_post( $post_id );

			if ( $current instanceof WP_Post && '0000-00-00 00:00:00' === $current->post_date_gmt ) {
				// WordPress gives a draft without a fixed date today's date on every save; a translation keeps its original's.
				$data['post_date'] = $current->post_date;
				$data['edit_date'] = true;
			}

			// The HTML filtering WordPress gives the person the save is for, whoever runs this request.
			$result = HtmlFiltering::write(
				$actor,
				static fn (): int|WP_Error => GithuberMarkdown::without( static fn (): int|WP_Error => wp_update_post( wp_slash( $data ), true ) ),
				$format->markdown_filter( $data['post_content_filtered'] ?? (string) $current?->post_content_filtered )
			);

			if ( $result instanceof WP_Error ) {
				$refusal = ServiceError::refused(
					'sitechorus_save_failed',
					/* translators: %d: Post ID. */
					sprintf( __( 'WordPress could not save post %d. Nothing was changed.', 'sitechorus' ), $post_id ),
					array( 'reason' => $result->get_error_code() )
				);
				throw $refusal;
			}

			if ( $markdown ) {
				GithuberMarkdown::mark( $post_id );
			} elseif ( $stale ) {
				delete_post_meta( $post_id, ContentFormat::MARKDOWN_META );
			}

			if ( ContentFormat::Markdown !== $format ) {
				GithuberMarkdown::stay_out_of( $post_id );
			}
		}//end if

		if ( array() !== $meta ) {
			// WordPress filters some fields by the person's rights too, such as the block editor's footnotes.
			HtmlFiltering::write(
				$actor,
				static function () use ( $post_id, $meta ): void {
					foreach ( $meta as $key => $value ) {
						update_post_meta( $post_id, $key, wp_slash( $value ) );
					}
				}
			);

			// Fields written on their own save no post; their addresses are listed here.
			( new LinkIndex() )->refresh_post( $post_id );
		}

		if ( array() !== $seo ) {
			// The SEO plugin stores its fields itself and clears its caches for the post.
			SeoPlugins::active()?->write_post( $post_id, $seo );
		}
	}

	/**
	 * Copy the format's markers from one post to another, so a translation
	 * opens in the same editor as its source.
	 *
	 * @param int           $source_id Source post ID.
	 * @param int           $target_id Target post ID.
	 * @param ContentFormat $format    Format.
	 */
	public function carry_markers( int $source_id, int $target_id, ContentFormat $format ): void {
		foreach ( $format->carried_meta() as $key ) {
			$value = get_post_meta( $source_id, $key, true );

			if ( '' === $value || false === $value ) {
				delete_post_meta( $target_id, $key );
				continue;
			}

			update_post_meta( $target_id, $key, wp_slash( $value ) );
		}
	}

	/**
	 * Make a translation a page of the format its original was converted to,
	 * before its content is saved: the markers of the old format go and those
	 * of the new one come, as the original has them.
	 *
	 * @param int           $source_id Source post ID.
	 * @param int           $target_id Target post ID.
	 * @param ContentFormat $from      Format of the translation so far.
	 * @param ContentFormat $to        Format of the original.
	 */
	public function convert( int $source_id, int $target_id, ContentFormat $from, ContentFormat $to ): void {
		$this->carry_markers( $source_id, $target_id, $from );
		$this->carry_markers( $source_id, $target_id, $to );
	}
}
