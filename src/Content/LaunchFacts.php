<?php
/**
 * What making a language live changes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\FallbackChain;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Switcher\Placements;

/**
 * The facts the go-live confirmation shows (`ux.md` 5.2.4), reported by
 * the dry run of `POST /editions/{id}/launch` and, written as done, by the
 * launch itself: the address that becomes visible, how many items are
 * translated, drafts, missing and left untranslated on purpose (pages and
 * posts apart from categories and tags), what happens to the drafts and
 * missing ones, which archives of categories and tags are shown as market
 * pages (`market_terms_sentence()`), what visitors see of the others without
 * a version (`terms_sentence()`), a warning when no page or post is published (so
 * visitors find nothing), and whether the language switcher is placed
 * yet: stored on the site, or asked for by a page within the last 30 days
 * (`Switcher\Placements::placed()`), so a switcher the theme prints counts
 * while the language is still hidden and the switcher shows visitors
 * nothing.
 *
 * `translated` counts what visitors can see: published page and post
 * translations (up to date, outdated or not checked yet) and terms with a
 * version. Items left untranslated on purpose are neither translated nor
 * missing, as on the Overview and in `GET /status`. In a language that
 * shows market pages, the pages and posts it shows as market pages and the
 * terms whose archives it shows are
 * visible too and count as `market_pages`, so each set of counts adds up:
 * `total = translated + draft + missing + left_untranslated +
 * market_pages`. The sentences name the language that stands in for the
 * language: under "Show the original" the first language of its fallback
 * chain, under market pages every other language of its base language in
 * its chain, nearest first, such as "German (Austria) or German"
 * (`stand_ins()`). The market sentence counts what stays at their address
 * as the Overview does (`Coverage::left_in()`), and says nothing of it when
 * nothing does.
 * Counts what `GET /coverage` counts, so site parts are left out. Pages
 * and posts written in the language itself, such as those kept only in one
 * region, are nobody's translation and in none of these counts, but
 * visitors see them: they belong to the language's "pages of its own" and
 * keep the warning away (`written()`). Reads cached counts only. Hiding a
 * language (`HideFacts`) counts its public pages and posts with the same
 * methods.
 *
 * @phpstan-type PostCounts array{total:int,translated:int,draft:int,missing:int,left_untranslated:int,market_pages:int}
 * @phpstan-type TermCounts array{total:int,translated:int,missing:int,left_untranslated:int,market_pages:int}
 * @phpstan-type Counts array{total:int,translated:int,draft:int,missing:int,left_untranslated:int,market_pages:int,posts:PostCounts,terms:TermCounts}
 * @phpstan-type Facts array{url:string,total:int,translated:int,draft:int,missing:int,left_untranslated:int,market_pages:int,posts:PostCounts,terms:TermCounts,content_policy:string,switcher_placed:bool,indexnow:bool,x_default:bool,sentences:list<string>}
 */
final class LaunchFacts {

	/**
	 * Create the facts.
	 *
	 * @param EditionRegistry|null $editions Editions.
	 * @param Coverage|null        $coverage Coverage counter.
	 * @param Placements|null      $placements Switcher placements.
	 */
	public function __construct(
		private ?EditionRegistry $editions = null,
		private ?Coverage $coverage = null,
		private ?Placements $placements = null
	) {
		$this->editions   ??= new EditionRegistry();
		$this->coverage   ??= new Coverage( $this->editions );
		$this->placements ??= new Placements();
	}

