<?php
/**
 * Fingerprints of a source and a translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Short hashes that change whenever a post changes in a way that matters:
 *
 * - the source fingerprint covers its format, every part's key and hash and
 *   the markup around the parts, so it changes when any part changes,
 *   moves, appears or goes, and when a code block, an image or a heading's
 *   level does;
 * - the translation fingerprint covers its format, the stored values of
 *   every segmented field (so also content without parts, such as an image
 *   a person added) and its locks.
 */
final class Fingerprint {

	/**
	 * The fingerprint of a source.
	 *
	 * @param SegmentedPost $source Segmented source.
	 * @return string
	 */
	public static function source( SegmentedPost $source ): string {
		$payload = $source->format->value;

		foreach ( $source->segments() as $segment ) {
			if ( Segment::KIND_SLUG !== $segment->kind ) {
				$payload .= "\n" . $segment->key . ' ' . $segment->hash;
			}
		}

		$around = trim( (string) preg_replace( '~\s+~', ' ', $source->content()->without_texts() ) );

		return 'sha256:' . hash( 'sha256', '' === $around ? $payload : $payload . "\n" . hash( 'sha256', $around ) );
	}

	/**
	 * The fingerprint of a translation.
	 *
	 * @param SegmentedPost    $target Segmented translation.
	 * @param array<int,mixed> $locks  Its locks by entry ID.
	 * @return string
	 */
	public static function target( SegmentedPost $target, array $locks ): string {
		$payload = $target->format->value;

		foreach ( $target->fields() as $field => $content ) {
			if ( 'slug' !== $field ) {
				$payload .= "\0" . $field . "\0" . $content->content;
			}
		}

		ksort( $locks );
		$kinds = array();

		foreach ( $locks as $id => $lock ) {
			$kinds[] = $id . ':' . ( is_array( $lock ) ? (string) ( $lock['kind'] ?? '' ) : '' );
		}

		return 'sha256:' . hash( 'sha256', $payload . "\0" . implode( ',', $kinds ) );
	}
}
