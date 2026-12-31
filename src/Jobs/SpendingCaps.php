<?php
/**
 * Monthly spending caps of paid sources.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Jobs;

use SiteChorus\Admin\Labels;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\JobsTable;
use SiteChorus\Support\ServiceError;

/**
 * Checks and reserves a run's estimate against its source's monthly cap,
 * under a lock per source, so two starts never pass the cap together.
 *
 * This month's usage (calendar month, UTC) is everything spent, dispatched
 * calls with an unclear outcome included, plus what queued and running
 * runs still reserve. A run that ends releases its unused reservation;
 * what it dispatched stays counted.
 */
final class SpendingCaps {

	/**
	 * Jobs.
	 *
	 * @var JobsTable
	 */
	private JobsTable $jobs;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Lock per source.
	 *
	 * @var NamedLock
	 */
	private NamedLock $lock;

	/**
	 * Create the service.
	 *
	 * @param JobsTable|null     $jobs     Jobs.
	 * @param SettingsStore|null $settings Settings.
	 * @param NamedLock|null     $lock     Lock per source.
	 */
	public function __construct( ?JobsTable $jobs = null, ?SettingsStore $settings = null, ?NamedLock $lock = null ) {
		$this->jobs     = $jobs ?? new JobsTable();
		$this->settings = $settings ?? new SettingsStore();
		$this->lock     = $lock ?? new NamedLock( 'cap', 10 );
	}

	/**
	 * This month's usage of a source.
	 *
	 * @param string $source Source ID.
	 * @return array{month:string,spent:int,reserved:int,cap:int|null,remaining:int|null}
	 */
	public function usage( string $source ): array {
		$used = $this->jobs->usage( $source, self::month_start() );
		$cap  = $this->settings->get()->monthly_cap( $source );

		return array(
			'month'     => gmdate( 'Y-m' ),
			'spent'     => $used['spent'],
			'reserved'  => $used['reserved'],
			'cap'       => $cap,
			'remaining' => null === $cap ? null : max( 0, $cap - $used['spent'] - $used['reserved'] ),
		);
	}

	/**
	 * Reserve an amount for a run: under the source's lock, refuse it when
	 * it would pass the cap, else run the start that stores the reservation.
	 *
	 * @template T
	 * @param string       $source Source ID.
	 * @param int          $amount Amount in the source's unit.
	 * @param string       $unit   The unit, for the refusal.
	 * @param callable():T $start  Stores the run with its reservation.
	 * @return T
	 * @throws ServiceError `sitechorus_spending_cap_reached`, or `sitechorus_run_busy` when the lock cannot be taken.
	 */
	public function reserve( string $source, int $amount, string $unit, callable $start ): mixed {
		if ( ! $this->lock->acquire( $source ) ) {
			$refusal = ServiceError::refused( 'sitechorus_run_busy', __( 'Another run of this source is starting. Try again in a moment. Nothing was started.', 'sitechorus' ), array( 'source' => $source ) );
			throw $refusal;
		}

		try {
			$usage = $this->usage( $source );

			if ( null !== $usage['cap'] && $usage['spent'] + $usage['reserved'] + $amount > $usage['cap'] ) {
				$refusal = ServiceError::refused(
					'sitechorus_spending_cap_reached',
					sprintf(
						/* translators: 1: Monthly cap with its unit, such as "1 word" or "50,000 words", 2: Amount used or reserved this month, such as "0 words", 3: Amount this run needs, such as "790 words". */
						__( 'This run would pass your monthly cap of %1$s. Used or reserved this month: %2$s. This run needs %3$s. Nothing was started.', 'sitechorus' ),
						Labels::amount( $usage['cap'], $unit ),
						Labels::amount( $usage['spent'] + $usage['reserved'], $unit ),
						Labels::amount( $amount, $unit )
					),
					array(
						'source'   => $source,
						'cap'      => $usage['cap'],
						'unit'     => $unit,
						'spent'    => $usage['spent'],
						'reserved' => $usage['reserved'],
						'needed'   => $amount,
					)
				);
				throw $refusal;
			}//end if

			return $start();
		} finally {
			$this->lock->release( $source );
		}//end try
	}

	/**
	 * Start of the current calendar month (UTC, MySQL format).
	 *
	 * @return string
	 */
	public static function month_start(): string {
		return gmdate( 'Y-m-01 00:00:00' );
	}
}