	/**
	 * The facts of making an edition live.
	 *
	 * @param Actor   $actor   Who asks; counts follow what they may read.
	 * @param Edition $edition Edition.
	 * @param bool    $done    Whether the language went live just now: the sentences then say what visitors can see now, instead of what they will see.
	 * @return Facts
	 */
	public function of( Actor $actor, Edition $edition, bool $done = false ): array {
		$counts  = $this->counts( $actor, $edition );
		$posts   = $counts['posts'];
		$url     = EditionUrls::current()->home( $edition );
		$address = Labels::readable_address( $url );
		$placed  = (bool) $this->placements?->placed();
		$main    = self::stand_in_name( $edition );
		$written = $this->written( $actor, $edition );
		$market  = 'market_pages' === $edition->content_policy && MarketPages::uses_market_pages( $edition, EditionUrls::current()->document() );
		// Items left untranslated on purpose are not waiting for a translation, so they are not counted against the language.
		$shown = $posts['total'] - $posts['left_untranslated'] - $posts['market_pages'];

		$sentences = array(
			$done
				/* translators: 1: Language name, 2: Address, such as "example.com/en/". */
				? sprintf( __( '%1$s is live at %2$s.', 'sitechorus' ), $edition->name, $address )
				/* translators: 1: Language name, 2: Address, such as "example.com/en/". */
				: sprintf( __( '%1$s becomes visible at %2$s.', 'sitechorus' ), $edition->name, $address ),
		);

		if ( $market ) {
			// Only what has a version in a language that stands in stays at its address, as the Overview counts it.
			$stay    = (int) ( $this->coverage?->left_in( self::reader( $actor ), $edition, self::stand_ins( $edition ) )['posts'] ?? 0 );
			$visible = self::market_sentence( $edition, $posts, $written, $address, $stay, $main, $done );

			// With nothing to show and nothing that stays, the warning that visitors would find nothing says it all.
			if ( '' !== $visible ) {
				$sentences[] = $visible;
			}
		} elseif ( 0 === $counts['missing'] + $counts['draft'] ) {
			$all = $counts['total'] - $counts['left_untranslated'];
			/* translators: %s: Number of items. */
			$sentences[] = sprintf( _n( '%s item is translated.', 'All %s items are translated.', $all, 'sitechorus' ), number_format_i18n( $all ) );
		} elseif ( $shown > 0 ) {
			// What visitors see are the published pages and posts; a term shows nothing without them.
			$parts = array(
				$done
					/* translators: 1: Number of published pages and posts, 2: Number of pages and posts, 3: Language name. */
					? sprintf( _n( 'Visitors can see %1$s of %2$s page or post in %3$s.', 'Visitors can see %1$s of %2$s pages and posts in %3$s.', $shown, 'sitechorus' ), number_format_i18n( $posts['translated'] ), number_format_i18n( $shown ), $edition->name )
					/* translators: 1: Number of published pages and posts, 2: Number of pages and posts, 3: Language name. */
					: sprintf( _n( 'Visitors will see %1$s of %2$s page or post in %3$s.', 'Visitors will see %1$s of %2$s pages and posts in %3$s.', $shown, 'sitechorus' ), number_format_i18n( $posts['translated'] ), number_format_i18n( $shown ), $edition->name ),
			);

			if ( $posts['draft'] > 0 ) {
				/* translators: %s: Number of drafts. */
				$parts[] = sprintf( _n( '%s is still a draft.', '%s are still drafts.', $posts['draft'], 'sitechorus' ), number_format_i18n( $posts['draft'] ) );
			}

			if ( $posts['missing'] > 0 ) {
				/* translators: %s: Number of pages and posts without a version. */
				$parts[] = sprintf( _n( '%s is missing.', '%s are missing.', $posts['missing'], 'sitechorus' ), number_format_i18n( $posts['missing'] ) );
			}

			if ( $posts['draft'] + $posts['missing'] > 0 ) {
				$parts[] = 'fallback' === $edition->content_policy
					/* translators: %s: Name of the language that stands in, such as "English". */
					? sprintf( __( 'They are shown in %s instead, hidden from search engines.', 'sitechorus' ), $main )
					/* translators: %s: Language name. */
					: sprintf( __( 'They are left out of %s pages.', 'sitechorus' ), $edition->name );
			}

			$sentences[] = implode( ' ', $parts );
		}//end if

		// The archives the language shows, then the categories and tags without a version, after the pages and posts (or the address): what visitors see of the latter follows the content policy.
		$archives = $this->market_terms_sentence( $actor, $edition );

		if ( '' !== $archives ) {
			$sentences[] = $archives;
		}

		$without = self::terms_without_version( $edition, $counts['terms'] );

		if ( $without > 0 ) {
			$sentences[] = self::terms_sentence( $edition, $without, $main );
		}

		// Market pages are visible pages of the language too, and so is what is written in it.
		if ( $posts['translated'] + $posts['market_pages'] + $written < 1 ) {
			$sentences[] = $done ? self::nothing_visible_now( $edition, $main ) : self::nothing_visible( $edition, $main );
		}

		/* translators: %s: Language name. */
		$sentences[] = sprintf( __( 'Search engines are told about the %s pages through language links and the sitemap.', 'sitechorus' ), $edition->name );

		$settings  = ( new SettingsStore() )->get();
		$indexnow  = IndexNow::sends( $settings );
		$x_default = $edition->id === $settings->x_default;

		if ( $indexnow ) {
			$sentences[] = $done
				? __( 'SiteChorus also tells them through IndexNow within a few minutes.', 'sitechorus' )
				: __( 'SiteChorus also tells them through IndexNow a few minutes after the launch.', 'sitechorus' );
		}

		if ( $x_default ) {
			$sentences[] = $done
				/* translators: %s: Language name. */
				? sprintf( __( '%1$s is the default version for search engines (x-default): pages with a version in %1$s now name it as the default.', 'sitechorus' ), $edition->name )
				/* translators: %s: Language name. */
				: sprintf( __( '%1$s is the default version for search engines (x-default), so after the launch, pages with a version in %1$s name it as the default.', 'sitechorus' ), $edition->name );
		}

		if ( ! $placed ) {
			/* translators: %s: Language name. */
			$sentences[] = sprintf( __( 'The language switcher is not on your site yet. Visitors can only reach %s through links.', 'sitechorus' ), $edition->name );
		}

		return array(
			'url'               => $url,
			'total'             => $counts['total'],
			'translated'        => $counts['translated'],
			'draft'             => $counts['draft'],
			'missing'           => $counts['missing'],
			'left_untranslated' => $counts['left_untranslated'],
			'market_pages'      => $counts['market_pages'],
			'posts'             => $posts,
			'terms'             => $counts['terms'],
			'content_policy'    => $edition->content_policy,
			'switcher_placed'   => $placed,
			'indexnow'          => $indexnow,
			'x_default'         => $x_default,
			'sentences'         => $sentences,
		);
	}

