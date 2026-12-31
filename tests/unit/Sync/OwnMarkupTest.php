<?php
/**
 * What a person changed around the texts of a translation.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\ImageSettings;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * An image exchanged for one in the language, a link to another page, an
 * alignment: an update of the texts leaves them as the person made them.
 */
final class OwnMarkupTest extends TestCase {

	private const A   = 'Pick the beans in the early morning.';
	private const B   = 'Store them in a paper bag.';
	private const NEW = 'Our opening hours changed: visit us on Sundays.';
	private const ALT = 'Red beans in a pot';

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text     Text.
	 * @param string $settings The block's settings, with a space after them.
	 * @return string
	 */
	private static function p( string $text, string $settings = '' ): string {
		return "<!-- wp:paragraph $settings-->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * An image block with a link around the image.
	 *
	 * @param string $alt     Alternative text.
	 * @param string $caption Caption.
	 * @return string
	 */
	private static function image( string $alt = '', string $caption = '' ): string {
		return "<!-- wp:image {\"id\":12} -->\n<figure class=\"wp-block-image\"><a href=\"/menu\"><img src=\"https://garden.example/beans.jpg\" alt=\"$alt\" class=\"wp-image-12\"/></a>" . ( '' === $caption ? '' : "<figcaption>$caption</figcaption>" ) . "</figure>\n<!-- /wp:image -->";
	}

	/**
	 * Originals before and after an edit, what a person changed in the
	 * translation before that, and the updated translation.
	 *
	 * @return array<string,array{0:ContentFormat,1:string,2:string,3:array<string,string>,4:string}>
	 */
	public static function updates(): array {
		$blocks   = ContentFormat::Blocks;
		$html     = ContentFormat::Html;
		$markdown = ContentFormat::Markdown;
		$a        = self::A;
		$b        = self::B;
		$new      = self::NEW;
		$alt      = self::ALT;
		$photo    = array( 'beans.jpg' => 'bohnen.jpg' );
		$link     = array( '"/menu"' => '"/de/karte"' );
		$both     = $photo + $link;
		$group    = static fn ( string ...$inner ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">" . implode( "\n\n", $inner ) . "</div>\n<!-- /wp:group -->";
		$items    = static fn ( string ...$texts ): string => "<!-- wp:list -->\n<ul>" . implode( "\n\n", array_map( static fn ( string $text ): string => "<!-- wp:list-item -->\n<li>$text</li>\n<!-- /wp:list-item -->", $texts ) ) . "</ul>\n<!-- /wp:list -->";
		$centred  = array( "<!-- wp:paragraph -->\n<p>DE $a" => "<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">DE $a" );
		$menu     = 'See <a href="/menu">the menu</a>.';

		return array(
			'image gets a text'                       => array( $blocks, self::p( $a ) . "\n\n" . self::image(), self::p( $a ) . "\n\n" . self::image( $alt ), $both, self::p( "DE $a" ) . "\n\n" . self::image( "NEW $alt" ) ),
			'text of an image rewritten'              => array( $blocks, self::p( $a ) . "\n\n" . self::image( $alt ), self::p( $a ) . "\n\n" . self::image( $new ), $both, self::p( "DE $a" ) . "\n\n" . self::image( "NEW $new" ) ),
			'text of an image removed'                => array( $blocks, self::image( $alt, $b ), self::image( '', $b ), $both, self::image( '', "DE $b" ) ),
			'caption rewritten'                       => array( $blocks, self::image( $alt, $b ), self::image( $alt, $new ), $both, self::image( "DE $alt", "NEW $new" ) ),
			'classic image gets a text'               => array( $html, "<p>$a</p>\n<p><a href=\"/menu\"><img src=\"/beans.jpg\" alt=\"\"></a></p>", "<p>$a</p>\n<p><a href=\"/menu\"><img src=\"/beans.jpg\" alt=\"$alt\"></a></p>", $both, "<p>DE $a</p>\n<p><a href=\"/menu\"><img src=\"/beans.jpg\" alt=\"NEW $alt\"></a></p>" ),
			'image without the attribute gets a text' => array( $html, "<p>$a</p>\n<p><img title=\"\" src=\"/beans.jpg\" /></p>", "<p>$a</p>\n<p><img title=\"\" alt=\"$alt\" src=\"/beans.jpg\" /></p>", $photo, "<p>DE $a</p>\n<p><img alt=\"NEW $alt\" title=\"\" src=\"/beans.jpg\" /></p>" ),
			'Markdown image gets a text'              => array( $markdown, "$a\n\n![](/beans.jpg)\n", "$a\n\n![$alt](/beans.jpg)\n", $photo, "DE $a\n\n![NEW $alt](/beans.jpg)\n" ),
			'Markdown image text with signs'          => array( $markdown, "$a\n\n![](/beans.jpg)\n", "$a\n\n![Jar no_1 *fresh* \]](/beans.jpg)\n", $photo, "DE $a\n\n![NEW Jar no_1 *fresh* \]](/beans.jpg)\n" ),
			'Markdown image text rewritten'           => array( $markdown, "$a\n\n![$alt](/beans.jpg)\n", "$a\n\n![$new](/beans.jpg)\n", $photo, "DE $a\n\n![NEW $new](/beans.jpg)\n" ),
			'paragraph rewritten'                     => array( $blocks, self::p( $a ) . "\n\n" . self::p( $b ), self::p( $new ) . "\n\n" . self::p( $b ), $centred, self::p( "NEW $new" ) . "\n\n" . self::p( "DE $b" ) ),
			'centred paragraph moved into a group'    => array( $blocks, self::p( $a ) . "\n\n" . $group( self::p( $b ) ), $group( self::p( $b ), self::p( $a ) ), $centred, $group( self::p( "DE $b" ), self::p( "DE $a" ) ) ),
			'linked image moved into a group'         => array( $blocks, self::image( $alt ) . "\n\n" . $group( self::p( $b ) ), $group( self::p( $b ), self::image( $alt ) ), $both, $group( self::p( "DE $b" ), self::image( "DE $alt" ) ) ),
			'list item gets a list of its own'        => array( $blocks, $items( $a, $menu ), $items( $a, $menu . $items( $new ) ), $link, $items( "DE $a", "DE $menu" . $items( "NEW $new" ) ) ),
			'Markdown list below a new item'          => array( $markdown, "- $a\n- See [the menu](/menu).\n", "- $new\n  - $a\n  - See [the menu](/menu).\n", array( '(/menu)' => '(/de/karte)' ), "- NEW $new\n  - DE $a\n  - DE See [the menu](/menu).\n" ),
			'Markdown quote in a new quote'           => array( $markdown, "$a\n\n> See [the menu](/menu)\n> on the wall.\n", "$a\n\n> $new\n>\n> > See [the menu](/menu)\n> > on the wall.\n", array( '(/menu)' => '(/de/karte)' ), "DE $a\n\n> NEW $new\n>\n> > DE See [the menu](/menu)\n> > on the wall.\n" ),
		);
	}

	/**
	 * An update leaves what a person changed.
	 *
	 * @dataProvider updates
	 *
	 * @param ContentFormat        $format   Format.
	 * @param string               $before   Original as translated.
	 * @param string               $after    Original as edited.
	 * @param array<string,string> $by_hand  What a person replaced in the translation.
	 * @param string               $expected The updated translation without that.
	 */
	public function test_an_update_leaves_what_a_person_changed( ContentFormat $format, string $before, string $after, array $by_hand, string $expected ): void {
		$original = SyncFixtures::post( 'Beans', $before, $format );
		$german   = strtr( SyncFixtures::german( $original )->content()->content, $by_hand );
		$result   = SyncFixtures::update( $original, SyncFixtures::post( 'Beans', $after, $format ), SyncFixtures::post( 'DE Beans', $german, $format ) );

		$this->assertNotSame( SyncFixtures::german( $original )->content()->content, $german );
		$this->assertSame( strtr( $expected, $by_hand + array( "<!-- wp:paragraph -->\n<p>NEW " => isset( $by_hand['beans.jpg'] ) || array() === preg_grep( '/align/', $by_hand ) ? "<!-- wp:paragraph -->\n<p>NEW " : "<!-- wp:paragraph {\"align\":\"center\"} -->\n<p class=\"has-text-align-center\">NEW " ) ), $result['content'] );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	public function test_an_image_a_person_chose_waits_with_a_caption_the_original_gets(): void {
		$before = SyncFixtures::post( 'Beans', self::image( self::ALT ), ContentFormat::Blocks );
		$german = SyncFixtures::post( 'DE Beans', str_replace( 'beans.jpg', 'bohnen.jpg', SyncFixtures::german( $before )->content()->content ), ContentFormat::Blocks );
		$result = SyncFixtures::update( $before, SyncFixtures::post( 'Beans', self::image( self::ALT, self::NEW ), ContentFormat::Blocks ), $german );

		$this->assertSame( $german->content()->content, $result['content'] );
		$this->assertFalse( $result['current'], 'The caption stays outstanding and is reported.' );
	}

	public function test_an_image_the_original_exchanged_is_exchanged_unless_a_person_did(): void {
		$before = SyncFixtures::post( 'Beans', self::image( self::ALT ), ContentFormat::Blocks );
		$after  = SyncFixtures::post( 'Beans', str_replace( 'beans.jpg', 'peas.jpg', self::image( self::NEW ) ), ContentFormat::Blocks );
		$own    = SyncFixtures::post( 'DE Beans', str_replace( 'beans.jpg', 'bohnen.jpg', SyncFixtures::german( $before )->content()->content ), ContentFormat::Blocks );

		$this->assertStringContainsString( 'peas.jpg" alt="NEW', SyncFixtures::update( $before, $after )['content'] );
		$this->assertStringContainsString( 'bohnen.jpg', SyncFixtures::update( $before, $after, $own )['content'] );
	}

	public function test_an_image_a_person_added_beside_a_removed_paragraph_stays(): void {
		$own    = str_replace( array( 'beans.jpg', '/menu' ), array( 'own.jpg', '/own' ), self::image() );
		$group  = static fn ( string ...$inner ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">" . implode( "\n\n", $inner ) . "</div>\n<!-- /wp:group -->";
		$before = SyncFixtures::post( 'Beans', self::p( self::A ) . "\n\n" . $group( self::p( self::B ) ), ContentFormat::Blocks );
		$after  = SyncFixtures::post( 'Beans', self::p( self::A ), ContentFormat::Blocks );
		$german = SyncFixtures::post( 'DE Beans', self::p( 'DE ' . self::A ) . "\n\n" . $group( self::p( 'DE ' . self::B ), $own ), ContentFormat::Blocks );

		$this->assertSame( self::p( 'DE ' . self::A ) . "\n\n" . $group( $own ), SyncFixtures::update( $before, $after, $german )['content'] );
		$this->assertSame( self::p( 'DE ' . self::A ), SyncFixtures::update( $before, $after )['content'], 'Without it the group goes too.' );
	}

	public function test_a_whole_page_laid_out_anew_keeps_what_a_person_changed(): void {
		$card   = static fn ( string $inner ): string => "<div class=\"card\">\n$inner\n</div>";
		$button = '<p><a class="btn" href="/menu">The menu</a></p>';
		$photo  = '<img src="/beans.jpg" alt="">';
		$before = SyncFixtures::post( 'Beans', $card( '<p>' . self::A . "</p>\n<p>" . self::B . "</p>\n$photo" ) . "\n<div class=\"row\">\n<h3>Water</h3>\n$button\n</div>", ContentFormat::LiveCanvas );
		$after  = SyncFixtures::post( 'Beans', "<div class=\"col\">\n<p>" . self::B . "</p>\n<h3>Water</h3>\n$button\n</div>\n<div class=\"body\">\n" . $card( $card( $photo . "\n<p>" . self::A . '</p>' ) ) . "\n</div>", ContentFormat::LiveCanvas );
		$german = SyncFixtures::post( 'DE Beans', strtr( SyncFixtures::german( $before )->content()->content, array( '/menu' => '/de/karte', '/beans.jpg' => '/bohnen.jpg', '<h3>' => '<h3 id="wasser">' ) ), ContentFormat::LiveCanvas ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One replacement.
		$result = SyncFixtures::update( $before, $after, $german );

		foreach ( array( 'href="/de/karte"', '"/bohnen.jpg"', '<h3 id="wasser">DE Water</h3>' ) as $own ) {
			$this->assertSame( 1, substr_count( $result['content'], $own ), $own );
		}

		$this->assertStringNotContainsString( '"/beans.jpg"', $result['content'] );
		$this->assertSame( array( 'DE ' . self::B, 'DE Water', 'DE <1>The menu</1>', 'DE ' . self::A ), self::texts( SyncFixtures::post( 'Beans', $result['content'], ContentFormat::LiveCanvas ) ) );
	}

	public function test_nothing_is_removed_before_the_new_texts_are_there(): void {
		$list   = "<!-- wp:list -->\n<ul><!-- wp:list-item -->\n<li>" . self::A . "</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->";
		$before = SyncFixtures::post( 'Beans', self::p( 'Water' ) . "\n\n" . self::p( self::A ), ContentFormat::Blocks );
		$after  = SyncFixtures::post( 'Beans', self::p( 'Water' ) . "\n\n" . $list, ContentFormat::Blocks );
		$german = SyncFixtures::german( $before );
		$plan   = SyncFixtures::update( $before, $after )['plan'];

		$this->assertContains( Plan::REMOVE, array_column( $plan->operations, 'op' ) );
		$this->assertSame( $german->content()->content, SyncFixtures::apply( $plan, $after, $german, $plan->translate )['content'] );
		$this->assertStringNotContainsString( '<p>DE ' . self::A, SyncFixtures::apply( $plan, $after, $german )['content'] );
	}

	/**
	 * A block with an image and a text side by side.
	 *
	 * @param int    $image Image.
	 * @param bool   $right Whether the image is on the right.
	 * @param string $text  Text.
	 * @param string $alt   Alternative text.
	 * @return string
	 */
	private static function media_text( int $image, bool $right, string $text, string $alt = self::ALT ): string {
		$media = "<figure class=\"wp-block-media-text__media\"><img src=\"https://garden.example/$image.jpg\" alt=\"$alt\" class=\"wp-image-$image\"/></figure>";
		$texts = '<div class="wp-block-media-text__content">' . self::p( $text ) . '</div>';

		return '<!-- wp:media-text {' . ( $right ? '"mediaPosition":"right",' : '' ) . "\"mediaId\":$image,\"mediaType\":\"image\"} -->\n<div class=\"wp-block-media-text" . ( $right ? ' has-media-on-the-right' : '' ) . '">' . ( $right ? $texts . $media : $media . $texts ) . "</div>\n<!-- /wp:media-text -->";
	}

	/**
	 * How the original changes a block with an image and a text.
	 *
	 * @return array<string,array{0:string,1:string}> The block now, and what the translation gets.
	 */
	public static function media_texts(): array {
		$own = 'DE ' . self::ALT;

		return array(
			'other side'               => array( self::media_text( 5, true, self::A ), self::media_text( 9, true, 'DE ' . self::A, $own ) ),
			'other side and new text'  => array( self::media_text( 5, true, self::NEW ), self::media_text( 9, true, 'NEW ' . self::NEW, $own ) ),
			'other side, other image'  => array( self::media_text( 7, true, self::A ), self::media_text( 9, true, 'DE ' . self::A, $own ) ),
			'new text, the same image' => array( self::media_text( 5, false, self::NEW ), self::media_text( 9, false, 'NEW ' . self::NEW, $own ) ),
		);
	}

	/**
	 * The block names its image in its settings too. With the settings of
	 * another image the editor calls it invalid.
	 *
	 * @dataProvider media_texts
	 *
	 * @param string $now      The original's block now.
	 * @param string $expected The translation's after the update.
	 */
	public function test_an_image_a_person_chose_stays_with_what_the_settings_say_about_it( string $now, string $expected ): void {
		$before = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . self::media_text( 5, false, self::A ), ContentFormat::Blocks );
		$german = strtr( SyncFixtures::german( $before )->content()->content, array( '"mediaId":5' => '"mediaId":9', '/5.jpg' => '/9.jpg', 'wp-image-5' => 'wp-image-9' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One replacement.
		$result = SyncFixtures::update( $before, SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . $now, ContentFormat::Blocks ), SyncFixtures::post( 'DE Beans', $german, ContentFormat::Blocks ) );

		$this->assertSame( self::p( 'DE ' . self::B ) . "\n\n" . $expected, $result['content'] );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	/**
	 * A paragraph and an image of its own inside a block with an image.
	 *
	 * @param string $outer Markup of the block (`media_text()`).
	 * @param string $image The image inside, by its number.
	 * @return string
	 */
	private static function with_image( string $outer, string $image ): string {
		return substr_replace( $outer, "\n\n<!-- wp:image {\"id\":$image} -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/$image.jpg\" alt=\"\" class=\"wp-image-$image\"/></figure>\n<!-- /wp:image -->", (int) strpos( $outer, '<!-- /wp:paragraph -->' ) + strlen( '<!-- /wp:paragraph -->' ), 0 );
	}

	/**
	 * What the settings and the images of the blocks with an image and a text name, in order.
	 *
	 * @param string $content Content.
	 * @return list<string>
	 */
	private static function named_images( string $content ): array {
		preg_match_all( '~"(?:mediaId|id)":(\d+)|/(\d+)\.jpg~', $content, $found, PREG_SET_ORDER );

		return array_map( static fn ( array $name ): string => '' === $name[1] ? $name[2] . '.jpg' : $name[1], $found );
	}

	public function test_a_block_names_its_own_image_not_the_one_a_person_chose_inside_it(): void {
		$before = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . self::with_image( self::media_text( 5, false, self::A, '' ), '30' ), ContentFormat::Blocks );
		$german = strtr(
			SyncFixtures::german( $before )->content()->content,
			array(
				'"id":30'     => '"id":31',
				'/30.jpg'     => '/31.jpg',
				'wp-image-30' => 'wp-image-31',
			)
		);

		foreach ( array( false, true ) as $right ) {
			$after  = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . self::with_image( self::media_text( 7, $right, self::A, '' ), '30' ), ContentFormat::Blocks );
			$result = SyncFixtures::update( $before, $after, SyncFixtures::post( 'DE Beans', $german, ContentFormat::Blocks ) );

			$this->assertSame( $right ? array( '7', '31', '31.jpg', '7.jpg' ) : array( '7', '7.jpg', '31', '31.jpg' ), self::named_images( $result['content'] ) );
			$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
		}
	}

	/**
	 * How the original changes around and in a block whose image it replaces.
	 *
	 * @return array<string,array{0:string,1:string,2:list<string>}> The original, how it is now, and the images named then.
	 */
	public static function replaced_images(): array {
		$a     = self::p( self::A );
		$b     = self::p( self::B );
		$old   = self::media_text( 5, false, 'Water', '' );
		$new   = self::media_text( 7, false, 'Water', '' );
		$other = self::media_text( 8, false, 'Soil', '' );
		$page  = static fn ( string ...$blocks ): string => implode( "\n\n", $blocks );
		$names = array( '7', '7.jpg', '8', '8.jpg' );

		return array(
			'nothing else'                      => array( $page( $a, $old, $b, $other ), $page( $a, $new, $b, $other ), $names ),
			'another text in it'                => array( $page( $a, $old, $b, $other ), $page( $a, self::media_text( 7, false, self::NEW, '' ), $b, $other ), $names ),
			'the paragraph above it goes below' => array( $page( $a, $old, $b, $other ), $page( $new, $a, $b, $other ), $names ),
			'the paragraph above it goes'       => array( $page( $a, $old, $b, $other ), $page( $new, $b, $other ), $names ),
			'a new paragraph above it'          => array( $page( $a, $old, $b, $other ), $page( $a, self::p( self::NEW ), $new, $b, $other ), $names ),
			'it goes to the end'                => array( $page( $a, $old, $b, $other ), $page( $a, $b, $other, $new ), array( '8', '8.jpg', '7', '7.jpg' ) ),
		);
	}

	/**
	 * A replaced image of a block arrives wherever the block stands now,
	 * also when a person exchanged another block's image.
	 *
	 * @dataProvider replaced_images
	 *
	 * @param string       $before   The original when it was translated.
	 * @param string       $after    The original now.
	 * @param list<string> $expected What the settings and images name.
	 */
	public function test_a_replaced_image_of_a_block_arrives_whatever_moved( string $before, string $after, array $expected ): void {
		$original = SyncFixtures::post( 'Beans', $before, ContentFormat::Blocks );
		$now      = SyncFixtures::post( 'Beans', $after, ContentFormat::Blocks );
		$german   = SyncFixtures::german( $original )->content()->content;
		$own      = strtr(
			$german,
			array(
				'"mediaId":8' => '"mediaId":9',
				'/8.jpg'      => '/9.jpg',
				'wp-image-8'  => 'wp-image-9',
			)
		);
		$plain    = SyncFixtures::update( $original, $now );
		$by_hand  = SyncFixtures::update( $original, $now, SyncFixtures::post( 'DE Beans', $own, ContentFormat::Blocks ) );

		$this->assertSame( $expected, self::named_images( $plain['content'] ) );
		$this->assertTrue( $plain['current'], 'Nothing is left for the next update.' );
		$this->assertSame( str_replace( '8', '9', $expected ), self::named_images( $by_hand['content'] ) );
		$this->assertTrue( $by_hand['current'], 'Nothing is left for the next update.' );
	}

	/**
	 * How the original replaces an image where a person changed something
	 * else, or another image that was the same.
	 *
	 * @return array<string,array{0:string,1:string,2:callable(string):string,3:list<string>}> The original, how it is now, what a person did, and the images named then.
	 */
	public static function images_beside_own_changes(): array {
		$page     = static fn ( string ...$blocks ): string => implode( "\n\n", $blocks );
		$group    = static fn ( string $inner ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">$inner</div>\n<!-- /wp:group -->";
		$a        = self::p( self::A );
		$old      = self::media_text( 5, false, 'Water', self::ALT );
		$bare     = self::media_text( 5, false, 'Water', '' );
		$other    = self::media_text( 5, false, 'Soil', '' );
		$to_7     = static fn ( string $block ): string => strtr(
			$block,
			array(
				'"mediaId":5' => '"mediaId":7',
				'/5.jpg'      => '/7.jpg',
				'wp-image-5'  => 'wp-image-7',
			)
		);
		$write    = static fn ( string $german ): string => str_replace( '__content">', '__content">' . self::p( 'Von mir.' ) . "\n\n", $german );
		$first    = static fn ( string $german ): string => (string) preg_replace( array( '~"mediaId":5~', '~/5\.jpg~', '~wp-image-5~' ), array( '"mediaId":9', '/9.jpg', 'wp-image-9' ), $german, 1 );
		$describe = static fn ( string $german ): string => str_replace( 'alt=""', 'alt="Von mir."', $german );
		$drop     = static fn ( string $german ): string => substr( $german, 0, (int) strrpos( $german, '<!-- wp:media-text' ) );

		return array(
			'with its text'                           => array( $page( $a, $old ), $page( $a, $to_7( $old ) ), $write, array( '7', '7.jpg' ) ),
			'by one without a text'                   => array( $page( $a, $old ), $page( $a, $to_7( $bare ) ), $write, array( '7', '7.jpg' ) ),
			'by one with a first text'                => array( $page( $a, $bare ), $page( $a, $to_7( $old ) ), $write, array( '7', '7.jpg' ) ),
			'in a block written anew elsewhere'       => array( $page( $a, $old, self::p( self::B ) ), $page( $a, self::p( self::B ), self::media_text( 7, false, self::NEW, self::NEW ) ), $write, array( '5', '5.jpg', '7', '7.jpg' ) ),
			'one of two alike, the other a person\'s' => array( $page( $a, $bare, $other ), $page( $a, $bare, $to_7( $other ) ), $first, array( '9', '9.jpg', '7', '7.jpg' ) ),
			'one of two alike, the other gone'        => array( $page( $a, $bare, $other ), $page( $a, $to_7( $bare ), $other ), $drop, array( '5', '5.jpg' ) ),
			'not, but shows it in a new block too'    => array( $page( $a, $bare ), $page( self::p( self::B ), $bare, self::media_text( 5, false, self::NEW, '' ) ), $first, array( '9', '9.jpg', '5', '5.jpg' ) ),
			'not, but copies the block'               => array( $page( $a, $bare ), $page( $a, $bare, $bare ), $first, array( '9', '9.jpg', '5', '5.jpg' ) ),
			'not, but copies one a person described'  => array( $page( $a, $bare ), $page( $a, $bare, $bare ), $describe, array( '5', '5.jpg', '5', '5.jpg' ) ),
			'not, but there is a group around them'   => array( $page( $a, $bare, $other ), $page( $a, $group( $page( $bare, $other ) ) ), $first, array( '9', '9.jpg', '5', '5.jpg' ) ),
		);
	}

	/**
	 * A block always names the image it shows, and never stays without one.
	 *
	 * @dataProvider images_beside_own_changes
	 *
	 * @param string                  $before   The original when it was translated.
	 * @param string                  $after    The original now.
	 * @param callable(string):string $by_hand  What a person did to the translation.
	 * @param list<string>            $expected What the settings and images name.
	 */
	public function test_a_block_shows_the_image_it_names( string $before, string $after, callable $by_hand, array $expected ): void {
		$original = SyncFixtures::post( 'Beans', $before, ContentFormat::Blocks );
		$german   = $by_hand( SyncFixtures::german( $original )->content()->content );
		$result   = SyncFixtures::update( $original, SyncFixtures::post( 'Beans', $after, ContentFormat::Blocks ), SyncFixtures::post( 'DE Beans', $german, ContentFormat::Blocks ) );

		$this->assertSame( $expected, self::named_images( $result['content'] ) );
		$this->assertSame( substr_count( $german, 'Von mir.' ), substr_count( $result['content'], 'Von mir.' ) );
		$this->assertSame( substr_count( $after, 'wp:group ' ), substr_count( $result['content'], 'wp:group ' ) );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	public function test_an_image_a_person_chose_keeps_its_settings_when_its_block_goes_into_a_group(): void {
		$before = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . self::media_text( 5, false, self::A ), ContentFormat::Blocks );
		$after  = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n<!-- wp:group -->\n<div class=\"wp-block-group\">" . self::media_text( 5, true, self::A ) . "</div>\n<!-- /wp:group -->", ContentFormat::Blocks );
		$german = strtr(
			SyncFixtures::german( $before )->content()->content,
			array(
				'"mediaId":5' => '"mediaId":9',
				'/5.jpg'      => '/9.jpg',
				'wp-image-5'  => 'wp-image-9',
				'__content">' => '__content">' . self::p( 'Von mir.' ) . "\n\n",
			)
		);
		$result = SyncFixtures::update( $before, $after, SyncFixtures::post( 'DE Beans', $german, ContentFormat::Blocks ) );

		$this->assertSame( array( '9', '9.jpg' ), self::named_images( $result['content'] ) );
		$this->assertSame( 1, substr_count( $result['content'], 'Von mir.' ) );
	}

	public function test_a_block_says_what_the_original_changed_about_the_same_image(): void {
		$block  = static fn ( string $x, int $percent ): string => str_replace( array( '"mediaType":"image"', 'class="wp-image-5"' ), array( "\"mediaType\":\"image\",\"imageFill\":true,\"focalPoint\":{\"x\":$x,\"y\":0.7}", "class=\"wp-image-5\" style=\"object-position:$percent% 70%\"" ), self::media_text( 5, false, self::A, '' ) );
		$before = SyncFixtures::post( 'Beans', $block( '0.3', 30 ), ContentFormat::Blocks );
		$own    = str_replace( '__content">', '__content">' . self::p( 'Von mir.' ) . "\n\n", SyncFixtures::german( $before )->content()->content );
		$result = SyncFixtures::update( $before, SyncFixtures::post( 'Beans', $block( '0.6', 60 ), ContentFormat::Blocks ), SyncFixtures::post( 'DE Beans', $own, ContentFormat::Blocks ) );

		$this->assertSame( str_replace( array( '"x":0.3', ':30%' ), array( '"x":0.6', ':60%' ), $own ), $result['content'] );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	public function test_an_anchor_a_person_gave_a_block_is_not_about_its_image(): void {
		$block = static fn ( string $anchor, int $image ): string => "<!-- wp:acme/teaser {\"mediaId\":$image,\"id\":\"$anchor\"} -->\n<div class=\"wp-block-acme-teaser\"><figure class=\"teaser\"><img src=\"https://garden.example/$image.jpg\" alt=\"\"/></figure>" . self::p( self::A ) . "</div>\n<!-- /wp:acme/teaser -->";
		$first = SyncFixtures::post( 'Beans', $block( 'contact', 5 ), ContentFormat::Blocks );
		$own   = str_replace( '"contact"', '"kontakt"', SyncFixtures::german( $first )->content()->content );

		$this->assertSame(
			strtr(
				$own,
				array(
					':5,'    => ':7,',
					'/5.jpg' => '/7.jpg',
				)
			),
			SyncFixtures::update( $first, SyncFixtures::post( 'Beans', $block( 'contact', 7 ), ContentFormat::Blocks ), SyncFixtures::post( 'DE Beans', $own, ContentFormat::Blocks ) )['content']
		);
	}

	public function test_a_replaced_image_is_named_in_a_layout_a_person_made(): void {
		$before = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . self::media_text( 5, false, self::A, '' ), ContentFormat::Blocks );
		$after  = SyncFixtures::post( 'Beans', self::p( self::B ) . "\n\n" . self::media_text( 7, false, self::A, '' ), ContentFormat::Blocks );
		$own    = self::p( 'DE ' . self::B ) . "\n\n" . str_replace( '"mediaType"', '"imageFill":true,"mediaType"', self::media_text( 5, true, 'DE ' . self::A, '' ) );
		$result = SyncFixtures::update( $before, $after, SyncFixtures::post( 'DE Beans', $own, ContentFormat::Blocks ) );

		$this->assertSame(
			strtr(
				$own,
				array(
					'"mediaId":5' => '"mediaId":7',
					'/5.jpg'      => '/7.jpg',
					'wp-image-5'  => 'wp-image-7',
				)
			),
			$result['content']
		);
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );
	}

	public function test_settings_that_cannot_be_read_completely_stay_as_they_are(): void {
		$other = '<!-- wp:cover {"url":"/pea.jpg","id":9} --><div></div>';

		$this->assertSame( '<!-- wp:cover {"align":"full","url":"/pea.jpg","id":9} -->', ImageSettings::from( '<!-- wp:cover {"align":"full","url":"/bean.jpg","id":5} --><div></div>', $other ) );
		$this->assertNull( ImageSettings::from( '<!-- wp:cover {align:"full","url":"/bean.jpg","id":5} --><div></div>', $other ) );
	}

	/**
	 * The texts of a post's content, in order.
	 *
	 * @param SegmentedPost $post Post.
	 * @return list<string>
	 */
	private static function texts( SegmentedPost $post ): array {
		return array_map( static fn ( Segment $segment ): string => $segment->text, $post->content()->segments() );
	}
}
