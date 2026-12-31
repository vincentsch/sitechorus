<?php
/**
 * An item of a run as planned.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Sources\Estimate;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Support\ServiceError;

/**
 * One source object (a post or a term) and edition as the estimator
 * planned it: the action (create, update or none), the status it starts in
 * (`waiting`, or a final one decided before anything is sent), the source's
 * state, the parts that would be sent and their estimate, the parts kept
 * for a decision and those edited by hand, and the refusal or note when it
 * is not translated. `adapted` marks an adapted version, which runs leave
 * to a person, and `indirect` a translation that is skipped because it was
 * made from another translation (`IndirectTranslations`).
 * A term item's plan holds its depth and taxonomy (`JobItem::TERM_*`).
 */
final class PlannedItem {

	/**
	 * Create a planned item.
	 *
	 * @param int                   $source_post The object translated from (a post ID, or a term ID).
	 * @param string                $edition     Target edition.
	 * @param int                   $target_post The translation, 0 when it does not exist.
	 * @param string                $action      `create`, `update` or `none`.
	 * @param string                $status      `waiting`, or the final status decided now.
	 * @param string                $fingerprint The source's state.
	 * @param array<string,mixed>   $plan        The captured plan.
	 * @param TranslationBatch|null $batch       Parts that would be sent.
	 * @param Estimate|null         $estimate    The source's estimate of them.
	 * @param int                   $kept        Parts whose decision is open, which are kept and not counted.
	 * @param ServiceError|null     $error       Why it is skipped or failed.
	 * @param string                $note        One sentence about it.
	 * @param string                $object_kind `post` or `term`.
	 * @param int                   $edited_by_hand Parts of the translation locked as edited by hand.
	 * @param bool                  $adapted     Whether it is left to a person because the translation is an adapted version.
	 * @param array|null            $reused      What texts of earlier runs cover: parts, their words and the days (UTC) the oldest and newest arrived; null for none.
	 * @phpstan-param array{parts:int,words:int,since:string,latest:string}|null $reused
	 * @param array|null            $indirect    The translation it was made from and what is left to do, when it is skipped for that reason; null for every other item.
	 * @phpstan-param array{source:int,source_edition:string,next:string}|null $indirect
	 */
	public function __construct(
		public readonly int $source_post,
		public readonly string $edition,
		public readonly int $target_post,
		public readonly string $action,
		public readonly string $status,
		public readonly string $fingerprint = '',
		public readonly array $plan = array(),
		public readonly ?TranslationBatch $batch = null,
		public readonly ?Estimate $estimate = null,
		public readonly int $kept = 0,
		public readonly ?ServiceError $error = null,
		public readonly string $note = '',
		public readonly string $object_kind = ObjectRef::POST,
		public readonly int $edited_by_hand = 0,
		public readonly bool $adapted = false,
		public readonly ?array $reused = null,
		public readonly ?array $indirect = null
	) {
	}

	/**
	 * Whether the pair has a version in its language already: a post whose
	 * translation exists, whatever the run does with it.
	 *
	 * @return bool
	 */
	public function has_version(): bool {
		return ObjectRef::POST === $this->object_kind && $this->target_post > 0 && JobItem::ACTION_CREATE !== $this->action;
	}

	/**
	 * Whether the runner has work to do for it.
	 *
	 * @return bool
	 */
	public function is_work(): bool {
		return JobItem::WAITING === $this->status;
	}

	/**
	 * The amount it reserves against the cap.
	 *
	 * @return int
	 */
	public function amount(): int {
		return null === $this->estimate ? 0 : $this->estimate->amount();
	}

	/**
	 * What the estimate is bound to for this item: the pair (with the
	 * object's kind), the action and the source's state.
	 *
	 * @return string
	 */
	public function binding(): string {
		$binding = $this->object_kind . '|' . $this->source_post . '|' . $this->edition . '|' . $this->action . '|' . $this->status . '|' . $this->fingerprint;

		// Reused texts are bound too, so a notes change between the estimate and its confirmation asks for a new estimate.
		return null === $this->reused ? $binding : $binding . '|reused:' . $this->reused['parts'];
	}
}
