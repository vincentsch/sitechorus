<?php
/**
 * One object's languages as rows, for WordPress's own screens.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\TranslationsScreen;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;

/**
 * The rows of the classic editor box, the term screens and the admin bar
 * node, with the same chips and words as the block editor panel (`ux.md`
 * 5.8): one row per other language with its chip (Missing, Draft, Up to
 * date, Outdated with its parts, Needs a decision, Translating, Not checked
 * yet, in a language that shows market pages Market page and Not in this
 * market, and "Only in German (Austria)" for a post kept only there) and,
 * next to it, the role of an adapted version. Read from `GET
 * /content/{kind}/{id}`'s service, so the policy rules for reading content
 * apply.
 *
 * @phpstan-type Row array{edition:Edition,id:?int,chip:string,tone:string,label:string,role:string}
 */
final class TranslationRows {

	/**
	 * Create the rows.
	 *
	 * @param array<string,mixed> $item     The object as `GET /content/{kind}/{id}` describes it.
	 * @param Edition             $edition  The object's language.
	 * @param int                 $original The group's original (the object itself when it is not linked).
	 * @param array               $rows     One row per other language, in display order.
	 * @phpstan-param list<Row> $rows
	 * @param bool                $can_translate Whether the person may translate, so the rows get actions.
	 */
	public function __construct(
		public readonly array $item,
		public readonly Edition $edition,
		public readonly int $original,
		public readonly array $rows,
		public readonly bool $can_translate
	) {
	}

	/**
	 * The rows of an object for the current person. People without
	 * SiteChorus rights see the chips without actions, never titles of
	 * other objects. Null when the object is not translatable or unknown.
	 *
	 * @param ObjectRef            $ref      Post or term.
	 * @param EditionRegistry|null $registry Editions.
	 * @return self|null
	 */
	public static function for_current_user( ObjectRef $ref, ?EditionRegistry $registry = null ): ?self {
		$registry = $registry ?? new EditionRegistry();
		$can      = current_user_can( Capabilities::TRANSLATE );

		try {
			$item = ( new ContentCatalog( $registry ) )->get( $can ? Actor::current() : Actor::system(), $ref );
		} catch ( ServiceError $error ) {
			unset( $error );
			return null;
		}

		return self::from_item( $item, $registry, $can );
	}

	/**
	 * Rows from an object as the API describes it.
	 *
	 * @param array<string,mixed> $item          The object.
	 * @param EditionRegistry     $registry      Editions.
	 * @param bool                $can_translate Whether the rows get actions.
	 * @return self|null
	 */
	public static function from_item( array $item, EditionRegistry $registry, bool $can_translate ): ?self {
		$edition = $registry->find( (string) $item['edition'] );

		if ( null === $edition ) {
			return null;
		}

		$members  = (array) $item['members'];
		$original = (int) $item['id'];

		foreach ( $members as $member ) {
			$member = (array) $member;

			if ( 'original' === ( $member['role'] ?? null ) && is_int( $member['id'] ?? null ) ) {
				$original = $member['id'];
			}
		}

		$rows = array();

		foreach ( $registry->all() as $other ) {
			if ( $other->id === $edition->id ) {
				continue;
			}

			$member = (array) ( $members[ $other->id ] ?? array() );
			$chip   = self::chip_of( $member );

			$rows[] = array(
				'edition' => $other,
				'id'      => is_int( $member['id'] ?? null ) ? $member['id'] : null,
				'chip'    => $chip,
				'tone'    => self::tone( $chip ),
				'label'   => self::label( $chip, $member, $edition->name ),
				'role'    => self::role_name( $member ),
			);
		}

		return new self( $item, $edition, $original, $rows, $can_translate );
	}

	/**
	 * Which chip a member shows: `original` for the group's original, a
	 * running run first, then a decision, then its status; a page or term a
	 * market language does not show is `not_in_market`
	 * (`TranslationsScreen::CHIP_NOT_IN_MARKET`), one it shows there keeps
	 * its status `market_page`, and a post kept only in its own language is
	 * `market_only` (`TranslationsScreen::CHIP_ONLY_IN`).
	 *
	 * @param array<string,mixed> $member Member entry.
	 * @return string
	 */
	public static function chip_of( array $member ): string {
		if ( 'original' === ( $member['role'] ?? null ) ) {
			return 'original';
		}

		if ( true === ( $member['translating'] ?? false ) ) {
			return 'translating';
		}

		if ( (int) ( $member['conflicts'] ?? 0 ) > 0 ) {
			return 'decision';
		}

		if ( TranslationState::STATUS_LEFT_UNTRANSLATED === ( $member['status'] ?? null ) ) {
			return match ( $member['left_untranslated_by'] ?? null ) {
				MarketPages::BY_MARKET           => TranslationsScreen::CHIP_NOT_IN_MARKET,
				LeftUntranslated::BY_MARKET_ONLY => TranslationsScreen::CHIP_ONLY_IN,
				default                          => TranslationState::STATUS_LEFT_UNTRANSLATED,
			};
		}

		return is_string( $member['status'] ?? null ) ? $member['status'] : 'missing';
	}

