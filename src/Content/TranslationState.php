<?php
/**
 * Translation state of posts and terms.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Sync\Record;
use WP_Post;
use WP_Term;

/**
 * An object's edition, group and the status of each other edition.
 *
 * The status of a post translation is the first that applies: `draft`
 * (not published), `unknown_baseline` (no baseline, such as a translation
 * linked by hand), `outdated` (work is outstanding), `up_to_date`. Tracked
 * translations read the values cached in their record. A term translation
 * is `up_to_date` once it exists: terms have no versions to compare and no
 * draft state, so a person never checks one. An edition without a member
 * is `missing`,
 * or `left_untranslated` when the original or its type is left
 * untranslated there on purpose (`LeftUntranslated`), or, in a language
 * that shows market pages, `market_page` when the original is shown there
 * as one (`Markets\MarketPages`, `Markets\MarketTerms` for a term's
 * archive), with its market address as `url`. One it does not show says why
 * (`market_reason`, `Markets\MarketReasons`).
 */
final class TranslationState {

	public const STATUS_MISSING           = 'missing';
	public const STATUS_DRAFT             = 'draft';
	public const STATUS_UNKNOWN_BASELINE  = 'unknown_baseline';
	public const STATUS_OUTDATED          = 'outdated';
	public const STATUS_UP_TO_DATE        = 'up_to_date';
	public const STATUS_LEFT_UNTRANSLATED = 'left_untranslated';
	public const STATUS_MARKET_PAGE       = 'market_page';

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the reader.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param Members|null         $members  Member loader.
	 * @param Policy|null          $policy   Permission policy.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?Policy $policy = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->members  = $members ?? new Members( null, null, $this->registry );
		$this->policy   = $policy ?? new Policy();
	}

	/**
	 * The state of one object.
	 *
	 * @param Actor     $actor Actor.
	 * @param ObjectRef $ref   Object.
	 * @return array{object:array{kind:string,id:int},type:string,edition:string,group:?string,role:?string,source_id:?int,origin:?string,translations:list<array{edition:string,id:?int,role:?string,status:?string,left_untranslated_by:?string,market_reason:?string,taken_by:?array{kind:string,id:int,edition:string,title:string},url:?string}>}
	 */
	public function for_object( Actor $actor, ObjectRef $ref ): array {
		$item = $this->members->objects()->get( $ref );
		$this->policy->require_read( $actor, $item );

		$member     = $this->members->of( $item );
		$group      = $this->members->group_of( $member );
		$meta       = GroupMeta::read( $ref );
		$records    = ( new RecordsTable() )->for_targets( array_values( array_map( static fn ( Member $other ): int => $other->ref->id, array_filter( $group, static fn ( Member $other ): bool => $other->ref->is_post() ) ) ) );
		$by_edition = array();

		foreach ( $group as $other ) {
			$by_edition[ $other->edition ] = $other;
		}

		$translations = array();
		$anchor       = null === $member->group || $member->is_original();
		$marked       = $anchor ? LeftUntranslated::editions( $ref ) : array();
		$settings     = ( new SettingsStore() )->get();
		$object       = $anchor ? ( $ref->is_post() ? get_post( $ref->id ) : get_term( $ref->id ) ) : null;

		foreach ( $this->registry->all() as $edition ) {
			if ( $edition->id === $member->edition ) {
				continue;
			}

			$other  = $by_edition[ $edition->id ] ?? null;
			$left   = null === $other && $anchor ? LeftUntranslated::by( $ref, $item->type, $edition->id, $settings, $marked ) : null;
			$status = null === $other ? ( null === $left ? self::STATUS_MISSING : self::STATUS_LEFT_UNTRANSLATED ) : self::status_of( $other, $records[ $other->ref->id ] ?? null );
			$url    = null === $other && null === $left ? match ( true ) {
				$object instanceof WP_Post => ( new MarketPages() )->market_address( $object, $edition ),
				$object instanceof WP_Term => ( new MarketTerms() )->market_address( $object, $edition ),
				default                    => null,
			} : null;
			$status = null === $url ? $status : self::STATUS_MARKET_PAGE;
			$why    = LeftUntranslated::BY_MARKET === $left ? MarketReasons::of( $actor, array( $edition->id => array( $ref, $edition ) ), $this->registry->document() )[ $edition->id ] : MarketReasons::NONE;

			$translations[] = array(
				'edition'              => $edition->id,
				'id'                   => $other?->ref->id,
				'role'                 => $other?->role,
				'status'               => $status,
				'left_untranslated_by' => $left,
				'market_reason'        => $why['market_reason'],
				'taken_by'             => $why['taken_by'],
				'url'                  => $url,
			);
		}//end foreach

		return array(
			'object'       => $ref->to_array(),
			'type'         => $item->type,
			'edition'      => $member->edition,
			'group'        => $member->group,
			'role'         => $member->role,
			'source_id'    => $member->source_id,
			'origin'       => $meta['origin'],
			'translations' => $translations,
		);
	}

	/**
	 * Status of a group member. Originals have none.
	 *
	 * @param Member      $member Member.
	 * @param Record|null $record Its record, when it is tracked.
	 * @return string|null
	 */
	public static function status_of( Member $member, ?Record $record = null ): ?string {
		if ( $member->is_original() ) {
			return null;
		}

		if ( ! $member->ref->is_post() ) {
			return self::STATUS_UP_TO_DATE;
		}

		if ( ! $member->published ) {
			return self::STATUS_DRAFT;
		}

		if ( null === $record || ! $record->has_baseline() ) {
			return self::STATUS_UNKNOWN_BASELINE;
		}

		return $record->needs_update ? self::STATUS_OUTDATED : self::STATUS_UP_TO_DATE;
	}
}
