<?php
/**
 * Polylang's public functions in WP-CLI scripts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Compat\Polylang\Strings;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Tests\Support\ImportedPolylangTestCase;

/**
 * Runs in a process of its own: WP-CLI is a constant, and it would stay
 * defined for every later test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PolylangFunctionsCommandLineTest extends ImportedPolylangTestCase {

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

	public function test_scripts_have_no_current_language_see_every_language_and_write_as_the_command_line(): void {
		define( 'WP_CLI', true );
		CurrentRequest::detect( '', '/' );

		$this->assertTrue( RequestContext::is_cli() );
		$this->assertFalse( pll_current_language() );
		$this->assertSame( 'en', pll_default_language() );
		$this->assertSame( array( 'en', 'de', 'fr' ), pll_languages_list(), 'The command line sees hidden languages.' );
		$this->assertSame( array( 2, 5, 9 ), pll_languages_list( array( 'fields' => 'term_id' ) ) );
		$this->assertSame( 'fr', pll_get_post_language( $this->ids['a_propos'] ) );
		$this->assertSame( $this->ids['a_propos'], pll_get_post( $this->ids['about'], 'fr' ) );
		$this->assertSame( 0, pll_get_post( $this->ids['about'] ), 'No current language, so no default target.' );
		$this->assertSame( 'Lire la suite', pll_translate_string( 'Read more', 'fr' ) );
		$this->assertSame( 'Read more', pll__( 'Read more' ) );

		// A draft saved by a script gets its language from the script.
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertTrue( pll_set_post_language( $draft, 'de' ) );
		$this->assertSame( 'de', pll_get_post_language( $draft ) );

		$entry = ( new ActivityLog() )->recent( Actor::system(), 1 )[0];
		$this->assertSame( 'edition_assigned', $entry['action'] );
		$this->assertSame( Actor::CHANNEL_CLI, $entry['channel'] );

		pll_register_string( 'hours', 'Opening hours', 'Garden Notes' );
		Strings::flush();
		$hash = CatalogueString::hash( Strings::DOMAIN, '', 'Opening hours' );
		$this->assertArrayHasKey( $hash, ( new Catalogue() )->find_by_hash( array( $hash ) ), 'WP-CLI registers texts like the admin.' );

		$this->assertTrue( pll_switch_language( 'de' ) );
		$this->assertSame( 'de', pll_current_language(), 'A script that switches has a current language from then on.' );
	}
}
