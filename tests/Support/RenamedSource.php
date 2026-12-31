<?php
/**
 * A source under another ID.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Sources\Estimate;
use SiteChorus\Sources\Source;
use SiteChorus\Sources\SourceCapabilities;
use SiteChorus\Sources\SourceReadiness;
use SiteChorus\Sources\Submission;
use SiteChorus\Sources\TranslationBatch;

/**
 * Another source as a third party would register it: everything comes from
 * an inner source, under its own ID.
 */
final class RenamedSource implements Source {

	/**
	 * Create the source.
	 *
	 * @param string $id    ID.
	 * @param Source $inner Source it delegates to.
	 */
	public function __construct( private readonly string $id, private readonly Source $inner ) {
	}

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Another AI';
	}

	/**
	 * Capabilities.
	 *
	 * @return SourceCapabilities
	 */
	public function capabilities(): SourceCapabilities {
		return $this->inner->capabilities();
	}

	/**
	 * Readiness.
	 *
	 * @param bool $verify Whether to check.
	 * @return SourceReadiness
	 */
	public function is_ready( bool $verify = false ): SourceReadiness {
		return $this->inner->is_ready( $verify );
	}

	/**
	 * Estimate.
	 *
	 * @param TranslationBatch $batch Batch.
	 * @return Estimate
	 */
	public function estimate( TranslationBatch $batch ): Estimate {
		return $this->inner->estimate( $batch );
	}

	/**
	 * Submit.
	 *
	 * @param TranslationBatch $batch Batch.
	 * @return Submission
	 */
	public function submit( TranslationBatch $batch ): Submission {
		return $this->inner->submit( $batch );
	}

	/**
	 * Poll.
	 *
	 * @param string $reference Reference.
	 * @return Submission
	 */
	public function poll( string $reference ): Submission {
		return $this->inner->poll( $reference );
	}
}
