<?php
/**
 * Contract for one step of the database schema.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * One schema migration: the tables it creates or changes and its one-off setup.
 */
interface Migration {

	/**
	 * Schema version the site is at once this migration has run.
	 *
	 * @return int
	 */
	public function version(): int;

	/**
	 * Tables this migration creates or changes, as full dbDelta definitions.
	 *
	 * Keys are table name suffixes without the prefix, for example `index` for
	 * `wp_sitechorus_index`. Values are the column and index lines between the
	 * parentheses of a CREATE TABLE statement, in dbDelta format.
	 *
	 * @return array<string,string>
	 */
	public function tables(): array;

	/**
	 * One-off setup that belongs to this migration. Runs after its tables exist.
	 *
	 * Throw to stop the upgrade; the failure is recorded and not retried on every request.
	 */
	public function setup(): void;
}
