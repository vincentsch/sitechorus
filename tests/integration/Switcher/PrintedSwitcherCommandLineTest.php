<?php
/**
 * A switcher asked for in a WP-CLI command is no page that places it.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Switcher\Placements;
use SiteChorus\Tests\Support\EditionsTestCase;

/**
 * Runs in a process of its own: WP-CLI is a constant, and it would stay
 * defined for every later test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PrintedSwitcherCommandLineTest extends EditionsTestCase {

	/**
	 * The process reuses the site the suite installed. A fresh install in it
	 * would reset the database's IDs under the tests that run after this
	 * class, whose request memos still know the old ones.
	 */
	public static function set_up_before_class(): void {
		putenv( 'WP_TESTS_SKIP_INSTALL=1' );

		parent::set_up_before_class();
	}

	public static function tear_down_after_class(): void {
		putenv( 'WP_TESTS_SKIP_INSTALL' );

		parent::tear_down_after_class();
	}

	public function test_a_command_that_prints_the_switcher_leaves_no_record(): void {
		define( 'WP_CLI', true );
		CurrentRequest::detect( '', '/' );
		$this->add_edition( 'de', 'German' );
		delete_option( Placements::SEEN );
		Placements::forget_note();

		$this->assertTrue( RequestContext::is_cli() );

		sitechorus_switcher();
		do_shortcode( '[sitechorus_switcher]' );
		do_blocks( '<!-- wp:sitechorus/switcher /-->' );

		$this->assertFalse( get_option( Placements::SEEN ) );
		$this->assertNull( ( new Placements() )->seen() );
	}
}
