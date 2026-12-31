<?php
/**
 * Startup guard tests.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RuntimeGuardTest extends TestCase {

	/**
	 * @dataProvider guard_scenarios
	 */
	public function test_a_failed_requirement_shows_one_notice_and_stays_inert( string $scenario ): void {
		$script = dirname( __DIR__, 2 ) . '/tools/runtime-guard-smoke.php';
		$output = array();
		$status = 1;

		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $scenario ) . ' 2>&1', $output, $status );

		$this->assertSame( 0, $status, implode( "\n", $output ) );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function guard_scenarios(): array {
		return array(
			'old WordPress'   => array( 'core' ),
			'missing vendor/' => array( 'files' ),
		);
	}

	public function test_main_file_keeps_old_syntax_above_the_bootstrap(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/sitechorus.php' );
		$guards = substr( $source, 0, (int) strpos( $source, "require_once __DIR__ . '/vendor/autoload.php';" ) );

		$this->assertStringNotContainsString( 'declare(strict_types', $guards );
		$this->assertStringNotContainsString( '??', $guards );
		$this->assertStringNotContainsString( 'fn (', $guards );
		$this->assertDoesNotMatchRegularExpression( '/\)\s*:\s*\??[a-z]+\s*\{/i', $guards, 'Return types need PHP 7.' );
		$this->assertDoesNotMatchRegularExpression( '/\[\s*\]|=\s*\[/', $guards, 'Short array syntax needs PHP 5.4.' );

		$order = array(
			strpos( $source, "define( 'SITECHORUS_VERSION'" ),
			strpos( $source, 'version_compare( PHP_VERSION' ),
			strpos( $source, "version_compare( \$GLOBALS['wp_version']" ),
			strpos( $source, "is_readable( __DIR__ . '/vendor/autoload.php' )" ),
			strpos( $source, 'SiteChorus\Plugin::boot();' ),
		);

		$this->assertNotContains( false, $order );
		$sorted = $order;
		sort( $sorted );
		$this->assertSame( $sorted, $order, 'Guards must run in order: constants, PHP, WordPress, vendor, bootstrap.' );
	}
}
