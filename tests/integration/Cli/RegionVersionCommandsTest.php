<?php
/**
 * `wp sitechorus adapt`, `set-role` and `equivalents set`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Cli;

use ReflectionProperty;
use SiteChorus\Cli\AdaptCommand;
use SiteChorus\Cli\EquivalentsCommand;
use SiteChorus\Cli\Output;
use SiteChorus\Cli\SetRoleCommand;
use SiteChorus\Content\Equivalents;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

final class RegionVersionCommandsTest extends MarketsTestCase {

	/**
	 * A German page.
	 *
	 * @var int
	 */
	private int $guide;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// WP-CLI's helpers, which a real command line loads itself.
		if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
			require_once dirname( __DIR__, 3 ) . '/vendor/wp-cli/wp-cli/php/utils.php';
		}
	}

	public function set_up(): void {
		parent::set_up();

		$this->guide = $this->page( 'de', 'Ratgeber', 'ratgeber' );
	}

	/**
	 * A published page.
	 *
	 * @param string $edition Language.
	 * @param string $title   Title.
	 * @param string $slug    Slug.
	 * @return int
	 */
	private function page( string $edition, string $title, string $slug ): int {
		return $this->post_in(
			$edition,
			array(
				'post_type'  => 'page',
				'post_title' => $title,
				'post_name'  => $slug,
			)
		);
	}

	/**
	 * Run a command and read its JSON and exit code.
	 *
	 * @param callable $command The command.
	 * @return array{0:array<string,mixed>,1:int}
	 */
	private function run_command( callable $command ): array {
		( new ReflectionProperty( WP_CLI::class, 'capture_exit' ) )->setValue( null, true );
		$code = 0;
		ob_start();

		try {
			$command();
		} catch ( ExitException $exit ) {
			$code = $exit->getCode();
		} finally {
			$output = (string) ob_get_clean();
		}

		return array( (array) json_decode( $output, true ), $code );
	}

	public function test_adapt_makes_a_draft_as_the_api_does_and_a_dry_run_makes_nothing(): void {
		$adapt = fn ( array $options = array(), ?int $id = null ): array => $this->run_command( fn () => ( new AdaptCommand() )( array( (string) ( $id ?? $this->guide ) ), array( 'edition' => 'de-at' ) + $options ) );

		list( $dry, $code ) = $adapt( array( 'dry-run' => true ) );
		$this->assertSame( 0, $code );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertNull( $dry['post_id'] );
		$this->assertSame( 'adaptation', $dry['role'] );
		$this->assertStringStartsWith( 'Make a draft adapted version of "Ratgeber" for German (Austria).', $dry['summary'][0] );

		list( $made, $code ) = $adapt();
		$this->assertSame( 0, $code );
		$this->assertSame( array( 'copy', false, true ), array( $made['action'], $made['dry_run'], $made['changed'] ) );
		$this->assertStringStartsWith( 'Made a draft adapted version of "Ratgeber" for German (Austria).', $made['summary'][0] );
		$this->assertSame( 'draft', get_post_status( $made['post_id'] ) );
		$this->assertTrue( GroupMeta::is_adaptation( ObjectRef::post( $made['post_id'] ) ) );

		list( $taken, $code ) = $adapt();
		$this->assertSame( Output::EXIT_REFUSED, $code );
		$this->assertSame( 'sitechorus_edition_taken', $taken['error']['code'] );

		list( $missing, $code ) = $adapt( array(), 999999 );
		$this->assertSame( Output::EXIT_NOT_FOUND, $code );
		$this->assertSame( 'sitechorus_object_not_found', $missing['error']['code'] );
	}

	public function test_set_role_changes_it_and_none_ends_a_page_kept_only_in_its_language(): void {
		$set = fn ( string $role, array $options = array() ): array => $this->run_command( fn () => ( new SetRoleCommand() )( array( (string) $this->guide, $role ), $options ) );

		list( $dry ) = $set( 'market_only', array( 'dry-run' => true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( '', get_post_meta( $this->guide, GroupMeta::ROLE, true ) );

		list( $done, $code ) = $set( 'market_only' );
		$this->assertSame( 0, $code );
		$this->assertSame( 'market_only', $done['role'] );
		$this->assertTrue( $done['changed'] );

		list( $done ) = $set( 'none' );
		$this->assertNull( $done['role'] );
		$this->assertSame( '', get_post_meta( $this->guide, GroupMeta::ROLE, true ) );

		list( $refused, $code ) = $set( 'adaptation' );
		$this->assertSame( Output::EXIT_REFUSED, $code );
		$this->assertSame( 'sitechorus_not_a_translation', $refused['error']['code'] );
	}

	public function test_equivalents_set_takes_language_and_post_pairs_and_none_removes(): void {
		$other = $this->page( 'de-at', 'Ratgeber Österreich', 'ratgeber-oesterreich' );
		$set   = fn ( array $pairs, array $options = array() ): array => $this->run_command( fn () => ( new EquivalentsCommand() )->set( array( (string) $this->guide, ...$pairs ), $options ) );

		list( $dry ) = $set( array( 'de-at=' . $other ), array( 'dry-run' => true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( array(), Equivalents::of( $this->guide ) );

		list( $done, $code ) = $set( array( 'de-at=' . $other ) );
		$this->assertSame( 0, $code );
		$this->assertSame( array( 'de-at' => $other ), $done['equivalents'] );
		$this->assertSame( array( 'de' => $this->guide ), Equivalents::of( $other ), 'The other page leads back.' );

		list( $done ) = $set( array( 'de-at=none' ) );
		$this->assertSame( array(), $done['equivalents'] );
		$this->assertSame( array(), Equivalents::of( $other ) );

		list( $refused, $code ) = $set( array( 'xx=' . $other ) );
		$this->assertSame( Output::EXIT_NOT_FOUND, $code );
		$this->assertSame( 'sitechorus_edition_not_found', $refused['error']['code'] );
	}

	public function test_arguments_that_make_no_sense_are_refused_before_anything_happens(): void {
		$logger = new Execution();
		WP_CLI::set_logger( $logger );

		try {
			foreach (
				array(
					'by its ID'       => fn () => ( new AdaptCommand() )( array( 'ratgeber' ), array( 'edition' => 'de-at' ) ),
					'Name the role'   => fn () => ( new SetRoleCommand() )( array( (string) $this->guide, 'original' ), array() ),
					'<language>=none' => fn () => ( new EquivalentsCommand() )->set( array( (string) $this->guide, 'de-at' ), array() ),
				) as $sentence => $command
			) {
				list( , $code ) = $this->run_command( $command );
				$this->assertSame( 1, $code );
				$this->assertStringContainsString( $sentence, $logger->stderr );
			}
		} finally {
			WP_CLI::set_logger( null );
		}
	}
}
