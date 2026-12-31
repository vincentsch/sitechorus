<?php
/**
 * The texts that go into a unit or field taken from the source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What an operation of a plan writes into the markup it takes from the
 * source: a new text where the plan asks for one, and elsewhere what the
 * translation has now.
 *
 * A kept text goes over as the translation has it, byte for byte. Its
 * placeholders are counted in the order of the translation, which may name
 * two links the other way round than the source, and a person may have
 * given a link another address; written as a text into the source's
 * markup, the links would change places or be lost. Only between Markdown
 * and HTML it goes over as a text, because the markup is written otherwise.
 *
 * A unit whose markup a person changed goes over whole, and one they removed
 * is left out.
 */
final class Filling {

	/**
	 * Create a filling.
	 *
	 * @param array<string,string> $texts Texts, by source key.
	 * @param array<string,string> $kept  Markup of the translation written instead of a text, by source key.
	 * @param array<string,string> $units Markup of the translation written instead of a unit or the comment that begins a block (`SegmentedContent::OPENING`), by the source's unit key, empty for one that is left out.
	 * @param array<string,string> $added New texts among them, by source key.
	 */
	private function __construct(
		public readonly array $texts,
		public readonly array $kept,
		public readonly array $units,
		public readonly array $added
	) {
	}

	/**
	 * Fill the parts of an operation; null when a new text is missing or a
	 * kept one does not fit.
	 *
	 * @param array                $fill   The translation's key by source key, null where the plan needs a new text.
	 * @param array                $units  The translation's units that go over whole, by the source's unit key, null for one that is left out.
	 * @param SegmentedPost        $source Source.
	 * @param SegmentedPost        $target Translation.
	 * @param array<string,string> $added  New texts by source key.
	 * @phpstan-param array<string,string|null> $fill
	 * @phpstan-param array<string,string|null> $units
	 * @return self|null
	 */
	public static function of( array $fill, array $units, SegmentedPost $source, SegmentedPost $target, array $added ): ?self {
		$wanted = array_filter( $fill, is_null( ... ) );
		$there  = self::carried( $fill, $source, $target );

		if ( null === $there || array() !== array_diff_key( $wanted, $added ) ) {
			return null;
		}

		$written = array_intersect_key( $added, $wanted );
		$whole   = array();

		foreach ( $units as $key => $unit ) {
			$to            = $source->content()->require_unit( (string) $key );
			$whole[ $key ] = null === $unit ? '' : self::moved_lines( $target->content()->fragment( $unit ), $target->content()->require_unit( $unit )->prefix, $to->prefix );
			$whole        += null === $unit ? array() : self::settings_around( $to, $unit, $source->content(), $target->content() );
		}

		return new self( $there['texts'] + $written, $there['kept'], $whole, $written );
	}

	/**
	 * The comment that begins the block around a unit, with what the
	 * translation's block says about the image that takes the unit's place.
	 * An image that is a block itself is none that the one around it names.
	 *
	 * @param Unit             $unit     Unit of the source.
	 * @param string           $existing The translation's unit that takes its place.
	 * @param SegmentedContent $source   Source.
	 * @param SegmentedContent $target   Translation.
	 * @return array<string,string> By the key of the comment, empty when the block says nothing about it.
	 */
	public static function settings_around( Unit $unit, string $existing, SegmentedContent $source, SegmentedContent $target ): array {
		$block = $source->enclosing_unit( $unit->key );
		$other = $target->enclosing_unit( $existing );

		if ( 'block' === $unit->kind || null === $block || $block->name !== $other?->name || 'block' !== $block->kind || array() === ShownMedia::in( $target->fragment( $existing ) ) ) {
			return array();
		}

		$opening = ImageSettings::from( $source->fragment( $block->key ), $target->fragment( $other->key ) );

		return null === $opening ? array() : array( $block->key . SegmentedContent::OPENING => $opening );
	}

