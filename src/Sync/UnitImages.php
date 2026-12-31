<?php
/**
 * The images of a unit.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Finds the images in a unit, with and without an alternative text, and
 * where the text goes. An image without one is no part, so the segments do
 * not name its place.
 *
 * @phpstan-type Image array{start:int,end:int,from:int,to:int,opens:string,closes:string,destination:Destination}
 */
final class UnitImages {

	/**
	 * An HTML image, or a Markdown one.
	 */
	private const IMAGE = '~<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|!\[(?<text>(?:\\\\.|[^\]\\\\])*)\]\([^)]*\)~i';

	/**
	 * The attribute with an image's alternative text, after the others.
	 */
	private const ALT = '~^<img(?:[\s/]+(?!alt[\s=/>])[^\s=/>"\']+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+))?)*[\s/]+(?<attribute>alt(?:\s*=\s*(?:"(?<double>[^"]*)"|\'(?<single>[^\']*)\'|[^\s>"\']+))?)(?=[\s/>])~i';

	/**
	 * The images that belong to a unit, in order, without those of the units
	 * inside it: each with its place, where its alternative text goes, and
	 * what is written around the text there.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit.
	 * @return list<Image>
	 */
	public static function of( SegmentedContent $content, Unit $unit ): array {
		if ( ! preg_match_all( self::IMAGE, $content->fragment( $unit->key ), $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			return array();
		}

		$images = array();
		$inner  = $content->inner_units( $unit->key );

		foreach ( $matches as $match ) {
			$start = $unit->start + $match[0][1];
			$end   = $start + strlen( (string) $match[0][0] );

			foreach ( $inner as $other ) {
				if ( $start >= $other->start && $end <= $other->end ) {
					continue 2;
				}
			}

			$images[] = self::image( (string) $match[0][0], $start, isset( $match['text'][0] ) ? strlen( $match['text'][0] ) : null );
		}

		return $images;
	}

	/**
	 * An image with the place of its alternative text.
	 *
	 * @param string   $markup The image.
	 * @param int      $start  Where it starts.
	 * @param int|null $length How long the alternative text of a Markdown image is, null for an HTML one.
	 * @return Image
	 */
	private static function image( string $markup, int $start, ?int $length ): array {
		$from   = 4;
		$to     = 4;
		$opens  = ' alt="';
		$closes = '"';

		if ( null !== $length ) {
			$from   = 2;
			$to     = 2 + $length;
			$opens  = '';
			$closes = '';
		} elseif ( preg_match( self::ALT, $markup, $alt, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			$value = null === $alt['double'][0] ? $alt['single'] : $alt['double'];

			if ( null !== $value[0] ) {
				$from   = $value[1];
				$to     = $from + strlen( $value[0] );
				$opens  = '';
				$closes = '';
			} else {
				$from  = $alt['attribute'][1];
				$to    = $from + strlen( (string) $alt['attribute'][0] );
				$opens = 'alt="';
			}
		}

		return array(
			'start'       => $start,
			'end'         => $start + strlen( $markup ),
			'from'        => $start + $from,
			'to'          => $start + $to,
			'opens'       => $opens,
			'closes'      => $closes,
			'destination' => null === $length ? Destination::HtmlAttribute : Destination::MarkdownAlt,
		);
	}
}
