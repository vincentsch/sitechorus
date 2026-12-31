<?php
/**
 * The "Languages" column of WordPress's post and term lists.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateRequest;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\IndexTable;
use SiteChorus\Storage\RecordsTable;
use WP_Post;
use WP_Term;

/**
 * One mini chip per other language in every translatable post type's and
 * taxonomy's list (`ux.md` 5.10): "EN ✓" up to date, "EN ↻" outdated, "EN
 * ·" missing, "EN ◌" draft, "EN !" needs a decision, "EN –" not checked
 * yet; on a translation's row the original is "EN ◆", outlined, so it never
 * reads as missing; terms show Missing or Linked. In a language that shows
 * market pages, a page or archive shown there is "DE-AT ◇" (Market page) and
 * links to its market address, and one it does not show is "DE-AT ×" (Not in
 * this market) and says why; neither reads as missing. A post kept only in
 * its own language
 * is "EN ·", dashed, in every other one, with the words "Only in German
 * (Austria)", and an adapted version's chip says so in its words
 * ("German (Austria): Adapted version, Outdated"). The column stays
 * visible under 782 px, where WordPress hides the other columns. Each chip
 * has a title and screen-reader text and links where the Translations
 * screen's chips link. A translation's own row starts with "English
 * version", an adapted version's with "German (Austria), adapted version".
 * A translation in the trash shows as missing, as on the Translations
 * screen; an adapted version in the trash keeps its chip, because it keeps
 * its language until a person restores or deletes it.
 *
 * The column is filled from the index and the records' cached states in
 * one query for the page's rows, read when the first cell is printed. On a
 * site with a language that shows market pages, the groups of the rows'
 * originals are read in one more batch (`Content\Counterparts`), what their
 * archives list in another, and the pages that have the address of one of
 * them in a last one (`Markets\MarketReasons`), so the market chips ask
 * nothing more per row.
 *
 * @phpstan-type State array{of:int,id:int,edition:string,group:string,role:string,published:bool,trashed:bool,baseline:bool,needs_update:bool,conflicts:int}
 */
final class ListColumns {

	/**
	 * Column key.
	 */
	public const COLUMN = 'sitechorus_languages';

	/**
	 * The markup a cell holds, for `wp_kses()` where it is printed.
	 */
	public const ALLOWED_HTML = array(
		'div'  => array(
			'class'                    => true,
			'data-sitechorus-language' => true,
			'data-sitechorus-linked'   => true,
		),
		'span' => array(
			'class'       => true,
			'title'       => true,
			'aria-hidden' => true,
		),
		'a'    => array(
			'class'                     => true,
			'href'                      => true,
			'title'                     => true,
			'data-sitechorus-translate' => true,
			'aria-haspopup'             => true,
		),
	);

	/**
	 * States of the page's rows, by kind and object ID.
	 *
	 * @var array<string,array<int,list<State>>>
	 */
	private static array $states = array();

	/**
	 * Originals of the page's rows, by kind, on a site with a language that
	 * shows market pages.
	 *
	 * @var array<string,array<int,int>>
	 */
	private static array $originals = array();

	/**
	 * Why the rows' originals are not in the markets, by kind and
	 * `<original>:<language>`, read when the first chip asks.
	 *
	 * @var array<string,array<string,array{market_reason:string|null,taken_by:array{kind:string,id:int,edition:string,title:string}|null}>>
	 */
	private static array $reasons = array();

	/**
	 * Editions, read once per request.
	 *
	 * @var EditionRegistry|null
	 */
	private static ?EditionRegistry $registry = null;

	/**
	 * Forget what was read, as a new request would.
	 */
	public static function forget(): void {
		self::$states    = array();
		self::$originals = array();
		self::$reasons   = array();
		self::$registry  = null;
	}

	/**
	 * The column after the title (or the name for terms).
	 *
	 * @param array<string,string> $columns Columns.
	 * @param string               $after   Key of the column it follows.
	 * @return array<string,string>
	 */
	public static function add_column( array $columns, string $after ): array {
		$added = array();

		foreach ( $columns as $key => $label ) {
			$added[ $key ] = $label;

			if ( $key === $after ) {
				$added[ self::COLUMN ] = __( 'Languages', 'sitechorus' );
			}
		}

		if ( ! isset( $added[ self::COLUMN ] ) ) {
			$added[ self::COLUMN ] = __( 'Languages', 'sitechorus' );
		}

		return $added;
	}

