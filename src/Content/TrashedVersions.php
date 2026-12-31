<?php
/**
 * Translations in the trash when a page is translated.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;

/**
 * A page or post translation whose post is in the trash does not count as
 * the page's version in that language when the page is translated.
 *
 * Paths that create a version (a run's item, a copy, the segments routes)
 * treat the language as missing and make a new translation. Once that is
 * saved and has joined the group, the trashed post leaves the
 * group through the unlink path (`TranslationGroups::unlink()`, with its
 * Activity line, also inside a run): it becomes an ordinary post of its
 * language and stays in the trash. Restoring it later gives a separate page
 * in that language, which a person may link again. This needs the right to
 * edit the trashed post (`Policy::require_replace_trashed()`), which a run
 * checks before it sends anything. Paths that only update (an automatic
 * update, translating again, a take) skip such a page with `update_note()`.
 * Terms have no trash, and an original in the trash is handled as any
 * original.
 *
 * An adapted version in the trash is not such a translation: it is still
 * the language's own version with its role, as a post kept only in its own
 * language stays that post. Nothing takes its place, unlinks it or writes
 * into it: no run, retry, automatic translation, copy or agent's parts.
 * Runs leave it to the person with the note of every adapted version, a
 * copy is refused with `sitechorus_edition_taken`, parts sent for it with
 * `sitechorus_adapted_version_in_trash` (`adapted_refusal()`), and it is
 * not counted as missing. The person decides: restoring it brings it back
 * as it was, and deleting it permanently makes the language free again.
 * What a person does to that post by name (marking it as up to date,
 * settling a decision, changing its role) is not a run and stays possible.
 */
final class TrashedVersions {

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Groups.
	 *
	 * @var TranslationGroups|null
	 */
	private ?TranslationGroups $groups;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the helper.
	 *
	 * @param Members|null           $members Member loader.
	 * @param TranslationGroups|null $groups  Groups, made when a version has to leave its group.
	 * @param Policy|null            $policy  Permission policy.
	 */
	public function __construct( ?Members $members = null, ?TranslationGroups $groups = null, ?Policy $policy = null ) {
		$this->members = $members ?? new Members();
		$this->groups  = $groups;
		$this->policy  = $policy ?? new Policy();
	}

	/**
	 * Whether a member is a page or post translation whose post is in the trash.
	 *
	 * @param Member|null $member Member, null for none.
	 * @return bool
	 */
	public static function in_trash( ?Member $member ): bool {
		return null !== $member && $member->ref->is_post() && ! $member->is_original() && ! self::keeps_its_place( $member ) && 'trash' === get_post_status( $member->ref->id );
	}

	/**
	 * Whether a member is an adapted version whose post is in the trash. It
	 * keeps its language: nothing is created in its place and nothing is
	 * written into it until a person restores it or deletes it permanently.
	 *
	 * @param Member|null $member Member, null for none.
	 * @return bool
	 */
	public static function adapted_in_trash( ?Member $member ): bool {
		return null !== $member && $member->ref->is_post() && $member->is_adaptation() && 'trash' === get_post_status( $member->ref->id );
	}

	/**
	 * Whether a member is a version whose post is in the trash, whatever
	 * its role: nothing public can lead to it, so it is nobody's parent and
	 * no link's target. An adapted version in the trash is one too, although
	 * it keeps its language (`in_trash()` is false for it).
	 *
	 * @param Member|null $member Member, null for none.
	 * @return bool
	 */
	public static function unusable( ?Member $member ): bool {
		return null !== $member && $member->ref->is_post() && ! $member->is_original() && 'trash' === get_post_status( $member->ref->id );
	}

	/**
	 * Whether a member keeps its place also in the trash: an adapted
	 * version, and a post kept only in its own language.
	 *
	 * @param Member $member Member.
	 * @return bool
	 */
	private static function keeps_its_place( Member $member ): bool {
		return $member->is_adaptation() || GroupMeta::ROLE_MARKET_ONLY === $member->role;
	}

	/**
	 * The refusal of parts sent for an adapted version in the trash:
	 * nothing is created in its place and nothing is written into it.
	 *
	 * @param Member $member The adapted version.
	 * @return ServiceError `sitechorus_adapted_version_in_trash`.
	 */
	public static function adapted_refusal( Member $member ): ServiceError {
		return ServiceError::refused(
			'sitechorus_adapted_version_in_trash',
			/* translators: %s: Language name, such as "German (Austria)". */
			sprintf( __( 'The adapted version in %s is in the trash, so nothing was changed. Restore it to change it, or delete it permanently to translate the page into that language.', 'sitechorus' ), Labels::language( $member->edition ) ),
			array(
				'post'    => $member->ref->id,
				'edition' => $member->edition,
			)
		);
	}