	/**
	 * The role that stands next to a version's chip: "Adapted version", or
	 * nothing for any other.
	 *
	 * @param array<string,mixed> $member Member entry.
	 * @return string
	 */
	public static function role_name( array $member ): string {
		return GroupMeta::ROLE_ADAPTATION === ( $member['role'] ?? null ) ? Labels::role( GroupMeta::ROLE_ADAPTATION ) : '';
	}

	/**
	 * The tone of a chip.
	 *
	 * @param string $chip Chip.
	 * @return string
	 */
	public static function tone( string $chip ): string {
		return match ( $chip ) {
			'translating' => 'info',
			'original'    => 'idle',
			default       => TranslationsScreen::chip_tone( $chip ),
		};
	}

	/**
	 * The words of a chip: "Outdated · 3 parts" when the parts are known.
	 *
	 * @param string              $chip     Chip.
	 * @param array<string,mixed> $member   Member entry.
	 * @param string              $original Name of the original's language, for an item left in it on purpose ("Left in English on purpose") or kept only there ("Only in German (Austria)").
	 * @return string
	 */
	public static function label( string $chip, array $member = array(), string $original = '' ): string {
		$parts = $member['changed_parts'] ?? null;

		return match ( true ) {
			'translating' === $chip => __( 'Translating', 'sitechorus' ),
			TranslationState::STATUS_LEFT_UNTRANSLATED === $chip && '' !== $original => Labels::left_in( $original ),
			TranslationsScreen::CHIP_ONLY_IN === $chip && '' !== $original => Labels::only_in( $original ),
			'original' === $chip => __( 'Original', 'sitechorus' ),
			'outdated' === $chip && is_int( $parts ) && $parts > 0 => sprintf(
				/* translators: %s: Number of parts. */
				_n( 'Outdated · %s part', 'Outdated · %s parts', $parts, 'sitechorus' ),
				number_format_i18n( $parts )
			),
			default => TranslationsScreen::chip_label( $chip ),
		};
	}

	/**
	 * The language line's words: "German · main language", "German ·
	 * original" or just "German" for an object that is not linked.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @return string
	 */
	public function language_line( EditionRegistry $registry ): string {
		if ( 'original' !== ( $this->item['role'] ?? null ) ) {
			return $this->edition->name;
		}

		return $registry->document()->is_main( $this->edition->id )
			/* translators: %s: Language name. */
			? sprintf( __( '%s · main language', 'sitechorus' ), $this->edition->name )
			/* translators: %s: Language name. */
			: sprintf( __( '%s · original', 'sitechorus' ), $this->edition->name );
	}

	/**
	 * Whether the object is linked to translations.
	 *
	 * @return bool
	 */
	public function linked(): bool {
		return null !== ( $this->item['group'] ?? null );
	}

	/**
	 * Whether the object is a translation of another one.
	 *
	 * @return bool
	 */
	public function is_translation(): bool {
		return $this->linked() && 'original' !== ( $this->item['role'] ?? null );
	}

	/**
	 * The change of role the object offers on a site with a market
	 * (`Content\PostRoles::offered()`), or null for none: a term, or an
	 * original with versions.
	 *
	 * @return array{role:?string}|null
	 */
	public function role_change(): ?array {
		$role = $this->item['role'] ?? null;

		return ObjectRef::POST === ( $this->item['kind'] ?? null ) ? PostRoles::offered( is_string( $role ) ? $role : null, $this->linked() ) : null;
	}

