<?php
/**
 * Reads and checks placeholders in segment texts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Support\ServiceError;

/**
 * Placeholders in a text: `<1>` opens and `</1>` closes a pair, `<2/>` stands
 * alone. Anything else, including a lone `<`, is text.
 *
 * @phpstan-type Piece array{type:'text'|'open'|'close'|'single',value:string,number:int}
 * @phpstan-type Problem array{problem:string,placeholder:string}
 */
final class Placeholders {

	/**
	 * Pattern of one marker.
	 */
	private const MARKER = '#<(/?)([1-9][0-9]{0,3})(/?)>#';

	/**
	 * A text cut into text pieces and markers. A marker with a slash on both
	 * sides (`</1/>`) is text.
	 *
	 * @param string $text Text.
	 * @return list<Piece>
	 */
	public static function pieces( string $text ): array {
		$pieces = array();
		$offset = 0;

		preg_match_all( self::MARKER, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		foreach ( $matches as $match ) {
			$closing = '' !== $match[1][0];
			$single  = '' !== $match[3][0];

			if ( $closing && $single ) {
				continue;
			}

			if ( $match[0][1] > $offset ) {
				$pieces[] = array(
					'type'   => 'text',
					'value'  => substr( $text, $offset, $match[0][1] - $offset ),
					'number' => 0,
				);
			}

			$pieces[] = array(
				'type'   => $closing ? 'close' : ( $single ? 'single' : 'open' ),
				'value'  => $match[0][0],
				'number' => (int) $match[2][0],
			);
			$offset   = $match[0][1] + strlen( $match[0][0] );
		}//end foreach

		if ( $offset < strlen( $text ) ) {
			$pieces[] = array(
				'type'   => 'text',
				'value'  => substr( $text, $offset ),
				'number' => 0,
			);
		}

		return $pieces;
	}

	/**
	 * Problems with the placeholders of a new text for a segment: missing,
	 * extra (repeated or unknown, which includes renumbered ones), or crossed
	 * pairs. Placeholders may change their order.
	 *
	 * @param Segment $segment Segment.
	 * @param string  $text    New text.
	 * @return list<Problem>
	 */
	public static function problems( Segment $segment, string $text ): array {
		$problems = array();
		$seen     = array();
		$open     = array();

		foreach ( self::pieces( $text ) as $piece ) {
			if ( 'text' === $piece['type'] ) {
				continue;
			}

			$number      = $piece['number'];
			$placeholder = $segment->placeholders[ $number ] ?? null;
			$expected    = null === $placeholder ? null : ( $placeholder->paired ? 'pair' : 'single' );
			$marker      = $piece['value'];

			if ( null === $expected || ( 'single' === $piece['type'] ) !== ( 'single' === $expected ) ) {
				$problems[] = self::problem( 'extra', $marker );
				continue;
			}

			if ( isset( $seen[ $marker ] ) ) {
				$problems[] = self::problem( 'extra', $marker );
				continue;
			}

			$seen[ $marker ] = true;

			if ( 'open' === $piece['type'] ) {
				$open[] = $number;
			} elseif ( 'close' === $piece['type'] ) {
				if ( ! in_array( $number, $open, true ) ) {
					$problems[] = self::problem( 'crossed', $marker );
				} elseif ( end( $open ) !== $number ) {
					$problems[] = self::problem( 'crossed', $marker );
					$open       = array_values( array_diff( $open, array( $number ) ) );
				} else {
					array_pop( $open );
				}
			}
		}//end foreach

		foreach ( $segment->placeholders as $placeholder ) {
			foreach ( $placeholder->markers() as $marker ) {
				if ( ! isset( $seen[ $marker ] ) ) {
					$problems[] = self::problem( 'missing', $marker );
				}
			}
		}

		return $problems;
	}

	/**
	 * What all the placeholders of a segment stand for (`Placeholder::kind()`),
	 * so a sentence about a translation that lost them can name it: "A link
	 * in 1 part got lost in the translation." Empty when the segment has
	 * none, or several kinds.
	 *
	 * @param Segment|null $segment Segment.
	 * @return string
	 */
	public static function kind_of( ?Segment $segment ): string {
		$kinds = array();

		foreach ( null === $segment ? array() : $segment->placeholders as $placeholder ) {
			$kinds[ $placeholder->kind() ] = true;
		}

		return 1 === count( $kinds ) ? (string) array_key_first( $kinds ) : '';
	}

	/**
	 * Check a new text for a segment: complete and properly nested
	 * placeholders, and no more characters than the segment allows.
	 *
	 * @param Segment $segment Segment.
	 * @param string  $text    New text.
	 * @throws ServiceError `sitechorus_placeholder_mismatch` or `sitechorus_text_too_long`.
	 */
	public static function check( Segment $segment, string $text ): void {
		$problems = self::problems( $segment, $text );

		if ( array() !== $problems ) {
			$markers = array();

			foreach ( $segment->placeholders as $placeholder ) {
				$markers = array_merge( $markers, $placeholder->markers() );
			}

			$refusal = ServiceError::invalid(
				'sitechorus_placeholder_mismatch',
				array() === $markers
					/* translators: %s: Segment key. */
					? sprintf( __( 'The text for part "%s" has markers such as <1>, but the part has none. Remove them.', 'sitechorus' ), $segment->key )
					/* translators: 1: Segment key, 2: Markers such as <1> and </1>, separated by spaces. */
					: sprintf( __( 'The text for part "%1$s" must keep each of the markers %2$s exactly once and properly nested. They stand for links, formatting and protected content.', 'sitechorus' ), $segment->key, implode( ' ', $markers ) ),
				array(
					'key'      => $segment->key,
					'problems' => $problems,
				)
			);
			throw $refusal;
		}//end if

		if ( null !== $segment->max_length && mb_strlen( $text ) > $segment->max_length ) {
			$refusal = ServiceError::invalid(
				'sitechorus_text_too_long',
				/* translators: 1: Segment key, 2: Most characters allowed. */
				sprintf( __( 'The text for part "%1$s" can have at most %2$d characters.', 'sitechorus' ), $segment->key, $segment->max_length ),
				array(
					'key'        => $segment->key,
					'max_length' => $segment->max_length,
					'length'     => mb_strlen( $text ),
				)
			);
			throw $refusal;
		}
	}

	/**
	 * The text of one segment with the numbers another segment gives the same
	 * markup, so a translation that names two links the other way round keeps
	 * each at its words. Without a counterpart for all of its markup, the
	 * text as it is when it fits, else null.
	 *
	 * @param Segment $from Segment the text is from.
	 * @param Segment $to   Segment it is written into.
	 * @return string|null
	 */
	public static function renumbered( Segment $from, Segment $to ): ?string {
		$numbers = array();
		$waiting = array();

		foreach ( $to->placeholders as $placeholder ) {
			$waiting[ $placeholder->number ] = array( $placeholder->paired, $placeholder->markup );
		}

		foreach ( array( true, false ) as $same_number ) {
			foreach ( $from->placeholders as $placeholder ) {
				$shape = array( $placeholder->paired, $placeholder->markup );
				$found = $same_number
					? ( ( $waiting[ $placeholder->number ] ?? null ) === $shape ? $placeholder->number : false )
					: array_search( $shape, $waiting, true );

				if ( ! isset( $numbers[ $placeholder->number ] ) && false !== $found ) {
					$numbers[ $placeholder->number ] = $found;
					unset( $waiting[ $found ] );
				}
			}
		}

		if ( array() !== $waiting || count( $numbers ) !== count( $from->placeholders ) ) {
			return array() === self::problems( $to, $from->text ) ? $from->text : null;
		}

		$text = '';

		foreach ( self::pieces( $from->text ) as $piece ) {
			$text .= 'text' === $piece['type'] ? $piece['value'] : str_replace( (string) $piece['number'], (string) $numbers[ $piece['number'] ], $piece['value'] );
		}

		return $text;
	}

	/**
	 * A problem entry.
	 *
	 * @param string $problem     `missing`, `extra` or `crossed`.
	 * @param string $placeholder The marker.
	 * @return Problem
	 */
	private static function problem( string $problem, string $placeholder ): array {
		return array(
			'problem'     => $problem,
			'placeholder' => $placeholder,
		);
	}
}
