<?php
/**
 * Plans an import from Polylang.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Content\AddressConflicts;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\GroupRules;
use SiteChorus\Content\Member;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Editions\SiteLanguage;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Support\ServiceError;
use SiteChorus\Switcher\Languages;
use WP_Term;

/**
 * Maps Polylang's data to SiteChorus:
 *
 * - each language becomes an edition with Polylang's slug as its ID, the
 *   locale and the language tag from it (`SiteLanguage::language_tag()`),
 *   Polylang's name as the native name, its direction, flag and order;
 *   the default language is the main edition; the others end up live,
 *   except inactive languages, which stay hidden; an existing edition with
 *   the same ID is reused; each other language lists what the chosen
 *   content policy says (`hide`, "Leave it out", unless the import asks
 *   for `fallback`; a language SiteChorus already has keeps its own);
 * - the main edition's ID changes to Polylang's slug when they differ and
 *   SiteChorus holds nothing a person made, else the import is blocked;
 * - addresses: directory mode becomes prefixes (the main edition at the
 *   root when Polylang hid its prefix), subdomains and domains become
 *   domains, and the content mode and the `/language/` base become prefixes;
 * - every post and term with a language gets that edition, and every
 *   translation group becomes a group with the same members (the work
 *   units); groups' originals are the member in the main language, else
 *   the earliest published one;
 * - the active theme's menus become menu versions; the site title and
 *   tagline become site texts; other texts go to the string catalogue;
 *   translated media files give their texts to the original file.
 *
 * Planning reads and never writes.
 */
final class ImportPlanner {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the planner.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?EditionRegistry $registry = null ) {
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * Content policies an import may choose for a language.
	 */
	public const CONTENT_POLICIES = array( 'hide', 'fallback' );

	/**
	 * Plan an import of the data.
	 *
	 * @param PolylangData         $data             Polylang's data.
	 * @param array<string,string> $content_policies Chosen content policy (`hide` or `fallback`) by Polylang's language code; languages without one get `hide`, or keep the policy of the SiteChorus language they become.
	 * @return ImportPlan
	 */
	public function plan( PolylangData $data, array $content_policies = array() ): ImportPlan {
		$blocking = array();
		$document = $this->registry->document();
		$default  = $data->default_language();
		$current  = $document->main();
		$rename   = null;

		if ( $current->id !== $default && ! $document->has( $default ) ) {
			$rename = array(
				'from' => $current->id,
				'to'   => $default,
			);

			if ( EditionValidator::is_valid_id( $default ) && array() !== ( new EditionService( null, null, null, null, null ) )->rename_blockers() ) {
				$blocking[] = self::blocking(
					'sitechorus_main_edition_change_refused',
					/* translators: 1: Polylang's language code, 2: SiteChorus's language ID. */
					sprintf( __( 'Polylang\'s default language has the code "%1$s", but SiteChorus already uses "%2$s" for the main language and holds languages, translations or texts a person made, so that ID can no longer change.', 'sitechorus' ), $default, $current->id ),
					/* translators: %s: SiteChorus's language ID. */
					sprintf( __( 'Remove the languages, links and texts you added in SiteChorus, or change the code of Polylang\'s default language to "%s", then preview the import again.', 'sitechorus' ), $current->id )
				);
			}
		} elseif ( $current->id !== $default ) {
			$blocking[] = self::blocking(
				'sitechorus_main_edition_change_refused',
				/* translators: 1: Polylang's language code, 2: SiteChorus's language ID. */
				sprintf( __( 'Polylang\'s default language "%1$s" is not the main language in SiteChorus, which is "%2$s". The main language cannot change.', 'sitechorus' ), $default, $current->id ),
				__( 'Remove the language you added in SiteChorus with that code, or make the same language the default in Polylang, then preview the import again.', 'sitechorus' )
			);
		}//end if

		$editions = $this->editions( $data, $document, $rename, $blocking, $content_policies );

		if ( $this->polylang_network_active() ) {
			$blocking[] = self::blocking(
				'sitechorus_polylang_network_active',
				__( 'Polylang is active for the whole network, so switching it off here would switch it off for every site.', 'sitechorus' ),
				__( 'Activate Polylang on each site instead of for the whole network, then preview the import again.', 'sitechorus' )
			);
		}

		$types = $this->types( $data );
		$texts = $this->texts( $data );
		$media = $this->media( $data );

		return new ImportPlan(
			$data,
			$editions,
			$default,
			$rename,
			$blocking,
			$types['post_types'],
			$types['taxonomies'],
			$types['unregistered'],
			$this->units( $data ),
			$this->menus( $data ),
			array_values( array_diff( array_keys( $data->nav_menus() ), array( (string) get_option( 'stylesheet' ) ) ) ),
			$texts[0],
			$texts[1],
			$media[0],
			$media[1],
			$this->polylang_active()
		);
	}

