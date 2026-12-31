<?php
/**
 * Configurable migration for schema tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Storage\Migration;

/**
 * A migration whose version, tables and setup a test chooses. Counts how often its setup ran.
 */
final class ProbeMigration implements Migration {

	/**
	 * How often setup ran.
	 *
	 * @var int
	 */
	public int $setup_runs = 0;

	/**
	 * Setup callback.
	 *
	 * @var (callable(ProbeMigration): void)|null
	 */
	private $setup;

	/**
	 * Create a probe migration.
	 *
	 * @param int                                   $version Schema version.
	 * @param array<string,string>                  $tables  Table definitions.
	 * @param (callable(ProbeMigration): void)|null $setup   Setup callback.
	 */
	public function __construct(
		private int $version,
		private array $tables = array(),
		?callable $setup = null
	) {
		$this->setup = $setup;
	}

	public function version(): int {
		return $this->version;
	}

	public function tables(): array {
		return $this->tables;
	}

	public function setup(): void {
		++$this->setup_runs;

		if ( null !== $this->setup ) {
			( $this->setup )( $this );
		}
	}
}
