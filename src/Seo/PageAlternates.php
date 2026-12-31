<?php
/**
 * What search engines learn about one front-end page.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use Closure;
use SiteChorus\Editions\Edition;

/**
 * A front-end page's request type and page number, its robots answer, its
 * own address and canonical address, its versions in every edition the
 * viewer may see and its equivalents (both loaded when first asked for).
 * The two questions stay apart: `verdict` says whether the page may be
 * indexed, `exclusion()` why it does not take part in hreflang.
 */
final class PageAlternates {

	/**
	 * Versions once loaded.
	 *
	 * @var list<Alternate>|null
	 */
	private ?array $versions = null;

	/**
	 * Equivalents once loaded.
	 *
	 * @var list<Alternate>|null
	 */
	private ?array $equivalents = null;

	/**
	 * Editions whose version of the page, an archive, lists nothing, once loaded.
	 *
	 * @var array<string,bool>|null
	 */
	private ?array $empty = null;

	/**
	 * Create the page's answers.
	 *
	 * @param string              $type      Request type (`RequestType`).
	 * @param int                 $page      Page number, 1 for the first.
	 * @param Edition             $edition   The page's edition.
	 * @param IndexabilityVerdict $verdict   Whether the page may be indexed.
	 * @param string|null         $address   The page's own address with its page number; null for pages without one.
	 * @param string|null         $x_default Edition `x-default` points into, null for none.
	 * @param Closure             $load      Loads the versions in every edition: `fn(): list<Alternate>`.
	 * @param Closure|null        $similar   Loads the page's equivalents: `fn(): list<Alternate>`; none when null.
	 * @param Closure|null        $listings  Finds the versions that list nothing: `fn(list<Alternate>): array<string,bool>` by edition ID; none when null.
	 * @param string|null         $listed_at Where search engines list the page's content when that is not its own address (`SharedContent`), with its page number.
	 * @param bool                $shared    Whether every language shows the page's content as it is (`SharedContent`).
	 */
	public function __construct(
		public readonly string $type,
		public readonly int $page,
		public readonly Edition $edition,
		public readonly IndexabilityVerdict $verdict,
		public readonly ?string $address,
		public readonly ?string $x_default,
		private readonly Closure $load,
		private readonly ?Closure $similar = null,
		private readonly ?Closure $listings = null,
		public readonly ?string $listed_at = null,
		public readonly bool $shared = false
	) {
	}

	/**
	 * The canonical address: the page's own address with its page number on
	 * indexable pages and pages with a password that have one, and the main
	 * language's address on content that is not translated; null otherwise
	 * (also for search results and 404 pages).
	 *
	 * @return string|null
	 */
	public function canonical(): ?string {
		if ( ! $this->verdict->keeps_canonical() || in_array( $this->type, array( RequestType::SEARCH, RequestType::NOT_FOUND, RequestType::OTHER ), true ) ) {
			return null;
		}

		return $this->listed_at ?? $this->address;
	}

	/**
	 * The page's versions in every edition the viewer may see, in edition
	 * order, the page itself marked current. Hidden editions appear only
	 * for viewers who may see them, never indexable.
	 *
	 * @return list<Alternate>
	 */
	public function versions(): array {
		if ( null === $this->versions ) {
			$this->versions = self::alternates( ( $this->load )() );
		}

		return $this->versions;
	}

	/**
	 * Whether a version of this archive lists nothing in its edition: its
	 * edition lists only its own content ("Leave it out", or the main
	 * edition) and has nothing there, so the switcher links that edition's
	 * home instead. False for the page itself and for pages that are not
	 * archives. Asked once per page for every version.
	 *
	 * @param Alternate $version A version of the page.
	 * @return bool
	 */
	public function lists_nothing( Alternate $version ): bool {
		if ( $version->current || null === $this->listings ) {
			return false;
		}

		if ( null === $this->empty ) {
			$found       = ( $this->listings )( $this->versions() );
			$this->empty = is_array( $found ) ? $found : array();
		}

		return true === ( $this->empty[ $version->edition->id ] ?? false );
	}

	/**
	 * The page's equivalents in other editions (`_sitechorus_equivalents`):
	 * comparable pages that are not translations, for the switcher. They are
	 * never hreflang links.
	 *
	 * @return list<Alternate>
	 */
	public function equivalents(): array {
		if ( null === $this->equivalents ) {
			$this->equivalents = null === $this->similar ? array() : self::alternates( ( $this->similar )() );
		}

		return $this->equivalents;
	}

	/**
	 * Why the page prints no hreflang: `request_type`, `paginated`,
	 * `not_indexable` or `no_counterparts`; null when it prints them. The
	 * versions are loaded only for pages that may take part.
	 *
	 * @return string|null
	 */
	public function exclusion(): ?string {
		$excluded = RequestType::exclusion( $this->type, $this->page );

		if ( null !== $excluded ) {
			return $excluded;
		}

		if ( ! $this->verdict->indexable ) {
			return Hreflang::NOT_INDEXABLE;
		}

		return array() === $this->hreflang() ? Hreflang::NO_COUNTERPARTS : null;
	}

	/**
	 * The hreflang set: empty when the page does not take part, may not be
	 * indexed or has no indexable version in another edition.
	 *
	 * @return list<Alternate>
	 */
	public function hreflang(): array {
		if ( null !== RequestType::exclusion( $this->type, $this->page ) || ! $this->verdict->indexable ) {
			return array();
		}

		return Hreflang::set( $this->versions() );
	}

	/**
	 * The version `x-default` points to, or null.
	 *
	 * @return Alternate|null
	 */
	public function x_default(): ?Alternate {
		return Hreflang::x_default( $this->hreflang(), $this->x_default );
	}

	/**
	 * The alternates a loader returned.
	 *
	 * @param mixed $loaded What the loader returned.
	 * @return list<Alternate>
	 */
	private static function alternates( mixed $loaded ): array {
		return array_values( array_filter( is_array( $loaded ) ? $loaded : array(), static fn ( $item ): bool => $item instanceof Alternate ) );
	}
}
