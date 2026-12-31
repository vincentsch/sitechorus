<?php
/**
 * One item of a translation run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Sources\SourceFailure;

/**
 * One source object (a post, or a term) and target edition of a run, with
 * its own status, the plan it captured, its share of the reservation, the
 * state of each chunk sent to the source, and the texts received but not
 * applied yet. Its ID is the receipt the baseline or pending update it
 * writes carries.
 *
 * @phpstan-type Chunk array{keys:list<string>,amount:int,state:string,rejected:list<array{key:string,hash:string,code:string,message:string}>,request:string,fingerprint:string}
 * @phpstan-type Received array<string,array{hash:string,text:string,fingerprint:string,received_at:string}>
 * @phpstan-type ItemError array{code:string,message:string,details:array<string,mixed>}
 */
final class JobItem {

	public const WAITING           = 'waiting';
	public const RUNNING           = 'running';
	public const DONE              = 'done';
	public const KEPT_FOR_DECISION = 'kept_for_decision';
	public const LEFT_OUTDATED     = 'left_outdated';
	public const PENDING_UPDATE    = 'pending_update';
	public const SKIPPED           = 'skipped';
	public const FAILED            = 'failed';
	public const CANCELLED         = 'cancelled';

	public const STATUSES = array( self::WAITING, self::RUNNING, self::DONE, self::KEPT_FOR_DECISION, self::LEFT_OUTDATED, self::PENDING_UPDATE, self::SKIPPED, self::FAILED, self::CANCELLED );

	/**
	 * Statuses of items whose words were translated: done, kept for a
	 * decision (written, with a part left to a person) and pending updates
	 * (translated, waiting to be applied). Activity and the Overview's
	 * words of the month count these.
	 */
	public const TRANSLATED = array( self::DONE, self::KEPT_FOR_DECISION, self::PENDING_UPDATE );

	/**
	 * Statuses of items that are finished.
	 */
	public const FINAL = array( self::DONE, self::KEPT_FOR_DECISION, self::LEFT_OUTDATED, self::PENDING_UPDATE, self::SKIPPED, self::FAILED, self::CANCELLED );

	/**
	 * Codes a failed or skipped item carries in its `error` (`api.md`,
	 * Jobs). Each has a next step in the error catalogue, so the Jobs
	 * screens, the Translate dialog and the API show the stored sentence
	 * with what to do next.
	 */
	public const ERROR_CODES = array(
		'sitechorus_term_not_updated',
		'sitechorus_outcome_unclear',
		'sitechorus_rate_limited',
		'sitechorus_source_failed',
		'sitechorus_invalid_answer',
		'sitechorus_placeholder_mismatch',
		'sitechorus_text_too_long',
		'sitechorus_estimate_changed',
		'sitechorus_source_changed',
		'sitechorus_translation_changed',
		'sitechorus_forbidden',
		'sitechorus_baseline_unknown',
		'sitechorus_run_interrupted',
		'sitechorus_parts_not_applied',
		'sitechorus_part_not_kept',
		'sitechorus_html_removed',
		'sitechorus_unsafe_text',
		'sitechorus_string_placeholder_mismatch',
		'sitechorus_string_not_found',
		'sitechorus_insufficient_credits',
		'sitechorus_source_connection_ended',
		'sitechorus_unsupported_language',
		'sitechorus_part_too_long',
		'sitechorus_original_not_public',
		// The addressing codes of pairs that are skipped.
		'sitechorus_edition_taken',
		'sitechorus_not_a_translation',
		'sitechorus_tracks_other_source',
		'sitechorus_type_not_translatable',
		'sitechorus_media_unsupported',
		'sitechorus_object_not_found',
		'sitechorus_translation_missing',
		'sitechorus_adapted_version_in_trash',
	);

	/**
	 * Failure codes that mean the source turned the item down and charged
	 * nothing for it: it failed, was busy, had no credits left, lost the
	 * connection or does not offer the language. Other failures, such as a
	 * translation that lost its links, came back from the source, which
	 * may have charged for it. A failure the source reported also records
	 * whether it was charged (`details.charged`), which counts first.
	 */
	public const NOT_CHARGED = array(
		'sitechorus_source_failed',
		'sitechorus_rate_limited',
		'sitechorus_insufficient_credits',
		'sitechorus_source_connection_ended',
		'sitechorus_unsupported_language',
	);

	/**
	 * The object kind of an item that translates a text of the string
	 * catalogue: `source_post` holds the text's ID, and `target_post`
	 * stays 0, because the translation lives in the catalogue.
	 */
	public const KIND_STRING = 'string';

	/**
	 * The object kind of an item that translates the texts of an image
	 * (alt text, caption, title and description) into one edition:
	 * `source_post` holds the attachment's ID, and `target_post` stays 0,
	 * because the texts live on the attachment
	 * (`Media\MediaTexts`). Its `plan` names the fields it fills
	 * (`MEDIA_FIELDS`) and the post that brought it into the run
	 * (`MEDIA_POST`, 0 when the image was selected on its own).
	 */
	public const KIND_MEDIA = 'media';