	/**
	 * What an edition's content counts, from the coverage rows: pages and
	 * posts (`posts`) apart from categories and tags (`terms`, which have no
	 * drafts), and their sums at the top level. `translated` is up to date
	 * plus outdated plus not checked yet: what visitors can see.
	 *
	 * @param Actor   $actor   Who asks; counts follow what they may read.
	 * @param Edition $edition Edition.
	 * @return Counts
	 */
	public function counts( Actor $actor, Edition $edition ): array {
		$posts = array(
			'total'             => 0,
			'translated'        => 0,
			'draft'             => 0,
			'missing'           => 0,
			'left_untranslated' => 0,
			'market_pages'      => 0,
		);
		$terms = array(
			'total'             => 0,
			'translated'        => 0,
			'missing'           => 0,
			'left_untranslated' => 0,
			'market_pages'      => 0,
		);

		foreach ( (array) $this->coverage?->rows( self::reader( $actor ) ) as $row ) {
			if ( $row['edition'] !== $edition->id ) {
				continue;
			}

			$translated = $row['up_to_date'] + $row['outdated'] + $row['unknown_baseline'];

			if ( ObjectRef::POST === $row['kind'] ) {
				$posts['total']             += $row['total'];
				$posts['translated']        += $translated;
				$posts['draft']             += $row['draft'];
				$posts['missing']           += $row['missing'];
				$posts['left_untranslated'] += $row['left_untranslated'];
				$posts['market_pages']      += $row['market_pages'];
				continue;
			}

			$terms['total']             += $row['total'];
			$terms['translated']        += $translated;
			$terms['missing']           += $row['missing'];
			$terms['left_untranslated'] += $row['left_untranslated'];
			$terms['market_pages']      += $row['market_pages'];
		}//end foreach

		return array(
			'total'             => $posts['total'] + $terms['total'],
			'translated'        => $posts['translated'] + $terms['translated'],
			'draft'             => $posts['draft'],
			'missing'           => $posts['missing'] + $terms['missing'],
			'left_untranslated' => $posts['left_untranslated'] + $terms['left_untranslated'],
			'market_pages'      => $posts['market_pages'] + $terms['market_pages'],
			'posts'             => $posts,
			'terms'             => $terms,
		);
	}

