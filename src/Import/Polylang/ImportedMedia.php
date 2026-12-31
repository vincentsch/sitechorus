<?php
/**
 * The texts of media files Polylang translated.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use WP_Post;

/**
 * SiteChorus keeps one file per media item with texts per language
 * (`Media\MediaTexts`). For each media file Polylang translated, the four
 * texts of the translated file (alt text, caption, title, description)
 * become the original file's texts in that language, through
 * `MediaTextsService`. Texts already set in that language (a person's)
 * stay, and texts equal to the original's are not stored. The translated
 * files stay in the media library as they are.
 */
final class ImportedMedia {

	/**
	 * The texts that still need storing for an entry, by field.
	 *
	 * @param array{attachment:int,edition:string,source:int} $entry Media file, language and translated file.
	 * @return array<string,string>
	 */
	public static function changes( array $entry ): array {
		$original = get_post( $entry['attachment'] );
		$source   = get_post( $entry['source'] );

		if ( ! $original instanceof WP_Post || ! $source instanceof WP_Post ) {
			return array();
		}

		$stored  = MediaTextsService::stored( $original->ID );
		$own     = self::texts( $original );
		$changes = array();

		foreach ( self::texts( $source ) as $field => $text ) {
			if ( '' === trim( $text ) || $text === $own[ $field ] || null !== $stored->text( $entry['edition'], $field ) || mb_strlen( $text ) > MediaTexts::MAX_LENGTH ) {
				continue;
			}

			$changes[ $field ] = $text;
		}

		return $changes;
	}

	/**
	 * Store an entry's texts.
	 *
	 * @param Actor                                           $actor Who imports.
	 * @param array{attachment:int,edition:string,source:int} $entry Entry.
	 * @return bool Whether texts were stored.
	 */
	public static function apply( Actor $actor, array $entry ): bool {
		$changes = self::changes( $entry );

		if ( array() === $changes ) {
			return false;
		}

		$result = ( new MediaTextsService( null, null, ActivityLog::silent() ) )->update( $actor, $entry['attachment'], $entry['edition'], $changes );

		return true === $result['changed'];
	}

	/**
	 * The four texts of a media file.
	 *
	 * @param WP_Post $post Attachment.
	 * @return array<string,string>
	 */
	private static function texts( WP_Post $post ): array {
		$alt = get_post_meta( $post->ID, '_wp_attachment_image_alt', true );

		return array(
			MediaTexts::ALT         => is_string( $alt ) ? $alt : '',
			MediaTexts::CAPTION     => $post->post_excerpt,
			MediaTexts::TITLE       => $post->post_title,
			MediaTexts::DESCRIPTION => $post->post_content,
		);
	}
}