	/**
	 * Keys of a media item's `plan`.
	 */
	public const MEDIA_FIELDS = 'fields';
	public const MEDIA_POST   = 'post';

	public const ACTION_CREATE = 'create';
	public const ACTION_UPDATE = 'update';
	public const ACTION_NONE   = 'none';

	/**
	 * Keys of a term item's `plan`: its depth in the taxonomy (0 at the top
	 * level), which orders it within the run, and its taxonomy, which finds
	 * its receipt even when the original is gone.
	 */
	public const TERM_DEPTH    = 'depth';
	public const TERM_TAXONOMY = 'taxonomy';

	/**
	 * The stage of post items: after every term.
	 */
	public const STAGE_POSTS = PHP_INT_MAX;

	/**
	 * Detail of a failed item whose new translation was saved as a draft
	 * only because some of its parts failed: a retry that translates them
	 * gives it the status the run asked for.
	 */
	public const SAVED_AS_DRAFT = 'saved_as_draft';

	/**
	 * Chunk states. For a source that answers within the call:
	 * `dispatching` while it is sent (its amount counts as spent), then
	 * `received` or `unclear`. For an item of a request to a remote job
	 * source (the chunk names the request): `dispatching` while the
	 * request is sent and its outcome is not known, `submitted` once the
	 * provider accepted it (the item waits for its batch and is polled,
	 * never sent again), `received` once the batch's results are stored on
	 * the item, and `unclear` when the outcome could not be known.
	 */
	public const CHUNK_DISPATCHING = 'dispatching';
	public const CHUNK_SUBMITTED   = 'submitted';
	public const CHUNK_RECEIVED    = 'received';
	public const CHUNK_UNCLEAR     = 'unclear';

	/**
	 * Create an item.
	 *
	 * @param string              $id                 ULID, the receipt.
	 * @param string              $job_id             The run.
	 * @param int                 $source_post        The object translated from: a post ID, or a term ID for a term item.
	 * @param string              $edition            Target edition.
	 * @param int                 $target_post        The translation (post or term ID), 0 while it does not exist.
	 * @param string              $action             `create`, `update` or `none`.
	 * @param string              $status             Status.
	 * @param string              $source_fingerprint The source's state when it was planned.
	 * @param array<string,mixed> $plan               The captured plan state.
	 * @param int                 $words              Words to send.
	 * @param int                 $segments           Parts to send.
	 * @param int                 $kept               Parts edited by hand that are kept and not counted.
	 * @param int                 $reserved           Its share of the run's reservation.
	 * @param int                 $spent              Amount spent on its chunks.
	 * @param array               $chunks             Chunks sent to the source.
	 * @phpstan-param list<Chunk> $chunks
	 * @param array               $received           Texts received and not applied yet, by source key.
	 * @phpstan-param Received $received
	 * @param int                 $attempts           Times it was started, retries included.
	 * @param string|null         $not_before         Earliest time of a retry after a refused call.
	 * @param int                 $parts_updated      Parts written.
	 * @param int                 $parts_kept         Parts kept for a decision.
	 * @param ItemError|null      $error              Why it failed or was skipped.
	 * @param string              $note               One sentence for people about how it went.
	 * @param string              $created_at         Creation time.
	 * @param string              $updated_at         Last change.
	 * @param string              $object_kind        `post`, `term`, `string` or `media`: what `source_post` and `target_post` identify.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $job_id,
		public readonly int $source_post,
		public readonly string $edition,
		public readonly int $target_post,
		public readonly string $action,
		public readonly string $status,
		public readonly string $source_fingerprint,
		public readonly array $plan,
		public readonly int $words,
		public readonly int $segments,
		public readonly int $kept,
		public readonly int $reserved,
		public readonly int $spent,
		public readonly array $chunks,
		public readonly array $received,
		public readonly int $attempts,
		public readonly ?string $not_before,
		public readonly int $parts_updated,
		public readonly int $parts_kept,
		public readonly ?array $error,
		public readonly string $note = '',
		public readonly string $created_at = '',
		public readonly string $updated_at = '',
		public readonly string $object_kind = ObjectRef::POST
	) {
	}

	/**
	 * Whether the item is finished.
	 *
	 * @return bool
	 */
	public function is_final(): bool {
		return in_array( $this->status, self::FINAL, true );
	}

	/**
	 * Whether the run translated the item: not an item it left as it was
	 * from the start, which can wait for a decision too.
	 *
	 * @return bool
	 */
	public function was_translated(): bool {
		return self::ACTION_NONE !== $this->action && in_array( $this->status, self::TRANSLATED, true );
	}

