<?php
/**
 * Segment hashes.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Tests\Support\SegmentFixtures;

final class HashTest extends TestCase {

	public function test_hashes_are_sha256_over_normalised_text(): void {
		$this->assertMatchesRegularExpression( '/^sha256:[0-9a-f]{64}$/', SegmentHash::of( 'Text' ) );
		$this->assertSame( SegmentHash::of( "Café  au\n lait " ), SegmentHash::of( "Cafe\u{0301} au lait" ), 'NFC and collapsed whitespace.' );
		$this->assertNotSame( SegmentHash::of( 'Café' ), SegmentHash::of( 'Cafe' ) );
	}

	public function test_text_and_link_target_changes_change_the_hash_and_whitespace_does_not(): void {
		$hash = static fn ( string $html ): string => (string) SegmentFixtures::segmenter( ContentFormat::Html )->segment( $html )->segment( 'html/p' )?->hash;
		$base = $hash( '<p>Water in the <a href="/morning">morning</a>.</p>' );

		$this->assertSame( $base, $hash( "<p>Water  in the\n<a  href=\"/morning\">morning</a>.</p>" ) );
		$this->assertNotSame( $base, $hash( '<p>Water in the <a href="/evening">morning</a>.</p>' ), 'A changed link target counts as a change.' );
		$this->assertNotSame( $base, $hash( '<p>Water in the <a href="/morning">evening</a>.</p>' ) );
		$this->assertNotSame( $base, $hash( '<p>Water in the <em>morning</em>.</p>' ) );
	}

	public function test_a_changed_protected_shortcode_changes_the_hash(): void {
		$hash = static fn ( string $html ): string => (string) SegmentFixtures::segmenter( ContentFormat::Html )->segment( $html )->segment( 'html/p' )?->hash;

		$this->assertNotSame( $hash( '<p>See [gallery ids="1,2"] here.</p>' ), $hash( '<p>See [gallery ids="1,3"] here.</p>' ) );
	}

	public function test_an_image_text_changes_only_its_own_hash(): void {
		$before = SegmentFixtures::segmenter( ContentFormat::Html )->segment( '<p>Ripe <img src="/t.jpg" alt="A tomato"> now.</p>' );
		$after  = SegmentFixtures::segmenter( ContentFormat::Html )->segment( '<p>Ripe <img src="/t.jpg" alt="Two tomatoes"> now.</p>' );

		$this->assertSame( $before->segment( 'html/p' )?->hash, $after->segment( 'html/p' )?->hash );
		$this->assertNotSame( $before->segment( 'html/img/@alt' )?->hash, $after->segment( 'html/img/@alt' )?->hash );
	}

	public function test_markdown_link_targets_count_and_line_wrapping_does_not(): void {
		$hash = static fn ( string $markdown ): string => (string) SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( $markdown )->segment( 'md/0/p' )?->hash;
		$base = $hash( 'Read [the guide](/guide) first.' );

		$this->assertSame( $base, $hash( "Read [the guide](/guide)\nfirst." ) );
		$this->assertNotSame( $base, $hash( 'Read [the guide](/other) first.' ) );
	}
}
