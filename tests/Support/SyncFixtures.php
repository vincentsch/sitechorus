<?php
/**
 * Sources, translations and baselines for tests of the sync engine.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Sync\Baseline;
use SiteChorus\Sync\BaselineEntry;
use SiteChorus\Sync\BaselineWriter;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Filling;
use SiteChorus\Sync\KnownMarkup;
use SiteChorus\Sync\Outline;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Planner;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Record;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\Status;
use SiteChorus\Sync\SyncState;

/**
 * Builds segmented posts from the format fixtures without WordPress, a
 * German translation of them ("DE " in front of every text) with the
 * baseline a copy or an agent would leave, and applies plans the way the
 * applier does, so unit tests can check status and plans on real content.
 */
final class SyncFixtures {

	/**
	 * A segmented post.
	 *
	 * @param string        $title   Title.
	 * @param string        $content Content in the format.
	 * @param ContentFormat $format  Format.
	 * @param string        $excerpt Excerpt, empty for none.
	 * @return SegmentedPost
	 */
	public static function post( string $title, string $content, ContentFormat $format, string $excerpt = '' ): SegmentedPost {
		$segmenter = new PostSegmenter( null, SegmentFixtures::protection(), SegmentFixtures::block_rules() );
		$fields    = array( 'title' => $segmenter->inline_field( $title, 'title', Segment::KIND_TITLE ) );

		if ( '' !== $excerpt ) {
			$fields['excerpt'] = $segmenter->inline_field( $excerpt, 'excerpt', Segment::KIND_EXCERPT );
		}

		$fields['content'] = SegmentFixtures::segmenter( $format )->segment( $content );

		return new SegmentedPost( 1, $format, $fields );
	}

	/**
	 * A fixture file as a segmented post.
	 *
	 * @param string $name    Fixture file name.
	 * @param string $title   Title.
	 * @param string $content Content instead of the file's, for edited versions.
	 * @return SegmentedPost
	 */
	public static function fixture( string $name, string $title = 'Watering tomatoes', ?string $content = null ): SegmentedPost {
		return self::post( $title, $content ?? SegmentFixtures::read( $name ), SegmentFixtures::FILES[ $name ] );
	}

	/**
	 * The German translation of a source: every text with "DE " in front.
	 *
	 * @param SegmentedPost $source Source.
	 * @return SegmentedPost
	 */
	public static function german( SegmentedPost $source ): SegmentedPost {
		$texts = array();

		foreach ( $source->segments() as $segment ) {
			$texts[ $segment->key ] = 'DE ' . $segment->text;
		}

		return self::rebuilt( $source, $texts );
	}

	/**
	 * A post with new texts for some parts.
	 *
	 * @param SegmentedPost        $post  Post.
	 * @param array<string,string> $texts Texts by key.
	 * @return SegmentedPost
	 */
	public static function rebuilt( SegmentedPost $post, array $texts ): SegmentedPost {
		$changes = $post->rebuild( $texts );
		$title   = $changes['fields']['post_title'] ?? $post->field( 'title' )?->content ?? '';
		$excerpt = $changes['fields']['post_excerpt'] ?? $post->field( 'excerpt' )?->content ?? '';
		$content = $changes['fields'][ $post->format->text_field() ] ?? $post->content()->content;

		return self::post( $title, $content, $post->format, $excerpt );
	}

	/**
	 * The baseline an agent leaves after translating every part of a source
	 * (or only some, which stay never delivered).
	 *
	 * @param SegmentedPost             $source    Source.
	 * @param SegmentedPost             $target    Translation as written.
	 * @param array<string,string>|null $delivered Texts delivered by source key; every part of the target when null.
	 * @return Baseline
	 */
	public static function baseline( SegmentedPost $source, SegmentedPost $target, ?array $delivered = null ): Baseline {
		$writer = new BaselineWriter();

		if ( null === $delivered ) {
			$delivered = array();

			foreach ( $source->segments() as $segment ) {
				$delivered[ $segment->key ] = (string) $target->segment( $segment->key )?->text;
			}
		}

		$entries = $writer->entries( $writer->for_creation( $source, $delivered ), $target, 0 );

		return self::wrap( $entries, markup: KnownMarkup::of( $source->content(), outline: self::outline( $source, $entries ) ) );
	}

