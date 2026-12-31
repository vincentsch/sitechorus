<?php
/**
 * A request as the provider of a remote job source reports it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * A provider's job for one request: its reference and status (`queued`,
 * `running`, `completed`, `failed`, `cancelled`), per batch whether it is
 * complete and its parts (each with its key, status `translated`,
 * `skipped`, `error` or `pending`, and its text or error code and
 * message), the credits reserved and charged (null until it settled), and
 * the free words held and used (null until it settled).
 *
 * @phpstan-type RemotePart array{key:string,hash:string,status:string,text:string|null,code:string|null,message:string|null}
 * @phpstan-type RemoteBatch array{complete:bool,parts:list<RemotePart>}
 */
final class RemoteJob {

	public const QUEUED    = 'queued';
	public const RUNNING   = 'running';
	public const COMPLETED = 'completed';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';

	public const PART_TRANSLATED = 'translated';
	public const PART_SKIPPED    = 'skipped';
	public const PART_ERROR      = 'error';
	public const PART_PENDING    = 'pending';

	/**
	 * Create a job.
	 *
	 * @param string   $reference  The provider's job reference.
	 * @param string   $status     Status.
	 * @param array    $batches    Batch ID => its state.
	 * @phpstan-param array<string,RemoteBatch> $batches
	 * @param int      $reserved   Credits reserved.
	 * @param int|null $charged    Credits charged once settled.
	 * @param int      $free_held  Free words held.
	 * @param int|null $free_used  Free words used once settled.
	 */
	public function __construct(
		public readonly string $reference,
		public readonly string $status,
		public readonly array $batches,
		public readonly int $reserved,
		public readonly ?int $charged,
		public readonly int $free_held,
		public readonly ?int $free_used
	) {
	}

	/**
	 * Whether the job ended and settled at the provider.
	 *
	 * @return bool
	 */
	public function is_settled(): bool {
		return in_array( $this->status, array( self::COMPLETED, self::FAILED, self::CANCELLED ), true ) && null !== $this->charged;
	}

	/**
	 * Whether the job ended (its parts are all final), settled or not.
	 *
	 * @return bool
	 */
	public function has_ended(): bool {
		return in_array( $this->status, array( self::COMPLETED, self::FAILED, self::CANCELLED ), true );
	}

	/**
	 * A batch by its ID, null when the provider does not report it.
	 *
	 * @param string $batch_id Batch ID.
	 * @return RemoteBatch|null
	 */
	public function batch( string $batch_id ): ?array {
		return $this->batches[ $batch_id ] ?? null;
	}
}
