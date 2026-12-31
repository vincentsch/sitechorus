<?php
/**
 * Placeholders in segment texts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Admin\Labels;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Placeholders;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Support\ServiceError;
use SiteChorus\Tests\Support\SegmentFixtures;

final class PlaceholdersTest extends TestCase {

	public function test_nested_inline_markup_survives_a_reordered_translation(): void {
		$content = $this->html( '<p>A <strong>very <em>bold</em></strong> idea.</p>' );

		$this->assertSame( 'A <1>very <2>bold</2></1> idea.', $content->segment( 'html/p' )?->text );
		$this->assertSame(
			'<p>Eine <strong><em>kühne</em> und sehr</strong> Idee.</p>',
			$content->rebuild( array( 'html/p' => 'Eine <1><2>kühne</2> und sehr</1> Idee.' ) )
		);
	}

	public function test_links_keep_every_attribute(): void {
		$link    = '<a href="https://garden.example/?a=1&amp;b=2" class="more" target="_blank" rel="noopener" data-track=\'yes\'>';
		$content = $this->html( '<p>Read ' . $link . 'the guide</a> first.</p>' );

		$this->assertSame( 'Read <1>the guide</1> first.', $content->segment( 'html/p' )?->text );
		$this->assertSame( '<p>Lies zuerst ' . $link . 'die Anleitung</a>.</p>', $content->rebuild( array( 'html/p' => 'Lies zuerst <1>die Anleitung</1>.' ) ) );
	}

	public function test_adjacent_placeholders_stay_apart(): void {
		$content = $this->html( '<p><b>Sun</b><i>rain</i><br>wind</p>' );

		$this->assertSame( '<1>Sun</1><2>rain</2><3/>wind', $content->segment( 'html/p' )?->text );
		$this->assertSame( '<p><i>Regen</i><b>Sonne</b><br>Wind</p>', $content->rebuild( array( 'html/p' => '<2>Regen</2><1>Sonne</1><3/>Wind' ) ) );
	}

	public function test_shortcodes_urls_and_code_come_back_unchanged(): void {
		$html    = '<p>Use [gallery ids="1,2"] or https://garden.example/x?y=1 and <code>sow --deep</code>, ask beds@garden.example.</p>';
		$content = $this->html( $html );

		$this->assertSame( 'Use <1/> or <2/> and <3/>, ask <4/>.', $content->segment( 'html/p' )?->text );
		$this->assertSame(
			'<p>Frag beds@garden.example: nimm <code>sow --deep</code>, https://garden.example/x?y=1 oder [gallery ids="1,2"].</p>',
			$content->rebuild( array( 'html/p' => 'Frag <4/>: nimm <3/>, <2/> oder <1/>.' ) )
		);

		$markdown = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( 'See `x = 1`, https://garden.example/a_b and [the plan](/plan "Plan") [gallery] [sic].' );

		$this->assertSame( 'See <1/>, <2/> and <3>the plan</3> <4/> [sic].', $markdown->segment( 'md/0/p' )?->text );
		$this->assertSame(
			'Siehe [den Plan](/plan "Plan"), `x = 1` und https://garden.example/a_b [gallery] \\[sic\\].',
			$markdown->rebuild( array( 'md/0/p' => 'Siehe <3>den Plan</3>, <1/> und <2/> <4/> [sic].' ) )
		);
	}

	/**
	 * Broken placeholder texts and the problem each one reports.
	 *
	 * @return array<string,array{string,list<array{problem:string,placeholder:string}>}>
	 */
	public static function broken(): array {
		return array(
			'missing'    => array(
				'Ein <1>Link</1> und Text',
				array(
					array(
						'problem'     => 'missing',
						'placeholder' => '<2/>',
					),
				),
			),
			'extra'      => array(
				'Ein <1>Link</1> <2/> und <2/> <3/>',
				array(
					array(
						'problem'     => 'extra',
						'placeholder' => '<2/>',
					),
					array(
						'problem'     => 'extra',
						'placeholder' => '<3/>',
					),
				),
			),
			'renumbered' => array(
				'Ein <3>Link</3> und <2/>',
				array(
					array(
						'problem'     => 'extra',
						'placeholder' => '<3>',
					),
					array(
						'problem'     => 'extra',
						'placeholder' => '</3>',
					),
					array(
						'problem'     => 'missing',
						'placeholder' => '<1>',
					),
					array(
						'problem'     => 'missing',
						'placeholder' => '</1>',
					),
				),
			),
			'crossed'    => array(
				'<1>Ein <2/> Link',
				array(
					array(
						'problem'     => 'missing',
						'placeholder' => '</1>',
					),
				),
			),
			'a lone end' => array(
				'Ein </1>Link<1> <2/>',
				array(
					array(
						'problem'     => 'crossed',
						'placeholder' => '</1>',
					),
				),
			),
			'self-close' => array(
				'Ein <1/> Link <2/>',
				array(
					array(
						'problem'     => 'extra',
						'placeholder' => '<1/>',
					),
					array(
						'problem'     => 'missing',
						'placeholder' => '<1>',
					),
					array(
						'problem'     => 'missing',
						'placeholder' => '</1>',
					),
				),
			),
		);
	}

	/**
	 * @dataProvider broken
	 *
	 * @param string                                             $text     Translation.
	 * @param list<array{problem:string,placeholder:string}> $problems Expected problems.
	 */
	public function test_broken_placeholders_are_refused( string $text, array $problems ): void {
		$content = $this->html( '<p>A <a href="/x">link</a> and <code>text</code></p>' );

		try {
			$content->rebuild( array( 'html/p' => $text ) );
			$this->fail( 'The text was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_placeholder_mismatch', $error->error_code );
			$this->assertSame( 'html/p', $error->details['key'] );
			$this->assertSame( $problems, $error->details['problems'] );
			$this->assertStringContainsString( '<1> </1> <2/>', $error->getMessage() );
		}
	}

	public function test_a_checklist_item_keeps_its_checkbox_as_a_single_marker(): void {
		$content = $this->html( '<ul><li><input disabled type="checkbox"> Item</li></ul>' );
		$part    = $content->segment( 'html/li' );

		$this->assertNotNull( $part );
		$this->assertSame( '<1/> Item', $part->text );
		$this->assertSame( array(), Placeholders::problems( $part, '<1/> Punkt' ) );
		$this->assertSame( '<ul><li><input disabled type="checkbox"> Punkt</li></ul>', $content->rebuild( array( 'html/li' => '<1/> Punkt' ) ) );
	}

	public function test_markers_in_a_text_for_a_part_without_any_are_refused_naming_that_part(): void {
		// The part a check is given, such as a translation's part that lost its checkbox.
		$content = $this->html( '<ul><li> Item</li></ul>' );

		try {
			$content->rebuild( array( 'html/li' => '<1/> Punkt' ) );
			$this->fail( 'The text was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_placeholder_mismatch', $error->error_code );
			$this->assertSame( 'The text for part "html/li" has markers such as <1>, but the part has none. Remove them.', $error->getMessage() );
		}
	}

	public function test_crossed_pairs_are_refused(): void {
		$content = $this->html( '<p><b>Sun</b> and <i>rain</i></p>' );

		try {
			$content->rebuild( array( 'html/p' => '<1>Sonne <2>und</1> Regen</2>' ) );
			$this->fail( 'The text was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame(
				array(
					array(
						'problem'     => 'crossed',
						'placeholder' => '</1>',
					),
				),
				$error->details['problems']
			);
		}
	}

	public function test_a_slug_longer_than_two_hundred_characters_is_refused(): void {
		$slug = PostSegmenter::plain_field( 'watering-tomatoes', 'slug', Segment::KIND_SLUG, PostSegmenter::SLUG_LENGTH );

		$this->assertSame( 200, $slug->segment( 'slug' )?->max_length );
		$this->assertSame( str_repeat( 'a', 200 ), $slug->rebuild( array( 'slug' => str_repeat( 'a', 200 ) ) ) );

		try {
			$slug->rebuild( array( 'slug' => str_repeat( 'a', 201 ) ) );
			$this->fail( 'The slug was accepted.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_text_too_long', $error->error_code );
			$this->assertSame( 200, $error->details['max_length'] );
			$this->assertSame( 201, $error->details['length'] );
		}
	}

	public function test_unquoted_attribute_values_get_quotes_so_text_cannot_add_attributes(): void {
		$content = $this->html( '<p>See <img src="a.jpg" alt=Cat> and <a href=/x title=Tip>this</a>.</p>' );

		$this->assertSame( 'Cat', $content->segment( 'html/img/@alt' )?->text );

		$rebuilt = $content->rebuild(
			array(
				'html/img/@alt' => 'Katze onerror=alert(1)',
				'html/a/@title' => 'Ein "guter" Tipp',
			)
		);

		$this->assertSame( '<p>See <img src="a.jpg" alt="Katze onerror=alert(1)"> and <a href=/x title="Ein &quot;guter&quot; Tipp">this</a>.</p>', $rebuilt );

		$again = $this->html( $rebuilt );
		$this->assertSame( 'Katze onerror=alert(1)', $again->segment( 'html/img/@alt' )?->text );
		$this->assertSame( 'Ein "guter" Tipp', $again->segment( 'html/a/@title' )?->text );
		$this->assertStringNotContainsString( ' onerror=alert', str_replace( 'alt="Katze onerror=alert(1)"', '', $rebuilt ) );
	}

	public function test_markdown_reference_links_keep_their_reference_when_the_text_changes(): void {
		$markdown = "Read [the guide][] and [the plan][p] or [the guide] and [nothing].\n\n[the guide]: /guide \"Guide\"\n[P]: /plan\n";
		$content  = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( $markdown );

		$this->assertSame( 'Read <1>the guide</1> and <2>the plan</2> or <3>the guide</3> and [nothing].', $content->segment( 'md/0/p' )?->text );
		$this->assertStringStartsWith(
			'Lies [die Anleitung][the guide] und [den Plan][p] oder [die Anleitung][the guide] und \\[nichts\\].',
			$content->rebuild( array( 'md/0/p' => 'Lies <1>die Anleitung</1> und <2>den Plan</2> oder <3>die Anleitung</3> und [nichts].' ) )
		);
		$this->assertSame( $markdown, $content->rebuild( $content->texts() ), 'Unchanged text keeps the original bytes.' );
	}

	public function test_a_changed_reference_definition_changes_the_hash(): void {
		$hash = static fn ( string $markdown ): string => (string) SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( $markdown )->segment( 'md/0/p' )?->hash;

		foreach ( array( 'Read [the guide][g].', 'Read [the guide][].', 'Read [the guide].' ) as $text ) {
			$label = str_contains( $text, '[g]' ) ? 'g' : 'the guide';

			$this->assertSame( $hash( "{$text}\n\n[{$label}]: /guide" ), $hash( "{$text}\n\n[{$label}]:   /guide  " ), $text );
			$this->assertNotSame( $hash( "{$text}\n\n[{$label}]: /guide" ), $hash( "{$text}\n\n[{$label}]: /other" ), $text );
		}
	}

	public function test_an_image_named_by_its_own_reference_keeps_its_text(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( "![Rye bread][] and ![A loaf](/loaf.jpg) here.\n\n[rye bread]: /rye.jpg\n" );

		$this->assertSame(
			array(
				'md/0/p'            => '<1/> and <2/> here.',
				'md/0/p/img/0/@alt' => 'A loaf',
			),
			$content->texts()
		);
	}

	public function test_what_markers_stand_for_is_named_in_plain_words(): void {
		$link    = $this->html( '<p>Read <a href="https://garden.example/guide">the guide</a> first.</p>' )->segment( 'html/p' );
		$bold    = $this->html( '<p>A <strong>bold</strong> and <em>quiet</em> idea.</p>' )->segment( 'html/p' );
		$breaks  = $this->html( '<p>Sun<br>rain<br/>wind</p>' )->segment( 'html/p' );
		$kept    = $this->html( '<p>Use [gallery ids="1,2"] and <code>sow --deep</code>.</p>' )->segment( 'html/p' );
		$mixed   = $this->html( '<p><b>Sun</b> and <a href="/rain">rain</a></p>' )->segment( 'html/p' );
		$nothing = $this->html( '<p>Plain words.</p>' )->segment( 'html/p' );

		$this->assertSame( Placeholder::KIND_LINK, Placeholders::kind_of( $link ) );
		$this->assertSame( Placeholder::KIND_FORMATTING, Placeholders::kind_of( $bold ) );
		$this->assertSame( Placeholder::KIND_LINE_BREAK, Placeholders::kind_of( $breaks ) );
		$this->assertSame( Placeholder::KIND_CONTENT, Placeholders::kind_of( $kept ) );
		$this->assertSame( '', Placeholders::kind_of( $mixed ), 'Several kinds: no one name.' );
		$this->assertSame( '', Placeholders::kind_of( $nothing ) );
		$this->assertSame( '', Placeholders::kind_of( null ) );

		$this->assertSame( 'A link in 1 part got lost in the translation.', Labels::lost_sentence( Placeholder::KIND_LINK, 1 ) );
		$this->assertSame( 'Links in 2 parts got lost in the translation.', Labels::lost_sentence( Placeholder::KIND_LINK, 2 ) );
		$this->assertSame( 'A line break in this part got lost in the translation.', Labels::lost_sentence( Placeholder::KIND_LINE_BREAK ) );
		$this->assertSame( 'Links or formatting in 3 parts got lost in the translation.', Labels::lost_sentence( '', 3 ) );

		foreach ( array( Placeholder::KIND_LINK, Placeholder::KIND_FORMATTING, Placeholder::KIND_LINE_BREAK, Placeholder::KIND_CONTENT, '' ) as $kind ) {
			foreach ( array( 0, 1, 2 ) as $parts ) {
				$this->assertStringNotContainsString( 'marker', Labels::lost_sentence( $kind, $parts ) );
			}
		}
	}

	public function test_markdown_inline_code_elements_are_protected_whole(): void {
		$content = SegmentFixtures::segmenter( ContentFormat::Markdown )->segment( 'Use <code>npm install</code> today, <kbd>Ctrl</kbd> and <CODE class="x">a <b>b</b></CODE>.' );

		$this->assertSame( 'Use <1/> today, <2>Ctrl</2> and <3/>.', $content->segment( 'md/0/p' )?->text );
		$this->assertSame(
			'Nutze heute <code>npm install</code>, <kbd>Strg</kbd> und <CODE class="x">a <b>b</b></CODE>.',
			$content->rebuild( array( 'md/0/p' => 'Nutze heute <1/>, <2>Strg</2> und <3/>.' ) )
		);
	}

	/**
	 * Segment classic HTML.
	 *
	 * @param string $html HTML.
	 * @return SegmentedContent
	 */
	private function html( string $html ): SegmentedContent {
		return SegmentFixtures::segmenter( ContentFormat::Html )->segment( $html );
	}
}
