<?php
/**
 * Parts written anew where they stand.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Finds out how a unit of the translation can answer a changed unit of the
 * original without being rebuilt: a text written anew takes the place of
 * the one it replaces, an image gets its first alternative text or loses
 * it. Everything around the texts stays the translation's own, such as an
 * image, a link or an alignment a person chose for it.
 *
 * That works when the unit's own texts answer each other one by one, and
 * when the original changed nothing else about the unit since the last
 * update.
 */
final class Rewriting {

	/**
	 * Create the search.
	 *
	 * @param PlanDraft $draft Draft.
	 * @param UnitPairs $pairs Which units answer each other.
	 */
	public function __construct( private readonly PlanDraft $draft, private readonly UnitPairs $pairs ) {
	}

	/**
	 * The operations that make a unit of the translation answer its unit of
	 * the original, or null when it has to be rebuilt for that.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The unit that answers it.
	 * @return list<array<string,mixed>>|null
	 */
	public function operations( Unit $unit, Unit $existing ): ?array {
		if ( $unit->name !== $existing->name || $unit->tight !== $existing->tight || ! $this->pairs->keeps_frame( $unit, $existing ) ) {
			return null;
		}

		list( $ours, $alts )         = self::split( $this->draft->source->content(), $unit );
		list( $theirs, $their_alts ) = self::split( $this->draft->target->content(), $existing );

		if ( count( $ours ) !== count( $theirs ) ) {
			return null;
		}

		$operations = array();

		foreach ( $ours as $index => $text ) {
			if ( $this->is_kept( $text, $theirs[ $index ] ) ) {
				continue;
			}

			if ( ! $this->is_replaced( $text, $theirs[ $index ] ) ) {
				return null;
			}

			$operations[] = self::text( $existing, $theirs[ $index ], $text );
		}

		$images = $this->images( $unit, $existing, $alts, $their_alts );

		return null === $images ? null : array_merge( $operations, $images );
	}

	/**
	 * The operations on a unit's images.
	 *
	 * @param Unit                  $unit     Unit of the original.
	 * @param Unit                  $existing The unit that answers it.
	 * @param array<string,Segment> $alts     Alternative texts of the original's unit, by key.
	 * @param array<string,Segment> $theirs   Those of the translation's.
	 * @return list<array<string,mixed>>|null
	 */
	private function images( Unit $unit, Unit $existing, array $alts, array $theirs ): ?array {
		if ( array() === $alts && array() === $theirs ) {
			return array();
		}

		$source     = $this->draft->source->content();
		$target     = $this->draft->target->content();
		$ours       = UnitImages::of( $source, $unit );
		$others     = UnitImages::of( $target, $existing );
		$operations = array();

		if ( count( $ours ) !== count( $others ) ) {
			return null;
		}

		foreach ( $ours as $index => $image ) {
			$other = $others[ $index ];
			$text  = self::take( $alts, $image );
			$there = self::take( $theirs, $other );

			if ( ( null === $text && null === $there ) || ( null !== $text && null !== $there && $this->is_kept( $text, $there ) ) ) {
				continue;
			}

			$fits = $this->pairs->answers_image( substr( $source->content, $image['start'], $image['end'] - $image['start'] ), substr( $target->content, $other['start'], $other['end'] - $other['start'] ) );

			if ( ! $fits || ( null !== $text && ! isset( $this->draft->new[ $text->key ] ) ) || ( null !== $there && ! isset( $this->draft->removing[ $there->key ] ) ) ) {
				return null;
			}

			if ( null !== $text && null !== $there && $text->destination === $there->destination ) {
				$operations[] = self::text( $existing, $there, $text );
			} elseif ( null !== $text && null === $there && $text->destination === $other['destination'] ) {
				$operations[] = array(
					'op'     => 'alt',
					'unit'   => $existing->key,
					'image'  => $index,
					'source' => $text->key,
				);
			} elseif ( null === $text ) {
				$operations[] = array(
					'op'     => 'empty',
					'unit'   => $existing->key,
					'target' => $there->key,
				);
			} else {
				return null;
			}
		}//end foreach

		// An alternative text that is in no image, such as one in a block's settings.
		return array() === $alts && array() === $theirs ? $operations : null;
	}

	/**
	 * Whether a part of the translation is the one kept for a part of the original.
	 *
	 * @param Segment $text  Part of the original.
	 * @param Segment $there Part of the translation.
	 * @return bool
	 */
	private function is_kept( Segment $text, Segment $there ): bool {
		return ( $this->draft->target_for[ $text->key ] ?? null ) === $there->key && ! isset( $this->draft->removing[ $there->key ] );
	}

	/**
	 * Whether a new part of the original can be written over a part of the
	 * translation that goes: both are written the same way, and neither has
	 * another part inside it.
	 *
	 * @param Segment $text  Part of the original.
	 * @param Segment $there Part of the translation.
	 * @return bool
	 */
	private function is_replaced( Segment $text, Segment $there ): bool {
		return isset( $this->draft->new[ $text->key ], $this->draft->removing[ $there->key ] ) && Plan::INSERT === $this->draft->actions[ $text->key ]
			&& $text->destination === $there->destination && $text->line_prefix === $there->line_prefix
			&& array() === $this->draft->source->content()->segments_inside( $text ) && array() === $this->draft->target->content()->segments_inside( $there );
	}

	/**
	 * Write a new text over a part that goes.
	 *
	 * @param Unit    $existing The translation's unit.
	 * @param Segment $there    The part in it.
	 * @param Segment $text     The original's part.
	 * @return array<string,mixed>
	 */
	private static function text( Unit $existing, Segment $there, Segment $text ): array {
		return array(
			'op'     => 'text',
			'unit'   => $existing->key,
			'target' => $there->key,
			'source' => $text->key,
			'markup' => true,
		);
	}

	/**
	 * A unit's own parts: its texts in order, and the alternative texts of its images by key.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit.
	 * @return array{0:list<Segment>,1:array<string,Segment>}
	 */
	private static function split( SegmentedContent $content, Unit $unit ): array {
		$texts = array();
		$alts  = array();

		foreach ( $content->segments_within( $unit ) as $segment ) {
			if ( $segment->unit !== $unit->key ) {
				continue;
			}

			if ( Segment::KIND_IMAGE_TEXT === $segment->kind ) {
				$alts[ $segment->key ] = $segment;
			} else {
				$texts[] = $segment;
			}
		}

		return array( $texts, $alts );
	}

	/**
	 * Take an image's alternative text out of a list.
	 *
	 * @param array<string,Segment> $alts  Alternative texts by key.
	 * @param array                 $image Image.
	 * @phpstan-param array{start:int,end:int} $image
	 * @return Segment|null
	 */
	private static function take( array &$alts, array $image ): ?Segment {
		foreach ( $alts as $key => $segment ) {
			if ( $segment->start >= $image['start'] && $segment->end <= $image['end'] ) {
				unset( $alts[ $key ] );

				return $segment;
			}
		}

		return null;
	}
}