	/**
	 * An original's outline for a baseline.
	 *
	 * @param SegmentedPost $source  Original.
	 * @param array         $entries The baseline's entries.
	 * @phpstan-param list<BaselineEntry> $entries
	 * @return Outline
	 */
	private static function outline( SegmentedPost $source, array $entries ): Outline {
		return Outline::of( $source->content(), array_column( $entries, 'id', 'key' ) );
	}

	/**
	 * A baseline holding entries.
	 *
	 * @param list<\SiteChorus\Sync\BaselineEntry> $entries Entries.
	 * @param string                               $id      Baseline ID.
	 * @param KnownMarkup|null                     $markup  What the source's markup was.
	 * @return Baseline
	 */
	public static function wrap( array $entries, string $id = '01JD0000000000000000000001', ?KnownMarkup $markup = null ): Baseline {
		return new Baseline( $id, 1, Baseline::CURRENT, 'blocks', $entries, '', '', '2026-11-01 10:00:00', 0, 'system', 'agent', '', array(), $markup );
	}

	/**
	 * Compare a translation with its source.
	 *
	 * @param SegmentedPost $source    Source.
	 * @param SegmentedPost $target    Translation.
	 * @param Baseline|null $baseline  Baseline.
	 * @param bool          $published Whether the translation is published.
	 * @param array         $locks     Stored locks.
	 * @return SyncState
	 */
	public static function state( SegmentedPost $source, SegmentedPost $target, ?Baseline $baseline, bool $published = true, array $locks = array() ): SyncState {
		return ( new Status() )->compare( $source, $target, $baseline, $locks, $published, '2026-11-07T10:00:00Z' );
	}

	/**
	 * A record for plans.
	 *
	 * @return Record
	 */
	public static function record(): Record {
		return new Record( 1, 2, 1, 'de', '01JD0000000000000000000001', '', false, 0, 0, array(), '', '', '' );
	}

	/**
	 * Apply a plan to a translation the way the applier does, with "NEW "
	 * in front of every new text, and return the translation's new content.
	 *
	 * @param Plan          $plan    Plan.
	 * @param SegmentedPost $source  Source.
	 * @param SegmentedPost $target  Translation.
	 * @param string[]      $missing Source keys of new texts that did not arrive.
	 * @return array{content:string,title:string}
	 */
	public static function apply( Plan $plan, SegmentedPost $source, SegmentedPost $target, array $missing = array() ): array {
		$texts = $plan->known;
		foreach ( array_diff( $plan->translate, $missing ) as $key ) {
			$texts[ $key ] = 'NEW ' . (string) $source->segment( $key )?->text;
		}

		$edit   = $target->content()->edit();
		$fields = array();
		$placed = false;
		$lacks  = array() !== array_filter( $plan->parts, static fn ( array $part ): bool => Plan::INSERT === $part['action'] && ! empty( $part['placed'] ) && ! isset( $texts[ $part['key'] ] ) );

		foreach ( $plan->operations as $operation ) {
			if ( array_diff( $plan->translate, array_keys( $texts ) ) && ( 'frame' === $operation['op'] || ! empty( $operation['textless'] ) ) ) {
				continue;
			}

			$filling = Filling::of( $operation['fill'] ?? array(), $operation['units'] ?? array(), $source, $target, $texts );
			$fill    = $filling->texts ?? array();
			$kept    = $filling->kept ?? array();
			$units   = $filling->units ?? array();

			if ( null === $filling || ( in_array( $operation['op'], array( 'text', 'alt' ), true ) && ! isset( $texts[ $operation['source'] ] ) ) || array_diff( $operation['needs'] ?? array(), array_keys( $texts ) ) || ( ! empty( $operation['moved'] ) ? ! $placed : $lacks && 'remove' === $operation['op'] ) ) {
				$placed = false;
				continue;
			}

			$placed = true;

			match ( $operation['op'] ) {
				'text' => 'content' === $target->field_of( $operation['target'] )
					? ( empty( $operation['markup'] ) ? $edit->texts( array( $operation['target'] => $texts[ $operation['source'] ] ) ) : $edit->text_from( $operation['target'], $source->content(), $operation['source'], $texts[ $operation['source'] ] ) )
					: $fields[ (string) $target->field_of( $operation['target'] ) ][ $operation['target'] ] = $texts[ $operation['source'] ],
				'insert' => $edit->insert( $source->content(), $operation['source'], $fill, $operation['after'] ?? null, isset( $operation['after'] ) ? null : $operation['container'], $kept, $units ),
				'replace' => $edit->replace( $operation['unit'], $source->content(), $operation['source'], $fill, $kept, $units ),
				'alt' => $edit->alt( $operation['unit'], $operation['image'], $source->content(), $operation['source'], $texts[ $operation['source'] ] ),
				'empty' => $edit->clear( $operation['target'] ),
				'frame' => $edit->frame( $operation['unit'], $source->content(), $operation['source'], $operation['gaps'] ),
				'remove' => $edit->remove( $operation['unit'] ),
				'move' => $edit->move( $operation['unit'], $operation['after'] ?? null ),
				'rebuild' => $edit->rebuild( $source->content(), $fill, $kept, $units ),
				default => null,
			};
		}//end foreach

		$title = $target->field( 'title' );

		return array(
			'content' => $edit->apply(),
			'title'   => null === $title ? '' : $title->rebuild( $fields['title'] ?? array() ),
		);
	}

