<?php
/**
 * A command that waits for a run stops waiting when the run pauses: it
 * prints the run as it is then, says on STDERR how the run goes on and how
 * to follow it, and exits 1. A run that ends exits 0 as before.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use ReflectionProperty;
use SiteChorus\Cli\JobsCommand;
use SiteChorus\Cli\TranslateCommand;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\StderrCapture;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

final class PausedWaitCommandTest extends DeepLTestCase {

	private const FOLLOW = 'Follow it with: wp sitechorus jobs show ';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->save_key();
	}

	public function tear_down(): void {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, false );

		parent::tear_down();
	}

	/**
	 * A published post of a title and a paragraph.
	 *
	 * @param string $title Title.
	 * @return int
	 */
	private function note( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_title'   => $title,
				'post_excerpt' => '',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>Cut the herbs before they flower.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * Run a command as WP-CLI would, with the time it took.
	 *
	 * @param callable $command Command.
	 * @phpstan-param callable(): void $command
	 * @return array{document:array<string,mixed>,stderr:string,code:int,seconds:float}
	 */
	private function command( callable $command ): array {
		$logger = new Execution();
		$code   = 0;
		WP_CLI::set_logger( $logger );
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		StderrCapture::start();
		ob_start();
		$began = microtime( true );

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$seconds = microtime( true ) - $began;
			$printed = (string) ob_get_clean();
			$stderr  = StderrCapture::stop() . $logger->stderr;
			WP_CLI::set_logger( null );
		}

		$document = json_decode( $printed, true );
		$this->assertIsArray( $document, $printed );

		return array(
			'document' => $document,
			'stderr'   => $stderr,
			'code'     => $code,
			'seconds'  => $seconds,
		);
	}

	/**
	 * `wp sitechorus translate` with DeepL, confirmed and waiting.
	 *
	 * @param array<string,string> $options More options.
	 * @param list<int>            $ids     Posts.
	 * @return array{document:array<string,mixed>,stderr:string,code:int,seconds:float}
	 */
	private function translate( array $options, array $ids = array() ): array {
		return $this->command(
			static function () use ( $options, $ids ): void {
				( new TranslateCommand() )->__invoke(
					array_map( 'strval', $ids ),
					$options + array(
						'source' => 'deepl',
						'yes'    => true,
						'wait'   => true,
					)
				);
			}
		);
	}

	public function test_the_wait_ends_when_the_run_pauses_and_the_command_exits_1(): void {
		$post = $this->note( 'Cutting herbs' );
		$this->deepl->go_down( 500 );

		$result = $this->translate( array( 'edition' => 'de' ), array( $post ) );
		$job    = $result['document']['job'];

		$this->assertSame( 1, $result['code'], $result['stderr'] );
		$this->assertLessThan( 10.0, $result['seconds'], 'The wait ends at the pause, not after the next try.' );
		$this->assertCount( 1, $this->translations(), 'One call, which paused the run.' );
		$this->assertSame( 1, $result['document']['schema_version'] );
		$this->assertSame( 'running', $job['status'] );
		$this->assertSame( 'deepl', $job['paused']['source'] );
		$this->assertStringStartsWith( 'Paused: DeepL cannot translate right now. SiteChorus tries again at ', $job['paused']['sentence'] );
		$this->assertSame( array( 'waiting' ), array_column( $job['items'], 'status' ), 'STDOUT holds the run with its items.' );
		$this->assertStringContainsString( '0 of 1 done. ' . $job['paused']['sentence'] . "\n", $result['stderr'] );
		$this->assertStringContainsString( 'Stopped waiting while the run is paused. It goes on by itself in the background. ' . self::FOLLOW . $job['id'] . "\n", $result['stderr'] );
	}

	public function test_a_command_with_a_run_for_each_language_reports_every_run_and_exits_1(): void {
		$this->add_edition( 'fr', 'French' );
		$this->note( 'Cutting herbs' );
		$this->deepl->go_down( 500 );

		$result = $this->translate(
			array(
				'edition' => 'de,fr',
				'status'  => 'missing',
			)
		);
		$runs   = $result['document']['runs'];

		$this->assertSame( 1, $result['code'], $result['stderr'] );
		$this->assertCount( 2, $runs );
		$this->assertSame( array( array( 'de' ), array( 'fr' ) ), array_map( static fn ( array $run ): array => $run['job']['editions'], $runs ), 'The second language started after the first one paused.' );

		foreach ( $runs as $run ) {
			$this->assertSame( 'running', $run['job']['status'] );
			$this->assertIsArray( $run['job']['paused'] );
			$this->assertStringContainsString( self::FOLLOW . $run['job']['id'] . "\n", $result['stderr'] );
		}
	}

	public function test_without_background_tasks_the_terminal_says_when_the_run_goes_on(): void {
		$post = $this->note( 'Cutting herbs' );
		$this->deepl->go_down( 500 );
		$hide = static fn ( string $query ): string => str_starts_with( $query, 'SHOW TABLES LIKE' ) && str_contains( $query, 'actionscheduler' ) ? "SHOW TABLES LIKE 'sitechorus_no_such_table'" : $query;
		add_filter( 'query', $hide );

		try {
			$result = $this->translate( array( 'edition' => 'de' ), array( $post ) );
		} finally {
			remove_filter( 'query', $hide );
		}

		$this->assertSame( 1, $result['code'], $result['stderr'] );
		$this->assertStringContainsString( 'Stopped waiting while the run is paused. It goes on only once WordPress\'s background tasks work on this site. ' . self::FOLLOW . $result['document']['job']['id'], $result['stderr'] );
		$this->assertStringNotContainsString( 'in the background', $result['stderr'] );
	}

	public function test_a_run_that_ends_exits_0_and_a_retry_that_pauses_exits_1(): void {
		$post = $this->note( 'Cutting herbs' );
		$this->deepl->fail( '#^/v2/translate$#', 413 );

		$ended = $this->translate( array( 'edition' => 'de' ), array( $post ) );

		$this->assertSame( 0, $ended['code'], $ended['stderr'] );
		$this->assertSame( 'failed', $ended['document']['job']['status'] );
		$this->assertNull( $ended['document']['job']['paused'] );
		$this->assertStringNotContainsString( 'Stopped waiting', $ended['stderr'] );

		$this->deepl->go_down( 500 );
		$run   = (string) $ended['document']['job']['id'];
		$retry = $this->command(
			static function () use ( $run ): void {
				( new JobsCommand() )->retry(
					array( $run ),
					array(
						'yes'  => true,
						'wait' => true,
					)
				);
			}
		);

		$this->assertSame( 1, $retry['code'], $retry['stderr'] );
		$this->assertNotSame( $run, $retry['document']['job']['id'] );
		$this->assertSame( 'running', $retry['document']['job']['status'] );
		$this->assertIsArray( $retry['document']['job']['paused'] );
		$this->assertStringContainsString( self::FOLLOW . $retry['document']['job']['id'], $retry['stderr'] );
	}
}
