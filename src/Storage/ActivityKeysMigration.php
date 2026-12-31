<?php
/**
 * Schema step: the keys the erasure of personal data reads the activity by.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * Adds the `user_id` and `action` keys to `sitechorus_activity`. The erasure
 * of a person's personal data looks up the entries a person made and the
 * entries with a few actions (`ActivityLog::has_user()`, `forget_user()`,
 * `with_actions_of()`); with the keys it reads those entries, not every
 * entry of a log that keeps a year of a busy site.
 *
 * WordPress's dbDelta adds the keys and leaves every entry as it is, so
 * running it again changes nothing.
 */
final class ActivityKeysMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 15;
	}

	/**
	 * Tables this migration changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			ActivityLog::SUFFIX => ActivityLog::DEFINITION,
		);
	}

	/**
	 * Nothing to set up: the keys are all there is.
	 */
	public function setup(): void {
	}
}
