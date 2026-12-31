<?php
/**
 * WordPress's tag processor, with where each token stands in the text.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use UnexpectedValueException;
use WP_HTML_Tag_Processor;

/**
 * Reads a text as a browser's tokenizer does (`WP_HTML_Tag_Processor`) and
 * also says where the current token starts and how long it is, so a tag is
 * always read whole, `>` inside a quoted attribute value included. A
 * `script`, `style`, `textarea` or other element whose content is no markup
 * is one token from its start tag to its end tag.
 */
final class MarkupReader extends WP_HTML_Tag_Processor {

	/**
	 * Where the current token starts and how many bytes it has.
	 *
	 * @return array{0:int,1:int}
	 * @throws UnexpectedValueException When the processor stands on no token.
	 */
	public function span(): array {
		if ( ! $this->set_bookmark( 'sitechorus-span' ) ) {
			throw new UnexpectedValueException( 'The markup reader stands on no token.' );
		}

		$span = $this->bookmarks['sitechorus-span'];

		return array( (int) $span->start, (int) $span->length );
	}
}
