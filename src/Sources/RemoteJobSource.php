<?php
/**
 * A source that prices and translates whole requests at its provider.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * A translation source whose provider prices whole requests and answers
 * later, part by part, such as UnSpar (DeepL may use it too). It speaks
 * in SiteChorus terms: batches (`TranslationBatch`, one per job item,
 * whose `batch_id` is the item's ID), requests, estimates and remote jobs.
 *
 * An estimate of such a source contacts the provider, because only the
 * provider knows the price (its memory, the free allowance, its rounding
 * per job). That is allowed because a person or tool asked for a price:
 * only an estimate, a run or a source test may call the provider. The
 * per-batch `estimate()` of `Source` stays local (an approximation) for
 * places where no request is allowed, such as admin page loads.
 *
 * The runner sends batches only through the request methods here; the
 * base interface's `submit()` and `poll()` refuse.
 *
 * Requests are sent as a body the source builds once (`request_body()`)
 * and that the runner stores, so the one safe resend after a crash or a
 * lost answer carries the identical body and `Idempotency-Key`.
 */
interface RemoteJobSource extends Source {

	/**
	 * The provider's limits: `batches`, `segments` and `words` per request,
	 * `bytes` of a request's JSON body, and per part `characters` (text)
	 * and `context` (each context side).
	 *
	 * @return array{batches:int,segments:int,words:int,bytes:int,characters:int,context:int}
	 */
	public function request_limits(): array;

	/**
	 * The bytes one batch takes in a request body, measured exactly as the
	 * source encodes it when it sends it, so requests can stay within the
	 * `bytes` limit (`RemoteRequests::group()`).
	 *
	 * @param TranslationBatch $batch Batch.
	 * @return int
	 */
	public function batch_bytes( TranslationBatch $batch ): int;

	/**
	 * Options a run may set (such as `quality`), each with its allowed values.
	 *
	 * @return array<string,list<string>>
	 */
	public function run_options(): array;

	/**
	 * The options a run uses when it sets none (the site's settings).
	 *
	 * @return array<string,string>
	 */
	public function default_run_options(): array;

	/**
	 * Group the batches, in order, into as few requests as the limits allow
	 * and price each one at the provider.
	 *
	 * With `$split` (the run's estimate only), a request the provider's
	 * server refuses as too large (HTTP 413, nothing accepted or charged)
	 * is replaced by its two halves, asked for in turn, until every request
	 * is accepted or holds a single batch; a single batch refused that way
	 * is left out and reported in the estimate's `too_large`. Without it (a
	 * fresh estimate inside a running run), such a refusal is a failure
	 * with `details.reason` `too_large`.
	 *
	 * @param array                $batches Batches, each with its item's ID as `batch_id`.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param array<string,string> $options Run options.
	 * @param bool                 $split   Whether a request refused as too large is split.
	 * @return RemoteEstimate
	 * @throws SourceFailure When the provider refused or did not answer.
	 */
	public function estimate_requests( array $batches, array $options, bool $split = false ): RemoteEstimate;

	/**
	 * The body of one request, exactly as it will be sent.
	 *
	 * @param array                $batches     Batches of the request.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param string|null          $estimate_id The provider's estimate it confirms, null for none.
	 * @param array<string,string> $options     Run options.
	 * @return string
	 */
	public function request_body( array $batches, ?string $estimate_id, array $options ): string;

	/**
	 * Send a request body with its `Idempotency-Key`. Sending the same body
	 * with the same key again returns the provider's first answer and never
	 * reserves twice.
	 *
	 * @param string $body            Body from `request_body()`.
	 * @param string $idempotency_key Key.
	 * @return RemoteJob
	 * @throws SourceFailure When the provider refused or did not answer.
	 */
	public function send_request( string $body, string $idempotency_key ): RemoteJob;

	/**
	 * Build and send a request in one step.
	 *
	 * @param array                $batches         Batches.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param string|null          $estimate_id     The provider's estimate, null for none.
	 * @param array<string,string> $options         Run options.
	 * @param string               $idempotency_key Key.
	 * @return RemoteJob
	 * @throws SourceFailure When the provider refused or did not answer.
	 */
	public function submit_request( array $batches, ?string $estimate_id, array $options, string $idempotency_key ): RemoteJob;

	/**
	 * The state of a request the provider accepted.
	 *
	 * @param string $reference The provider's job reference.
	 * @return RemoteJob
	 * @throws SourceFailure When the provider refused or did not answer.
	 */
	public function poll_request( string $reference ): RemoteJob;

	/**
	 * Ask the provider to stop a request: parts not started end cancelled.
	 *
	 * @param string $reference The provider's job reference.
	 * @return RemoteJob
	 * @throws SourceFailure When the provider refused or did not answer.
	 */
	public function cancel_request( string $reference ): RemoteJob;

	/**
	 * A request settled: refresh what the source keeps about the account
	 * (its balance), so the cards show what was charged.
	 */
	public function after_settlement(): void;
}
