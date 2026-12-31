<?php
/**
 * The languages a language falls back to, in order.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editions;

use SiteChorus\Sync\SameAsOriginal;

/**
 * A language's fallback chain: the language itself, its
 * `fallback_edition`, that language's fallback, and so on, then the main
 * language, each once. Market pages, market details, the market hooks and
 * fallback listings all read it, so they agree on the order.
 *
 * A visitor's page passes the visitor's view (`$hides_hidden` when they
 * may not see hidden languages); sitemaps, hreflang and the statuses pass
 * the public view, so a hidden language inside a chain never lends the
 * languages after it its pages. The language itself always comes first;
 * whether it may be seen is its callers' question.
 */
final class FallbackChain {

	/**
	 * The chain of a language.
	 *
	 * @param Edition          $edition      Language.
	 * @param EditionsDocument $document     Editions.
	 * @param bool             $hides_hidden Whether hidden languages are skipped.
	 * @return list<Edition>
	 */
	public static function of( Edition $edition, EditionsDocument $document, bool $hides_hidden ): array {
		$chain = array( $edition->id => $edition );
		$next  = $edition->fallback_edition;

		// The main language ends every chain, so the walk stops there.
		while ( null !== $next && ! isset( $chain[ $next ] ) && ! $document->is_main( $next ) ) {
			$found = $document->find( $next );

			if ( null === $found ) {
				break;
			}

			$chain[ $found->id ] = $found;
			$next                = $found->fallback_edition;
		}

		$main = $document->main();

		$chain[ $main->id ] = $main;

		$visible = array( $edition );

		foreach ( $chain as $id => $member ) {
			if ( $id === $edition->id || ( $hides_hidden && ! $member->is_live() && ! $document->is_main( $id ) ) ) {
				continue;
			}

			$visible[] = $member;
		}

		return $visible;
	}

	/**
	 * The languages of a chain that share its first language's base
	 * language, such as German (Austria) and German, in their order.
	 *
	 * @param Edition[] $chain Chain, the language first.
	 * @phpstan-param list<Edition> $chain
	 * @return list<Edition>
	 */
	public static function same_language( array $chain ): array {
		if ( array() === $chain ) {
			return array();
		}

		$first = $chain[0];

		return array_values( array_filter( $chain, static fn ( Edition $member ): bool => SameAsOriginal::variants( $first->language, $member->language ) ) );
	}

	/**
	 * The first language after the language itself, or null: the language
	 * that stands in for it.
	 *
	 * @param Edition[] $chain Chain, the language first.
	 * @phpstan-param list<Edition> $chain
	 * @return Edition|null
	 */
	public static function first_after( array $chain ): ?Edition {
		return $chain[1] ?? null;
	}

	/**
	 * The language that stands in for a language under a content policy,
	 * in the public view: under `fallback` the first other language of its
	 * chain, under `market_pages` the first other language of its base
	 * language. Null under `hide`, for the main language, and for a market
	 * language whose chain has no other language of its base language.
	 *
	 * @param Edition          $edition  Language.
	 * @param string           $policy   `hide`, `fallback` or `market_pages`.
	 * @param EditionsDocument $document Editions.
	 * @return Edition|null
	 */
	public static function stand_in( Edition $edition, string $policy, EditionsDocument $document ): ?Edition {
		if ( $document->is_main( $edition->id ) ) {
			return null;
		}

		return match ( $policy ) {
			'fallback'     => self::first_after( self::of( $edition, $document, true ) ),
			'market_pages' => self::first_after( self::same_language( self::of( $edition, $document, true ) ) ),
			default        => null,
		};
	}
}