	/**
	 * The translation in the trash in an edition of a member's group, or
	 * null when there is none.
	 *
	 * @param Member $member  A member of the group, such as the original.
	 * @param string $edition Edition ID.
	 * @return Member|null
	 */
	public function find( Member $member, string $edition ): ?Member {
		foreach ( $this->members->group_of( $member ) as $other ) {
			if ( $edition === $other->edition && self::in_trash( $other ) ) {
				return $other;
			}
		}

		return null;
	}

	/**
	 * Make way for a new translation in an edition: the group's translation
	 * in the trash there leaves the group and stays in the trash. A dry run
	 * only finds it and checks that the person may replace it. Callers do
	 * that first, check that the edition is free without it
	 * (`GroupRules::check_edition_free()`), save the new translation and
	 * add it to the group, and make way last: a save WordPress refuses
	 * changes nothing, and the group stays, with its ID, even when the
	 * version in the trash was its only translation.
	 *
	 * @param Actor  $actor   Who translates.
	 * @param Member $member  A member of the group, such as the original.
	 * @param string $edition Edition of the new translation.
	 * @param bool   $dry_run Only check.
	 * @return Member|null The translation in the trash, null when there is none.
	 * @throws ServiceError When the person may not edit it.
	 */
	public function make_way( Actor $actor, Member $member, string $edition, bool $dry_run ): ?Member {
		$trashed = $this->find( $member, $edition );

		if ( null === $trashed ) {
			return null;
		}

		$this->policy->require_replace_trashed( $actor, $trashed->ref, $edition );

		$groups = $this->groups ?? new TranslationGroups( null, $this->members );

		// A run item leaves out the lines about the translations it writes; nothing else says this one.
		ActivityLog::with_translation_lines( static fn (): array => $groups->unlink( $actor, $trashed->ref, $dry_run, $trashed->group ) );

		return $trashed;
	}

	/**
	 * The note of a run item whose new translation took the place of a
	 * version in the trash: "The earlier English version was in the trash.
	 * It is no longer linked to this page and stays in the trash."
	 *
	 * @param string $edition   Edition ID.
	 * @param string $post_type The original's post type.
	 * @return string
	 */
	public static function replaced_note( string $edition, string $post_type ): string {
		$language = Labels::language( $edition );

		return 'page' === $post_type
			/* translators: %s: Language name, such as "English". */
			? sprintf( __( 'The earlier %s version was in the trash. It is no longer linked to this page and stays in the trash.', 'sitechorus' ), $language )
			/* translators: %s: Language name, such as "English". */
			: sprintf( __( 'The earlier %s version was in the trash. It is no longer linked to this post and stays in the trash.', 'sitechorus' ), $language );
	}

	/**
	 * The note of an item that only updates (an automatic update,
	 * translating again, a take) and skips a version in the trash: "The
	 * English version is in the trash. Restore it to update it, or translate
	 * the page to make a new one."
	 *
	 * @param string $edition   Edition ID.
	 * @param string $post_type The original's post type.
	 * @return string
	 */
	public static function update_note( string $edition, string $post_type ): string {
		$language = Labels::language( $edition );

		return 'page' === $post_type
			/* translators: %s: Language name, such as "English". */
			? sprintf( __( 'The %s version is in the trash. Restore it to update it, or translate the page to make a new one.', 'sitechorus' ), $language )
			/* translators: %s: Language name, such as "English". */
			: sprintf( __( 'The %s version is in the trash. Restore it to update it, or translate the post to make a new one.', 'sitechorus' ), $language );
	}

	/**
	 * The summary line of a copy or of parts that make a new translation in
	 * place of a version in the trash: "Unlinked the English version in the
	 * trash from "Contact". It stays in the trash."; a dry run says "Unlink …".
	 *
	 * @param string    $edition  Edition ID.
	 * @param ObjectRef $original The original.
	 * @param bool      $done     Whether it was unlinked (the real call).
	 * @return string
	 */
	public static function summary_sentence( string $edition, ObjectRef $original, bool $done ): string {
		return $done
			/* translators: 1: Language name, such as "English", 2: Title of the original in quotes, such as ""Contact"". */
			? sprintf( __( 'Unlinked the %1$s version in the trash from %2$s. It stays in the trash.', 'sitechorus' ), Labels::language( $edition ), Labels::title( $original ) )
			/* translators: 1: Language name, such as "English", 2: Title of the original in quotes, such as ""Contact"". */
			: sprintf( __( 'Unlink the %1$s version in the trash from %2$s. It stays in the trash.', 'sitechorus' ), Labels::language( $edition ), Labels::title( $original ) );
	}
}
