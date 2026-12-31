<?php
/**
 * An update plan for one translation.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

/**
 * What an update does to one translation, and the state it was made from.
 *
 * `parts` holds one action per source part (`keep`, `retranslate`,
 * `insert`, `remove`, `move` or `conflict`); `operations` the unit
 * operations on the translation that carry them out, addressed by keys of
 * the snapshots the plan was made from; `translate` the source parts that
 * need a new text; `unlocked` the source parts planned despite a lock
 * (translating again with the parts edited by hand included), whose locks
 * the applier lifts once it writes them, also when the plan waits as a
 * pending update and is applied later. The applier refuses the plan when
 * the source, the translation or the baseline changed since.
 *
 * The operations are `text` for a part (with `markup` when the original's
 * markup in it comes along), `insert`, `replace`, `remove` and `move` for
 * units of the content, `frame` for the markup around a unit's texts,
 * `rebuild` for all of it (see `ContentEdit`), and `field` and `clear` for
 * other fields. `markup` says what the original changed around its texts and
 * the operations carry over without a text (`MarkupChanges`).
 */
final class Plan {

	public const KEEP        = 'keep';
	public const RETRANSLATE = 'retranslate';
	public const INSERT      = 'insert';
	public const REMOVE      = 'remove';
	public const MOVE        = 'move';
	public const CONFLICT    = 'conflict';

	/**
	 * Create a plan.
	 *
	 * @param int                       $record_id          Record ID.
	 * @param int                       $target_id          Translation post ID.
	 * @param int                       $source_id          Source post ID.
	 * @param string                    $edition            Edition of the translation.
	 * @param string                    $baseline_id        Baseline the plan was made from.
	 * @param string                    $source_fingerprint Source state.
	 * @param string                    $source_modified    The source's `post_modified_gmt`.
	 * @param string                    $target_fingerprint Translation state.
	 * @param bool                      $structure          Whether moves and removals belong to the plan.
	 * @param list<array<string,mixed>> $parts              Actions per source part: `key`, `action`, `target`, `placed`, `moved` (false) for a part that moved and finds no place, and `reason` for conflicts.
	 * @param list<array<string,mixed>> $operations         Unit operations.
	 * @param string[]                  $translate          Source parts that need a new text.
	 * @phpstan-param list<string> $translate
	 * @param bool                      $left_outdated      Whether the translation is left outdated: by its language's update rule, or because it is an adapted version.
	 * @param string|null               $authorized         The one locked part a `take` authorizes.
	 * @param string[]                  $unlocked           Source parts planned despite their lock, whose locks are lifted once written.
	 * @phpstan-param list<string> $unlocked
	 * @param bool                      $adapted            Whether it is left outdated because it is an adapted version.
	 * @param list<array<string,mixed>> $markup             What the original changed around its texts: `change`, `what`, `source` and `target`.
	 * @param bool                      $partial            Whether other parts still need a text: what changed around the texts then waits.
	 * @param array<string,string>      $known              Texts the translation already has for parts of which only the markup inside changed, by source key.
	 */
	public function __construct(
		public readonly int $record_id,
		public readonly int $target_id,
		public readonly int $source_id,
		public readonly string $edition,
		public readonly string $baseline_id,
		public readonly string $source_fingerprint,
		public readonly string $source_modified,
		public readonly string $target_fingerprint,
		public readonly bool $structure,
		public readonly array $parts,
		public readonly array $operations,
		public readonly array $translate,
		public readonly bool $left_outdated = false,
		public readonly ?string $authorized = null,
		public readonly array $unlocked = array(),
		public readonly bool $adapted = false,
		public readonly array $markup = array(),
		public readonly bool $partial = false,
		public readonly array $known = array()
	) {
	}

	/**
	 * Whether the plan changes nothing.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->operations;
	}

	/**
	 * Parts with an action.
	 *
	 * @param string $action Action.
	 * @return list<array<string,mixed>>
	 */
	public function parts_with( string $action ): array {
		return array_values( array_filter( $this->parts, static fn ( array $part ): bool => $action === $part['action'] ) );
	}

	/**
	 * The plan as stored with a pending update.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * A plan from its stored form.
	 *
	 * @param array<string,mixed> $data Stored form.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$list = static fn ( string $name ): array => is_array( $data[ $name ] ?? null ) ? array_values( $data[ $name ] ) : array();

		return new self(
			(int) ( $data['record_id'] ?? 0 ),
			(int) ( $data['target_id'] ?? 0 ),
			(int) ( $data['source_id'] ?? 0 ),
			(string) ( $data['edition'] ?? '' ),
			(string) ( $data['baseline_id'] ?? '' ),
			(string) ( $data['source_fingerprint'] ?? '' ),
			(string) ( $data['source_modified'] ?? '' ),
			(string) ( $data['target_fingerprint'] ?? '' ),
			! empty( $data['structure'] ),
			$list( 'parts' ),
			$list( 'operations' ),
			array_map( 'strval', $list( 'translate' ) ),
			! empty( $data['left_outdated'] ),
			isset( $data['authorized'] ) && is_string( $data['authorized'] ) ? $data['authorized'] : null,
			array_map( 'strval', $list( 'unlocked' ) ),
			! empty( $data['adapted'] ),
			$list( 'markup' ),
			! empty( $data['partial'] ),
			is_array( $data['known'] ?? null ) ? array_map( 'strval', $data['known'] ) : array()
		);
	}
}
