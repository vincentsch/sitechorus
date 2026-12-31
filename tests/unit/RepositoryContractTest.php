<?php
/**
 * Checks that the plugin header, readme and packaging rules agree.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RepositoryContractTest extends TestCase {

	private function read( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
	}

	/**
	 * @return array<string,string>
	 */
	private function headers( string $file ): array {
		preg_match_all( '/^[\s\*]*([A-Za-z ]+):\s*(.+)$/m', $this->read( $file ), $matches, PREG_SET_ORDER );

		$headers = array();
		foreach ( $matches as $match ) {
			$headers[ trim( $match[1] ) ] = trim( $match[2] );
		}

		return $headers;
	}

	public function test_plugin_header_matches_the_runtime_contract(): void {
		$plugin = $this->headers( 'sitechorus.php' );

		$this->assertSame( 'SiteChorus', $plugin['Plugin Name'] );
		$this->assertSame( 'sitechorus', $plugin['Text Domain'] );
		$this->assertSame( '8.2', $plugin['Requires PHP'] );
		$this->assertSame( '6.9', $plugin['Requires at least'] );
		$this->assertStringContainsString( "define( 'SITECHORUS_VERSION', '" . $plugin['Version'] . "' );", $this->read( 'sitechorus.php' ) );
	}

	public function test_readme_agrees_with_the_plugin_header(): void {
		$plugin = $this->headers( 'sitechorus.php' );
		$readme = $this->headers( 'readme.txt' );

		$this->assertSame( $plugin['Version'], $readme['Stable tag'] );
		$this->assertSame( $plugin['Requires PHP'], $readme['Requires PHP'] );
		$this->assertSame( $plugin['Requires at least'], $readme['Requires at least'] );
		$this->assertStringContainsString( 'SiteChorus is a free WordPress plugin for multilingual sites.', $this->read( 'readme.txt' ) );
		$this->assertStringContainsString( '= ' . $plugin['Version'] . ' =', $this->read( 'readme.txt' ) );
	}

	public function test_private_and_development_files_stay_out_of_git_and_the_package(): void {
		$gitignore  = $this->read( '.gitignore' );
		$distignore = array_map( 'trim', explode( "\n", $this->read( '.distignore' ) ) );

		foreach ( array( '/.vroni/', '/.lab/', '/vendor/' ) as $entry ) {
			$this->assertStringContainsString( $entry, $gitignore );
		}

		foreach ( array( '.vroni', '.lab', 'tests', 'tools', '.github', 'phpcs.xml.dist', 'phpstan.neon.dist', 'AGENTS.md', 'CONTRIBUTING.md' ) as $entry ) {
			$this->assertContains( $entry, $distignore );
		}
	}

	public function test_ci_runs_every_gate(): void {
		$composer = json_decode( $this->read( 'composer.json' ), true );
		$this->assertIsArray( $composer );

		$gates = array( '@test:unit', '@test:integration', '@lint:phpcs', '@analyse', '@audit:dependencies', '@package:smoke', '@plugin-check' );
		foreach ( $gates as $gate ) {
			$this->assertContains( $gate, $composer['scripts']['ci'] );
		}
	}

	public function test_plugin_code_never_sets_cookies_or_buffers_output(): void {
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			$code = (string) file_get_contents( (string) $file );

			foreach ( array( 'setcookie(', 'setrawcookie(', 'Set-Cookie', 'wp_set_auth_cookie(', '$_COOKIE[', 'ob_start(' ) as $forbidden ) {
				$this->assertStringNotContainsString( $forbidden, $code, basename( (string) $file ) . " uses {$forbidden}" );
			}
		}
	}
}
