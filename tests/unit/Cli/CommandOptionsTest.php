<?php
/**
 * The options of SiteChorus's WP-CLI commands.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;

final class CommandOptionsTest extends TestCase {

	public function test_no_option_takes_the_name_of_a_wp_cli_global_parameter(): void {
		$root    = dirname( __DIR__, 3 );
		$spec    = include $root . '/vendor/wp-cli/wp-cli/php/config-spec.php';
		$globals = array();

		foreach ( is_array( $spec ) ? $spec : array() as $name => $entry ) {
			if ( is_array( $entry ) && false !== ( $entry['runtime'] ?? false ) ) {
				$globals[] = (string) $name;
			}
		}

		// WP-CLI takes its global parameters (such as --context, --url and --user) wherever they stand, so a command never receives an option of the same name.
		$this->assertContains( 'context', $globals );

		$taken = array();
		$files = glob( $root . '/src/Cli/*.php' );

		$this->assertNotEmpty( $files );

		foreach ( false === $files ? array() : $files as $file ) {
			preg_match_all( '/^\s*\*\s*\[?--(?:\[no-\])?([a-z][a-z-]*)/m', (string) file_get_contents( $file ), $matches );

			foreach ( array_intersect( array_unique( $matches[1] ), $globals ) as $name ) {
				$taken[] = basename( $file ) . ': --' . $name;
			}
		}

		$this->assertSame( array(), $taken, 'These options never reach the command.' );
	}
}
