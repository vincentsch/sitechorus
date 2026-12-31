<?php
/**
 * A post or term as a group member.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

/**
 * What the group rules need to know about a post or term.
 */
final class Member {

	/**
	 * Create a member.
	 *
	 * @param ObjectRef   $ref       Object.
	 * @param string      $type      Post type or taxonomy.
	 * @param string      $edition   Edition ID (the main edition when not assigned yet).
	 * @param string|null $group     Group ID, null when not in a group.
	 * @param string|null $role      Role in the group.
	 * @param int|null    $source_id Object it was made from.
	 * @param string      $created   Sortable creation time; empty for terms.
	 * @param bool        $published Whether the object is published (always true for terms).
	 */
	public function __construct(
		public readonly ObjectRef $ref,
		public readonly string $type,
		public readonly string $edition,
		public readonly ?string $group = null,
		public readonly ?string $role = null,
		public readonly ?int $source_id = null,
		public readonly string $created = '',
		public readonly bool $published = true
	) {
	}

	/**
	 * A copy in another edition.
	 *
	 * @param string $edition Edition ID.
	 * @return self
	 */
	public function in_edition( string $edition ): self {
		return new self( $this->ref, $this->type, $edition, $this->group, $this->role, $this->source_id, $this->created, $this->published );
	}

	/**
	 * Whether this is the group's original.
	 *
	 * @return bool
	 */
	public function is_original(): bool {
		return GroupMeta::ROLE_ORIGINAL === $this->role;
	}

	/**
	 * Whether this is an adapted version: its text differs from its source
	 * on purpose, so no run writes it.
	 *
	 * @return bool
	 */
	public function is_adaptation(): bool {
		return GroupMeta::ROLE_ADAPTATION === $this->role;
	}

	/**
	 * Whether this post is kept only in its own language. A post in a group
	 * has versions, so it never is.
	 *
	 * @return bool
	 */
	public function is_market_only(): bool {
		return null === $this->group && GroupMeta::ROLE_MARKET_ONLY === $this->role;
	}
}
