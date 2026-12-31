<?php
/**
 * A fingerprint of what a translation source is given besides the parts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationNotes;
use WP_Post;
use WP_Term;

/**
 * The SHA-256 of the instructions a batch gives its source besides the
 * parts: the translator lines of the target language's notes
 * (`notes.lines`) and the glossary entries for the language pair, as the
 * batch documents carry them (`SegmentBatch::document()`,
 * `Media\MediaParts::batch()` and `Strings\StringParts::batch()`).
 *
 * Every text a source sends back is stored with the fingerprint of the
 * batch it was made from, never with one computed when it arrives, and a
 * later run reuses it only while the source would get the same
 * instructions for that item today (`Jobs\ItemPlanner::reusable()`). The
 * same notes and glossary always give the same fingerprint, whether it is
 * read from a batch or computed from the settings.
 */
final class InstructionsFingerprint {

	/**
	 * The fingerprint of a batch document.
	 *
	 * @param array<mixed> $document A batch document with `notes` and `glossary`.
	 * @return string
	 */
	public static function of_document( array $document ): string {
		$notes    = is_array( $document['notes'] ?? null ) ? $document['notes'] : array();
		$glossary = is_array( $document['glossary'] ?? null ) ? $document['glossary'] : array();

		return self::of( TranslationNotes::of_batch( $notes ), $glossary );
	}

	/**
	 * The fingerprint of translator lines and glossary entries.
	 *
	 * @param array<mixed> $lines    Translator lines.
	 * @param array<mixed> $glossary Glossary entries (`source`, `target`, `note`).
	 * @return string
	 */
	public static function of( array $lines, array $glossary ): string {
		$entries = array();

		foreach ( $glossary as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$entries[] = array(
				is_string( $entry['source'] ?? null ) ? $entry['source'] : '',
				is_string( $entry['target'] ?? null ) ? $entry['target'] : '',
				is_string( $entry['note'] ?? null ) ? $entry['note'] : '',
			);
		}

		$kept = array_values( array_filter( $lines, static fn ( mixed $line ): bool => is_string( $line ) && '' !== $line ) );

		return hash( 'sha256', (string) wp_json_encode( array( $kept, $entries ) ) );
	}

	/**
	 * The fingerprint a batch from a source edition into a target edition
	 * gets with these settings.
	 *
	 * @param Settings $settings Settings with the notes and the glossary.
	 * @param Edition  $source   Edition translated from.
	 * @param Edition  $target   Edition translated into.
	 * @param string   $main     Main edition ID.
	 * @return string
	 */
	public static function today( Settings $settings, Edition $source, Edition $target, string $main ): string {
		return self::of(
			TranslationNotes::lines( $settings->translation_note( $target->id ), $target ),
			SegmentBatch::glossary( $settings, $source->id, $target->id, $main )
		);
	}

	/**
	 * The fingerprint the source would get today for an object translated
	 * into an edition: a post or a term from its own edition, an image's or
	 * a theme or plugin text's from the main language. Empty when the
	 * object or the edition is gone.
	 *
	 * @param string $kind    `post`, `term`, `media` or `string`.
	 * @param int    $id      Object ID.
	 * @param string $edition Target edition ID.
	 * @return string
	 */
	public static function for_object( string $kind, int $id, string $edition ): string {
		$registry = new EditionRegistry();
		$target   = $registry->find( $edition );

		if ( null === $target ) {
			return '';
		}

		$main   = $registry->main();
		$source = $main;

		if ( ObjectRef::POST === $kind ) {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post ) {
				return '';
			}

			$source = $registry->find( (string) ( new ObjectEditions( null, null, $registry ) )->of_post( $post ) ) ?? $main;
		} elseif ( ObjectRef::TERM === $kind ) {
			$term = get_term( $id );

			if ( ! $term instanceof WP_Term ) {
				return '';
			}

			$source = $registry->find( (string) ( new ObjectEditions( null, null, $registry ) )->of_term( $term ) ) ?? $main;
		}

		return self::today( ( new SettingsStore() )->get(), $source, $target, $main->id );
	}
}
