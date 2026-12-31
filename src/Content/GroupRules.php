<?php
/**
 * The rules of translation groups.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Support\ServiceError;

/**
 * Decides what linking, unlinking and changing an edition do to a group,
 * without touching storage. The services apply the result.
 *
 * - A group holds objects of one post type or one taxonomy, at most one per edition.
 * - Linking with an object that is already in a group adds the others to
 *   that group; two groups with more than one member each are never merged.
 * - A new group's original is the member in the main edition, else the first given.
 * - When the original leaves, the member in the main edition, else the
 *   oldest, takes over. A group left with one member is dissolved.
 * - A grouped object's edition only changes after it leaves its group.
 */
final class GroupRules {

	/**
	 * Plan a link.
	 *
	 * @param Member[]                   $requested Members to link, in the order given.
	 * @phpstan-param list<Member> $requested
	 * @param array<string,string>       $editions  Edition to assign first, by member key.
	 * @param array<string,list<Member>> $groups    Current members of every group a requested member is in, by group ID.
	 * @param string                     $main      Main edition ID.
	 * @return array{group:?string,members:list<array{ref:ObjectRef,edition:string,role:string,source_id:?int}>,joins:list<array{ref:ObjectRef,role:string,source_id:?int}>,assignments:list<array{ref:ObjectRef,from:string,to:string}>}
	 * @throws ServiceError When a rule does not allow the link.
	 */
	public static function plan_link( array $requested, array $editions, array $groups, string $main ): array {
		if ( count( $requested ) < 2 ) {
			$refusal = ServiceError::invalid( 'sitechorus_link_needs_two', __( 'Name at least two posts or two terms to link.', 'sitechorus' ) );
			throw $refusal;
		}

		$keys = array_map( static fn ( Member $member ): string => $member->ref->key(), $requested );

		if ( count( array_unique( $keys ) ) !== count( $keys ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_duplicate_member', __( 'Each post or term can be named only once.', 'sitechorus' ) );
			throw $refusal;
		}

		$first = $requested[0];

		foreach ( $requested as $member ) {
			if ( $member->ref->kind !== $first->ref->kind || $member->type !== $first->type ) {
				$refusal = ServiceError::refused(
					'sitechorus_group_type_mismatch',
					__( 'Only posts of the same post type, or terms of the same taxonomy, can be translations of each other.', 'sitechorus' ),
					array( 'types' => array_values( array_unique( array_map( static fn ( Member $m ): string => $m->ref->kind . ':' . $m->type, $requested ) ) ) )
				);
				throw $refusal;
			}
		}

		$target  = self::target_group( $requested, $groups );
		$current = null === $target ? array() : $groups[ $target ];

		$in_target = array();
		foreach ( $current as $member ) {
			$in_target[ $member->ref->key() ] = $member;
		}

		// Apply the requested editions, refusing changes to members that are already linked.
		$final       = array();
		$assignments = array();

		foreach ( $requested as $member ) {
			$key     = $member->ref->key();
			$edition = $editions[ $key ] ?? $member->edition;

			if ( $edition !== $member->edition ) {
				$others = null === $member->group ? array() : self::others( $groups[ $member->group ] ?? array(), $member );

				if ( array() !== $others ) {
					$refusal = self::grouped_assignment_error( $member );
					throw $refusal;
				}

				$assignments[] = array(
					'ref'  => $member->ref,
					'from' => $member->edition,
					'to'   => $edition,
				);
			}

			$final[ $key ] = $member->in_edition( $edition );
		}//end foreach

		foreach ( $current as $member ) {
			$final[ $member->ref->key() ] ??= $member;
		}

		self::check_one_per_edition( array_values( $final ) );

		if ( null !== $target ) {
			$original = self::original_of( $current, $main );
			$joins    = array();

			foreach ( $requested as $member ) {
				if ( ! isset( $in_target[ $member->ref->key() ] ) ) {
					$joins[] = array(
						'ref'       => $member->ref,
						'role'      => GroupMeta::ROLE_TRANSLATION,
						'source_id' => $original->ref->id,
					);
				}
			}

			$members = array();
			foreach ( $final as $member ) {
				$joined    = self::find_join( $joins, $member->ref );
				$members[] = array(
					'ref'       => $member->ref,
					'edition'   => $member->edition,
					'role'      => null === $joined ? ( $member->role ?? GroupMeta::ROLE_TRANSLATION ) : $joined['role'],
					'source_id' => null === $joined ? $member->source_id : $joined['source_id'],
				);
			}

			return array(
				'group'       => $target,
				'members'     => $members,
				'joins'       => $joins,
				'assignments' => $assignments,
			);
		}//end if

		// A new group: the member in the main edition, else the first given, is the original.
		$original = $final[ $first->ref->key() ];
		foreach ( $final as $member ) {
			if ( $member->edition === $main ) {
				$original = $member;
				break;
			}
		}

		$joins = array();
		foreach ( $final as $member ) {
			$is_original = $member->ref->equals( $original->ref );
			$joins[]     = array(
				'ref'       => $member->ref,
				'role'      => $is_original ? GroupMeta::ROLE_ORIGINAL : GroupMeta::ROLE_TRANSLATION,
				'source_id' => $is_original ? null : $original->ref->id,
			);
		}

		return array(
			'group'       => null,
			'members'     => array_map(
				static fn ( array $join ): array => $join + array( 'edition' => $final[ $join['ref']->key() ]->edition ),
				$joins
			),
			'joins'       => $joins,
			'assignments' => $assignments,
		);
	}

	/**
	 * Plan an unlink.
	 *
	 * @param Member   $leaving Member that leaves.
	 * @param Member[] $members Every current member of its group, including the leaving one.
	 * @phpstan-param list<Member> $members
	 * @param string   $main    Main edition ID.
	 * @return array{dissolved:bool,cleared:list<ObjectRef>,updates:list<array{ref:ObjectRef,role:string,source_id:?int}>,original:?ObjectRef}
	 * @throws ServiceError When the member is not in a group.
	 */
	public static function plan_unlink( Member $leaving, array $members, string $main ): array {
		if ( null === $leaving->group ) {
			$refusal = ServiceError::refused(
				'sitechorus_not_linked',
				/* translators: %s: Object, such as "post 12". */
				sprintf( __( '%s is not linked to any translations.', 'sitechorus' ), ucfirst( $leaving->ref->label() ) ),
				$leaving->ref->to_array()
			);
			throw $refusal;
		}

		$remaining = self::others( $members, $leaving );

		if ( count( $remaining ) <= 1 ) {
			return array(
				'dissolved' => true,
				'cleared'   => array_merge( array( $leaving->ref ), array_map( static fn ( Member $m ): ObjectRef => $m->ref, $remaining ) ),
				'updates'   => array(),
				'original'  => null,
			);
		}

		$original = null;
		foreach ( $remaining as $member ) {
			if ( $member->is_original() ) {
				$original = $member;
				break;
			}
		}

		$updates = array();

		if ( null === $original ) {
			$original  = self::successor( $remaining, $main );
			$updates[] = array(
				'ref'       => $original->ref,
				'role'      => GroupMeta::ROLE_ORIGINAL,
				'source_id' => null,
			);
		}

		foreach ( $remaining as $member ) {
			if ( $member->ref->equals( $original->ref ) ) {
				continue;
			}

			if ( null === $member->source_id || $member->source_id === $leaving->ref->id ) {
				$updates[] = array(
					'ref'       => $member->ref,
					'role'      => $member->role ?? GroupMeta::ROLE_TRANSLATION,
					'source_id' => $original->ref->id,
				);
			}
		}

		return array(
			'dissolved' => false,
			'cleared'   => array( $leaving->ref ),
			'updates'   => $updates,
			'original'  => $original->ref,
		);
	}

	/**
	 * Check that an object's edition may change.
	 *
	 * @param Member   $member  Object.
	 * @param Member[] $members Every current member of its group; empty when not in a group.
	 * @phpstan-param list<Member> $members
	 * @param string   $edition Edition to assign.
	 * @throws ServiceError When the object is linked to other members.
	 */
	public static function check_assignment( Member $member, array $members, string $edition ): void {
		if ( $edition === $member->edition ) {
			return;
		}

		if ( null !== $member->group && array() !== self::others( $members, $member ) ) {
			$refusal = self::grouped_assignment_error( $member );
			throw $refusal;
		}
	}

	/**
	 * Whether moving a linked member to another edition removes a
	 * duplicate from its group and can never make one: the edition it
	 * counts as in now is another member's too, and the edition it moves
	 * to is one of its own language terms (`$own`) and no member's yet.
	 * Only the import's repair of an object with two language terms asks
	 * (`ImportPlanner::may_repair()`, with the object's language in
	 * Polylang as the one it moves to); every other change of a linked
	 * member's edition stays refused (`check_assignment()`).
	 *
	 * @param Member   $member  The member, in the edition it counts as in now.
	 * @param Member[] $members Its group's members.
	 * @phpstan-param list<Member> $members
	 * @param string   $edition Edition it would move to.
	 * @param string[] $own     The editions of its own language terms.
	 * @phpstan-param list<string> $own
	 * @return bool
	 */
	public static function removes_duplicate( Member $member, array $members, string $edition, array $own ): bool {
		if ( $edition === $member->edition || ! in_array( $edition, $own, true ) ) {
			return false;
		}

		$duplicate = false;

		foreach ( self::others( $members, $member ) as $other ) {
			if ( $other->edition === $edition ) {
				return false;
			}

			$duplicate = $duplicate || $other->edition === $member->edition;
		}

		return $duplicate;
	}

	/**
	 * Whether another member of its group is in the edition a member counts
	 * as in now: a duplicate, which only two requests at the same moment
	 * make. The import's repair never keeps such an edition
	 * (`ImportPlanner::may_repair()`), because that would keep the duplicate
	 * and remove the language term that could end it.
	 *
	 * @param Member   $member  The member, in the edition it counts as in now.
	 * @param Member[] $members Its group's members.
	 * @phpstan-param list<Member> $members
	 * @return bool
	 */
	public static function shares_edition( Member $member, array $members ): bool {
		foreach ( self::others( $members, $member ) as $other ) {
			if ( $other->edition === $member->edition ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check that a group has no member in an edition yet.
	 *
	 * @param Member[] $members Group members.
	 * @phpstan-param list<Member> $members
	 * @param string   $edition Edition ID.
	 * @throws ServiceError When it has one.
	 */
	public static function check_edition_free( array $members, string $edition ): void {
		foreach ( $members as $member ) {
			if ( $member->edition === $edition ) {
				$refusal = self::edition_taken_error( $edition, array( $member ) );
				throw $refusal;
			}
		}
	}

	/**
	 * The original of a group: the member with that role, else the one that
	 * would take over.
	 *
	 * @param Member[] $members Members.
	 * @phpstan-param list<Member> $members
	 * @param string   $main    Main edition ID.
	 * @return Member
	 */
	public static function original_of( array $members, string $main ): Member {
		foreach ( $members as $member ) {
			if ( $member->is_original() ) {
				return $member;
			}
		}

		return self::successor( $members, $main );
	}

	/**
	 * The member that becomes the original: the one in the main edition, else the oldest.
	 *
	 * @param Member[] $members Candidates, at least one.
	 * @phpstan-param list<Member> $members
	 * @param string   $main    Main edition ID.
	 * @return Member
	 * @throws \LogicException When there are no candidates.
	 */
	private static function successor( array $members, string $main ): Member {
		if ( array() === $members ) {
			$refusal = new \LogicException( 'A group needs a member to become its original.' );
			throw $refusal;
		}

		foreach ( $members as $member ) {
			if ( $member->edition === $main ) {
				return $member;
			}
		}

		usort(
			$members,
			static fn ( Member $a, Member $b ): int => array( '' === $a->created ? '9999' : $a->created, $a->ref->id ) <=> array( '' === $b->created ? '9999' : $b->created, $b->ref->id )
		);

		return $members[0];
	}

	/**
	 * The one group with more than one member that the requested members are
	 * in, or null.
	 *
	 * @param Member[]                   $requested Requested members.
	 * @phpstan-param list<Member> $requested
	 * @param array<string,list<Member>> $groups    Groups by ID.
	 * @return string|null
	 * @throws ServiceError When they are in two such groups.
	 */
	private static function target_group( array $requested, array $groups ): ?string {
		$found = array();

		foreach ( $requested as $member ) {
			if ( null !== $member->group && count( $groups[ $member->group ] ?? array() ) > 1 ) {
				$found[ $member->group ] = true;
			}
		}

		if ( count( $found ) > 1 ) {
			$refusal = ServiceError::refused(
				'sitechorus_groups_would_merge',
				__( 'These objects already belong to different groups of translations. Unlink one of them first; SiteChorus does not merge groups.', 'sitechorus' ),
				array( 'groups' => array_keys( $found ) )
			);
			throw $refusal;
		}

		return array() === $found ? null : (string) array_key_first( $found );
	}

	/**
	 * Refuse two members in one edition.
	 *
	 * @param Member[] $members Final members.
	 * @phpstan-param list<Member> $members
	 * @throws ServiceError When an edition has two members.
	 */
	private static function check_one_per_edition( array $members ): void {
		$by_edition = array();

		foreach ( $members as $member ) {
			$by_edition[ $member->edition ][] = $member;
		}

		foreach ( $by_edition as $edition => $in_edition ) {
			if ( count( $in_edition ) > 1 ) {
				$refusal = self::edition_taken_error( (string) $edition, $in_edition );
				throw $refusal;
			}
		}
	}

	/**
	 * Members other than one.
	 *
	 * @param Member[] $members Members.
	 * @phpstan-param list<Member> $members
	 * @param Member   $member  Member to leave out.
	 * @return list<Member>
	 */
	private static function others( array $members, Member $member ): array {
		return array_values( array_filter( $members, static fn ( Member $other ): bool => ! $other->ref->equals( $member->ref ) ) );
	}

	/**
	 * Find a planned join for an object.
	 *
	 * @param list<array{ref:ObjectRef,role:string,source_id:?int}> $joins Joins.
	 * @param ObjectRef                                             $ref   Object.
	 * @return array{ref:ObjectRef,role:string,source_id:?int}|null
	 */
	private static function find_join( array $joins, ObjectRef $ref ): ?array {
		foreach ( $joins as $join ) {
			if ( $join['ref']->equals( $ref ) ) {
				return $join;
			}
		}

		return null;
	}

	/**
	 * Error for an edition that already has a member.
	 *
	 * @param string   $edition Edition ID.
	 * @param Member[] $members Members in it.
	 * @phpstan-param list<Member> $members
	 * @return ServiceError
	 */
	private static function edition_taken_error( string $edition, array $members ): ServiceError {
		return ServiceError::refused(
			'sitechorus_edition_taken',
			/* translators: %s: Language ID. */
			sprintf( __( 'A group of translations can have only one member in each language, and it already has one in "%s".', 'sitechorus' ), $edition ),
			array(
				'edition' => $edition,
				'members' => array_map( static fn ( Member $m ): array => $m->ref->to_array(), $members ),
			)
		);
	}

	/**
	 * Error for changing the edition of a linked object.
	 *
	 * @param Member $member Object.
	 * @return ServiceError
	 */
	public static function grouped_assignment_error( Member $member ): ServiceError {
		return ServiceError::refused(
			'sitechorus_object_linked',
			/* translators: %s: Object, such as "post 12". */
			sprintf( __( '%s is linked to translations, so its language cannot change. Unlink it first.', 'sitechorus' ), ucfirst( $member->ref->label() ) ),
			$member->ref->to_array() + array( 'group' => $member->group )
		);
	}
}
