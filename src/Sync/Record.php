<?php
/**
 * A tracked translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * One row of `sitechorus_records`: the translation, the source it tracks,
 * its current baseline, the cached status and outstanding work (with how
 * many parts it needs, once compared since that count was kept), and its
 * locks (parts edited or removed by hand) by baseline entry ID.
 *
 * @phpstan-type Lock array{kind:string,key:string,at:string}
 */
final class Record {

	/**
	 * Create a record.
	 *
	 * @param int             $id                 Row ID.
	 * @param int             $target_id          Translation post ID.
	 * @param int             $source_id          Post the translation tracks.
	 * @param string          $edition            Edition of the translation.
	 * @param string          $baseline_id        Current baseline, empty when there is none.
	 * @param string          $status             Cached display status.
	 * @param bool            $needs_update       Whether work is outstanding.
	 * @param int             $conflicts          Open decisions.
	 * @param int             $words              Words that need translating.
	 * @param array<int,Lock> $locks              Locks by baseline entry ID.
	 * @param string          $updated_by         Translation source that last updated it.
	 * @param string          $source_fingerprint Source state the cached values were computed for.
	 * @param string          $target_fingerprint Translation state the cached values were computed for.
	 * @param string          $created_at         UTC time.
	 * @param string          $updated_at         UTC time.
	 * @param int|null        $changed_parts      Parts that need work when last compared (`SyncState::changed_parts()`), null when it was compared before the count was kept.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $target_id,
		public readonly int $source_id,
		public readonly string $edition,
		public readonly string $baseline_id,
		public readonly string $status,
		public readonly bool $needs_update,
		public readonly int $conflicts,
		public readonly int $words,
		public readonly array $locks,
		public readonly string $updated_by,
		public readonly string $source_fingerprint,
		public readonly string $target_fingerprint,
		public readonly string $created_at = '',
		public readonly string $updated_at = '',
		public readonly ?int $changed_parts = null
	) {
	}

	/**
	 * Whether the record has a baseline.
	 *
	 * @return bool
	 */
	public function has_baseline(): bool {
		return '' !== $this->baseline_id;
	}
}
