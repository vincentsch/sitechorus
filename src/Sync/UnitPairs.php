<?php
/**
 * Pairs the units of an original with those of its translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * Works out which unit of a translation answers which unit of the original,
 * so an update knows where a part belongs and what is there already.
 *
 * 1. Units that share parts the translation keeps are paired by them, the
 *    ones with the most in common first, so a group stays the same group
 *    when a part of it is new, moved or gone.
 * 2. Between two units paired like that, the units that are left are paired
 *    in order: first what shows the same (an image, a form, a ruler), then
 *    units of the same name. A paragraph written anew is thereby replaced
 *    where it stands, and an image that gains or loses its text is still the
 *    same image. This goes on inside each pair.
 * 3. The only two units left that show the same thing in different places
 *    are paired as strays: it moved. So are an image of the original that
 *    the translation no longer shows and the one a person put there, and a
 *    code block or anything else without a text that a person changed.
 *
 * A unit that holds only what a person added answers nothing, unless it
 * shows the same: an image a person gave a text is still that image.
 */
final class UnitPairs {

	/**
	 * Largest table for pairing what is left between two pairs; more is
	 * paired with a short look ahead.
	 */
	private const MAX_CELLS = 40000;

	/**
	 * How far to look ahead when there is too much for the table.
	 */
	private const LOOK_AHEAD = 20;

	/**
	 * The translation's unit by the original's unit.
	 *
	 * @var array<string,string>
	 */
	private array $target_of = array();

	/**
	 * The original's unit by the translation's unit.
	 *
	 * @var array<string,string>
	 */
	private array $source_of = array();

	/**
	 * Units of the original paired without a part that the translation keeps.
	 *
	 * @var array<string,true>
	 */
	private array $free = array();

	/**
	 * The translation's unit by the original's unit that shows the same in another place.
	 *
	 * @var array<string,string>
	 */
	private array $strays = array();

	/**
	 * Those among them that show what a person put there instead.
	 *
	 * @var array<string,true>
	 */
	private array $exchanged = array();

	/**
	 * The translation's units that answer one of the original, and those around them.
	 *
	 * @var array<string,true>
	 */
	private array $staying = array();

	/**
	 * What units show, by content and unit key.
	 *
	 * @var array<string,string>
	 */
	private array $shown = array();

	/**
	 * The translation's units without a text and without a partner that show
	 * something; null until asked for.
	 *
	 * @var list<Unit>|null
	 */
	private ?array $single = null;

	/**
	 * How often the original shows each medium; null until asked for.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $all_shown = null;

	/**
	 * The original's units without a text, each with its hash; null until
	 * asked for.
	 *
	 * @var list<array{0:Unit,1:string}>|null
	 */
	private ?array $hashes = null;

	/**
	 * The original's medium that a person's stands for; null until asked for.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $stands_for = null;

	/**
	 * Which units are the same but for their texts, by both keys.
	 *
	 * @var array<string,bool>
	 */
	private array $frames = array();

	/**
	 * Whether units of the translation have markup of their own, by key.
	 *
	 * @var array<string,bool>
	 */
	private array $own = array();

	/**
	 * The translation's units without a text that are a person's; null until
	 * asked for.
	 *
	 * @var list<Unit>|null
	 */
	private ?array $own_textless = null;

	/**
	 * The kept parts, by the translation's key.
	 *
	 * @var array<string,string>
	 */
	private readonly array $kept_there;

	/**
	 * Create the pairs.
	 *
	 * @param SegmentedContent     $source   The original's content.
	 * @param SegmentedContent     $target   The translation's content.
	 * @param array<string,string> $kept     Parts the translation keeps: its key by the original's key.
	 * @param array<string,true>   $moving   Those among them that move, by the original's key.
	 * @param array<string,true>   $added    Parts the translation does not have yet, by the original's key.
	 * @param array<string,true>   $removing Parts the original no longer has, by the translation's key.
	 * @param KnownMarkup|null     $known    The original's markup when the translation was last updated, null when nobody noted it.
	 * @param array<string,int>    $entries  The baseline entry of each of the original's parts that has one, by key.
	 */
	public function __construct(
		private readonly SegmentedContent $source,
		private readonly SegmentedContent $target,
		private readonly array $kept,
		private readonly array $moving,
		private readonly array $added,
		private readonly array $removing,
		private readonly ?KnownMarkup $known = null,
		private readonly array $entries = array()
	) {
		$this->kept_there = array_flip( $kept );
		$this->pair_kept();

		$waiting = array( array( null, null ) );

		foreach ( $this->target_of as $key => $partner ) {
			$waiting[] = array( (string) $key, $partner );
		}

		while ( array() !== $waiting ) {
			list( $key, $partner ) = array_pop( $waiting );

			foreach ( $this->pair_inside( $key, $partner ) as $pair ) {
				$waiting[] = $pair;
			}
		}

		$this->pair_images_in_blocks();
		$this->pair_strays();

		foreach ( array_merge( array_values( $this->target_of ), array_values( $this->strays ) ) as $key ) {
			$unit = $target->unit( $key );

			while ( null !== $unit && ! isset( $this->staying[ $unit->key ] ) ) {
				$this->staying[ $unit->key ] = true;
				$unit                        = $target->enclosing_unit( $unit->key );
			}
		}
	}

	/**
	 * The translation's unit that answers a unit of the original in its place, or
	 * that moves there with its parts.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return Unit|null
	 */
	public function target_of( Unit $unit ): ?Unit {
		return $this->target->unit( $this->target_of[ $unit->key ] ?? '' );
	}

	/**
	 * The original's unit that a unit of the translation answers, also when
	 * it shows the same in another place.
	 *
	 * @param Unit $unit Unit of the translation.
	 * @return Unit|null
	 */
	public function source_of( Unit $unit ): ?Unit {
		return $this->source->unit( $this->source_of[ $unit->key ] ?? '' );
	}

	/**
	 * Whether a unit of the original shows what the translation has in another place.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return bool
	 */
	public function is_stray( Unit $unit ): bool {
		return isset( $this->strays[ $unit->key ] );
	}

	/**
	 * Pair two units without a text that are known to answer each other,
	 * because the original's was as the translation's is.
	 *
	 * @param Unit $unit  Unit of the original.
	 * @param Unit $other Unit of the translation.
	 */
	public function pair( Unit $unit, Unit $other ): void {
		unset( $this->strays[ $unit->key ] );
		$this->target_of[ $unit->key ]  = $other->key;
		$this->source_of[ $other->key ] = $unit->key;
		$this->single                   = null;

		for ( $around = $other; null !== $around; $around = $this->target->enclosing_unit( $around->key ) ) {
			$this->staying[ $around->key ] = true;
		}
	}