	/**
	 * Whether the item failed because the source gave no answer, and
	 * nothing was charged for any part of it, so sending it again is never
	 * paid for twice.
	 *
	 * @return bool
	 */
	public function failed_unanswered(): bool {
		$details = is_array( $this->error['details'] ?? null ) ? $this->error['details'] : array();

		return self::FAILED === $this->status && SourceFailure::REASON_NO_ANSWER === ( $details['reason'] ?? null ) && SourceFailure::CHARGED_NO === ( $details['charged'] ?? null ) && ! $this->may_be_paid();
	}

	/**
	 * Whether something of an item that failed or was stopped may have been
	 * paid for: the source says so or could not say, or a chunk that was
	 * sent is still on the item (one that was surely not charged is taken
	 * off it). SiteChorus never sends such an item again by itself. Of a
	 * stopped item whose finished parts were applied, only parts the source
	 * did not charge are left.
	 *
	 * @return bool
	 */
	public function may_be_paid(): bool {
		if ( self::CANCELLED === $this->status ) {
			$states = array_column( $this->chunks, 'state' );

			return array() !== $states && ( 0 === $this->parts_updated || array() !== array_diff( $states, array( self::CHUNK_RECEIVED ) ) );
		}

		return self::FAILED === $this->status && ( array() !== $this->chunks || in_array( $this->error['details']['charged'] ?? null, array( SourceFailure::CHARGED_YES, SourceFailure::CHARGED_UNCLEAR ), true ) );
	}

	/**
	 * Whether the item is a term's.
	 *
	 * @return bool
	 */
	public function is_term(): bool {
		return ObjectRef::TERM === $this->object_kind;
	}

	/**
	 * Whether the item translates a theme or plugin text.
	 *
	 * @return bool
	 */
	public function is_string(): bool {
		return self::KIND_STRING === $this->object_kind;
	}

	/**
	 * Whether the item translates the texts of an image.
	 *
	 * @return bool
	 */
	public function is_media(): bool {
		return self::KIND_MEDIA === $this->object_kind;
	}

	/**
	 * The fields of an image item's plan: the texts it fills.
	 *
	 * @return list<string>
	 */
	public function media_fields(): array {
		$fields = $this->plan[ self::MEDIA_FIELDS ] ?? null;

		return is_array( $fields ) ? array_values( array_map( 'strval', $fields ) ) : array();
	}

	/**
	 * The post that brought an image item into its run, 0 for an image
	 * selected on its own.
	 *
	 * @return int
	 */
	public function media_post(): int {
		return is_int( $this->plan[ self::MEDIA_POST ] ?? null ) ? max( 0, $this->plan[ self::MEDIA_POST ] ) : 0;
	}

	/**
	 * The object the item translates: a post, a term, a text (`string`) or
	 * an image's texts (`media`). Only code that loads or names the
	 * attachment reads an image as the post it is.
	 *
	 * @return ObjectRef
	 */
	public function object(): ObjectRef {
		if ( $this->is_string() ) {
			return new ObjectRef( self::KIND_STRING, $this->source_post );
		}

		if ( $this->is_media() ) {
			return new ObjectRef( self::KIND_MEDIA, $this->source_post );
		}

		return new ObjectRef( $this->is_term() ? ObjectRef::TERM : ObjectRef::POST, $this->source_post );
	}

	/**
	 * The stage of the item in its run: terms by their depth (parents
	 * first), then posts. The runner starts no item while an item of an
	 * earlier stage is waiting or running.
	 *
	 * @return int
	 */
	public function stage(): int {
		if ( ! $this->is_term() ) {
			return self::STAGE_POSTS;
		}

		return is_int( $this->plan[ self::TERM_DEPTH ] ?? null ) ? max( 0, $this->plan[ self::TERM_DEPTH ] ) : 0;
	}

	/**
	 * The taxonomy of a term item, as planned.
	 *
	 * @return string
	 */
	public function taxonomy(): string {
		return is_string( $this->plan[ self::TERM_TAXONOMY ] ?? null ) ? $this->plan[ self::TERM_TAXONOMY ] : '';
	}

	/**
	 * Whether a chunk was being sent when the work stopped.
	 *
	 * @return bool
	 */
	public function has_dispatching_chunk(): bool {
		foreach ( $this->chunks as $chunk ) {
			if ( self::CHUNK_DISPATCHING === $chunk['state'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the results of a request to a remote job source are stored
	 * with the item, to be applied by its next pass.
	 *
	 * @return bool
	 */
	public function has_results(): bool {
		foreach ( $this->chunks as $chunk ) {
			if ( '' !== $chunk['request'] && self::CHUNK_RECEIVED === $chunk['state'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The request to a remote job source the item waits for: its chunk is
	 * being sent with the request or was accepted, so the request (not the
	 * item) settles what happens next. Empty when it waits for none.
	 *
	 * @return string Request ID.
	 */
	public function waiting_request(): string {
		foreach ( $this->chunks as $chunk ) {
			if ( '' !== $chunk['request'] && in_array( $chunk['state'], array( self::CHUNK_DISPATCHING, self::CHUNK_SUBMITTED ), true ) ) {
				return $chunk['request'];
			}
		}

		return '';
	}
}
