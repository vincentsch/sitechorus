<?php
/**
 * Updates after the structure of an original changed.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Planner;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Tests\Support\SyncFixtures;

/**
 * After an update, a translation has every part of its original once, in the
 * original's order, with the images and forms the original shows.
 */
final class PlannerStructureTest extends TestCase {

	private const A   = 'Pick the beans in the early morning.';
	private const B   = 'Store them in a paper bag.';
	private const C   = 'Wash everything before cooking.';
	private const NEW = 'Our opening hours changed: visit us on Sundays.';
	private const ALT = 'Red beans in a pot';

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * Paragraph blocks.
	 *
	 * @param string ...$texts Texts.
	 * @return string
	 */
	private static function p( string ...$texts ): string {
		return implode( "\n\n", array_map( static fn ( string $text ): string => "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->", $texts ) );
	}

	/**
	 * A heading block.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function h( string $text ): string {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">{$text}</h2>\n<!-- /wp:heading -->";
	}

	/**
	 * A list block.
	 *
	 * @param string ...$texts Texts.
	 * @return string
	 */
	private static function li( string ...$texts ): string {
		return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode( "\n\n", array_map( static fn ( string $text ): string => "<!-- wp:list-item -->\n<li>{$text}</li>\n<!-- /wp:list-item -->", $texts ) ) . "</ul>\n<!-- /wp:list -->";
	}

	/**
	 * A group block.
	 *
	 * @param string ...$blocks Blocks inside.
	 * @return string
	 */
	private static function group( string ...$blocks ): string {
		return "<!-- wp:group -->\n<div class=\"wp-block-group\">" . implode( "\n\n", $blocks ) . "</div>\n<!-- /wp:group -->";
	}

	/**
	 * An image block.
	 *
	 * @param string $alt     Alternative text.
	 * @param string $caption Caption.
	 * @return string
	 */
	private static function image( string $alt = '', string $caption = '' ): string {
		return "<!-- wp:image {\"id\":12} -->\n<figure class=\"wp-block-image\"><img src=\"https://garden.example/beans.jpg\" alt=\"{$alt}\" class=\"wp-image-12\"/>" . ( '' === $caption ? '' : "<figcaption class=\"wp-element-caption\">{$caption}</figcaption>" ) . "</figure>\n<!-- /wp:image -->";
	}

	/**
	 * Paragraphs as the classic editor stores them.
	 *
	 * @param string ...$texts Contents of the paragraphs.
	 * @return string
	 */
	private static function html( string ...$texts ): string {
		return implode( "\n", array_map( static fn ( string $text ): string => "<p>{$text}</p>", $texts ) );
	}

