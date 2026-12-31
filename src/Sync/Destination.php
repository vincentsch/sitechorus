<?php
/**
 * Where a segment's text lands in the stored content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * The kind of text a segment replaces, which decides how new text is escaped.
 */
enum Destination: string {

	/**
	 * HTML text between tags.
	 */
	case HtmlText = 'html_text';

	/**
	 * The value of an HTML attribute.
	 */
	case HtmlAttribute = 'html_attribute';

	/**
	 * The value of an HTML attribute written without quotes; new text gets
	 * double quotes around it.
	 */
	case HtmlUnquotedAttribute = 'html_unquoted_attribute';

	/**
	 * A string value in a block comment's JSON attributes, with its quotes.
	 */
	case BlockAttribute = 'block_attribute';

	/**
	 * Markdown inline text.
	 */
	case Markdown = 'markdown';

	/**
	 * Markdown inline text inside a table cell.
	 */
	case MarkdownTableCell = 'markdown_table_cell';

	/**
	 * The alternative text of a Markdown image.
	 */
	case MarkdownAlt = 'markdown_alt';

	/**
	 * A plain value stored as it is, such as a slug or a custom field.
	 */
	case Plain = 'plain';
}
