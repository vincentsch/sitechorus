<?php
/**
 * Tries a plan out before it is carried out.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use InvalidArgumentException;
use SiteChorus\Support\ServiceError;

/**
 * Carries the operations of a draft out on paper and says what would come
 * out wrong:
 *
 * - a text of the original that is missing, there twice, not in the
 *   original's order, or that found no place;
 * - a text the original no longer has that would stay;
 * - an image or other medium that both versions show and that would be gone
 *   or there twice;
 * - a section that would be opened and not closed;
 * - something nobody touched that would be gone or there twice, something a
 *   person removed that would be back, or something of theirs that would
 *   be gone (`losses()`).
 *
 * Every text gets the number of its part in front, and one the original no
 * longer has or never had a number of its own, so the content that comes
 * out tells where each part went without being read again.
 */
final class Rehearsal {

	/**
	 * Characters around a part's number; no text uses them.
	 */
	private const MARK = array( "\u{F8F0}", "\u{F8F1}" );

	/**
	 * Characters around the number of a text the original no longer has.
	 */
	private const GONE = array( "\u{F8F2}", "\u{F8F3}" );

	/**
	 * Characters around the number of a text that is the translation's own.
	 */
	private const OWN = array( "\u{F8F7}", "\u{F8F8}" );

	/**
	 * Characters around the number of a unit whose place is asked for.
	 */
	private const UNIT = array( "\u{F8F4}", "\u{F8F5}" );

	/**
	 * Character after a text, where its end matters.
	 */
	private const END = "\u{F8F6}";

	/**
	 * What the losses about the image of a block begin with (`losses()`).
	 */
	private const BLOCK = 'block ';

	/**
	 * How often each unit without a text may be in the translation; null
	 * until asked for.
	 *
	 * @var Inventory|null
	 */
	private ?Inventory $inventory = null;

	/**
	 * Media outside the texts that a person put into the translation, with
	 * how often each is there; null until asked for.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $own_media = null;

	/**
	 * How often the original shows each medium that an update may bring;
	 * null until asked for.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $wanted_media = null;

	/**
	 * What blocks show whose settings name an image, in either version: the
	 * media by those settings, '' for none; null until asked for.
	 *
	 * @var array<string,array<string,true>>|null
	 */
	private ?array $named = null;

	/**
	 * The operations tried out last and what came out; null before the first.
	 *
	 * @var array{0:list<array<string,mixed>>,1:string|null}|null
	 */
	private ?array $last = null;

	/**
	 * Create a rehearsal.
	 *
	 * @param PlanDraft      $draft Draft with its operations.
	 * @param UnitPairs|null $pairs Which units answer each other.
	 */
	public function __construct( private readonly PlanDraft $draft, private readonly ?UnitPairs $pairs = null ) {
	}

	/**
	 * The units of the original with something that would stand in the wrong
	 * place, in order; null for something outside every unit.
	 *
	 * @param string|null $content What `content()` gives now, null when it was not asked for.
	 * @return list<Unit|null>
	 */
	public function misplaced( ?string $content = null ): array {
		$content = $content ?? $this->content();
		$source  = $this->draft->source->content();
		$units   = array();

		if ( null === $content ) {
			return array( null );
		}

		foreach ( $this->misplaced_texts( $content ) as $key ) {
			$units[] = $source->unit( $source->segment( $key )->unit ?? '' );
		}

		foreach ( $this->misplaced_media( $content ) as $medium ) {
			$units[] = $this->unit_showing( $medium );
		}

		if ( str_contains( $content, self::GONE[0] ) ) {
			$units[] = null;
		}

		$open = self::left_open( $content );

		if ( self::left_open( $source->content ) !== $open && self::left_open( $this->draft->target->content()->content ) !== $open ) {
			$units[] = null;
		}

		return $units;
	}

