<?php
/**
 * Which versions of a page hreflang lists.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Seo;

use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Settings\Settings;

/**
 * The hreflang set of a page, from its versions in every edition: the page
 * itself and every indexable version in another edition, only when the page
 * is indexable and at least one other version is. Every page of a
 * translation group builds its set from the same versions with the same
 * rule, so the sets are reciprocal. `x-default` points to the version in
 * the edition the `x_default` setting names (the main edition by default)
 * and is left out when that version is not in the set or the setting is
 * `none`.
 */
final class Hreflang {

	/**
	 * Why an indexable page that takes part has no hreflang: no other
	 * version may be indexed.
	 */
	public const NO_COUNTERPARTS = 'no_counterparts';

	/**
	 * Why a page that is not indexable has no hreflang.
	 */
	public const NOT_INDEXABLE = 'not_indexable';

	/**
	 * The hreflang set from a page's versions, in their order.
	 *
	 * @param Alternate[] $versions Versions in every edition, the page itself marked current.
	 * @phpstan-param list<Alternate> $versions
	 * @return list<Alternate>
	 */
	public static function set( array $versions ): array {
		$self   = null;
		$others = array();

		foreach ( $versions as $version ) {
			if ( $version->current ) {
				$self = $version;
			} elseif ( $version->indexable() && $version->edition->is_live() ) {
				$others[] = $version;
			}
		}

		if ( null === $self || ! $self->indexable() || array() === $others ) {
			return array();
		}

		return array_values( array_filter( $versions, static fn ( Alternate $version ): bool => $version === $self || in_array( $version, $others, true ) ) );
	}

	/**
	 * The version `x-default` points to, or null.
	 *
	 * @param Alternate[] $set     Hreflang set.
	 * @phpstan-param list<Alternate> $set
	 * @param string|null $edition Edition `x-default` points into, null for none.
	 * @return Alternate|null
	 */
	public static function x_default( array $set, ?string $edition ): ?Alternate {
		if ( null === $edition ) {
			return null;
		}

		foreach ( $set as $version ) {
			if ( $version->edition->id === $edition ) {
				return $version;
			}
		}

		return null;
	}

	/**
	 * The edition `x-default` points into: the setting's edition, the main
	 * edition when the setting is null, or null for `none`.
	 *
	 * @param Settings         $settings Settings.
	 * @param EditionsDocument $document Editions.
	 * @return string|null
	 */
	public static function x_default_edition( Settings $settings, EditionsDocument $document ): ?string {
		if ( Settings::X_DEFAULT_NONE === $settings->x_default ) {
			return null;
		}

		return $settings->x_default ?? $document->main()->id;
	}
}
