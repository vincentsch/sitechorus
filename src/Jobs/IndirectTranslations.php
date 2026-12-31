<?php
/**
 * Translations a run leaves out because they were made from another translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\Screens;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Sync\Tracking;

/**
 * A French page made from the German translation of an English one follows
 * the German page. A run over the English page skips it, since updating it
 * from English would replace what the German page says. Coverage still
 * counts it as outdated, so an estimate counts these translations on their
 * own (`indirect_left_out`), says which language they were made from and
 * what to do next, and links to the screens that compare and update each
 * one from the page it was made from.
 *
 * Only translations with something left to do count: those that are
 * outdated or not checked yet, and every one for a run that translates
 * again. Adapted versions have a count of their own (`adapted_left_out`).
 *
 * @phpstan-type Marked array{source:int,source_edition:string,next:string}
 * @phpstan-type Group array{edition:string,source_edition:string,count:int}
 * @phpstan-type Stored array{count:int,selected?:int,next:string,groups:list<Group>,items:list<array{object:array{kind:string,id:int},edition:string,translation:int,source:int,source_edition:string}>,more:int}
 */
final class IndirectTranslations {

	/**
	 * What is left to do with a translation: update it, check it first
	 * because it is not checked yet, or translate it again.
	 */
	public const UPDATE = 'update';
	public const CHECK  = 'check';
	public const AGAIN  = 'again';

	/**
	 * Mark a translation a run skips because it was made from another one.
	 *
	 * @param int      $target   The translation.
	 * @param int      $source   The translation it was made from.
	 * @param bool     $again    Whether the run translates again.
	 * @param Tracking $tracking Tracking services.
	 * @return Marked|null Null when nothing is left to do with it.
	 */
	public static function mark( int $target, int $source, bool $again, Tracking $tracking ): ?array {
		$item    = ( new ContentObjects() )->find( ObjectRef::post( $source ) );
		$edition = null === $item ? null : ( new EditionTerms() )->edition_of( $item );
		$record  = $tracking->record( $target );
		$next    = match ( true ) {
			null === $record || ! $record->has_baseline() => self::CHECK,
			$again => self::AGAIN,
			$record->needs_update => self::UPDATE,
			default => null,
		};

		return null === $edition || null === $next ? null : array(
			'source'         => $source,
			'source_edition' => $edition,
			'next'           => $next,
		);
	}

	/**
	 * What an estimate stores about the planned items it leaves out for
	 * this reason: how many, per pair of languages, and the first
	 * `JobService::LEFT_OUT_LIMIT` with their IDs. A translation counts once,
	 * also when the run names several versions of its page. The reader's
	 * titles, the IDs they may see and the sentences are added when the
	 * estimate is shown (`JobView::estimate()`).
	 *
	 * @param array $items Planned items that are not work.
	 * @phpstan-param list<PlannedItem> $items
	 * @return Stored|null Null when there are none.
	 */
	public static function stored( array $items ): ?array {
		$groups   = array();
		$listed   = array();
		$next     = array();
		$selected = 0;

		foreach ( $items as $item ) {
			if ( null === $item->indirect ) {
				continue;
			}

			++$selected;

			if ( isset( $listed[ $item->target_post ] ) ) {
				continue;
			}

			$pair            = $item->edition . '|' . $item->indirect['source_edition'];
			$groups[ $pair ] = array(
				'edition'        => $item->edition,
				'source_edition' => $item->indirect['source_edition'],
				'count'          => ( $groups[ $pair ]['count'] ?? 0 ) + 1,
			);
			$next[]          = $item->indirect['next'];

			$listed[ $item->target_post ] = array(
				'object'         => array(
					'kind' => ObjectRef::POST,
					'id'   => $item->source_post,
				),
				'edition'        => $item->edition,
				'translation'    => $item->target_post,
				'source'         => $item->indirect['source'],
				'source_edition' => $item->indirect['source_edition'],
			);
		}//end foreach

		if ( array() === $listed ) {
			return null;
		}

		return array(
			'count'    => count( $listed ),
			'selected' => $selected,
			// A list that is not all unchecked says what the checked ones need.
			'next'     => array_values( array_diff( $next, array( self::CHECK ) ) )[0] ?? self::CHECK,
			'groups'   => array_values( $groups ),
			'items'    => array_slice( array_values( $listed ), 0, JobService::LEFT_OUT_LIMIT ),
			'more'     => max( 0, count( $listed ) - JobService::LEFT_OUT_LIMIT ),
		);
	}

	/**
	 * Whether they are the only reason that a run has nothing to do: their
	 * sentence then says it all.
	 *
	 * @param array<string,mixed> $estimate Estimate.
	 * @return bool
	 */
	public static function only( array $estimate ): bool {
		return is_array( $estimate['indirect_left_out'] ?? null ) && ( $estimate['items']['total'] ?? 0 ) === $estimate['indirect_left_out']['selected'];
	}

