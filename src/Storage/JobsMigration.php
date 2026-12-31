<?php
/**
 * Schema step: translation runs and their items.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Runtime\ScheduledEvents;

/**
 * Creates the jobs and job items tables of translation runs, and schedules
 * the hourly upkeep that drops expired estimates and resumes runs whose
 * background action was lost.
 */
final class JobsMigration implements Migration {

	/**
	 * The job items table as this migration creates it. A later migration
	 * changes it (`JobItemsTable::DEFINITION` is the current shape), so this
	 * shipped step keeps its own copy and never changes.
	 */
	public const JOB_ITEMS_DEFINITION = "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
item_id varchar(26) NOT NULL,
job_id varchar(26) NOT NULL,
source_post bigint(20) unsigned NOT NULL,
edition varchar(32) NOT NULL DEFAULT '',
target_post bigint(20) unsigned NOT NULL DEFAULT 0,
action varchar(10) NOT NULL DEFAULT 'none',
status varchar(20) NOT NULL DEFAULT 'waiting',
source_fingerprint varchar(80) NOT NULL DEFAULT '',
plan longtext NULL,
words int(10) unsigned NOT NULL DEFAULT 0,
segments int(10) unsigned NOT NULL DEFAULT 0,
kept int(10) unsigned NOT NULL DEFAULT 0,
reserved bigint(20) unsigned NOT NULL DEFAULT 0,
spent bigint(20) unsigned NOT NULL DEFAULT 0,
chunks longtext NULL,
received longtext NULL,
attempts int(10) unsigned NOT NULL DEFAULT 0,
not_before datetime NULL,
parts_updated int(10) unsigned NOT NULL DEFAULT 0,
parts_kept int(10) unsigned NOT NULL DEFAULT 0,
error longtext NULL,
note text NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY item_id (item_id),
KEY job_status (job_id, status),
KEY pair (source_post, edition)";

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 5;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			JobsTable::SUFFIX     => JobsTable::DEFINITION,
			JobItemsTable::SUFFIX => self::JOB_ITEMS_DEFINITION,
		);
	}

	/**
	 * Schedule the upkeep of runs.
	 */
	public function setup(): void {
		ScheduledEvents::schedule();
	}
}
