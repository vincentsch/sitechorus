<?php
/**
 * Schema step: whether visitors see a text of the catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Strings\Catalogue;

/**
 * Adds `shown_to_visitors` to `sitechorus_strings`: whether a text shows on
 * the site's pages, or only in the editors (theme.json labels, pattern
 * titles and descriptions, the text of patterns no template uses). The
 * scanner decides it on every scan (`Strings\ShownToVisitors`).
 *
 * WordPress's dbDelta adds the column. Texts from earlier scans start as
 * shown, so nothing disappears from the Strings screen's default filter,
 * and the next scan sets the column for each text.
 */
final class StringsVisitorsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 9;
	}

	/**
	 * Tables this migration changes.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			Catalogue::STRINGS_SUFFIX => Catalogue::STRINGS_DEFINITION,
		);
	}

	/**
	 * Nothing to set up: the next scan fills the column.
	 */
	public function setup(): void {
	}
}
