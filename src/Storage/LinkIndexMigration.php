<?php
/**
 * Schema step: the link index of posts that existed before.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Content\LinkIndex;

/**
 * Changes no table. Schedules the link index's background work
 * (`sitechorus_index_links`), whose first batch marks every post of a
 * translated type (`_sitechorus_links_pending`), as `SyncMigration` starts
 * the word count, so the links in posts that existed before the update lead
 * to the page's own language once the work reaches them. Until then they
 * stay as they are.
 */
final class LinkIndexMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 11;
	}

	/**
	 * No table changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array();
	}

	/**
	 * Schedule the background work that marks the existing posts.
	 */
	public function setup(): void {
		( new LinkIndex() )->start_backfill();
	}
}
