<?php
/**
 * The bench's report file.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Bench;

/**
 * Collects the results of every bench test of one run and writes them to
 * `.lab/bench/latest.json` together, so one test never drops another's.
 */
final class BenchReport {

	/**
	 * Sections of this run.
	 *
	 * @var array<string,mixed>
	 */
	private static array $sections = array();

	/**
	 * Set a section and write the file.
	 *
	 * @param string $key  Section, such as `themes` or `admin`.
	 * @param mixed  $data Its results.
	 */
	public static function write( string $key, mixed $data ): void {
		self::$sections[ $key ] = $data;

		$file = dirname( __DIR__, 2 ) . '/.lab/bench/latest.json';
		wp_mkdir_p( dirname( $file ) );

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Bench report in the lab directory.
			$file,
			(string) wp_json_encode(
				array(
					'measured_at' => gmdate( 'c' ),
					'wordpress'   => get_bloginfo( 'version' ),
					'php'         => PHP_VERSION,
				) + self::$sections,
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			)
		);
	}
}
