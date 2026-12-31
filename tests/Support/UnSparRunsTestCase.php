<?php
/**
 * Base class for tests of translation runs with UnSpar.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Security\Actor;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparService;

/**
 * The posts and German edition of `JobsTestCase` on an HTTPS site, with
 * the fake UnSpar answering on `https://app.unspar.com` and UnSpar
 * connected with a team key. After every test each answer the fake's API
 * gave is checked against UnSpar's pinned OpenAPI document.
 */
abstract class UnSparRunsTestCase extends JobsTestCase {

	protected FakeUnSpar $unspar;

	public function set_up(): void {
		parent::set_up();

		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		$_SERVER['HTTPS'] = 'on';
		delete_option( Connection::OPTION );
		delete_transient( UnSparService::BALANCE_TRANSIENT );

		$this->unspar = new FakeUnSpar();
		$this->unspar->install();

		( new UnSparService() )->connect_with_key( Actor::current(), $this->unspar->add_key(), false );

		HttpRecorder::reset();
		$this->unspar->requests    = array();
		$this->unspar->api_answers = array();
	}

	public function tear_down(): void {
		$problems = array();

		foreach ( $this->unspar->api_answers as $answer ) {
			$problems = array_merge( $problems, UnSparContract::problems( $answer['method'], $answer['path'], $answer['status'], $answer['body'] ) );
		}

		$this->unspar->uninstall();
		unset( $_SERVER['HTTPS'] );

		parent::tear_down();

		$this->assertSame( array(), $problems, 'Every answer of the fake UnSpar matches UnSpar\'s OpenAPI document.' );
	}

	/**
	 * The estimate of a run with UnSpar (`POST /jobs/estimate`).
	 *
	 * @param list<int>           $ids      Posts.
	 * @param list<string>        $editions Editions.
	 * @param array<string,mixed> $more     More fields.
	 * @return array<string,mixed>
	 */
	protected function unspar_estimate( array $ids, array $editions = array( 'de' ), array $more = array() ): array {
		$response = $this->api( 'POST', '/jobs/estimate', array(), self::unspar_body( $ids, $editions, $more ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	/**
	 * Start a run with UnSpar with a confirmed estimate.
	 *
	 * @param list<int>           $ids      Posts.
	 * @param list<string>        $editions Editions.
	 * @param array<string,mixed> $more     More fields.
	 * @return array{job:string,estimate:array<string,mixed>}
	 */
	protected function start_unspar( array $ids, array $editions = array( 'de' ), array $more = array() ): array {
		$estimate = $this->unspar_estimate( $ids, $editions, $more );
		$response = $this->api( 'POST', '/jobs', array(), self::unspar_body( $ids, $editions, $more ) + array( 'confirm_estimate' => $estimate['id'] ) );
		$this->assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array(
			'job'      => (string) $this->data( $response )['job']['id'],
			'estimate' => $estimate,
		);
	}

	/**
	 * The body of a run with UnSpar.
	 *
	 * @param list<int>           $ids      Posts.
	 * @param list<string>        $editions Editions.
	 * @param array<string,mixed> $more     More fields.
	 * @return array<string,mixed>
	 */
	protected static function unspar_body( array $ids, array $editions = array( 'de' ), array $more = array() ): array {
		return array(
			'selection' => array( 'ids' => $ids ),
			'editions'  => $editions,
			'source'    => 'unspar',
		) + $more;
	}

	/**
	 * One action of the runner, as Action Scheduler runs it once the
	 * request's next poll is due: the poll time is moved to now first.
	 *
	 * @param string     $job_id Run ID.
	 * @param float|null $budget Seconds per action.
	 */
	protected function poll_now( string $job_id, ?float $budget = null ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_poll_at = NULL WHERE job_id = %s', $wpdb->prefix . 'sitechorus_job_requests', $job_id ) );

		$this->action( $job_id, $budget );
	}

	/**
	 * Work through a run with every poll due at once, until it ends.
	 *
	 * @param string     $job_id  Run ID.
	 * @param float|null $budget  Seconds per action.
	 * @param int        $actions Most actions.
	 * @return array<string,mixed>
	 */
	protected function work_unspar( string $job_id, ?float $budget = null, int $actions = 60 ): array {
		$job = $this->job( $job_id );

		while ( in_array( $job['status'], array( 'queued', 'running' ), true ) && $actions-- > 0 ) {
			$this->poll_now( $job_id, $budget );
			$this->clear_retry_waits( $job_id );
			$job = $this->job( $job_id );
		}

		return $job;
	}

	/**
	 * The stored requests of a run.
	 *
	 * @param string $job_id Run ID.
	 * @return list<array<string,mixed>>
	 */
	protected function requests_of( string $job_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %s ORDER BY seq ASC', $wpdb->prefix . 'sitechorus_job_requests', $job_id ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The submissions of translation jobs the fake received.
	 *
	 * @return list<array<string,mixed>>
	 */
	protected function submissions(): array {
		return array_values( array_filter( $this->unspar->requests_to( '#^/api/v1/translation-jobs$#' ), static fn ( array $request ): bool => 'POST' === $request['method'] ) );
	}
}
