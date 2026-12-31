<?php
/**
 * A post whose terms are being offered or saved.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

/**
 * What `PostTerms` needs to know about the post it was entered for.
 * Immutable.
 */
final class EnteredPost {

	/**
	 * Create the entry.
	 *
	 * @param int         $id         Post ID, 0 for a post that is about to be made.
	 * @param string[]    $taxonomies The taxonomies whose terms are meant.
	 * @param string|null $edition    The language of its terms, null when only the terms it has matter.
	 * @phpstan-param list<string> $taxonomies
	 */
	public function __construct(
		public readonly int $id,
		public readonly array $taxonomies,
		public readonly ?string $edition
	) {
	}
}