	/**
	 * Read the states of a page of rows in one query.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int[]  $ids  Object IDs.
	 * @phpstan-param list<int> $ids
	 */
	public static function prime( string $kind, array $ids ): void {
		$missing = array_values( array_filter( $ids, static fn ( int $id ): bool => ! isset( self::$states[ $kind ][ $id ] ) ) );

		if ( array() === $missing ) {
			return;
		}

		foreach ( $missing as $id ) {
			self::$states[ $kind ][ $id ] = array();
		}

		foreach ( ( new IndexTable() )->list_states( $kind, $missing, ( new RecordsTable() )->name() ) as $state ) {
			self::$states[ $kind ][ $state['of'] ][] = $state;
		}

		if ( array() !== MarketPages::markets( self::registry()->document() ) ) {
			self::prime_markets( $kind, $missing );
		}
	}

	/**
	 * Read the rows' originals and their groups in one batch each, for the
	 * market rules (`Markets\MarketPages::standing()`,
	 * `Markets\MarketTerms::standing()`), which read the groups from
	 * `Counterparts`.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int[]  $ids  Object IDs of the rows.
	 * @phpstan-param list<int> $ids
	 */
	private static function prime_markets( string $kind, array $ids ): void {
		$refs = array();

		foreach ( $ids as $id ) {
			$original = $id;

			foreach ( self::$states[ $kind ][ $id ] ?? array() as $state ) {
				if ( 'original' === $state['role'] ) {
					$original = $state['id'];
				}
			}

			$refs[ $original ] = new ObjectRef( $kind, $original );

			self::$originals[ $kind ][ $original ] = $original;
		}

		( new Counterparts() )->of( array_values( $refs ) );

		// A list in one language does not hold the originals of its rows.
		if ( ObjectRef::TERM === $kind ) {
			_prime_term_caches( array_keys( $refs ) );
			MarketTerms::note_ids( array_keys( $refs ) );
		} else {
			_prime_post_caches( array_keys( $refs ), false );
		}

		unset( self::$reasons[ $kind ] );
	}

	/**
	 * Why a row is not in a market, for the chip's title. The first question
	 * answers every row read so far.
	 *
	 * @param string  $kind     `post` or `term`.
	 * @param string  $type     Post type or taxonomy.
	 * @param int     $original The group's original, or the unlinked object.
	 * @param Edition $market   Market language.
	 * @return string
	 */
	private static function reason( string $kind, string $type, int $original, Edition $market ): string {
		if ( ! isset( self::$reasons[ $kind ] ) ) {
			$document = self::registry()->document();
			$pairs    = array();

			foreach ( self::$originals[ $kind ] ?? array() as $id ) {
				foreach ( MarketPages::markets( $document ) as $other ) {
					$pairs[ $id . ':' . $other->id ] = array( new ObjectRef( $kind, $id ), $other );
				}
			}

			self::$reasons[ $kind ] = MarketReasons::of( Actor::current(), $pairs, $document );
		}

		return NotInMarket::line( self::$reasons[ $kind ][ $original . ':' . $market->id ] ?? MarketReasons::NONE, $kind, $type, $market );
	}

	/**
	 * The members of one row's group, as read by `prime()`.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Object ID.
	 * @return list<State>
	 */
	public static function states( string $kind, int $id ): array {
		self::prime( $kind, array( $id ) );

		return self::$states[ $kind ][ $id ] ?? array();
	}

