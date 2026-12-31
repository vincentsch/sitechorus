<?php
/**
 * A file stream that stops taking bytes, like a full disk.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.CodeAnalysis.UnusedFunctionParameter -- A stream wrapper over real files, with the parameters PHP passes.

/**
 * A stream wrapper over the real files: `sitechorus-refusing:///tmp/a`
 * is `/tmp/a`. Writes stop after `$limit` bytes of each opened file, as
 * when the disk is full; everything else is the real file's.
 */
final class RefusingStream {

	public const SCHEME = 'sitechorus-refusing';

	/**
	 * How many bytes each opened file takes.
	 *
	 * @var int
	 */
	public static int $limit = PHP_INT_MAX;

	/**
	 * Whether a write was refused since `register()`.
	 *
	 * @var bool
	 */
	public static bool $refused = false;

	/**
	 * The context PHP sets.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * The real file.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Bytes written to this file.
	 *
	 * @var int
	 */
	private int $written = 0;

	/**
	 * Register the wrapper, without a limit.
	 */
	public static function register(): void {
		self::$limit   = PHP_INT_MAX;
		self::$refused = false;

		if ( ! in_array( self::SCHEME, stream_get_wrappers(), true ) ) {
			stream_wrapper_register( self::SCHEME, self::class );
		}
	}

	/**
	 * Remove the wrapper.
	 */
	public static function unregister(): void {
		if ( in_array( self::SCHEME, stream_get_wrappers(), true ) ) {
			stream_wrapper_unregister( self::SCHEME );
		}
	}

	/**
	 * The wrapper's address of a real path.
	 *
	 * @param string $path Absolute path.
	 */
	public static function url( string $path ): string {
		return self::SCHEME . '://' . $path;
	}

	/**
	 * The real path of an address.
	 *
	 * @param string $url Address.
	 */
	private static function path( string $url ): string {
		return substr( $url, strlen( self::SCHEME . '://' ) );
	}

	/**
	 * Open the real file.
	 *
	 * @param string      $url         Address.
	 * @param string      $mode        Mode.
	 * @param int         $options     Options.
	 * @param string|null $opened_path Opened path.
	 */
	public function stream_open( string $url, string $mode, int $options, ?string &$opened_path ): bool {
		$handle = @fopen( self::path( $url ), $mode );

		if ( false === $handle ) {
			return false;
		}

		$this->handle = $handle;

		return true;
	}

	/**
	 * Write up to the limit.
	 *
	 * @param string $data Bytes.
	 */
	public function stream_write( string $data ): int {
		$room = max( 0, self::$limit - $this->written );

		if ( strlen( $data ) > $room ) {
			self::$refused = true;
		}

		if ( 0 === $room || null === $this->handle ) {
			return 0;
		}

		$written        = (int) fwrite( $this->handle, substr( $data, 0, $room ) );
		$this->written += $written;

		return $written;
	}

	/**
	 * Read from the real file.
	 *
	 * @param int $count Bytes.
	 */
	public function stream_read( int $count ): string|false {
		return null === $this->handle ? false : fread( $this->handle, max( 1, $count ) );
	}

	/**
	 * Whether the real file is at its end.
	 */
	public function stream_eof(): bool {
		return null === $this->handle || feof( $this->handle );
	}

	/**
	 * Flush the real file.
	 */
	public function stream_flush(): bool {
		return null !== $this->handle && fflush( $this->handle );
	}

	/**
	 * Close the real file.
	 */
	public function stream_close(): void {
		if ( null !== $this->handle ) {
			fclose( $this->handle );
			$this->handle = null;
		}
	}

	/**
	 * The real file's details.
	 *
	 * @return array<int|string,int>|false
	 */
	public function stream_stat(): array|false {
		return null === $this->handle ? false : fstat( $this->handle );
	}

	/**
	 * A real path's details.
	 *
	 * @param string $url   Address.
	 * @param int    $flags Flags.
	 * @return array<int|string,int>|false
	 */
	public function url_stat( string $url, int $flags ): array|false {
		$path = self::path( $url );

		return file_exists( $path ) ? stat( $path ) : false;
	}

	/**
	 * Rename a real file.
	 *
	 * @param string $from Address.
	 * @param string $to   Address.
	 */
	public function rename( string $from, string $to ): bool {
		return @rename( self::path( $from ), self::path( $to ) );
	}

	/**
	 * Delete a real file.
	 *
	 * @param string $url Address.
	 */
	public function unlink( string $url ): bool {
		return @unlink( self::path( $url ) );
	}
}
