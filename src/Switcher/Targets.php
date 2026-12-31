<?php
/**
 * Where each switcher entry leads.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Options\SiteTextFilters;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Routing\BaseLinks;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Seo\Alternate;
use SiteChorus\Seo\Alternates;
use SiteChorus\Seo\PageAlternates;
use SiteChorus\Seo\RequestType;
use WP_Term;

/**
 * One target per edition, from `Seo\Alternates`, the service hreflang and
 * the sitemaps read too: the page's version in that edition when a visitor
 * can open it (published; the same rule as menus) and, for an archive in an
 * edition that lists only its own content ("Leave it out"), when it lists
 * something there; else an equivalent page, else what the `missing` option
 * says (that edition's home, a disabled entry, or nothing), after the
 * filter `sitechorus_switcher_target` had its say (an address of the site
 * wins). Where a visitor would land on the home, content that is not
 * translated (`Seo\SharedContent`) leads to itself in that edition instead:
 * a shopper who changes the language on a product stays on the product.
 * Drafts and empty archives are never targets. Hidden editions
 * appear only for people who can translate, marked hidden. A post shown as
 * a market page in a language is one of its versions there
 * (`Seo\Alternates`), so a market language's entry leads to the market
 * page, and on a market page the other entries are what the shown post's
 * own page offers.
 *
 * For switchers that name entries by the version's title (`names: title`)
 * each target also carries that title: a post's or page's title, a term's
 * name, the static front page's or posts page's title, and the site title
 * in that edition for a home that lists posts. Every other entry (other
 * archives, and a home linked because the page has no version there) has
 * none and shows the language's name. The versions' posts and terms are
 * already in WordPress's caches from the batch that found them, so the
 * titles need no query.
 */
final class Targets {

	/**
	 * Targets for the current page, by `missing` option and whether they carry titles, for the page answers they were made from.
	 *
	 * @var array<string,list<Target>>
	 */
	private static array $memo = array();

	/**
	 * Page answers the memo belongs to.
	 *
	 * @var PageAlternates|null
	 */
	private static ?PageAlternates $page = null;

	/**
	 * The targets of the current page, in edition order.
	 *
	 * @param Options $options Switcher options.
	 * @return list<Target>
	 */
	public static function current( Options $options ): array {
		$page = Alternates::current();

		if ( self::$page !== $page ) {
			self::$memo = array();
			self::$page = $page;
		}

		$titled = 'title' === $options->names;
		$key    = $options->missing . ( $titled ? '|title' : '' );

		if ( ! isset( self::$memo[ $key ] ) ) {
			self::$memo[ $key ] = self::for_page( $page, $options->missing, $titled );
		}

		return self::$memo[ $key ];
	}

	/**
	 * Forget the targets, as a new request would.
	 */
	public static function forget(): void {
		self::$memo = array();
		self::$page = null;
	}

	/**
	 * The targets of a page, in edition order: every edition the viewer may
	 * see, the page's own first marked current.
	 *
	 * @param PageAlternates $page    The page's answers.
	 * @param string         $missing `home`, `disabled` or `hide`.
	 * @param bool           $titled  Whether the targets carry the titles of their versions.
	 * @return list<Target>
	 */
	public static function for_page( PageAlternates $page, string $missing, bool $titled = false ): array {
		$urls     = EditionUrls::current();
		$document = $urls->document();
		$hidden   = RequestContext::can_see_hidden();
		$versions = self::by_edition( $page->versions() );
		$similar  = null;
		$targets  = array();

		foreach ( $document->all() as $edition ) {
			$is_hidden = ! $edition->is_live() && ! $document->is_main( $edition->id );

			if ( $is_hidden && ! $hidden ) {
				continue;
			}

			if ( $edition->id === $page->edition->id ) {
				$own       = $versions[ $edition->id ] ?? null;
				$targets[] = new Target( $edition, Target::CURRENT, $own->url ?? $page->address ?? $urls->home( $edition ), $is_hidden, $titled && null !== $own ? self::title( $own, $page ) : null );
				continue;
			}

			$version = $versions[ $edition->id ] ?? null;

			if ( null !== $version && $version->viewable && ! $page->lists_nothing( $version ) ) {
				$targets[] = new Target( $edition, Target::VERSION, $version->url, $is_hidden, $titled ? self::title( $version, $page ) : null );
				continue;
			}

			$similar  ??= self::by_edition( $page->equivalents() );
			$equivalent = $similar[ $edition->id ] ?? null;
			$filtered   = null === $equivalent || ! $equivalent->viewable ? self::filtered( $edition, $page ) : null;

			if ( null !== $equivalent && $equivalent->viewable ) {
				$targets[] = new Target( $edition, Target::EQUIVALENT, $equivalent->url, $is_hidden, $titled ? self::title( $equivalent, $page ) : null );
			} elseif ( null !== $filtered ) {
				$targets[] = new Target( $edition, Target::EQUIVALENT, $filtered, $is_hidden );
			} elseif ( 'home' === $missing && $page->shared && null !== $page->address ) {
				$targets[] = new Target( $edition, Target::EQUIVALENT, BaseLinks::same_address_in( $page->address, $edition ), $is_hidden );
			} elseif ( 'home' === $missing ) {
				$targets[] = new Target( $edition, Target::HOME, $urls->home( $edition ), $is_hidden );
			} elseif ( 'disabled' === $missing ) {
				$targets[] = new Target( $edition, Target::DISABLED, null, $is_hidden );
			}
		}//end foreach

		return $targets;
	}