	/**
	 * What a work unit needs, from SiteChorus's current state: nothing
	 * (`unchanged`), editions to set and members to link (`write`), or
	 * nothing it may do (`skip`). Members a person placed in another language
	 * are skipped one by one; a group that SiteChorus links differently is
	 * skipped whole. The automatic assignment to the main edition is replaced.
	 *
	 * A member with more than one language term (two requests gave it one
	 * each) counts as in its Polylang language when that is one of them,
	 * and otherwise as in the one visitors see. Whatever else the unit
	 * needs, it is planned to keep only that one (`repair`), or the one it
	 * is assigned, so the import leaves every such object one language. A
	 * unit the import skips changes nothing visitors see: its members keep
	 * the one they see, and only the other term goes, unless another member
	 * of its group has that one too and its language in Polylang ends the
	 * duplicate (`ends_duplicate()`). The import repairs only what
	 * `may_repair()` allows.
	 *
	 * @param array<string,mixed> $unit   Work unit.
	 * @phpstan-param array{kind:string,group:int,type:string,members:list<array{id:int,edition:string,type:string,status:string}>,problem:string} $unit
	 * @param ContentState        $state  SiteChorus's state.
	 * @param string              $main   Main edition after the import.
	 * @param string              $old    Main edition's ID before the import, when it changes.
	 * @return array{action:string,assign:list<array{id:int,edition:string}>,link:list<array{id:int,edition:string}>,group:?string,skipped:list<array{id:int,reason:string,polylang:string,sitechorus:string,linked:list<int>}>,repair:list<array{id:int,edition:string,polylang:string}>}
	 */
	public static function evaluate( array $unit, ContentState $state, string $main, string $old = '' ): array {
		$kind     = $unit['kind'];
		$result   = array(
			'action'  => 'unchanged',
			'assign'  => array(),
			'link'    => array(),
			'group'   => null,
			'skipped' => array(),
			'repair'  => array(),
		);
		$polylang = array_column( $unit['members'], 'edition', 'id' );
		$renamed  = static fn ( ?string $edition ): ?string => '' !== $old && $old === $edition ? $main : $edition;
		$current  = static function ( int $id ) use ( $state, $kind, $polylang, $renamed ): ?string {
			$editions = array_map( $renamed, $state->editions( $kind, $id ) );

			if ( count( $editions ) > 1 && in_array( $polylang[ $id ] ?? '', $editions, true ) ) {
				return $polylang[ $id ];
			}

			return $renamed( $state->edition( $kind, $id ) );
		};
		$visible  = static fn ( int $id ): ?string => $renamed( $state->edition( $kind, $id ) );

		if ( '' !== $unit['problem'] ) {
			foreach ( $unit['members'] as $member ) {
				$result['skipped'][] = array(
					'id'         => $member['id'],
					'reason'     => $unit['problem'],
					'polylang'   => $member['edition'],
					'sitechorus' => (string) $current( $member['id'] ),
					'linked'     => array(),
				);
			}

			$result['action'] = 'skip';
			$result['repair'] = self::repairs( $unit, $state, array(), $visible, $renamed );

			return $result;
		}

		$ids    = array_map( static fn ( array $member ): int => $member['id'], $unit['members'] );
		$groups = array();

		foreach ( $unit['members'] as $member ) {
			$group = $state->group( $kind, $member['id'] );

			if ( null !== $group ) {
				$groups[ $group ] = $state->members( $kind, $group );
			}
		}

		// A group SiteChorus links differently is a person's: it stays, and Polylang's group is skipped.
		$consistent = count( $groups ) <= 1;

		foreach ( $groups as $members ) {
			if ( array() !== array_diff( $members, $ids ) ) {
				$consistent = false;
			}
		}

		foreach ( $unit['members'] as $member ) {
			if ( null !== $state->group( $kind, $member['id'] ) && $current( $member['id'] ) !== $member['edition'] ) {
				$consistent = false;
			}
		}

		if ( ! $consistent ) {
			foreach ( $unit['members'] as $member ) {
				$group               = $state->group( $kind, $member['id'] );
				$result['skipped'][] = array(
					'id'         => $member['id'],
					'reason'     => 'linked_differently',
					'polylang'   => $member['edition'],
					'sitechorus' => (string) $current( $member['id'] ),
					'linked'     => null === $group ? array() : array_values( array_diff( $state->members( $kind, $group ), array( $member['id'] ) ) ),
				);
			}

			$result['action'] = 'skip';
			$result['repair'] = self::repairs( $unit, $state, array(), $visible, $renamed );

			return $result;
		}

		$kept = array();

		foreach ( $unit['members'] as $member ) {
			$edition = $current( $member['id'] );

			if ( null !== $edition && $edition !== $member['edition'] && $edition !== $main ) {
				// Only a person puts an unlinked post in a language other than the main one.
				$result['skipped'][] = array(
					'id'         => $member['id'],
					'reason'     => 'language_differs',
					'polylang'   => $member['edition'],
					'sitechorus' => $edition,
					'linked'     => array(),
				);
				continue;
			}

			if ( $edition !== $member['edition'] ) {
				$result['assign'][] = array(
					'id'      => $member['id'],
					'edition' => $member['edition'],
				);
			}

			$kept[] = $member;
		}//end foreach

		$group = array() === $groups ? null : (string) array_key_first( $groups );

		if ( count( $kept ) > 1 ) {
			$linked = null === $group ? array() : $groups[ $group ];
			$joined = array_values( array_filter( $kept, static fn ( array $member ): bool => ! in_array( $member['id'], $linked, true ) ) );

			if ( array() !== $joined ) {
				$result['link'] = array_map(
					static fn ( array $member ): array => array(
						'id'      => $member['id'],
						'edition' => $member['edition'],
					),
					$kept
				);
			}
		}

		$result['group']  = $group;
		$result['repair'] = self::repairs( $unit, $state, $result['assign'], $current, $renamed );

		if ( array() !== $result['assign'] || array() !== $result['link'] ) {
			$result['action'] = 'write';
		} elseif ( array() !== $result['skipped'] ) {
			$result['action'] = 'skip';
		}

		return $result;
	}