	/**
	 * What the translation has for the kept parts of an operation: as it
	 * stands there, or as a text where it is written otherwise. Null when
	 * one of them cannot go into the source's markup.
	 *
	 * @param array         $fill   The translation's key by source key, null where the plan needs a new text.
	 * @param SegmentedPost $source Source.
	 * @param SegmentedPost $target Translation.
	 * @phpstan-param array<string,string|null> $fill
	 * @return array{texts:array<string,string>,kept:array<string,string>}|null
	 */
	public static function carried( array $fill, SegmentedPost $source, SegmentedPost $target ): ?array {
		$there = array(
			'texts' => array(),
			'kept'  => array(),
		);
		$alike = ( ContentFormat::Markdown === $source->format ) === ( ContentFormat::Markdown === $target->format );
		$keys  = array_flip( array_filter( $fill, is_string( ... ) ) );

		foreach ( $keys as $target_key => $key ) {
			$key  = (string) $key;
			$from = $target->segment( (string) $target_key );
			$to   = $source->segment( $key );

			if ( null === $from || null === $to ) {
				return null;
			}

			$same = $alike || 'content' !== $from->field;

			if ( $same && $from->destination === $to->destination && ! self::holds_others( $to, $fill, $source ) && ! self::holds_others( $from, $keys, $target ) ) {
				$stored = $target->field( $from->field )?->content;

				if ( null !== $stored ) {
					$there['kept'][ $key ] = self::moved_lines( substr( $stored, $from->start, $from->end - $from->start ), $from->line_prefix, $to->line_prefix );
					continue;
				}
			}

			$text = self::has_markup_of( $from, $to, $same ) ? Placeholders::renumbered( $from, $to ) : null;

			if ( null === $text ) {
				return null;
			}

			$there['texts'][ $key ] = $text;
		}//end foreach

		return $there;
	}

	/**
	 * Markdown of one place for another, such as a quote in a quote: what
	 * comes before every line there takes the place of what came before it.
	 *
	 * @param string $markup Markup, without what comes before its first line.
	 * @param string $from   What comes before each of its lines now.
	 * @param string $to     What comes before them there.
	 * @return string
	 */
	public static function moved_lines( string $markup, string $from, string $to ): string {
		$lines = $from === $to ? array( $markup ) : explode( "\n", $markup );

		foreach ( $lines as $number => $line ) {
			$is_blank = rtrim( $line ) === rtrim( $from );

			// A line without it goes on with the one before it as it is.
			if ( $number > 0 && ( $is_blank || str_starts_with( $line, $from ) ) ) {
				$lines[ $number ] = $is_blank ? rtrim( $to ) . ( str_ends_with( $line, "\r" ) ? "\r" : '' ) : $to . substr( $line, strlen( $from ) );
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Whether a part of the translation says the same as a text in the
	 * source's markup: it has the same markup in it, or at least no link the
	 * source does not have, where the two are written otherwise.
	 *
	 * @param Segment $from The translation's part.
	 * @param Segment $to   The source's part.
	 * @param bool    $same Whether both are written the same way.
	 * @return bool
	 */
	private static function has_markup_of( Segment $from, Segment $to, bool $same ): bool {
		$markup = static function ( Segment $segment ): array {
			$list = array_map( static fn ( Placeholder $placeholder ): string => ( $placeholder->paired ? '2 ' : '1 ' ) . $placeholder->markup, $segment->placeholders );
			sort( $list );

			return $list;
		};

		return $same ? $markup( $from ) === $markup( $to ) : array() === ShownMedia::without( ShownMedia::links( implode( ' ', $markup( $from ) ) ), ShownMedia::links( implode( ' ', $markup( $to ) ) ) );
	}

	/**
	 * Whether a part has another inside it that is not kept with it, such as
	 * the alternative text of an image in a paragraph that is new or gone.
	 *
	 * @param Segment       $segment Part.
	 * @param array         $kept    The kept parts, by their keys in the same post.
	 * @param SegmentedPost $post    The post the part is in.
	 * @phpstan-param array<string,string|null> $kept
	 * @return bool
	 */
	private static function holds_others( Segment $segment, array $kept, SegmentedPost $post ): bool {
		foreach ( $post->field( $segment->field )?->segments_inside( $segment ) ?? array() as $other ) {
			if ( ! isset( $kept[ $other->key ] ) ) {
				return true;
			}
		}

		return false;
	}
}