	/**
	 * The cell of one row.
	 *
	 * @param string $kind  `post` or `term`.
	 * @param int    $id    Object ID.
	 * @param string $title The row's title, for screen readers.
	 * @return string HTML.
	 */
	public static function cell( string $kind, int $id, string $title ): string {
		$registry = self::registry();
		$states   = self::states( $kind, $id );
		$own      = null;
		$by       = array();

		foreach ( $states as $state ) {
			if ( $state['id'] === $id ) {
				$own = $state;
			} elseif ( self::is_trashed_version( $state ) ) {
				continue;
			}

			$by[ $state['edition'] ] = $state;
		}

		// Not assigned yet: it counts as the main edition.
		$edition  = null === $own ? $registry->main() : ( $registry->find( $own['edition'] ) ?? $registry->main() );
		$original = $id;

		foreach ( $states as $state ) {
			if ( 'original' === $state['role'] ) {
				$original = $state['id'];
			}
		}

		$linked = null !== $own && '' !== $own['group'] && count( $states ) > 1;
		$html   = '<div class="sitechorus-admin sc-langs" data-sitechorus-language="' . esc_attr( $edition->id ) . '" data-sitechorus-linked="' . ( $linked ? '1' : '0' ) . '">';

		if ( $linked && 'original' !== $own['role'] ) {
			$version = GroupMeta::ROLE_ADAPTATION === $own['role']
				/* translators: %s: Language name, such as "German (Austria)". */
				? sprintf( __( '%s, adapted version', 'sitechorus' ), $edition->name )
				/* translators: %s: Language name. */
				: sprintf( __( '%s version', 'sitechorus' ), $edition->name );
			$html .= '<span class="sc-muted sc-small">' . esc_html( $version ) . '</span> ';
		}

		$can = current_user_can( Capabilities::TRANSLATE );

		// What the original keeps in its own language on purpose: its marks (from the list's meta cache) and its kept type.
		$ref    = new ObjectRef( $kind, $original );
		$marked = LeftUntranslated::editions( $ref );
		$term   = ObjectRef::TERM === $kind ? get_term( $original ) : null;
		$type   = $term instanceof WP_Term ? $term->taxonomy : (string) get_post_type( $original );

		foreach ( $registry->all() as $other ) {
			if ( $other->id === $edition->id ) {
				continue;
			}

			$state = $by[ $other->id ] ?? null;
			$why   = null === $state ? LeftUntranslated::by( $ref, $type, $other->id, null, $marked ) : null;
			$chip  = match ( true ) {
				null !== $state => self::chip_of( $kind, $state ),
				MarketPages::BY_MARKET === $why => TranslationsScreen::CHIP_NOT_IN_MARKET,
				LeftUntranslated::BY_MARKET_ONLY === $why => TranslationsScreen::CHIP_ONLY_IN,
				null !== $why => TranslationState::STATUS_LEFT_UNTRANSLATED,
				default => self::market_chip( $kind, $original, $other ),
			};
			$url   = TranslationState::STATUS_MARKET_PAGE === $chip ? self::market_url( $kind, $original, $other ) : null;
			$line  = TranslationsScreen::CHIP_NOT_IN_MARKET === $chip ? self::reason( $kind, $type, $original, $other ) : '';
			$html .= self::chip( $kind, $original, $other, $state, $title, $can, $chip, $url, $edition->name, $line ) . ' ';
		}

		return rtrim( $html ) . '</div>';
	}

	/**
	 * Whether a language shows a post as a market page: it has no version
	 * there, is not left out of that market, and a language of the same
	 * base language has a published version to show, whatever the post's
	 * own "Leave untranslated" marks (visitors see it). Reads only the
	 * editions document on a language without market pages.
	 *
	 * @param int     $original The group's original, or the unlinked post.
	 * @param Edition $edition  Language.
	 * @return bool
	 */
	public static function shows_as_market_page( int $original, Edition $edition ): bool {
		if ( ! MarketPages::uses_market_pages( $edition, self::registry()->document() ) ) {
			return false;
		}

		return TranslationState::STATUS_MARKET_PAGE === self::market_chip( ObjectRef::POST, $original, $edition );
	}

	/**
	 * The chip of a post or term without a version in a language:
	 * `market_page` when the language shows it, or its archive, as a market
	 * page, else `missing`.
	 *
	 * @param string  $kind     `post` or `term`.
	 * @param int     $original The group's original, or the unlinked object.
	 * @param Edition $edition  The chip's language.
	 * @return string
	 */
	private static function market_chip( string $kind, int $original, Edition $edition ): string {
		$document = self::registry()->document();

		if ( ! MarketPages::uses_market_pages( $edition, $document ) ) {
			return 'missing';
		}

		$object   = ObjectRef::POST === $kind ? get_post( $original ) : get_term( $original );
		$standing = match ( true ) {
			$object instanceof WP_Post => ( new MarketPages() )->standing( $object, $edition, $document ),
			$object instanceof WP_Term => ( new MarketTerms() )->standing( $object, $edition, $document ),
			default                    => null,
		};

		return TranslationState::STATUS_MARKET_PAGE === $standing ? TranslationState::STATUS_MARKET_PAGE : 'missing';
	}