	/**
	 * The address the filter `sitechorus_switcher_target` gives for an
	 * edition where the page has neither a version nor an equivalent,
	 * before the switcher's `missing` option: only an address of the site
	 * is taken, anything else is ignored.
	 *
	 * @param Edition        $edition The entry's edition.
	 * @param PageAlternates $page    The page's answers.
	 * @return string|null
	 */
	private static function filtered( Edition $edition, PageAlternates $page ): ?string {
		if ( ! has_filter( 'sitechorus_switcher_target' ) ) {
			return null;
		}

		$queried = get_queried_object();
		$object  = $queried instanceof \WP_Post || $queried instanceof WP_Term ? $queried : null;

		/**
		 * Filters where a switcher entry leads for a language where the page
		 * has neither a version nor an equivalent, before the switcher's
		 * `missing` option. Return an address of the site, or null.
		 *
		 * @param string|null           $url             Address, null for none.
		 * @param \WP_Post|WP_Term|null $object          The page's post or term, null for other pages.
		 * @param string                $target_edition  The entry's language ID.
		 * @param string                $current_edition The page's language ID.
		 */
		$url = apply_filters( 'sitechorus_switcher_target', null, $object, $edition->id, $page->edition->id );

		return is_string( $url ) && '' !== $url && null !== EditionUrls::current()->split_at_home( $url ) ? $url : null;
	}

	/**
	 * The page's own edition among targets.
	 *
	 * @param Target[] $targets Targets.
	 * @phpstan-param list<Target> $targets
	 * @return Target|null
	 */
	public static function current_of( array $targets ): ?Target {
		foreach ( $targets as $target ) {
			if ( $target->is_current() ) {
				return $target;
			}
		}

		return null;
	}

	/**
	 * The title of the version an entry links to: its post's title or its
	 * term's name; for a home that lists posts, the site title in that
	 * edition. Null (the language's name) for every other version.
	 *
	 * @param Alternate      $version The version.
	 * @param PageAlternates $page    The page's answers.
	 * @return string|null
	 */
	private static function title( Alternate $version, PageAlternates $page ): ?string {
		if ( null !== $version->object_ref ) {
			return self::object_title( $version->object_ref );
		}

		$is_home = in_array( $page->type, array( RequestType::FRONT_PAGE, RequestType::POSTS_PAGE ), true )
			&& EditionUrls::current()->home( $version->edition ) === $version->url;

		return $is_home ? self::site_title( $version->edition ) : null;
	}

	/**
	 * A post's title or a term's name, null when it is empty or gone.
	 *
	 * @param ObjectRef $ref Post or term.
	 * @return string|null
	 */
	private static function object_title( ObjectRef $ref ): ?string {
		if ( $ref->is_post() ) {
			$title = get_post( $ref->id ) instanceof \WP_Post ? get_the_title( $ref->id ) : '';
		} else {
			$term  = get_term( $ref->id );
			$title = $term instanceof WP_Term ? $term->name : '';
		}

		$title = trim( wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );

		return '' === $title ? null : $title;
	}

	/**
	 * The site title as an edition shows it: its site text, else the site title.
	 *
	 * @param Edition $edition Edition.
	 * @return string|null
	 */
	private static function site_title( Edition $edition ): ?string {
		$text  = EditionUrls::current()->document()->is_main( $edition->id ) ? null : SiteTexts::stored()->text( $edition->id, 'blogname' );
		$title = $text ?? SiteTextFilters::stored( 'blogname' );
		$title = is_string( $title ) ? trim( wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) : '';

		return '' === $title ? null : $title;
	}

	/**
	 * Alternates by edition ID.
	 *
	 * @param Alternate[] $alternates Alternates.
	 * @phpstan-param list<Alternate> $alternates
	 * @return array<string,Alternate>
	 */
	private static function by_edition( array $alternates ): array {
		$found = array();

		foreach ( $alternates as $alternate ) {
			$found[ $alternate->edition->id ] = $alternate;
		}

		return $found;
	}

	/**
	 * Whether an edition is the main one.
	 *
	 * @param Edition $edition Edition.
	 * @return bool
	 */
	public static function is_main( Edition $edition ): bool {
		return EditionUrls::current()->document()->is_main( $edition->id );
	}
}
