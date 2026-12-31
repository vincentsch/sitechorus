<?php
/**
 * A provider's price for the requests of a run.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

/**
 * What a remote job source's provider says the requests of a run cost:
 * per request its batch IDs (the item IDs), source words, billable words
 * (those that need translating), the free words of the allowance it uses,
 * its credits, the provider's `estimate_id` with its expiry, and the
 * fingerprint of the request as estimated (so a later submission can tell
 * whether it sends exactly these batches). For the whole estimate: the
 * account balance, the free words left before the run, the credits
 * missing, the purchase address, the resolved quality, the rate
 * (credits per so many words), and the batches left out because the
 * provider's server did not take even a request of that batch alone
 * (`too_large`; the estimate prices nothing for them).
 *
 * @phpstan-type RequestEstimate array{batches:list<string>,source_words:int,billable_words:int,free_words:int,credits:int,estimate_id:string,expires_at:string,fingerprint:string}
 */
final class RemoteEstimate {

	/**
	 * Create an estimate.
	 *
	 * @param array                                 $requests        Requests in order.
	 * @phpstan-param list<RequestEstimate> $requests
	 * @param int|null                              $available       The account's credits, null when unknown.
	 * @param int                                   $credits_missing Credits the account lacks for all requests.
	 * @param string|null                           $purchase_url    Where to buy them, null when nothing is missing.
	 * @param string                                $quality         Resolved quality.
	 * @param array{credits:int,per_words:int}|null $rate    Credits per so many words, null when unknown.
	 * @param int|null                              $free_words_left Free words of the allowance left before the run, null when unknown.
	 * @param array                                 $too_large       IDs of the batches left out as too large for one request, in order.
	 * @phpstan-param list<string> $too_large
	 */
	public function __construct(
		public readonly array $requests,
		public readonly ?int $available,
		public readonly int $credits_missing,
		public readonly ?string $purchase_url,
		public readonly string $quality,
		public readonly ?array $rate,
		public readonly ?int $free_words_left = null,
		public readonly array $too_large = array()
	) {
	}

	/**
	 * The credits of every request.
	 *
	 * @return int
	 */
	public function cost(): int {
		return array_sum( array_column( $this->requests, 'credits' ) );
	}

	/**
	 * Source words of every request.
	 *
	 * @return int
	 */
	public function source_words(): int {
		return array_sum( array_column( $this->requests, 'source_words' ) );
	}

	/**
	 * Billable words of every request.
	 *
	 * @return int
	 */
	public function billable_words(): int {
		return array_sum( array_column( $this->requests, 'billable_words' ) );
	}

	/**
	 * Free words of the allowance every request uses.
	 *
	 * @return int
	 */
	public function free_words(): int {
		return array_sum( array_column( $this->requests, 'free_words' ) );
	}

	/**
	 * Credits for a number of words at the rate, rounded up once; null
	 * without a rate.
	 *
	 * @param int                                   $words Words.
	 * @param array{credits:int,per_words:int}|null $rate  Rate.
	 * @return int|null
	 */
	public static function credits_for( int $words, ?array $rate ): ?int {
		if ( null === $rate || $rate['per_words'] < 1 ) {
			return null;
		}

		return $words <= 0 ? 0 : intdiv( $words * $rate['credits'] + $rate['per_words'] - 1, $rate['per_words'] );
	}

	/**
	 * The estimate when each request was priced as if the whole free
	 * allowance were left: from the second request on, the free words the
	 * earlier requests use are subtracted and the credits recomputed from
	 * the billable words at the rate, rounded up once. So the total is what
	 * the requests really cost when sent one after the other.
	 *
	 * @return self
	 */
	public function with_shared_allowance(): self {
		if ( count( $this->requests ) < 2 ) {
			return $this;
		}

		$left     = $this->free_words_left ?? max( array_column( $this->requests, 'free_words' ) );
		$requests = array();

		foreach ( $this->requests as $index => $request ) {
			$free = min( $request['free_words'], max( 0, $left ) );

			if ( $index > 0 && $free !== $request['free_words'] ) {
				$credits               = self::credits_for( $request['billable_words'] - $free, $this->rate );
				$request['credits']    = max( $request['credits'], $credits ?? $request['credits'] );
				$request['free_words'] = $free;
			}

			$left      -= $request['free_words'];
			$requests[] = $request;
		}

		$missing = null === $this->available ? $this->credits_missing : max( 0, array_sum( array_column( $requests, 'credits' ) ) - $this->available );

		return new self( $requests, $this->available, $missing, $this->purchase_url, $this->quality, $this->rate, $this->free_words_left, $this->too_large );
	}

	/**
	 * The estimate as stored data.
	 *
	 * @return array{requests:list<RequestEstimate>,available:int|null,credits_missing:int,purchase_url:string|null,quality:string,rate:array{credits:int,per_words:int}|null,free_words_left:int|null,too_large:list<string>}
	 */
	public function to_array(): array {
		return array(
			'requests'        => $this->requests,
			'available'       => $this->available,
			'credits_missing' => $this->credits_missing,
			'purchase_url'    => $this->purchase_url,
			'quality'         => $this->quality,
			'rate'            => $this->rate,
			'free_words_left' => $this->free_words_left,
			'too_large'       => $this->too_large,
		);
	}
}
