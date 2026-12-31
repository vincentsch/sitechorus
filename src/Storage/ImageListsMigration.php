<?php
/**
 * Schema step: the list of images of every existing post.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Sync\WordCounts;

/**
 * Changes no table. Each post now caches the images whose own texts its
 * pages show (`_sitechorus_images`, `Media\MediaReferences`) next to its
 * word count, written when it is saved. The background count of
 * `Sync\WordCounts` takes posts without that list too, but runs only while
 * its state is pending, so this step starts it again: posts that existed
 * before the update get their lists in the background, and coverage counts
 * their images once it is done.
 */
final class ImageListsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 12;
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
	 * Start the background count again.
	 */
	public function setup(): void {
		( new WordCounts() )->start_backfill();
	}
}
