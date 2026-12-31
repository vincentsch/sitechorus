<?php
/**
 * `get_locale()` answers the page's language on the front end.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Routing;

use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Routing\RequestLocale;
use SiteChorus\Tests\Support\RequestsTestCase;

final class PageLocaleTest extends RequestsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->add_german();
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		unset( $GLOBALS['current_screen'] );

		parent::tear_down();
	}

	public function test_a_german_page_answers_de_de_to_get_locale_and_determine_locale(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertSame( 'de', CurrentRequest::edition()->id );
		$this->assertSame( 'de_DE', get_locale(), 'Themes and plugins that ask get_locale() get the page\'s language.' );
		$this->assertSame( 'de_DE', determine_locale() );
		$this->assertSame( 'en_US', RequestLocale::site_locale(), 'The site language is still there for whoever needs it.' );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'en_US', get_locale() );
	}

	public function test_the_admin_and_requests_for_the_users_language_keep_their_language(): void {
		$this->visit( 'http://example.org/de/' );
		$_GET['_locale'] = 'user';
		$this->assertSame( 'en_US', get_locale(), 'A request that asks for the user\'s language keeps the site language.' );
		unset( $_GET['_locale'] );

		set_current_screen( 'dashboard' );
		$this->assertTrue( is_admin() );
		$this->assertSame( 'en_US', get_locale(), 'The admin keeps the site language.' );
	}

	public function test_a_switched_locale_still_wins(): void {
		$this->visit( 'http://example.org/de/' );

		$this->assertTrue( switch_to_locale( 'en_US' ) );

		try {
			$this->assertSame( 'en_US', get_locale() );
		} finally {
			restore_previous_locale();
		}

		$this->assertSame( 'de_DE', get_locale() );
	}
}
