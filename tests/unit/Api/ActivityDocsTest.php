<?php
/**
 * The API guide's table of Activity kinds and actions.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Api;

use SiteChorus\Storage\ActivityLog;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class ActivityDocsTest extends TestCase {

	public function test_the_guide_lists_every_kind_with_its_actions_and_nothing_else(): void {
		$page = (string) file_get_contents( dirname( __DIR__, 3 ) . '/docs/api.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the repository.

		$this->assertSame( 1, preg_match( '/^## Activity\n(.*?)^## /ms', $page, $section ), 'docs/api.md has its Activity section.' );
		preg_match_all( '/^\| `([a-z_]+)` \| ((?:`[a-z_]+`(?:, )?)+) \|$/m', $section[1], $rows, PREG_SET_ORDER );

		$listed = array();

		foreach ( $rows as $row ) {
			preg_match_all( '/`([a-z_]+)`/', $row[2], $actions );
			$listed[ $row[1] ] = $actions[1];
		}

		$this->assertSame( ActivityLog::KINDS, $listed, 'The Activity table of docs/api.md lists ActivityLog::KINDS, in its order.' );
	}
}
