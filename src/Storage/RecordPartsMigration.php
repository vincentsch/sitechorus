<?php
/**
 * Schema step: the parts an outdated translation needs.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * Adds `changed_parts` to `sitechorus_records`: how many parts a tracked
 * translation needed when it was last compared with its original
 * (`Sync\SyncState::changed_parts()`), so lists say "Outdated · 3 parts"
 * without comparing anything. Null means it was not compared since.
 *
 * WordPress's dbDelta adds the column. Existing records keep everything
 * else and get their count at their next comparison, such as the next save
 * of the translation or its original; until then their chip says
 * "Outdated" without one.
 */
final class RecordPartsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 14;
	}

	/**
	 * Tables this migration changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			RecordsTable::SUFFIX => RecordsTable::DEFINITION,
		);
	}

	/**
	 * Nothing to set up: the counts come with the next comparison.
	 */
	public function setup(): void {
	}
}