	/**
	 * The members of a unit with more than one language term, each with the
	 * one language it keeps (the one it is assigned, or the one it counts as
	 * in now, or its language in Polylang where that ends a duplicate) and
	 * its language in Polylang.
	 *
	 * @param array<string,mixed> $unit    Work unit.
	 * @phpstan-param array{kind:string,group:int,type:string,members:list<array{id:int,edition:string,type:string,status:string}>,problem:string} $unit
	 * @param ContentState        $state   SiteChorus's state.
	 * @param array<mixed>        $assign  The unit's planned assignments.
	 * @phpstan-param list<array{id:int,edition:string}> $assign
	 * @param callable            $current The edition a member counts as in now.
	 * @phpstan-param callable(int):?string $current
	 * @param callable            $renamed A stored edition ID as it reads after the import.
	 * @phpstan-param callable(?string):?string $renamed
	 * @return list<array{id:int,edition:string,polylang:string}>
	 */
	private static function repairs( array $unit, ContentState $state, array $assign, callable $current, callable $renamed ): array {
		$assigned = array_column( $assign, 'edition', 'id' );
		$repairs  = array();

		foreach ( $unit['members'] as $member ) {
			if ( count( $state->editions( $unit['kind'], $member['id'] ) ) < 2 ) {
				continue;
			}

			$edition = $assigned[ $member['id'] ] ?? (string) $current( $member['id'] );

			if ( $edition === $renamed( $state->edition( $unit['kind'], $member['id'] ) ) && self::ends_duplicate( $unit['kind'], $member['id'], $member['edition'], $state, $renamed ) ) {
				$edition = $member['edition'];
			}

			$repairs[] = array(
				'id'       => $member['id'],
				'edition'  => $edition,
				'polylang' => $member['edition'],
			);
		}

		return $repairs;
	}

	/**
	 * Whether moving an object with more than one language term to its
	 * language in Polylang ends a duplicate in its group, judged against the
	 * state before the import: another member has the language visitors see
	 * on it too, and its language in Polylang is one of its own terms and no
	 * member's yet. The same rule as `GroupRules::removes_duplicate()`,
	 * which `may_repair()` asks when the repair runs.
	 *
	 * @param string       $kind     `post` or `term`.
	 * @param int          $id       Object ID.
	 * @param string       $polylang Its language in Polylang.
	 * @param ContentState $state    SiteChorus's state.
	 * @param callable     $renamed  A stored edition ID as it reads after the import.
	 * @phpstan-param callable(?string):?string $renamed
	 * @return bool
	 */
	private static function ends_duplicate( string $kind, int $id, string $polylang, ContentState $state, callable $renamed ): bool {
		$group   = $state->group( $kind, $id );
		$visible = $renamed( $state->edition( $kind, $id ) );

		if ( null === $group || $polylang === $visible || ! in_array( $polylang, array_map( $renamed, $state->editions( $kind, $id ) ), true ) ) {
			return false;
		}

		$duplicate = false;

		foreach ( $state->members( $kind, $group ) as $other ) {
			if ( $other === $id ) {
				continue;
			}

			$edition = $renamed( $state->edition( $kind, $other ) );

			if ( $edition === $polylang ) {
				return false;
			}

			$duplicate = $duplicate || $edition === $visible;
		}

		return $duplicate;
	}

	/**
	 * Whether the import may leave an object with more than one language
	 * term only the one planned: the object is of a type SiteChorus
	 * translates once the import added Polylang's types (`types_after()`),
	 * and, when that language is not the one visitors see, the move gives
	 * it no other object's address in that language (`AddressConflicts`)
	 * and the group rules allow it (`GroupRules::check_assignment()`: a
	 * linked object keeps its language; `check_edition_free()`: a group
	 * keeps one member per language). A linked object may still move to its
	 * language in Polylang when that removes a duplicate: the language
	 * visitors see is another member's too, and the one it keeps is one of
	 * its own terms and free in the group (`GroupRules::removes_duplicate()`),
	 * so the repair can never make one. Keeping the language visitors see
	 * is refused where another member of its group has it too
	 * (`GroupRules::shares_edition()`), unless that member moves away from
	 * it in the same import (`$moved`): it would keep the duplicate and
	 * remove the term that could end it, so the planner moves such an
	 * object to its language in Polylang where that ends the duplicate, and
	 * otherwise nothing changes. An object refused here keeps both terms,
	 * and the verification reports it with the next step that can settle
	 * it. The preview and the import both decide the moves of a unit first
	 * and then who keeps the language visitors see, so both agree.
	 *
	 * @param string                 $kind     `post` or `term`.
	 * @param int                    $id       Object ID.
	 * @param string                 $edition  The language it would keep, as stored now (before a new ID of the main edition).
	 * @param ContentState           $state    SiteChorus's state.
	 * @param Members                $members  Group members.
	 * @param string                 $polylang Its language in Polylang, as stored now; empty for an object Polylang gives none.
	 * @param TranslatableTypes|null $types    The types SiteChorus translates when the repair runs; null for those it translates now.
	 * @param array<int,true>        $moved    IDs of objects of the kind that the same import moves to another language.
	 * @return bool
	 */
	public static function may_repair( string $kind, int $id, string $edition, ContentState $state, Members $members, string $polylang = '', ?TranslatableTypes $types = null, array $moved = array() ): bool {
		$item = $members->objects()->find( new ObjectRef( $kind, $id ) );
		$own  = $state->editions( $kind, $id );

		if ( null === $item || count( $own ) < 2 || ! ( $types ?? new TranslatableTypes() )->includes( $item ) ) {
			return false;
		}

		if ( $state->edition( $kind, $id ) === $edition ) {
			// Where another member has the language visitors see too, keeping it would keep the duplicate and remove the term that could end it.
			$member = $members->of( $item );
			$others = array_values( array_filter( $members->group_of( $member ), static fn ( Member $other ): bool => ! isset( $moved[ $other->ref->id ] ) ) );

			return ! GroupRules::shares_edition( $member, $others );
		}

		$moves = array(
			array(
				'item'    => $item,
				'edition' => $edition,
			),
		);

		if ( array() !== ( new AddressConflicts() )->find( $moves ) ) {
			return false;
		}

		$member = $members->of( $item );
		$group  = $members->group_of( $member );

		try {
			GroupRules::check_assignment( $member, $group, $edition );
			GroupRules::check_edition_free( $group, $edition );
		} catch ( ServiceError $refused ) {
			unset( $refused );

			return '' !== $polylang && $polylang === $edition && GroupRules::removes_duplicate( $member, $group, $edition, $own );
		}

		return true;
	}

