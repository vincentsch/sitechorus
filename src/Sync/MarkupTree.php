<?php
/**
 * WordPress's HTML processor, with where each token stands in the text.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

/**
 * Reads a text as a browser builds its page from it (`WP_HTML_Processor`):
 * which elements are open, and in which namespace each tag stands, so
 * `<svg><style>` holds markup and `<style>` holds none. It also says where
 * the current token starts in the text.
 */
final class MarkupTree extends WP_HTML_Processor {

	/**
	 * Where the current token starts and how many bytes it has; for an
	 * element the processor adds itself, the token it reads at that point.
	 * Null when that cannot be told.
	 *
	 * @return array{0:int,1:int}|null
	 */
	public function span(): ?array {
		if ( ! isset( $this->bookmarks['sitechorus-span'] ) && count( $this->bookmarks ) >= self::MAX_BOOKMARKS ) {
			return null;
		}

		// The tag processor's own bookmark: the HTML processor's refuses an element it adds itself.
		if ( ! WP_HTML_Tag_Processor::set_bookmark( 'sitechorus-span' ) ) {
			return null;
		}

		$span = $this->bookmarks['sitechorus-span'];

		return array( (int) $span->start, (int) $span->length );
	}
}
