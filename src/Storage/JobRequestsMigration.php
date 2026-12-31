<?php
/**
 * Schema step: requests of runs to remote job sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * Adds `sitechorus_job_requests` (`JobRequestsTable`), one row per request
 * a run sends to a source that prices and translates whole requests at
 * its provider, such as UnSpar.
 */
final class JobRequestsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 8;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			JobRequestsTable::SUFFIX => JobRequestsTable::DEFINITION,
		);
	}

	/**
	 * Nothing to set up.
	 */
	public function setup(): void {
	}
}