	/**
	 * The settings changes that add Polylang's types to the types
	 * SiteChorus translates, as the import's first step stores them
	 * (`ImportRunner::prepare()`). Empty when the plan adds none.
	 *
	 * @param ImportPlan        $plan  Plan.
	 * @param TranslatableTypes $types The types SiteChorus translates now.
	 * @return array<string,list<string>>
	 */
	public static function type_changes( ImportPlan $plan, TranslatableTypes $types ): array {
		$changes = array();

		if ( array() !== $plan->post_types ) {
			$changes['translatable_post_types'] = array_values( array_unique( array_merge( $types->listed_post_types(), $plan->post_types ) ) );
		}

		if ( array() !== $plan->taxonomies ) {
			$changes['translatable_taxonomies'] = array_values( array_unique( array_merge( $types->listed_taxonomies(), $plan->taxonomies ) ) );
		}

		return $changes;
	}

	/**
	 * The types SiteChorus translates once the import's first step added
	 * Polylang's (`type_changes()`), so the preview judges repairs as the
	 * import makes them.
	 *
	 * @param ImportPlan $plan Plan.
	 * @return TranslatableTypes
	 */
	public static function types_after( ImportPlan $plan ): TranslatableTypes {
		$types    = new TranslatableTypes();
		$settings = $types->settings();
		$changes  = self::type_changes( $plan, $types );

		if ( isset( $changes['translatable_post_types'] ) ) {
			$settings = $settings->with_translatable_post_types( $changes['translatable_post_types'] );
		}

		if ( isset( $changes['translatable_taxonomies'] ) ) {
			$settings = $settings->with_translatable_taxonomies( $changes['translatable_taxonomies'] );
		}

		return new TranslatableTypes( null, $settings );
	}

	/**
	 * The objects with more than one language term that neither the
	 * plan's units nor its objects without a language reach, such as a
	 * post in the trash or a post of a type Polylang never translated,
	 * each with the language visitors see, which the import keeps, so it
	 * changes nothing visible. Where another member of its group has that
	 * language too, `may_repair()` refuses it and both terms stay. Only
	 * objects of types SiteChorus translates; there are few, as only two
	 * requests at the same moment make one.
	 *
	 * @param ImportPlan             $plan  Plan.
	 * @param ContentState           $state SiteChorus's state.
	 * @param string                 $old   Main edition's ID before the import, when it changes.
	 * @param TranslatableTypes|null $types The types SiteChorus translates when the repair runs; null for those it translates now.
	 * @return list<array{kind:string,id:int,edition:string}>
	 */
	public static function other_repairs( ImportPlan $plan, ContentState $state, string $old = '', ?TranslatableTypes $types = null ): array {
		$reached = array();

		foreach ( $plan->units as $unit ) {
			foreach ( $unit['members'] as $member ) {
				$reached[ $unit['kind'] ][ $member['id'] ] = true;
			}
		}

		foreach ( $plan->data->unassigned as $object ) {
			$reached[ $object['kind'] ][ $object['id'] ] = true;
		}

		$types ??= new TranslatableTypes();
		$objects = new ContentObjects();
		$others  = array();

		foreach ( $state->with_two_languages() as $object ) {
			$item    = isset( $reached[ $object['kind'] ][ $object['id'] ] ) ? null : $objects->find( new ObjectRef( $object['kind'], $object['id'] ) );
			$edition = (string) $state->edition( $object['kind'], $object['id'] );

			if ( null !== $item && $types->includes( $item ) ) {
				$others[] = array(
					'kind'    => $object['kind'],
					'id'      => $object['id'],
					'edition' => '' !== $old && $old === $edition ? $plan->main : $edition,
				);
			}
		}

		return $others;
	}

