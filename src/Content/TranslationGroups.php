<?php
/**
 * Links and unlinks translations.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Tracking;
use WP_Term;

/**
 * The translation group service: link existing posts or terms as
 * translations of each other, optionally assigning their edition in the same
 * step, and unlink them again. GroupRules decides; this applies.
 */
final class TranslationGroups {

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
	 * Edition assignment.
	 *
	 * @var EditionAssignments
	 */
	private EditionAssignments $assignments;

	/**
	 * Index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Tracked translations.
	 *
	 * @var Tracking|null
	 */
	private ?Tracking $tracking;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null    $registry    Editions.
	 * @param Members|null            $members     Member loader.
	 * @param EditionAssignments|null $assignments Edition assignment.
	 * @param Index|null              $index       Index.
	 * @param ActivityLog|null        $activity    Activity log.
	 * @param Policy|null             $policy      Permission policy.
	 * @param Tracking|null           $tracking    Tracked translations.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?EditionAssignments $assignments = null, ?Index $index = null, ?ActivityLog $activity = null, ?Policy $policy = null, ?Tracking $tracking = null ) {
		$this->registry    = $registry ?? new EditionRegistry();
		$this->members     = $members ?? new Members( null, null, $this->registry );
		$this->activity    = $activity ?? new ActivityLog();
		$this->policy      = $policy ?? new Policy();
		$this->index       = $index ?? new Index( null, null, null, $this->policy, $this->activity );
		$this->assignments = $assignments ?? new EditionAssignments( $this->registry, $this->members, null, null, $this->index, $this->activity, $this->policy );
		$this->tracking    = $tracking;
	}

	/**
	 * Link posts or terms as translations of each other.
	 *
	 * @param Actor                                    $actor   Actor.
	 * @param string                                   $kind    `post` or `term`.
	 * @param list<array{id:int,edition?:string|null}> $members Members; an edition is assigned first.
	 * @param bool                                     $dry_run Only report.
	 * @param string                                   $origin  Origin written on the members that join as translations: `human` for a person's link, `imported` for the importer.
	 * @return array{action:string,dry_run:bool,changed:bool,group:?string,new_group:bool,members:list<array<string,mixed>>,assignments:list<array<string,mixed>>,summary:list<string>}
	 */
	public function link( Actor $actor, string $kind, array $members, bool $dry_run = false, string $origin = GroupMeta::ORIGIN_HUMAN ): array {
		$objects   = array();
		$requested = array();
		$editions  = array();
		$groups    = array();

		foreach ( $members as $entry ) {
			$item = $this->members->objects()->get( new ObjectRef( $kind, (int) $entry['id'] ) );
			$this->assignments->require_translatable( $item );

			$member = $this->members->of( $item );

			if ( isset( $entry['edition'] ) && '' !== $entry['edition'] ) {
				$editions[ $item->ref->key() ] = $this->assignments->check( $item, $entry['edition'] )->id;
			}

			if ( null !== $member->group && ! isset( $groups[ $member->group ] ) ) {
				$groups[ $member->group ] = $this->members->in_group( $kind, $member->group );
			}

			$objects[ $item->ref->key() ] = $item;
			$requested[]                  = $member;
		}

		$this->policy->require_link( $actor, array_map( static fn ( Member $member ): ObjectRef => $member->ref, $requested ) );

		$plan    = GroupRules::plan_link( $requested, $editions, $groups, $this->registry->main()->id );
		$changed = array() !== $plan['joins'] || array() !== $plan['assignments'];

		$moves = array_map(
			static fn ( array $assignment ): array => array(
				'item'    => $objects[ $assignment['ref']->key() ],
				'edition' => $assignment['to'],
			),
			$plan['assignments']
		);

		$this->assignments->refuse_collisions( $moves );

		$fields  = $this->assignments->site_part_changes( $moves );
		$group   = $plan['group'];
		$waiting = array();

		// A term that joins a language gives itself to the posts of that language waiting for a term of the group.
		if ( ObjectRef::TERM === $kind && $dry_run && $changed ) {
			$waiting = $this->settle_waiting( $plan, true );
		}

		if ( ! $dry_run && $changed ) {
			foreach ( $plan['assignments'] as $assignment ) {
				$this->assignments->apply( $actor, $objects[ $assignment['ref']->key() ], $this->registry->get( $assignment['to'] ), $assignment['from'], $fields[ $assignment['ref']->key() ] ?? array() );
			}

			$group ??= Ulid::generate()->to_string();

			foreach ( $plan['joins'] as $join ) {
				$is_translation = GroupMeta::ROLE_TRANSLATION === $join['role'];
				GroupMeta::write( $join['ref'], $group, $join['role'], $join['source_id'], $is_translation ? $origin : null );
				$this->assignments->ensure_assigned( $objects[ $join['ref']->key() ] );
				$this->index->sync( $objects[ $join['ref']->key() ] );
			}

			// The original now has a version in each member's language, so it is no longer left untranslated there.
			// A joining page that was left out of a market keeps the whole group out of it, so its mark moves to the original.
			foreach ( $plan['members'] as $original ) {
				if ( GroupMeta::ROLE_ORIGINAL !== $original['role'] ) {
					continue;
				}

				$others = array();

				foreach ( $plan['members'] as $other ) {
					if ( GroupMeta::ROLE_ORIGINAL !== $other['role'] ) {
						LeftUntranslated::clear( $original['ref'], $other['edition'] );
						$others[] = $other['ref'];
					}
				}

				MarketPages::gather_marks( $original['ref'], $others );
			}

			foreach ( $requested as $member ) {
				if ( $member->is_market_only() ) {
					( new LinkIndex() )->role_changed( $member->ref );
				}
			}

			if ( ObjectRef::TERM === $kind ) {
				$waiting = $this->settle_waiting( $plan, false );
			}

			$this->activity->record(
				$actor,
				'linked',
				sprintf(
					/* translators: %s: List of posts or terms with their languages, such as "the page "Contact" (English) and the page "Kontakt" (German)". */
					__( 'Linked %s as translations of each other.', 'sitechorus' ),
					wp_sprintf_l( '%l', array_map( fn ( array $member ): string => $this->describe( $member['ref'], $member['edition'] ), $plan['members'] ) )
				),
				$requested[0]->ref,
				'',
				$group,
				array( 'members' => $this->members_data( $plan['members'] ) )
			);
		}//end if

		return array(
			'action'      => 'link',
			'dry_run'     => $dry_run,
			'changed'     => $changed,
			'group'       => $group,
			'new_group'   => null === $plan['group'],
			'members'     => array_map(
				fn ( array $member ): array => $this->named( $actor, $member['ref'], $objects ) + array(
					'edition'   => $member['edition'],
					'role'      => $member['role'],
					'source_id' => $member['source_id'],
				),
				$plan['members']
			),
			'assignments' => array_map(
				fn ( array $assignment ): array => $this->named( $actor, $assignment['ref'], $objects ) + array(
					'from' => $assignment['from'],
					'to'   => $assignment['to'],
				) + EditionAssignments::new_slug( $fields[ $assignment['ref']->key() ] ?? array() ),
				$plan['assignments']
			),
			'summary'     => $this->link_summary( $plan, $objects, $changed, $dry_run, $waiting, self::kept_in_one_language( $requested ) ),
		);
	}

	/**
	 * The languages of the members that were kept only in their own
	 * language until this link gives them versions.
	 *
	 * @param Member[] $requested The members as they were before the link.
	 * @phpstan-param list<Member> $requested
	 * @return list<string> Edition IDs.
	 */
	private static function kept_in_one_language( array $requested ): array {
		$kept = array_filter( $requested, static fn ( Member $member ): bool => $member->is_market_only() );

		return array_values( array_map( static fn ( Member $member ): string => $member->edition, $kept ) );
	}

	/**
	 * Give each term that joins a group to the posts of its language that
	 * wait for a term of the group (`WaitingTerms`), or on a dry run count
	 * them.
	 *
	 * @param array $plan    The planned link.
	 * @phpstan-param array{group:?string,members:list<array{ref:ObjectRef,edition:string,role:string,source_id:?int}>,joins:list<array{ref:ObjectRef,role:string,source_id:?int}>,assignments:list<array{ref:ObjectRef,from:string,to:string}>} $plan
	 * @param bool  $dry_run Only count.
	 * @return list<array{term:int,edition:string,posts:int}> The joining terms that settle posts.
	 */
	private function settle_waiting( array $plan, bool $dry_run ): array {
		$waiting  = new WaitingTerms( $this->members );
		$editions = array();
		$settled  = array();

		foreach ( $plan['members'] as $member ) {
			$editions[ $member['ref']->id ] = $member['edition'];
		}

		foreach ( $plan['joins'] as $join ) {
			$id   = $join['ref']->id;
			$term = get_term( $id );

			if ( ! $term instanceof WP_Term || ! isset( $editions[ $id ] ) ) {
				continue;
			}

			$posts = $waiting->settle( $id, $term->taxonomy, $editions[ $id ], array_values( array_diff( array_keys( $editions ), array( $id ) ) ), $dry_run );

			if ( $posts > 0 ) {
				$settled[] = array(
					'term'    => $id,
					'edition' => $editions[ $id ],
					'posts'   => $posts,
				);
			}
		}

		return $settled;
	}

	/**
	 * What a link does, or did, in sentences, for the dry run and the real
	 * call alike: the members with their languages and the moves to
	 * another language first, that texts and publication states stay, that
	 * addresses stay when no member moves (linking never changes a slug: a
	 * move that would give two objects one address is refused), and for
	 * each page or post that joins as a published translation without a
	 * record of which version of its original it matches, that it is Not
	 * checked yet, and that until then a change of the original does not
	 * mark it as outdated. A term with a translation is up to date and an
	 * unpublished page is a draft, so neither gets that sentence. It says
	 * what the group does for the language switcher and the language links
	 * for search engines. A term that joins a language and settles posts
	 * waiting for a term of its group says how many got it (or would get
	 * it). A post that was kept only in its own language says that this
	 * ended.
	 *
	 * @param array                       $plan    The planned link.
	 * @phpstan-param array{group:?string,members:list<array{ref:ObjectRef,edition:string,role:string,source_id:?int}>,joins:list<array{ref:ObjectRef,role:string,source_id:?int}>,assignments:list<array{ref:ObjectRef,from:string,to:string}>} $plan
	 * @param array<string,ContentObject> $objects The requested objects by key.
	 * @param bool                        $changed Whether the link changes something.
	 * @param bool                        $dry_run Whether it is a dry run.
	 * @param array                       $waiting The joining terms that settle waiting posts.
	 * @phpstan-param list<array{term:int,edition:string,posts:int}> $waiting
	 * @param array                       $kept    Languages of the members kept only in their own language until now.
	 * @phpstan-param list<string> $kept
	 * @return list<string>
	 */
	private function link_summary( array $plan, array $objects, bool $changed, bool $dry_run, array $waiting = array(), array $kept = array() ): array {
		if ( ! $changed ) {
			return array( $dry_run ? __( 'Nothing would change.', 'sitechorus' ) : __( 'Nothing changed.', 'sitechorus' ) );
		}

		$names = array_map(
			/* translators: 1: Title in quotes, such as ""Contact"", 2: Language name. */
			static fn ( array $member ): string => sprintf( __( '%1$s (%2$s)', 'sitechorus' ), Labels::title( $member['ref'] ), Labels::language( $member['edition'] ) ),
			$plan['members']
		);
		$lines = array(
			$dry_run
				/* translators: %s: Objects, such as ""Contact" (English), "Kontakt" (German)". */
				? sprintf( __( 'Link these as translations of each other: %s.', 'sitechorus' ), implode( ', ', $names ) )
				/* translators: %s: List of posts or terms with their languages, such as "the page "Contact" (English) and the page "Kontakt" (German)". */
				: sprintf( __( 'Linked %s as translations of each other.', 'sitechorus' ), wp_sprintf_l( '%l', $names ) ),
		);

		foreach ( $plan['assignments'] as $assignment ) {
			$lines[] = $dry_run
				/* translators: 1: Title in quotes, such as ""Kontakt"", 2: Language name, 3: Language name. */
				? sprintf( __( 'Move %1$s from %2$s to %3$s first.', 'sitechorus' ), Labels::title( $assignment['ref'] ), Labels::language( $assignment['from'] ), Labels::language( $assignment['to'] ) )
				/* translators: 1: Title in quotes, such as ""Kontakt"", 2: Language name, 3: Language name. */
				: sprintf( __( 'Moved %1$s from %2$s to %3$s first.', 'sitechorus' ), Labels::title( $assignment['ref'] ), Labels::language( $assignment['from'] ), Labels::language( $assignment['to'] ) );
		}

		$lines[] = $dry_run ? __( 'Their texts and publication states stay as they are.', 'sitechorus' ) : __( 'Their texts and publication states did not change.', 'sitechorus' );

		if ( array() === $plan['assignments'] ) {
			$lines[] = $dry_run ? __( 'Their addresses stay as they are.', 'sitechorus' ) : __( 'Their addresses did not change.', 'sitechorus' );
		}

		// What the group does for visitors and search engines (`Switcher\Targets`, `Seo\Hreflang`).
		$lines[] = $dry_run
			? __( 'The language switcher will lead from each of them to the others where they are published and their language is live. The language links for search engines will do the same for the pages they may index.', 'sitechorus' )
			: __( 'The language switcher now leads from each of them to the others where they are published and their language is live. The language links for search engines do the same for the pages they may index.', 'sitechorus' );

		foreach ( $this->joining_not_checked( $plan, $objects ) as $join ) {
			/* translators: 1: Title of the original in quotes, such as ""Our team"", 2: Title of the translation in quotes, such as ""Unser Team"". */
			$lines[] = sprintf( __( 'SiteChorus has no record yet of which version of %1$s %2$s matches, so it is Not checked yet until someone marks it as up to date. Until then, a change of the original does not mark it as outdated.', 'sitechorus' ), Labels::title( ObjectRef::post( (int) $join['source_id'] ) ), Labels::title( $join['ref'] ) );
		}

		foreach ( $waiting as $settled ) {
			$lines[] = WaitingTerms::named_sentence( $settled['term'], $settled['posts'], $settled['edition'], ! $dry_run );
		}

		foreach ( $kept as $edition ) {
			$lines[] = PostRoles::versions_sentence( $edition, ! $dry_run );
		}

		return $lines;
	}

	/**
	 * The pages and posts that join a group as translations and are Not
	 * checked yet afterwards: published, and without a record of the
	 * version of their original they match. Linking writes no such record,
	 * so the dry run and the real call give the same answer.
	 *
	 * @param array                       $plan    The planned link.
	 * @phpstan-param array{group:?string,members:list<array{ref:ObjectRef,edition:string,role:string,source_id:?int}>,joins:list<array{ref:ObjectRef,role:string,source_id:?int}>,assignments:list<array{ref:ObjectRef,from:string,to:string}>} $plan
	 * @param array<string,ContentObject> $objects The requested objects by key.
	 * @return list<array{ref:ObjectRef,role:string,source_id:?int}>
	 */
	private function joining_not_checked( array $plan, array $objects ): array {
		$joins = array_values(
			array_filter(
				$plan['joins'],
				static fn ( array $join ): bool => GroupMeta::ROLE_TRANSLATION === $join['role'] && null !== $join['source_id'] && $join['ref']->is_post() && true === ( $objects[ $join['ref']->key() ] ?? null )?->is_published()
			)
		);

		if ( array() === $joins ) {
			return array();
		}

		$records = ( $this->tracking ?? new Tracking() )->records()->for_targets( array_map( static fn ( array $join ): int => $join['ref']->id, $joins ) );

		return array_values(
			array_filter(
				$joins,
				static function ( array $join ) use ( $records ): bool {
					$record = $records[ $join['ref']->id ] ?? null;

					return null === $record || ! $record->has_baseline() || $record->source_id !== $join['source_id'];
				}
			)
		);
	}

	/**
	 * An object of a link's answer: its kind and ID, its post type or
	 * taxonomy, and its title or name, null when the caller may not read it
	 * or it no longer exists.
	 *
	 * @param Actor                       $actor   Who links.
	 * @param ObjectRef                   $ref     Object.
	 * @param array<string,ContentObject> $objects The requested objects by key.
	 * @return array{kind:string,id:int,type:string|null,title:string|null}
	 */
	private function named( Actor $actor, ObjectRef $ref, array $objects ): array {
		$item = $objects[ $ref->key() ] ?? $this->members->objects()->find( $ref );

		return $ref->to_array() + array(
			'type'  => $item?->type,
			'title' => null !== $item && $this->policy->can_read( $actor, $item ) ? Labels::plain_title( $item ) : null,
		);
	}

	/**
	 * Take a post or term out of its group.
	 *
	 * @param Actor       $actor   Actor.
	 * @param ObjectRef   $ref     Object.
	 * @param bool        $dry_run Only report.
	 * @param string|null $group   Group the caller expects the object in; refused when it is in another one or none.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},group:string,dissolved:bool,original:?array{kind:string,id:int},cleared:list<array{kind:string,id:int}>,updates:list<array<string,mixed>>,summary:list<string>}
	 * @throws ServiceError When the object is not a member of the expected group.
	 */
	public function unlink( Actor $actor, ObjectRef $ref, bool $dry_run = false, ?string $group = null ): array {
		$item   = $this->members->objects()->get( $ref );
		$member = $this->members->of( $item );

		$this->policy->require_unlink( $actor, $ref );

		if ( null !== $group && $group !== $member->group ) {
			$refusal = ServiceError::not_found(
				'sitechorus_not_in_group',
				/* translators: %s: Object, such as "post 12". */
				sprintf( __( '%s is not a member of this group of translations.', 'sitechorus' ), ucfirst( $ref->label() ) ),
				$ref->to_array() + array( 'group' => $group )
			);
			throw $refusal;
		}

		$plan = GroupRules::plan_unlink( $member, $this->members->group_of( $member ), $this->registry->main()->id );

		if ( ! $dry_run ) {
			$this->apply_unlink( $actor, $member, $plan );
		}

		return array(
			'action'    => 'unlink',
			'dry_run'   => $dry_run,
			'changed'   => true,
			'object'    => $ref->to_array(),
			'group'     => (string) $member->group,
			'dissolved' => $plan['dissolved'],
			'original'  => $plan['original']?->to_array(),
			'cleared'   => array_map( static fn ( ObjectRef $cleared ): array => $cleared->to_array(), $plan['cleared'] ),
			'updates'   => array_map(
				static fn ( array $update ): array => $update['ref']->to_array() + array(
					'role'      => $update['role'],
					'source_id' => $update['source_id'],
				),
				$plan['updates']
			),
			'summary'   => self::unlink_summary( $ref, $plan['dissolved'], ! $dry_run ),
		);
	}

	/**
	 * What taking an object out of its translations did, or for a dry run
	 * would do, in sentences.
	 *
	 * @param ObjectRef $ref       The object.
	 * @param bool      $dissolved Whether no translations are left, so the group ends.
	 * @param bool      $done      Whether it was unlinked (the real call).
	 * @return list<string>
	 */
	private static function unlink_summary( ObjectRef $ref, bool $dissolved, bool $done ): array {
		$lines = array(
			$done
				/* translators: %s: Title in quotes, such as ""Kontakt"". */
				? sprintf( __( 'Took %s out of its translations. It kept its language.', 'sitechorus' ), Labels::title( $ref ) )
				/* translators: %s: Title in quotes, such as ""Kontakt"". */
				: sprintf( __( 'Take %s out of its translations. Its language stays.', 'sitechorus' ), Labels::title( $ref ) ),
		);

		if ( $dissolved ) {
			$lines[] = $done ? __( 'No translations were left, so the group ended.', 'sitechorus' ) : __( 'No translations are left, so the group ends.', 'sitechorus' );
		}

		return $lines;
	}

	/**
	 * Take a member out of its group without permission checks, for flows
	 * that already checked them (deleting an edition) or that WordPress
	 * started (deleting a post or term). Does nothing when it is not in a group.
	 *
	 * @param Actor  $actor  Actor recorded in the activity.
	 * @param Member $member Member.
	 * @return bool Whether it was in a group.
	 */
	public function leave( Actor $actor, Member $member ): bool {
		if ( null === $member->group ) {
			return false;
		}

		$plan = GroupRules::plan_unlink( $member, $this->members->group_of( $member ), $this->registry->main()->id );
		$this->apply_unlink( $actor, $member, $plan );

		return true;
	}

	/**
	 * Add a new copy to its source's group, forming a group when the source
	 * has none. A source kept only in its own language becomes the original
	 * of the new group, which ends that.
	 *
	 * @param Actor                $actor  Actor.
	 * @param ContentObject        $source Source.
	 * @param ContentObject        $copy   Copy, already in its edition.
	 * @param string               $origin How the copy was made.
	 * @param array<string,string> $meta   More meta of the copy written with its group meta, such as a run's receipt.
	 * @param string               $role   The copy's role: a translation, or an adapted version.
	 * @return string Group ID.
	 */
	public function add_copy( Actor $actor, ContentObject $source, ContentObject $copy, string $origin = GroupMeta::ORIGIN_HUMAN, array $meta = array(), string $role = GroupMeta::ROLE_TRANSLATION ): string {
		$member  = $this->members->of( $source );
		$current = $this->members->group_of( $member );

		if ( null !== $member->group && count( $current ) > 1 ) {
			$group = $member->group;
		} else {
			$group = Ulid::generate()->to_string();
			GroupMeta::write( $source->ref, $group, GroupMeta::ROLE_ORIGINAL, null );
			$this->assignments->ensure_assigned( $source );
			$this->index->sync( $source );
		}

		GroupMeta::write( $copy->ref, $group, $role, $source->ref->id, $origin );

		foreach ( $meta as $key => $value ) {
			update_metadata( $copy->ref->kind, $copy->ref->id, $key, $value );
		}

		$this->index->sync( $copy );

		// Translating an item on purpose takes back leaving it untranslated in that language.
		$edition = $this->members->edition_of( $copy );

		LeftUntranslated::clear( $source->ref, $edition );

		foreach ( $current as $other ) {
			if ( $other->is_original() ) {
				LeftUntranslated::clear( $other->ref, $edition );
			}
		}

		if ( $member->is_market_only() ) {
			( new LinkIndex() )->role_changed( $source->ref );
		}

		return $group;
	}

	/**
	 * Apply an unlink plan.
	 *
	 * @param Actor                                                                                                                           $actor  Actor.
	 * @param Member                                                                                                                          $member Leaving member.
	 * @param array{dissolved:bool,cleared:list<ObjectRef>,updates:list<array{ref:ObjectRef,role:string,source_id:?int}>,original:?ObjectRef} $plan   Plan.
	 */
	private function apply_unlink( Actor $actor, Member $member, array $plan ): void {
		$group = (string) $member->group;

		foreach ( $plan['cleared'] as $ref ) {
			GroupMeta::clear( $ref );
			$this->sync( $ref );
		}

		foreach ( $plan['updates'] as $update ) {
			GroupMeta::write( $update['ref'], $group, $update['role'], $update['source_id'] );
			$this->sync( $update['ref'] );
		}

		$this->follow_sources( $plan );

		// Left out of a market with its group, a page stays out on its own and under the group's next original.
		MarketPages::share_marks( array_values( array_filter( array( ...$plan['cleared'], $plan['original'] ) ) ) );

		if ( $plan['dissolved'] ) {
			$message = sprintf(
				/* translators: %s: Post or term, such as "the page "Contact"". */
				__( 'Unlinked %s from its translations. No translations were left, so the group was removed.', 'sitechorus' ),
				Labels::object( $member->ref )
			);
		} elseif ( null !== $plan['original'] && $member->is_original() ) {
			$message = sprintf(
				/* translators: 1: Post or term, such as "the page "Contact"", 2: Post or term that is now the original. */
				__( 'Unlinked %1$s from its translations. %2$s is now the original.', 'sitechorus' ),
				Labels::object( $member->ref ),
				ucfirst( Labels::object( $plan['original'] ) )
			);
		} else {
			$message = sprintf(
				/* translators: %s: Post or term, such as "the page "Contact"". */
				__( 'Unlinked %s from its translations.', 'sitechorus' ),
				Labels::object( $member->ref )
			);
		}

		$this->activity->record(
			$actor,
			'unlinked',
			$message,
			$member->ref,
			$member->edition,
			$group,
			array(
				'dissolved' => $plan['dissolved'],
				'original'  => $plan['original']?->to_array(),
			)
		);
	}

	/**
	 * Keep tracking in step with an unlink: translations that left stop being
	 * tracked, and translations whose source was repointed track the new one
	 * from scratch, because a baseline of another post means nothing for it.
	 *
	 * @param array{dissolved:bool,cleared:list<ObjectRef>,updates:list<array{ref:ObjectRef,role:string,source_id:?int}>,original:?ObjectRef} $plan Plan.
	 */
	private function follow_sources( array $plan ): void {
		$tracking = $this->tracking ?? new Tracking();

		foreach ( $plan['cleared'] as $ref ) {
			if ( $ref->is_post() ) {
				$tracking->forget( $ref->id );
			}
		}

		foreach ( $plan['updates'] as $update ) {
			if ( ! $update['ref']->is_post() ) {
				continue;
			}

			if ( null === $update['source_id'] ) {
				$tracking->forget( $update['ref']->id );
				continue;
			}

			$record = $tracking->record( $update['ref']->id );

			if ( null !== $record && $record->source_id !== $update['source_id'] ) {
				$tracking->retarget( $record, $update['source_id'] );
			}
		}
	}

	/**
	 * Update an object's index row, when it still exists.
	 *
	 * @param ObjectRef $ref Object.
	 */
	private function sync( ObjectRef $ref ): void {
		$item = $this->members->objects()->find( $ref );

		if ( null !== $item ) {
			$this->index->sync( $item );
		}
	}

	/**
	 * "the page "Contact" (English)".
	 *
	 * @param ObjectRef $ref     Object.
	 * @param string    $edition Edition ID.
	 * @return string
	 */
	private function describe( ObjectRef $ref, string $edition ): string {
		return sprintf( '%s (%s)', Labels::object( $ref ), $this->registry->find( $edition )->name ?? $edition );
	}

	/**
	 * Planned members as plain data.
	 *
	 * @param list<array{ref:ObjectRef,edition:string,role:string,source_id:?int}> $members Members.
	 * @return list<array<string,mixed>>
	 */
	private function members_data( array $members ): array {
		return array_map(
			static fn ( array $member ): array => $member['ref']->to_array() + array(
				'edition'   => $member['edition'],
				'role'      => $member['role'],
				'source_id' => $member['source_id'],
			),
			$members
		);
	}
}