	/**
	 * The removed parts whose text would stay in the translation.
	 *
	 * @return list<PartState>
	 */
	public function staying(): array {
		$content = $this->content() ?? '';

		return array_values( array_filter( $this->draft->removals, static fn ( PartState $part, int $number ): bool => str_contains( $content, self::GONE[0] . $number . self::GONE[1] ), ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * What an update must never do to a translation, by what it would be done
	 * to, and how far off each would be:
	 *
	 * - a text that stays, or a person's own, is not there exactly once, or a
	 *   text would be paid for and not be there;
	 * - a text is gone although the original has it as another kind of part
	 *   now that finds no place, such as in a quote (`$waiting`);
	 * - a unit without a text is gone, back or there twice (`Inventory`);
	 * - an image or link that a person put there is gone;
	 * - a block's settings name an image that it does not show.
	 *
	 * @param string|null $content What `content()` gives now, null when the operations do not go together.
	 * @param bool        $waiting Whether nothing more is planned, so what has no place now gets none.
	 * @return array<string,int>
	 */
	public function losses( ?string $content, bool $waiting = false ): array {
		if ( null === $content ) {
			return array( '' => PHP_INT_MAX );
		}

		$source = $this->draft->source->content();
		$target = $this->draft->target->content();
		$counts = self::numbers( $content );
		$losses = array();
		$waits  = array();

		foreach ( $source->segments() as $number => $segment ) {
			$there = $this->draft->target_for[ $segment->key ] ?? null;
			$is_on = isset( $this->draft->placed[ $segment->key ] );
			$count = $counts[ self::MARK[0] . $number ] ?? 0;

			if ( $waiting && ! $is_on && Plan::INSERT === ( $this->draft->actions[ $segment->key ] ?? null ) ) {
				$waits[ $segment->hash ] = true;
			}

			$losses[ 'source ' . $segment->key ] = $is_on || ( null !== $there && ! isset( $this->draft->removing[ $there ] ) && null !== $target->segment( $there ) ) ? abs( $count - 1 ) : max( 0, $count - 1 );
		}

		foreach ( $this->draft->removals as $number => $part ) {
			$count = $counts[ self::GONE[0] . $number ] ?? 0;

			$losses[ 'gone ' . $part->decision_key() ] = 'content' === $part->field && isset( $waits[ $part->entry->hash ?? '' ] ) && null !== $target->segment( (string) $part->target ) ? abs( $count - 1 ) : max( 0, $count - 1 );
		}

		foreach ( $target->segments() as $number => $segment ) {
			if ( ! isset( $this->draft->removing[ $segment->key ] ) && null === $source->segment( $this->draft->source_for[ $segment->key ] ?? '' ) ) {
				$losses[ 'own ' . $segment->key ] = abs( ( $counts[ self::OWN[0] . $number ] ?? 0 ) - 1 );
			}
		}

		$shown = array_count_values( array_merge( ShownMedia::in( $content ), ShownMedia::links( $content ) ) );

		foreach ( $this->own_media() as $medium => $count ) {
			$losses[ 'medium ' . $medium ] = max( 0, $count - ( $shown[ $medium ] ?? 0 ) );
		}

		foreach ( $this->misnamed( $content ) as $block => $count ) {
			$losses[ self::BLOCK . $block ] = $count;
		}

		if ( $this->draft->source->format === $this->draft->target->format ) {
			foreach ( $this->inventory()->wrong() as $unit => $count ) {
				$losses[ 'unit ' . $unit ] = $count;
			}
		}

		return array_filter( $losses );
	}

	/**
	 * Losses without the blocks that would name an image they do not show.
	 *
	 * @param array<string,int> $losses What `losses()` gives.
	 * @return array<string,int>
	 */
	public static function without_images( array $losses ): array {
		return array_filter( $losses, static fn ( string $what ): bool => ! str_starts_with( $what, self::BLOCK ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Blocks whose settings would name an image they do not show, such as a
	 * Media & Text block with another picture or without its own: in neither
	 * version does a block with these settings show that. The editor would
	 * call them invalid.
	 *
	 * @param string $content What `content()` gives.
	 * @return array<string,int> How many there would be, by settings and media.
	 */
	private function misnamed( string $content ): array {
		if ( null === $this->named ) {
			$this->named = array();

			foreach ( array( $this->draft->source, $this->draft->target ) as $post ) {
				foreach ( ImageSettings::named( $post->content()->content ) as $block ) {
					foreach ( array() === $block['shown'] ? array( '' ) : $block['shown'] as $medium ) {
						$this->named[ $block['settings'] ][ $medium ] = true;
					}
				}
			}
		}

		$wrong = array();

		foreach ( array() === $this->named ? array() : ImageSettings::named( $content ) as $block ) {
			$shown = array() === $block['shown'] ? array( '' ) : $block['shown'];

			if ( array() === array_intersect_key( $this->named[ $block['settings'] ] ?? array(), array_flip( $shown ) ) ) {
				$what           = $block['settings'] . ' ' . implode( ' ', $shown );
				$wrong[ $what ] = ( $wrong[ $what ] ?? 0 ) + 1;
			}
		}

		return $wrong;
	}

	/**
	 * How often each unit without a text may be in the translation.
	 *
	 * @return Inventory
	 */
	public function inventory(): Inventory {
		$this->inventory ??= new Inventory( $this->draft, $this->pairs );

		return $this->inventory;
	}

	/**
	 * Media and links outside the texts that the original neither has nor
	 * had, so a person put them there. One beside a text that goes may go
	 * with it.
	 *
	 * @return array<string,int>
	 */
	private function own_media(): array {
		if ( null === $this->own_media ) {
			$this->own_media = array();

			$known  = $this->draft->state->baseline?->markup?->media;
			$target = $this->draft->target->content();
			$markup = $target->without_texts();
			$ours   = $this->draft->source->content();
			$goes   = array();

			foreach ( array_keys( $this->draft->removing ) as $key ) {
				$unit = $target->unit( $target->segment( (string) $key )->unit ?? '' );
				$goes = null === $unit ? $goes : array_merge( $goes, ShownMedia::in( $target->fragment( $unit->key ) ), ShownMedia::links( $target->fragment( $unit->key ) ) );
			}

			if ( null !== $known ) {
				$own             = array_diff( array_merge( ShownMedia::in( $markup ), ShownMedia::links( $markup ) ), $known, $goes, ShownMedia::in( $ours->content ), ShownMedia::links( $ours->content ) );
				$this->own_media = array_count_values( $own );
			}
		}

		return $this->own_media;
	}

	/**
	 * How often each numbered text is in content.
	 *
	 * @param string $content Content with numbered texts.
	 * @return array<string,int> By the character that says what it is, and the number.
	 */
	private static function numbers( string $content ): array {
		preg_match_all( '/[' . self::MARK[0] . self::GONE[0] . self::OWN[0] . ']\d+/u', $content, $matches );

		return array_count_values( $matches[0] );
	}

	/**
	 * How many elements that hold others markup opens and does not close, by
	 * name. A section can begin in one unit and end in another.
	 *
	 * @param string $markup Markup.
	 * @return array<string,int>
	 */
	private static function left_open( string $markup ): array {
		preg_match_all( '~<(/?)(div|section|article|aside|main|header|footer|figure|blockquote|table|ul|ol|details)\b~i', $markup, $tags, PREG_SET_ORDER );

		$open = array();

		foreach ( $tags as $tag ) {
			$name          = strtolower( $tag[2] );
			$open[ $name ] = ( $open[ $name ] ?? 0 ) + ( '' === $tag[1] ? 1 : -1 );
		}

		ksort( $open );

		return array_filter( $open );
	}

	/**
	 * Whether a person arranged the translation in another order than the
	 * original, or parts that moved in it stay where they are this time. The
	 * order of the texts says nothing then.
	 *
	 * @return bool
	 */
	public function is_rearranged(): bool {
		$last = -1;

		foreach ( $this->draft->target->content()->segments() as $segment ) {
			$key    = $this->draft->source_for[ $segment->key ] ?? null;
			$source = null === $key || isset( $this->draft->moving[ $key ] ) || isset( $this->draft->removing[ $segment->key ] ) ? null : $this->draft->source->content()->segment( $key );

			if ( null === $source ) {
				continue;
			}

			if ( $source->start < $last ) {
				return true;
			}

			$last = $source->start;
		}

		return false;
	}

	/**
	 * Whether the translation would have the original's markup, with each
	 * text in the same place. Line breaks and indents, how a tag ends and
	 * comments that WordPress does not read are left out.
	 *
	 * @return bool
	 */
	public function comes_out_alike(): bool {
		$source = $this->draft->source->content();
		$marks  = array();

		foreach ( $source->segments() as $number => $segment ) {
			$marks[ $segment->key ] = self::MARK[0] . $number . self::MARK[1] . $segment->text . self::END;
		}

		$content = $this->content( array(), true );

		return null === $content || self::outline( $content ) === self::outline( $source->edit()->texts( $marks )->apply() );
	}

	/**
	 * Whether the translation would have the markup it has, with each text
	 * where it is.
	 *
	 * @return bool
	 */
	public function changes_nothing(): bool {
		$draft             = clone $this->draft;
		$draft->operations = array();
		$content           = $this->content( array(), true );
		$without           = (string) ( new self( $draft ) )->content( array(), true );

		// The text of an image counts too, which the outline leaves out with the text around it.
		return null !== $content && self::outline( $content ) === self::outline( $without ) && self::numbers( $content ) === self::numbers( $without );
	}

	/**
	 * Markup without the texts, which have a number and an end, and without
	 * what does not matter for the layout. A text can have another inside it,
	 * such as that of an image.
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	private static function outline( string $markup ): string {
		$opens = '[' . self::MARK[0] . self::GONE[0] . self::OWN[0] . ']';
		$text  = "~($opens\\d+)[" . self::MARK[1] . self::GONE[1] . self::OWN[1] . '](?:[^' . self::MARK[0] . self::GONE[0] . self::OWN[0] . self::END . ']++|(?R))*+' . self::END . '~u';

		return trim( (string) preg_replace( array( $text, Outline::OTHER_COMMENTS, '~\s+~', '~\s*/?>\s*~', '~\s*<~' ), array( '$1', '', ' ', '>', '<' ), $markup ) );
	}

	/**
	 * Units without a text that would come after another text than in the
	 * original.
	 *
	 * @param array[] $units The original's units, each with the translation's that answers it or is replaced with it.
	 * @phpstan-param list<array{0:Unit,1:Unit}> $units
	 * @return list<array{0:Unit,1:Unit}>
	 */
	public function strayed( array $units ): array {
		$content = $this->content( array_column( $units, 1 ) );
		$found   = preg_match_all( '/' . self::MARK[0] . '(\d+)' . self::MARK[1] . '|' . self::UNIT[0] . '(\d+)' . self::UNIT[1] . '/u', $content ?? '', $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$last    = -1;
		$there   = array();
		$after   = array();

		foreach ( $found ? $matches : array() as $match ) {
			if ( null !== $match[1] ) {
				$last           = (int) $match[1];
				$there[ $last ] = true;
			} else {
				$after[ (int) $match[2] ] = $last;
			}
		}

		$source = $this->draft->source->content();
		$before = Outline::entries_before( $source, array_column( $units, 0 ), array_intersect_key( array_flip( array_column( $source->segments(), 'key' ) ), array_flip( array_map( static fn ( int $number ): string => $source->segments()[ $number ]->key, array_keys( $there ) ) ) ), -1 );

		return array_values( array_filter( $units, static fn ( array $pair, int $index ): bool => isset( $after[ $index ] ) && $after[ $index ] !== $before[ $pair[0]->key ], ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * The translation's content with the operations carried out, its texts
	 * numbered; null when the operations do not go together.
	 *
	 * @param Unit[] $units Units of the translation to number too. One that is replaced with a unit without a text stays, since only its place matters.
	 * @phpstan-param list<Unit> $units
	 * @param bool   $ends  Whether a character says where each text ends.
	 * @return string|null
	 */
	public function content( array $units = array(), bool $ends = false ): ?string {
		if ( array() !== $units || $ends ) {
			return $this->tried_out( $units, $ends );
		}

		if ( null === $this->last || $this->last[0] !== $this->draft->operations ) {
			$this->last = array( $this->draft->operations, $this->tried_out( array(), false ) );
		}

		return $this->last[1];
	}

	/**
	 * Carry the operations out (`content()`).
	 *
	 * @param Unit[] $units Units of the translation to number too.
	 * @phpstan-param list<Unit> $units
	 * @param bool   $ends  Whether a character says where each text ends.
	 * @return string|null
	 */
	private function tried_out( array $units, bool $ends ): ?string {
		$source = $this->draft->source->content();
		$target = $this->draft->target->content();
		$edit   = $target->edit();
		$texts  = array();
		$marked = array();

		foreach ( $source->segments() as $number => $segment ) {
			$texts[ $segment->key ] = self::MARK[0] . $number . self::MARK[1] . $segment->text . ( $ends ? self::END : '' );
			$there                  = $target->segment( $this->draft->target_for[ $segment->key ] ?? '' );

			if ( null !== $there ) {
				$marked[ $there->key ] = self::MARK[0] . $number . self::MARK[1] . $there->text . ( $ends ? self::END : '' );
			}
		}

		foreach ( $this->draft->removals as $number => $part ) {
			$there = $target->segment( (string) $part->target );

			if ( null !== $there ) {
				$marked[ $there->key ] = self::GONE[0] . $number . self::GONE[1] . $there->text . ( $ends ? self::END : '' );
			}
		}

		foreach ( $target->segments() as $number => $segment ) {
			$marked[ $segment->key ] ??= self::OWN[0] . $number . self::OWN[1] . $segment->text . ( $ends ? self::END : '' );
		}

		$edit->texts( $marked );

		foreach ( $units as $number => $unit ) {
			$edit->note( $unit->key, self::UNIT[0] . $number . self::UNIT[1] );
		}

		try {
			foreach ( $this->draft->operations as $operation ) {
				if ( 'replace' === $operation['op'] && in_array( $operation['unit'], array_column( $units, 'key' ), true ) ) {
					continue;
				}

				$fill  = array_intersect_key( $texts, $operation['fill'] ?? array() );
				$whole = array();

				foreach ( $operation['units'] ?? array() as $key => $unit ) {
					$to            = $source->require_unit( (string) $key );
					$whole[ $key ] = null === $unit ? '' : Filling::moved_lines( $target->fragment( $unit, $marked ), $target->require_unit( $unit )->prefix, $to->prefix );
					$whole        += null === $unit ? array() : Filling::settings_around( $to, $unit, $source, $target );
				}

				match ( $operation['op'] ) {
					'insert' => $edit->insert( $source, $operation['source'], $fill, $operation['after'], null === $operation['after'] ? $operation['container'] : null, array(), $whole ),
					'replace' => $edit->replace( $operation['unit'], $source, $operation['source'], $fill, array(), $whole ),
					'remove' => $edit->remove( $operation['unit'] ),
					'move' => $edit->move( $operation['unit'], $operation['after'] ),
					'text' => $edit->texts( array( $operation['target'] => $texts[ $operation['source'] ] ) ),
					'alt' => $edit->alt( $operation['unit'], $operation['image'], $source, $operation['source'], $texts[ $operation['source'] ] ),
					'empty' => $edit->clear( $operation['target'] ),
					'frame' => $edit->frame( $operation['unit'], $source, $operation['source'], $operation['gaps'] ),
					'rebuild' => $edit->rebuild( $source, $fill, array(), $whole ),
					default => null,
				};
			}//end foreach

			return $edit->apply();
		} catch ( InvalidArgumentException | ServiceError $error ) {
			unset( $error );

			return null;
		}//end try
	}

	/**
	 * Parts of the original whose text would be missing, twice, out of order
	 * or without a place.
	 *
	 * @param string $content Content with numbered texts.
	 * @return list<string>
	 */
	private function misplaced_texts( string $content ): array {
		preg_match_all( '/' . self::MARK[0] . '(\d+)' . self::MARK[1] . '/u', $content, $matches );

		$order  = array_map( 'intval', $matches[1] );
		$counts = array_count_values( $order );
		$sorted = array_flip( self::longest_run( $order ) );
		$wrong  = array();

		foreach ( $this->draft->source->content()->segments() as $number => $segment ) {
			$target = $this->draft->target_for[ $segment->key ] ?? null;
			$action = $this->draft->actions[ $segment->key ] ?? Plan::KEEP;
			$placed = isset( $this->draft->placed[ $segment->key ] );
			$waits  = ! $placed && ( in_array( $action, array( Plan::INSERT, Plan::MOVE ), true ) || ( Plan::RETRANSLATE === $action && ! $this->draft->fits( $segment->key ) ) );
			$stands = $placed || ( null !== $target && ! isset( $this->draft->removing[ $target ] ) );

			if ( $waits || ( $stands && ( 1 !== ( $counts[ $number ] ?? 0 ) || ! isset( $sorted[ $number ] ) ) ) ) {
				$wrong[] = $segment->key;
			}
		}

		return $wrong;
	}

	/**
	 * Media that would be there less often than both versions show them, or
	 * more often than either does.
	 *
	 * @param string $content Content.
	 * @return list<string>
	 */
	private function misplaced_media( string $content ): array {
		$ours   = $this->wanted_media();
		$theirs = array_count_values( ShownMedia::in( $this->draft->target->content()->content ) );
		$shown  = array_count_values( ShownMedia::in( $content ) );
		$wrong  = array();

		foreach ( $ours as $medium => $count ) {
			$medium = (string) $medium;
			$before = $theirs[ $medium ] ?? 0;
			$now    = $shown[ $medium ] ?? 0;

			// A ruler too many is no reason to rebuild anything.
			if ( 'hr' !== $medium && ( $now < min( $count, $before ) || $now > max( $count, $before ) ) ) {
				$wrong[] = $medium;
			}
		}

		return $wrong;
	}

	/**
	 * What the original shows, without the image of a block that shows
	 * another one in the translation, such as one a person chose.
	 *
	 * @return array<string,int>
	 */
	private function wanted_media(): array {
		if ( null === $this->wanted_media ) {
			$source = $this->draft->source->content();
			$target = $this->draft->target->content();
			$media  = ShownMedia::in( $source->content );

			foreach ( null === $this->pairs ? array() : $source->units() as $unit ) {
				$shown = 'block' === $unit->kind ? array() : ShownMedia::in( $source->fragment( $unit->key ) );
				$there = array() === $shown ? null : $this->pairs?->in_same_block( $unit );
				$media = null === $there ? $media : ShownMedia::without( $media, ShownMedia::without( $shown, ShownMedia::in( $target->fragment( $there->key ) ) ) );
			}

			$this->wanted_media = array_count_values( $media );
		}

		return $this->wanted_media;
	}

	/**
	 * The smallest unit of the original that shows a medium.
	 *
	 * @param string $medium Medium.
	 * @return Unit|null
	 */
	private function unit_showing( string $medium ): ?Unit {
		$source = $this->draft->source->content();
		$found  = null;

		foreach ( $source->units() as $unit ) {
			if ( ( null === $found || ( $unit->start >= $found->start && $unit->end <= $found->end ) ) && in_array( $medium, ShownMedia::in( $source->fragment( $unit->key ) ), true ) ) {
				$found = $unit;
			}
		}

		return $found;
	}

	/**
	 * The longest run of numbers that stand in rising order.
	 *
	 * @param int[] $numbers Numbers.
	 * @phpstan-param list<int> $numbers
	 * @return list<int>
	 */
	public static function longest_run( array $numbers ): array {
		$ends   = array();
		$before = array();

		foreach ( $numbers as $index => $number ) {
			$low  = 0;
			$high = count( $ends );

			while ( $low < $high ) {
				$middle = intdiv( $low + $high, 2 );

				if ( $numbers[ $ends[ $middle ] ] < $number ) {
					$low = $middle + 1;
				} else {
					$high = $middle;
				}
			}

			$before[ $index ] = $low > 0 ? $ends[ $low - 1 ] : null;
			$ends[ $low ]     = $index;
		}

		$run   = array();
		$index = array() === $ends ? null : $ends[ count( $ends ) - 1 ];

		while ( null !== $index ) {
			$run[] = $numbers[ $index ];
			$index = $before[ $index ];
		}

		return array_reverse( $run );
	}
}
