<?php
/**
 * Which text becomes a segment.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\Unit;
use SiteChorus\Tests\Support\SegmentFixtures;

final class ExtractionTest extends TestCase {

	public function test_a_paragraph_block_yields_its_text_once(): void {
		$content = $this->blocks( '<!-- wp:paragraph --><p>Sow <em>radishes</em> every two weeks.</p><!-- /wp:paragraph -->' );

		$this->assertSame( array( 'blocks/0/p' => 'Sow <1>radishes</1> every two weeks.' ), $content->texts() );
		$this->assertSame( Segment::KIND_PARAGRAPH, $content->segment( 'blocks/0/p' )?->kind );
		$this->assertSame( 'blocks/0', $content->segment( 'blocks/0/p' )?->unit );
	}

	public function test_a_button_yields_its_text_once_and_never_its_address(): void {
		$content = $this->blocks(
			'<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"textColor":"white"} --><div class="wp-block-button"><a class="wp-block-button__link" href="https://garden.example/plan" target="_blank" rel="noreferrer noopener">Get the plan</a></div><!-- /wp:button --></div><!-- /wp:buttons -->'
		);

		$this->assertSame( array( 'blocks/0/0/text' => '<1>Get the plan</1>' ), $content->texts() );
		$this->assertSame( 'blocks/0/0', $content->segment( 'blocks/0/0/text' )?->unit );
	}

	public function test_an_image_yields_alt_and_caption_once_and_never_its_address_or_id(): void {
		$content = $this->blocks(
			'<!-- wp:image {"id":4127,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="https://garden.example/bed.jpg" alt="Ripe tomatoes" class="wp-image-4127"/><figcaption class="wp-element-caption">The bed in <a href="https://garden.example/august">August</a></figcaption></figure><!-- /wp:image -->'
		);

		$this->assertSame(
			array(
				'blocks/0/img/@alt'   => 'Ripe tomatoes',
				'blocks/0/figcaption' => 'The bed in <1>August</1>',
			),
			$content->texts()
		);
		$this->assertSame( Segment::KIND_IMAGE_TEXT, $content->segment( 'blocks/0/img/@alt' )?->kind );
		$this->assertSame( Segment::KIND_CAPTION, $content->segment( 'blocks/0/figcaption' )?->kind );
		$this->assertNoTextContains( $content, array( 'bed.jpg', '4127', 'garden.example' ) );
	}

	public function test_a_quote_with_paragraphs_yields_each_text_once(): void {
		$content = $this->blocks(
			"<!-- wp:quote --><blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Water the soil.</p>\n<!-- /wp:paragraph --><!-- wp:paragraph -->\n<p>Not the leaves.</p>\n<!-- /wp:paragraph --><cite>An old gardener</cite></blockquote><!-- /wp:quote -->"
		);

		$this->assertSame(
			array(
				'blocks/0/0/p'        => 'Water the soil.',
				'blocks/0/1/p'        => 'Not the leaves.',
				'blocks/0/blockquote' => '<1>An old gardener</1>',
			),
			$content->texts()
		);
	}

	public function test_a_classic_quote_and_a_nested_list_never_repeat_text(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Html )->segment(
			'<blockquote>Said once: <p>Water early.</p><p>Mulch well.</p></blockquote><ul><li>Beds<ul><li>Raised</li><li>Flat</li></ul></li><li>Paths</li></ul>'
		);

		$this->assertSame(
			array(
				'html/blockquote' => 'Said once:',
				'html/p/0'        => 'Water early.',
				'html/p/1'        => 'Mulch well.',
				'html/li/0'       => 'Beds',
				'html/li/1'       => 'Raised',
				'html/li/2'       => 'Flat',
				'html/li/3'       => 'Paths',
			),
			$content->texts()
		);
		$this->assertSame( Segment::KIND_QUOTE, $content->segment( 'html/p/0' )?->kind );
		$this->assertSame( 'html/ul/1', $content->unit( 'html/li/1' )?->container );
		$this->assertSame( 'html/li/0', $content->unit( 'html/ul/1' )?->container );
	}

	public function test_the_block_fixture_yields_every_text_exactly_once(): void {
		$content = SegmentFixtures::segmented( 'blocks-post.html' );
		$texts   = implode( "\n", array_map( static fn ( string $text ): string => (string) preg_replace( '#</?\d+/?>#', '', $text ), $content->texts() ) );

		foreach ( array( 'Watering', 'keep the leaves dry', 'long spout', 'Mulch made of straw', 'Spread it thinly', 'Top it up in July', 'Patience', 'Month', 'Litres per plant', 'June', 'Rough amounts', 'Water the soil', 'thank you', 'An old gardener', 'Download the watering plan', 'A bed of ripe tomatoes', 'The bed in late August', 'Search the garden notes', 'Find', 'Tomatoes, beans' ) as $phrase ) {
			$this->assertSame( 1, substr_count( $texts, $phrase ), $phrase );
		}

		$this->assertNoTextContains( $content, array( 'tomato-bed.jpg', '4127', 'water --litres', 'garden_calendar', 'Weather loads here', 'garden.example' ) );
		$this->assertArrayNotHasKey( 'blocks/7/@showLabel', $content->texts() );
	}

	public function test_classic_html_protects_shortcodes_urls_comments_and_forms_text(): void {
		$content = SegmentFixtures::segmented( 'classic-page.html' );

		$this->assertSame( '<1><2/> Our shed, painted last spring</1>', $content->segment( 'html/text/2' )?->text, 'The caption shortcode is translatable by default; its image is a placeholder.' );
		$this->assertSame( 'The green tool shed', $content->segment( 'html/img/@alt' )?->text );
		$this->assertSame( 'Find directions at <1/> or use the form: <2/>', $content->segment( 'html/p' )?->text );
		$this->assertSame( 'Your name', $content->segment( 'html/input/@placeholder' )?->text );
		$this->assertSame( 'We grow vegetables on a shared plot at the edge of town. Everyone is welcome on Saturdays.', $content->segment( 'html/text/0' )?->text );
		$this->assertNoTextContains( $content, array( 'more', 'contact-form-7', 'allotment.example' ) );
	}

	public function test_a_classic_text_with_windows_line_endings_is_read_paragraph_by_paragraph(): void {
		$content = SegmentFixtures::segmented( 'classic-crlf-post.html' );
		$unix    = SegmentFixtures::segmenter( ContentFormat::Html )->segment( str_replace( "\r\n", "\n", $content->content ) );

		$this->assertSame( array( 'html/text/0', 'html/text/1', 'html/text/2', 'html/h3', 'html/text/3', 'html/text/4' ), array_keys( $content->texts() ) );
		$this->assertStringStartsWith( 'We grow <1>tomatoes</1>', (string) $content->segment( 'html/text/1' )?->text );
		$this->assertSame(
			array_map( static fn ( Segment $segment ): string => $segment->hash, $unix->segments() ),
			array_map( static fn ( Segment $segment ): string => $segment->hash, $content->segments() ),
			'Saved with other line endings it is still the same text.'
		);

		// A translation written with "\n" is written in the text's own line endings, so it reads back as the same parts.
		$texts = array();

		foreach ( $content->texts() as $key => $text ) {
			$texts[ $key ] = 'DE ' . str_replace( "\r\n", "\n", $text );
		}

		$rebuilt = $content->rebuild( $texts );
		$again   = SegmentFixtures::segmenter( ContentFormat::Html )->segment( $rebuilt );

		$this->assertSame( 0, preg_match( '/(?<!\r)\n/', $rebuilt ), 'Only "\r\n" line breaks.' );
		$this->assertSame( array_keys( $content->texts() ), array_keys( $again->texts() ) );
		$this->assertSame( 'DE ' . $content->segment( 'html/text/1' )?->text, $again->segment( 'html/text/1' )?->text );

		// The same texts again leave every byte as it is.
		$this->assertSame( $rebuilt, $again->rebuild( $texts ) );
	}

	public function test_a_text_with_unix_line_endings_gets_new_line_breaks_as_unix_ones(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Html )->segment( "<p>One line</p>\n<p>Two</p>" );
		$rebuilt = $content->rebuild( array( 'html/p/0' => "Eine\r\nZeile" ) );

		$this->assertStringContainsString( "<p>Eine\nZeile</p>", $rebuilt );
	}

	public function test_livecanvas_structure_is_a_unit_and_never_a_text(): void {
		$content = SegmentFixtures::segmented( 'livecanvas-page.html' );

		$this->assertNoTextContains( $content, array( 'Intro section', 'Contact buttons', 'Leaf', 'lc_get_posts' ) );
		$this->assertSame( '<1>Book a garden walk</1>', $content->segment( 'html/text' )?->text );
		$this->assertSame( 'A gardener measuring a small yard', $content->segment( 'html/img/@alt' )?->text );

		// A section moves with everything in it.
		foreach ( $content->units() as $unit ) {
			$this->assertSame( str_contains( $unit->key, 'section' ), Unit::KIND_WRAPPER === $unit->kind && 'section' === $unit->name, $unit->key );
			$this->assertSame( array(), Unit::KIND_WRAPPER === $unit->kind ? $unit->segments : array(), 'Texts belong to the units inside.' );
		}

		// The same page as classic HTML would translate the section's title.
		$classic = SegmentFixtures::segmenter( ContentFormat::Html )->segment( $content->content );
		$this->assertSame( 'Intro section', $classic->segment( 'html/section/0/@title' )?->text );
	}

	public function test_markdown_never_translates_code_or_link_targets(): void {
		$content = SegmentFixtures::segmented( 'markdown-post.md' );

		$this->assertNoTextContains( $content, array( 'oven --preheat', 'indented code', 'proof --hours', 'the 1:1 starter rule', 'bakery.example', 'rye.jpg', '[guide]', '[ ]' ) );
		$this->assertSame( 'Bake it in a Dutch oven. The recipe follows <1>the guide by the bakery</1> and <2/>.', $content->segment( 'md/7/p' )?->text );
		$this->assertSame( 'A loaf of rye bread on a board', $content->segment( 'md/10/p/img/0/@alt' )?->text );
		$this->assertNull( $content->segment( 'md/10/p' ), 'An image alone is not a paragraph segment.' );
		$this->assertSame( 'A banneton (optional)', $content->segment( 'md/3/li/3' )?->text );
		$this->assertSame( 'If it smells of nail polish, feed it twice', $content->segment( 'md/3/li/2/1/li/0' )?->text );
		$this->assertSame( Segment::KIND_QUOTE, $content->segment( 'md/5/0/p' )?->kind );
		$this->assertSame( Segment::KIND_TABLE_CELL, $content->segment( 'md/6/tr/2/td/0' )?->kind );
		$this->assertSame( 'The starter should double in size.', $content->segment( 'md/12/p' )?->text );
	}

	public function test_what_githuber_md_shows_as_an_image_or_a_link_is_protected_whole(): void {
		$markdown = "See ![photo][p].\n[p]: /img.jpg\nMore about it[^1].\n[^1]: A *note*.\n\n![Anne] [p] and [the plan] [p].\n\n![A smile](/x.jpg \"A smile :)\") for you.\n\n%[Bread](/bread.jpg \"Hot bread\") at 5 % off.";
		$content  = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( $markdown );

		$this->assertSame(
			array(
				'md/0/p'            => 'See <1/>.',
				'md/0/p/img/0/@alt' => 'photo',
				'md/2/p'            => 'More about it<1/>.',
				'md/3/p'            => 'A <1>note</1>.',
				'md/4/p'            => '<1/> and <2>the plan</2>.',
				'md/4/p/img/0/@alt' => 'Anne',
				'md/5/p'            => '<1/> for you.',
				'md/5/p/img/0/@alt' => 'A smile',
				'md/6/p'            => '<1/> at 5 % off.',
				'md/6/p/img/0/@alt' => 'Bread',
			),
			$content->texts()
		);
		$this->assertSame(
			str_replace( array( 'See', 'Anne', 'the plan', 'for you' ), array( 'Siehe', 'Anna', 'der Plan', 'für dich' ), $markdown ),
			$content->rebuild(
				array(
					'md/0/p'            => 'Siehe <1/>.',
					'md/4/p'            => '<1/> and <2>der Plan</2>.',
					'md/4/p/img/0/@alt' => 'Anna',
					'md/5/p'            => '<1/> für dich.',
				)
			)
		);
	}

	public function test_references_are_read_with_windows_line_endings_too(): void {
		$markdown = "See [bread] and ![photo].\r\n\r\n[bread]: /article\r\n[photo]: /img.jpg \"A loaf\"\r\n";
		$content  = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( $markdown );

		$this->assertSame( array( 'md/0/p' => 'See <1>bread</1> and <2/>.' ), $content->texts() );
		$this->assertSame( str_replace( array( 'See', '[bread] ' ), array( 'Siehe', '[Brot][bread] ' ), $markdown ), $content->rebuild( array( 'md/0/p' => 'Siehe <1>Brot</1> and <2/>.' ) ) );
	}

	public function test_a_definition_in_a_block_of_code_defines_nothing(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( "See [bread].\n\n```\n[bread]: /article\n```\n\nAnd [rye].\n\n[rye]: /rye" );

		$this->assertSame(
			array(
				'md/0/p' => 'See [bread].',
				'md/2/p' => 'And <1>rye</1>.',
			),
			$content->texts()
		);
	}

	public function test_a_line_that_defines_no_address_is_text(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( "[Anna]: Hello there, reader!\n\n[plan]: </plan> \"The plan\"\n\n[plan] [unknown]" );

		$this->assertSame(
			array(
				'md/0/p' => '[Anna]: Hello there, reader!',
				'md/2/p' => '[plan] [unknown]',
			),
			$content->texts()
		);
	}

	public function test_text_that_is_only_protected_content_is_not_a_segment(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Html )->segment( "<p>[gallery ids=\"1,2\"]</p>\n<p>https://garden.example/</p>\n<p><code>x = 1</code> &nbsp; <!-- note --></p>\n<p>—</p>" );

		$this->assertSame( array(), $content->texts() );
	}

	public function test_text_that_reads_as_a_marker_is_protected(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Html )->segment( '<p>Type &lt;1&gt; to start.</p>' );

		$this->assertSame( 'Type <1/> to start.', $content->segment( 'html/p' )?->text, 'A literal marker in the text is protected, so it cannot be confused with a placeholder.' );
		$this->assertSame( '<p>Tippe &lt;1&gt; zum Start.</p>', $content->rebuild( array( 'html/p' => 'Tippe <1/> zum Start.' ) ) );
	}

	/**
	 * Segment block content.
	 *
	 * @param string $html Block content.
	 * @return SegmentedContent
	 */
	private function blocks( string $html ): SegmentedContent {
		return SegmentFixtures::segmenter( ContentFormat::Blocks )->segment( $html );
	}

	/**
	 * Assert that no segment text contains any of the needles.
	 *
	 * @param SegmentedContent $content Content.
	 * @param list<string>     $needles Needles.
	 */
	private function assertNoTextContains( SegmentedContent $content, array $needles ): void {
		foreach ( $content->segments() as $segment ) {
			foreach ( $needles as $needle ) {
				$this->assertStringNotContainsString( $needle, $segment->text, $segment->key );
			}
		}
	}
}
