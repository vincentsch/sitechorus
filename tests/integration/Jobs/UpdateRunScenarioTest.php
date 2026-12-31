<?php
/**
 * The whole loop: an agent translates, the original changes, a person edits
 * the translation, a WordPress AI run updates it, decisions are settled.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Tests\Integration\Sync\SyncCycleTest;
use SiteChorus\Tests\Support\JobsTestCase;

final class UpdateRunScenarioTest extends JobsTestCase {

	/**
	 * The formats and their edits, as the sync cycle uses them.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public function formats(): array {
		return ( new SyncCycleTest( 'formats' ) )->formats();
	}

	/**
	 * The loop on one format.
	 *
	 * @dataProvider formats
	 *
	 * @param array<string,mixed> $loop Case.
	 */
	public function test_an_update_run_translates_only_what_changed_and_keeps_hand_edits( array $loop ): void {
		$this->run_scenario( $loop );
	}
}