	/**
	 * The translation's unit in another place that shows what a unit of the
	 * original shows.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return Unit|null
	 */
	public function stray_of( Unit $unit ): ?Unit {
		return $this->target->unit( $this->strays[ $unit->key ] ?? '' );
	}

	/**
	 * The translation's unit in another place that shows what a person put
	 * there instead of what a unit of the original shows.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return Unit|null
	 */
	public function exchanged_for( Unit $unit ): ?Unit {
		return isset( $this->exchanged[ $unit->key ] ) ? $this->target->unit( $this->strays[ $unit->key ] ) : null;
	}

	/**
	 * What a block of the translation has where the original's has a unit
	 * without a text in its own markup, such as the image of a Media & Text
	 * block: the only one of its kind in both. It answers that one, whatever
	 * it shows and wherever the block stands now.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return Unit|null
	 */
	public function in_same_block( Unit $unit ): ?Unit {
		$around = 'block' === $unit->kind ? null : $this->source->enclosing_unit( $unit->key );
		$block  = null === $around || 'block' !== $around->kind ? null : $this->target_of( $around );
		$alike  = static fn ( SegmentedContent $content, Unit $in ): array => array_values( array_filter( $content->inner_units( $in->key ), static fn ( Unit $other ): bool => $other->name === $unit->name && array() === $content->segments_within( $other ) ) );
		$theirs = null === $around || null === $block || 1 !== count( $alike( $this->source, $around ) ) ? array() : $alike( $this->target, $block );

		return 1 === count( $theirs ) ? $theirs[0] : null;
	}

	/**
	 * Whether a unit of the translation, or one inside it, answers a unit of the original.
	 *
	 * @param Unit $unit Unit of the translation.
	 * @return bool
	 */
	public function stays( Unit $unit ): bool {
		return isset( $this->staying[ $unit->key ] );
	}

	/**
	 * The translation's units that answer a unit of the original or what is
	 * inside it, without a part the translation keeps.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return list<Unit>
	 */
	public function without_kept_parts( Unit $unit ): array {
		$partner = isset( $this->free[ $unit->key ] ) ? $this->target_of[ $unit->key ] : ( $this->strays[ $unit->key ] ?? null );
		$found   = null === $partner ? null : $this->target->unit( $partner );

		if ( null !== $found ) {
			return array( $found );
		}

		$units = array();

		foreach ( $this->source->inner_units( $unit->key ) as $inner ) {
			$units = array_merge( $units, $this->without_kept_parts( $inner ) );
		}

		return $units;
	}

	/**
	 * The translation's units without a text that a unit of the original
	 * stands for because it shows the same and nothing else in the original
	 * does: an image that got a caption, or that is in a new group now.
	 *
	 * @param Unit $unit Unit of the original.
	 * @return list<Unit>
	 */
	public function twins( Unit $unit ): array {
		$this->single ??= $this->without_texts_or_partner( $this->target, $this->source_of );

		if ( array() === $this->single ) {
			return array();
		}

		$ours  = array_count_values( $this->media_of( $this->source, $unit ) );
		$all   = $this->all_shown();
		$twins = array();

		foreach ( $this->single as $single ) {
			if ( $this->is_known_by_markup( $this->target, $single ) && ! $this->holds_the_same( $unit, $single ) ) {
				continue;
			}

			foreach ( array_count_values( $this->media_of( $this->target, $single ) ) as $medium => $count ) {
				if ( ( $ours[ $medium ] ?? 0 ) < $count || $ours[ $medium ] !== $all[ $medium ] ) {
					continue 2;
				}
			}

			$twins[] = $single;
		}

		return $twins;
	}

	/**
	 * Whether only the markup of a unit says which one it is. One ruler or
	 * form shows what any other does, and a code block shows no medium at all.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit without a text.
	 * @return bool
	 */
	private function is_known_by_markup( SegmentedContent $content, Unit $unit ): bool {
		return array() === array_diff( $this->media_of( $content, $unit ), ShownMedia::WITHOUT_ADDRESS );
	}

