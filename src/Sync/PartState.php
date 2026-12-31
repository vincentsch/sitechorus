<?php
/**
 * Where one source part stands in a translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * One source part compared with what the translation answers:
 *
 * - `unchanged`: the translation answers its current version, except for
 *   the markup in it when it is `relinked`;
 * - `moved`: it moved in the source; its translation is kept and moves;
 * - `changed`: it changed since the accepted version (`before`, `after`);
 * - `added`: new in the source, or never delivered;
 * - `removed`: gone from the source while the translation still has it;
 * - `unknown`: the translation has no baseline, so nothing is known.
 *
 * `target` is the key of the translation's part that answers it, `lock`
 * says whether a person edited (`edited`) or deleted (`removed`) that part,
 * and `decision` names why a locked part needs a person's decision.
 */
final class PartState {

	public const UNCHANGED = 'unchanged';
	public const MOVED     = 'moved';
	public const CHANGED   = 'changed';
	public const ADDED     = 'added';
	public const REMOVED   = 'removed';
	public const UNKNOWN   = 'unknown';

	public const LOCK_EDITED  = 'edited';
	public const LOCK_REMOVED = 'removed';

	public const DECISION_CHANGED             = 'changed';
	public const DECISION_REMOVED_BY_HAND     = 'removed_by_hand';
	public const DECISION_REMOVED_IN_ORIGINAL = 'removed_in_original';

	/**
	 * Prefix of the key of a decision about a part removed from the source.
	 */
	public const REMOVED_KEY_PREFIX = 'removed/';

	/**
	 * Create a part state.
	 *
	 * @param string             $key       Current source key; the key it had in the baseline when removed.
	 * @param string             $field     `content`, or the field it belongs to.
	 * @param string             $kind      Segment kind.
	 * @param string             $state     One of the states above.
	 * @param BaselineEntry|null $entry     Baseline entry that answers it.
	 * @param string|null        $target    Key of the translation's part that answers it.
	 * @param string|null        $lock      `edited`, `removed` or null.
	 * @param string             $locked_at When the lock was detected (ISO 8601 UTC), or empty.
	 * @param string|null        $before    Text of the accepted source version.
	 * @param string|null        $after     Text of the current source version.
	 * @param string|null        $decision  Why it needs a decision, or null.
	 * @param bool               $moved     Whether it moved in the source since the baseline, also when it changed too.
	 * @param string|null        $relinked  The translation's text, which stays, when only the markup in the part changed, such as a link's address (`Relinked`).
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $field,
		public readonly string $kind,
		public readonly string $state,
		public readonly ?BaselineEntry $entry,
		public readonly ?string $target,
		public readonly ?string $lock,
		public readonly string $locked_at,
		public readonly ?string $before,
		public readonly ?string $after,
		public readonly ?string $decision,
		public readonly bool $moved = false,
		public readonly ?string $relinked = null
	) {
	}

	/**
	 * This changed part when only the markup in it changed: it keeps the
	 * translation's text.
	 *
	 * @param string $text The translation's text with the original's markers.
	 * @return self
	 */
	public function with_text_kept( string $text ): self {
		return new self( $this->key, $this->field, $this->kind, $this->moved ? self::MOVED : self::UNCHANGED, $this->entry, $this->target, $this->lock, $this->locked_at, $this->before, $this->after, $this->decision, $this->moved, $text );
	}

	/**
	 * Whether the part needs work: a change, also of only the markup in it, a move, a new or removed part, or a decision.
	 *
	 * @return bool
	 */
	public function is_outstanding(): bool {
		return null !== $this->decision || $this->moved || null !== $this->relinked || in_array( $this->state, array( self::MOVED, self::CHANGED, self::ADDED, self::REMOVED ), true );
	}

	/**
	 * The key a decision about this part is settled with.
	 *
	 * @return string
	 */
	public function decision_key(): string {
		return self::DECISION_REMOVED_IN_ORIGINAL === $this->decision ? self::REMOVED_KEY_PREFIX . $this->key : $this->key;
	}

	/**
	 * Whether the translation lost track of a part it was given: the record
	 * holds the part, never delivered, and no part of the translation answers
	 * it, although its copied or written text went into the translation.
	 *
	 * @return bool
	 */
	public function was_written(): bool {
		return null !== $this->entry && ! $this->entry->is_delivered() && null === $this->target;
	}
}
