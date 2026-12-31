<?php
/**
 * A page's version in one edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;

/**
 * One edition's version of a page: its address, its edition and whether
 * search engines may index it. `current` marks the page itself, and
 * `viewable` is false for a post a visitor cannot open (not published), so
 * the switcher never links to a draft. `object_ref` is the version's post or
 * term (a static front page and a posts page are their pages); it is null
 * for a home that lists posts, for archives without an object of their own
 * and for another edition's page standing in. `market_page` marks a post or
 * term archive of another language that a market language shows as its own
 * at its address: a market page or a market term archive, including a front
 * page or posts page shown that way. Immutable.
 */
final class Alternate {

	/**
	 * Create an alternate.
	 *
	 * @param Edition             $edition Edition of the version.
	 * @param string              $url     Address of the version.
	 * @param IndexabilityVerdict $verdict Whether it may be indexed.
	 * @param bool                $current  Whether it is the page itself.
	 * @param bool                $viewable Whether a visitor can open it (false for a post that is not published).
	 * @param ObjectRef|null      $object_ref The version's post or term; null when it has none of its own.
	 * @param bool                $market_page Whether it is another language's post or term archive a market language shows.
	 */
	public function __construct(
		public readonly Edition $edition,
		public readonly string $url,
		public readonly IndexabilityVerdict $verdict,
		public readonly bool $current = false,
		public readonly bool $viewable = true,
		public readonly ?ObjectRef $object_ref = null,
		public readonly bool $market_page = false
	) {
	}

	/**
	 * Whether search engines may index the version.
	 *
	 * @return bool
	 */
	public function indexable(): bool {
		return $this->verdict->indexable;
	}

	/**
	 * Whether the version is in a hidden edition (shown only to people who may see it).
	 *
	 * @return bool
	 */
	public function hidden(): bool {
		return ! $this->edition->is_live();
	}

	/**
	 * The language tag search engines read (`hreflang`).
	 *
	 * @return string
	 */
	public function hreflang(): string {
		return $this->edition->language;
	}
}
