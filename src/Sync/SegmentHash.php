<?php
/**
 * Hashes of segments.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use Normalizer;

/**
 * A segment's hash covers its normalised text (Unicode NFC, whitespace runs
 * collapsed) and the markup each placeholder stands for. A changed link
 * target or protected shortcode therefore changes the hash; a whitespace-only
 * edit does not.
 */
final class SegmentHash {

	/**
	 * The hash of a text and its placeholders' markup.
	 *
	 * @param string            $text    Text with placeholders.
	 * @param array<int,string> $markup  Markup by placeholder number.
	 * @return string `sha256:` followed by 64 hex digits.
	 */
	public static function of( string $text, array $markup = array() ): string {
		ksort( $markup );

		$payload = self::normalise( $text );

		foreach ( $markup as $number => $value ) {
			$payload .= "\0" . $number . '=' . self::normalise( $value );
		}

		return 'sha256:' . hash( 'sha256', $payload );
	}

	/**
	 * Text in normal form: NFC, whitespace runs collapsed to one space, trimmed.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normalise( string $text ): string {
		if ( class_exists( Normalizer::class ) ) {
			$normal = Normalizer::normalize( $text, Normalizer::FORM_C );
			$text   = is_string( $normal ) ? $normal : $text;
		}

		$collapsed = preg_replace( '/\s+/u', ' ', $text );

		return trim( is_string( $collapsed ) ? $collapsed : $text );
	}
}