	/**
	 * The market address of a page or archive shown as a market page, as
	 * `GET /content` names it (`url`).
	 *
	 * @param string  $kind     `post` or `term`.
	 * @param int     $original The group's original, or the unlinked object.
	 * @param Edition $market   Market language.
	 * @return string
	 */
	private static function market_url( string $kind, int $original, Edition $market ): string {
		$object = ObjectRef::POST === $kind ? get_post( $original ) : get_term( $original );

		return (string) match ( true ) {
			$object instanceof WP_Post => ( new MarketPages() )->market_address( $object, $market ),
			$object instanceof WP_Term => ( new MarketTerms() )->market_address( $object, $market ),
			default                    => null,
		};
	}

	/**
	 * Whether a member is a translation in the trash, which is no version
	 * of its original (`Content\TrashedVersions`). An adapted version in
	 * the trash is one: it keeps its language.
	 *
	 * @param array $state Member.
	 * @phpstan-param State $state
	 * @return bool
	 */
	public static function is_trashed_version( array $state ): bool {
		return $state['trashed'] && ! in_array( $state['role'], array( GroupMeta::ROLE_ORIGINAL, GroupMeta::ROLE_ADAPTATION, GroupMeta::ROLE_MARKET_ONLY ), true );
	}

	/**
	 * Which chip a member shows.
	 *
	 * @param string     $kind  `post` or `term`.
	 * @param array|null $state Member, null when missing.
	 * @phpstan-param State|null $state
	 * @return string `missing`, `original`, `linked`, `draft`, `decision`, `unknown_baseline`, `outdated` or `up_to_date` (the cell turns `missing` into `left_untranslated` for an original left in its own language there, and into `market_only` for a post kept only in its own language).
	 */
	public static function chip_of( string $kind, ?array $state ): string {
		if ( null === $state ) {
			return 'missing';
		}

		if ( 'original' === $state['role'] ) {
			return 'original';
		}

		if ( ObjectRef::TERM === $kind ) {
			return 'linked';
		}

		if ( ! $state['published'] ) {
			return 'draft';
		}

		if ( ! $state['baseline'] ) {
			return 'unknown_baseline';
		}

		if ( $state['conflicts'] > 0 ) {
			return 'decision';
		}

		return $state['needs_update'] ? 'outdated' : 'up_to_date';
	}

