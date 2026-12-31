<?php
/**
 * Whether a translation source can be used.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * Whether a source is ready: `true`, `false`, or `null` when it was not
 * checked yet (it can still be chosen; the check runs when someone starts
 * an estimate, a run or a source test). A source that is not ready says
 * why with a stable `reason` code and the next step in a sentence.
 */
final class SourceReadiness {

	/**
	 * Create a readiness.
	 *
	 * @param bool|null   $ready      Ready, not ready, or not checked yet.
	 * @param string      $reason     Stable code, empty when ready.
	 * @param string      $next_step  What to do, empty when ready.
	 * @param string|null $checked_at When a stored check ran (ISO 8601 UTC), null for local facts.
	 */
	public function __construct(
		public readonly ?bool $ready,
		public readonly string $reason = '',
		public readonly string $next_step = '',
		public readonly ?string $checked_at = null
	) {
	}

	/**
	 * A ready source.
	 *
	 * @return self
	 */
	public static function ready(): self {
		return new self( true );
	}

	/**
	 * The readiness as data.
	 *
	 * @return array{ready:bool|null,reason:string|null,next_step:string|null,checked_at:string|null}
	 */
	public function to_array(): array {
		return array(
			'ready'      => $this->ready,
			'reason'     => '' === $this->reason ? null : $this->reason,
			'next_step'  => '' === $this->next_step ? null : $this->next_step,
			'checked_at' => $this->checked_at,
		);
	}
}