	/**
	 * Originals before and after an edit, with the texts of the updated
	 * translation: "DE" in front of a text it keeps, "NEW" of a new one.
	 *
	 * @return array<string,array{0:ContentFormat,1:string,2:string,3:list<string>,4?:string}>
	 */
	public static function edits(): array {
		$blocks   = ContentFormat::Blocks;
		$html     = ContentFormat::Html;
		$markdown = ContentFormat::Markdown;
		$live     = ContentFormat::LiveCanvas;
		$a        = self::A;
		$b        = self::B;
		$c        = self::C;
		$new      = self::NEW;
		$alt      = self::ALT;
		$img      = '<img src="https://garden.example/beans.jpg" alt="%s">';
		$photo    = '![%s](https://garden.example/beans.jpg)';
		$form     = '<!-- wp:contact/form {"id":5} /-->';
		$join     = static fn ( string ...$parts ): string => implode( "\n\n", $parts );
		$table    = "| Food | Sugar |\n| --- | ---: |\n| Apple | ten grams |\n| Lemon | two grams |\n";
		$box      = static fn ( string $name, string ...$parts ): string => "<div class=\"$name\">\n" . implode( "\n", $parts ) . "\n</div>";
		$div      = static fn ( string ...$parts ): string => "<div class=\"note\">\n" . implode( "\n", $parts ) . "\n</div>";
		$section  = static fn ( string $title, string $text ): string => "<section class=\"py-5\">\n<div class=\"container\">\n<h2>$title</h2>\n<p>$text</p>\n</div>\n</section>";
		$video    = '<iframe src="https://video.example/embed/7"></iframe>';
		$rule     = "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->";
		$columns  = static fn ( string ...$inner ): string => "<!-- wp:columns -->\n<div class=\"wp-block-columns\">" . implode( "\n\n", array_map( static fn ( string $column ): string => "<!-- wp:column -->\n<div class=\"wp-block-column\">$column</div>\n<!-- /wp:column -->", $inner ) ) . "</div>\n<!-- /wp:columns -->";
		$details  = static fn ( string $title, string $inner ): string => "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>$title</summary>$inner</details>\n<!-- /wp:details -->";
		$rows     = static fn ( string ...$cells ): string => "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody>" . implode( '', array_map( static fn ( string $row ): string => '<tr><td>' . str_replace( '|', '</td><td>', $row ) . '</td></tr>', $cells ) ) . "</tbody></table></figure>\n<!-- /wp:table -->";

		return array(
			// A part rewritten in its place is gone and new under the same key.
			'first paragraph rewritten'                  => array( $blocks, self::p( $a, $b, $c ), self::p( $new, $b, $c ), array( "NEW $new", "DE $b", "DE $c" ) ),
			'middle paragraph rewritten'                 => array( $blocks, self::p( $a, $b, $c ), self::p( $a, $new, $c ), array( "DE $a", "NEW $new", "DE $c" ) ),
			'last paragraph rewritten'                   => array( $blocks, self::p( $a, $b, $c ), self::p( $a, $b, $new ), array( "DE $a", "DE $b", "NEW $new" ) ),
			'only paragraph rewritten'                   => array( $blocks, self::p( $a ), self::p( $new ), array( "NEW $new" ) ),
			'every paragraph rewritten'                  => array( $blocks, self::p( $a, $b ), self::p( $new, 'Tickets cost ten euros at the gate.' ), array( "NEW $new", 'NEW Tickets cost ten euros at the gate.' ) ),
			'paragraph replaced by a heading'            => array( $blocks, self::p( $a, $b ), $join( self::h( $new ), self::p( $b ) ), array( "NEW $new", "DE $b" ) ),
			'list item rewritten'                        => array( $blocks, self::li( $a, $b, $c ), self::li( $a, $new, $c ), array( "DE $a", "NEW $new", "DE $c" ) ),
			'only list item rewritten'                   => array( $blocks, $join( self::p( $a ), self::li( $b ) ), $join( self::p( $a ), self::li( $new ) ), array( "DE $a", "NEW $new" ) ),
			'Markdown paragraph rewritten'               => array( $markdown, "$a\n\n$b\n\n$c\n", "$a\n\n$new\n\n$c\n", array( "DE $a", "NEW $new", "DE $c" ), "DE $a\n\nNEW $new\n\nDE $c\n" ),
			'only Markdown paragraph rewritten'          => array( $markdown, "$a\n", "$new\n", array( "NEW $new" ) ),
			'Markdown list item rewritten'               => array( $markdown, "- $a\n- $b\n- $c\n", "- $a\n- $new\n- $c\n", array( "DE $a", "NEW $new", "DE $c" ), "- DE $a\n- NEW $new\n- DE $c\n" ),
			'classic paragraph rewritten'                => array( $html, self::html( $a, $b, $c ), self::html( $a, $new, $c ), array( "DE $a", "NEW $new", "DE $c" ) ),
			'only classic paragraph rewritten'           => array( $html, self::html( $a ), self::html( $new ), array( "NEW $new" ) ),
			'bare classic text rewritten'                => array( $html, "$a\n\n$b", "$new\n\n$b", array( "NEW $new", "DE $b" ) ),

			// What belongs together moves together.
			'two sections swapped'                       => array( $blocks, $join( self::h( 'Soil' ), self::p( $a ), self::h( 'Water' ), self::p( $b, $c ) ), $join( self::h( 'Water' ), self::p( $b, $c ), self::h( 'Soil' ), self::p( $a ) ), array( 'DE Water', "DE $b", "DE $c", 'DE Soil', "DE $a" ) ),
			'list moved with its items in another order' => array( $html, "<ul>\n<li>$a</li>\n<li>$b</li>\n</ul>\n" . self::html( $c ), self::html( $c ) . "\n<ul>\n<li>$b</li>\n<li>$a</li>\n</ul>", array( "DE $c", "DE $b", "DE $a" ) ),
			'new heading before parts that moved'        => array( $blocks, self::p( $a, $b ), $join( self::h( $new ), self::p( $b, $a ) ), array( "NEW $new", "DE $b", "DE $a" ) ),
			'Markdown list moved with a new first item'  => array( $markdown, "- $a\n- $b\n\n$c\n\nBeans keep for a year.\n\nSoak them overnight.\n", "$c\n\nBeans keep for a year.\n\nSoak them overnight.\n\n- $new\n- $a\n- $b\n", array( "DE $c", 'DE Beans keep for a year.', 'DE Soak them overnight.', "NEW $new", "DE $a", "DE $b" ), "DE $c\n\nDE Beans keep for a year.\n\nDE Soak them overnight.\n\n- NEW $new\n- DE $a\n- DE $b\n" ),
			'table row moved with a rewritten cell'      => array( $blocks, $rows( 'Apple|ten grams', 'Lemon|two grams', 'Cherry|eight grams' ), $rows( 'Lemon|two grams', 'Cherry|eight grams', 'Apple|sold out' ), array( 'DE Lemon', 'DE two grams', 'DE Cherry', 'DE eight grams', 'DE Apple', 'NEW sold out' ) ),
			'table columns swapped'                      => array( $blocks, $rows( 'Apple|ten grams', 'Lemon|two grams' ), $rows( 'ten grams|Apple', 'two grams|Lemon' ), array( 'DE ten grams', 'DE Apple', 'DE two grams', 'DE Lemon' ) ),

			// An image or a form is more than its texts.
			'alternative text added'                     => array( $blocks, $join( self::p( $a ), self::image(), self::p( $b ) ), $join( self::p( $a ), self::image( $alt ), self::p( $b ) ), array( "DE $a", "NEW $alt", "DE $b" ) ),
			'alternative text removed'                   => array( $blocks, $join( self::p( $a ), self::image( $alt ), self::p( $b ) ), $join( self::p( $a ), self::image(), self::p( $b ) ), array( "DE $a", "DE $b" ) ),
			'alternative text rewritten'                 => array( $blocks, $join( self::p( $a ), self::image( $alt ), self::p( $b ) ), $join( self::p( $a ), self::image( 'Winter market' ), self::p( $b ) ), array( "DE $a", 'NEW Winter market', "DE $b" ) ),
			'caption added'                              => array( $blocks, $join( self::p( $a ), self::image(), self::p( $b ) ), $join( self::p( $a ), self::image( '', $alt ), self::p( $b ) ), array( "DE $a", "NEW $alt", "DE $b" ) ),
			'caption removed'                            => array( $blocks, $join( self::p( $a ), self::image( '', $alt ), self::p( $b ) ), $join( self::p( $a ), self::image(), self::p( $b ) ), array( "DE $a", "DE $b" ) ),
			'image moved with its first text'            => array( $blocks, $join( self::image(), self::p( $a, $b ) ), $join( self::p( $a, $b ), self::image( $alt ) ), array( "DE $a", "DE $b", "NEW $alt" ) ),
			'image removed'                              => array( $blocks, $join( self::p( $a ), self::image( $alt ), self::p( $b ) ), self::p( $a, $b ), array( "DE $a", "DE $b" ) ),
			'text beside an image removed'               => array( $blocks, $join( self::p( $a ), self::group( self::image(), self::p( $b ) ) ), $join( self::p( $a ), self::group( self::image() ) ), array( "DE $a" ) ),
			'text above a form removed'                  => array( $blocks, $join( self::p( $a ), self::group( self::p( $b ), $form ) ), $join( self::p( $a ), self::group( $form ) ), array( "DE $a" ) ),
			'text above a form rewritten'                => array( $blocks, $join( self::p( $a ), self::group( self::p( $b ), $form ) ), $join( self::p( $a ), self::group( self::p( $new ), $form ) ), array( "DE $a", "NEW $new" ) ),
			'group with an image removed'                => array( $blocks, $join( self::p( $a ), self::group( self::image(), self::p( $b ) ) ), self::p( $a ), array( "DE $a" ) ),
			'classic image gets a text'                  => array( $html, self::html( $a, sprintf( $img, '' ) ), self::html( $a, sprintf( $img, $alt ) ), array( "DE $a", "NEW $alt" ) ),
			'classic image loses its text'               => array( $html, self::html( $a, sprintf( $img, $alt ) ), self::html( $a, sprintf( $img, '' ) ), array( "DE $a" ) ),
			'bare classic image gets a text'             => array( $html, "$a\n\n" . sprintf( $img, '' ) . "\n\n$b", "$a\n\n" . sprintf( $img, $alt ) . "\n\n$b", array( "DE $a", "NEW $alt", "DE $b" ) ),
			'Markdown image gets a text'                 => array( $markdown, "$a\n\n" . sprintf( $photo, '' ) . "\n", "$a\n\n" . sprintf( $photo, $alt ) . "\n", array( "DE $a", "NEW $alt" ) ),
			'Markdown image loses its text'              => array( $markdown, "$a\n\n" . sprintf( $photo, $alt ) . "\n", "$a\n\n" . sprintf( $photo, '' ) . "\n", array( "DE $a" ) ),

			// The line below a Markdown table's header belongs to it.
			'Markdown table gets a first row'            => array( $markdown, $table, str_replace( '| Apple', "| Cherry | eight grams |\n| Apple", $table ), array( 'DE Food', 'DE Sugar', 'NEW Cherry', 'NEW eight grams', 'DE Apple', 'DE ten grams', 'DE Lemon', 'DE two grams' ), "| DE Food | DE Sugar |\n| --- | ---: |\n| NEW Cherry | NEW eight grams |\n| DE Apple | DE ten grams |\n| DE Lemon | DE two grams |\n" ),
			'Markdown table gets a column'               => array( $markdown, $table, "| Food | Sugar | Season |\n| --- | ---: | --- |\n| Apple | ten grams | autumn |\n| Lemon | two grams | winter |\n", array( 'DE Food', 'DE Sugar', 'NEW Season', 'DE Apple', 'DE ten grams', 'NEW autumn', 'DE Lemon', 'DE two grams', 'NEW winter' ), "| DE Food | DE Sugar | NEW Season |\n| --- | ---: | --- |\n| DE Apple | DE ten grams | NEW autumn |\n| DE Lemon | DE two grams | NEW winter |\n" ),
			'Markdown table loses a column'              => array( $markdown, $table, "| Food |\n| --- |\n| Apple |\n| Lemon |\n", array( 'DE Food', 'DE Apple', 'DE Lemon' ), "| DE Food |\n| --- |\n| DE Apple |\n| DE Lemon |\n" ),
			'Markdown table gets another header'         => array( $markdown, $table, str_replace( '| Food | Sugar |', '| Product | Weight per portion |', $table ), array( 'NEW Product', 'NEW Weight per portion', 'DE Apple', 'DE ten grams', 'DE Lemon', 'DE two grams' ) ),
			'only row of a Markdown table rewritten'     => array( $markdown, "| Food |\n| --- |\n| Apple |\n| $b |\n", "| Food |\n| --- |\n| $new |\n", array( 'DE Food', "NEW $new" ) ),

			// Lists.
			'Markdown list with one item added'          => array( $markdown, "$a\n", "- $new\n\n$a\n", array( "NEW $new", "DE $a" ), "- NEW $new\n\nDE $a\n" ),
			'list added inside a Markdown list item'     => array( $markdown, "- $a\n- $b\n", "- $a\n  - $new\n- $b\n", array( "DE $a", "NEW $new", "DE $b" ), "- DE $a\n  - NEW $new\n- DE $b\n" ),
			'list added inside a classic list item'      => array( $html, "<ul>\n<li>$a</li>\n<li>$b</li>\n</ul>", "<ul>\n<li>$a\n<ul>\n<li>$new</li>\n</ul>\n</li>\n<li>$b</li>\n</ul>", array( "DE $a", "NEW $new", "DE $b" ) ),
			'list split by a paragraph'                  => array( $blocks, self::li( $a, $b ), $join( self::li( $a ), self::p( $new ), self::li( $b ) ), array( "DE $a", "NEW $new", "DE $b" ) ),
			'Markdown list split by a paragraph'         => array( $markdown, "- $a\n- $b\n  - $c\n", "- $a\n\n$new\n\n- $b\n  - $c\n", array( "DE $a", "NEW $new", "DE $b", "DE $c" ), "- DE $a\n\nNEW $new\n\n- DE $b\n  - DE $c\n" ),
			'classic list split, one half in a box'      => array( $html, "<ul>\n<li>$a</li>\n<li>$b</li>\n</ul>", $div( "<ul>\n<li>$a</li>\n</ul>" ) . "\n" . self::html( $new ) . "\n<ul>\n<li>$b</li>\n</ul>", array( "DE $a", "NEW $new", "DE $b" ) ),
			'classic list split and moved'               => array( $html, "<ul>\n<li>$a</li>\n<li>$b</li>\n</ul>\n" . self::html( $c, $new ), self::html( $c, $new ) . "\n<ul>\n<li>$a</li>\n</ul>\n<ul>\n<li>$b</li>\n</ul>", array( "DE $c", "DE $new", "DE $a", "DE $b" ) ),

			// Tables lose more than a row.
			'table loses its caption and changes a cell' => array( $blocks, str_replace( '</figure>', "<figcaption class=\"wp-element-caption\">$c</figcaption></figure>", $rows( 'Apple|ten grams' ) ), $rows( 'Apple|sold out' ), array( 'DE Apple', 'NEW sold out' ) ),
			'Markdown table of only a header removed'    => array( $markdown, "$a\n\n| Food | Sugar |\n| --- | --- |\n", "$a\n", array( "DE $a" ), "DE $a\n" ),

			// Elements around others are followed too.
			'two LiveCanvas sections swapped'            => array( ContentFormat::LiveCanvas, $section( 'Soil', $a ) . "\n" . $section( 'Water', $b ), $section( 'Water', $b ) . "\n" . $section( 'Soil', $a ), array( 'DE Water', "DE $b", 'DE Soil', "DE $a" ), $section( 'DE Water', "DE $b" ) . "\n" . $section( 'DE Soil', "DE $a" ) ),
			'LiveCanvas section added between two'       => array( ContentFormat::LiveCanvas, $section( 'Soil', $a ) . "\n" . $section( 'Water', $b ), $section( 'Soil', $a ) . "\n" . $section( 'Seeds', $new ) . "\n" . $section( 'Water', $b ), array( 'DE Soil', "DE $a", 'NEW Seeds', "NEW $new", 'DE Water', "DE $b" ), $section( 'DE Soil', "DE $a" ) . "\n" . $section( 'NEW Seeds', "NEW $new" ) . "\n" . $section( 'DE Water', "DE $b" ) ),
			'box moved below a paragraph'                => array( $html, $div( self::html( $a, $b ) ) . "\n" . self::html( $c ), self::html( $c ) . "\n" . $div( self::html( $a, $b ) ), array( "DE $c", "DE $a", "DE $b" ), self::html( "DE $c" ) . "\n" . $div( self::html( "DE $a", "DE $b" ) ) ),
			'paragraph added below a box'                => array( $html, self::html( $a ) . "\n" . $div( self::html( $b ) ), self::html( $a ) . "\n" . $div( self::html( $b ) ) . "\n" . self::html( $new ), array( "DE $a", "DE $b", "NEW $new" ), self::html( "DE $a" ) . "\n" . $div( self::html( "DE $b" ) ) . "\n" . self::html( "NEW $new" ) ),
			'paragraph added first inside a cover'       => array( $blocks, str_replace( array( 'wp:group', 'wp-block-group">' ), array( 'wp:cover', 'wp-block-cover"><img src="https://garden.example/beans.jpg" alt="' . $alt . '"/>' ), self::group( self::p( $a ) ) ), str_replace( array( 'wp:group', 'wp-block-group">' ), array( 'wp:cover', 'wp-block-cover"><img src="https://garden.example/beans.jpg" alt="' . $alt . '"/>' ), self::group( self::p( $new, $a ), self::h( 'Seeds' ) ) ), array( "DE $alt", "NEW $new", "DE $a", 'NEW Seeds' ) ),
			'wrapped and followed by a new paragraph'    => array( $blocks, self::p( $a, $b, $c ), $join( self::p( $a ), self::group( self::p( $b ) ), self::p( $new, $c ) ), array( "DE $a", "DE $b", "NEW $new", "DE $c" ) ),
			'text beside an image put into details'      => array( $blocks, $columns( $join( self::image(), self::p( $a ) ), self::p( $b ) ), $columns( $join( self::image(), $details( 'Read more', self::p( $a ) ) ), self::p( $b ) ), array( 'NEW Read more', "DE $a", "DE $b" ) ),

			// What has no text keeps its place among the texts.
			'paragraph after a separator rewritten'      => array( $blocks, $join( self::p( $a ), $rule, self::p( $b ) ), $join( self::p( $a ), $rule, self::p( $new ) ), array( "DE $a", "NEW $new" ), $join( self::p( "DE $a" ), $rule, self::p( "NEW $new" ) ) ),
			'paragraph added after a separator'          => array( $blocks, $join( self::p( $a ), $rule, self::p( $b ) ), $join( self::p( $a ), $rule, self::p( $new, $b ) ), array( "DE $a", "NEW $new", "DE $b" ), $join( self::p( "DE $a" ), $rule, self::p( "NEW $new", "DE $b" ) ) ),
			'separator put into a new quote'             => array( $html, self::html( $a ) . "\n<hr>", self::html( $a ) . "\n<blockquote>\n<hr>\n<p>$new</p>\n</blockquote>", array( "DE $a", "NEW $new" ), self::html( "DE $a" ) . "\n<blockquote>\n<hr>\n<p>NEW $new</p>\n</blockquote>" ),
			'paragraph after Markdown code rewritten'    => array( $markdown, "$a\n\n```\ncode\n```\n\n$b\n", "$a\n\n```\ncode\n```\n\n$new\n", array( "DE $a", "NEW $new" ), "DE $a\n\n```\ncode\n```\n\nNEW $new\n" ),

			// Images, videos and shortcodes in classic text.
			'paragraph added after a linked image'       => array( $html, "$a\n\n<a href=\"/big\">" . sprintf( $img, '' ) . "</a>\n\n$b", "$a\n\n<a href=\"/big\">" . sprintf( $img, '' ) . "</a>\n\n$new\n\n$b", array( "DE $a", "NEW $new", "DE $b" ), "DE $a\n\n<a href=\"/big\">" . sprintf( $img, '' ) . "</a>\n\nNEW $new\n\nDE $b" ),
			'image with a caption moved above a box'     => array( $html, $div( self::html( $a, $b ) ) . "\n\n[caption width=\"300\"]" . sprintf( $img, $alt ) . " {$c}[/caption]", '[caption width="300"]' . sprintf( $img, $alt ) . " {$c}[/caption]\n\n" . $div( self::html( $a, $b ) ), array( "DE <1><2/> $c</1>", "DE $alt", "DE $a", "DE $b" ) ),
			'classic image gets a caption'               => array( $html, "$a\n\n" . sprintf( $img, '' ) . "\n\n$b", "$a\n\n[caption width=\"300\"]" . sprintf( $img, '' ) . " {$alt}[/caption]\n\n$b", array( "DE $a", "NEW <1><2/> $alt</1>", "DE $b" ) ),
			'classic image loses its caption'            => array( $html, "$a\n\n[caption width=\"300\"]" . sprintf( $img, $alt ) . " {$c}[/caption]\n\n$b", "$a\n\n" . sprintf( $img, '' ) . "\n\n$b", array( "DE $a", "DE $b" ), "DE $a\n\n" . sprintf( $img, '' ) . "\n\nDE $b" ),
			'image in a kept paragraph loses its text'   => array( $html, self::html( $a . ' ' . sprintf( $img, $alt ) ), self::html( $a . ' ' . sprintf( $img, '' ) ), array( "DE $a <1/>" ) ),
			'image replaced by a paragraph'              => array( $html, self::html( $a, sprintf( $img, $alt ), $b ), self::html( $a, $new, $b ), array( "DE $a", "NEW $new", "DE $b" ), self::html( "DE $a", "NEW $new", "DE $b" ) ),
			'text added above a video'                   => array( $html, self::html( $a ) . "\n$video", self::html( $a ) . "\n$new\n$video", array( "DE $a", "NEW $new\n<1/>" ), self::html( "DE $a" ) . "\nNEW $new\n$video" ),
			'text above a video removed'                 => array( $html, self::html( $a ) . "\n$b\n$video", self::html( $a ) . "\n$video", array( "DE $a" ), self::html( "DE $a" ) . "\n$video" ),
			'paragraph put between a text and its video' => array( $html, "$a\n$video", "$a\n" . self::html( $new ) . "\n$video", array( "NEW $a", "NEW $new" ), "NEW $a\n" . self::html( "NEW $new" ) . "\n$video" ),
			'gallery put into a new box'                 => array( $html, self::html( $a ) . "\n[gallery ids=\"2,7\"]", self::html( $a ) . "\n" . $div( '<h2>Photos</h2>', '[gallery ids="2,7"]' ), array( "DE $a", 'NEW Photos' ), self::html( "DE $a" ) . "\n" . $div( '<h2>NEW Photos</h2>', '[gallery ids="2,7"]' ) ),
			'gallery put into a new quote'               => array( $html, self::html( $a ) . "\n[gallery ids=\"2,7\"]", self::html( $a ) . "\n<blockquote>\n<h2>Photos</h2>\n[gallery ids=\"2,7\"]\n</blockquote>", array( "DE $a", 'NEW Photos' ), self::html( "DE $a" ) . "\n<blockquote>\n<h2>NEW Photos</h2>\n[gallery ids=\"2,7\"]\n</blockquote>" ),

			// Plain text ends at a blank line: what was apart stays apart.
			'heading between two plain texts removed'    => array( $html, "$a\n\n<h2>Water</h2>\n$b", "$a\n\n$b", array( "DE $a", "DE $b" ), "DE $a\n\nDE $b" ),
			'paragraph between two plain texts removed'  => array( $html, "$a\n<p>$c</p>\n$b", "$a\n\n$b", array( "DE $a", "DE $b" ), "DE $a\n\nDE $b" ),
			'plain text added below a heading'           => array( $html, "<h2>Water</h2>\n$b", "<h2>Water</h2>\n$new\n\n$b", array( 'DE Water', "NEW $new", "DE $b" ), "<h2>DE Water</h2>\nNEW $new\n\nDE $b" ),
			'Markdown heading between texts removed'     => array( $markdown, "$a\n\n## Water\n$b\n", "$a\n\n$b\n", array( "DE $a", "DE $b" ), "DE $a\n\nDE $b\n" ),
			'text added below a heading in a quote'      => array( $markdown, "> ## Water\n> $b\n", "> ## Water\n> $new\n>\n> $b\n", array( 'DE Water', "NEW $new", "DE $b" ), "> ## DE Water\n> NEW $new\n>\n> DE $b\n" ),
			'plain texts with Windows line endings'      => array( $html, "$a\r\n\r\n<h2>Water</h2>\r\n$b", "$a\r\n\r\n$new\r\n\r\n$b", array( "DE $a", "NEW $new", "DE $b" ), "DE $a\r\n\r\nNEW $new\r\n\r\nDE $b" ),

			// A paragraph typed without tags is the same with them.
			'plain text gets tags and a link'            => array( $html, "$a\n\n$b", "$a\n\n<p>Store them in a <a href=\"/bags\">paper bag</a>.</p>", array( "DE $a", 'NEW Store them in a <1>paper bag</1>.' ), "DE $a\n\n<p>NEW Store them in a <a href=\"/bags\">paper bag</a>.</p>" ),
			'paragraph added to HTML in Markdown'        => array( $markdown, "$a\n\n<div>\n<p>$b</p>\n</div>\n", "$a\n\n<div>\n<p>$b</p>\n<p>$new</p>\n</div>\n", array( "DE $a", "DE $b", "NEW $new" ), "DE $a\n\n<div>\n<p>DE $b</p>\n<p>NEW $new</p>\n</div>\n" ),
			'paragraph removed from HTML in Markdown'    => array( $markdown, "$a\n\n<div>\n<p>$b</p>\n<p>$c</p>\n</div>\n", "$a\n\n<div>\n<p>$c</p>\n</div>\n", array( "DE $a", "DE $c" ), "DE $a\n\n<div>\n<p>DE $c</p>\n</div>\n" ),

			// What held only a moved part goes with it.
			'group dissolved, its paragraph moved'       => array( $blocks, $join( self::group( self::p( $a ) ), self::p( $b, $c ) ), self::p( $b, $c, $a ), array( "DE $b", "DE $c", "DE $a" ), self::p( "DE $b", "DE $c", "DE $a" ) ),
			'only text of a section moved to the next'   => array( $live, "<section>\n<div>\n<p>$a</p>\n</div>\n</section>\n<section>\n<div>\n<p>$b</p>\n</div>\n</section>", "<section>\n<div>\n<p>$b</p>\n<p>$a</p>\n</div>\n</section>", array( "DE $b", "DE $a" ), "<section>\n<div>\n<p>DE $b</p>\n<p>DE $a</p>\n</div>\n</section>" ),

			// Markdown in a quote of another depth.
			'column added to a table quoted once more'   => array( $markdown, "$a\n\n> | Food |\n> | --- |\n> | Apple |\n", "$a\n\n> > | Food | Sugar |\n> > | --- | --- |\n> > | Apple | ten grams |\n", array( "DE $a", 'DE Food', 'NEW Sugar', 'DE Apple', 'NEW ten grams' ), "DE $a\n\n> > | DE Food | NEW Sugar |\n> > | --- | --- |\n> > | DE Apple | NEW ten grams |\n" ),
			'quote of two lines put into a new one'      => array( $markdown, "$a\n\n> Store them\n> in a bag.\n", "$a\n\n> $new\n>\n> > Store them\n> > in a bag.\n", array( "DE $a", "NEW $new", "DE Store them\nin a bag." ), "DE $a\n\n> NEW $new\n>\n> > DE Store them\n> > in a bag.\n" ),

			// A page laid out anew: every text in its new place.
			'columns turned into cards'                  => array( $live, $box( 'card', "<p>$a</p>", "<p>$b</p>" ) . "\n" . $box( 'row', "<h3>$c</h3>" ), $box( 'col', "<p>$b</p>", "<h3>$c</h3>" ) . "\n" . $box( 'body', $box( 'row', $box( 'row', "<p>$a</p>" ) ) ), array( "DE $b", "DE $c", "DE $a" ), $box( 'col', "<p>DE $b</p>", "<h3>DE $c</h3>" ) . "\n" . $box( 'body', $box( 'row', $box( 'row', "<p>DE $a</p>" ) ) ) ),
		);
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

	/**
	 * An update follows an edit of the original.
	 *
	 * @dataProvider edits
	 *
	 * @param ContentFormat $format   Format.
	 * @param string        $before   Original as translated.
	 * @param string        $after    Original as edited.
	 * @param string[]      $expected Texts of the updated translation.
	 * @param string|null   $content  Its content, where the bytes matter.
	 */
	public function test_an_update_follows_an_edit( ContentFormat $format, string $before, string $after, array $expected, ?string $content = null ): void {
		$edited = SyncFixtures::post( 'Beans', $after, $format );
		$result = SyncFixtures::update( SyncFixtures::post( 'Beans', $before, $format ), $edited );

		$this->assertSame( $expected, self::texts( SyncFixtures::post( 'Beans', $result['content'], $format ) ) );
		$this->assertCount( count( (array) preg_grep( '/^NEW /', $expected ) ), $result['plan']->translate, 'Only new texts are translated.' );
		$this->assertTrue( $result['current'], 'Nothing is left for the next update.' );

		foreach ( array( 'garden.example/beans.jpg', 'wp:contact/form', 'video.example', '[gallery', '<hr' ) as $shown ) {
			$this->assertSame( substr_count( $after, $shown ), substr_count( $result['content'], $shown ), 'It shows what the original shows.' );
		}

		if ( null !== $content ) {
			$this->assertSame( $content, $result['content'] );
		}
	}

	public function test_a_text_a_person_added_to_an_image_is_never_overwritten_by_the_original_s_first_text(): void {
		$before  = SyncFixtures::post( 'Beans', self::p( self::A ) . "\n\n" . self::image(), ContentFormat::Blocks );
		$german  = SyncFixtures::german( $before );
		$edited  = SyncFixtures::post( 'Beans', self::p( self::A ) . "\n\n" . self::image( self::ALT ), ContentFormat::Blocks );
		$by_hand = SyncFixtures::post( 'DE Beans', str_replace( 'alt=""', 'alt="Rote Bohnen"', $german->content()->content ), ContentFormat::Blocks );
		$plan    = ( new Planner() )->plan( SyncFixtures::state( $edited, $by_hand, SyncFixtures::baseline( $before, $german ) ), SyncFixtures::record(), '' );

		$this->assertSame( array(), $plan->operations );
		$this->assertSame( array( false ), array_column( $plan->parts, 'placed' ), 'The part stays outstanding and is reported.' );
	}

	public function test_what_a_person_added_or_exchanged_stays(): void {
		$before = SyncFixtures::post( 'Beans', self::p( self::A ) . "\n\n" . self::image( '', self::C ) . "\n\n" . self::group( self::p( self::B ) ), ContentFormat::Blocks );
		$edited = SyncFixtures::post( 'Beans', self::p( self::A ) . "\n\n" . self::image( '', 'Wash everything well before cooking.' ) . "\n\n" . self::group( self::p( self::NEW ) ), ContentFormat::Blocks );
		$own    = str_replace( 'beans.jpg', 'own.jpg', self::image() );
		$hand   = str_replace( array( 'beans.jpg', "</div>\n<!-- /wp:group -->" ), array( 'bohnen.jpg', "\n\n$own</div>\n<!-- /wp:group -->" ), SyncFixtures::german( $before )->content()->content );
		$result = SyncFixtures::update( $before, $edited, SyncFixtures::post( 'DE Beans', $hand, ContentFormat::Blocks ) );

		$this->assertStringContainsString( 'garden.example/bohnen.jpg', $result['content'], 'The image a person chose for this language.' );
		$this->assertStringNotContainsString( 'garden.example/beans.jpg', $result['content'] );
		$this->assertStringContainsString( $own, $result['content'], 'The image a person added beside the paragraph.' );
		$this->assertSame( array( 'DE ' . self::A, 'NEW Wash everything well before cooking.', 'NEW ' . self::NEW ), self::texts( SyncFixtures::post( 'Beans', $result['content'], ContentFormat::Blocks ) ) );
	}

	public function test_kept_links_stay_on_their_words(): void {
		$row    = static fn ( string ...$cells ): string => '<table><tbody><tr><td>' . implode( '</td><td>', $cells ) . '</td></tr></tbody></table>';
		$before = SyncFixtures::post( 'Beans', $row( 'See <a href="/peas">peas</a> and <a href="/beans">beans</a>.', 'June' ), ContentFormat::Html );
		$edited = SyncFixtures::post( 'Beans', $row( 'See <a href="/peas">peas</a> and <a href="/beans">beans</a>.', 'June', self::NEW ), ContentFormat::Html );
		$german = 'Siehe <a href="/beans">Bohnen</a> und <a href="/peas">Erbsen</a>.';
		$result = SyncFixtures::update( $before, $edited, SyncFixtures::post( 'DE Beans', $row( $german, 'DE June' ), ContentFormat::Html ) );

		$this->assertSame( $row( $german, 'DE June', 'NEW ' . self::NEW ), $result['content'], 'The German sentence names the two links the other way round.' );
	}

	public function test_without_its_new_text_a_rewritten_part_keeps_the_old_one(): void {
		$video  = '<iframe src="https://video.example/embed/7"></iframe>';
		$before = SyncFixtures::post( 'Beans', self::html( self::A, self::B ) . "\n" . self::C . "\n$video", ContentFormat::Html );
		$edited = SyncFixtures::post( 'Beans', self::html( self::A, self::NEW ) . "\n" . self::C . "\n" . self::html( 'Tickets cost ten euros.' ) . "\n$video", ContentFormat::Html );
		$german = SyncFixtures::german( $before );
		$plan   = ( new Planner() )->plan( SyncFixtures::state( $edited, $german, SyncFixtures::baseline( $before, $german ) ), SyncFixtures::record(), '' );

		$this->assertSame( $german->content()->content, SyncFixtures::apply( $plan, $edited, $german, $plan->translate )['content'] );
		$this->assertSame( self::html( 'DE ' . self::A, 'NEW ' . self::NEW ) . "\nNEW " . self::C . "\n" . self::html( 'NEW Tickets cost ten euros.' ) . "\n$video", SyncFixtures::apply( $plan, $edited, $german )['content'] );
	}

	public function test_a_rewritten_text_leaves_the_group_and_the_image_around_it_alone(): void {
		$content = self::p( self::A ) . "\n\n" . self::group( self::image(), self::p( self::B ) );
		$before  = SyncFixtures::post( 'Beans', $content, ContentFormat::Blocks );
		$german  = SyncFixtures::german( $before );
		$edited  = SyncFixtures::post( 'Beans', self::p( self::A ) . "\n\n" . self::group( self::image(), self::p( self::NEW ) ), ContentFormat::Blocks );
		$plan    = ( new Planner() )->plan( SyncFixtures::state( $edited, $german, SyncFixtures::baseline( $before, $german ) ), SyncFixtures::record(), '' );

		$this->assertSame( array( 'blocks/1/1' ), array_column( $plan->operations, 'unit' ), 'Only the paragraph changes, not the group around the image.' );
	}
}
