<?php
/**
 * A numbered placeholder inside a segment's text.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Markup a segment's text stands in for: a pair (`<1>…</1>`) for inline
 * markup around text, or a single self-closing marker (`<2/>`) for protected
 * content. Ranges are byte offsets in the original content.
 */
final class Placeholder {

	/** A link (`<a>`). */
	public const KIND_LINK = 'link';

	/** Inline formatting, such as bold or italic. */
	public const KIND_FORMATTING = 'formatting';

	/** A line break (`<br>`). */
	public const KIND_LINE_BREAK = 'line_break';

	/** Content that stays as it is, such as an inline image or a shortcode. */
	public const KIND_CONTENT = 'content';

	/**
	 * Create a placeholder.
	 *
	 * @param int         $number      Number shown in the text, from 1.
	 * @param bool        $paired      Whether it has an opening and a closing marker.
	 * @param int         $open_start  Start of the (opening) markup.
	 * @param int         $open_end    End of the (opening) markup.
	 * @param int         $close_start Start of the closing markup; -1 when not paired.
	 * @param int         $close_end   End of the closing markup; -1 when not paired.
	 * @param string      $markup      The markup as hashed: translatable values inside it masked.
	 * @param string|null $close_text  Closing markup written instead of the original's when the text changes, or null.
	 */
	public function __construct(
		public readonly int $number,
		public readonly bool $paired,
		public readonly int $open_start,
		public readonly int $open_end,
		public readonly int $close_start = -1,
		public readonly int $close_end = -1,
		public readonly string $markup = '',
		public readonly ?string $close_text = null
	) {
	}

	/**
	 * The markers as they appear in the text.
	 *
	 * @return list<string>
	 */
	public function markers(): array {
		return $this->paired
			? array( '<' . $this->number . '>', '</' . $this->number . '>' )
			: array( '<' . $this->number . '/>' );
	}

	/**
	 * What the placeholder stands for, so the results of a run can name
	 * what a translation lost: a link, formatting around text, a line
	 * break, or content that stays as it is (a single marker for code, an
	 * image, a shortcode or an address, which is kept whole).
	 *
	 * @return string One of the `KIND_` constants.
	 */
	public function kind(): string {
		return match ( true ) {
			1 === preg_match( '#^<a[\s>]#i', $this->markup ) => self::KIND_LINK,
			1 === preg_match( '#^<br[\s/>]#i', $this->markup ) => self::KIND_LINE_BREAK,
			$this->paired => self::KIND_FORMATTING,
			default => self::KIND_CONTENT,
		};
	}
}