	/**
	 * Whether a unit of the original is, or has inside it, the same unit
	 * without a text as the translation.
	 *
	 * @param Unit $unit   Unit of the original.
	 * @param Unit $single The translation's unit.
	 * @return bool
	 */
	private function holds_the_same( Unit $unit, Unit $single ): bool {
		$hash = Outline::hash( $this->target, $single );

		foreach ( $this->hashes() as list( $inner, $own ) ) {
			if ( $own === $hash && $inner->start >= $unit->start && $inner->end <= $unit->end ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a unit of the original in place of the translation's would
	 * bring back something without a text that a person removed there, such
	 * as a code block, or put it there twice because they moved it.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The translation's unit.
	 * @return bool
	 */
	public function brings_back( Unit $unit, Unit $existing ): bool {
		$known = array_count_values( array_column( $this->known->outline->textless ?? array(), 'hash' ) );
		$now   = array();
		$ours  = array();
		$there = array();
		$all   = array();

		foreach ( array() === $known ? array() : $this->hashes() as list( $inner, $hash ) ) {
			$now[ $hash ] = ( $now[ $hash ] ?? 0 ) + 1;

			if ( $inner->start >= $unit->start && $inner->end <= $unit->end ) {
				$ours[ $hash ] = ( $ours[ $hash ] ?? 0 ) + 1;
			}
		}

		foreach ( array() === $ours ? array() : Outline::textless( $this->target, static fn (): bool => true ) as $inner ) {
			$hash         = Outline::hash( $this->target, $inner );
			$all[ $hash ] = ( $all[ $hash ] ?? 0 ) + 1;

			if ( $inner->start >= $existing->start && $inner->end <= $existing->end ) {
				$there[ $hash ] = ( $there[ $hash ] ?? 0 ) + 1;
			}
		}

		foreach ( $ours as $hash => $count ) {
			if ( ( $there[ $hash ] ?? 0 ) < $count && ( ( $all[ $hash ] ?? 0 ) < ( $known[ $hash ] ?? 0 ) || ( $all[ $hash ] ?? 0 ) >= $now[ $hash ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The original's units without a text, those inside others too, each
	 * with its hash.
	 *
	 * @return list<array{0:Unit,1:string}>
	 */
	private function hashes(): array {
		$this->hashes ??= array_map( fn ( Unit $unit ): array => array( $unit, Outline::hash( $this->source, $unit ) ), Outline::textless( $this->source, static fn (): bool => true ) );

		return $this->hashes;
	}

	/**
	 * Units of the original without a text that show something the
	 * translation has no unit for.
	 *
	 * @return list<Unit>
	 */
	public function unanswered_media(): array {
		return $this->without_texts_or_partner( $this->source, $this->target_of + $this->strays );
	}

	/**
	 * What a unit of the translation shows that is gone once a unit of the
	 * original is in its place, or none.
	 *
	 * @param Unit      $existing The translation's unit.
	 * @param Unit|null $unit     Unit of the original.
	 * @return list<string>
	 */
	public function media_lost( Unit $existing, ?Unit $unit ): array {
		return ShownMedia::without( $this->media_of( $this->target, $existing ), null === $unit ? array() : $this->media_of( $this->source, $unit ) );
	}

	/**
	 * Whether everything a unit of the original shows is among media.
	 *
	 * @param Unit     $unit  Unit of the original.
	 * @param string[] $media Media.
	 * @phpstan-param list<string> $media
	 * @return bool
	 */
	public function is_among( Unit $unit, array $media ): bool {
		return array() === ShownMedia::without( $this->media_of( $this->source, $unit ), $media );
	}

	/**
	 * Units without a text and without a partner that show something, only
	 * the outer one of several around the same.
	 *
	 * @param SegmentedContent     $content Content.
	 * @param array<string,string> $paired  Its units that have a partner.
	 * @return list<Unit>
	 */
	private function without_texts_or_partner( SegmentedContent $content, array $paired ): array {
		$units = array();
		$end   = 0;

		foreach ( $content->units() as $unit ) {
			if ( $unit->start >= $end && ! isset( $paired[ $unit->key ] ) && array() === $content->segments_within( $unit ) && '' !== $this->shown( $content, $unit ) ) {
				$units[] = $unit;
				$end     = $unit->end;
			}
		}

		return $units;
	}

	/**
	 * Whether the translation's unit shows media, has a link or holds a code
	 * block or the like outside its texts that a person put there: neither the
	 * original's unit has it, nor did the original when the translation was
	 * last updated.
	 *
	 * A baseline from before SiteChorus kept that leaves open whether the
	 * person or the original changed it. What is only in the translation then
	 * counts as the person's, but in a single unit not when the original
	 * shows something else there, because the original often swaps an image,
	 * and a link not at all.
	 *
	 * @param Unit|null            $unit     Unit of the original, null for all of it.
	 * @param Unit|null            $existing The translation's unit, null for all of it.
	 * @param array<string,string> $whole    Units inside it that stay the translation's own: their keys there by the original's.
	 * @return bool
	 */
	public function shows_more( ?Unit $unit, ?Unit $existing, array $whole = array() ): bool {
		if ( $this->holds_own_textless( $existing, $whole ) ) {
			return true;
		}

		$links  = null !== $this->known || null === $unit;
		$ours   = array_merge( $this->media_of( $this->source, $unit ), $links ? ShownMedia::links( $this->source->without_texts( $unit ) ) : array() );
		$theirs = $this->outside_texts( $existing, $links );
		$known  = $this->known->media ?? array();

		foreach ( $whole as $key => $partner ) {
			$ours   = ShownMedia::without( $ours, array_merge( $this->media_of( $this->source, $this->source->unit( $key ) ), ShownMedia::links( $this->source->without_texts( $this->source->unit( $key ) ) ) ) );
			$theirs = ShownMedia::without( $theirs, $this->outside_texts( $this->target->unit( $partner ), true ) );
		}

		foreach ( null !== $this->known ? array() : ( null === $existing ? $this->target->segments() : $this->target->segments_within( $existing ) ) as $segment ) {
			if ( Segment::KIND_IMAGE_TEXT === $segment->kind && isset( $this->removing[ $segment->key ] ) ) {
				// The original removed it: the image was most likely the original's.
				$known = array_merge( $known, ShownMedia::in( $this->image_around( $segment ) ) );
			}
		}

		$added = ShownMedia::without( ShownMedia::without( $theirs, $ours ), ShownMedia::without( $known, $ours ) );

		return array() !== $added && ( null !== $this->known || null === $unit || array() === ShownMedia::without( $ours, $this->media_of( $this->target, $existing ) ) );
	}

	/**
	 * Whether a unit of the translation shows or links to something outside
	 * its texts that is a person's, and would be gone with it.
	 *
	 * @param Unit                 $existing The translation's unit.
	 * @param array<string,string> $whole    Units that stay the translation's own: their keys there by the original's.
	 * @return bool
	 */
	public function shows_own( Unit $existing, array $whole ): bool {
		if ( null === $this->known ) {
			return false;
		}

		if ( $this->holds_own_textless( $existing, $whole ) ) {
			return true;
		}

		$own = array_diff( $this->outside_texts( $existing, true ), $this->known->media, array_map( 'strval', array_keys( $this->all_shown() ) ), ShownMedia::links( $this->source->without_texts() ) );

		foreach ( array() === $own ? array() : $whole as $partner ) {
			$unit = $this->target->require_unit( $partner );

			if ( $unit->start >= $existing->start && $unit->end <= $existing->end ) {
				$own = ShownMedia::without( array_values( $own ), $this->outside_texts( $unit, true ) );
			} elseif ( $existing->start >= $unit->start && $existing->end <= $unit->end ) {
				return false;
			}
		}

		return array() !== $own;
	}

	/**
	 * What a unit of the translation shows or links to outside its texts.
	 *
	 * @param Unit|null $existing The translation's unit, null for all of it.
	 * @param bool      $links    Whether links count.
	 * @return list<string>
	 */
	private function outside_texts( ?Unit $existing, bool $links ): array {
		$markup = $this->target->without_texts( $existing );

		return array_merge( ShownMedia::in( $markup ), $links ? ShownMedia::links( $markup ) : array() );
	}

	/**
	 * Whether a unit of the translation holds something without a text that
	 * a person put there, such as an image beside a paragraph.
	 *
	 * @param Unit                 $existing The translation's unit.
	 * @param array<string,string> $whole    Units that stay the translation's own elsewhere: their keys there by the original's.
	 * @return bool
	 */
	public function holds_added( Unit $existing, array $whole = array() ): bool {
		if ( null === $this->known || in_array( $existing->key, $whole, true ) ) {
			return false;
		}

		if ( $this->holds_own_textless( $existing, $whole ) ) {
			return true;
		}

		if ( array() === $this->target->segments_within( $existing ) ) {
			$added = array_values( array_diff( $this->media_of( $this->target, $existing ), $this->known->media, array_map( 'strval', array_keys( $this->all_shown() ) ) ) );

			foreach ( array() === $added ? array() : $whole as $partner ) {
				$unit  = $this->target->require_unit( $partner );
				$added = $unit->start >= $existing->start && $unit->end <= $existing->end ? ShownMedia::without( $added, $this->media_of( $this->target, $unit ) ) : $added;
			}

			return array() !== $added;
		}

		foreach ( $this->target->inner_units( $existing->key ) as $unit ) {
			if ( $this->holds_added( $unit, $whole ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The units inside a unit of the original whose answer goes over whole
	 * when what is around them is written anew: a person changed its markup,
	 * and its texts are the ones the translation keeps.
	 *
	 * @param Unit|null                 $unit Unit of the original, null for all of it.
	 * @param array<string,string|null> $fill The translation's part by the original's, null for a new text.
	 * @return array<string,string> The translation's unit by the original's.
	 */
	public function own_units( ?Unit $unit, array $fill ): array {
		if ( null === $this->known ) {
			return array();
		}

		$found   = array();
		$waiting = null === $unit ? $this->source->inner_units( null ) : array( $unit );

		while ( array() !== $waiting ) {
			$next     = array_pop( $waiting );
			$existing = $this->target_of( $next ) ?? $this->target->unit( $this->strays[ $next->key ] ?? '' );

			if ( null !== $existing && $next->name === $existing->name && $next->tight === $existing->tight && $this->is_own( $existing ) && $this->has_same_texts( $next, $existing, $fill ) ) {
				$found[ $next->key ] = $existing->key;
			} else {
				array_push( $waiting, ...$this->source->inner_units( $next->key ) );
			}
		}

		return $found;
	}

	/**
	 * Whether two units have the same texts in the same order.
	 *
	 * @param Unit                      $unit     Unit of the original.
	 * @param Unit                      $existing The translation's unit.
	 * @param array<string,string|null> $fill     The translation's part by the original's, null for a new text.
	 * @return bool
	 */
	private function has_same_texts( Unit $unit, Unit $existing, array $fill ): bool {
		$wanted = array_map( static fn ( Segment $segment ): ?string => $fill[ $segment->key ] ?? null, $this->source->segments_within( $unit ) );

		return array_map( static fn ( Segment $segment ): string => $segment->key, $this->target->segments_within( $existing ) ) === $wanted;
	}

	/**
	 * Whether the translation's unit shows something that the original shows
	 * in another unit and not in this one.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The translation's unit.
	 * @return bool
	 */
	public function shows_another( Unit $unit, Unit $existing ): bool {
		$others = ShownMedia::without( $this->media_of( $this->target, $existing ), $this->media_of( $this->source, $unit ) );

		return array() !== $others && array() !== array_intersect_key( array_flip( $others ), $this->all_shown() );
	}

	/**
	 * How often the original shows each medium.
	 *
	 * @return array<string,int>
	 */
	private function all_shown(): array {
		$this->all_shown ??= array_count_values( ShownMedia::in( $this->source->content ) );

		return $this->all_shown;
	}

	/**
	 * The image a text of the translation belongs to: its tag, or its Markdown.
	 *
	 * @param Segment $segment Text of an image.
	 * @return string
	 */
	private function image_around( Segment $segment ): string {
		$content  = $this->target->content;
		$markdown = '![' === substr( $content, max( 0, $segment->start - 2 ), 2 );
		$start    = $markdown ? $segment->start - 2 : (int) strrpos( substr( $content, 0, $segment->start ), '<' );
		$end      = strpos( $content, $markdown ? ')' : '>', $segment->end );

		return substr( $content, $start, ( false === $end ? strlen( $content ) : $end + 1 ) - $start );
	}

	/**
	 * Whether a unit of the translation keeps what is around its texts when
	 * the original's unit gets new ones: it is the same in both, or the
	 * translation's is a person's. Else the original changed it.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The translation's unit.
	 * @return bool
	 */
	public function keeps_frame( Unit $unit, Unit $existing ): bool {
		return $this->is_own( $existing ) || $this->source->frame( $unit ) === $this->target->frame( $existing );
	}

	/**
	 * Whether a person changed the markup of a unit of the translation: the
	 * original had none like it when the translation was last updated.
	 *
	 * @param Unit $existing The translation's unit.
	 * @return bool
	 */
	public function is_own( Unit $existing ): bool {
		$this->own[ $existing->key ] ??= null !== $this->known && ! $this->known->has_frame( $this->target->frame( $existing ) );

		return $this->own[ $existing->key ];
	}

	/**
	 * Whether an image of the translation answers one of the original: it is
	 * the same, or the one a person put in its place.
	 *
	 * @param string $image Image of the original.
	 * @param string $other Image of the translation.
	 * @return bool
	 */
	public function answers_image( string $image, string $other ): bool {
		$ours   = ShownMedia::in( $image );
		$theirs = ShownMedia::in( $other );

		return $ours === $theirs || $this->are_exchanged( $ours, $theirs );
	}

	/**
	 * Whether a person put other media in the place of the original's: the
	 * original never showed the translation's, and the translation no longer
	 * shows those the original already had. Where the order says which one
	 * stands for which, only those.
	 *
	 * @param string[] $ours   Media of the original.
	 * @param string[] $theirs Media of the translation.
	 * @phpstan-param list<string> $ours
	 * @phpstan-param list<string> $theirs
	 * @return bool
	 */
	private function are_exchanged( array $ours, array $theirs ): bool {
		return null !== $this->known && array() !== $ours && array() !== $theirs
			&& array() === array_intersect( $theirs, $this->known->media, $theirs ) && array() === array_intersect_key( $this->all_shown(), array_flip( $theirs ) )
			&& array() === array_diff( $ours, $this->known->media ) && array() === array_intersect( $ours, $this->media_of( $this->target, null ) )
			&& array() === array_diff( array_intersect_key( $this->stands_for(), array_flip( $theirs ) ), $ours );
	}

	/**
	 * Which medium of the original a person's stands for, as far as the
	 * order of both says so: between two media both have, as many of the
	 * original's are missing as there are others.
	 *
	 * @return array<string,string> The original's medium by the translation's.
	 */
	private function stands_for(): array {
		if ( null !== $this->stands_for ) {
			return $this->stands_for;
		}

		$this->stands_for = array();

		$before = array_values( array_filter( $this->known->media ?? array(), static fn ( string $medium ): bool => ! str_starts_with( $medium, 'link:' ) ) );
		$now    = $this->media_of( $this->target, null );
		$both   = array_values( array_intersect( $now, $before ) );

		// What both have in another order says nothing about what is between.
		if ( array_values( array_intersect( $before, $now ) ) !== $both ) {
			return array();
		}

		$gaps = static function ( array $media ) use ( $both ): array {
			$gaps = array( array() );
			$next = 0;

			foreach ( $media as $medium ) {
				if ( ( $both[ $next ] ?? null ) === $medium ) {
					$gaps[ ++$next ] = array();
				} else {
					$gaps[ $next ][] = $medium;
				}
			}

			return $gaps;
		};

		$missing = $gaps( $before );

		foreach ( $gaps( $now ) as $place => $others ) {
			if ( count( $others ) === count( $missing[ $place ] ) ) {
				$this->stands_for += array_combine( $others, $missing[ $place ] );
			}
		}

		return $this->stands_for;
	}

	/**
	 * Whether two units are the same but for their texts.
	 *
	 * @param Unit $unit     Unit of the original.
	 * @param Unit $existing The translation's unit.
	 * @return bool
	 */
	public function same_frame( Unit $unit, Unit $existing ): bool {
		$this->frames[ $unit->key . "\0" . $existing->key ] ??= $this->source->without_texts( $unit ) === $this->target->without_texts( $existing );

		return $this->frames[ $unit->key . "\0" . $existing->key ];
	}

	/**
	 * Pair units that share parts the translation keeps.
	 */
	private function pair_kept(): void {
		$inside = array();
		$around = array();
		$common = array();

		foreach ( $this->kept as $key => $partner ) {
			$ours   = $this->units_around( $this->source, (string) $key );
			$theirs = $this->units_around( $this->target, $partner );
			$own    = array( $this->source->segment( (string) $key )?->unit, $this->target->segment( $partner )?->unit );

			foreach ( $ours as $unit ) {
				$inside[ $unit->key ] = ( $inside[ $unit->key ] ?? 0 ) + 1;
			}

			foreach ( $theirs as $unit ) {
				$around[ $unit->key ] = ( $around[ $unit->key ] ?? 0 ) + 1;
			}

			foreach ( $ours as $depth => $unit ) {
				foreach ( $theirs as $other_depth => $other ) {
					// A paragraph typed without tags is still the same with them.
					if ( $unit->name !== $other->name && array( $unit->key, $other->key ) !== $own ) {
						continue;
					}

					$pair                       = $unit->key . "\0" . $other->key;
					$common[ $pair ]['units'] ??= array( $unit, $other );
					$common[ $pair ]['steps'] ??= abs( $depth - $other_depth );
					$common[ $pair ]['parts']   = ( $common[ $pair ]['parts'] ?? 0 ) + 1;
				}
			}
		}//end foreach

		$ranked = array();

		foreach ( $common as $pair ) {
			list( $unit, $other ) = $pair['units'];
			$ranked[]             = array( $unit->name === $other->name ? 0 : 1, -2 * $pair['parts'] / ( $inside[ $unit->key ] + $around[ $other->key ] ), $this->same_opening( $unit, $other ) ? 0 : 1, $pair['steps'], count( $ranked ), $unit, $other );
		}

		usort( $ranked, static fn ( array $a, array $b ): int => array_slice( $a, 0, 5 ) <=> array_slice( $b, 0, 5 ) );

		foreach ( $ranked as list( , , , , , $unit, $other ) ) {
			if ( ! isset( $this->target_of[ $unit->key ] ) && ! isset( $this->source_of[ $other->key ] ) && $this->is_nested_alike( $unit, $other ) ) {
				$this->target_of[ $unit->key ]  = $other->key;
				$this->source_of[ $other->key ] = $unit->key;
			}
		}
	}

	/**
	 * The units around a part, from the innermost out.
	 *
	 * @param SegmentedContent $content Content.
	 * @param string           $key     Segment key.
	 * @return list<Unit>
	 */
	private function units_around( SegmentedContent $content, string $key ): array {
		$segment = $content->segment( $key );
		$units   = array();

		if ( null === $segment ) {
			return $units;
		}

		$unit = $content->unit( $segment->unit );

		while ( null !== $unit ) {
			$units[] = $unit;
			$unit    = $content->enclosing_unit( $unit->key );
		}

		// Elements inside its unit that are around it, such as a `div` in a list item.
		$inner = array() === $units ? null : $units[0];

		while ( null !== $inner ) {
			$found = null;

			foreach ( $content->inner_units( $inner->key ) as $next ) {
				if ( $next->start <= $segment->start && $next->end >= $segment->end ) {
					$found = $next;
					array_unshift( $units, $next );
					break;
				}
			}

			$inner = $found;
		}

		return $units;
	}

	/**
	 * Whether pairing two units keeps every pair around them around them.
	 *
	 * @param Unit $unit  Unit of the original.
	 * @param Unit $other Unit of the translation.
	 * @return bool
	 */
	private function is_nested_alike( Unit $unit, Unit $other ): bool {
		$around = $this->source->enclosing_unit( $unit->key );

		while ( null !== $around ) {
			$partner = $this->target->unit( $this->target_of[ $around->key ] ?? '' );

			if ( null !== $partner && ( $partner->start > $other->start || $partner->end < $other->end ) ) {
				return false;
			}

			$around = $this->source->enclosing_unit( $around->key );
		}

		$around = $this->target->enclosing_unit( $other->key );

		while ( null !== $around ) {
			$partner = $this->source->unit( $this->source_of[ $around->key ] ?? '' );

			if ( null !== $partner && ( $partner->start > $unit->start || $partner->end < $unit->end ) ) {
				return false;
			}

			$around = $this->target->enclosing_unit( $around->key );
		}

		return true;
	}

	/**
	 * Pair what is left directly inside a pair, or at the top for null.
	 *
	 * @param string|null $key     Unit of the original.
	 * @param string|null $partner The translation's unit that answers it.
	 * @return list<array{0:string,1:string}> The new pairs.
	 */
	private function pair_inside( ?string $key, ?string $partner ): array {
		$ours   = $this->source->inner_units( $key );
		$theirs = $this->target->inner_units( $partner );
		$places = array();
		$pairs  = array();

		foreach ( $theirs as $place => $unit ) {
			$places[ $unit->key ] = $place;
		}

		$from    = 0;
		$waiting = array();
		$held_by = array_map( fn ( Unit $unit ): array => $this->places_of( $unit, $places, $this->moving ), $ours );

		if ( array() === array_filter( $held_by ) ) {
			// Everything in here moves, so it moves together: what matters is the order inside.
			$held_by = array_map( fn ( Unit $unit ): array => $this->places_of( $unit, $places, array() ), $ours );
		}

		foreach ( $ours as $index => $unit ) {
			$held = $held_by[ $index ];

			if ( array() !== $held && min( $held ) >= $from ) {
				$pairs   = array_merge( $pairs, $this->pair_between( $waiting, array_slice( $theirs, $from, min( $held ) - $from ) ) );
				$waiting = array();
				$from    = max( $held ) + 1;
			} elseif ( ! isset( $this->target_of[ $unit->key ] ) && $this->may_pair( $this->source, $unit, $this->added ) ) {
				$waiting[] = $unit;
			}
		}

		return array_merge( $pairs, $this->pair_between( $waiting, array_slice( $theirs, $from ) ) );
	}

	/**
	 * Where the kept parts of a unit that do not move are among units of the
	 * translation: at the unit that answers it, or at another when someone
	 * put something around the parts or took it away.
	 *
	 * @param Unit               $unit   Unit of the original.
	 * @param array<string,int>  $places Place of each unit of the translation, by its key.
	 * @param array<string,true> $moving The parts that move.
	 * @return list<int>
	 */
	private function places_of( Unit $unit, array $places, array $moving ): array {
		$found = array();

		foreach ( $this->source->segments_within( $unit ) as $segment ) {
			$partner = isset( $moving[ $segment->key ] ) ? null : $this->target->segment( $this->kept[ $segment->key ] ?? '' );
			$around  = null === $partner ? null : $this->target->unit( $partner->unit );

			while ( null !== $around && ! isset( $places[ $around->key ] ) ) {
				$around = $this->target->enclosing_unit( $around->key );
			}

			if ( null !== $around ) {
				$found[ $places[ $around->key ] ] = true;
			}
		}

		return array_keys( $found );
	}

	/**
	 * Whether a unit can be paired by its place: its own parts are all new
	 * (or all removed), and so is something in it unless it has no text. A
	 * unit of the translation may also hold what a person added.
	 *
	 * @param SegmentedContent   $content Content.
	 * @param Unit               $unit    Unit.
	 * @param array<string,true> $loose   The new or removed parts of the content.
	 * @return bool
	 */
	private function may_pair( SegmentedContent $content, Unit $unit, array $loose ): bool {
		$inner = $content->segments_within( $unit );

		if ( $content === $this->target ) {
			foreach ( $inner as $segment ) {
				if ( isset( $this->kept_there[ $segment->key ] ) ) {
					return false;
				}
			}

			return true;
		}

		$any = array() === $inner;

		foreach ( $inner as $segment ) {
			if ( isset( $this->kept[ $segment->key ] ) || ( $segment->unit === $unit->key && ! isset( $loose[ $segment->key ] ) ) ) {
				return false;
			}

			$any = $any || isset( $loose[ $segment->key ] );
		}

		return $any;
	}

	/**
	 * Pair the units left between two pairs, in order, so that the pairs
	 * have as much in common as possible.
	 *
	 * @param Unit[] $ours   Units of the original.
	 * @param Unit[] $theirs Units of the translation.
	 * @phpstan-param list<Unit> $ours
	 * @phpstan-param list<Unit> $theirs
	 * @return list<array{0:string,1:string}> The new pairs.
	 */
	private function pair_between( array $ours, array $theirs ): array {
		$theirs = array_values( array_filter( $theirs, fn ( Unit $unit ): bool => ! isset( $this->source_of[ $unit->key ] ) && $this->may_pair( $this->target, $unit, $this->removing ) ) );
		$pairs  = array();

		if ( array() === $ours || array() === $theirs ) {
			return array();
		}

		foreach ( count( $ours ) * count( $theirs ) > self::MAX_CELLS ? $this->ahead( $ours, $theirs ) : $this->best( $ours, $theirs ) as $index => $place ) {
			$unit                           = $ours[ $index ];
			$other                          = $theirs[ $place ];
			$this->target_of[ $unit->key ]  = $other->key;
			$this->source_of[ $other->key ] = $unit->key;
			$this->free[ $unit->key ]       = true;
			$pairs[]                        = array( $unit->key, $other->key );
		}

		return $pairs;
	}

	/**
	 * The pairs with the most in common, in order.
	 *
	 * @param Unit[] $ours   Units of the original.
	 * @param Unit[] $theirs Units of the translation.
	 * @phpstan-param list<Unit> $ours
	 * @phpstan-param list<Unit> $theirs
	 * @return array<int,int>
	 */
	private function best( array $ours, array $theirs ): array {
		$rows    = count( $ours );
		$columns = count( $theirs );
		$likes   = array();
		$sums    = array( $rows => array_fill( 0, $columns + 1, 0 ) );

		for ( $i = $rows - 1; $i >= 0; $i-- ) {
			$sums[ $i ] = array( $columns => 0 );

			for ( $j = $columns - 1; $j >= 0; $j-- ) {
				$likes[ $i ][ $j ] = $this->likeness( $ours[ $i ], $theirs[ $j ] );
				$sums[ $i ][ $j ]  = max( $sums[ $i + 1 ][ $j ], $sums[ $i ][ $j + 1 ], $likes[ $i ][ $j ] > 0 ? $sums[ $i + 1 ][ $j + 1 ] + $likes[ $i ][ $j ] : 0 );
			}
		}

		$pairs = array();
		$i     = 0;
		$j     = 0;

		while ( $i < $rows && $j < $columns ) {
			if ( $likes[ $i ][ $j ] > 0 && $sums[ $i ][ $j ] === $sums[ $i + 1 ][ $j + 1 ] + $likes[ $i ][ $j ] ) {
				$pairs[ $i ] = $j;
				++$i;
				++$j;
			} elseif ( $sums[ $i ][ $j ] === $sums[ $i + 1 ][ $j ] ) {
				++$i;
			} else {
				++$j;
			}
		}

		return $pairs;
	}

	/**
	 * Pairs in order when there are too many units for the best ones.
	 *
	 * @param Unit[] $ours   Units of the original.
	 * @param Unit[] $theirs Units of the translation.
	 * @phpstan-param list<Unit> $ours
	 * @phpstan-param list<Unit> $theirs
	 * @return array<int,int>
	 */
	private function ahead( array $ours, array $theirs ): array {
		$pairs = array();
		$from  = 0;

		foreach ( $ours as $index => $unit ) {
			$best  = 0;
			$found = null;

			foreach ( array_slice( $theirs, $from, self::LOOK_AHEAD ) as $step => $other ) {
				$likeness = $this->likeness( $unit, $other );

				if ( $likeness > $best ) {
					$best  = $likeness;
					$found = $from + $step;
				}
			}

			if ( null !== $found ) {
				$pairs[ $index ] = $found;
				$from            = $found + 1;
			}
		}

		return $pairs;
	}

	/**
	 * How much two units have in common, 0 when they do not answer each other.
	 *
	 * @param Unit $unit  Unit of the original.
	 * @param Unit $other Unit of the translation.
	 * @return int
	 */
	private function likeness( Unit $unit, Unit $other ): int {
		if ( $unit->name !== $other->name ) {
			return 0;
		}

		$ours    = $this->source->segments_within( $unit );
		$theirs  = $this->target->segments_within( $other );
		$shown   = $this->shown( $this->source, $unit );
		$there   = $this->shown( $this->target, $other );
		$same    = $shown === $there;
		$opening = $this->same_opening( $unit, $other );
		$holds   = array() !== $this->source->inner_units( $unit->key ) && array() !== $this->target->inner_units( $other->key );

		if ( '' !== $shown && '' !== $there ) {
			$list  = $this->media_of( $this->source, $unit );
			$more  = $this->media_of( $this->target, $other );
			$count = count( $list ) + count( $more );
			$both  = $count - count( ShownMedia::without( $list, $more ) ) - count( ShownMedia::without( $more, $list ) );

			if ( $both > 0 ) {
				// The same images: an image with a caption, or a gallery with another image.
				return 12 + intdiv( 4 * $both, $count );
			}

			if ( $this->are_exchanged( $list, $more ) ) {
				return 12;
			}
		}

		if ( '' !== $shown && array() !== array_intersect( $this->stands_for(), $this->media_of( $this->source, $unit ) ) ) {
			// What a person put in its place is elsewhere.
			return 0;
		}

		foreach ( $theirs as $segment ) {
			if ( $segment->unit === $other->key && ! isset( $this->removing[ $segment->key ] ) ) {
				// Someone's own text.
				return 0;
			}
		}

		if ( array() === $ours && array() === $theirs ) {
			return match ( true ) {
				$this->source->fragment( $unit->key ) === $this->target->fragment( $other->key ) => 16,
				$holds && $opening => 4,
				default => 0,
			};
		}

		if ( array() !== $ours && array() !== $theirs ) {
			$alike = array_map( static fn ( Segment $segment ): string => $segment->kind, $ours ) === array_map( static fn ( Segment $segment ): string => $segment->kind, $theirs );

			return 8 + ( $alike ? 2 : 0 ) + ( $opening ? 1 : 0 );
		}

		return $opening && ( $same || $holds ) ? 2 : 0;
	}

	/**
	 * Pair the image in a block's own markup, such as that of a Media & Text
	 * block, with the one in the answering block when it got, lost or changed
	 * its alternative text: it is the only one of its kind in both, whatever
	 * it shows now.
	 */
	private function pair_images_in_blocks(): void {
		foreach ( $this->target_of as $key => $partner ) {
			if ( 'block' !== $this->source->require_unit( (string) $key )->kind ) {
				continue;
			}

			$ours   = self::images_in( $this->source, (string) $key );
			$theirs = self::images_in( $this->target, $partner );

			foreach ( $ours as $name => $units ) {
				$others = $theirs[ $name ] ?? array();

				if ( 1 !== count( $units ) || 1 !== count( $others ) || isset( $this->target_of[ $units[0]->key ] ) || isset( $this->source_of[ $others[0]->key ] ) ) {
					continue;
				}

				if ( array() !== $this->source->segments_within( $units[0] ) || array() !== $this->target->segments_within( $others[0] ) ) {
					$this->target_of[ $units[0]->key ]  = $others[0]->key;
					$this->source_of[ $others[0]->key ] = $units[0]->key;
				}
			}
		}//end foreach
	}

	/**
	 * The units directly in a block that are no blocks and hold no text but
	 * that of an image, by name.
	 *
	 * @param SegmentedContent $content Content.
	 * @param string           $key     The block's key.
	 * @return array<string,list<Unit>>
	 */
	private static function images_in( SegmentedContent $content, string $key ): array {
		$images = array();

		foreach ( $content->inner_units( $key ) as $unit ) {
			if ( 'block' !== $unit->kind && ! array_filter( $content->segments_within( $unit ), static fn ( Segment $segment ): bool => Segment::KIND_IMAGE_TEXT !== $segment->kind ) ) {
				$images[ $unit->name ][] = $unit;
			}
		}

		return $images;
	}

	/**
	 * Pair the only two units left that show the same, and the only two of
	 * which a person put one in the place of the other.
	 */
	private function pair_strays(): void {
		$ours   = $this->alone( $this->source, $this->target_of, $this->added );
		$theirs = $this->alone( $this->target, $this->source_of, $this->removing );

		foreach ( $ours as $sign => $units ) {
			$others = $theirs[ $sign ] ?? array();

			if ( 1 === count( $units ) && 1 === count( $others ) ) {
				$this->strays[ $units[0] ]     = $others[0];
				$this->source_of[ $others[0] ] = $units[0];
			}
		}

		if ( null !== $this->known ) {
			$this->pair_exchanged( $ours, $theirs );
			$this->pair_changed();
		}
	}

	/**
	 * Pair a code block or another unit without a text that a person changed
	 * with the original's: it stands where the original's stood when the
	 * translation was last updated, and that one is not there any more.
	 */
	private function pair_changed(): void {
		$outline = $this->known?->outline;

		if ( null === $outline || array() === $outline->textless || array() === $this->own_textless() ) {
			return;
		}

		$there   = array_flip( array_intersect_key( $this->kept, $this->entries ) );
		$there   = array_map( fn ( string $key ): int => $this->entries[ $key ], $there );
		$places  = $outline->places( array_values( $there ) );
		$missing = array();
		$others  = array();
		$ours    = array();

		// Those inside others too, such as a ruler in a column.
		foreach ( $outline->textless as $unit ) {
			$missing[ $places[ $unit['after'] ] ?? 0 ][] = array( $unit['name'], $unit['hash'] );
		}

		$units = Outline::textless( $this->target, static fn (): bool => true );
		$after = Outline::entries_before( $this->target, $units, $there );

		foreach ( $units as $unit ) {
			$partner = $this->source_of( $unit );
			$place   = $after[ $unit->key ];
			$hashes  = array( Outline::hash( $this->target, $unit ), null === $partner ? '' : Outline::hash( $this->source, $partner ) );
			$known   = array_filter( $missing[ $place ] ?? array(), static fn ( array $old ): bool => in_array( $old[1], $hashes, true ) );

			if ( array() !== $known ) {
				unset( $missing[ $place ][ array_key_first( $known ) ] );
			} elseif ( null === $partner && $this->is_own( $unit ) ) {
				$others[ $place ][ $unit->name ][] = $unit->key;
			}
		}

		$units = Outline::textless( $this->source, static fn (): bool => true );
		$after = Outline::entries_before( $this->source, $units, $this->entries );

		foreach ( $units as $unit ) {
			if ( ! isset( $this->target_of[ $unit->key ] ) && ! isset( $this->strays[ $unit->key ] ) ) {
				$ours[ Outline::hash( $this->source, $unit ) ][ $unit->key ] = $after[ $unit->key ];
			}
		}

		foreach ( $others as $place => $names ) {
			foreach ( $names as $name => $keys ) {
				$hashes = array_column( array_filter( $missing[ $place ] ?? array(), static fn ( array $old ): bool => $old[0] === $name ), 1 );

				foreach ( count( $hashes ) === count( $keys ) ? $keys : array() as $index => $key ) {
					$found = $ours[ $hashes[ $index ] ] ?? array();
					$found = array_map( 'strval', array_keys( count( $found ) > 1 ? array_filter( $found, static fn ( int $entry ): bool => $entry === $place ) : $found ) );

					if ( 1 === count( $found ) ) {
						$this->source_of[ $key ] = $found[0];

						if ( $after[ $found[0] ] === $place && $this->is_nested_as( $found[0], $key ) ) {
							$this->target_of[ $found[0] ] = $key;
						} else {
							$this->strays[ $found[0] ]    = $key;
							$this->exchanged[ $found[0] ] = true;
						}

						unset( $ours[ $hashes[ $index ] ][ $found[0] ] );
					}
				}
			}//end foreach
		}//end foreach
	}

	/**
	 * Whether the units around two units answer each other, or both stand at
	 * the top.
	 *
	 * @param string $key   Unit of the original.
	 * @param string $other Unit of the translation.
	 * @return bool
	 */
	private function is_nested_as( string $key, string $other ): bool {
		$around = $this->source->enclosing_unit( $key );

		return ( null === $around ? null : ( $this->target_of[ $around->key ] ?? '' ) ) === $this->target->enclosing_unit( $other )?->key;
	}

	/**
	 * The translation's units without a text that are a person's, those
	 * inside others too: the original does not have one like it now, and did
	 * not when the translation was last updated.
	 *
	 * @return list<Unit>
	 */
	private function own_textless(): array {
		if ( null === $this->own_textless ) {
			$units  = null === $this->known ? array() : array_filter( Outline::textless( $this->target, static fn (): bool => true ), $this->is_own( ... ) );
			$frames = array();

			foreach ( array() === $units ? array() : $this->source->units() as $unit ) {
				if ( array() === $this->source->segments_within( $unit ) ) {
					$frames[ $this->source->frame( $unit ) ] = true;
				}
			}

			$this->own_textless = array_values( array_filter( $units, fn ( Unit $unit ): bool => ! isset( $frames[ $this->target->frame( $unit ) ] ) && ! ImageSettings::are_a_persons( $this->target, $unit, $this->source ) ) );
		}

		return $this->own_textless;
	}

	/**
	 * Whether a unit of the translation holds something without a text that is
	 * a person's, such as a code block they changed or a ruler they added, and
	 * would be gone with it.
	 *
	 * @param Unit|null            $existing The translation's unit, null for all of it.
	 * @param array<string,string> $whole    Units that stay the translation's own: their keys there by the original's.
	 * @return bool
	 */
	private function holds_own_textless( ?Unit $existing, array $whole ): bool {
		foreach ( $this->own_textless() as $unit ) {
			if ( null !== $existing && ( $unit->start < $existing->start || $unit->end > $existing->end ) ) {
				continue;
			}

			foreach ( $whole as $partner ) {
				$kept = $this->target->require_unit( $partner );

				if ( $unit->start >= $kept->start && $unit->end <= $kept->end ) {
					continue 2;
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * Pair an image the translation no longer shows with the one a person
	 * put in its place, when it is the only one that can be it.
	 *
	 * @param array<string,list<string>> $ours   Units of the original without a partner, by what they show.
	 * @param array<string,list<string>> $theirs Those of the translation.
	 */
	private function pair_exchanged( array $ours, array $theirs ): void {
		$partners = array();
		$wanted   = array();
		$shows    = fn ( SegmentedContent $content, array $paired ): callable => fn ( string $key ): bool => ! isset( $paired[ $key ] ) && '' !== $this->shown( $content, $content->require_unit( $key ) );
		$others   = array_filter( array_merge( ...array_values( $theirs ) ), $shows( $this->target, $this->source_of ) );

		foreach ( array_filter( array_merge( ...array_values( $ours ) ), $shows( $this->source, $this->strays ) ) as $key ) {
			$unit = $this->source->require_unit( $key );

			foreach ( $others as $other_key ) {
				$other = $this->target->require_unit( $other_key );

				if ( $unit->name === $other->name && $this->are_exchanged( $this->media_of( $this->source, $unit ), $this->media_of( $this->target, $other ) ) ) {
					$partners[ $key ][]     = $other_key;
					$wanted[ $other_key ][] = $key;
				}
			}
		}

		foreach ( $partners as $key => $others ) {
			if ( 1 === count( $others ) && 1 === count( $wanted[ $others[0] ] ) ) {
				$this->strays[ (string) $key ]    = $others[0];
				$this->exchanged[ (string) $key ] = true;
				$this->source_of[ $others[0] ]    = (string) $key;
			}
		}
	}

	/**
	 * Units without a partner that show something, by what they show.
	 *
	 * @param SegmentedContent     $content Content.
	 * @param array<string,string> $paired  Its units that have a partner.
	 * @param array<string,true>   $loose   Its new or removed parts.
	 * @return array<string,list<string>>
	 */
	private function alone( SegmentedContent $content, array $paired, array $loose ): array {
		$units = array();

		foreach ( $content->units() as $unit ) {
			if ( isset( $paired[ $unit->key ] ) || ! $this->may_pair( $content, $unit, $loose ) ) {
				continue;
			}

			$sign = $this->shown( $content, $unit );

			if ( array() === $content->segments_within( $unit ) && $this->is_known_by_markup( $content, $unit ) ) {
				$sign = Outline::hash( $content, $unit );
			}

			if ( '' !== $sign ) {
				$units[ $unit->name . "\0" . $sign ][] = $unit->key;
			}
		}

		return $units;
	}

	/**
	 * Whether two units begin with the same markup.
	 *
	 * @param Unit $unit  Unit of the original.
	 * @param Unit $other Unit of the translation.
	 * @return bool
	 */
	private function same_opening( Unit $unit, Unit $other ): bool {
		return self::opening( $this->source, $unit ) === self::opening( $this->target, $other );
	}

	/**
	 * The comment or tag a unit begins with, empty for Markdown and bare text.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit             $unit    Unit.
	 * @return string
	 */
	private static function opening( SegmentedContent $content, Unit $unit ): string {
		if ( '<' !== ( $content->content[ $unit->start ] ?? '' ) ) {
			return '';
		}

		$closing = substr_compare( $content->content, '<!--', $unit->start, 4 ) === 0 ? '-->' : '>';
		$end     = strpos( $content->content, $closing, $unit->start );

		return false === $end ? '' : substr( $content->content, $unit->start, $end - $unit->start );
	}

	/**
	 * What a unit shows besides text, or an empty string when it shows
	 * nothing else.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit|null        $unit    Unit, null for all of the content.
	 * @return string
	 */
	private function shown( SegmentedContent $content, ?Unit $unit ): string {
		$key                   = ( $content === $this->source ? 's' : 't' ) . ( $unit->key ?? '' );
		$this->shown[ $key ] ??= implode( "\0", ShownMedia::in( null === $unit ? $content->content : $content->fragment( $unit->key ) ) );

		return $this->shown[ $key ];
	}

	/**
	 * The media a unit shows, in order.
	 *
	 * @param SegmentedContent $content Content.
	 * @param Unit|null        $unit    Unit, null for all of the content.
	 * @return list<string>
	 */
	private function media_of( SegmentedContent $content, ?Unit $unit ): array {
		$shown = $this->shown( $content, $unit );

		return '' === $shown ? array() : explode( "\0", $shown );
	}
}