	/**
	 * The editions, checked against SiteChorus's rules. Problems become
	 * blocking reasons.
	 *
	 * @param PolylangData                      $data     Data.
	 * @param EditionsDocument                  $document Current editions.
	 * @param array{from:string,to:string}|null $rename   Main edition's new ID.
	 * @param list<array<string,mixed>>         $blocking Blocking reasons, added to.
	 * @phpstan-param list<array{code:string,message:string,next_step:array{text:string}}> $blocking
	 * @param array<string,string>              $policies Chosen content policies by Polylang's code.
	 * @return list<array{slug:string,term_id:int,edition:Edition,action:string,main:bool,launch:bool,polylang_address:string}>
	 */
	private function editions( PolylangData $data, EditionsDocument $document, ?array $rename, array &$blocking, array $policies ): array {
		$default  = $data->default_language();
		$plans    = array();
		$editions = array();
		$position = 0;

		foreach ( $data->languages as $language ) {
			$main = $language->slug === $default;

			if ( ! EditionValidator::is_valid_id( $language->slug ) ) {
				$blocking[] = self::blocking(
					'sitechorus_polylang_invalid_code',
					/* translators: 1: Language name, 2: Its code in Polylang. */
					sprintf( __( 'The Polylang language %1$s has the code "%2$s". SiteChorus keeps the codes, and this one is not possible: codes use lowercase letters and digits with at least one letter, joined by single dashes, at most 20 characters, and not all, none or default.', 'sitechorus' ), $language->name, $language->slug ),
					/* translators: %s: Language name. */
					sprintf( __( 'Rename the code of %s in Polylang (Languages, then edit the language), then preview the import again.', 'sitechorus' ), $language->name )
				);
				++$position;
				continue;
			}

			if ( ! SiteLanguage::is_valid_locale( $language->locale ) ) {
				$blocking[] = self::blocking(
					'sitechorus_invalid_locale',
					/* translators: 1: Language name, 2: Code of its WordPress language files, such as "de_DE". */
					sprintf( __( 'The Polylang language %1$s uses the WordPress language files "%2$s", which WordPress does not know.', 'sitechorus' ), $language->name, $language->locale ),
					/* translators: %s: Language name. */
					sprintf( __( 'Choose the WordPress language files of %s in Polylang, then preview the import again.', 'sitechorus' ), $language->name )
				);
				++$position;
				continue;
			}

			$existing = $main && null !== $rename ? $document->get( $rename['from'] ) : $document->find( $language->slug );
			$tag      = SiteLanguage::language_tag( $language->locale );
			$row      = Languages::find( $tag );
			$input    = array(
				'language'    => $tag,
				'locale'      => $language->locale,
				'name'        => null !== $row && '' !== $row['name'] ? $row['name'] : $language->name,
				'native_name' => $language->name,
				'direction'   => $language->rtl ? 'rtl' : 'ltr',
				'address'     => $this->address( $data, $language, $main ),
				'order'       => $position,
				'flag'        => 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', strtolower( $language->flag ) ) ? strtolower( $language->flag ) : null,
			);

			if ( ! $main && in_array( $policies[ $language->slug ] ?? null, self::CONTENT_POLICIES, true ) ) {
				$input['content_policy'] = $policies[ $language->slug ];
			} elseif ( ! $main && null === $existing ) {
				$input['content_policy'] = 'hide';
			}

			try {
				$edition = null === $existing
					? EditionValidator::edition_from_input( $input + array( 'id' => $language->slug ) )
					: EditionValidator::edition_from_input( $input, $existing );
			} catch ( ServiceError $error ) {
				$blocking[] = self::blocking(
					$error->error_code,
					/* translators: 1: Language name, 2: The reason. */
					sprintf( __( 'The Polylang language %1$s cannot become a SiteChorus language: %2$s', 'sitechorus' ), $language->name, $error->getMessage() ),
					/* translators: %s: Language name. */
					sprintf( __( 'Change %s in Polylang, then preview the import again.', 'sitechorus' ), $language->name )
				);
				++$position;
				continue;
			}

			$state   = $main || $language->active ? Edition::STATE_LIVE : Edition::STATE_HIDDEN;
			$edition = $edition->with(
				array(
					'id'    => $language->slug,
					'state' => $state,
				)
			);

			$before = null === $existing ? null : $existing->with( array( 'id' => $language->slug ) )->to_array();
			$after  = $edition->to_array();
			unset( $before['previous_addresses'], $after['previous_addresses'] );

			$plans[]    = array(
				'slug'             => $language->slug,
				'term_id'          => $language->term_id,
				'edition'          => $edition,
				'action'           => null === $existing ? 'create' : ( $before === $after ? 'unchanged' : 'update' ),
				'main'             => $main,
				'launch'           => Edition::STATE_LIVE === $state && ( null === $existing || ! $existing->is_live() ),
				'polylang_address' => $this->polylang_address( $data, $language, $main ),
			);
			$editions[] = $edition;
			++$position;
		}//end foreach

		if ( array() === $blocking ) {
			$after = new EditionsDocument( $default, $editions );

			foreach ( $document->all() as $other ) {
				$id = null !== $rename && $other->id === $rename['from'] ? $rename['to'] : $other->id;

				if ( ! $after->has( $id ) ) {
					$after = $after->with( $other );
				}
			}

			try {
				EditionValidator::check_document( $after );
			} catch ( ServiceError $error ) {
				$details = $error->details['errors'] ?? array();
				$message = is_array( $details ) && is_array( $details[0] ?? null ) && is_string( $details[0]['message'] ?? null ) ? $details[0]['message'] : $error->getMessage();

				$blocking[] = self::blocking(
					$error->error_code,
					/* translators: %s: The reason. */
					sprintf( __( 'Polylang\'s languages do not fit SiteChorus\'s rules: %s', 'sitechorus' ), $message ),
					__( 'Change the languages in Polylang or SiteChorus so their codes, tags and addresses differ, then preview the import again.', 'sitechorus' )
				);
			}
		}//end if

		return $plans;
	}

