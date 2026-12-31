<?php
/**
 * Edition addresses.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Routing;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Routing\EditionUrls;

final class EditionUrlsTest extends TestCase {

	private function urls( bool $pretty = true, string $home = 'http://example.org', ?EditionAddress $main = null ): EditionUrls {
		return new EditionUrls( EditionsFixture::document( $main ), $home, $pretty );
	}

	public function test_prefix_editions_get_their_prefix_after_the_home_path(): void {
		$urls = $this->urls();
		$de   = $urls->edition( 'de' );

		$this->assertSame( 'http://example.org/de/rye-bread/', $urls->localize( 'http://example.org/rye-bread/', $de ) );
		$this->assertSame( 'https://example.org/de', $urls->localize( 'https://example.org', $de ) );
		$this->assertSame( 'http://example.org/de/?s=bread', $urls->localize( 'http://example.org/?s=bread', $de ) );
		$this->assertSame( '/de/wp-admin', $urls->localize( '/wp-admin', $de ) );
		$this->assertSame( 'http://example.org/de/', $urls->home( $de ) );
	}

	public function test_addresses_move_between_editions(): void {
		$urls = $this->urls();

		$this->assertSame( 'http://example.org/rye-bread/', $urls->localize( 'http://example.org/de/rye-bread/', $urls->edition( 'en' ) ) );
		$this->assertSame( 'http://example.org/de-at/rye-bread/', $urls->localize( 'http://example.org/de/rye-bread/', $urls->edition( 'de-at' ) ) );
		$this->assertSame( 'http://example.fr/rye-bread/', $urls->localize( 'http://example.org/de/rye-bread/', $urls->edition( 'fr' ) ) );
		$this->assertSame( 'http://example.org/de/rye-bread/', $urls->localize( 'http://example.fr/rye-bread/', $urls->edition( 'de' ) ) );
		$this->assertSame( 'http://example.org/rye-bread/', $urls->base( 'http://example.org/de-at/rye-bread/' ) );
		$this->assertSame( 'http://example.org/deutsch/', $urls->base( 'http://example.org/deutsch/' ) );
	}

	public function test_addresses_outside_the_site_stay_as_they_are(): void {
		$urls = $this->urls( true, 'http://example.org/blog' );
		$de   = $urls->edition( 'de' );

		$this->assertSame( 'http://other.example/page/', $urls->localize( 'http://other.example/page/', $de ) );
		$this->assertSame( 'http://example.org/wp-admin/', $urls->localize( 'http://example.org/wp-admin/', $de ) );
		$this->assertSame( 'http://example.org/blogroll/', $urls->localize( 'http://example.org/blogroll/', $de ) );
		$this->assertSame( 'http://example.org/blog/de/post/', $urls->localize( 'http://example.org/blog/post/', $de ) );
		$this->assertSame( '#comments', $urls->localize( '#comments', $de ) );
	}

	public function test_domain_editions_use_their_domain_with_the_same_path(): void {
		$urls = $this->urls( true, 'https://example.org/blog' );
		$fr   = $urls->edition( 'fr' );

		$this->assertSame( 'https://example.fr/blog/pain/', $urls->localize( 'https://example.org/blog/pain/', $fr ) );
		$this->assertSame( '/blog/pain/', $urls->localize( '/blog/pain/', $fr ) );
		$this->assertSame( 'https://example.org/blog/pain/', $urls->base( 'https://example.fr/blog/pain/' ) );
	}

	public function test_plain_permalinks_carry_the_edition_argument(): void {
		$urls = $this->urls( false );

		$this->assertSame( 'http://example.org/?p=12&edition=de', $urls->localize( 'http://example.org/?p=12', $urls->edition( 'de' ) ) );
		$this->assertSame( 'http://example.org/?edition=de', $urls->home( $urls->edition( 'de' ) ) );
		$this->assertSame( 'http://example.org/?p=12', $urls->localize( 'http://example.org/?p=12&edition=de', $urls->edition( 'en' ) ) );
		$this->assertSame( 'http://example.org/?feed=rss2&amp;cat=3&edition=de-at', $urls->localize( 'http://example.org/?feed=rss2&amp;cat=3&edition=de', $urls->edition( 'de-at' ) ) );
		$this->assertSame( 'http://example.fr/?p=12', $urls->localize( 'http://example.org/?p=12&edition=de', $urls->edition( 'fr' ) ) );
		$this->assertSame( 'http://example.org/?edition=de#top', $urls->localize( 'http://example.org/#top', $urls->edition( 'de' ) ) );
	}

	public function test_a_prefixed_main_edition_is_at_the_site_address_with_plain_permalinks(): void {
		$plain  = $this->urls( false, 'http://example.org', EditionAddress::prefix( 'en' ) );
		$pretty = $this->urls( true, 'http://example.org', EditionAddress::prefix( 'en' ) );

		$this->assertTrue( $plain->is_at_site_address( $plain->edition( 'en' ) ) );
		$this->assertSame( 'http://example.org/?p=3', $plain->localize( 'http://example.org/?p=3', $plain->edition( 'en' ) ) );
		$this->assertFalse( $pretty->is_at_site_address( $pretty->edition( 'en' ) ) );
		$this->assertSame( 'http://example.org/en/', $pretty->home( $pretty->edition( 'en' ) ) );
	}

	public function test_the_edition_an_address_belongs_to(): void {
		$urls  = $this->urls();
		$plain = $this->urls( false );

		$this->assertSame( 'it', $urls->edition_of( 'http://example.org/it/secret/' )?->id );
		$this->assertSame( 'fr', $urls->edition_of( 'http://example.fr/' )?->id );
		$this->assertNull( $urls->edition_of( 'http://example.org/italy/' ) );
		$this->assertNull( $urls->edition_of( 'http://other.example/it/' ) );
		$this->assertSame( 'it', $plain->edition_of( 'http://example.org/?p=4&edition=it' )?->id );
	}

	public function test_argument_helpers(): void {
		$this->assertSame( '/?a=1&b=2', EditionUrls::without_arg( '/?a=1&edition=de&b=2' ) );
		$this->assertSame( '/?b=2', EditionUrls::without_arg( '/?edition=de&b=2' ) );
		$this->assertSame( '/', EditionUrls::without_arg( '/?edition=de' ) );
		$this->assertSame( '/?author=9', EditionUrls::without_arg( '/?edition=de?author=9' ) );
		$this->assertSame( '/?a=1&author=9', EditionUrls::without_arg( '/?a=1&edition=de?author=9' ) );
		$this->assertSame( '/?a=1&edition=de#x', EditionUrls::with_arg( '/?a=1#x', 'de' ) );
		$this->assertSame( '/blog', EditionUrls::path_of( 'https://example.org/blog?x=1' ) );
		$this->assertTrue( EditionUrls::is_pretty_structure( '/%postname%/' ) );
		$this->assertFalse( EditionUrls::is_pretty_structure( '/index.php/%postname%/' ) );
		$this->assertFalse( EditionUrls::is_pretty_structure( '' ) );
	}
}