	/**
	 * The published pages and posts written in the language itself, which no
	 * count of `counts()` holds: originals and pages without versions, such
	 * as those kept only in one region.
	 *
	 * @param Actor   $actor   Who asks.
	 * @param Edition $edition Edition.
	 * @return int
	 */
	public function written( Actor $actor, Edition $edition ): int {
		return (int) ( $this->coverage?->originals( self::reader( $actor ) )[ $edition->id ]['posts'] ?? 0 );
	}

	/**
	 * Who counts: counting needs the right to read content, so people who
	 * manage without it get the site's counts.
	 *
	 * @param Actor $actor Who asks.
	 * @return Actor
	 */
	private static function reader( Actor $actor ): Actor {
		return $actor->can( Capabilities::TRANSLATE ) ? $actor : Actor::system();
	}

	/**
	 * Which archives a language shows as market pages, each kind by the name
	 * WordPress has for it: "4 categories and 2 tags are shown as market
	 * pages." Empty when it shows none.
	 *
	 * @param Actor   $actor   Who asks.
	 * @param Edition $edition Language.
	 * @return string
	 */
	public function market_terms_sentence( Actor $actor, Edition $edition ): string {
		$total = 0;
		$kinds = array();

		foreach ( array() === MarketTerms::taxonomies() ? array() : (array) $this->coverage?->rows( self::reader( $actor ), Coverage::BY_TYPE ) as $row ) {
			if ( $row['edition'] !== $edition->id || ObjectRef::TERM !== $row['kind'] || 0 === $row['market_pages'] ) {
				continue;
			}

			$total  += $row['market_pages'];
			$kinds[] = Labels::counted_terms( $row['market_pages'], (string) $row['type'] );
		}

		return 0 === $total ? '' : sprintf(
			/* translators: %s: Number and kind of archives, such as "4 categories and 2 tags". */
			_n( '%s is shown as a market page.', '%s are shown as market pages.', $total, 'sitechorus' ),
			wp_sprintf_l( '%l', $kinds )
		);
	}

	/**
	 * How many categories and tags `terms_sentence()` names: those missing
	 * in the language, and in a language that shows market pages every one
	 * without a version of its own whose archive it does not show. None is
	 * missing there (`LeftUntranslated::by()`), yet its menus link to them at
	 * another address.
	 *
	 * @param Edition $edition Edition.
	 * @param array   $terms   Its counts of categories and tags.
	 * @phpstan-param TermCounts $terms
	 * @return int
	 */
	public static function terms_without_version( Edition $edition, array $terms ): int {
		return $terms['missing'] + ( self::has_stand_ins( $edition ) ? $terms['left_untranslated'] : 0 );
	}

	/**
	 * Whether a language shows market pages and has a language of its base
	 * language to show them from. Without one it behaves as "Leave it out".
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	private static function has_stand_ins( Edition $edition ): bool {
		$document = EditionUrls::current()->document();

		return MarketPages::uses_market_pages( $edition, $document ) && array() !== MarketPages::stand_ins( $edition, $document, true );
	}

	/**
	 * What visitors see of the categories and tags that have no version in
	 * the language, by its content policy: under "Show the original" and
	 * market pages the language's lists of categories and tags leave them
	 * out and its menus link to the versions of the language that stands in
	 * (`VisibleTargets`); under "Leave it out" its pages leave them out,
	 * menus included
	 * (`QueryFilter::filter_terms()`, `PostCopier::map_terms()`). The same
	 * sentence before and after going live, so the Go live dialog can find
	 * it among the facts.
	 *
	 * @param Edition $edition Edition.
	 * @param int     $missing Categories and tags without a version there (`terms_without_version()`).
	 * @param string  $main    Name of the language that stands in (`stand_in_name()`).
	 * @return string
	 */
	public static function terms_sentence( Edition $edition, int $missing, string $main ): string {
		if ( 'fallback' === $edition->content_policy || self::has_stand_ins( $edition ) ) {
			return sprintf(
				/* translators: 1: Number of categories and tags, 2: Language name, 3: Name of the language that stands in, such as "English", or "German (Austria) or German". */
				_n(
					'%1$s category or tag has no %2$s version yet. %2$s lists of categories and tags leave it out, and %2$s menus link to its %3$s version instead.',
					'%1$s categories and tags have no %2$s version yet. %2$s lists of categories and tags leave them out, and %2$s menus link to their %3$s versions instead.',
					$missing,
					'sitechorus'
				),
				number_format_i18n( $missing ),
				$edition->name,
				$main
			);
		}

		return sprintf(
			/* translators: 1: Number of categories and tags, 2: Language name. */
			_n(
				'%1$s category or tag has no %2$s version yet, so %2$s pages leave it out, also in menus.',
				'%1$s categories and tags have no %2$s version yet, so %2$s pages leave them out, also in menus.',
				$missing,
				'sitechorus'
			),
			number_format_i18n( $missing ),
			$edition->name
		);
	}