	/**
	 * Update a translation after an edit of its original.
	 *
	 * @param SegmentedPost      $before Original as translated.
	 * @param SegmentedPost      $after  Original as edited.
	 * @param SegmentedPost|null $target Its translation now, null when nobody edited it by hand.
	 * @param Baseline|null      $known  What was known after an update before this one, null for the first.
	 * @return array{content:string,plan:Plan,current:bool,baseline:Baseline} The updated content, the plan, whether the translation is up to date afterwards, and what is known then.
	 */
	public static function update( SegmentedPost $before, SegmentedPost $after, ?SegmentedPost $target = null, ?Baseline $known = null ): array {
		$german  = self::german( $before );
		$target  = $target ?? $german;
		$state   = self::state( $after, $target, $known ?? self::baseline( $before, $german ) );
		$plan    = ( new Planner() )->plan( $state, self::record(), '' );
		$result  = self::apply( $plan, $after, $target );
		$written = self::post( $result['title'], $result['content'], $after->format );
		$new     = $plan->known;
		$gone    = array();
		$dropped = array();

		foreach ( $plan->translate as $key ) {
			$new[ $key ] = 'NEW ' . (string) $after->segment( $key )?->text;
		}

		foreach ( $plan->parts as $part ) {
			if ( Plan::REMOVE === $part['action'] && ! empty( $part['placed'] ) ) {
				$gone[ (string) $part['target'] ] = true;
			}
		}

		foreach ( $state->removed as $part ) {
			if ( null !== $part->entry && isset( $gone[ (string) $part->target ] ) ) {
				$dropped[ $part->entry->id ] = true;
			}
		}

		$writer   = new BaselineWriter();
		$last     = max( array( 0, ...array_map( static fn ( BaselineEntry $entry ): int => $entry->id, $state->baseline->entries ?? array() ) ) );
		$entries  = $writer->entries( $writer->for_update( $state, $new, $dropped, true ), $written, $last );
		$baseline = self::wrap( $entries, '01JD0000000000000000000002', KnownMarkup::of( $after->content(), $written->content(), $state->baseline?->markup, self::outline( $after, $entries ) ) );

		return array(
			'content'  => $result['content'],
			'plan'     => $plan,
			'current'  => ! self::state( $after, $written, $baseline )->needs_update,
			'baseline' => $baseline,
		);
	}
}
