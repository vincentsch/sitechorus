<?php
/**
 * Schema step: the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

use SiteChorus\Strings\Catalogue;

/**
 * Adds the string catalogue: `sitechorus_strings` (one row per text a
 * theme, a plugin or the site shows, unique per text domain, context and
 * original) and `sitechorus_string_translations` (one row per text and
 * edition that a person, a run or an import translated).
 *
 * Job items get no new column: a string item is `object_kind` `string`,
 * with the text's ID in `source_post` and `target_post` 0, because the
 * translation lives in the catalogue rather than in a post.
 */
final class StringsMigration implements Migration {

	/**
	 * Schema version once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int {
		return 7;
	}

	/**
	 * Tables this migration creates.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array {
		return array(
			Catalogue::STRINGS_SUFFIX      => Catalogue::STRINGS_DEFINITION,
			Catalogue::TRANSLATIONS_SUFFIX => Catalogue::TRANSLATIONS_DEFINITION,
		);
	}

	/**
	 * Nothing to set up: the catalogue fills on the first scan.
	 */
	public function setup(): void {
	}
}
