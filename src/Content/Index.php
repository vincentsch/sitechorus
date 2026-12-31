<?php
/**
 * Keeps the index up to date.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\IndexTable;

/**
 * Writes an object's index row from its edition and group meta, and
 * rebuilds the whole index on request, with the terms' own counts
 * (`OwnCounts`).
 */
final class Index {

	/**
	 * Index table.
	 *
	 * @var IndexTable
	 */
	private IndexTable $table;

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Create the service.
	 *
	 * @param IndexTable|null        $table    Index table.
	 * @param EditionTerms|null      $terms    Edition taxonomies.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param Policy|null            $policy   Permission policy.
	 * @param ActivityLog|null       $activity Activity log.
	 */
	public function __construct( ?IndexTable $table = null, ?EditionTerms $terms = null, ?TranslatableTypes $types = null, ?Policy $policy = null, ?ActivityLog $activity = null ) {
		$this->table    = $table ?? new IndexTable();
		$this->terms    = $terms ?? new EditionTerms();
		$this->types    = $types ?? new TranslatableTypes();
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
	}

	/**
	 * Write or remove an object's row.
	 *
	 * @param ContentObject $item Object.
	 */
	public function sync( ContentObject $item ): void {
		$edition = $this->types->includes( $item ) ? $this->terms->edition_of( $item ) : null;

		if ( null === $edition ) {
			$this->table->remove( $item->ref );
			return;
		}

		$meta = GroupMeta::read( $item->ref );

		$this->table->put( $item->ref, $item->type, $edition, $meta['group'] ?? '', $meta['role'] ?? '' );
	}

	/**
	 * Remove an object's row.
	 *
	 * @param ObjectRef $ref Object.
	 */
	public function remove( ObjectRef $ref ): void {
		$this->table->remove( $ref );
	}

	/**
	 * Rebuild the index from the taxonomies and meta.
	 *
	 * @param Actor $actor   Actor.
	 * @param bool  $dry_run Only report what would change.
	 * @return array{action:string,dry_run:bool,rows_before:int,rows_after:int,added:int,removed:int,changed:int}
	 */
	public function rebuild( Actor $actor, bool $dry_run = false ): array {
		$this->policy->require_rebuild_index( $actor );

		$report = $this->table->rebuild( $this->types->post_types(), $this->types->taxonomies(), $dry_run );

		if ( ! $dry_run ) {
			( new OwnCounts( null, $this->types ) )->rebuild();

			$this->activity->record(
				$actor,
				'index_rebuilt',
				/* translators: %d: Number of rows. */
				sprintf( _n( 'Rebuilt the language index with %d entry.', 'Rebuilt the language index with %d entries.', $report['rows_after'], 'sitechorus' ), $report['rows_after'] ),
				null,
				'',
				'',
				$report
			);
		}

		return array(
			'action'  => 'rebuild_index',
			'dry_run' => $dry_run,
		) + $report;
	}
}
