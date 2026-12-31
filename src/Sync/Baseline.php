<?php
/**
 * What a translation was made from.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * A baseline: for each source part, which version of it the translation
 * answers and the text delivered for it, written against one state of the
 * source and the translation. Each record keeps its `current` baseline,
 * the `previous` one and a `pending` update (the prepared texts of an update
 * waiting under "Save updates as drafts"), whose payload holds the plan and
 * texts instead of entries.
 */
final class Baseline {

	public const CURRENT  = 'current';
	public const PREVIOUS = 'previous';
	public const PENDING  = 'pending';

	/**
	 * Create a baseline.
	 *
	 * @param string              $id                 ULID.
	 * @param int                 $record_id          Record it belongs to.
	 * @param string              $state              `current`, `previous` or `pending`.
	 * @param string              $format             Content format of the translation as it was written.
	 * @param array               $entries            One entry per source part, in the order the translation answers them.
	 * @param string              $source_fingerprint Source state it was written against.
	 * @param string              $target_fingerprint Translation state it was written against.
	 * @param string              $created_at         UTC time, `Y-m-d H:i:s`.
	 * @param int                 $created_by         User ID, 0 for SiteChorus itself.
	 * @param string              $channel            `admin`, `cli`, `api` or `system`.
	 * @param string              $source             Translation source that produced it: `manual`, `agent`, ...
	 * @param string              $job_item           Receipt of the job item that applied it, or empty.
	 * @param array<string,mixed> $payload            A pending update's plan and texts.
	 * @param KnownMarkup|null    $markup             What the source's markup was, null when it was written before SiteChorus kept that.
	 * @phpstan-param list<BaselineEntry> $entries
	 */
	public function __construct(
		public readonly string $id,
		public readonly int $record_id,
		public readonly string $state,
		public readonly string $format,
		public readonly array $entries,
		public readonly string $source_fingerprint,
		public readonly string $target_fingerprint,
		public readonly string $created_at,
		public readonly int $created_by,
		public readonly string $channel,
		public readonly string $source,
		public readonly string $job_item = '',
		public readonly array $payload = array(),
		public readonly ?KnownMarkup $markup = null
	) {
	}

	/**
	 * The highest entry ID.
	 *
	 * @return int
	 */
	public function last_entry_id(): int {
		$last = 0;

		foreach ( $this->entries as $entry ) {
			$last = max( $last, $entry->id );
		}

		return $last;
	}

	/**
	 * The baseline as the API describes it.
	 *
	 * @return array{id:string,created_at:string,source:string,by:array{user:int|null,channel:string}}
	 */
	public function describe(): array {
		return array(
			'id'         => $this->id,
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $this->created_at . ' UTC' ) ),
			'source'     => $this->source,
			'by'         => array(
				'user'    => $this->created_by > 0 ? $this->created_by : null,
				'channel' => $this->channel,
			),
		);
	}
}
