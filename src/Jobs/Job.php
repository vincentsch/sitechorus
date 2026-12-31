<?php
/**
 * A translation run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Security\Actor;

/**
 * One translation run as stored: what it translates, with which source and
 * for whom, its estimate, and the money it reserved and spent.
 *
 * A job starts as an estimate (`estimated`, valid for an hour) or directly
 * as `queued`; a confirmed start turns the estimate into the queued job
 * itself, so one estimate starts at most one run. The runner moves it to
 * `running` and finally to `done`, `cancelled` or `failed`.
 */
final class Job {

	public const KIND_TRANSLATE = 'translate';

	public const ESTIMATED = 'estimated';
	public const QUEUED    = 'queued';
	public const RUNNING   = 'running';
	public const DONE      = 'done';
	public const CANCELLED = 'cancelled';
	public const FAILED    = 'failed';

	public const STATUSES = array( self::ESTIMATED, self::QUEUED, self::RUNNING, self::DONE, self::CANCELLED, self::FAILED );

	/**
	 * Statuses of runs that still reserve money.
	 */
	public const ACTIVE = array( self::QUEUED, self::RUNNING );

	/**
	 * Statuses of runs that ended.
	 */
	public const FINISHED = array( self::DONE, self::CANCELLED, self::FAILED );

	public const OPERATION_RUN  = 'run';
	public const OPERATION_TAKE = 'take';

	/**
	 * Translate again: every part of existing translations anew with the
	 * current notes and glossary, as an update in which every part counts
	 * as changed; parts edited by hand stay.
	 */
	public const OPERATION_AGAIN = 'again';

	/**
	 * Translate again with the parts edited by hand included, which are
	 * translated again and unlocked.
	 */
	public const OPERATION_AGAIN_ALL = 'again_all';

	/**
	 * The operations of a run that translates again.
	 */
	public const AGAIN_OPERATIONS = array( self::OPERATION_AGAIN, self::OPERATION_AGAIN_ALL );

	/**
	 * Create a job.
	 *
	 * @param string              $id               ULID.
	 * @param string              $kind             `translate`.
	 * @param string              $operation        `run`, `take` for one decided part, or `again` and `again_all` to translate again.
	 * @param string              $part_key         The decision key of a `take`.
	 * @param string              $status           Status.
	 * @param string              $source           Translation source ID.
	 * @param array               $editions         Target editions.
	 * @phpstan-param list<string> $editions
	 * @param array<string,mixed> $selection        The selection as requested.
	 * @param string              $creation_status  `draft` or `publish` for new translations.
	 * @param string              $binding          Hash of everything an estimate is bound to.
	 * @param array<string,mixed> $estimate         The estimate.
	 * @param string              $unit             Unit of reservations and spending.
	 * @param bool                $paid             Whether the source spends money.
	 * @param int                 $reserved         Amount reserved against the monthly cap.
	 * @param int                 $spent            Amount spent so far, unclear calls included.
	 * @param float|null          $cost             Final cost in the source's unit, when known.
	 * @param string              $external_ref     Reference of an asynchronous source.
	 * @param int                 $attempts         Times the run was resumed after an interruption.
	 * @param string              $error_code       Why the run failed as a whole.
	 * @param int                 $user_id          Who started it.
	 * @param string              $channel          Where it was started from.
	 * @param string              $client           Client of a token login.
	 * @param string              $connection       Connection of a token login.
	 * @param bool                $cancel_requested Whether someone stopped it while an item ran.
	 * @param string              $created_at       Creation time (UTC, MySQL format).
	 * @param string|null         $expires_at       When an estimate expires.
	 * @param string|null         $started_at       When the runner started it.
	 * @param string|null         $finished_at      When it ended.
	 * @param RunPause|null       $paused           The pause while its source is down, null while it is not paused.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $kind,
		public readonly string $operation,
		public readonly string $part_key,
		public readonly string $status,
		public readonly string $source,
		public readonly array $editions,
		public readonly array $selection,
		public readonly string $creation_status,
		public readonly string $binding,
		public readonly array $estimate,
		public readonly string $unit,
		public readonly bool $paid,
		public readonly int $reserved,
		public readonly int $spent,
		public readonly ?float $cost,
		public readonly string $external_ref,
		public readonly int $attempts,
		public readonly string $error_code,
		public readonly int $user_id,
		public readonly string $channel,
		public readonly string $client,
		public readonly string $connection,
		public readonly bool $cancel_requested,
		public readonly string $created_at,
		public readonly ?string $expires_at,
		public readonly ?string $started_at,
		public readonly ?string $finished_at,
		public readonly ?RunPause $paused = null
	) {
	}

	/**
	 * Whether an operation translates again (`again` or `again_all`).
	 *
	 * @param string $operation Operation.
	 * @return bool
	 */
	public static function translates_again( string $operation ): bool {
		return in_array( $operation, self::AGAIN_OPERATIONS, true );
	}