	/**
	 * The warning when no page or post is published in the language:
	 * visitors would find nothing there, or only the main language's
	 * pages. Going live stays possible; the person may have a reason.
	 *
	 * @param Edition $edition Edition.
	 * @param string  $main    Name of the main language.
	 * @return string
	 */
	public static function nothing_visible( Edition $edition, string $main ): string {
		return 'fallback' !== $edition->content_policy
			/* translators: %s: Language name. */
			? sprintf( __( 'Visitors would find nothing in %s: no page or post is published there yet. Publish at least one translation first, or go live anyway.', 'sitechorus' ), $edition->name )
			/* translators: 1: Language name, 2: Name of the main language. */
			: sprintf( __( 'No page or post is published in %1$s yet, so visitors would only find %2$s pages there. Publish at least one translation first, or go live anyway.', 'sitechorus' ), $edition->name, $main );
	}

	/**
	 * The same warning after the language went live.
	 *
	 * @param Edition $edition Edition.
	 * @param string  $main    Name of the main language.
	 * @return string
	 */
	private static function nothing_visible_now( Edition $edition, string $main ): string {
		return 'fallback' !== $edition->content_policy
			/* translators: %s: Language name. */
			? sprintf( __( 'Visitors find nothing in %s yet: no page or post is published there. Publish a translation to change that.', 'sitechorus' ), $edition->name )
			/* translators: 1: Language name, 2: Name of the main language. */
			: sprintf( __( 'No page or post is published in %1$s yet, so visitors find only %2$s pages there. Publish a translation to change that.', 'sitechorus' ), $edition->name, $main );
	}

	/**
	 * The names of the languages that stand in for a language
	 * (`stand_ins()`): "German", or for German (Switzerland), which falls
	 * back to German (Austria) and then German, "German (Austria) or
	 * German".
	 *
	 * @param Edition $edition Language.
	 * @return string
	 */
	public static function stand_in_name( Edition $edition ): string {
		return Labels::language_alternatives( array_map( static fn ( Edition $other ): string => $other->name, self::stand_ins( $edition ) ) );
	}

	/**
	 * The languages that stand in for a language where it has no version,
	 * nearest first: in a language that shows market pages every other
	 * language of its base language in its chain (`MarketPages::stand_ins()`),
	 * as its pages come from, and stay at, the first one that has a version;
	 * otherwise the one of `stand_in()`. Public view.
	 *
	 * @param Edition $edition Language.
	 * @return non-empty-list<Edition>
	 */
	public static function stand_ins( Edition $edition ): array {
		$document = EditionUrls::current()->document();
		$chain    = MarketPages::uses_market_pages( $edition, $document ) ? array_values( array_slice( FallbackChain::same_language( FallbackChain::of( $edition, $document, true ) ), 1 ) ) : array();

		return array() === $chain ? array( self::stand_in( $edition ) ) : $chain;
	}

	/**
	 * The language that stands in for a language where it has no version:
	 * under "Show the original" the first other language of its fallback
	 * chain, under market pages the first other language of its base
	 * language (`FallbackChain::same_language()`), else the main language.
	 * Public view.
	 *
	 * @param Edition $edition Language.
	 * @return Edition
	 */
	public static function stand_in( Edition $edition ): Edition {
		$document = EditionUrls::current()->document();
		$policy   = 'market_pages' === $edition->content_policy && ! MarketPages::uses_market_pages( $edition, $document ) ? 'fallback' : $edition->content_policy;

		return FallbackChain::stand_in( $edition, $policy, $document ) ?? FallbackChain::stand_in( $edition, 'fallback', $document ) ?? $document->main();
	}

