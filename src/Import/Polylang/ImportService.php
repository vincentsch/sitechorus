<?php
/**
 * Imports from Polylang: preview, start, read.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Jobs\NamedLock;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Support\ServiceError;

/**
 * The one service the import page, `POST /imports/polylang`,
 * `GET /imports/{id}` and `wp sitechorus import` call.
 *
 * - `preview()` reads everything and writes nothing: one report.
 * - `start()` runs only when nothing blocks: it records the import with
 *   the content policy chosen for each language, switches Polylang off
 *   (while both plugins are active, both would change addresses and
 *   queries), drops the stored address rules so the next request builds
 *   SiteChorus's, and queues the first batch.
 * - `get()` reads an import with its progress, report and verification.
 *
 * Polylang's data is never changed or deleted.
 */
final class ImportService {

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Records.
	 *
	 * @var ImportRecords
	 */
	private ImportRecords $records;

	/**
	 * Create the service.
	 *
	 * @param Policy|null        $policy  Permission policy.
	 * @param ImportRecords|null $records Records.
	 */
	public function __construct( ?Policy $policy = null, ?ImportRecords $records = null ) {
		$this->policy  = $policy ?? new Policy();
		$this->records = $records ?? new ImportRecords();
	}

	/**
	 * The report of an import, computed fresh, without writing anything.
	 *
	 * @param Actor                $actor            Actor.
	 * @param array<string,string> $content_policies Content policy (`hide` or `fallback`) by Polylang's language code; the others get `hide`, or keep the policy of the SiteChorus language they become.
	 * @return array{dry_run:bool,report:array<string,mixed>}
	 * @throws ServiceError When the site has no Polylang data, or a content policy is not possible.
	 */
	public function preview( Actor $actor, array $content_policies = array() ): array {
		$this->policy->require_import_polylang( $actor );

		$plan = $this->plan( $content_policies );

		return array(
			'dry_run' => true,
			'report'  => ImportReport::view( ImportReport::build( $plan, new ContentState() ) ),
		);
	}

	/**
	 * Start an import.
	 *
	 * @param Actor                $actor            Actor.
	 * @param bool                 $queue            Whether to queue the first batch (WP-CLI runs them itself).
	 * @param array<string,string> $content_policies Content policy (`hide` or `fallback`) by Polylang's language code; the others get `hide`, or keep the policy of the SiteChorus language they become.
	 * @return array<string,mixed> The import.
	 * @throws ServiceError When there is no Polylang data, a content policy is not possible, something blocks the import, or an import is running.
	 */
	public function start( Actor $actor, bool $queue = true, array $content_policies = array() ): array {
		$this->policy->require_import_polylang( $actor );

		$lock = new NamedLock( 'import', 3 );

		if ( ! $lock->acquire( 'start' ) ) {
			$refusal = self::running_error( '' );
			throw $refusal;
		}

		try {
			$running = $this->running();

			if ( null !== $running ) {
				$refusal = self::running_error( $running );
				throw $refusal;
			}

			$plan   = $this->plan( $content_policies );
			$report = ImportReport::build( $plan, new ContentState() );

			if ( ! $plan->runnable() ) {
				$refusal = ServiceError::refused(
					'sitechorus_import_blocked',
					__( 'The import cannot start yet. Each reason says what to do first.', 'sitechorus' ),
					array(
						'blocking'  => $plan->blocking,
						'next_step' => array( 'text' => $plan->blocking[0]['next_step']['text'] ),
					)
				);
				throw $refusal;
			}

			$record = $this->records->create(
				array(
					'user_id'    => $actor->user_id,
					'channel'    => $actor->channel,
					'client'     => $actor->client,
					'connection' => $actor->connection,
				),
				$report,
				$plan->object_count(),
				$plan->polylang_active,
				$plan->content_policies()
			);

			PolylangRecord::stored()->save( array( 'latest_import' => $record['id'] ) );
		} finally {
			$lock->release( 'start' );
		}//end try

		self::switch_off_polylang();

		if ( $queue ) {
			ImportRunner::schedule( (string) $record['id'] );
		}

		return $this->view( $record );
	}

