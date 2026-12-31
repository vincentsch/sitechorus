<?php
/**
 * Updates after a change around the texts of an original.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\Baseline;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\KnownMarkup;
use SiteChorus\Sync\MarkupChanges;
use SiteChorus\Sync\Outline;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Planner;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * What the original changed without a text comes along with an update, and
 * what a person changed in the translation stays theirs.
 */
final class PlannerMarkupTest extends TestCase {

	/**
	 * An original with a heading, a paragraph, a code block, an image
	 * without an alternative text, a section and a ruler.
	 */
	private const ORIGINAL = <<<'HTML'
<!-- wp:heading -->
<h2 class="wp-block-heading">Install the pump</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Run this first.</p>
<!-- /wp:paragraph -->

<!-- wp:code -->
<pre class="wp-block-code"><code># Get the pump
pump install
  --now</code></pre>
<!-- /wp:code -->

<!-- wp:image -->
<figure class="wp-block-image"><img src="https://garden.example/pump.jpg" alt=""/></figure>
<!-- /wp:image -->

<!-- wp:group {"className":"wide"} -->
<div class="wp-block-group wide"><!-- wp:paragraph -->
<p>Then water the beans.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Wait for a day.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:separator -->
<hr class="wp-block-separator"/>
<!-- /wp:separator -->

<!-- wp:paragraph -->
<p>That is all.</p>
<!-- /wp:paragraph -->
HTML;

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * Edit the original, update the translation and compare it.
	 *
	 * @param array<string,string> $edits    Replacements in the original.
	 * @param array<string,string> $by_hand  Replacements a person made in the translation.
	 * @param array<string,string> $expected Replacements the update makes in the translation; the original's when left out.
	 * @param string               $original The original.
	 * @param ContentFormat        $format   Its format.
	 * @return Plan
	 */
	private function update( array $edits, array $by_hand = array(), ?array $expected = null, string $original = self::ORIGINAL, ContentFormat $format = ContentFormat::Blocks ): Plan {
		$before  = SyncFixtures::post( 'Pump', $original, $format );
		$after   = SyncFixtures::post( 'Pump', self::replaced( $original, $edits ), $format );
		$content = self::replaced( SyncFixtures::german( $before )->content()->content, $by_hand );
		$result  = SyncFixtures::update( $before, $after, SyncFixtures::post( 'DE Pump', $content, $format ) );

		$this->assertSame( self::replaced( $content, $expected ?? $edits ), $result['content'] );
		$this->assertSame( array(), $result['plan']->translate, 'Nothing is translated for it.' );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );

