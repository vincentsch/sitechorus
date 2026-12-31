<?php
/**
 * Escapes new text for where it lands.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Escaping per destination: HTML text, attribute values, block-comment JSON
 * (encoded the way WordPress encodes block attributes) and Markdown.
 */
final class Escaper {

	/**
	 * Escape a piece of text.
	 *
	 * @param Destination $destination   Where it lands.
	 * @param string      $text          Text without placeholders.
	 * @param bool        $at_line_start Markdown: whether the piece starts a line.
	 * @param string      $line_prefix   Markdown: what follows each line break.
	 * @return string
	 */
	public static function escape( Destination $destination, string $text, bool $at_line_start = false, string $line_prefix = '' ): string {
		return match ( $destination ) {
			Destination::HtmlText => self::html_text( $text ),
			Destination::HtmlAttribute => self::html_attribute( $text ),
			Destination::HtmlUnquotedAttribute => '"' . self::html_attribute( $text ) . '"',
			Destination::BlockAttribute => self::block_attribute( $text ),
			Destination::Markdown => self::markdown( $text, $at_line_start, $line_prefix, false ),
			Destination::MarkdownTableCell => self::markdown( $text, false, '', true ),
			Destination::MarkdownAlt => self::markdown_alt( $text ),
			Destination::Plain => $text,
		};
	}

	/**
	 * HTML text: `&`, `<` and `>` become entities.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function html_text( string $text ): string {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );
	}

	/**
	 * An attribute value: ampersands, quotes and angle brackets become entities.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function html_attribute( string $text ): string {
		return str_replace( array( '&', '"', "'", '<', '>' ), array( '&amp;', '&quot;', '&#039;', '&lt;', '&gt;' ), $text );
	}

	/**
	 * A JSON string, with its quotes, encoded as WordPress encodes block
	 * attributes: unescaped slashes and Unicode, then `--`, `<`, `>`, `&` and
	 * escaped quotes as Unicode escapes, so the comment cannot end early.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function block_attribute( string $text ): string {
		$json = (string) wp_json_encode( $text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );

		return str_replace(
			array( '--', '<', '>', '&', '\\"' ),
			array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ),
			$json
		);
	}

	/**
	 * Markdown inline text. Characters that would start emphasis, code, links
	 * or HTML are escaped; so are block markers at the start of a line, and
	 * pipes in table cells. Line breaks get the container's line prefix.
	 *
	 * @param string $text          Text.
	 * @param bool   $at_line_start Whether the text starts a line.
	 * @param string $line_prefix   What follows each line break.
	 * @param bool   $table_cell    Whether the text is in a table cell.
	 * @return string
	 */
	public static function markdown( string $text, bool $at_line_start, string $line_prefix, bool $table_cell ): string {
		if ( $table_cell ) {
			$text = str_replace( array( "\r\n", "\n", "\r" ), ' ', $text );
		}

		$escaped = (string) preg_replace( '/([\\\\`*_\[\]])/', '\\\\$1', $text );
		$escaped = (string) preg_replace( '/~~/', '\\~\\~', $escaped );
		$escaped = (string) preg_replace( '/&(?=#?[A-Za-z0-9]+;)/', '&amp;', $escaped );
		$escaped = (string) preg_replace( '/<(?=[A-Za-z\/!?])/', '&lt;', $escaped );

		if ( $table_cell ) {
			return str_replace( '|', '\\|', $escaped );
		}

		$lines = preg_split( '/\r\n|\n|\r/', $escaped );
		$lines = false === $lines ? array( $escaped ) : $lines;

		foreach ( $lines as $index => $line ) {
			if ( $index > 0 || $at_line_start ) {
				$lines[ $index ] = self::markdown_line_start( $line );
			}
		}

		return implode( "\n" . $line_prefix, $lines );
	}

	/**
	 * The alternative text of a Markdown image. Some parsers show it as it is
	 * written, with every backslash, so only what would end the image or
	 * begin HTML is escaped: brackets that do not belong together, a code
	 * mark, a backslash.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function markdown_alt( string $text ): string {
		$marks   = 1 === preg_match( '/^((?:[^\[\]]++|\[(?1)\](?![(\[:]))*+)$/', $text ) ? '/([\\\\`])/' : '/([\\\\`\[\]])/';
		$escaped = (string) preg_replace( $marks, '\\\\$1', str_replace( array( "\r\n", "\n", "\r" ), ' ', $text ) );
		$escaped = (string) preg_replace( '/&(?=#?[A-Za-z0-9]+;)/', '&amp;', $escaped );

		return (string) preg_replace( '/<(?=[A-Za-z\/!?])/', '&lt;', $escaped );
	}

	/**
	 * Escape a block marker at the start of a Markdown line.
	 *
	 * @param string $line Line.
	 * @return string
	 */
	private static function markdown_line_start( string $line ): string {
		// Headings, quotes and bullet or ordered list markers.
		$line = (string) preg_replace( '/^(\s*)([#>+\-])/', '$1\\\\$2', $line );

		return (string) preg_replace( '/^(\s*\d{1,9})([.)])(?=\s|$)/', '$1\\\\$2', $line );
	}
}