	/**
	 * One import.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $id    Import ID.
	 * @return array<string,mixed>
	 * @throws ServiceError When there is no such import.
	 */
	public function get( Actor $actor, string $id ): array {
		$this->policy->require_import_polylang( $actor );

		$record = $this->records->find( $id );

		if ( null === $record ) {
			$refusal = ServiceError::not_found(
				'sitechorus_import_not_found',
				/* translators: %s: Import ID. */
				sprintf( __( 'There is no import with the ID "%s".', 'sitechorus' ), $id ),
				array( 'id' => $id )
			);
			throw $refusal;
		}

		return $this->view( $record );
	}

	/**
	 * The latest import, or null.
	 *
	 * @param Actor $actor Actor.
	 * @return array<string,mixed>|null
	 */
	public function latest( Actor $actor ): ?array {
		$this->policy->require_import_polylang( $actor );

		$latest = PolylangRecord::stored()->latest_import;
		$record = '' === $latest ? null : $this->records->find( $latest );

		return null === $record ? null : $this->view( $record );
	}

	/**
	 * Work through an import in this process until it ends, as WP-CLI does.
	 *
	 * @param Actor         $actor    Actor.
	 * @param string        $id       Import ID.
	 * @param callable|null $progress Receives the record after each batch.
	 * @phpstan-param (callable(array<string,mixed>): void)|null $progress
	 * @return array<string,mixed> The import.
	 */
	public function run_here( Actor $actor, string $id, ?callable $progress = null ): array {
		$this->get( $actor, $id );

		$runner = new ImportRunner( $this->records );

		do {
			$record = $runner->run( $id, false );

			if ( null !== $record && null !== $progress ) {
				$progress( $this->view( $record ) );
			}
		} while ( null !== $record && in_array( $record['status'], ImportRecords::ACTIVE, true ) );

		return $this->get( $actor, $id );
	}

	/**
	 * The ID of the import that is still working, or null.
	 *
	 * @return string|null
	 */
	public function running(): ?string {
		$latest = PolylangRecord::stored()->latest_import;
		$record = '' === $latest ? null : $this->records->find( $latest );

		return null !== $record && in_array( $record['status'], ImportRecords::ACTIVE, true ) ? $latest : null;
	}

	/**
	 * An import as callers read it.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return array<string,mixed>
	 */
	public function view( array $record ): array {
		$verification             = is_array( $record['verification'] ?? null ) ? $record['verification'] : array();
		$verification['problems'] = array_map(
			static fn ( mixed $problem ): array => ImportVerifier::view( is_array( $problem ) ? $problem : array() ),
			is_array( $verification['problems'] ?? null ) ? $verification['problems'] : array()
		);

		return array(
			'id'           => (string) $record['id'],
			'source'       => 'polylang',
			'status'       => (string) $record['status'],
			'step'         => (string) $record['step'],
			'started_at'   => (string) $record['started_at'],
			'finished_at'  => is_string( $record['finished_at'] ?? null ) ? $record['finished_at'] : null,
			'started_by'   => $record['started_by'],
			'progress'     => $record['progress'],
			'counts'       => $record['counts'],
			'report'       => ImportReport::view( is_array( $record['report'] ?? null ) ? $record['report'] : array() ),
			'skipped'      => array_map(
				static fn ( mixed $item ): array => is_array( $item ) ? $item + array( 'message' => ImportReport::skipped_message( $item ) ) : array(),
				is_array( $record['skipped'] ?? null ) ? $record['skipped'] : array()
			),
			'verification' => array(
				'passed'        => $verification['passed'] ?? null,
				'problems'      => $verification['problems'],
				'problem_count' => (int) ( $verification['problem_count'] ?? count( $verification['problems'] ) ),
			),
			'error'        => is_array( $record['error'] ?? null ) ? $record['error'] : null,
			'next_step'    => self::next_step( $record ),
		);
	}

