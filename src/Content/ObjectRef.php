<?php
/**
 * Reference to a post or term.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

/**
 * A post by its ID or a term by its `term_id`. Terms are identified by
 * `term_id` everywhere outside the term edition relationship itself.
 */
final class ObjectRef {

	public const POST  = 'post';
	public const TERM  = 'term';
	public const KINDS = array( self::POST, self::TERM );

	/**
	 * Create a reference.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   Post ID or term ID.
	 */
	public function __construct( public readonly string $kind, public readonly int $id ) {
	}

	/**
	 * A post.
	 *
	 * @param int $id Post ID.
	 * @return self
	 */
	public static function post( int $id ): self {
		return new self( self::POST, $id );
	}

	/**
	 * A term.
	 *
	 * @param int $id Term ID.
	 * @return self
	 */
	public static function term( int $id ): self {
		return new self( self::TERM, $id );
	}

	/**
	 * Whether this is a post.
	 *
	 * @return bool
	 */
	public function is_post(): bool {
		return self::POST === $this->kind;
	}

	/**
	 * Unique key such as `post:12`.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->kind . ':' . $this->id;
	}

	/**
	 * Whether two references name the same object.
	 *
	 * @param ObjectRef $other Other reference.
	 * @return bool
	 */
	public function equals( ObjectRef $other ): bool {
		return $this->kind === $other->kind && $this->id === $other->id;
	}

	/**
	 * Plain data.
	 *
	 * @return array{kind:string,id:int}
	 */
	public function to_array(): array {
		return array(
			'kind' => $this->kind,
			'id'   => $this->id,
		);
	}

	/**
	 * Short description for sentences, such as "post 12".
	 *
	 * @return string
	 */
	public function label(): string {
		return $this->is_post()
			/* translators: %d: Post ID. */
			? sprintf( __( 'post %d', 'sitechorus' ), $this->id )
			/* translators: %d: Term ID. */
			: sprintf( __( 'term %d', 'sitechorus' ), $this->id );
	}
}
