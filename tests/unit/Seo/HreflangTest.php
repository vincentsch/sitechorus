<?php
/**
 * Which versions of a page hreflang lists.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Seo;

use PHPUnit\Framework\TestCase;
use SiteChorus\Seo\Alternate;
use SiteChorus\Seo\Hreflang;
use SiteChorus\Seo\IndexabilityVerdict;
use SiteChorus\Settings\Settings;
use SiteChorus\Tests\Unit\Routing\EditionsFixture;

final class HreflangTest extends TestCase {

	/**
	 * A version of a page.
	 *
	 * @param string      $edition Edition ID.
	 * @param string|null $reason  Reason it may not be indexed, null when it may.
	 * @param bool        $current Whether it is the page itself.
	 */
	private static function version( string $edition, ?string $reason = null, bool $current = false ): Alternate {
		return new Alternate(
			EditionsFixture::document()->get( $edition ),
			'https://example.test/' . $edition . '/',
			null === $reason ? IndexabilityVerdict::indexable() : IndexabilityVerdict::excluded( $reason ),
			$current
		);
	}

	/**
	 * Edition IDs of versions.
	 *
	 * @param list<Alternate> $versions Versions.
	 * @return list<string>
	 */
	private static function editions( array $versions ): array {
		return array_map( static fn ( Alternate $version ): string => $version->edition->id, $versions );
	}

	public function test_the_set_is_the_page_and_every_indexable_live_version(): void {
		$versions = array(
			self::version( 'en', null, true ),
			self::version( 'de' ),
			self::version( 'de-at', 'no_own_content' ),
			self::version( 'fr' ),
			self::version( 'it', 'hidden_edition' ),
		);

		$this->assertSame( array( 'en', 'de', 'fr' ), self::editions( Hreflang::set( $versions ) ) );
	}

	public function test_the_sets_of_a_group_are_reciprocal(): void {
		$english = Hreflang::set( array( self::version( 'en', null, true ), self::version( 'de' ), self::version( 'fr', 'seo_plugin' ) ) );
		$german  = Hreflang::set( array( self::version( 'en' ), self::version( 'de', null, true ), self::version( 'fr', 'seo_plugin' ) ) );

		$this->assertSame( self::editions( $english ), self::editions( $german ) );
	}

	public function test_there_is_no_set_without_an_indexable_page_or_counterpart(): void {
		$this->assertSame( array(), Hreflang::set( array( self::version( 'en', 'stand_in', true ), self::version( 'de' ) ) ) );
		$this->assertSame( array(), Hreflang::set( array( self::version( 'en', null, true ), self::version( 'de', 'not_published' ) ) ) );
		$this->assertSame( array(), Hreflang::set( array( self::version( 'en', null, true ) ) ) );
		$this->assertSame( array(), Hreflang::set( array( self::version( 'en' ), self::version( 'de' ) ) ) );
	}

	public function test_x_default_points_into_the_chosen_edition_when_its_version_is_in_the_set(): void {
		$set      = Hreflang::set( array( self::version( 'en', null, true ), self::version( 'de' ) ) );
		$document = EditionsFixture::document();

		$this->assertSame( 'en', Hreflang::x_default_edition( Settings::defaults(), $document ) );
		$this->assertSame( 'de', Hreflang::x_default_edition( Settings::defaults()->with_x_default( 'de' ), $document ) );
		$this->assertNull( Hreflang::x_default_edition( Settings::defaults()->with_x_default( 'none' ), $document ) );

		$this->assertSame( 'https://example.test/en/', Hreflang::x_default( $set, 'en' )?->url );
		$this->assertSame( 'https://example.test/de/', Hreflang::x_default( $set, 'de' )?->url );
		$this->assertNull( Hreflang::x_default( $set, 'fr' ) );
		$this->assertNull( Hreflang::x_default( $set, null ) );
		$this->assertNull( Hreflang::x_default( array(), 'en' ) );
	}

	public function test_versions_carry_their_language_tag_and_visibility(): void {
		$this->assertSame( 'de-at', self::version( 'de-at' )->hreflang() );
		$this->assertTrue( self::version( 'it', 'hidden_edition' )->hidden() );
		$this->assertFalse( self::version( 'de' )->hidden() );
	}
}
