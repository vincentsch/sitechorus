<?php
/**
 * Which editions a query lists.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Query;

use SiteChorus\Editions\EditionsDocument;

/**
 * The editions a query is limited to (or all of them), minus the editions
 * left out for the current user (hidden editions for visitors without
 * access). Turns into one condition on the index table's `edition` column,
 * where a missing row (an object the background assignment has not reached
 * yet) counts as the main edition. Immutable.
 */
final class EditionSelection {

	/**
	 * Create a selection.
	 *
	 * @param string[]|null $editions Edition IDs, or null for every edition.
	 * @phpstan-param list<string>|null $editions
	 * @param string[]      $excluded Edition IDs always left out.
	 * @phpstan-param list<string> $excluded
	 */
	public function __construct( public readonly ?array $editions, public readonly array $excluded = array() ) {
	}

	/**
	 * Read the `edition` (or `lang`) argument of a query: one ID, IDs
	 * separated by commas, a list, or `all`.
	 *
	 * @param mixed $value Argument value.
	 * @return array{all:bool,editions:list<string>}|null Null when the argument is not set.
	 */
	public static function parse_argument( mixed $value ): ?array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		$editions = array();

		foreach ( $value as $item ) {
			if ( is_string( $item ) && '' !== trim( $item ) ) {
				$editions[] = trim( $item );
			}
		}

		if ( array() === $editions ) {
			return null;
		}

		return array(
			'all'      => in_array( 'all', $editions, true ),
			'editions' => array_values( array_unique( $editions ) ),
		);
	}

	/**
	 * The SQL condition, or null when nothing needs to be left out.
	 *
	 * @param string           $column   Qualified `edition` column of the joined index table.
	 * @param EditionsDocument $document Editions.
	 * @return string|null
	 */
	public function condition( string $column, EditionsDocument $document ): ?string {
		$all      = $document->ids();
		$excluded = array_values( array_intersect( $this->excluded, $all ) );
		$main     = $document->main()->id;

		if ( null === $this->editions ) {
			if ( array() === $excluded ) {
				return null;
			}

			return "({$column} IS NULL OR {$column} NOT IN (" . self::quoted( $excluded ) . '))';
		}

		$chosen = array_values( array_diff( array_intersect( $this->editions, $all ), $excluded ) );

		if ( array() === $chosen ) {
			return '1 = 0';
		}

		if ( array() === array_diff( $all, $chosen ) ) {
			return null;
		}

		$condition = "{$column} IN (" . self::quoted( $chosen ) . ')';

		return in_array( $main, $chosen, true ) ? "({$condition} OR {$column} IS NULL)" : $condition;
	}

	/**
	 * Quoted, escaped edition IDs for an IN list.
	 *
	 * @param string[] $ids Edition IDs.
	 * @phpstan-param list<string> $ids
	 * @return string
	 */
	public static function quoted( array $ids ): string {
		return implode( ', ', array_map( static fn ( string $id ): string => "'" . esc_sql( $id ) . "'", $ids ) );
	}
}