	/**
	 * The plan of the site's Polylang data.
	 *
	 * @param array<string,string> $content_policies Content policies by Polylang's language code.
	 * @return ImportPlan
	 * @throws ServiceError When the site has no Polylang data, or a content policy is not possible.
	 */
	private function plan( array $content_policies = array() ): ImportPlan {
		$data = ( new PolylangReader() )->read();

		if ( ! $data->exists() ) {
			$refusal = ServiceError::not_found(
				'sitechorus_polylang_not_found',
				__( 'This site has no Polylang data.', 'sitechorus' ),
				array( 'next_step' => array( 'text' => __( 'Nothing to import. Add languages on SiteChorus → Languages instead.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		self::check_content_policies( $data, $content_policies );

		return ( new ImportPlanner() )->plan( $data, $content_policies );
	}

	/**
	 * Refuse content policies for languages Polylang does not have other
	 * than its default one, and values other than `hide` and `fallback`.
	 *
	 * @param PolylangData         $data             Polylang's data.
	 * @param array<string,string> $content_policies Content policies by Polylang's language code.
	 * @throws ServiceError When a content policy is not possible.
	 */
	private static function check_content_policies( PolylangData $data, array $content_policies ): void {
		$codes = array_values( array_diff( array_keys( $data->languages ), array( $data->default_language() ) ) );

		foreach ( $content_policies as $code => $policy ) {
			if ( in_array( (string) $code, $codes, true ) && in_array( $policy, ImportPlanner::CONTENT_POLICIES, true ) ) {
				continue;
			}

			$refusal = ServiceError::invalid(
				'sitechorus_invalid_content_policy',
				in_array( (string) $code, $codes, true )
					/* translators: %s: Polylang's language code. */
					? sprintf( __( 'The content policy of "%s" must be hide or fallback.', 'sitechorus' ), (string) $code )
					/* translators: %s: Language code. */
					: sprintf( __( 'Polylang has no language "%s" other than its default language.', 'sitechorus' ), (string) $code ),
				array(
					'language'  => (string) $code,
					'next_step' => array(
						/* translators: %s: Polylang's language codes, such as "de, fr". */
						'text' => sprintf( __( 'Name only these languages, each with hide or fallback: %s.', 'sitechorus' ), implode( ', ', $codes ) ),
					),
				)
			);
			throw $refusal;
		}//end foreach
	}

	/**
	 * Deactivate Polylang, so only SiteChorus changes addresses and queries.
	 * Its data stays. Nothing happens when it is not active.
	 *
	 * In this request Polylang's address rules are still loaded and, while
	 * SiteChorus waited for the import, its own hooks are not, so writing
	 * the rules now would store the wrong ones: the stored rules are
	 * dropped instead, and the next request builds them without Polylang.
	 */
	private static function switch_off_polylang(): void {
		$file = ImportPlanner::plugin_file();

		if ( null === $file ) {
			return;
		}

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		deactivate_plugins( $file );
		delete_option( 'rewrite_rules' );
		PolylangDetector::stop_waiting();
	}

	/**
	 * The refusal while an import is working.
	 *
	 * @param string $id ID of the import that is working, empty when unknown.
	 * @return ServiceError
	 */
	private static function running_error( string $id ): ServiceError {
		return ServiceError::refused(
			'sitechorus_import_running',
			__( 'An import from Polylang is already running. Follow it until it ends.', 'sitechorus' ),
			array(
				'import'    => '' === $id ? null : $id,
				'next_step' => array( 'text' => __( 'Follow the running import until it ends.', 'sitechorus' ) ),
			)
		);
	}

	/**
	 * What to do next with an import.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return array{text:string}
	 */
	private static function next_step( array $record ): array {
		return array(
			'text' => match ( (string) $record['status'] ) {
				ImportRecords::STATUS_DONE               => __( 'Open your site and check a few pages in each language, then check the linked translations ("Not checked yet" on Translations).', 'sitechorus' ),
				ImportRecords::STATUS_DONE_WITH_PROBLEMS => __( 'Fix each problem as its next step says, then start the import again; what already matches stays as it is.', 'sitechorus' ),
				ImportRecords::STATUS_FAILED             => __( 'Fix the reason the import stopped, then start it again; it continues where everything still matches.', 'sitechorus' ),
				default                                  => __( 'Follow the import until it ends. You can leave this page and come back.', 'sitechorus' ),
			},
		);
	}
}