	/**
	 * The SiteChorus address of a language.
	 *
	 * @param PolylangData     $data     Data.
	 * @param PolylangLanguage $language Language.
	 * @param bool             $main     Whether it is the default language.
	 * @return array{mode:string,prefix?:string,domain?:string}
	 */
	private function address( PolylangData $data, PolylangLanguage $language, bool $main ): array {
		$home = self::host( home_url() );

		switch ( $data->mode() ) {
			case PolylangData::MODE_SUBDOMAIN:
				if ( $main && $data->flag( 'hide_default' ) ) {
					return array( 'mode' => EditionAddress::ROOT );
				}

				return array(
					'mode'   => EditionAddress::DOMAIN,
					'domain' => $language->slug . '.' . preg_replace( '/^www\./', '', $home ),
				);

			case PolylangData::MODE_DOMAINS:
				$domain = self::host( $data->domains()[ $language->slug ] ?? '' );

				if ( '' === $domain || ( $main && $domain === $home ) ) {
					return $main ? array( 'mode' => EditionAddress::ROOT ) : array(
						'mode'   => EditionAddress::PREFIX,
						'prefix' => $language->slug,
					);
				}

				return array(
					'mode'   => EditionAddress::DOMAIN,
					'domain' => $domain,
				);

			case PolylangData::MODE_CONTENT:
				return $main ? array( 'mode' => EditionAddress::ROOT ) : array(
					'mode'   => EditionAddress::PREFIX,
					'prefix' => $language->slug,
				);

			default:
				return $main && $data->flag( 'hide_default' ) ? array( 'mode' => EditionAddress::ROOT ) : array(
					'mode'   => EditionAddress::PREFIX,
					'prefix' => $language->slug,
				);
		}//end switch
	}

	/**
	 * Where Polylang shows a language now, for people: `/`, `/de/`,
	 * `/language/de/`, `?lang=de` or a host name.
	 *
	 * @param PolylangData     $data     Data.
	 * @param PolylangLanguage $language Language.
	 * @param bool             $main     Whether it is the default language.
	 * @return string
	 */
	private function polylang_address( PolylangData $data, PolylangLanguage $language, bool $main ): string {
		$home = self::host( home_url() );

		return match ( $data->mode() ) {
			PolylangData::MODE_CONTENT   => $main && $data->flag( 'hide_default' ) ? '/' : '?lang=' . $language->slug,
			PolylangData::MODE_SUBDOMAIN => $main && $data->flag( 'hide_default' ) ? $home : $language->slug . '.' . preg_replace( '/^www\./', '', $home ),
			PolylangData::MODE_DOMAINS   => '' === self::host( $data->domains()[ $language->slug ] ?? '' ) ? $home : self::host( $data->domains()[ $language->slug ] ?? '' ),
			default                      => $main && $data->flag( 'hide_default' ) ? '/' : ( $data->flag( 'rewrite' ) ? '' : '/language' ) . '/' . $language->slug . '/',
		};
	}

	/**
	 * The host of an address, lowercase.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function host( string $url ): string {
		$host = wp_parse_url( false === strpos( $url, '//' ) ? 'http://' . $url : $url, PHP_URL_HOST );

		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * The post types and taxonomies SiteChorus must translate, and the
	 * translated ones nothing registers now. WooCommerce's products are not
	 * translated by default, so where Polylang translated them the import
	 * names them in the settings, and their translations stay linked.
	 *
	 * @param PolylangData $data Data.
	 * @return array{post_types:list<string>,taxonomies:list<string>,unregistered:list<string>}
	 */
	private function types( PolylangData $data ): array {
		$types        = new TranslatableTypes();
		$translated   = $types->listed_post_types();
		$archives     = $types->listed_taxonomies();
		$post_types   = array();
		$taxonomies   = array();
		$unregistered = array();

		foreach ( $data->post_types() as $type ) {
			if ( ! post_type_exists( $type ) ) {
				$unregistered[] = $type;
			} elseif ( ! in_array( $type, $translated, true ) && ! in_array( $type, TranslatableTypes::EXCLUDED_POST_TYPES, true ) ) {
				$post_types[] = $type;
			}
		}

		foreach ( $data->taxonomies() as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				$unregistered[] = $taxonomy;
			} elseif ( ! in_array( $taxonomy, $archives, true ) && ! in_array( $taxonomy, TranslatableTypes::EXCLUDED_TAXONOMIES, true ) ) {
				$taxonomies[] = $taxonomy;
			}
		}

