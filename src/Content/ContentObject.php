<?php
/**
 * A loaded post or term.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

/**
 * The facts about a post or term that SiteChorus's rules need.
 */
final class ContentObject {

	/**
	 * Create a content object.
	 *
	 * @param ObjectRef $ref              Reference.
	 * @param string    $type             Post type or taxonomy.
	 * @param string    $title            Title or term name.
	 * @param string    $status           Post status; empty for terms.
	 * @param string    $created          Post date (`Y-m-d H:i:s`) for posts; empty for terms.
	 * @param int       $term_taxonomy_id The term's `term_taxonomy_id`; 0 for posts.
	 */
	public function __construct(
		public readonly ObjectRef $ref,
		public readonly string $type,
		public readonly string $title,
		public readonly string $status = '',
		public readonly string $created = '',
		public readonly int $term_taxonomy_id = 0
	) {
	}

	/**
	 * Object ID used in the edition relationship: the post ID, or the term's
	 * `term_taxonomy_id`.
	 *
	 * @return int
	 */
	public function relationship_id(): int {
		return $this->ref->is_post() ? $this->ref->id : $this->term_taxonomy_id;
	}

	/**
	 * Whether the object is public. Terms have no publication state.
	 *
	 * @return bool
	 */
	public function is_published(): bool {
		return ! $this->ref->is_post() || 'publish' === $this->status;
	}
}
