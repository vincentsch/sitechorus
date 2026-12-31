<?php
/**
 * The rules of runs with a remote job source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Sources\RemoteEstimate;
use SiteChorus\Sources\RemoteJob;

/**
 * The decisions of a run with a source that prices and translates whole
 * requests at its provider, kept apart so each can be checked directly:
 * whether a request goes with its stored estimate, whether a fresh one
 * fits the request's share, what each result status of a part becomes,
 * and which posts make the free part of a run.
 */
final class RemoteRules {

	/**
	 * Seconds of validity an estimate must have left to be sent with.
	 */
	public const ESTIMATE_MARGIN = MINUTE_IN_SECONDS;

	/**
	 * Whether a request is sent with the estimate stored for it: it has
	 * one, it is still valid for a minute, and the batches are the ones
	 * estimated (the body without an estimate has the stored fingerprint).
	 *
	 * @param array|null $plan        The request as estimated.
	 * @phpstan-param array{estimate_id:string,expires_at:string,fingerprint:string}|null $plan
	 * @param string     $fingerprint Fingerprint of the request now.
	 * @param int        $now         Unix time.
	 * @return bool
	 */
	public static function stored_estimate_usable( ?array $plan, string $fingerprint, int $now ): bool {
		return null !== $plan
			&& '' !== $plan['estimate_id']
			&& '' !== $plan['fingerprint']
			&& $plan['expires_at'] > gmdate( 'Y-m-d H:i:s', $now + self::ESTIMATE_MARGIN )
			&& hash_equals( $plan['fingerprint'], $fingerprint );
	}

	/**
	 * Whether a fresh estimate of a request may be sent: it is one request,
	 * and for a paid run it costs no more than the request's share of the
	 * confirmed estimate. Otherwise the items fail with
	 * `sitechorus_estimate_changed` and nothing is reserved.
	 *
	 * @param RemoteEstimate $fresh Fresh estimate.
	 * @param int            $share The request's share, in credits.
	 * @param bool           $paid  Whether the run spends money.
	 * @return bool
	 */
	public static function fresh_estimate_fits( RemoteEstimate $fresh, int $share, bool $paid ): bool {
		return 1 === count( $fresh->requests ) && ( ! $paid || $fresh->cost() <= $share );
	}

	/**
	 * SiteChorus's code for a part the provider could not translate:
	 * `placeholder_mismatch` → `sitechorus_placeholder_mismatch`,
	 * `provider_unavailable` → `sitechorus_source_failed` (free, sent again
	 * by "Retry failed items"), `cancelled` → `cancelled` (the item ends
	 * cancelled when nothing of it was translated; after a day without
	 * progress it fails instead), anything else such as `empty_output` →
	 * `sitechorus_invalid_answer`.
	 *
	 * @param string $code    The provider's code.
	 * @param bool   $overdue Whether the request was stopped after a day without progress.
	 * @return string
	 */
	public static function part_code( string $code, bool $overdue = false ): string {
		return match ( $code ) {
			'placeholder_mismatch' => 'sitechorus_placeholder_mismatch',
			self::UNAVAILABLE      => 'sitechorus_source_failed',
			'cancelled'            => $overdue ? 'sitechorus_source_failed' : 'cancelled',
			default                => 'sitechorus_invalid_answer',
		};
	}

	/**
	 * The provider's own code of a part it could not translate because its
	 * translation service was down. It never charges such a part.
	 */
	public const UNAVAILABLE = 'provider_unavailable';

	/**
	 * Whether the provider could translate nothing of an item because its
	 * translation service was down: every part came back with the raw code
	 * `provider_unavailable` (parts it left alone do not count). It reads
	 * the provider's code, because `part_code()` gives a part of a request
	 * that was stopped after a day the same code of SiteChorus.
	 *
	 * @param array $parts Parts of the item's batch, as the provider reports them.
	 * @phpstan-param list<array{status:string,code:string|null}> $parts
	 * @return bool
	 */
	public static function all_unavailable( array $parts ): bool {
		$unavailable = false;

		foreach ( $parts as $part ) {
			if ( RemoteJob::PART_SKIPPED === $part['status'] ) {
				continue;
			}

			if ( RemoteJob::PART_ERROR !== $part['status'] || self::UNAVAILABLE !== $part['code'] ) {
				return false;
			}

			$unavailable = true;
		}

		return $unavailable;
	}

	/**
	 * The sentence stored with a part the provider could not translate.
	 *
	 * @param string $code SiteChorus's code.
	 * @return string
	 */
	public static function part_message( string $code ): string {
		return match ( $code ) {
			'sitechorus_placeholder_mismatch' => Labels::lost_sentence( '' ),
			'sitechorus_source_failed'        => __( 'This part could not be translated this time. It was not charged.', 'sitechorus' ),
			'sitechorus_part_too_long'        => __( 'This part is longer than the source accepts.', 'sitechorus' ),
			'sitechorus_translation_changed'  => __( 'The original of this part changed while it was translated.', 'sitechorus' ),
			'cancelled'                       => __( 'Stopped before it was translated.', 'sitechorus' ),
			default                           => __( 'The translation of this part came back empty.', 'sitechorus' ),
		};
	}

	/**
	 * The posts of a free run: in the order of their original's publication
	 * date, newest first (the higher ID first on the same date), added
	 * while their words fit the free words left.
	 *
	 * @param array<int,int>    $words Words per post ID.
	 * @param array<int,string> $dates Publication date (UTC) per post ID.
	 * @param int               $left  Free words left.
	 * @return list<int>
	 */
	public static function free_subset( array $words, array $dates, int $left ): array {
		$order = array_keys( $words );

		usort(
			$order,
			static function ( int $a, int $b ) use ( $dates ): int {
				$by_date = strcmp( $dates[ $b ] ?? '', $dates[ $a ] ?? '' );

				return 0 !== $by_date ? $by_date : $b <=> $a;
			}
		);

		$picked = array();
		$sum    = 0;

		foreach ( $order as $post_id ) {
			if ( $sum + $words[ $post_id ] > $left ) {
				break;
			}

			$picked[] = $post_id;
			$sum     += $words[ $post_id ];
		}

		return $picked;
	}
}
