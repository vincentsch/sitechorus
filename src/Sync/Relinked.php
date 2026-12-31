<?php
/**
 * Parts of which only the markup inside changed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * The original changes the address of a link, a code word or a shortcode
 * inside a paragraph, and every word around it stays. The translation of
 * such a part is still right: an update keeps its text and writes the new
 * markup into it, so nothing is translated.
 *
 * That needs certainty about which marker of the translation stands for
 * which one of the original, also when the translation names two links the
 * other way round. The hash of the version the translation answers covers
 * the markup behind each marker, so it says whether the translation has
 * exactly that markup, in these places. When it does not, the part counts
 * as changed and is translated again.
 */
final class Relinked {

	/**
	 * The translation's text of a part with the original's markers, when
	 * only the markup behind them changed. Null when its words changed too,
	 * or when the text cannot stay.
	 *
	 * @param SegmentedPost $source The original.
	 * @param Segment       $ours   Its part now.
	 * @param SegmentedPost $target The translation.
	 * @param Segment       $theirs The translation's part, as it was delivered.
	 * @param BaselineEntry $entry  Entry of the version the translation answers.
	 * @return string|null
	 */
	public static function text( SegmentedPost $source, Segment $ours, SegmentedPost $target, Segment $theirs, BaselineEntry $entry ): ?string {
		if ( null === $entry->accepted_text || array() === $ours->placeholders || SegmentHash::normalise( $entry->accepted_text ) !== SegmentHash::normalise( $ours->text ) ) {
			return null;
		}

		// The text as delivered names the original's markers; a text somebody marked as up to date has its own numbers.
		foreach ( array( $entry->delivered, $theirs->text ) as $text ) {
			$markup = null === $text ? null : self::markup_by( $theirs, $text );

			if ( null !== $markup && SegmentHash::of( $entry->accepted_text, $markup ) === $entry->accepted ) {
				return self::is_clear( $markup, $ours ) && array() === Placeholders::problems( $ours, $text ) && PlanDraft::brings_markup( $source, $ours, $target, $theirs ) ? $text : null;
			}
		}

		return null;
	}

	/**
	 * Whether it is clear which marker is which: two links with the same
	 * address, of which one has a new one now, could stand the other way
	 * round in the translation.
	 *
	 * @param array<int,string> $markup The markup before, by number.
	 * @param Segment           $ours   The original's part now.
	 * @return bool
	 */
	private static function is_clear( array $markup, Segment $ours ): bool {
		$now = array();

		foreach ( $markup as $number => $before ) {
			$after = $ours->placeholders[ $number ]->markup ?? '';

			if ( ( $now[ $before ] ?? $after ) !== $after ) {
				return false;
			}

			$now[ $before ] = $after;
		}

		return true;
	}

	/**
	 * What kind of markup changed.
	 *
	 * @param Segment $ours   The original's part.
	 * @param Segment $theirs The translation's part.
	 * @return string One of `MarkupChanges`' kinds.
	 */
	public static function what( Segment $ours, Segment $theirs ): string {
		$before = array_map( static fn ( Placeholder $placeholder ): string => $placeholder->markup, $theirs->placeholders );
		$kinds  = array();

		foreach ( $ours->placeholders as $placeholder ) {
			if ( ! in_array( $placeholder->markup, $before, true ) ) {
				$kinds[] = self::kind_of( $placeholder );
			}
		}

		foreach ( array( MarkupChanges::LINK, MarkupChanges::CODE, MarkupChanges::IMAGE, MarkupChanges::LAYOUT ) as $kind ) {
			if ( in_array( $kind, $kinds, true ) ) {
				return $kind;
			}
		}

		return MarkupChanges::OTHER;
	}

	/**
	 * The kind of markup a marker stands for.
	 *
	 * @param Placeholder $placeholder Marker.
	 * @return string
	 */
	private static function kind_of( Placeholder $placeholder ): string {
		return match ( true ) {
			Placeholder::KIND_LINK === $placeholder->kind(), $placeholder->paired && str_starts_with( $placeholder->markup, '[' ) => MarkupChanges::LINK,
			1 === preg_match( '~^(?:<code[\s>]|`)~i', $placeholder->markup ) => MarkupChanges::CODE,
			1 === preg_match( '~^(?:<img[\s/>]|!\[)~i', $placeholder->markup ) => MarkupChanges::IMAGE,
			$placeholder->paired => MarkupChanges::LAYOUT,
			default => MarkupChanges::OTHER,
		};
	}

	/**
	 * The markup of the translation's part by the numbers a text gives it:
	 * the markers of a delivered text name the original's, and the part's
	 * own are numbered as they come.
	 *
	 * @param Segment $theirs The translation's part.
	 * @param string  $text   Its text with other numbers.
	 * @return array<int,string>|null Null when the text is not the part's.
	 */
	private static function markup_by( Segment $theirs, string $text ): ?array {
		$own    = self::numbers( $theirs->text );
		$named  = self::numbers( $text );
		$markup = array();

		if ( count( $own ) !== count( $named ) ) {
			return null;
		}

		foreach ( $own as $index => $number ) {
			$markup[ $named[ $index ] ] = $theirs->placeholders[ $number ]->markup ?? '';
		}

		return $markup;
	}

	/**
	 * The numbers of the markers in a text, in its order.
	 *
	 * @param string $text Text with markers.
	 * @return list<int>
	 */
	private static function numbers( string $text ): array {
		return array_values( array_map( 'intval', array_column( array_filter( Placeholders::pieces( $text ), static fn ( array $piece ): bool => 'text' !== $piece['type'] ), 'number' ) ) );
	}
}
