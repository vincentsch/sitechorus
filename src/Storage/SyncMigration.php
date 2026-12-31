<?php
/**
 * Schema step: tracked translations and their baselines.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Runtime\ScheduledEvents;
use SiteChorus\Sync\WordCounts;

/**
 * Creates the records and baselines tables of the sync engine, schedules
 * the daily cleanup of old baselines, and starts counting the translatable
 * words of existing posts in the background. Until a post is counted, its
 * own number is counted on the spot the way the background count will
 * (`WordCounts::of()`), and totals read the words of its raw fields
 * (`WordCounts::quick_of()`).
 */
final class SyncMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 4;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			RecordsTable::SUFFIX   => RecordsTable::DEFINITION,
			BaselinesTable::SUFFIX => BaselinesTable::DEFINITION,
		);
	}

	/**
	 * Schedule the daily cleanup and start the word count backfill.
	 */
	public function setup(): void {
		ScheduledEvents::schedule();
		( new WordCounts() )->start_backfill();
	}
}