	/**
	 * One mini chip.
	 *
	 * @param string      $kind     `post` or `term`.
	 * @param int         $original The group's original, or the row itself.
	 * @param Edition     $edition  The chip's language.
	 * @param array|null  $state    Member in that language.
	 * @phpstan-param State|null $state
	 * @param string      $title    Row title, for screen readers.
	 * @param bool        $can      Whether the person may translate, so the chip links.
	 * @param string      $chip     Which chip (`chip_of()`, or `left_untranslated`, `market_only`, `not_in_market` or `market_page` without a member).
	 * @param string|null $url      Where it links instead of where its kind of chip links, such as a market page's market address.
	 * @param string      $own      Name of the row's own language, for a post kept only in it.
	 * @param string      $reason   Why it is not in this market, a sentence.
	 * @return string HTML.
	 */
	private static function chip( string $kind, int $original, Edition $edition, ?array $state, string $title, bool $can, string $chip, ?string $url, string $own, string $reason ): string {
		$role  = null === $state ? '' : TranslationRows::role_name( $state );
		$words = '' === $role
			/* translators: 1: Language name, 2: Status, such as "Outdated". */
			? sprintf( __( '%1$s: %2$s', 'sitechorus' ), $edition->name, self::words( $chip, $own ) )
			/* translators: 1: Language name, 2: Role, such as "Adapted version", 3: Status, such as "Outdated". */
			: sprintf( __( '%1$s: %2$s, %3$s', 'sitechorus' ), $edition->name, $role, self::words( $chip, $own ) );
		$after = '' === $reason ? '' : '. ' . $reason;
		$text  = '<span aria-hidden="true">' . esc_html( TranslationRows::short_name( $edition ) . self::symbol( $chip ) ) . '</span><span class="screen-reader-text">' . esc_html( $words . ( '' === $title ? '' : ', ' . $title ) . $after ) . '</span>';
		$words = $words . $after;
		$class = 'sc-mini sc-mini--' . self::tone( $chip );
		$url   = $can ? ( $url ?? self::url( $kind, $original, $edition, $state, $chip ) ) : '';

		if ( '' === $url ) {
			return '<span class="' . esc_attr( $class ) . '" title="' . esc_attr( $words ) . '">' . $text . '</span>';
		}

		$dialog = '';
		if ( in_array( $chip, array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationsScreen::CHIP_NOT_IN_MARKET, TranslationsScreen::CHIP_ONLY_IN ), true ) && ObjectRef::POST === $kind ) {
			$request = TranslateRequest::objects( array( ObjectRef::post( $original ) ), array( $edition->id ), 'posts' );
			$dialog  = ' data-sitechorus-translate="' . esc_attr( (string) wp_json_encode( $request->dialog_data( $title ) ) ) . '" aria-haspopup="dialog"';
		}

		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" title="' . esc_attr( $words ) . '"' . $dialog . '>' . $text . '</a>';
	}

	/**
	 * Where a chip leads, as on the Translations screen: Missing to the
	 * Translate dialog, Outdated to What changed, Draft to the draft, the
	 * others to side by side; terms to the term.
	 *
	 * @param string     $kind     `post` or `term`.
	 * @param int        $original The group's original.
	 * @param Edition    $edition  Language.
	 * @param array|null $state    Member.
	 * @phpstan-param State|null $state
	 * @param string     $chip     Chip.
	 * @return string
	 */
	private static function url( string $kind, int $original, Edition $edition, ?array $state, string $chip ): string {
		if ( ObjectRef::TERM === $kind ) {
			// A missing term is added on the original's screen.
			return admin_url( 'term.php?tag_ID=' . ( null === $state ? $original : $state['id'] ) );
		}

		$args = ClassicBox::compare_args( $original, $edition->id );

		return match ( $chip ) {
			'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationsScreen::CHIP_NOT_IN_MARKET, TranslationsScreen::CHIP_ONLY_IN => TranslateRequest::objects( array( ObjectRef::post( $original ) ), array( $edition->id ), 'posts' )->url(),
			TranslationState::STATUS_MARKET_PAGE => '',
			'original' => null === $state ? '' : (string) get_edit_post_link( $state['id'], 'raw' ),
			'outdated' => Screens::url( Screens::CHANGES, $args ),
			'draft'    => null === $state ? '' : (string) get_edit_post_link( $state['id'], 'raw' ),
			default    => Screens::url( Screens::COMPARE, $args ),
		};
	}

	/**
	 * A chip's symbol.
	 *
	 * @param string $chip Chip.
	 * @return string
	 */
	private static function symbol( string $chip ): string {
		return match ( $chip ) {
			'up_to_date', 'linked' => ' ✓',
			'outdated'             => ' ↻',
			'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationsScreen::CHIP_ONLY_IN => ' ·',
			'draft'                => ' ◌',
			'decision'             => ' !',
			'unknown_baseline'     => ' –',
			'original'             => ' ◆',
			TranslationState::STATUS_MARKET_PAGE => ' ◇',
			TranslationsScreen::CHIP_NOT_IN_MARKET => ' ×',
			default                => '',
		};
	}

	/**
	 * A chip's words, for its title and screen readers.
	 *
	 * @param string $chip Chip.
	 * @param string $own  Name of the row's own language, for a post kept only in it.
	 * @return string
	 */
	private static function words( string $chip, string $own ): string {
		return match ( $chip ) {
			'original' => __( 'Original', 'sitechorus' ),
			'linked'   => __( 'Linked', 'sitechorus' ),
			TranslationsScreen::CHIP_ONLY_IN => Labels::only_in( $own ),
			default    => TranslationRows::label( $chip ),
		};
	}

	/**
	 * A chip's tone.
	 *
	 * @param string $chip Chip.
	 * @return string
	 */
	private static function tone( string $chip ): string {
		return match ( $chip ) {
			'linked'   => 'ok',
			'original' => 'original',
			default    => TranslationRows::tone( $chip ),
		};
	}

	/**
	 * Editions, read once per request.
	 *
	 * @return EditionRegistry
	 */
	private static function registry(): EditionRegistry {
		self::$registry ??= new EditionRegistry();

		return self::$registry;
	}
}
