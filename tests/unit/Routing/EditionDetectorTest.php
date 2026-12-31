<?php
/**
 * Request edition detection.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Routing;

use PHPUnit\Framework\TestCase;
use SiteChorus\Routing\EditionDetector;
use SiteChorus\Routing\RequestEdition;

final class EditionDetectorTest extends TestCase {

	private function detect( string $uri, string $host = 'example.org', bool $pretty = true, string $home = 'http://example.org' ): RequestEdition {
		$query = array();
		$parts = explode( '?', $uri, 2 );

		if ( isset( $parts[1] ) ) {
			parse_str( $parts[1], $query );
		}

		return EditionDetector::detect( EditionsFixture::document(), $home, $host, $uri, $query, $pretty );
	}

	public function test_a_matching_prefix_selects_its_edition(): void {
		$request = $this->detect( '/de/rye-bread/' );

		$this->assertSame( 'de', $request->edition );
		$this->assertSame( RequestEdition::PREFIX, $request->source );
		$this->assertTrue( $request->matched_address() );
	}

	public function test_prefixes_match_whole_segments_only(): void {
		$this->assertSame( 'de-at', $this->detect( '/de-at/' )->edition );
		$this->assertSame( 'en', $this->detect( '/deutsch/' )->edition );
		$this->assertSame( 'en', $this->detect( '/DE/' )->edition );
		$this->assertSame( 'en', $this->detect( '/blog/de/' )->edition );
	}

	public function test_no_prefix_means_the_main_edition(): void {
		$request = $this->detect( '/rye-bread/' );

		$this->assertSame( 'en', $request->edition );
		$this->assertSame( RequestEdition::MAIN, $request->source );
		$this->assertFalse( $request->at_home );
		$this->assertTrue( $this->detect( '/' )->at_home );
		$this->assertTrue( $this->detect( '/?s=bread' )->at_home );
	}

	public function test_a_prefix_wins_over_the_url_argument(): void {
		$this->assertSame( 'de', $this->detect( '/de/?edition=en' )->edition );
		$this->assertSame( 'de', $this->detect( '/de/?lang=fr' )->edition );
	}

	public function test_the_url_argument_selects_an_edition_without_a_prefix(): void {
		$request = $this->detect( '/?edition=de' );

		$this->assertSame( 'de', $request->edition );
		$this->assertSame( RequestEdition::QUERY, $request->source );
		$this->assertFalse( $request->matched_address() );
		$this->assertSame( 'de', $this->detect( '/?lang=de' )->edition );
		$this->assertSame( 'de', $this->detect( '/?edition=de&lang=fr' )->edition );
	}

	public function test_all_and_unknown_editions_never_select_a_request_edition(): void {
		$this->assertSame( RequestEdition::MAIN, $this->detect( '/?edition=all' )->source );
		$this->assertSame( RequestEdition::MAIN, $this->detect( '/?edition=xx' )->source );
		$this->assertSame( RequestEdition::MAIN, $this->detect( '/?edition[]=de' )->source );
	}

	public function test_plain_permalinks_use_the_url_argument_and_ignore_prefixes(): void {
		$this->assertSame( 'de', $this->detect( '/?p=12&edition=de', 'example.org', false )->edition );
		$this->assertSame( RequestEdition::MAIN, $this->detect( '/de/', 'example.org', false )->source );
	}

	public function test_a_domain_wins_over_prefix_and_argument(): void {
		$request = $this->detect( '/de/?edition=de', 'Example.FR:8080' );

		$this->assertSame( 'fr', $request->edition );
		$this->assertSame( RequestEdition::DOMAIN, $request->source );
	}

	public function test_core_rest_requests_ignore_the_url_argument(): void {
		$this->assertSame( RequestEdition::MAIN, $this->detect( '/wp-json/wp/v2/posts?edition=de' )->source );
		$this->assertSame( RequestEdition::MAIN, $this->detect( '/?rest_route=/wp/v2/posts&edition=de' )->source );
		$this->assertSame( 'de', $this->detect( '/de/wp-json/wp/v2/posts' )->edition );
		$this->assertSame( 'de', $this->detect( '/de/?rest_route=/wp/v2/posts' )->edition );
	}

	public function test_the_prefix_follows_the_home_path_of_a_subdirectory_install(): void {
		$request = $this->detect( '/blog/de/rye-bread/', 'example.org', true, 'http://example.org/blog' );

		$this->assertSame( 'de', $request->edition );
		$this->assertTrue( $this->detect( '/blog/', 'example.org', true, 'http://example.org/blog' )->at_home );
	}

	public function test_hidden_editions_are_detected_and_decided_later(): void {
		$this->assertSame( 'it', $this->detect( '/it/' )->edition );
	}
}
