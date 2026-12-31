<?php
/**
 * Pages written as short sketches.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use InvalidArgumentException;
use SiteChorus\Sync\ContentFormat;

/**
 * Turns a sketch such as `p:One code:1 g[ p:Two hr ]` into a page, so a test
 * shows at a glance what is where.
 *
 * Parts are separated by spaces: `p:Some_text` a paragraph, `new:Some_text`
 * a paragraph an update translated, `hr` a ruler and `hr.own` one with a
 * class, `code:1` a code block and `code:1!` the same one changed by a
 * person, `image:1` an image without a text, `form:1` a form, and `g[ … ]`,
 * `cols[ … ]` and `col[ … ]` a group, columns and a column. In Markdown a
 * group is a quote, and there are no columns.
 */
final class PageSketch {

	/**
	 * The page of a sketch.
	 *
	 * @param string        $sketch Sketch.
	 * @param ContentFormat $format Format.
	 * @param string        $before What the texts of the page start with, such as `DE ` in a translation.
	 * @return string
	 */
	public static function page( string $sketch, ContentFormat $format, string $before = '' ): string {
		$tokens = explode( ' ', $sketch );

		return self::parts( $tokens, $format, $before );
	}

	/**
	 * The parts up to the end of the group they are in.
	 *
	 * @param string[]      $tokens What is left of the sketch.
	 * @param ContentFormat $format Format.
	 * @param string        $before What the texts start with.
	 * @return string
	 */
	private static function parts( array &$tokens, ContentFormat $format, string $before ): string {
		$parts = array();

		while ( array() !== $tokens ) {
			$token = (string) array_shift( $tokens );

			if ( ']' === $token ) {
				break;
			}

			$parts[] = str_ends_with( $token, '[' ) ? self::group( substr( $token, 0, -1 ), self::parts( $tokens, $format, $before ), $format ) : self::part( $token, $format, $before );
		}

		return implode( ContentFormat::Html === $format ? "\n" : "\n\n", $parts );
	}

	/**
	 * A group, columns or a column.
	 *
	 * @param string        $name   Name in the sketch.
	 * @param string        $inside What is in it.
	 * @param ContentFormat $format Format.
	 * @return string
	 */
	private static function group( string $name, string $inside, ContentFormat $format ): string {
		$block = array(
			'g'    => 'group',
			'cols' => 'columns',
			'col'  => 'column',
		)[ $name ] ?? throw new InvalidArgumentException( "Unknown group: $name" );

		return match ( $format ) {
			ContentFormat::Blocks   => "<!-- wp:$block -->\n<div class=\"wp-block-$block\">$inside</div>\n<!-- /wp:$block -->",
			ContentFormat::Markdown => '> ' . str_replace( "\n", "\n> ", $inside ),
			default                 => "<div class=\"$block\">\n$inside\n</div>",
		};
	}

	/**
	 * A part that is no group.
	 *
	 * @param string        $token  Part of the sketch.
	 * @param ContentFormat $format Format.
	 * @param string        $before What texts start with.
	 * @return string
	 */
	private static function part( string $token, ContentFormat $format, string $before ): string {
		list( $name, $value ) = array_pad( explode( ':', $token, 2 ), 2, '' );
		list( $name, $class ) = array_pad( explode( '.', $name, 2 ), 2, '' );
		$own                  = str_ends_with( $value, '!' ) ? ' --own' : '';
		$value                = rtrim( $value, '!' );
		$text                 = ( 'new' === $name ? 'NEW ' : $before ) . str_replace( '_', ' ', $value );

		if ( ContentFormat::Markdown === $format ) {
			return match ( $name ) {
				'p', 'new' => $text,
				'hr'       => '' === $class ? '***' : '---',
				'code'     => "```\nrun $value\n  --now$own\n```",
				'image'    => "![](https://garden.example/$value.jpg)",
				'form'     => "<form action=\"/$value\"><input name=\"q$own\"></form>",
				default    => throw new InvalidArgumentException( "Unknown part: $token" ),
			};
		}

		$blocks = ContentFormat::Blocks === $format;
		$html   = match ( $name ) {
			'p', 'new' => "<p>$text</p>",
			'hr'       => '<hr' . ( $blocks ? ' class="' . trim( "wp-block-separator $class" ) . '"/' : ( '' === $class ? '' : " class=\"$class\"" ) ) . '>',
			'code'     => ( $blocks ? '<pre class="wp-block-code">' : '<pre>' ) . "<code>run $value\n  --now$own</code></pre>",
			'image'    => $blocks ? "<figure class=\"wp-block-image\"><img src=\"https://garden.example/$value.jpg\" alt=\"\"/></figure>" : "<p><img src=\"https://garden.example/$value.jpg\" alt=\"\"></p>",
			'form'     => "<form action=\"/$value\"><input name=\"q$own\"></form>",
			default    => throw new InvalidArgumentException( "Unknown part: $token" ),
		};

		if ( ! $blocks ) {
			return $html;
		}

		$block = array(
			'p'     => 'paragraph',
			'new'   => 'paragraph',
			'hr'    => 'separator',
			'code'  => 'code',
			'image' => 'image',
			'form'  => 'html',
		)[ $name ];

		return "<!-- wp:$block " . ( '' === $class ? '' : "{\"className\":\"$class\"} " ) . "-->\n$html\n<!-- /wp:$block -->";
	}
}