	/**
	 * How many there are, which language they were made from, and what to do:
	 * "3 French translations were made from German. Update them from their
	 * German pages." Several languages are left out of the sentence;
	 * `groups` has them.
	 *
	 * @param int    $count  How many.
	 * @param array  $groups Counts per pair of languages.
	 * @phpstan-param list<Group> $groups
	 * @param string $next   What is left to do.
	 * @return string
	 */
	public static function sentence( int $count, array $groups, string $next ): string {
		$number  = number_format_i18n( $count );
		$targets = array_values( array_unique( array_column( $groups, 'edition' ) ) );
		$sources = array_values( array_unique( array_column( $groups, 'source_edition' ) ) );

		if ( 1 !== count( $sources ) ) {
			/* translators: %s: Number of translations. */
			return sprintf( _n( '%s translation was made from another translation. Review it against the page it was made from.', '%s translations were made from other translations. Review each one against the page it was made from.', $count, 'sitechorus' ), $number );
		}

		$source = Labels::language( $sources[0] );
		$made   = 1 === count( $targets )
			/* translators: 1: Number of translations, 2: Their language, such as "French", 3: Language they were made from, such as "German". */
			? sprintf( _n( '%1$s %2$s translation was made from %3$s.', '%1$s %2$s translations were made from %3$s.', $count, 'sitechorus' ), $number, Labels::language( $targets[0] ), $source )
			/* translators: 1: Number of translations, 2: Language they were made from, such as "German". */
			: sprintf( _n( '%1$s translation was made from %2$s.', '%1$s translations were made from %2$s.', $count, 'sitechorus' ), $number, $source );

		return $made . ' ' . self::next_step( $next, $count, $source );
	}

	/**
	 * The note of one item: "This French translation was made from German.
	 * Update it from its German page.", or that nothing is left to do.
	 *
	 * @param string     $edition The translation's language.
	 * @param array|null $marked  What is left to do with it.
	 * @phpstan-param Marked|null $marked
	 * @return string
	 */
	public static function note( string $edition, ?array $marked ): string {
		if ( null === $marked ) {
			return __( 'Already up to date.', 'sitechorus' );
		}

		$source = Labels::language( $marked['source_edition'] );

		/* translators: 1: Language of the translation, such as "French", 2: Language it was made from, such as "German". */
		return sprintf( __( 'This %1$s translation was made from %2$s.', 'sitechorus' ), Labels::language( $edition ), $source ) . ' ' . self::next_step( $marked['next'], 1, $source );
	}

	/**
	 * The screen that compares and updates the listed translations from the
	 * pages they were made from: What changed for one, and for several the
	 * Translations list with exactly their originals, whichever versions of
	 * them the run named. Null when the reader may open none of them.
	 *
	 * @param array $items Listed items as the reader sees them.
	 * @phpstan-param list<array{edition:string,translation:int|null,source:int|null}> $items
	 * @param int   $count     How many there are, also beyond the listed ones.
	 * @param array $originals The originals the list can show, by translation.
	 * @phpstan-param array<int,int> $originals
	 * @return array{label:string,url:string}|null
	 */
	public static function link( array $items, int $count, array $originals ): ?array {
		$open = array_values( array_filter( $items, static fn ( array $item ): bool => null !== $item['translation'] && null !== $item['source'] ) );

		if ( array() === $open ) {
			return null;
		}

		$listed = array_values( array_filter( $open, static fn ( array $item ): bool => isset( $originals[ $item['translation'] ] ) ) );
		$open   = count( $listed ) > 1 ? $listed : array( $listed[0] ?? $open[0] );

		$label = count( $open ) === $count
			? _n( 'Review this translation', 'Review these translations', $count, 'sitechorus' )
			/* translators: %s: Number of translations the link opens, fewer than there are. */
			: sprintf( _n( 'Review %s of these translations', 'Review %s of these translations', count( $open ), 'sitechorus' ), number_format_i18n( count( $open ) ) );

		return array(
			'label' => $label,
			'url'   => 1 === count( $open )
				? Screens::url(
					Screens::CHANGES,
					array(
						'kind'    => ObjectRef::POST,
						'id'      => (int) $open[0]['source'],
						'edition' => $open[0]['edition'],
					)
				)
				: Screens::url(
					Screens::TRANSLATIONS,
					array(
						'edition' => $open[0]['edition'],
						'include' => implode( ',', array_unique( array_map( static fn ( array $item ): int => $originals[ $item['translation'] ], $open ) ) ),
					)
				),
		);
	}

	/**
	 * What to do with translations made from one language.
	 *
	 * @param string $next   What is left to do.
	 * @param int    $count  How many.
	 * @param string $source Name of the language they were made from.
	 * @return string
	 */
	private static function next_step( string $next, int $count, string $source ): string {
		$text = match ( $next ) {
			/* translators: %s: Language the translation was made from, such as "German". */
			self::CHECK => _n( 'Check it side by side with its %s page.', 'Check them side by side with their %s pages.', $count, 'sitechorus' ),
			/* translators: %s: Language the translation was made from, such as "German". */
			self::AGAIN => _n( 'Translate it again from its %s page.', 'Translate them again from their %s pages.', $count, 'sitechorus' ),
			/* translators: %s: Language the translation was made from, such as "German". */
			default => _n( 'Update it from its %s page.', 'Update them from their %s pages.', $count, 'sitechorus' ),
		};

		return sprintf( $text, $source );
	}
}
