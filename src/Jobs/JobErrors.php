<?php
/**
 * Refusals of runs.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Sources\SourceFailure;
use SiteChorus\Support\ServiceError;

/**
 * The refusals the run services share.
 */
final class JobErrors {

	/**
	 * No run has the ID.
	 *
	 * @param string $job_id Job ID.
	 * @return ServiceError
	 */
	public static function not_found( string $job_id ): ServiceError {
		return ServiceError::not_found(
			'sitechorus_job_not_found',
			/* translators: %s: Run ID. */
			sprintf( __( 'There is no run with the ID "%s".', 'sitechorus' ), $job_id ),
			array( 'job' => $job_id )
		);
	}

	/**
	 * A paid run without a confirmed estimate.
	 *
	 * @param string $source Source ID.
	 * @return ServiceError
	 */
	public static function estimate_required( string $source ): ServiceError {
		return ServiceError::refused(
			'sitechorus_estimate_required',
			__( 'This source spends money, so a run needs a confirmed estimate. Get an estimate and pass its ID as confirm_estimate.', 'sitechorus' ),
			array( 'source' => $source )
		);
	}

	/**
	 * Whether a refusal to start a run passes by itself, so the same run
	 * may start later without anyone doing something: the source did not
	 * answer, could not be reached or had an error of its own (`no_answer`,
	 * which every source gives for them), asked to slow down, or another
	 * start held its lock. What a person has to do first does not pass: a
	 * source that is not connected or refuses, missing credits, a reached
	 * cap, missing rights. Goes by codes and reasons, never by sentences.
	 *
	 * @param ServiceError $error The refusal.
	 * @return bool
	 */
	public static function passes_by_itself( ServiceError $error ): bool {
		return in_array( $error->error_code, array( 'sitechorus_run_busy', 'sitechorus_rate_limited' ), true ) || SourceFailure::REASON_NO_ANSWER === ( $error->details['reason'] ?? null );
	}
}
