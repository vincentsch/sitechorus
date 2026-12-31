<?php
/**
 * Schema step: idempotency keys for API writes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Runtime\ScheduledEvents;

/**
 * Creates the table that remembers idempotency keys of API writes for 24
 * hours, and schedules the daily cleanup.
 */
final class IdempotencyMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 2;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			IdempotencyTable::SUFFIX => IdempotencyTable::DEFINITION,
		);
	}

	/**
	 * Schedule the daily cleanup.
	 */
	public function setup(): void {
		ScheduledEvents::schedule();
	}
}