		return array(
			'post_types'   => $post_types,
			'taxonomies'   => $taxonomies,
			'unregistered' => $unregistered,
		);
	}

	/**
	 * The work units: Polylang's groups of posts, then the other posts with
	 * a language, then the groups of terms and the other terms. Media files
	 * are left out (see `media()`), and so are objects whose language has no
	 * edition.
	 *
	 * @param PolylangData $data Data.
	 * @return list<array{kind:string,group:int,type:string,members:list<array{id:int,edition:string,type:string,status:string}>,problem:string}>
	 */
	private function units( PolylangData $data ): array {
		$default = $data->default_language();
		$units   = array();

		foreach ( array( 'post', 'term' ) as $kind ) {
			$objects = 'post' === $kind ? $data->posts : array_map(
				static fn ( array $row ): array => array(
					'language' => $row['language'],
					'type'     => $row['taxonomy'],
					'status'   => 'publish',
					'date'     => '',
				),
				$data->terms
			);
			$grouped = array();

			foreach ( 'post' === $kind ? $data->post_groups : $data->term_groups as $group ) {
				$members = array();

				foreach ( $group['members'] as $slug => $id ) {
					$row = $objects[ $id ] ?? null;

					if ( null === $row || $row['language'] !== $slug || ! isset( $data->languages[ $slug ] ) || ! EditionValidator::is_valid_id( $slug ) || isset( $grouped[ $id ] ) ) {
						continue;
					}

					$type = $row['type'];

					if ( 'attachment' === $type ) {
						continue;
					}

					$members[] = array(
						'id'      => $id,
						'edition' => $slug,
						'type'    => $type,
						'status'  => $row['status'],
						'date'    => $row['date'],
					);
				}//end foreach

				if ( count( $members ) < 2 ) {
					continue;
				}

				foreach ( $members as $member ) {
					$grouped[ $member['id'] ] = true;
				}

				$types   = array_unique( array_column( $members, 'type' ) );
				$units[] = array(
					'kind'    => $kind,
					'group'   => $group['id'],
					'type'    => $members[0]['type'],
					'members' => self::original_first( $members, $default ),
					'problem' => count( $types ) > 1 ? 'types_differ' : self::type_problem( $kind, $members[0]['type'] ),
				);
			}//end foreach

			foreach ( $objects as $id => $row ) {
				$type = $row['type'];

				if ( isset( $grouped[ $id ] ) || 'attachment' === $type || ! isset( $data->languages[ $row['language'] ] ) || ! EditionValidator::is_valid_id( $row['language'] ) ) {
					continue;
				}

				$units[] = array(
					'kind'    => $kind,
					'group'   => 0,
					'type'    => $type,
					'members' => array(
						array(
							'id'      => $id,
							'edition' => $row['language'],
							'type'    => $type,
							'status'  => $row['status'],
						),
					),
					'problem' => self::type_problem( $kind, $type ),
				);
			}//end foreach
		}//end foreach

		return $units;
	}

	/**
	 * Why objects of a type cannot be taken over: nothing registers the
	 * type now. Empty when they can.
	 *
	 * @param string $kind `post` or `term`.
	 * @param string $type Post type or taxonomy.
	 * @return string
	 */
	private static function type_problem( string $kind, string $type ): string {
		return ( 'post' === $kind ? post_type_exists( $type ) : taxonomy_exists( $type ) ) ? '' : 'type_not_registered';
	}

	/**
	 * Members with the original first: the member in the default language,
	 * else the earliest published one, else the oldest.
	 *
	 * @param list<array{id:int,edition:string,type:string,status:string,date:string}> $members Members.
	 * @param string                                                                   $main_language Default language.
	 * @return list<array{id:int,edition:string,type:string,status:string}>
	 */
	private static function original_first( array $members, string $main_language ): array {
		usort(
			$members,
			static function ( array $a, array $b ) use ( $main_language ): int {
				$rank = static fn ( array $member ): array => array(
					$member['edition'] === $main_language ? 0 : 1,
					'publish' === $member['status'] && '' !== $member['date'] ? 0 : 1,
					'publish' === $member['status'] ? $member['date'] : '',
					$member['id'],
				);

				return $rank( $a ) <=> $rank( $b );
			}
		);

		return array_map(
			static fn ( array $member ): array => array(
				'id'      => $member['id'],
				'edition' => $member['edition'],
				'type'    => $member['type'],
				'status'  => $member['status'],
			),
			$members
		);
	}

	/**
	 * The active theme's menu locations.
	 *
	 * @param PolylangData $data Data.
	 * @return list<array{location:string,label:string,menu:int,set_location:bool,versions:list<array{edition:string,menu:int,action:string}>,switchers:int,problem:string}>
	 */
	private function menus( PolylangData $data ): array {
		$theme     = (string) get_option( 'stylesheet' );
		$default   = $data->default_language();
		$versions  = new MenuVersions();
		$locations = get_nav_menu_locations();
		$labels    = get_registered_nav_menus();
		$plans     = array();

		foreach ( $data->nav_menus()[ $theme ] ?? array() as $location => $languages ) {
			$main = $languages[ $default ] ?? 0;
			$plan = array(
				'location'     => $location,
				'label'        => is_string( $labels[ $location ] ?? null ) ? $labels[ $location ] : $location,
				'menu'         => $main,
				'set_location' => false,
				'versions'     => array(),
				'switchers'    => 0,
				'problem'      => '',
			);

			if ( 0 === $main || ! self::is_menu( $main ) ) {
				$plan['problem'] = 'no_main_menu';
				$plans[]         = $plan;
				continue;
			}

			if ( null !== $versions->of( $main ) ) {
				$plan['problem'] = 'main_menu_is_version';
				$plans[]         = $plan;
				continue;
			}

			$plan['set_location'] = (int) ( $locations[ $location ] ?? 0 ) !== $main;
			$plan['switchers']    = $data->switchers[ $main ] ?? 0;
			$current              = $versions->versions( $main );

			foreach ( $languages as $slug => $menu ) {
				if ( $slug === $default || $menu === $main || ! isset( $data->languages[ $slug ] ) ) {
					continue;
				}

				$plan['switchers'] += $data->switchers[ $menu ] ?? 0;
				$of                 = $versions->of( $menu );
				$action             = match ( true ) {
					! self::is_menu( $menu )                                       => 'menu_missing',
					( $current[ $slug ] ?? 0 ) === $menu                          => 'unchanged',
					isset( $current[ $slug ] )                                    => 'version_differs',
					null !== $of && MenuVersions::of_value( $main, $slug ) !== $of => 'menu_is_version',
					default                                                       => 'link',
				};

				$plan['versions'][] = array(
					'edition' => $slug,
					'menu'    => $menu,
					'action'  => $action,
				);
			}//end foreach

			$plans[] = $plan;
		}//end foreach

		return $plans;
	}

	/**
	 * Whether a menu exists.
	 *
	 * @param int $menu Menu term ID.
	 * @return bool
	 */
	private static function is_menu( int $menu ): bool {
		return get_term( $menu, MenuVersions::TAXONOMY ) instanceof WP_Term;
	}

	/**
	 * The site title and tagline per edition, and the other texts.
	 *
	 * @param PolylangData $data Data.
	 * @return array{0:list<array{edition:string,key:string,text:string}>,1:list<array{edition:string,original:string,text:string}>}
	 */
	private function texts( PolylangData $data ): array {
		$default    = $data->default_language();
		$options    = array(
			'blogname'        => (string) get_option( 'blogname' ),
			'blogdescription' => (string) get_option( 'blogdescription' ),
		);
		$site_texts = array();
		$strings    = array();

		foreach ( $data->strings as $slug => $pairs ) {
			// A code of digits only is an integer key here; it can never be an ID.
			if ( ! isset( $data->languages[ $slug ] ) || ! EditionValidator::is_valid_id( (string) $slug ) ) {
				continue;
			}

			foreach ( $pairs as $original => $text ) {
				$original = (string) $original;

				if ( $original === $text ) {
					continue;
				}

				$key = array_search( $original, $options, true );

				if ( false !== $key && '' !== $original ) {
					if ( $slug !== $default ) {
						$site_texts[] = array(
							'edition' => $slug,
							'key'     => (string) $key,
							'text'    => $text,
						);
					}
					continue;
				}

				$strings[] = array(
					'edition'  => $slug,
					'original' => $original,
					'text'     => $text,
				);
			}//end foreach
		}//end foreach

		return array( $site_texts, $strings );
	}

	/**
	 * Media files whose translations' texts become the original file's
	 * texts in that language, when Polylang translated media.
	 *
	 * @param PolylangData $data Data.
	 * @return array{0:list<array{attachment:int,edition:string,source:int}>,1:int}
	 */
	private function media( PolylangData $data ): array {
		$files = count( array_filter( $data->posts, static fn ( array $row ): bool => 'attachment' === $row['type'] ) );

		if ( ! $data->flag( 'media_support' ) ) {
			return array( array(), $files );
		}

		$default = $data->default_language();
		$media   = array();

		foreach ( $data->post_groups as $group ) {
			$members = array();

			foreach ( $group['members'] as $slug => $id ) {
				if ( 'attachment' === ( $data->posts[ $id ]['type'] ?? '' ) && $data->posts[ $id ]['language'] === $slug && EditionValidator::is_valid_id( $slug ) ) {
					$members[ $slug ] = $id;
				}
			}

			if ( count( $members ) < 2 ) {
				continue;
			}

			$original = $members[ $default ] ?? min( $members );

			foreach ( $members as $slug => $id ) {
				if ( $id !== $original && $slug !== $default ) {
					$media[] = array(
						'attachment' => $original,
						'edition'    => $slug,
						'source'     => $id,
					);
				}
			}
		}//end foreach

		return array( $media, $files );
	}

	/**
	 * Whether Polylang is active on this site.
	 *
	 * @return bool
	 */
	private function polylang_active(): bool {
		return null !== self::plugin_file();
	}

	/**
	 * Whether Polylang is active for the whole network.
	 *
	 * @return bool
	 */
	private function polylang_network_active(): bool {
		$file = self::plugin_file();

		return null !== $file && is_multisite() && array_key_exists( $file, (array) get_site_option( 'active_sitewide_plugins', array() ) );
	}

	/**
	 * Polylang's plugin file when it is active (Polylang or Polylang Pro),
	 * else null.
	 *
	 * @return string|null
	 */
	public static function plugin_file(): ?string {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		foreach ( $active as $file ) {
			if ( is_string( $file ) && 1 === preg_match( '#^[^/]+/polylang\.php$#', $file ) ) {
				return $file;
			}
		}

		return null;
	}

	/**
	 * A blocking reason with its next step.
	 *
	 * @param string $code      Stable code.
	 * @param string $message   What blocks the import.
	 * @param string $next_step What to do.
	 * @return array{code:string,message:string,next_step:array{text:string}}
	 */
	private static function blocking( string $code, string $message, string $next_step ): array {
		return array(
			'code'      => $code,
			'message'   => $message,
			'next_step' => array( 'text' => $next_step ),
		);
	}
}