	/**
	 * The languages an equivalent counts in, each with its row: those where
	 * the object has neither a version nor a market page, because the
	 * language switcher leads to these first.
	 *
	 * @return list<Row>
	 */
	public function without_page(): array {
		return array_values( array_filter( $this->rows, static fn ( array $row ): bool => in_array( $row['chip'], array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, TranslationsScreen::CHIP_NOT_IN_MARKET, TranslationsScreen::CHIP_ONLY_IN ), true ) ) );
	}

	/**
	 * The object's own chip as a translation, with the parts and the role
	 * of an adapted version.
	 *
	 * @return array{chip:string,tone:string,label:string,role:string}
	 */
	public function own_chip(): array {
		$own  = (array) ( ( (array) $this->item['members'] )[ $this->edition->id ] ?? array() );
		$chip = self::chip_of( $own );

		return array(
			'chip'  => $chip,
			'tone'  => self::tone( $chip ),
			'label' => self::label( $chip, $own ),
			'role'  => self::role_name( $own ),
		);
	}

	/**
	 * The languages without a version.
	 *
	 * @return list<Edition>
	 */
	public function missing(): array {
		$missing = array();

		foreach ( $this->rows as $row ) {
			if ( 'missing' === $row['chip'] ) {
				$missing[] = $row['edition'];
			}
		}

		return $missing;
	}

	/**
	 * The published page of a member, when there is one.
	 *
	 * @param string $edition Language ID.
	 * @return string
	 */
	public function view_url( string $edition ): string {
		$member = (array) ( ( (array) $this->item['members'] )[ $edition ] ?? array() );

		return is_string( $member['view'] ?? null ) ? $member['view'] : '';
	}

	/**
	 * The public address of one version of the object, by its post ID, such
	 * as the original's, or empty while that version is not public.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	public function view_of( int $id ): string {
		foreach ( (array) $this->item['members'] as $member ) {
			$member = (array) $member;

			if ( ( $member['id'] ?? null ) === $id && is_string( $member['view'] ?? null ) ) {
				return $member['view'];
			}
		}

		return '';
	}

	/**
	 * The market address of a page or archive a language shows as a market
	 * page, such as `/at/kaffeemuehlen-ratgeber/`, or empty.
	 *
	 * @param string $edition Language ID.
	 * @return string
	 */
	public function market_url( string $edition ): string {
		$member = (array) ( ( (array) $this->item['members'] )[ $edition ] ?? array() );

		return TranslationState::STATUS_MARKET_PAGE === ( $member['status'] ?? null ) && is_string( $member['url'] ?? null ) ? $member['url'] : '';
	}

	/**
	 * Why the object is not in a market, for the line next to its chip, or
	 * empty. People without SiteChorus rights are not told which page or
	 * term has the address.
	 *
	 * @param Edition $edition Language.
	 * @return string
	 */
	public function market_reason( Edition $edition ): string {
		return NotInMarket::line( $this->reason_entry( $edition->id ), (string) ( $this->item['kind'] ?? '' ), (string) ( $this->item['type'] ?? '' ), $edition );
	}

	/**
	 * The link that settles why the object is not in a market, or null.
	 *
	 * @param Edition $edition Language.
	 * @return array{url:string,label:string}|null
	 */
	public function market_step( Edition $edition ): ?array {
		return NotInMarket::step( $this->reason_entry( $edition->id ) );
	}

	/**
	 * Why the object is not in a market, one of `MarketReasons::ALL`, or
	 * null.
	 *
	 * @param string $edition Language ID.
	 * @return string|null
	 */
	public function why_not_in( string $edition ): ?string {
		$reason = $this->reason_entry( $edition )['market_reason'];

		return is_string( $reason ) ? $reason : null;
	}

	/**
	 * A member's reason, as far as the person may know it.
	 *
	 * @param string $edition Language ID.
	 * @return array{market_reason:mixed,taken_by:mixed}
	 */
	private function reason_entry( string $edition ): array {
		$member = (array) ( ( (array) $this->item['members'] )[ $edition ] ?? array() );

		return array(
			'market_reason' => $member['market_reason'] ?? null,
			'taken_by'      => $this->can_translate ? ( $member['taken_by'] ?? null ) : null,
		);
	}

	/**
	 * A short label for a language in a list: its uppercase ID ("EN",
	 * "DE-AT").
	 *
	 * @param Edition $edition Language.
	 * @return string
	 */
	public static function short_name( Edition $edition ): string {
		return strtoupper( $edition->id );
	}

	/**
	 * Which source wrote a member's translation, for sentences.
	 *
	 * @param string $edition Language ID.
	 * @return string
	 */
	public function source_of( string $edition ): string {
		$member = (array) ( ( (array) $this->item['members'] )[ $edition ] ?? array() );

		return is_string( $member['source'] ?? null ) ? Labels::source( $member['source'] ) : '';
	}
}
