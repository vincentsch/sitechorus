<?php
/**
 * A translation source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * A way to translate: by hand, a coding agent, WordPress AI, and later
 * DeepL and UnSpar. Every source plugs into the same runs, estimates and
 * caps through this interface; third parties add theirs with the filter
 * `sitechorus_sources`.
 *
 * Reads (`is_ready()` without `$verify`, `capabilities()`) never contact a
 * provider: discovery, `GET /sources` and admin pages call them. Only an
 * estimate, a run or a source test that a person started may call the
 * provider. `estimate()` itself never does; a source whose provider prices
 * whole requests (`RemoteJobSource`, such as UnSpar) is priced at the
 * provider through `estimate_requests()` instead, which is allowed because
 * a person or tool asked for a price.
 */
interface Source {

	/**
	 * Stable ID, such as `manual`, `agent` or `wordpress-ai`.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Name for people, such as "By hand".
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * What the source can do.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities;

	/**
	 * Whether the source can be used. Without `$verify` only local facts and
	 * the last stored check count; with it the source may contact its
	 * provider and store the result, which only happens on an action a
	 * person asked for.
	 *
	 * @param bool $verify Whether to run the real check.
	 * @return SourceReadiness
	 */
	public function is_ready( bool $verify = false ): SourceReadiness;

	/**
	 * What translating a batch would send and cost. Never contacts a
	 * provider; a `RemoteJobSource` answers with a local approximation.
	 *
	 * @param TranslationBatch $batch Parts to translate.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate;

	/**
	 * Translate a batch: completed texts per key, or a reference to poll.
	 *
	 * @param TranslationBatch $batch Parts to translate.
	 * @return Submission
	 * @throws SourceFailure When the call failed, saying whether it was charged.
	 */
	public function submit( TranslationBatch $batch ): Submission;

	/**
	 * The answer to an earlier submission of an asynchronous source.
	 *
	 * @param string $reference External reference.
	 * @return Submission
	 * @throws SourceFailure When the call failed.
	 */
	public function poll( string $reference ): Submission;
}