	/**
	 * Whether the run translates again.
	 *
	 * @return bool
	 */
	public function is_again(): bool {
		return self::translates_again( $this->operation );
	}

	/**
	 * The source's options the run or estimate was made with, such as
	 * UnSpar's `quality`, as it keeps them with its estimate; empty for a
	 * source without options.
	 *
	 * @return array<string,string>
	 */
	public function run_options(): array {
		$options = $this->estimate['remote']['options'] ?? array();

		return is_array( $options ) ? array_map( 'strval', $options ) : array();
	}

	/**
	 * The job a retry of failed items retries, null for any other run.
	 *
	 * @return string|null
	 */
	public function retried(): ?string {
		$job = $this->selection[ Selection::FAILED_OF ] ?? null;

		return is_string( $job ) && '' !== $job ? $job : null;
	}

	/**
	 * Whether the run ended.
	 *
	 * @return bool
	 */
	public function is_finished(): bool {
		return in_array( $this->status, self::FINISHED, true );
	}

	/**
	 * Whether a finished run of a paid source that charges in its own unit
	 * (UnSpar's credits) reserved some and was charged nothing: the source
	 * did not charge it, because it waived the charge or because words it
	 * translated before covered everything. Never a free start: a run the
	 * free start covers reserves nothing.
	 *
	 * @param bool   $paid     Whether the source is paid.
	 * @param string $unit     The source's unit.
	 * @param string $status   The run's status.
	 * @param int    $reserved What it reserved, in the source's unit.
	 * @param int    $spent    What it spent, in the source's unit.
	 * @return bool
	 */
	public static function uncharged( bool $paid, string $unit, string $status, int $reserved, int $spent ): bool {
		return $paid && 'words' !== $unit && in_array( $status, self::FINISHED, true ) && $reserved > 0 && 0 === $spent;
	}

	/**
	 * Which kind of automatic run this is: `update` for an automatic update
	 * of existing translations, `new` for an automatic translation of new
	 * pages and posts, null for a run a person or a tool started. The kind
	 * is stored with the run's estimate (`automatic`); automatic runs
	 * stored before it was recorded are automatic updates.
	 *
	 * @return string|null
	 */
	public function automatic(): ?string {
		if ( Actor::CHANNEL_AUTOMATIC !== $this->channel ) {
			return null;
		}

		return RunRequest::AUTOMATIC_NEW === ( $this->estimate['automatic'] ?? null ) ? RunRequest::AUTOMATIC_NEW : RunRequest::AUTOMATIC_UPDATE;
	}

	/**
	 * The person (or command line) who started the run. The runner acts as
	 * them, never with SiteChorus's own rights.
	 *
	 * @return Actor
	 */
	public function initiator(): Actor {
		return Actor::initiator( $this->user_id, $this->channel, $this->client, $this->connection );
	}

	/**
	 * Whether a caller is the one the job was made for: the same user and,
	 * for a token login, the same connection.
	 *
	 * @param Actor $actor Caller.
	 * @return bool
	 */
	public function belongs_to( Actor $actor ): bool {
		return $actor->user_id === $this->user_id && $actor->connection === $this->connection;
	}
}
