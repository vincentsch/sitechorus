<?php
/**
 * How side by side and What changed show a part.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\Edition;
use SiteChorus\Sync\Placeholders;
use SiteChorus\Sync\SourceDiff;

/**
 * The shared rendering of parts (`ux.md` 5.5 and 5.6): the kind label in
 * small caps ("Paragraph · changed"), texts whose rich-text markers
 * (`<1>…</1>`) show as small tags, and word diffs from `SourceDiff::words()`
 * as `del` and `ins` with a visually hidden "removed:" and "added:" before
 * them, so screen readers hear the change in reading order. A text in a
 * language carries that language's `lang` and `dir`.
 *
 * Every method escapes what it prints.
 */
final class PartRenderer {

	public const SHOW_BOTH    = 'both';
	public const SHOW_REMOVED = 'removed';
	public const SHOW_ADDED   = 'added';

	/**
	 * The `lang` and `dir` attributes of a language, with a leading space.
	 *
	 * @param Edition|null $edition Language; null prints nothing.
	 */
	public static function lang( ?Edition $edition ): void {
		if ( null !== $edition ) {
			echo ' lang="' . esc_attr( $edition->language ) . '" dir="' . esc_attr( $edition->direction ) . '"';
		}
	}

	/**
	 * The `lang` and `dir` attributes of the admin's own words, with a
	 * leading space: labels and sentences inside a cell that carries a
	 * language's `lang` and `dir` are in the person's admin language.
	 */
	public static function ui_lang(): void {
		echo ' lang="' . esc_attr( str_replace( '_', '-', get_user_locale() ) ) . '" dir="' . esc_attr( is_rtl() ? 'rtl' : 'ltr' ) . '"';
	}

	/**
	 * The kind label: "Paragraph", or "Paragraph · changed" with a note.
	 *
	 * @param string $kind  Segment kind.
	 * @param string $field The field it belongs to.
	 * @param string $note  What happened to it, such as "changed"; empty for none.
	 */
	public static function kind( string $kind, string $field, string $note = '' ): void {
		self::label( Labels::part_kind( $kind, $field ), $note );
	}

	/**
	 * A label like those of the parts, for something that is no part:
	 * "Code · changed".
	 *
	 * @param string $label Label.
	 * @param string $note  What happened to it; empty for none.
	 */
	public static function label( string $label, string $note = '' ): void {
		echo '<span class="sc-kind"';
		self::ui_lang();
		/* translators: 1: Kind of part, such as "Paragraph", 2: What happened to it, such as "changed". */
		echo '>' . esc_html( '' === $note ? $label : sprintf( __( '%1$s · %2$s', 'sitechorus' ), $label, $note ) ) . '</span>';
	}

	/**
	 * A text with its markers as tags. A marker is always read left to
	 * right, isolated from the text around it, so in a right-to-left
	 * translation `</1>` never shows as `<1/>`.
	 *
	 * @param string $text Text.
	 */
	public static function text( string $text ): void {
		foreach ( Placeholders::pieces( $text ) as $piece ) {
			if ( 'text' === $piece['type'] ) {
				echo esc_html( $piece['value'] );
			} else {
				echo '<span class="sc-ph" dir="ltr">' . esc_html( $piece['value'] ) . '</span>';
			}
		}
	}

	/**
	 * A word diff: the words removed from the old text in `del`, the words
	 * added in `ins`, the rest as it is. `SHOW_REMOVED` prints the old text
	 * with its removed words marked, `SHOW_ADDED` the new text with its added
	 * words marked, `SHOW_BOTH` both changes in reading order.
	 *
	 * @param string $before Old text.
	 * @param string $after  New text.
	 * @param string $show   `both`, `removed` or `added`.
	 */
	public static function diff( string $before, string $after, string $show = self::SHOW_BOTH ): void {
		foreach ( SourceDiff::words( $before, $after ) as $run ) {
			if ( ' ' === $run[0] ) {
				self::text( $run[1] );
			} elseif ( '-' === $run[0] && self::SHOW_ADDED !== $show ) {
				echo '<del><span class="screen-reader-text">' . esc_html__( 'removed:', 'sitechorus' ) . ' </span>';
				self::text( $run[1] );
				echo '</del>';
			} elseif ( '+' === $run[0] && self::SHOW_REMOVED !== $show ) {
				echo '<ins><span class="screen-reader-text">' . esc_html__( 'added:', 'sitechorus' ) . ' </span>';
				self::text( $run[1] );
				echo '</ins>';
			}
		}
	}

	/**
	 * A whole text marked as added (a new part).
	 *
	 * @param string $text Text.
	 */
	public static function added( string $text ): void {
		echo '<ins><span class="screen-reader-text">' . esc_html__( 'added:', 'sitechorus' ) . ' </span>';
		self::text( $text );
		echo '</ins>';
	}

	/**
	 * Where the links in a text lead, for one of which only an address is
	 * new: the text alone would read the same before and now.
	 *
	 * @param string[] $links Addresses.
	 * @phpstan-param list<string> $links
	 */
	public static function links( array $links ): void {
		foreach ( $links as $link ) {
			echo '<p class="sc-help" data-sitechorus-link><span';
			self::ui_lang();
			echo '>' . esc_html__( 'Link:', 'sitechorus' ) . '</span> <span class="sc-mono" dir="ltr">' . esc_html( Labels::readable_address( urldecode( $link ) ) ) . '</span></p>';
		}
	}

	/**
	 * A text block (`div.sc-text`), with an extra class for titles and
	 * headings.
	 *
	 * @param string $kind Segment kind.
	 * @return string The class attribute's value.
	 */
	public static function text_class( string $kind ): string {
		return match ( $kind ) {
			'title'   => 'sc-text sc-text--title',
			'heading' => 'sc-text sc-text--h',
			'slug'    => 'sc-text sc-mono',
			default   => 'sc-text',
		};
	}
}
