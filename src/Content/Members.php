<?php
/**
 * Loads group members.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Editions\EditionRegistry;

/**
 * Builds the members the group rules work on from posts, terms, their
 * edition and their group meta.
 */
final class Members {

	/**
	 * Object loader.
	 *
	 * @var ContentObjects
	 */
	private ContentObjects $objects;

	/**
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Create the loader.
	 *
	 * @param ContentObjects|null  $objects  Object loader.
	 * @param EditionTerms|null    $terms    Edition taxonomies.
	 * @param EditionRegistry|null $registry Editions.
	 */
	public function __construct( ?ContentObjects $objects = null, ?EditionTerms $terms = null, ?EditionRegistry $registry = null ) {
		$this->objects  = $objects ?? new ContentObjects();
		$this->terms    = $terms ?? new EditionTerms();
		$this->registry = $registry ?? new EditionRegistry();
	}

	/**
	 * Edition of an object. Objects without one yet belong to the main edition.
	 *
	 * @param ContentObject $item Object.
	 * @return string
	 */
	public function edition_of( ContentObject $item ): string {
		return $this->terms->edition_of( $item ) ?? $this->registry->main()->id;
	}

	/**
	 * An object as a member.
	 *
	 * @param ContentObject $item Object.
	 * @return Member
	 */
	public function of( ContentObject $item ): Member {
		$meta = GroupMeta::read( $item->ref );

		return new Member(
			$item->ref,
			$item->type,
			$this->edition_of( $item ),
			$meta['group'],
			$meta['role'],
			$meta['source_id'],
			$item->created,
			$item->is_published()
		);
	}

	/**
	 * Every member of a group.
	 *
	 * @param string $kind  `post` or `term`.
	 * @param string $group Group ID.
	 * @return list<Member>
	 */
	public function in_group( string $kind, string $group ): array {
		$members = array();

		foreach ( GroupMeta::member_ids( $kind, $group ) as $id ) {
			$item = $this->objects->find( new ObjectRef( $kind, $id ) );

			if ( null !== $item ) {
				$members[] = $this->of( $item );
			}
		}

		return $members;
	}

	/**
	 * Every member of a member's group, including itself; empty when it is not in one.
	 *
	 * @param Member $member Member.
	 * @return list<Member>
	 */
	public function group_of( Member $member ): array {
		return null === $member->group ? array() : $this->in_group( $member->ref->kind, $member->group );
	}

	/**
	 * The object loader.
	 *
	 * @return ContentObjects
	 */
	public function objects(): ContentObjects {
		return $this->objects;
	}
}