		return $result['plan'];
	}

	/**
	 * A text with replacements, each of which is in it once.
	 *
	 * @param string               $text  Text.
	 * @param array<string,string> $edits Replacements.
	 * @return string
	 */
	private static function replaced( string $text, array $edits ): string {
		foreach ( $edits as $from => $to ) {
			self::assertSame( 1, substr_count( $text, $from ), $from );
			$text = str_replace( $from, $to, $text );
		}

		return $text;
	}

	/**
	 * What a plan carries over.
	 *
	 * @param Plan $plan Plan.
	 * @return list<string>
	 */
	private static function carried( Plan $plan ): array {
		return array_map( static fn ( array $change ): string => $change['change'] . ' ' . $change['what'], $plan->markup );
	}

	public function test_a_changed_code_block_comes_along(): void {
		$plan = $this->update( array( 'pump install' => 'pump install --all' ) );

		$this->assertSame( array( 'changed code' ), self::carried( $plan ) );
	}

	/**
	 * The baseline of a new translation WordPress took HTML from is about
	 * the original without it (`LostHtml`), so the embed is new to it.
	 */
	public function test_what_wordpress_took_from_a_new_translation_comes_back(): void {
		$rest  = "<!-- wp:html -->\n\n<!-- /wp:html -->";
		$embed = "<!-- wp:html -->\n<iframe src=\"https://maps.example/garden\"></iframe>\n<!-- /wp:html -->";
		$saved = str_replace( "<!-- wp:code -->\n", "$rest\n\n<!-- wp:code -->\n", self::ORIGINAL );

		$this->update( array( $rest => $embed ), original: $saved );

		// Also when a person removed the empty block it left.
		$plan = $this->update( array( $rest => $embed ), array( "$rest\n\n" => '' ), array( "<!-- wp:code -->\n" => "$embed\n\n<!-- wp:code -->\n" ), $saved );
		$this->assertSame( array( 'added other' ), self::carried( $plan ) );

		// Another block that a person removed stays removed, whatever the original has there now.
		$ruler = "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->\n\n";
		$this->update( array( 'class="wp-block-separator"' => 'class="wp-block-separator is-style-dots"' ), array( $ruler => '' ), array(), $saved );
	}

	public function test_an_exchanged_image_comes_along(): void {
		$plan = $this->update( array( 'pump.jpg' => 'new-pump.jpg' ) );

		$this->assertSame( array( 'changed image' ), self::carried( $plan ) );
	}

	public function test_a_heading_level_and_the_class_of_a_section_come_along(): void {
		$plan = $this->update(
			array(
				'<!-- wp:heading -->'        => '<!-- wp:heading {"level":3} -->',
				'<h2 class'                  => '<h3 class',
				'</h2>'                      => '</h3>',
				'{"className":"wide"}'       => '{"className":"narrow"}',
				'class="wp-block-group wide' => 'class="wp-block-group narrow',
			)
		);

		$this->assertSame( array( 'changed layout', 'changed layout' ), self::carried( $plan ) );
	}

	public function test_a_removed_ruler_and_a_new_form_come_along(): void {
		$ruler = "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->\n\n";
		$form  = "<!-- wp:html -->\n<form action=\"/pump\"><input name=\"beans\"></form>\n<!-- /wp:html -->\n\n";
		$plan  = $this->update(
			array(
				$ruler                                   => '',
				'<!-- wp:group {"className":"wide"} -->' => $form . '<!-- wp:group {"className":"wide"} -->',
			)
		);

		$this->assertEqualsCanonicalizing( array( 'removed other', 'added other' ), self::carried( $plan ) );
	}

	public function test_a_section_that_lost_its_group_and_one_that_got_a_group(): void {
		$plan = $this->update(
			array(
				"<!-- wp:group {\"className\":\"wide\"} -->\n<div class=\"wp-block-group wide\">" => '',
				"</div>\n<!-- /wp:group -->" => '',
			)
		);

		$this->assertSame( array( 'removed layout' ), self::carried( $plan ) );

		$grouped = array(
			'<!-- wp:image -->'  => "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:image -->",
			'<!-- /wp:image -->' => "<!-- /wp:image --></div>\n<!-- /wp:group -->",
		);
		$this->assertEqualsCanonicalizing( array( 'added image', 'removed image' ), self::carried( $this->update( $grouped ) ) );
		$this->assertEqualsCanonicalizing( array( 'added image', 'removed image' ), self::carried( $this->update( array_flip( $grouped ), array(), null, self::replaced( self::ORIGINAL, $grouped ) ) ) );
	}

	public function test_a_code_block_goes_with_the_paragraph_it_belongs_to(): void {
		$steps  = "<p>First step.</p>\n<pre><code>pump on</code></pre>\n<p>Second step.</p>\n<pre><code>pump off</code></pre>\n<p>Third step.</p>";
		$before = SyncFixtures::post( 'Pump', $steps, ContentFormat::Html );
		$after  = SyncFixtures::post( 'Pump', "<p>Second step.</p>\n<pre><code>pump off</code></pre>\n<p>First step.</p>\n<pre><code>pump on</code></pre>\n<p>Third step.</p>", ContentFormat::Html );
		$result = SyncFixtures::update( $before, $after );

		$this->assertSame( "<p>DE Second step.</p>\n<pre><code>pump off</code></pre>\n<p>DE First step.</p>\n<pre><code>pump on</code></pre>\n<p>DE Third step.</p>", $result['content'] );
	}

	public function test_a_code_block_that_a_person_changed_stays(): void {
		$plan = $this->update( array( 'pump install' => 'pump install --all' ), array( '# Get the pump' => '# Pumpe holen' ), array() );

		$this->assertSame( array(), $plan->operations );
		$this->assertSame( array(), $plan->markup );
	}

	/**
	 * The original puts a group around a text and the code block after it. A
	 * person changed that code block in the translation, or added something.
	 */
	public function test_a_new_group_takes_in_what_a_person_changed(): void {
		$open  = "<!-- wp:group {\"className\":\"box\"} -->\n<div class=\"wp-block-group box\">";
		$close = "</div>\n<!-- /wp:group -->";
		$group = array(
			"<!-- wp:paragraph -->\n<p>Run this first." => "{$open}<!-- wp:paragraph -->\n<p>Run this first.",
			"  --now</code></pre>\n<!-- /wp:code -->"   => "  --now</code></pre>\n<!-- /wp:code -->{$close}",
		);
		$there = array(
			"<!-- wp:paragraph -->\n<p>DE Run this first." => "{$open}<!-- wp:paragraph -->\n<p>DE Run this first.",
		);

		$this->update( $group, array( '  --now' => '  --now # sofort' ), $there + array( "  --now # sofort</code></pre>\n<!-- /wp:code -->" => "  --now # sofort</code></pre>\n<!-- /wp:code -->{$close}" ) );
		$this->update( $group, array( '<p>DE That is all.</p>' => "<p>DE That is all.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>mein --befehl</code></pre>\n<!-- /wp:code -->\n\n<!-- wp:paragraph -->\n<p>Von mir.</p>" ), $there + array( "  --now</code></pre>\n<!-- /wp:code -->" => "  --now</code></pre>\n<!-- /wp:code -->{$close}" ) );
	}

	/**
	 * The group goes although a person put an image of their own into it, and
	 * a ruler they removed elsewhere stays away.
	 */
	public function test_a_group_that_went_leaves_what_a_person_put_there(): void {
		$open  = "<!-- wp:group {\"className\":\"wide\"} -->\n<div class=\"wp-block-group wide\">";
		$ruler = "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->\n\n";
		$gone  = array(
			$open                        => '',
			"</div>\n<!-- /wp:group -->" => '',
		);

		$this->update( $gone, array( $ruler => '' ) );

		$before = SyncFixtures::post( 'Pump', self::ORIGINAL, ContentFormat::Blocks );
		$own    = "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/mein.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->";
		$german = self::replaced( SyncFixtures::german( $before )->content()->content, array( "<!-- wp:paragraph -->\n<p>DE Wait for a day." => "$own\n\n<!-- wp:paragraph -->\n<p>DE Wait for a day." ) );
		$result = SyncFixtures::update( $before, SyncFixtures::post( 'Pump', self::replaced( self::ORIGINAL, $gone ), ContentFormat::Blocks ), SyncFixtures::post( 'DE Pump', $german, ContentFormat::Blocks ) );

		$this->assertSame( 1, substr_count( $result['content'], $own ) );
		$this->assertSame( array() === $result['plan']->markup, $german === $result['content'], 'What an update announces it does.' );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	/**
	 * In classic text, a shortcode and the `<!--more-->` right after it are one unit.
	 */
	public function test_a_more_tag_beside_a_form_that_a_person_changed_is_there_once(): void {
		$form  = '[contact-form-7 id="5" title="Contact"]';
		$own   = array( $form => '[contact-form-7 id="7" title="Kontakt"]' );
		$apart = "<p>Intro.</p>\n$form\n<p>Middle.</p>\n<!--more-->\n<p>Last.</p>";
		$close = "<p>Intro.</p>\n$form\n<!--more-->\n<p>Middle.</p>\n<p>Last.</p>";

		foreach ( array( array( $apart, $close ), array( $close, $apart ) ) as list( $before, $after ) ) {
			$before  = SyncFixtures::post( 'Pump', $before, ContentFormat::Html );
			$content = self::replaced( SyncFixtures::german( $before )->content()->content, $own );
			$result  = SyncFixtures::update( $before, SyncFixtures::post( 'Pump', $after, ContentFormat::Html ), SyncFixtures::post( 'DE Pump', $content, ContentFormat::Html ) );

			$this->assertSame( array( 1, 1, 0 ), array( substr_count( $result['content'], '<!--more-->' ), substr_count( $result['content'], $own[ $form ] ), substr_count( $result['content'], $form ) ), $result['content'] );
		}
	}

	/**
	 * An image or a divider that the page has elsewhere is no reason to
	 * think that a person removed the new one.
	 */
	public function test_a_new_gallery_with_an_image_the_page_already_has_is_carried_over(): void {
		$image   = static fn ( int $id ): string => "<!-- wp:image {\"id\":$id} -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/$id.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->";
		$text    = static fn ( string $words ): string => "<!-- wp:paragraph -->\n<p>$words</p>\n<!-- /wp:paragraph -->";
		$gallery = "<!-- wp:gallery -->\n<figure class=\"wp-block-gallery has-nested-images\">" . $image( 1 ) . "\n\n" . $image( 2 ) . "</figure>\n<!-- /wp:gallery -->";
		$before  = SyncFixtures::post( 'Pump', implode( "\n\n", array( $text( 'One step.' ), $image( 1 ), $text( 'Two steps.' ) ) ), ContentFormat::Blocks );
		$after   = SyncFixtures::post( 'Pump', implode( "\n\n", array( $text( 'One step.' ), $image( 1 ), $text( 'Two steps.' ), $gallery ) ), ContentFormat::Blocks );

		$result = SyncFixtures::update( $before, $after );
		$this->assertSame( implode( "\n\n", array( $text( 'DE One step.' ), $image( 1 ), $text( 'DE Two steps.' ), $gallery ) ), $result['content'] );
		$this->assertTrue( $result['current'] );

		// A person removed the image from the translation: an update never brings it back, and the gallery comes without it.
		$german = SyncFixtures::post( 'DE Pump', implode( "\n\n", array( $text( 'DE One step.' ), $text( 'DE Two steps.' ) ) ), ContentFormat::Blocks );
		$result = SyncFixtures::update( $before, $after, $german );
		$this->assertSame( implode( "\n\n", array( $text( 'DE One step.' ), $text( 'DE Two steps.' ), str_replace( $image( 1 ) . "\n\n", '', $gallery ) ) ), $result['content'] );
		$this->assertTrue( $result['current'] );
	}

	public function test_an_image_and_a_class_of_a_person_stay(): void {
		$this->update(
			array(
				'pump.jpg'                   => 'new-pump.jpg',
				'{"className":"wide"}'       => '{"className":"narrow"}',
				'class="wp-block-group wide' => 'class="wp-block-group narrow',
			),
			array(
				'pump.jpg'                   => 'pumpe.jpg',
				'{"className":"wide"}'       => '{"className":"breit"}',
				'class="wp-block-group wide' => 'class="wp-block-group breit',
			),
			array()
		);
	}

	public function test_what_a_person_took_out_does_not_come_back(): void {
		$code = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code># Get the pump\npump install\n  --now</code></pre>\n<!-- /wp:code -->\n\n";
		$this->update( array( 'pump install' => 'pump install --all' ), array( $code => '' ), array() );

		$this->update(
			array( 'pump.jpg' => 'new-pump.jpg' ),
			array(
				"<!-- wp:group {\"className\":\"wide\"} -->\n<div class=\"wp-block-group wide\">" => '',
				"</div>\n<!-- /wp:group -->" => '',
			)
		);
	}

	/**
	 * The state after a change of the code block.
	 *
	 * @param Baseline|null $baseline Baseline, null for the usual one.
	 * @param string        $title    Title of the original now.
	 * @return SyncState
	 */
	private static function changed( ?Baseline $baseline = null, string $title = 'Pump' ): SyncState {
		$before = SyncFixtures::post( 'Pump', self::ORIGINAL, ContentFormat::Blocks );
		$german = SyncFixtures::german( $before );

		return SyncFixtures::state( SyncFixtures::post( $title, str_replace( 'pump install', 'pump install --all', self::ORIGINAL ), ContentFormat::Blocks ), $german, $baseline ?? SyncFixtures::baseline( $before, $german ) );
	}

	/**
	 * Changes of an original with an image.
	 *
	 * @return array<string,array{0:string,1:string,2:list<string>,3:int}> The original, how it is now, what changed outside the texts, and how many parts changed.
	 */
	public static function images(): array {
		$p     = static fn ( string $text ): string => "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->\n\n";
		$image = static fn ( string $file, string $alt = '' ): string => "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/$file.jpg\" alt=\"$alt\"/></figure>\n<!-- /wp:image -->\n\n";
		$quote = static fn ( string $text ): string => "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">" . rtrim( $p( $text ) ) . "</blockquote>\n<!-- /wp:quote -->\n\n";
		$media = static fn ( string $file, bool $right, string $text ): string => '<!-- wp:media-text {"mediaId":' . strlen( $file ) . ( $right ? ',"mediaPosition":"right"' : '' ) . "} -->\n<div class=\"wp-block-media-text\">" . implode( '', call_user_func( $right ? 'array_reverse' : 'array_values', array( "<figure class=\"wp-block-media-text__media\"><img src=\"https://garden.example/$file.jpg\" alt=\"The pump\"/></figure>", '<div class="wp-block-media-text__content">' . rtrim( $p( $text ) ) . '</div>' ) ) ) . "</div>\n<!-- /wp:media-text -->\n\n";
		$run   = 'Run this first.';
		$water = 'Then water the beans.';
		$hero  = static fn ( string $file ): string => "<!-- wp:acme/hero {\"mediaUrl\":\"https://garden.example/$file.jpg\"} -->\n" . rtrim( $p( $water ) ) . "\n<!-- /wp:acme/hero -->\n\n";

		return array(
			'replaced'                                  => array( $p( $run ) . $image( 'pump' ), $p( $run ) . $image( 'hose' ), array( 'changed image hose.jpg' ), 1 ),
			'replaced, with an alternative text'        => array( $p( $run ) . $image( 'pump', 'Pump' ), $p( $run ) . $image( 'hose', 'Pump' ), array( 'changed image hose.jpg' ), 1 ),
			'replaced by one without a text'            => array( $p( $run ) . $image( 'pump', 'Pump' ), $p( $run ) . $image( 'hose' ), array( 'added image hose.jpg' ), 2 ),
			'replaced, and a paragraph is a quote now'  => array( $p( $run ) . $image( 'pump' ) . $p( $water ), $p( $run ) . $image( 'hose' ) . $quote( $water ), array( 'added layout ' . $water, 'changed image hose.jpg' ), 1 ),
			'replaced beside a text'                    => array( $p( $run ) . $media( 'pump', false, $water ), $p( $run ) . $media( 'hoses', false, $water ), array( 'changed image hoses.jpg' ), 1 ),
			'replaced beside a text, on the other side' => array( $p( $run ) . $media( 'pump', false, $water ), $p( $run ) . $media( 'hoses', true, $water ), array( 'changed layout ' . $water, 'changed image hoses.jpg' ), 1 ),
			'on the other side'                         => array( $p( $run ) . $media( 'pump', false, $water ), $p( $run ) . $media( 'pump', true, $water ), array( 'changed layout ' . $water ), 1 ),
			'only in the settings of a block'           => array( $p( $run ) . $hero( 'pump' ), $p( $run ) . $hero( 'hose' ), array( 'changed layout ' . $water ), 1 ),
			'only moved, which its text says'           => array( $p( $run ) . $image( 'pump', 'Pump' ) . $p( $water ), $p( $run ) . $p( $water ) . $image( 'pump', 'Pump' ), array(), 0 ),
		);
	}

	/**
	 * What changed names every image that an update brings, whatever else changed with it.
	 *
	 * @dataProvider images
	 *
	 * @param string       $before   The original when it was translated.
	 * @param string       $after    The original now.
	 * @param list<string> $expected What changed outside the texts.
	 * @param int          $parts    How many parts changed.
	 */
	public function test_every_replaced_image_is_named( string $before, string $after, array $expected, int $parts ): void {
		$source = SyncFixtures::post( 'Pump', $before, ContentFormat::Blocks );
		$german = SyncFixtures::german( $source );
		$now    = SyncFixtures::post( 'Pump', $after, ContentFormat::Blocks );
		$state  = SyncFixtures::state( $now, $german, SyncFixtures::baseline( $source, $german ) );

		$this->assertSame( $expected, array_map( static fn ( array $change ): string => implode( ' ', $change ), $state->change_set()['markup'] ) );
		$this->assertSame( $parts, $state->changed_parts() );

		$result = SyncFixtures::update( $source, $now );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	public function test_a_translation_is_outdated_by_one_part_and_no_words(): void {
		$state = self::changed();

		$this->assertSame( SyncState::STATUS_OUTDATED, $state->status );
		$this->assertTrue( $state->needs_update );
		$this->assertSame( 1, $state->changed_parts() );
		$this->assertSame( 0, $state->words );
		$this->assertSame(
			array(
				array(
					'change' => MarkupChanges::CHANGED,
					'what'   => MarkupChanges::CODE,
					'about'  => '# Get the pump',
				),
			),
			$state->change_set()['markup']
		);
	}

	public function test_a_baseline_from_before_says_nothing_about_the_markup(): void {
		$before = SyncFixtures::post( 'Pump', self::ORIGINAL, ContentFormat::Blocks );
		$known  = SyncFixtures::baseline( $before, SyncFixtures::german( $before ) );
		$old    = SyncFixtures::wrap( $known->entries, markup: KnownMarkup::of( $before->content() ) );
		$state  = self::changed( $old );

		$this->assertSame( SyncState::STATUS_UP_TO_DATE, $state->status );
		$this->assertSame( array(), $state->markup );
	}

	public function test_an_update_of_some_parts_leaves_the_markup(): void {
		$state = self::changed( null, 'The pump' );

		foreach ( array(
			array( 'structure' => false ),
			array(
				'only'      => array( 'title' ),
				'structure' => false,
			),
		) as $options ) {
			$plan = ( new Planner() )->plan( $state, SyncFixtures::record(), '', $options );

			$this->assertSame( array( 'text' ), array_values( array_unique( array_column( $plan->operations, 'op' ) ) ) );
			$this->assertSame( array(), $plan->markup );
		}
	}

	public function test_a_plan_keeps_its_markup_when_it_is_stored(): void {
		$plan = ( new Planner() )->plan( self::changed(), SyncFixtures::record(), '' );
		$read = Plan::from_array( (array) json_decode( (string) json_encode( $plan->to_array() ), true ) );

		$this->assertEquals( $plan, $read );
	}

	public function test_an_outline_is_the_same_after_it_was_stored(): void {
		$post    = SyncFixtures::post( 'Pump', self::ORIGINAL, ContentFormat::Blocks );
		$outline = SyncFixtures::baseline( $post, SyncFixtures::german( $post ) )->markup?->outline;

		$this->assertInstanceOf( Outline::class, $outline );
		$this->assertCount( 5, $outline->parts );
		$this->assertCount( 1, $outline->around );
		$this->assertCount( 3, $outline->textless );
		$this->assertEquals( $outline, Outline::from_array( json_decode( (string) json_encode( $outline->to_array() ), true ) ) );
		$this->assertNull( Outline::from_array( null ) );
		$this->assertNull( Outline::from_array( array( 'parts' => 'x' ) ) );
	}

	/**
	 * Parts that a translation got since come into the outline where they
	 * stand, and the rest stays as it was.
	 */
	public function test_an_outline_takes_new_parts_in(): void {
		$old = new Outline(
			array(
				1 => 'p',
				2 => 'p',
			),
			array(
				array(
					'frame' => 'wide',
					'first' => 1,
					'last'  => 2,
				),
			),
			array()
		);
		$now = new Outline(
			array(
				4 => 'h2',
				1 => 'p-new',
				3 => 'li',
				2 => 'p',
			),
			array(
				array(
					'frame' => 'narrow',
					'first' => 1,
					'last'  => 2,
				),
				array(
					'frame' => 'ul',
					'first' => 3,
					'last'  => 3,
				),
			),
			array()
		);

		$taken = $old->with_new( $now );

		$this->assertSame(
			array(
				4 => 'h2',
				1 => 'p',
				3 => 'li',
				2 => 'p',
			),
			$taken->parts
		);
		$this->assertSame(
			array(
				4 => array(),
				1 => array( 'wide' ),
				3 => array( 'wide', 'ul' ),
				2 => array( 'wide' ),
			),
			$taken->chains()
		);
		$this->assertTrue( $taken->differs( $now ) );
		$this->assertFalse( $now->differs( $now ) );
	}
}
