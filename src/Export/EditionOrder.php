<?php
/**
 * The order of the languages in the export.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Export;

use SiteChorus\Editions\EditionsDocument;

/**
 * Sorts what the export lists per edition by the editions' display order, so
 * two exports of an unchanged site are the same. IDs of editions the site
 * no longer has come last, by their ID.
 */
final class EditionOrder {

	/**
	 * Place of each edition, by ID.
	 *
	 * @var array<string,int>
	 */
	private array $places;

	/**
	 * Create the order.
	 *
	 * @param EditionsDocument $document Editions.
	 */
	public function __construct( EditionsDocument $document ) {
		$this->places = array_flip( $document->ids() );
	}

	/**
	 * Compare two edition IDs.
	 *
	 * @param string $one   Edition ID.
	 * @param string $other Edition ID.
	 * @return int
	 */
	public function compare( string $one, string $other ): int {
		$by_place = ( $this->places[ $one ] ?? PHP_INT_MAX ) <=> ( $this->places[ $other ] ?? PHP_INT_MAX );

		return 0 === $by_place ? strcmp( $one, $other ) : $by_place;
	}

	/**
	 * Edition IDs in order, each once.
	 *
	 * @param string[] $ids Edition IDs.
	 * @phpstan-param list<string> $ids
	 * @return list<string>
	 */
	public function ids( array $ids ): array {
		$ids = array_values( array_unique( $ids ) );
		usort( $ids, array( $this, 'compare' ) );

		return $ids;
	}

	/**
	 * A map keyed by edition ID as a JSON object, in order. An empty map
	 * stays an object.
	 *
	 * @param array<string,mixed> $map Values by edition ID.
	 * @return object
	 */
	public function map( array $map ): object {
		uksort( $map, fn ( int|string $one, int|string $other ): int => $this->compare( (string) $one, (string) $other ) );

		return (object) $map;
	}
}
