<?php
/**
 * `PATCH /sources/{id}` says what it did, or on a dry run would do, one
 * sentence per changed setting, and lists the changed settings in
 * `fields`. A key is named by its last four characters at most: in the
 * answers, in Activity, in WP-CLI's output and in the error of a key DeepL
 * refuses.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sources;

use ReflectionProperty;
use SiteChorus\Cli\SourcesCommand;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeDeepL;
use SiteChorus\Tests\Support\StderrCapture;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

final class SourceChangeSummaryTest extends DeepLTestCase {

	/**
	 * A key shaped like DeepL's that DeepL does not know.
	 */
	private const UNKNOWN_KEY = 'f0e1d2c3-b4a5-4968-8776-6554433221a0:fx';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function tear_down(): void {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );

		parent::tear_down();
	}

	/**
	 * `PATCH /sources/{id}`.
	 *
	 * @param string              $id   Source.
	 * @param array<string,mixed> $body Body.
	 * @return array<string,mixed>
	 */
	private function change( string $id, array $body ): array {
		$response = $this->api( 'PATCH', '/sources/' . $id, array(), $body );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $this->data( $response );
	}

	public function test_a_key_and_a_cap_saved_together_are_named_in_their_tense_and_in_fields(): void {
		$body    = array(
			'api_key'     => FakeDeepL::FREE_KEY,
			'monthly_cap' => 100000,
		);
		$dry_run = $this->change( 'deepl', $body + array( 'dry_run' => true ) );

		$this->assertTrue( $dry_run['dry_run'] );
		$this->assertTrue( $dry_run['changed'] );
		$this->assertSame( array( 'api_key', 'monthly_cap' ), $dry_run['fields'] );
		$this->assertSame( array( 'Would save the DeepL key ending in 3f9a.', 'Would set the monthly cap of DeepL to 100,000 characters.' ), $dry_run['summary'] );
		$this->assertSame( array(), $this->deepl->requests, 'A dry run contacts nobody.' );

		$real = $this->change( 'deepl', $body );

		$this->assertFalse( $real['dry_run'] );
		$this->assertSame( array( 'api_key', 'monthly_cap' ), $real['fields'] );
		$this->assertSame( array( 'Saved the DeepL key ending in 3f9a.', 'Set the monthly cap of DeepL to 100,000 characters.' ), $real['summary'] );

		// The same cap again: nothing changes, and the answer says so.
		$same = $this->change( 'deepl', array( 'monthly_cap' => 100000 ) );

		$this->assertFalse( $same['changed'] );
		$this->assertSame( array(), $same['fields'] );
		$this->assertSame( array( 'Nothing changed.' ), $same['summary'] );
		$this->assertSame(
			array( 'Nothing would change.' ),
			$this->change(
				'deepl',
				array(
					'monthly_cap' => 100000,
					'dry_run'     => true,
				)
			)['summary']
		);

		// The cap and automatic updates, then the key removed.
		$this->assertSame(
			array( 'Would remove the monthly cap of DeepL.' ),
			$this->change(
				'deepl',
				array(
					'monthly_cap' => null,
					'dry_run'     => true,
				)
			)['summary']
		);
		$both = $this->change(
			'deepl',
			array(
				'auto_update' => true,
				'monthly_cap' => null,
			)
		);
		$this->assertSame( array( 'monthly_cap', 'auto_update' ), $both['fields'], 'In the order key, cap, quality, automatic updates, whatever the order of the request.' );
		$this->assertSame( array( 'Removed the monthly cap of DeepL.', 'Turned on automatic updates with DeepL.' ), $both['summary'] );
		$this->assertSame(
			array( 'Would turn off automatic updates with DeepL.' ),
			$this->change(
				'deepl',
				array(
					'auto_update' => false,
					'dry_run'     => true,
				)
			)['summary']
		);

		$this->assertSame(
			array( 'Would remove the DeepL key.' ),
			$this->change(
				'deepl',
				array(
					'api_key' => null,
					'dry_run' => true,
				)
			)['summary']
		);
		$removed = $this->change( 'deepl', array( 'api_key' => null ) );
		$this->assertSame( array( 'api_key' ), $removed['fields'] );
		$this->assertSame( array( 'Removed the DeepL key.' ), $removed['summary'] );

		// Without a key saved, removing it changes nothing.
		$again = $this->change( 'deepl', array( 'api_key' => null ) );
		$this->assertSame( array(), $again['fields'] );
		$this->assertSame( array( 'Nothing changed.' ), $again['summary'] );

		// No answer and no Activity entry holds more of the key than its last four characters.
		foreach ( array( $dry_run, $real, $same, $both, $removed, $again, $this->activity() ) as $answer ) {
			$this->assertStringNotContainsString( FakeDeepL::FREE_KEY, (string) wp_json_encode( $answer ) );
			$this->assertStringNotContainsString( 'a1b2c3d4', (string) wp_json_encode( $answer ) );
			$this->assertStringNotContainsString( '0e1f2a3b3f9a', (string) wp_json_encode( $answer ) );
		}
	}

	public function test_a_source_without_a_key_names_its_cap_in_its_own_unit(): void {
		$cap = $this->change( 'wordpress-ai', array( 'monthly_cap' => 20000 ) );

		$this->assertSame( array( 'monthly_cap' ), $cap['fields'] );
		$this->assertSame( array( 'Set the monthly cap of WordPress AI to 20,000 words.' ), $cap['summary'] );
	}

	public function test_wp_cli_prints_the_summary_on_the_dry_run_and_the_real_call(): void {
		foreach ( array( true, false ) as $dry_run ) {
			$stream = fopen( 'php://memory', 'r+' );
			wp_set_current_user( $this->admin() );
			ob_start();

			try {
				( new SourcesCommand( $stream ) )->set( array( 'deepl' ), array( 'monthly-cap' => '500000' ) + ( $dry_run ? array( 'dry-run' => true ) : array() ) );
			} finally {
				$output = (string) ob_get_clean();
				fclose( $stream );
			}

			$printed = json_decode( $output, true );

			$this->assertIsArray( $printed, $output );
			$this->assertSame( array( 'monthly_cap' ), $printed['fields'] );
			$this->assertSame( array( $dry_run ? 'Would set the monthly cap of DeepL to 500,000 characters.' : 'Set the monthly cap of DeepL to 500,000 characters.' ), $printed['summary'] );
		}
	}

	public function test_neither_wp_cli_nor_the_error_of_a_refused_key_shows_the_key(): void {
		foreach ( array( true, false ) as $dry_run ) {
			$saved = $this->key_command( FakeDeepL::FREE_KEY, $dry_run );

			$this->assertSame( 0, $saved['code'], $saved['printed'] );
			$this->assertSame( array( ( $dry_run ? 'Would save' : 'Saved' ) . ' the DeepL key ending in 3f9a.' ), $saved['document']['summary'] );
			$this->assert_no_key( FakeDeepL::FREE_KEY, $saved['printed'] . $saved['stderr'] );
		}

		// `sources set` prints the source with the key saved.
		foreach ( array( true, false ) as $dry_run ) {
			$set = $this->cli( static fn () => ( new SourcesCommand() )->set( array( 'deepl' ), array( 'monthly-cap' => '400000' ) + ( $dry_run ? array( 'dry-run' => true ) : array() ) ) );

			$this->assertSame( 0, $set['code'], $set['printed'] );
			$this->assertSame( array( 'monthly_cap' ), $set['document']['fields'] );
			$this->assertStringContainsString( '3f9a', $set['printed'], 'The key is named by its last four characters.' );
			$this->assert_no_key( FakeDeepL::FREE_KEY, $set['printed'] . $set['stderr'] );
		}

		// A key DeepL refuses, through the API and through WP-CLI.
		$refused = $this->assert_error( $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => self::UNKNOWN_KEY ) ), 400, 'sitechorus_deepl_key_invalid' );
		$this->assertSame( 'api_key', $refused['data']['details']['errors'][0]['field'] );
		$this->assert_no_key( self::UNKNOWN_KEY, (string) wp_json_encode( $refused ) );

		$command = $this->key_command( self::UNKNOWN_KEY, false );
		$this->assertSame( 2, $command['code'], 'Refused.' );
		$this->assertSame( 'sitechorus_deepl_key_invalid', $command['document']['error']['code'] ?? null, $command['printed'] );
		$this->assert_no_key( self::UNKNOWN_KEY, $command['printed'] . $command['stderr'] );
		$this->assert_no_key( self::UNKNOWN_KEY, (string) wp_json_encode( $this->activity() ) );

		// DeepL itself refused it: the key went to DeepL and nowhere else.
		$sent = array_filter( $this->deepl->requests, static fn ( array $request ): bool => self::UNKNOWN_KEY === $request['key'] );
		$this->assertNotSame( array(), $sent, 'DeepL was asked.' );
		$this->assertSame( array( FakeDeepL::FREE ), array_values( array_unique( array_column( $sent, 'host' ) ) ) );
	}

	/**
	 * `wp sitechorus sources deepl key`, the key on standard input, as
	 * WP-CLI runs it.
	 *
	 * @param string $key     Key.
	 * @param bool   $dry_run Whether it is a dry run.
	 * @return array{document:array<string,mixed>,printed:string,stderr:string,code:int}
	 */
	private function key_command( string $key, bool $dry_run ): array {
		$stream = fopen( 'php://memory', 'r+' );
		fwrite( $stream, $key . "\n" );
		rewind( $stream );

		try {
			return $this->cli( static fn () => ( new SourcesCommand( $stream ) )->deepl( array( 'key' ), $dry_run ? array( 'dry-run' => true ) : array() ) );
		} finally {
			fclose( $stream );
		}
	}

	/**
	 * Run a command as WP-CLI does, for an administrator, and catch what it
	 * prints on both outputs and its exit code.
	 *
	 * @param callable $command The command.
	 * @return array{document:array<string,mixed>,printed:string,stderr:string,code:int}
	 */
	private function cli( callable $command ): array {
		$logger = new Execution();
		$code   = 0;
		WP_CLI::set_logger( $logger );
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		wp_set_current_user( $this->admin() );
		StderrCapture::start();
		ob_start();

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$printed = (string) ob_get_clean() . $logger->stdout;
			$stderr  = StderrCapture::stop() . $logger->stderr;
			WP_CLI::set_logger( null );
		}

		$document = json_decode( $printed, true );
		$this->assertIsArray( $document, $printed );

		return array(
			'document' => $document,
			'printed'  => $printed,
			'stderr'   => $stderr,
			'code'     => $code,
		);
	}

	/**
	 * Assert that a text holds no more of a key than its last four
	 * characters: neither the whole key, nor the key without its `:fx`,
	 * nor its start.
	 *
	 * @param string $key  Key.
	 * @param string $text Text.
	 */
	private function assert_no_key( string $key, string $text ): void {
		$bare = (string) preg_replace( '/:fx$/', '', $key );

		$this->assertStringNotContainsString( $key, $text );
		$this->assertStringNotContainsString( $bare, $text );
		$this->assertStringNotContainsString( substr( $bare, 0, 8 ), $text );
		$this->assertStringNotContainsString( substr( $bare, -12 ), $text );
	}

	/**
	 * Every Activity entry, newest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function activity(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test lookup.
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}sitechorus_activity ORDER BY id DESC", ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
