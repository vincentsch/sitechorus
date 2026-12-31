<?php
/**
 * `wp sitechorus import` on the Polylang fixture site.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use SiteChorus\Cli\ImportCommand;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\PolylangSite;

/**
 * @group polylang
 */
final class ImportCommandTest extends EditionsTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		PolylangSite::build();
		wp_set_current_user( 0 );
	}

	/**
	 * Run a command and return what it printed.
	 *
	 * @param callable $command The command.
	 */
	private function output( callable $command ): string {
		ob_start();

		try {
			$command();
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	/**
	 * Run a command and decode its JSON.
	 *
	 * @param callable $command The command.
	 * @return array<string,mixed>
	 */
	private function json( callable $command ): array {
		$output = $this->output( $command );
		$data   = json_decode( $output, true );

		$this->assertIsArray( $data, $output );
		$this->assertSame( 1, $data['schema_version'] ?? null );

		return $data;
	}

	public function test_one_content_policy_for_every_language_shows_in_the_dry_run(): void {
		$data      = $this->json(
			static fn () => ( new ImportCommand() )->polylang(
				array(),
				array(
					'dry-run'        => true,
					'content-policy' => 'fallback',
				)
			)
		);
		$languages = array_column( $data['report']['languages'], null, 'code' );

		$this->assertSame( 'fallback', $languages['de']['edition']['content_policy'] );
		$this->assertSame( 'fallback', $languages['fr']['edition']['content_policy'] );
		$this->assertContains( 'German lists show the English page where a German one is missing. Search engines are asked not to index German pages that show only English content.', $data['summary'] );

		$default = $this->json( static fn () => ( new ImportCommand() )->polylang( array(), array( 'dry-run' => true ) ) );
		$this->assertSame( 'hide', array_column( $default['report']['languages'], null, 'code' )['de']['edition']['content_policy'] );
	}

	public function test_the_dry_run_prints_the_report_as_json_by_default_and_as_text_for_people(): void {
		$data = $this->json( static fn () => ( new ImportCommand() )->polylang( array(), array( 'dry-run' => true ) ) );

		$this->assertTrue( $data['dry_run'] );
		$this->assertSame( array( 'en', 'de', 'fr' ), array_column( $data['report']['languages'], 'code' ) );
		$this->assertSame( $data['report']['changes'], $data['summary'] );

		$text = $this->output(
			static fn () => ( new ImportCommand() )->polylang(
				array(),
				array(
					'dry-run' => true,
					'format'  => 'table',
				)
			)
		);

		$this->assertNull( json_decode( $text, true ), 'Text, not JSON.' );

		foreach ( array( 'What you have', 'What stays the same', 'What will change', 'What is not taken over', 'How to go back', 'Deutsch (de, de_DE, /de/)', 'Nothing was changed.' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
	}

	public function test_the_import_runs_here_and_show_prints_it(): void {
		$import = $this->json( static fn () => ( new ImportCommand() )->polylang( array(), array( 'yes' => true ) ) );

		$this->assertSame( 'done', $import['status'] );
		$this->assertTrue( $import['verification']['passed'] );
		$this->assertSame( 'cli', $import['started_by']['channel'] );

		$shown = $this->json( static fn () => ( new ImportCommand() )->show( array( $import['id'] ), array() ) );
		$this->assertSame( $import['id'], $shown['id'] );
		$this->assertSame( 'done', $shown['status'] );

		$text = $this->output( static fn () => ( new ImportCommand() )->show( array( $import['id'] ), array( 'format' => 'table' ) ) );
		$this->assertStringContainsString( 'Import ' . $import['id'] . ': done', $text );
		$this->assertStringContainsString( 'Verification passed', $text );
		$this->assertStringContainsString( 'groups linked', $text );
	}
}
