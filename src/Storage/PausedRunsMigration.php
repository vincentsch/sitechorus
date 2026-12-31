<?php
/**
 * Schema step: the pause of a translation run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * Adds `paused` to `sitechorus_jobs`: since when a run waits for a source
 * that is down, when it tries again and why (`Jobs\RunPause`, as JSON).
 * Null means the run is not paused.
 *
 * WordPress's dbDelta adds the column. Existing runs and estimates read as
 * not paused.
 */
final class PausedRunsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 13;
	}

	/**
	 * Tables this migration changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			JobsTable::SUFFIX => JobsTable::DEFINITION,
		);
	}

	/**
	 * Nothing to set up: no existing run is paused.
	 */
	public function setup(): void {
	}
}
