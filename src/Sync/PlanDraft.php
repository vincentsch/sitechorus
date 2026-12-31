<?php
/**
 * A plan being made.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What the planners know and what they planned so far: which part of the
 * translation answers which part of the original, what happens to each part,
 * and the operations that carry it out.
 */
final class PlanDraft {

	/**
	 * The translation's part answering each part of the original, by its key.
	 *
	 * @var array<string,string>
	 */
	public array $target_for = array();

	/**
	 * The part of the original each part of the translation answers, by the translation's key.
	 *
	 * @var array<string,string>
	 */
	public array $source_for = array();

	/**
	 * Action per part of the original.
	 *
	 * @var array<string,string>
	 */
	public array $actions = array();

	/**
	 * Parts of the original that move in the translation.
	 *
	 * @var array<string,true>
	 */
	public array $moving = array();

	/**
	 * Parts of the original that the translation does not have yet.
	 *
	 * @var array<string,true>
	 */
	public array $new = array();

	/**
	 * Removed parts that leave the translation.
	 *
	 * @var list<PartState>
	 */
	public array $removals = array();

	/**
	 * The translation's parts that leave it, by the translation's key.
	 *
	 * @var array<string,true>
	 */
	public array $removing = array();

	/**
	 * Operations so far.
	 *
	 * @var list<array<string,mixed>>
	 */
	public array $operations = array();

	/**
	 * The translation's parts that an operation rewrites, by the translation's key.
	 *
	 * @var array<string,true>
	 */
	public array $covered = array();

	/**
	 * Parts of the original that an operation carries out.
	 *
	 * @var array<string,true>
	 */
	public array $placed = array();

	/**
	 * Parts of the original that need a new text.
	 *
	 * @var array<string,true>
	 */
	public array $translate = array();

	/**
	 * Removed parts that an operation takes out, by decision key. A part
	 * written anew is removed and added under the same key, so these are
	 * kept apart from the placed parts of the original.
	 *
	 * @var array<string,true>
	 */
	public array $taken_out = array();

	/**
	 * Parts of the original that moved and find no place in the translation.
	 *
	 * @var array<string,true>
	 */
	public array $unmoved = array();

	/**
	 * Texts the translation already has for parts whose words stayed, by
	 * the original's key: only the markup in them is new.
	 *
	 * @var array<string,string>
	 */
	public array $known = array();

	/**
	 * What the original changed around its texts and the plan carries over.
	 *
	 * @var list<array{change:string,what:string,source:string|null,target:string|null}>
	 */
	public array $markup = array();

	/**
	 * Create a draft.
	 *
	 * @param SyncState     $state  The translation's sync state.
	 * @param SegmentedPost $source The original.
	 * @param SegmentedPost $target The translation.
	 */
	public function __construct(
		public readonly SyncState $state,
		public readonly SegmentedPost $source,
		public readonly SegmentedPost $target
	) {
	}

	/**
	 * Go back to the draft as it was.
	 *
	 * @param self $draft Copy of it from then.
	 */
	public function restore( self $draft ): void {
		foreach ( array( 'operations', 'covered', 'placed', 'translate', 'taken_out', 'unmoved', 'markup' ) as $name ) {
			$this->$name = $draft->$name;
		}
	}

	/**
	 * Parts the translation keeps: its key by the original's key.
	 *
	 * @return array<string,string>
	 */
	public function kept(): array {
		return array_filter( $this->target_for, fn ( string $target ): bool => ! isset( $this->removing[ $target ] ) );
	}

	/**
	 * Texts for every part of a unit or field of the original: null where a
	 * new text is needed, else the key of the translation's part whose text
	 * is kept. Null when a part has neither, or when a kept one cannot go
	 * into the original's markup without losing a link a person changed.
	 *
	 * @param Segment[] $segments Parts of the original.
	 * @phpstan-param list<Segment> $segments
	 * @return array<string,string|null>|null
	 */
	public function fill( array $segments ): ?array {
		$fill = array();

		foreach ( $segments as $segment ) {
			$action = $this->actions[ $segment->key ] ?? Plan::KEEP;
			$target = $this->target_for[ $segment->key ] ?? null;

			if ( in_array( $action, array( Plan::INSERT, Plan::RETRANSLATE ), true ) ) {
				$fill[ $segment->key ] = null;
			} elseif ( null !== $target && ! isset( $this->removing[ $target ] ) ) {
				$fill[ $segment->key ] = $target;
			} else {
				return null;
			}
		}

		return null === Filling::carried( $fill, $this->source, $this->target ) ? null : $fill;
	}

