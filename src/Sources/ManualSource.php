<?php
/**
 * Translating by hand.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * "By hand": never translates. In a run it copies the missing translations
 * as drafts (the copy writes the baseline, so the person's later edits are
 * tracked), and leaves outdated ones for a person to update. Free.
 */
final class ManualSource implements Source {

	public const ID = 'manual';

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
		return __( 'By hand', 'sitechorus' );
	}

	/**
	 * What the source can do.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities {
		return new SourceCapabilities( null, null, false, false, 0, 0, true, false, 'words' );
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
	 * The words a person would translate; nothing is sent anywhere.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate {
		return new Estimate( $batch->words(), count( $batch->keys() ), null, 'words', false );
	}

	/**
	 * Never translates.
	 *
	 * @param TranslationBatch $batch Parts.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function submit( TranslationBatch $batch ): Submission {
		unset( $batch );

		return self::sends_nothing();
	}

	/**
	 * Never translates.
	 *
	 * @param string $reference Reference.
	 * @return Submission
	 * @throws SourceFailure Always.
	 */
	public function poll( string $reference ): Submission {
		unset( $reference );

		return self::sends_nothing();
	}

	/**
	 * Refuse a call: nothing is sent anywhere.
	 *
	 * @return never
	 * @throws SourceFailure Always.
	 */
	private static function sends_nothing(): never {
		$failure = SourceFailure::not_charged( 'sitechorus_source_not_runnable', __( 'Translating by hand sends nothing anywhere. Update the translation in the editor.', 'sitechorus' ) );
		throw $failure;
	}
}
