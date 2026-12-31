<?php
/**
 * The main edition derived from the site's language.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Editions;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionsStore;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Editions\SiteLanguage;

final class SiteLanguageTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_locales_become_language_tags(): void {
		$this->assertSame( 'de', SiteLanguage::language_tag( 'de_DE' ) );
		$this->assertSame( 'de-AT', SiteLanguage::language_tag( 'de_AT' ) );
		$this->assertSame( 'en', SiteLanguage::language_tag( 'en_US' ) );
		$this->assertSame( 'en-GB', SiteLanguage::language_tag( 'en_GB' ) );
		$this->assertSame( 'pt-BR', SiteLanguage::language_tag( 'pt_BR' ) );
		$this->assertSame( 'ja', SiteLanguage::language_tag( 'ja' ) );
		$this->assertSame( 'de', SiteLanguage::language_tag( 'de_DE_formal' ) );
		$this->assertSame( 'sv', SiteLanguage::language_tag( 'sv_SE' ) );
	}

	public function test_the_main_edition_is_live_at_the_root_and_valid(): void {
		foreach ( array( 'en_US', 'de_DE', 'de_AT', 'pt_BR', 'ar', 'he_IL', 'ja', 'de_CH_informal' ) as $locale ) {
			$main = SiteLanguage::main_edition( $locale );

			$this->assertTrue( $main->is_live(), $locale );
			$this->assertEquals( EditionAddress::root(), $main->address, $locale );
			$this->assertSame( $locale, $main->locale );
			$this->assertTrue( EditionValidator::is_valid_id( $main->id ), $locale );
			$this->assertNull( $main->market );

			EditionValidator::check_document( new EditionsDocument( $main->id, array( $main ) ) );
		}

		$this->assertSame( 'de-at', SiteLanguage::main_edition( 'de_AT' )->id );
		$this->assertSame( 'rtl', SiteLanguage::main_edition( 'he_IL' )->direction );
	}

	public function test_the_editions_document_is_versioned_autoloaded_json(): void {
		$main  = SiteLanguage::main_edition( 'en_US' );
		$store = new EditionsStore();

		$this->assertNull( $store->load() );

		$store->save( new EditionsDocument( $main->id, array( $main ) ) );

		$stored = $GLOBALS['sitechorus_fake_options'][ EditionsStore::OPTION ];
		$data   = json_decode( $stored['value'], true );

		$this->assertTrue( $stored['autoload'] );
		$this->assertSame( 1, $data['version'] );
		$this->assertSame( 'en', $data['main_edition'] );
		$this->assertSame( 'en', $data['editions'][0]['id'] );
		$this->assertEquals( $main, $store->load()->main() );

		$this->assertNull( EditionsStore::decode( '{"version":1,"editions":[]}' ) );
		$this->assertNull( EditionsStore::decode( 'not json' ) );
	}
}
