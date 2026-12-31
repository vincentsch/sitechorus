<?php
/**
 * What a command writes straight to STDERR, kept instead of printed.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use php_user_filter;

/**
 * A filter on STDERR that keeps what passes instead of printing it, for
 * commands that write their progress to STDERR themselves, past WP-CLI's
 * logger.
 */
final class StderrCapture extends php_user_filter {

	private const NAME = 'sitechorus-tests-stderr';

	/**
	 * What passed since `start()`.
	 *
	 * @var string
	 */
	private static string $kept = '';

	/**
	 * The filter while it is on.
	 *
	 * @var resource|null
	 */
	private static $attached = null;

	/**
	 * Keep what is written to STDERR from now on.
	 */
	public static function start(): void {
		if ( ! in_array( self::NAME, stream_get_filters(), true ) ) {
			stream_filter_register( self::NAME, self::class );
		}

		self::$kept     = '';
		$filter         = stream_filter_append( STDERR, self::NAME, STREAM_FILTER_WRITE );
		self::$attached = false === $filter ? null : $filter;
	}

	/**
	 * Stop keeping and return what was written.
	 *
	 * @return string
	 */
	public static function stop(): string {
		if ( null !== self::$attached ) {
			stream_filter_remove( self::$attached );
			self::$attached = null;
		}

		return self::$kept;
	}

	/**
	 * Keep what passes, and pass nothing on.
	 *
	 * @param resource $in       Incoming buckets.
	 * @param resource $out      Outgoing buckets.
	 * @param int      $consumed Bytes consumed.
	 * @param bool     $closing  Whether the stream closes.
	 * @return int
	 */
	public function filter( $in, $out, &$consumed, bool $closing ): int {
		$bucket = stream_bucket_make_writeable( $in );

		while ( null !== $bucket ) {
			self::$kept .= $bucket->data;
			$consumed   += $bucket->datalen;
			$bucket      = stream_bucket_make_writeable( $in );
		}

		return PSFS_PASS_ON;
	}
}