	/**
	 * What visitors see in a language that shows market pages: "Visitors
	 * will see 76 market pages and 3 pages of its own in German (Austria) at
	 * example.com/at/. 430 pages and posts stay at their German address.",
	 * naming only the parts there are, then its drafts and missing pages,
	 * which are not shown. Its own pages are its published versions and what
	 * is written in it; what stays is what has a version in a language that
	 * stands in (`Coverage::left_in()`), as the Overview counts it, so a page
	 * that exists only in English is not said to stay at a German address.
	 *
	 * @param Edition $edition  Language.
	 * @param array   $posts    Its counts of pages and posts.
	 * @phpstan-param PostCounts $posts
	 * @param int     $written  Published pages and posts written in it (`written()`).
	 * @param string  $address  Its readable address.
	 * @param int     $stay     Pages and posts that stay at the address of a language that stands in.
	 * @param string  $stand_in Names of the languages that stand in (`stand_in_name()`).
	 * @param bool    $done     Whether it went live just now.
	 * @return string
	 */
	private static function market_sentence( Edition $edition, array $posts, int $written, string $address, int $stay, string $stand_in, bool $done ): string {
		$own  = $posts['translated'] + $written;
		$seen = array();

		if ( $posts['market_pages'] > 0 ) {
			/* translators: %s: Number of market pages. */
			$seen[] = sprintf( _n( '%s market page', '%s market pages', $posts['market_pages'], 'sitechorus' ), number_format_i18n( $posts['market_pages'] ) );
		}

		if ( $own > 0 ) {
			/* translators: %s: Number of pages and posts of the language's own. */
			$seen[] = sprintf( _n( '%s page of its own', '%s pages of its own', $own, 'sitechorus' ), number_format_i18n( $own ) );
		}

		$parts = array();

		// Only what exists; with nothing at all, the warning that visitors would find nothing follows.
		if ( array() !== $seen ) {
			$what = 2 === count( $seen )
				/* translators: 1: Number of market pages, such as "76 market pages", 2: Number of its own pages, such as "3 pages of its own". */
				? sprintf( __( '%1$s and %2$s', 'sitechorus' ), $seen[0], $seen[1] )
				: $seen[0];
			$parts[] = $done
				/* translators: 1: What visitors see, such as "76 market pages and 3 pages of its own", 2: Language name, 3: Address, such as "example.com/at/". */
				? sprintf( __( 'Visitors can see %1$s in %2$s at %3$s.', 'sitechorus' ), $what, $edition->name, $address )
				/* translators: 1: What visitors see, such as "76 market pages and 3 pages of its own", 2: Language name, 3: Address, such as "example.com/at/". */
				: sprintf( __( 'Visitors will see %1$s in %2$s at %3$s.', 'sitechorus' ), $what, $edition->name, $address );
		}

		if ( $stay > 0 ) {
			/* translators: 1: Number of pages and posts, 2: Name of the language that stands in, such as "German", or "German (Austria) or German". */
			$parts[] = sprintf( _n( '%1$s page or post stays at its %2$s address.', '%1$s pages and posts stay at their %2$s address.', $stay, 'sitechorus' ), number_format_i18n( $stay ), $stand_in );
		}

		if ( $posts['draft'] > 0 ) {
			/* translators: %s: Number of drafts. */
			$parts[] = sprintf( _n( '%s is still a draft.', '%s are still drafts.', $posts['draft'], 'sitechorus' ), number_format_i18n( $posts['draft'] ) );
		}

		if ( $posts['missing'] > 0 ) {
			/* translators: %s: Number of pages and posts without a version. */
			$parts[] = sprintf( _n( '%s is missing.', '%s are missing.', $posts['missing'], 'sitechorus' ), number_format_i18n( $posts['missing'] ) );
		}

		return implode( ' ', $parts );
	}
}
