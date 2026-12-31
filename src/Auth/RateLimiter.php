<?php
/**
 * Rate limits of the OAuth endpoints.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Auth;

/**
 * Counts requests to the token, device and registration endpoints per IP
 * address and per client in fixed windows. Counters are short-lived
 * transients, so they need no table and vanish on their own.
 */
final class RateLimiter {

	public const TOKEN    = 'token';
	public const DEVICE   = 'device';
	public const REGISTER = 'register';

	/**
	 * Limits per endpoint: requests per window in seconds, per IP and per client.
	 *
	 * @return array<string,array<string,array{0:int,1:int}>>
	 */
	public static function limits(): array {
		$defaults = array(
			self::TOKEN    => array(
				'ip'     => array( 60, 60 ),
				'client' => array( 600, 60 ),
			),
			self::DEVICE   => array(
				'ip'     => array( 20, 60 ),
				'client' => array( 200, 60 ),
			),
			self::REGISTER => array(
				'ip' => array( 10, 3600 ),
			),
		);

		/**
		 * Filters the OAuth rate limits.
		 *
		 * @param array<string,array<string,array{0:int,1:int}>> $defaults Per endpoint (`token`, `device`, `register`) and key (`ip`, `client`): requests allowed and window in seconds.
		 */
		$limits = apply_filters( 'sitechorus_oauth_rate_limits', $defaults );

		return is_array( $limits ) ? $limits : $defaults;
	}

	/**
	 * Count a request and refuse it when a limit is reached.
	 *
	 * @param string $endpoint  `token`, `device` or `register`.
	 * @param string $ip        Client IP address.
	 * @param string $client_id Client ID, empty when unknown.
	 * @throws OAuthError With status 429 and `Retry-After` when a limit is reached.
	 */
	public function hit( string $endpoint, string $ip, string $client_id = '' ): void {
		$limits = self::limits()[ $endpoint ] ?? array();
		$keys   = array(
			'ip'     => $ip,
			'client' => $client_id,
		);
		$wait   = 0;

		foreach ( $keys as $kind => $value ) {
			if ( '' === $value || ! isset( $limits[ $kind ] ) ) {
				continue;
			}

			$wait = max( $wait, $this->count( $endpoint . '|' . $kind . '|' . $value, (int) $limits[ $kind ][0], max( 1, (int) $limits[ $kind ][1] ) ) );
		}

		if ( $wait > 0 ) {
			$refusal = new OAuthError( 'temporarily_unavailable', __( 'Too many requests. Wait a moment and try again.', 'sitechorus' ), 429, array( 'Retry-After' => (string) $wait ) );
			throw $refusal;
		}
	}

	/**
	 * Count one request in a window.
	 *
	 * @param string $key    Counter key.
	 * @param int    $max    Requests allowed per window.
	 * @param int    $window Window in seconds.
	 * @return int Seconds to wait when the limit is reached, else 0.
	 */
	private function count( string $key, int $max, int $window ): int {
		$name    = 'sitechorus_rl_' . md5( $key );
		$now     = time();
		$counter = get_transient( $name );
		$counter = is_array( $counter ) && isset( $counter['count'], $counter['reset_at'] ) && (int) $counter['reset_at'] > $now
			? array(
				'count'    => (int) $counter['count'],
				'reset_at' => (int) $counter['reset_at'],
			)
			: array(
				'count'    => 0,
				'reset_at' => $now + $window,
			);

		if ( $counter['count'] >= $max ) {
			return max( 1, $counter['reset_at'] - $now );
		}

		++$counter['count'];
		set_transient( $name, $counter, max( 1, $counter['reset_at'] - $now ) );

		return 0;
	}
}
