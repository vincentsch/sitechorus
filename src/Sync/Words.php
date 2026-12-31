<?php
/**
 * Counts words in part texts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Words in the text of a part, without its placeholders: runs of letters
 * and digits, with apostrophes, hyphens and underscores inside a word.
 */
final class Words {

	/**
	 * Words in a part's text.
	 *
	 * @param string $text Text with placeholders.
	 * @return int
	 */
	public static function in( string $text ): int {
		$plain = (string) preg_replace( '#</?[1-9][0-9]{0,3}/?>#', ' ', $text );
		$count = preg_match_all( "/[\\p{L}\\p{N}][\\p{L}\\p{N}\\p{M}'’_-]*/u", $plain );

		return false === $count ? 0 : $count;
	}

	/**
	 * Words in every part of a post.
	 *
	 * @param SegmentedPost $post Segmented post.
	 * @return int
	 */
	public static function in_post( SegmentedPost $post ): int {
		$words = 0;

		foreach ( $post->segments() as $segment ) {
			if ( Segment::KIND_SLUG !== $segment->kind ) {
				$words += self::in( $segment->text );
			}
		}

		return $words;
	}
}
