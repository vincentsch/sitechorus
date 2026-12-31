<?php
/**
 * The result of aligning two lists of parts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Which item of the old list answers which item of the new list, and how:
 * the same part in its place (`same`), the same part somewhere else
 * (`moved`), or an edited version of it (`changed`). Items left unmatched
 * were removed (old) or added (new).
 */
final class Alignment {

	public const SAME    = 'same';
	public const MOVED   = 'moved';
	public const CHANGED = 'changed';

	/**
	 * New index and pair type by old index.
	 *
	 * @var array<int,array{0:int,1:string}>
	 */
	private array $pairs;

	/**
	 * Old index by new index.
	 *
	 * @var array<int,int>
	 */
	private array $reverse = array();

	/**
	 * Create an alignment.
	 *
	 * @param array<int,array{0:int,1:string}> $pairs     New index and pair type by old index.
	 * @param int                              $old_count Items in the old list.
	 * @param int                              $new_count Items in the new list.
	 */
	public function __construct( array $pairs, private readonly int $old_count, private readonly int $new_count ) {
		ksort( $pairs );
		$this->pairs = $pairs;

		foreach ( $pairs as $old => $pair ) {
			$this->reverse[ $pair[0] ] = $old;
		}
	}

	/**
	 * The new index paired with an old item, or null when it was removed.
	 *
	 * @param int $old Old index.
	 * @return int|null
	 */
	public function new_for( int $old ): ?int {
		return $this->pairs[ $old ][0] ?? null;
	}

	/**
	 * The old index paired with a new item, or null when it was added.
	 *
	 * @param int $index New index.
	 * @return int|null
	 */
	public function old_for( int $index ): ?int {
		return $this->reverse[ $index ] ?? null;
	}

	/**
	 * How an old item was paired: `same`, `moved` or `changed`, or null.
	 *
	 * @param int $old Old index.
	 * @return string|null
	 */
	public function type_of( int $old ): ?string {
		return $this->pairs[ $old ][1] ?? null;
	}

	/**
	 * Every pair as old index → [new index, type].
	 *
	 * @return array<int,array{0:int,1:string}>
	 */
	public function pairs(): array {
		return $this->pairs;
	}

	/**
	 * Old items without a partner, in order.
	 *
	 * @return list<int>
	 */
	public function removed(): array {
		$removed = array();

		for ( $old = 0; $old < $this->old_count; $old++ ) {
			if ( ! isset( $this->pairs[ $old ] ) ) {
				$removed[] = $old;
			}
		}

		return $removed;
	}

	/**
	 * New items without a partner, in order.
	 *
	 * @return list<int>
	 */
	public function added(): array {
		$added = array();

		for ( $new = 0; $new < $this->new_count; $new++ ) {
			if ( ! isset( $this->reverse[ $new ] ) ) {
				$added[] = $new;
			}
		}

		return $added;
	}
}
