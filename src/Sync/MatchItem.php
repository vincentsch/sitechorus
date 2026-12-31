<?php
/**
 * One part as the matcher sees it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What the matcher compares: an identifier, the part's hash, its text, its
 * kind and the field it belongs to. Content parts are aligned as a
 * sequence; parts of other fields (title, excerpt, custom fields) are
 * matched by key.
 */
final class MatchItem {

	/**
	 * Create an item.
	 *
	 * @param string $key   Key of the part in its own snapshot.
	 * @param string $hash  Hash that identifies equal parts.
	 * @param string $text  Text with placeholders.
	 * @param string $kind  Segment kind.
	 * @param string $field `content`, or the field the part belongs to.
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $hash,
		public readonly string $text,
		public readonly string $kind,
		public readonly string $field = 'content'
	) {
	}

	/**
	 * An item for a segment.
	 *
	 * @param Segment $segment Segment.
	 * @return self
	 */
	public static function of( Segment $segment ): self {
		return new self( $segment->key, $segment->hash, $segment->text, $segment->kind, $segment->field );
	}

	/**
	 * An item for a segment that is identified by its text only, without the
	 * markup of its placeholders.
	 *
	 * @param Segment $segment Segment.
	 * @return self
	 */
	public static function by_text( Segment $segment ): self {
		return new self( $segment->key, self::text_hash( $segment->text ), $segment->text, $segment->kind, $segment->field );
	}

	/**
	 * A hash over a text alone, with placeholders numbered in the order they
	 * appear, so a saved text matches the text that was written.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function text_hash( string $text ): string {
		$number = 0;
		$seen   = array();
		$plain  = (string) preg_replace_callback(
			'#<(/?)([1-9][0-9]{0,3})(/?)>#',
			static function ( array $marker ) use ( &$number, &$seen ): string {
				if ( ! isset( $seen[ $marker[2] ] ) ) {
					$seen[ $marker[2] ] = ++$number;
				}

				return '<' . $marker[1] . $seen[ $marker[2] ] . $marker[3] . '>';
			},
			$text
		);

		return 'text:' . SegmentHash::of( $plain );
	}

	/**
	 * Whether the item is a content part.
	 *
	 * @return bool
	 */
	public function in_content(): bool {
		return 'content' === $this->field;
	}
}
