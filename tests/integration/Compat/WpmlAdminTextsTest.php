<?php
/**
 * Option values a plugin's wpml-config.xml declares, read per language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Compat;

use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Options\SiteTextsService;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Security\Actor;
use SiteChorus\Tests\Support\RequestsTestCase;
use SiteChorus\Tests\Support\WpmlFixtures;

final class WpmlAdminTextsTest extends RequestsTestCase {

	use WpmlFixtures;

	public function tear_down(): void {
		$this->forget_wpml_rules();
		delete_option( 'garden_shop_settings' );
		delete_option( 'garden_shop_footer' );
		TranslatableOptions::forget();

		// Undo every locale a German page switched to.
		$restored = restore_previous_locale();
		while ( false !== $restored ) {
			$restored = restore_previous_locale();
		}

		remove_all_filters( 'locale' );
		unset( $GLOBALS['locale'] );

		parent::tear_down();
	}

	public function test_an_admin_text_is_translated_through_site_texts(): void {
		$this->add_german();
		update_option(
			'garden_shop_settings',
			array(
				'banner_title' => 'Spring sale',
				'emails'       => array( 'thank_you' => 'Thank you for your order' ),
				'currency'     => 'EUR',
			)
		);
		update_option( 'garden_shop_footer', 'Grown in Kent' );
		$this->store_garden_shop_rules();
		SiteTextFilters::register_option_filters();

		( new SiteTextsService() )->update(
			Actor::system(),
			'de',
			array(
				'texts' => array(
					'garden_shop_settings/banner_title' => 'Frühlingsverkauf',
					'garden_shop_settings/emails/thank_you' => 'Danke für Ihre Bestellung',
					'garden_shop_footer'                => 'Gewachsen in Kent',
				),
			)
		);

		$this->visit( 'http://example.org/de/' );
		$this->assertSame(
			array(
				'banner_title' => 'Frühlingsverkauf',
				'emails'       => array( 'thank_you' => 'Danke für Ihre Bestellung' ),
				'currency'     => 'EUR',
			),
			get_option( 'garden_shop_settings' )
		);
		$this->assertSame( 'Gewachsen in Kent', get_option( 'garden_shop_footer' ) );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'Spring sale', get_option( 'garden_shop_settings' )['banner_title'] );
		$this->assertSame( 'Grown in Kent', get_option( 'garden_shop_footer' ) );
	}
}
