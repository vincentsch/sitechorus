<?php
/**
 * Where a switcher entry for one edition leads.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Editions\Edition;

/**
 * One edition's entry in a switcher: the current page, its version, an
 * equivalent page, that edition's home, or a disabled entry without a link.
 * `hidden` marks an edition only people who can translate see. `title` is
 * the title of the version the entry links to, filled only for switchers
 * that name entries by it (`names: title`); null shows the language's
 * name. Immutable.
 */
final class Target {

	public const CURRENT    = 'current';
	public const VERSION    = 'version';
	public const EQUIVALENT = 'equivalent';
	public const HOME       = 'home';
	public const DISABLED   = 'disabled';

	/**
	 * Create a target.
	 *
	 * @param Edition     $edition Edition.
	 * @param string      $kind    One of the constants.
	 * @param string|null $url     Address; null for a disabled entry.
	 * @param bool        $hidden  Whether the edition is hidden from visitors.
	 * @param string|null $title   Title of the version it links to, for `names: title`.
	 */
	public function __construct(
		public readonly Edition $edition,
		public readonly string $kind,
		public readonly ?string $url,
		public readonly bool $hidden = false,
		public readonly ?string $title = null
	) {
	}

	/**
	 * Whether this is the page's own edition.
	 *
	 * @return bool
	 */
	public function is_current(): bool {
		return self::CURRENT === $this->kind;
	}

	/**
	 * Whether the entry links somewhere (the current language and disabled entries do not).
	 *
	 * @return bool
	 */
	public function is_link(): bool {
		return null !== $this->url && ! $this->is_current();
	}
}
