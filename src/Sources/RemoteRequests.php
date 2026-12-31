<?php
/**
 * Grouping batches into requests to a remote job source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * The rules every remote job source shares for cutting a run into
 * requests: batches stay in order and whole, and a request takes as many
 * as its limits allow (batches, parts and source words per request, and
 * the bytes of its JSON body as the source measures each batch), so a run
 * is sent as few requests as possible. A provider that rounds once per job
 * charges least that way. A batch larger than the limits still goes, in a
 * request of its own. Parts longer than the provider accepts are found
 * before anything is sent.
 */
final class RemoteRequests {

	/**
	 * Bytes a request body takes besides its batches: the request's own
	 * fields (such as the provider's site ID, the quality and the estimate
	 * it confirms) and the JSON around them.
	 */
	public const REQUEST_FIELDS_BYTES = 1000;

	/**
	 * The batches grouped into requests, in order. With a measure and a
	 * `bytes` limit, a request also closes before a batch would take its
	 * body past that many bytes: the request's own fields
	 * (`REQUEST_FIELDS_BYTES`) plus each batch's size and the comma before
	 * it.
	 *
	 * @param array         $batches Batches.
	 * @phpstan-param list<TranslationBatch> $batches
	 * @param array         $limits  The provider's limits: `batches`, `segments` and `words` per request, and `bytes` of a request body.
	 * @phpstan-param array{batches:int,segments:int,words:int,bytes?:int} $limits
	 * @param callable|null $measure The bytes of one batch as the source sends it (`RemoteJobSource::batch_bytes()`), null to count no bytes.
	 * @phpstan-param (callable(TranslationBatch):int)|null $measure
	 * @return list<list<TranslationBatch>>
	 */
	public static function group( array $batches, array $limits, ?callable $measure = null ): array {
		$budget   = null === $measure ? null : ( $limits['bytes'] ?? null );
		$groups   = array();
		$current  = array();
		$segments = 0;
		$words    = 0;
		$bytes    = self::REQUEST_FIELDS_BYTES;

		foreach ( $batches as $batch ) {
			$batch_segments = count( $batch->keys() );
			$batch_words    = $batch->words();
			$batch_bytes    = null === $budget || null === $measure ? 0 : $measure( $batch ) + 1;
			$full           = count( $current ) >= max( 1, $limits['batches'] )
				|| $segments + $batch_segments > $limits['segments']
				|| $words + $batch_words > $limits['words']
				|| ( null !== $budget && $bytes + $batch_bytes > $budget );

			if ( array() !== $current && $full ) {
				$groups[] = $current;
				$current  = array();
				$segments = 0;
				$words    = 0;
				$bytes    = self::REQUEST_FIELDS_BYTES;
			}

			$current[] = $batch;
			$segments += $batch_segments;
			$words    += $batch_words;
			$bytes    += $batch_bytes;
		}//end foreach

		if ( array() !== $current ) {
			$groups[] = $current;
		}

		return $groups;
	}

	/**
	 * Keys of the parts whose text is longer than the provider accepts.
	 *
	 * @param TranslationBatch $batch      Batch.
	 * @param int              $characters Most characters of one part's text.
	 * @return list<string>
	 */
	public static function too_long( TranslationBatch $batch, int $characters ): array {
		$keys = array();

		foreach ( $batch->segments() as $segment ) {
			if ( mb_strlen( $segment->text ) > $characters ) {
				$keys[] = $segment->key;
			}
		}

		return $keys;
	}
}
