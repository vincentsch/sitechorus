<?php
/**
 * The page the SEO check links to.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Seo;

use SiteChorus\Seo\SeoCheckFindings;
use SiteChorus\Seo\SeoCheckState;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class SeoCheckDocsTest extends TestCase {

	public function test_every_anchor_the_check_links_to_has_its_section(): void {
		$root = dirname( __DIR__, 3 );
		$page = (string) file_get_contents( $root . '/docs/seo-check.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the repository.

		// Anchors written out, as in the examples of the API's answers.
		$written = array();

		foreach ( array( 'src/Api/Routes.php', 'src/Seo/SeoCheck.php', 'src/Seo/SeoCheckFindings.php' ) as $file ) {
			$source = (string) file_get_contents( $root . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the repository.
			preg_match_all( '/seo-check\/#([a-z_]+)|\$docs \. \'([a-z_]+)\'/', $source, $found );
			$written = array_merge( $written, array_filter( $found[1] ), array_filter( $found[2] ) );
		}

		$this->assertNotSame( array(), $written, 'The examples are read.' );
		$anchors = array_merge( array_keys( SeoCheckFindings::CODES ), array( SeoCheckState::FAILED ), $written );

		foreach ( array_unique( $anchors ) as $anchor ) {
			$this->assertMatchesRegularExpression( '/^### `' . preg_quote( $anchor, '/' ) . '`$/m', $page, "docs/seo-check.md has a section for {$anchor}." );
		}

		// And no section for a code the check does not have.
		preg_match_all( '/^### `([a-z_]+)`$/m', $page, $sections );
		$this->assertEqualsCanonicalizing( array_values( array_unique( $anchors ) ), $sections[1] );
	}
}
