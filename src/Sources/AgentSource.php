<?php
/**
 * Translating with a coding agent.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * "Coding agent": the agent is the translator and the runner. It fetches
 * the parts through the segments API, translates them and sends them back,
 * so a background run cannot use it. Always ready; it needs no key.
 */
final class AgentSource implements Source {

	public const ID = 'agent';

	/**
	 * Stable ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name for people.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Coding agent', 'sitechorus' );
	}

	/**
	 * What the source can do.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities {
		return new SourceCapabilities( null, null, false, true, 200, 0, false, false, 'words' );
	}

	/**
	 * Always ready.
	 *
	 * @param bool $verify Unused.
	 * @return SourceReadiness
	 */
	public function is_ready( bool $verify = false ): SourceReadiness {
		unset( $verify );

		return SourceReadiness::ready();
	}

	/**
	 * The words an agent would translate.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate {
		return new Estimate( $batch->words(), count( $batch->keys() ), null, 'words', false );
	}

	/**
	 * A run cannot use an agent.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function submit( TranslationBatch $batch ): Submission {
		unset( $batch );

		return self::not_runnable();
	}

	/**
	 * A run cannot use an agent.
	 *
	 * @param string $reference Reference.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function poll( string $reference ): Submission {
		unset( $reference );

		return self::not_runnable();
	}

	/**
	 * Refuse a run.
	 *
	 * @return never
	 * @throws SourceFailure Always.
	 */
	private static function not_runnable(): never {
		$failure = SourceFailure::not_charged( 'sitechorus_source_not_runnable', __( 'A coding agent translates through the segments workflow itself; a run cannot use it.', 'sitechorus' ) );
		throw $failure;
	}
}
