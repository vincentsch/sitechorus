<?php
/**
 * Whether a page may be indexed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

/**
 * The robots answer for a page or object: indexable, or not with a reason
 * code. Immutable.
 */
final class IndexabilityVerdict {

	/**
	 * WordPress's "Discourage search engines" setting is on.
	 */
	public const BLOG_NOT_PUBLIC = 'blog_not_public';

	/**
	 * The object is not published or not public.
	 */
	public const NOT_PUBLISHED = 'not_published';

	/**
	 * The page belongs to a hidden edition.
	 */
	public const HIDDEN_EDITION = 'hidden_edition';

	/**
	 * Another edition's front page or posts page shown in place of a missing one.
	 */
	public const STAND_IN = 'stand_in';

	/**
	 * An archive that lists nothing of its own edition, on any of its pages.
	 */
	public const NO_OWN_CONTENT = 'no_own_content';

	/**
	 * Search results, which WordPress itself keeps out of search engines.
	 */
	public const SEARCH = 'search';

	/**
	 * The page asks visitors for a password, so search engines can read
	 * nothing of it.
	 */
	public const PASSWORD_PROTECTED = 'password_protected';

	/**
	 * The active SEO plugin keeps the page out of search engines.
	 */
	public const SEO_PLUGIN = 'seo_plugin';

	/**
	 * Content that is not translated, shown in another language than the
	 * main one: search engines list it once, at its address there, which
	 * the page names as its canonical address (`SharedContent`).
	 */
	public const SHARED_CONTENT = 'shared_content';

	/**
	 * Every reason code.
	 */
	public const REASONS = array( self::BLOG_NOT_PUBLIC, self::NOT_PUBLISHED, self::HIDDEN_EDITION, self::STAND_IN, self::NO_OWN_CONTENT, self::SEARCH, self::PASSWORD_PROTECTED, self::SEO_PLUGIN, self::SHARED_CONTENT );

	/**
	 * Reasons for which SiteChorus itself asks search engines not to index
	 * the page (`noindex, follow`). The others come from WordPress or the
	 * SEO plugin, or concern pages visitors cannot open. A page with a
	 * password keeps the head WordPress gives it: no `noindex`, and its
	 * canonical address. Content that is not translated has a canonical
	 * address in the main language and no `noindex`: the two contradict
	 * each other.
	 */
	public const ROBOTS_REASONS = array( self::STAND_IN, self::NO_OWN_CONTENT, self::HIDDEN_EDITION );

	/**
	 * Create a verdict.
	 *
	 * @param bool        $indexable Whether the page may be indexed.
	 * @param string|null $reason    Reason code when it may not.
	 */
	private function __construct( public readonly bool $indexable, public readonly ?string $reason ) {
	}

	/**
	 * The page may be indexed.
	 *
	 * @return self
	 */
	public static function indexable(): self {
		return new self( true, null );
	}

	/**
	 * The page may not be indexed.
	 *
	 * @param string $reason Reason code.
	 * @return self
	 */
	public static function excluded( string $reason ): self {
		return new self( false, $reason );
	}

	/**
	 * Whether SiteChorus asks search engines not to index the page.
	 *
	 * @return bool
	 */
	public function asks_noindex(): bool {
		return in_array( $this->reason, self::ROBOTS_REASONS, true );
	}

	/**
	 * Whether the page's head names a canonical address: every page that
	 * may be indexed, a page with a password, as WordPress does, and content
	 * that is not translated, whose canonical address is in the main language.
	 *
	 * @return bool
	 */
	public function keeps_canonical(): bool {
		return $this->indexable || self::PASSWORD_PROTECTED === $this->reason || self::SHARED_CONTENT === $this->reason;
	}
}