	/**
	 * Whether rebuilding the translation's parts from a filled unit or field
	 * of the original keeps every one of them: each is refilled (with its
	 * own text or a new one) or is being removed. A part a person edited
	 * whose original is gone, or content a person added, blocks the rebuild,
	 * so it is never lost.
	 *
	 * @param Segment[]                 $segments The translation's parts that the rebuild replaces.
	 * @param array<string,string|null> $fill     Fill of the unit or field.
	 * @phpstan-param list<Segment> $segments
	 * @return bool
	 */
	public function keeps_every_part( array $segments, array $fill ): bool {
		foreach ( $segments as $segment ) {
			$source = $this->source_for[ $segment->key ] ?? null;

			if ( ! isset( $this->removing[ $segment->key ] ) && ( null === $source || ! array_key_exists( $source, $fill ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Note what a filled unit or field carries out.
	 *
	 * @param array<string,string|null> $fill Fill.
	 */
	public function carry_out( array $fill ): void {
		foreach ( $fill as $key => $target ) {
			if ( null === $target ) {
				$this->placed[ $key ]    = true;
				$this->translate[ $key ] = true;
			}

			$own = $this->target_for[ $key ] ?? null;

			if ( null !== $own ) {
				$this->covered[ $own ] = true;
			}
		}
	}

	/**
	 * Whether a new text for a part can be written into the translation's
	 * part: both have the same placeholders standing for the same markup, or
	 * the text can bring the original's markup along.
	 *
	 * @param string $key Part of the original.
	 * @return bool
	 */
	public function fits( string $key ): bool {
		return $this->has_same_markup( $key ) || $this->can_bring_markup( $key );
	}

	/**
	 * Whether the markup in a part is the same in the original and in the
	 * translation. A part whose markup differs (a link was added, or its
	 * address changed in the original) would keep the old markup when only
	 * its text was written.
	 *
	 * @param string $key Part of the original.
	 * @return bool
	 */
	public function has_same_markup( string $key ): bool {
		$source = $this->source->segment( $key );
		$target = $this->target->segment( $this->target_for[ $key ] ?? '' );

		return null === $source || null === $target || Planner::same_markup( $source, $target );
	}

	/**
	 * Whether a new text for a part of the content can replace the
	 * translation's part together with the original's markup in it, so the
	 * unit around it stays the translation's own, with an image a person
	 * replaced for example. The two are the same kind of unit written the
	 * same way, and neither has another part inside it.
	 *
	 * @param string $key Part of the original.
	 * @return bool
	 */
	private function can_bring_markup( string $key ): bool {
		$ours   = $this->source->segment( $key );
		$theirs = $this->target->segment( $this->target_for[ $key ] ?? '' );

		return null !== $ours && null !== $theirs && self::brings_markup( $this->source, $ours, $this->target, $theirs );
	}

	/**
	 * Whether a text for a part of the original can go into a part of the
	 * translation together with the original's markup in it.
	 *
	 * @param SegmentedPost $source The original.
	 * @param Segment       $ours   Its part.
	 * @param SegmentedPost $target The translation.
	 * @param Segment       $theirs Its part.
	 * @return bool
	 */
	public static function brings_markup( SegmentedPost $source, Segment $ours, SegmentedPost $target, Segment $theirs ): bool {
		if ( 'content' !== $ours->field || $ours->destination !== $theirs->destination || $ours->line_prefix !== $theirs->line_prefix ) {
			return false;
		}

		if ( ( ContentFormat::Markdown === $source->format ) !== ( ContentFormat::Markdown === $target->format ) ) {
			return false;
		}

		$unit  = $source->content()->unit( $ours->unit );
		$other = $target->content()->unit( $theirs->unit );

		return null !== $unit && null !== $other && $unit->name === $other->name && $unit->tight === $other->tight
			&& array() === $source->content()->segments_inside( $ours ) && array() === $target->content()->segments_inside( $theirs );
	}
}
