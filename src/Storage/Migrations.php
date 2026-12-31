<?php
/**
 * The list of schema migrations.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * Every schema migration in order. Add new migrations at the end and never
 * change or remove one that has shipped.
 */
final class Migrations {

	/**
	 * All migrations, ordered by version.
	 *
	 * @return list<Migration>
	 */
	public static function all(): array {
		return array(
			new EditionsMigration(),
			new IdempotencyMigration(),
			new OAuthMigration(),
			new SyncMigration(),
			new JobsMigration(),
			new ContentKindsMigration(),
			new StringsMigration(),
			new JobRequestsMigration(),
			new StringsVisitorsMigration(),
			new StringsSiteFolderMigration(),
			new LinkIndexMigration(),
			new ImageListsMigration(),
			new PausedRunsMigration(),
			new RecordPartsMigration(),
			new ActivityKeysMigration(),
		);
	}
}
