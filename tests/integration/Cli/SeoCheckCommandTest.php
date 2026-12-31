<?php
/**
 * `wp sitechorus seo check [--again] [--format=<format>]`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use ReflectionProperty;
use RuntimeException;
use SiteChorus\Cli\SeoCommand;
use SiteChorus\Content\LinkIndex;
use SiteChorus\Editions\EditionService;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Seo\SeoCheck;
use SiteChorus\Seo\SeoCheckState;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\EditionsTestCase;
use SiteChorus\Tests\Support\FieldsSeoPlugin;
use SiteChorus\Tests\Support\StderrCapture;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

/**
 * An English site with German live and French hidden, which is also the
 * language x-default points to.
 */
final class SeoCheckCommandTest extends EditionsTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German' );
		$this->add_edition( 'fr', 'French', false );
		$store = new SettingsStore();
		$store->save( $store->get()->with_x_default( 'fr' ) );
		( new LinkIndex() )->run_to_end();
	}

	public function tear_down(): void {
		SeoPlugins::use( null );
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );

		parent::tear_down();
	}

	/**
	 * What a command prints: its JSON document, or its table and log lines.
	 *
	 * @param array<string,string|bool> $options Options.
	 * @return array{string,string,string} Printed, logged and warnings.
	 */
	private function run_check( array $options ): array {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );
		ob_start();

		try {
			( new SeoCommand() )->check( array(), $options );
		} finally {
			$printed = (string) ob_get_clean();
			WP_CLI::set_logger( null );
		}

		return array( $printed, $logger->stdout, $logger->stderr );
	}

	/**
	 * The JSON document a command prints.
	 *
	 * @param array<string,string|bool> $options Options.
	 * @return array<string,mixed>
	 */
	private function document( array $options ): array {
		$document = json_decode( $this->run_check( $options )[0], true );
		$this->assertIsArray( $document );
		$this->assertSame( 1, $document['schema_version'] );
		unset( $document['schema_version'] );

		return $document;
	}

	/**
	 * Run a command that may end with an exit code, as a command line would.
	 *
	 * @param array<string,string|bool> $options Options.
	 * @return array{int,string,string,string} Exit code, printed, logged and what went to STDERR.
	 */
	private function run_to_exit( array $options ): array {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		$logger = new Execution();
		$code   = 0;
		WP_CLI::set_logger( $logger );
		StderrCapture::start();
		ob_start();

		try {
			( new SeoCommand() )->check( array(), $options );
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$printed = (string) ob_get_clean();
			$stderr  = StderrCapture::stop();
			WP_CLI::set_logger( null );
		}

		return array( $code, $printed, $logger->stdout, $stderr );
	}

	public function test_it_prints_the_stored_result_and_again_checks_first(): void {
		$never = $this->document( array() );
		$this->assertSame( 'never', $never['status'] );
		$this->assertNull( $never['findings'] );
		$this->assertSame( "SiteChorus has not checked this site yet.\n", $this->run_check( array( 'format' => 'table' ) )[1] );

		// A queued check gives way to the one the command runs.
		( new SeoCheck() )->start( Actor::system() );
		$queued = SeoCheckState::get()['running']['id'];

		$again = $this->document( array( 'again' => true ) );
		$this->assertSame( 'done', $again['status'] );
		$this->assertSame( array( 'x_default_hidden', 'edition_hidden' ), array_column( $again['findings'], 'code' ) );
		$this->assertSame(
			array(
				'error'   => 0,
				'warning' => 1,
				'notice'  => 1,
			),
			$again['counts']
		);
		$this->assertNull( SeoCheckState::running( $queued ) );

		// Without --again it prints the same, as the API answers it.
		$this->assertSame( $again, $this->document( array( 'format' => 'json' ) ) );
		$this->assertSame( $again, json_decode( (string) wp_json_encode( ( new SeoCheck() )->read( Actor::command_line() ) ), true ) );
	}

	public function test_the_table_has_one_row_per_finding_with_its_next_step(): void {
		[ $table, $log ] = $this->run_check(
			array(
				'again'  => true,
				'format' => 'table',
			)
		);
		$rows            = array_values( array_filter( array_map( 'trim', explode( "\n", $table ) ) ) );

		$this->assertNull( json_decode( $table, true ), 'Text, not JSON.' );
		$this->assertMatchesRegularExpression( '/severity\s*\|?\s*language\s*\|?\s*finding\s*\|?\s*next_step/', $table );
		$this->assertCount( 1, preg_grep( '/^\|?\s*warning\s*\|?\s*fr\s*\|?\s*French is hidden\. Pages get no x-default link until French goes live\.\s*\|?\s*Make French live, or choose another language under Settings → Addresses\.\s*\|?$/u', $rows ) );
		$this->assertCount( 1, preg_grep( '/^\|?\s*notice\s*\|?\s*fr\s*\|?\s*French is hidden, so search engines see none of its pages yet\.\s*\|?\s*wp sitechorus editions launch fr\s*\|?$/u', $rows ), 'The command, where there is one.' );
		$this->assertMatchesRegularExpression( '/^Checked (?:today|yesterday) at .+: 1 to look at\.\n$/', $log );

		// While a new check waits, the rows say that they are from the one before.
		( new SeoCheck() )->start( Actor::system() );
		$log = $this->run_check( array( 'format' => 'table' ) )[1];
		$this->assertMatchesRegularExpression( '/^These findings are from the check before, (?:today|yesterday) at .+\.\nChecking your pages…\n$/u', $log );
	}

	public function test_a_check_that_stops_before_its_end_exits_1_with_what_to_do(): void {
		$this->document( array( 'again' => true ) );

		// The SEO plugin breaks while the check reads it.
		SeoPlugins::use(
			new class() extends FieldsSeoPlugin {
				public function language_link_keys(): array {
					throw new RuntimeException( 'The SEO plugin broke.' );
				}
			}
		);
		$log      = (string) wp_tempnam( 'seo-check' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The check logs what broke.

		try {
			[ $code, $printed, , $stderr ] = $this->run_to_exit( array( 'again' => true ) );
			[ $table_code, , $table_log ]  = $this->run_to_exit(
				array(
					'again'  => true,
					'format' => 'table',
				)
			);
		} finally {
			ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores it.
			wp_delete_file( $log );
		}

		$document = json_decode( $printed, true );
		$this->assertSame( 1, $code );
		$this->assertSame( array( 'failed', 'wp sitechorus seo check --again' ), array( $document['status'] ?? null, $document['next_step']['wp_cli'] ?? null ) );
		$this->assertSame( array( 'x_default_hidden', 'edition_hidden' ), array_column( $document['findings'], 'code' ), 'The findings before stay.' );
		$this->assertMatchesRegularExpression( '/^The last check stopped before it was done\. These findings are from the check before, (?:today|yesterday) at .+\.$/m', $stderr );

		$this->assertSame( 1, $table_code );
		$this->assertMatchesRegularExpression( "/^The last check stopped before it was done\\. These findings are from the check before, (?:today|yesterday) at .+\\.\nCheck again\\. If it stops again, look in the site's error log\\.\n$/", $table_log );

		// Reading it afterwards succeeds.
		SeoPlugins::use( null );
		$this->assertSame( 'failed', $this->document( array() )['status'] );
	}

	public function test_a_step_that_takes_longer_than_two_minutes_ends_the_command_failed(): void {
		$this->document( array( 'again' => true ) );

		// Reading the SEO plugin takes three minutes.
		SeoPlugins::use(
			new class() extends FieldsSeoPlugin {
				public function language_link_keys(): array {
					$state                          = get_option( SeoCheckState::OPTION );
					$state['running']['stepped_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 3 * MINUTE_IN_SECONDS );
					update_option( SeoCheckState::OPTION, $state, false );

					return parent::language_link_keys();
				}
			}
		);

		[ $code, $printed, , $stderr ] = $this->run_to_exit( array( 'again' => true ) );

		$document = json_decode( $printed, true );
		$this->assertSame( 1, $code );
		$this->assertSame( array( 'failed', 'wp sitechorus seo check --again' ), array( $document['status'] ?? null, $document['next_step']['wp_cli'] ?? null ) );
		$this->assertSame( array( 'x_default_hidden', 'edition_hidden' ), array_column( $document['findings'], 'code' ), 'The findings before stay.' );
		$this->assertMatchesRegularExpression( '/^The last check stopped before it was done\. These findings are from the check before, (?:today|yesterday) at .+\.$/m', $stderr );
		$this->assertSame( SeoCheckState::FAILED, get_option( SeoCheckState::OPTION )['running']['status'], 'It is stored as failed.' );
	}

	public function test_a_site_without_findings_gets_the_sentence_alone(): void {
		$store = new SettingsStore();
		$store->save( $store->get()->with_x_default( null ) );
		( new EditionService() )->delete( Actor::system(), 'fr', null, true );

		[ $table, $log ] = $this->run_check(
			array(
				'again'  => true,
				'format' => 'table',
			)
		);

		$this->assertSame( '', trim( $table ) );
		$this->assertMatchesRegularExpression( '/^No problems found\. Checked (?:today|yesterday) at .+\.\n$/', $log );
	}
}
