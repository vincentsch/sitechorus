<?php
/**
 * Terms as parts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\TermSegmenter;
use SiteChorus\Tests\Support\SegmentFixtures;

final class TermSegmenterTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_a_term_is_its_name_slug_and_description_paragraphs(): void {
		$term = $this->term( 'Garden &amp; Yard', 'garden', "<p>Everything about <strong>raised beds</strong>.</p>\n\n<p>See https://example.com for more.</p>" );

		$this->assertSame( array( 'name', 'slug', 'description/p/0', 'description/p/1' ), $this->keys( $term ) );

		$this->assertSame( Segment::KIND_TITLE, $term->segment( 'name' )?->kind );
		$this->assertSame( 'Garden & Yard', $term->segment( 'name' )?->text );
		$this->assertSame( Segment::KIND_SLUG, $term->segment( 'slug' )?->kind );
		$this->assertSame( 200, $term->segment( 'slug' )?->max_length );
		$this->assertSame( 'description', $term->segment( 'description/p/0' )?->field );
		$this->assertSame( 'Everything about <1>raised beds</1>.', $term->segment( 'description/p/0' )?->text );
		$this->assertSame( 'See <1/> for more.', $term->segment( 'description/p/1' )?->text );
	}

	public function test_a_plain_description_is_split_into_paragraphs_at_blank_lines(): void {
		$term = $this->term( 'Garden', 'garden', "First line.\n\nSecond line." );

		$this->assertSame( array( 'name', 'slug', 'description/text/0', 'description/text/1' ), $this->keys( $term ) );
		$this->assertSame( Segment::KIND_PARAGRAPH, $term->segment( 'description/text/0' )?->kind );
	}

	public function test_a_description_with_one_paragraph_has_a_key_without_a_number(): void {
		$this->assertSame( array( 'name', 'slug', 'description/p' ), $this->keys( $this->term( 'Garden', 'garden', '<p>All about beds.</p>' ) ) );
	}

	public function test_the_slug_is_left_out_unless_a_translation_is_created(): void {
		$term = ( new TermSegmenter( SegmentFixtures::protection() ) )->segment_fields( 7, 'Garden', 'garden', '', false );

		$this->assertSame( array( 'name' ), $this->keys( $term ) );
	}

	public function test_an_encoded_slug_is_read_as_text(): void {
		$term = $this->term( 'Gärten', 'g%c3%a4rten', '' );

		$this->assertSame( 'gärten', $term->segment( 'slug' )?->text );
	}

	public function test_rebuilding_changes_only_the_fields_of_the_parts_sent(): void {
		$term = $this->term( 'Garden', 'garden', '<p>All about <em>beds</em>.</p><p>And soil.</p>' );

		$changes = TermSegmenter::rebuild(
			$term,
			array(
				'name'            => 'Garten & Hof',
				'description/p/0' => 'Alles über <1>Beete</1>.',
			)
		);

		$this->assertSame(
			array(
				'name'        => 'Garten &amp; Hof',
				'description' => '<p>Alles über <em>Beete</em>.</p><p>And soil.</p>',
			),
			$changes
		);
		$this->assertSame( array(), TermSegmenter::rebuild( $term, array( 'name' => 'Garden' ) ) );
	}

	public function test_rebuilding_refuses_a_key_the_term_does_not_have(): void {
		$this->expectException( InvalidArgumentException::class );

		TermSegmenter::rebuild( $this->term( 'Garden', 'garden', '' ), array( 'title' => 'Garten' ) );
	}

	public function test_returned_parts_are_checked_against_the_term_as_for_posts(): void {
		$term   = $this->term( 'Garden', 'garden', '<p>All about <em>beds</em>.</p>' );
		$parsed = SegmentBatch::parse(
			$term,
			array(
				array(
					'key'  => 'name',
					'hash' => (string) $term->segment( 'name' )?->hash,
					'text' => 'Garten',
				),
				array(
					'key'  => 'description/p',
					'hash' => (string) $term->segment( 'description/p' )?->hash,
					'text' => 'Alles über Beete.',
				),
				array(
					'key'  => 'excerpt',
					'hash' => 'sha256:x',
					'text' => 'Nope',
				),
			)
		);

		$this->assertSame( array( 'name' => 'Garten' ), $parsed['accepted'] );
		$this->assertSame( array( 'sitechorus_placeholder_mismatch', 'sitechorus_unknown_segment' ), array_column( $parsed['rejected'], 'code' ) );
	}

	/**
	 * A segmented term.
	 *
	 * @param string $name        Name.
	 * @param string $slug        Slug.
	 * @param string $description Description.
	 * @return SegmentedPost
	 */
	private function term( string $name, string $slug, string $description ): SegmentedPost {
		return ( new TermSegmenter( SegmentFixtures::protection() ) )->segment_fields( 7, $name, $slug, $description );
	}

	/**
	 * Part keys in order.
	 *
	 * @param SegmentedPost $term Segmented term.
	 * @return list<string>
	 */
	private function keys( SegmentedPost $term ): array {
		return array_map( static fn ( Segment $segment ): string => $segment->key, $term->segments() );
	}
}
