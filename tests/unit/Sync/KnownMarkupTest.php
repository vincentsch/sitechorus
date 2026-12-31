<?php
/**
 * What a baseline keeps of the original's markup.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\KnownMarkup;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\ShownMedia;
use SiteChorus\Sync\UnitImages;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * Media, link addresses and the markup of units, as `UnitPairs` compares them.
 */
final class KnownMarkupTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * Classic content.
	 *
	 * @param string        $content Content.
	 * @param ContentFormat $format  Format.
	 * @return SegmentedContent
	 */
	private static function content( string $content, ContentFormat $format = ContentFormat::Html ): SegmentedContent {
		return SyncFixtures::post( 'Beans', $content, $format )->content();
	}

	/**
	 * The markup of the first unit of classic content.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function frame( string $content ): string {
		$segmented = self::content( $content );

		return $segmented->frame( $segmented->units()[0] );
	}

	public function test_it_keeps_what_is_around_the_texts(): void {
		$known = KnownMarkup::of( self::content( '<p class="lead">Pick <a href="/beans">beans</a>.</p><p><a href="/menu"><img src="/a.jpg" alt="Beans"></a></p>' ) );

		$this->assertSame( array( '/a.jpg', 'link:/menu' ), $known->media, 'A link in a text belongs to the text.' );
		$this->assertTrue( $known->has_frame( self::frame( '<p class="lead">Bohnen.</p>' ) ) );
		$this->assertFalse( $known->has_frame( self::frame( '<p>Bohnen.</p>' ) ) );
		$this->assertEquals( $known, KnownMarkup::from_array( json_decode( (string) wp_json_encode( $known->to_array() ), true ) ) );
	}

	public function test_the_fields_wordpress_took_html_from_are_kept_beside_what_an_earlier_version_reads(): void {
		$plain = KnownMarkup::of( self::content( '<p>Beans.</p>' ) );
		$known = KnownMarkup::of( self::content( '<p>Beans.</p>' ), lost: array( 'excerpt' => KnownMarkup::hash( '' ) ) );

		$this->assertSame( array( 'media', 'frames', 'outline' ), array_keys( $plain->to_array() ) );
		$this->assertSame( $plain->to_array(), array_diff_key( $known->to_array(), array( 'lost' => true ) ) );
		$this->assertEquals( $known, KnownMarkup::from_array( json_decode( (string) wp_json_encode( $known->to_array() ), true ) ) );
	}

	public function test_what_the_original_had_before_counts_while_the_translation_still_has_it(): void {
		$first = KnownMarkup::of( self::content( '<p class="lead">Beans.</p><img src="/a.jpg" alt=""><img src="/b.jpg" alt="">' ) );
		$next  = KnownMarkup::of( self::content( '<p>Beans.</p><img src="/c.jpg" alt="">' ), self::content( '<p class="lead">Bohnen.</p><img src="/a.jpg" alt=""><img src="/own.jpg" alt="">' ), $first );

		$this->assertSame( array( '/c.jpg', '/a.jpg' ), $next->media, 'Neither the one that is gone from both nor the one a person put there.' );
		$this->assertTrue( $next->has_frame( self::frame( '<p class="lead">Bohnen.</p>' ) ) );
	}

	public function test_a_list_is_the_same_with_another_item(): void {
		$known = KnownMarkup::of( self::content( "<ul class=\"dots\">\n<li>One</li>\n<li>Two</li>\n</ul>" ) );
		$list  = self::content( "<ul class=\"dots\">\n<li>One</li>\n<li>Two</li>\n<li>Three</li>\n</ul>" );
		$quote = self::content( "> One\n>\n> Two\n", ContentFormat::Markdown );

		$this->assertTrue( $known->has_frame( $list->frame( $list->require_unit( 'html/ul' ) ) ) );
		$this->assertTrue( KnownMarkup::of( self::content( "> One\n", ContentFormat::Markdown ) )->has_frame( $quote->frame( $quote->require_unit( 'md/0' ) ) ) );
	}

	public function test_wordpress_s_own_way_to_write_a_tag_is_no_change(): void {
		$known = KnownMarkup::of( self::content( '<p><img src="/a.jpg" alt=""/></p>' ) );

		$this->assertTrue( $known->has_frame( self::frame( '<p><img src="/a.jpg" alt="" /></p>' ) ) );
		$this->assertFalse( $known->has_frame( self::frame( '<p><img src="/b.jpg" alt="" /></p>' ) ) );
	}

	public function test_a_stored_record_of_another_shape_is_none(): void {
		$this->assertNull( KnownMarkup::from_array( null ) );
		$this->assertNull( KnownMarkup::from_array( array( '/a.jpg' ) ) );
		$this->assertNull( KnownMarkup::from_array( array( 'media' => array( '/a.jpg' ) ) ) );
		$this->assertSame(
			array( '/a.jpg' ),
			KnownMarkup::from_array(
				array(
					'media'  => array( '/a.jpg', 5 ),
					'frames' => array(),
				)
			)?->media
		);
	}

	/**
	 * Markup and what it shows and links to.
	 *
	 * @return array<string,array{0:string,1:list<string>,2:list<string>}>
	 */
	public static function markup(): array {
		return array(
			'classic image with a link' => array( '<a href="/menu"><img src="/a.jpg"></a>', array( '/a.jpg' ), array( 'link:/menu' ) ),
			'address without quotes'    => array( '<a href=/menu>Menu</a>', array(), array( 'link:/menu' ) ),
			'Markdown'                  => array( '[![Beans](/a.jpg)](/menu)', array( '/a.jpg' ), array( 'link:/menu' ) ),
			'Markdown images alone'     => array( '![](/a.jpg) ![A \] b](/b.jpg)', array( '/a.jpg', '/b.jpg' ), array() ),
			'block without content'     => array( '<!-- wp:contact/form {"id":5} /-->', array( 'contact/form' ), array() ),
			'shortcode and ruler'       => array( '[gallery ids="2,7"]<hr>', array( '[gallery ids="2,7"]', 'hr' ), array() ),
			'cover'                     => array( '<!-- wp:cover {"url":"/a.jpg"} -->', array( '/a.jpg' ), array() ),
		);
	}

	/**
	 * Media and links are found in every format.
	 *
	 * @dataProvider markup
	 *
	 * @param string   $markup Markup.
	 * @param string[] $media  Its media.
	 * @param string[] $links  Its links.
	 */
	public function test_media_and_links_are_found( string $markup, array $media, array $links ): void {
		$this->assertSame( $media, array_slice( ShownMedia::in( $markup ), 0, count( $media ) ) );
		$this->assertSame( $links, ShownMedia::links( $markup ) );
	}

	public function test_an_image_written_into_the_content_is_kept_as_a_hash(): void {
		$name = ShownMedia::in( '<img src="data:image/png;base64,' . str_repeat( 'A', 5000 ) . '">' )[0];

		$this->assertStringStartsWith( 'sha256:', $name );
		$this->assertLessThan( 80, strlen( $name ) );
	}

	/**
	 * Images, and the same with an alternative text written into them.
	 *
	 * @return array<string,array{0:ContentFormat,1:string,2:string}>
	 */
	public static function images(): array {
		return array(
			'empty'                       => array( ContentFormat::Html, '<p><img src="/a.jpg" alt=""></p>', '<p><img src="/a.jpg" alt="Beans"></p>' ),
			'single quotes'               => array( ContentFormat::Html, "<p><img alt='' src='/a.jpg'></p>", "<p><img alt='Beans' src='/a.jpg'></p>" ),
			'without a value'             => array( ContentFormat::Html, '<p><img alt src="/a.jpg"></p>', '<p><img alt="Beans" src="/a.jpg"></p>' ),
			'none'                        => array( ContentFormat::Html, '<p><img src="/a.jpg"/></p>', '<p><img alt="Beans" src="/a.jpg"/></p>' ),
			'the word in another text'    => array( ContentFormat::Html, '<p><img data-alt="x" class="no alt here" src="/a.jpg" alt=""></p>', '<p><img data-alt="x" class="no alt here" src="/a.jpg" alt="Beans"></p>' ),
			'a larger sign in an address' => array( ContentFormat::Html, '<p><img src="/a.jpg?b>c" alt=""></p>', '<p><img src="/a.jpg?b>c" alt="Beans"></p>' ),
			'Markdown'                    => array( ContentFormat::Markdown, '![](/a.jpg)', '![Beans](/a.jpg)' ),
		);
	}

	/**
	 * The alternative text goes where it belongs.
	 *
	 * @dataProvider images
	 *
	 * @param ContentFormat $format   Format.
	 * @param string        $before   Image without an alternative text.
	 * @param string        $expected The same with one.
	 */
	public function test_an_alternative_text_goes_into_its_image( ContentFormat $format, string $before, string $expected ): void {
		$content = self::content( $before, $format );
		$images  = UnitImages::of( $content, $content->units()[0] );

		$this->assertCount( 1, $images );
		$this->assertSame( $expected, substr( $before, 0, $images[0]['from'] ) . $images[0]['opens'] . 'Beans' . $images[0]['closes'] . substr( $before, $images[0]['to'] ) );
	}

	public function test_only_a_richer_format_is_taken_over(): void {
		$this->assertTrue( ContentFormat::Blocks->is_richer_than( ContentFormat::Html ) );
		$this->assertTrue( ContentFormat::LiveCanvas->is_richer_than( ContentFormat::Markdown ) );
		$this->assertFalse( ContentFormat::Html->is_richer_than( ContentFormat::Markdown ) );
		$this->assertFalse( ContentFormat::Html->is_richer_than( ContentFormat::Blocks ) );
		$this->assertFalse( ContentFormat::Blocks->is_richer_than( ContentFormat::Blocks ) );
	}
}
