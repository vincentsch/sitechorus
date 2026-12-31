<?php
/**
 * What a post is among its versions.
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
use SiteChorus\Storage\RecordsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Tracking;

/**
 * Changes a post's role on purpose, as `POST /content/post/{id}/role`,
 * `wp sitechorus set-role` and the admin do:
 *
 * - a version made from another post is a `translation`, which runs and
 *   automatic updates keep in step, or an adapted version (`adaptation`),
 *   whose text differs on purpose and which only people change. Its
 *   tracking, its texts and the locks of the parts edited by hand stay
 *   when the role changes, so a former adapted version is brought up to
 *   date by the next run of the post it was made from like any
 *   translation. German (Austria)'s is often made from the German
 *   translation of an English page: a run of the English one then leaves it
 *   out (`Jobs\IndirectTranslations`), and the summary says so. Only its
 *   open decisions are counted anew: an adapted version has none, as no
 *   update waits for them;
 * - a post outside any group is kept only in its own language
 *   (`market_only`: "Only in German (Austria)"), or not (null). Other
 *   languages then neither miss it nor show it (`LeftUntranslated`,
 *   `Markets\MarketPages`). Any path that gives it a version ends this:
 *   linking and copying write the normal roles.
 */
final class PostRoles {

	/**
	 * The roles a request can ask for; null ends `market_only`.
	 */
	public const CHANGEABLE = array( GroupMeta::ROLE_TRANSLATION, GroupMeta::ROLE_ADAPTATION, GroupMeta::ROLE_MARKET_ONLY );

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
	 * Index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param Members|null         $members  Member loader.
	 * @param Index|null           $index    Index.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?Index $index = null, ?Policy $policy = null, ?ActivityLog $activity = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->members  = $members ?? new Members( null, null, $this->registry );
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
		$this->index    = $index ?? new Index( null, null, null, $this->policy, $this->activity );
	}

	/**
	 * Change a post's role.
	 *
	 * @param Actor       $actor   Actor.
	 * @param ObjectRef   $ref     The post.
	 * @param string|null $role    `translation` or `adaptation` for a version, `market_only` for a post without versions, null to end that.
	 * @param bool        $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},edition:string,role:string|null,previous_role:string|null,status:string|null,summary:list<string>}
	 * @throws ServiceError When the post or the permission does not allow it.
	 */
	public function set( Actor $actor, ObjectRef $ref, ?string $role, bool $dry_run = false ): array {
		if ( ! $ref->is_post() ) {
			$refusal = ServiceError::refused( 'sitechorus_posts_only', __( 'Categories, tags and other terms have no adapted versions and are not kept in one language. Name a page or post.', 'sitechorus' ), $ref->to_array() );
			throw $refusal;
		}

		if ( null !== $role && ! in_array( $role, self::CHANGEABLE, true ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'A role is "translation", "adaptation" or "market_only", or empty to end "market_only".', 'sitechorus' ),
				array( 'params' => array( 'role' => __( 'Use translation, adaptation or market_only, or leave it empty.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$item = $this->members->objects()->get( $ref );

		$this->policy->require_change_role( $actor, $ref );
		( new EditionAssignments( $this->registry, $this->members ) )->require_translatable( $item );

		$member = $this->members->of( $item );
		$others = array_values( array_filter( $this->members->group_of( $member ), static fn ( Member $other ): bool => ! $other->ref->equals( $ref ) ) );

		if ( GroupMeta::is_version( $role ) ) {
			if ( array() === $others || $member->is_original() || null === $member->source_id ) {
				$refusal = ServiceError::refused(
					'sitechorus_not_a_translation',
					/* translators: %s: Post, such as "The page "Contact"". */
					sprintf( __( '%s is not a translation of another post. Only a version made from another post can be an adapted version or a translation of it.', 'sitechorus' ), ucfirst( Labels::object( $ref ) ) ),
					$ref->to_array() + array( 'post' => $ref->id )
				);
				throw $refusal;
			}

			return $this->change( $actor, $item, $member, $member->role, $role, $dry_run );
		}

		if ( array() !== $others ) {
			if ( null === $role ) {
				// Its versions ended it already, so there is nothing left to end.
				$report              = $this->change( $actor, $item, $member, $member->role, $member->role, $dry_run );
				$report['summary'][] = __( 'It has versions in other languages, so it is not kept only in its own.', 'sitechorus' );

				return $report;
			}

			$refusal = ServiceError::refused(
				'sitechorus_has_versions',
				/* translators: %s: Post, such as "The page "Contact"". */
				sprintf( __( '%s has versions in other languages. Unlink them first, or leave it out of single languages instead.', 'sitechorus' ), ucfirst( Labels::object( $ref ) ) ),
				$ref->to_array() + array(
					'group'    => $member->group,
					'versions' => array_map( static fn ( Member $other ): array => $other->ref->to_array() + array( 'edition' => $other->edition ), $others ),
				)
			);
			throw $refusal;
		}

		return $this->change( $actor, $item, $member, GroupMeta::ROLE_MARKET_ONLY === $member->role ? $member->role : null, $role, $dry_run );
	}

	/**
	 * The change of role a post offers on the screens: a translation can
	 * become an adapted version and the other way round, and a post without
	 * versions can be kept only in its own language and set free again.
	 * Null for an original with versions, which has none to choose.
	 *
	 * @param string|null $role     Its role in its group, or `market_only`.
	 * @param bool        $versions Whether it has versions in other languages.
	 * @return array{role:?string}|null The role to ask for; null in it ends `market_only`.
	 */
	public static function offered( ?string $role, bool $versions ): ?array {
		if ( ! $versions ) {
			return array( 'role' => GroupMeta::ROLE_MARKET_ONLY === $role ? null : GroupMeta::ROLE_MARKET_ONLY );
		}

		return match ( $role ) {
			GroupMeta::ROLE_TRANSLATION => array( 'role' => GroupMeta::ROLE_ADAPTATION ),
			GroupMeta::ROLE_ADAPTATION  => array( 'role' => GroupMeta::ROLE_TRANSLATION ),
			default                     => null,
		};
	}

	/**
	 * What a post is now, in the sentences of the change that made it so,
	 * for a notice away from the post: each names the post it is about.
	 *
	 * @param ObjectRef $ref The post.
	 * @return list<string> Empty when it no longer exists.
	 */
	public function outcome( ObjectRef $ref ): array {
		$item = $this->members->objects()->find( $ref );

		if ( null === $item ) {
			return array();
		}

		$member = $this->members->of( $item );
		$role   = GroupMeta::ROLE_ORIGINAL === $member->role ? null : $member->role;
		$lines  = $this->summary( $member, $role, true );

		if ( GroupMeta::ROLE_TRANSLATION === $role ) {
			$lines[0] = $this->activity_sentence( $member, $role );
		}

		return $lines;
	}

	/**
	 * Write a role that was checked, record it and report it.
	 *
	 * @param Actor         $actor    Actor.
	 * @param ContentObject $item     The post.
	 * @param Member        $member   The post as a member.
	 * @param string|null   $previous Its role until now.
	 * @param string|null   $role     Its new role.
	 * @param bool          $dry_run  Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},edition:string,role:string|null,previous_role:string|null,status:string|null,summary:list<string>}
	 */
	private function change( Actor $actor, ContentObject $item, Member $member, ?string $previous, ?string $role, bool $dry_run ): array {
		$ref     = $item->ref;
		$changed = $previous !== $role;
		$version = GroupMeta::is_version( $role );

		if ( $changed && ! $dry_run ) {
			if ( ! $version && null !== $member->group ) {
				// A group with no other member left is no group.
				GroupMeta::clear( $ref );
			}

			GroupMeta::write_role( $ref, $role );
			$this->index->sync( $item );

			// The groups this request loaded carry the role as it was.
			Counterparts::forget();
			MarketPages::forget();

			if ( $version ) {
				self::recount( $ref );
			}

			if ( in_array( GroupMeta::ROLE_MARKET_ONLY, array( $previous, $role ), true ) ) {
				( new LinkIndex() )->role_changed( $ref );
			}

			$this->activity->record(
				$actor,
				'role_changed',
				$this->activity_sentence( $member, $role ),
				$ref,
				$member->edition,
				(string) $member->group,
				array(
					'role'          => $role,
					'previous_role' => $previous,
				)
			);
		}//end if

		return array(
			'action'        => 'change_role',
			'dry_run'       => $dry_run,
			'changed'       => $changed,
			'object'        => $ref->to_array(),
			'edition'       => $member->edition,
			'role'          => $role,
			'previous_role' => $previous,
			'status'        => $version ? TranslationState::status_of( $member, ( new RecordsTable() )->for_targets( array( $ref->id ) )[ $ref->id ] ?? null ) : null,
			'summary'       => $changed ? $this->summary( $member, $role, ! $dry_run ) : array( $dry_run ? __( 'Nothing would change.', 'sitechorus' ) : __( 'Nothing changed.', 'sitechorus' ) ),
		);
	}

	/**
	 * Store where a version stands under its new role: the open decisions
	 * in its record come and go with it. A version whose format cannot be
	 * read now keeps the state it has.
	 *
	 * @param ObjectRef $ref The version.
	 */
	private static function recount( ObjectRef $ref ): void {
		$tracking = new Tracking();
		$record   = $tracking->record( $ref->id );

		if ( null === $record ) {
			return;
		}

		try {
			$tracking->refresh( $record, null, true );
		} catch ( ServiceError $error ) {
			unset( $error );
		}
	}

	/**
	 * What updates a translation from now on. One made from another
	 * translation follows that page, so runs of the original leave it out.
	 *
	 * @param Member $member The translation as a member.
	 * @param bool   $done   Whether its role was changed (the real call).
	 * @return string
	 */
	private function updates_sentence( Member $member, bool $done ): string {
		$item   = null === $member->source_id ? null : $this->members->objects()->find( ObjectRef::post( $member->source_id ) );
		$source = null === $item ? null : $this->members->of( $item );

		if ( null === $source || $source->is_original() ) {
			return $done
				? __( 'Runs and automatic updates update it from now on; parts edited by hand stay as they are.', 'sitechorus' )
				: __( 'Runs and automatic updates would update it from then on; parts edited by hand stay as they are.', 'sitechorus' );
		}

		return sprintf(
			$done
				/* translators: %s: Language of the page it was made from, such as "German". */
				? __( 'It was made from the %s page. Runs of that page update it from now on, and automatic updates do when someone edits that page. Runs of the original leave it out. Parts edited by hand stay as they are.', 'sitechorus' )
				/* translators: %s: Language of the page it was made from, such as "German". */
				: __( 'It was made from the %s page. Runs of that page would update it from then on, and automatic updates would when someone edits that page. Runs of the original would leave it out. Parts edited by hand stay as they are.', 'sitechorus' ),
			Labels::language( $source->edition )
		);
	}

	/**
	 * What a change of role did, or for a dry run would do, in sentences.
	 *
	 * @param Member      $member The post as a member.
	 * @param string|null $role   Its new role.
	 * @param bool        $done   Whether it was changed (the real call).
	 * @return list<string>
	 */
	private function summary( Member $member, ?string $role, bool $done ): array {
		$language = Labels::language( $member->edition );
		$title    = Labels::title( $member->ref );

		return match ( $role ) {
			GroupMeta::ROLE_ADAPTATION => array(
				$done
					/* translators: 1: Language name, such as "German (Austria)", 2: Title of the original in quotes, such as ""Coffee grinders"". */
					? sprintf( __( 'Made the %1$s version of %2$s an adapted version.', 'sitechorus' ), $language, $this->source_title( $member ) )
					/* translators: 1: Language name, such as "German (Austria)", 2: Title of the original in quotes, such as ""Coffee grinders"". */
					: sprintf( __( 'Make the %1$s version of %2$s an adapted version.', 'sitechorus' ), $language, $this->source_title( $member ) ),
				$done ? __( 'Runs no longer update it.', 'sitechorus' ) : __( 'Runs would no longer update it.', 'sitechorus' ),
			),
			GroupMeta::ROLE_TRANSLATION => array(
				$done ? __( 'Made it a translation again.', 'sitechorus' ) : __( 'Make it a translation again.', 'sitechorus' ),
				$this->updates_sentence( $member, $done ),
			),
			GroupMeta::ROLE_MARKET_ONLY => array(
				$done
					/* translators: 1: Title in quotes, such as ""Impressum"", 2: Language name, such as "German (Austria)". */
					? sprintf( __( '%1$s is only in %2$s now.', 'sitechorus' ), $title, $language )
					/* translators: 1: Title in quotes, such as ""Impressum"", 2: Language name, such as "German (Austria)". */
					: sprintf( __( 'Keep %1$s only in %2$s.', 'sitechorus' ), $title, $language ),
				$done
					? __( 'No other language counts it as missing or shows it, and runs leave it alone unless they name it.', 'sitechorus' )
					: __( 'No other language would count it as missing or show it, and runs would leave it alone unless they name it.', 'sitechorus' ),
			),
			default => array(
				$done
					/* translators: 1: Title in quotes, such as ""Impressum"", 2: Language name, such as "German (Austria)". */
					? sprintf( __( '%1$s is no longer only in %2$s.', 'sitechorus' ), $title, $language )
					/* translators: 1: Title in quotes, such as ""Impressum"", 2: Language name, such as "German (Austria)". */
					: sprintf( __( 'No longer keep %1$s only in %2$s.', 'sitechorus' ), $title, $language ),
				$done ? __( 'Other languages treat it like any other page again.', 'sitechorus' ) : __( 'Other languages would treat it like any other page again.', 'sitechorus' ),
			),
		};//end match
	}

	/**
	 * The Activity line of a change of role.
	 *
	 * @param Member      $member The post as a member.
	 * @param string|null $role   Its new role.
	 * @return string
	 */
	private function activity_sentence( Member $member, ?string $role ): string {
		$language = Labels::language( $member->edition );

		return match ( $role ) {
			/* translators: 1: Language name, such as "German (Austria)", 2: Title of the original in quotes, such as ""Coffee grinders"". */
			GroupMeta::ROLE_ADAPTATION => sprintf( __( 'Made the %1$s version of %2$s an adapted version.', 'sitechorus' ), $language, $this->source_title( $member ) ),
			/* translators: 1: Language name, such as "German (Austria)", 2: Title of the original in quotes, such as ""Coffee grinders"". */
			GroupMeta::ROLE_TRANSLATION => sprintf( __( 'Made the %1$s version of %2$s a translation again.', 'sitechorus' ), $language, $this->source_title( $member ) ),
			/* translators: 1: Post, such as "the page "Impressum"", 2: Language name, such as "German (Austria)". */
			GroupMeta::ROLE_MARKET_ONLY => sprintf( __( 'Kept %1$s only in %2$s.', 'sitechorus' ), Labels::object( $member->ref ), $language ),
			/* translators: 1: Post, such as "the page "Impressum"", 2: Language name, such as "German (Austria)". */
			default => sprintf( __( 'No longer keeps %1$s only in %2$s.', 'sitechorus' ), Labels::object( $member->ref ), $language ),
		};
	}

	/**
	 * The title of the post a version was made from, in quotes.
	 *
	 * @param Member $member The version.
	 * @return string
	 */
	private function source_title( Member $member ): string {
		return Labels::title( ObjectRef::post( $member->source_id ?? $member->ref->id ) );
	}

	/**
	 * The language a post is kept only in, or null when it is not. A path
	 * that gives a post a version ends this, so it asks before making it and
	 * says it with `versions_sentence()`.
	 *
	 * @param ObjectRef $ref Object.
	 * @return string|null Edition ID.
	 */
	public static function only_in( ObjectRef $ref ): ?string {
		if ( ! GroupMeta::is_market_only( $ref ) ) {
			return null;
		}

		$members = new Members();
		$item    = $members->objects()->find( $ref );

		return null === $item ? null : $members->edition_of( $item );
	}

	/**
	 * That a post was kept only in its own language until it got versions,
	 * for the answers of the paths that give it one: linking, copying,
	 * sending parts, and the notes of a run.
	 *
	 * @param string $edition The post's edition ID.
	 * @param bool   $done    Whether it has them now (the real call).
	 * @return string
	 */
	public static function versions_sentence( string $edition, bool $done ): string {
		return $done
			/* translators: %s: Language name, such as "German (Austria)". */
			? sprintf( __( 'It was only in %s; now it has versions.', 'sitechorus' ), Labels::language( $edition ) )
			/* translators: %s: Language name, such as "German (Austria)". */
			: sprintf( __( 'It is only in %s until now; this gives it versions.', 'sitechorus' ), Labels::language( $edition ) );
	}
}
