<?php
/**
 * WP-CLI output and exit codes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Security\Actor;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * Every SiteChorus command prints one JSON document with `schema_version`
 * and exits with a fixed code:
 *
 * - 0: success, including a dry run or preview;
 * - 1: invalid arguments or an unexpected failure (WP-CLI's own default),
 *   also a failure on the server such as a database that did not answer
 *   (`ErrorKind::Failed`), and a run that `--wait` stopped waiting for
 *   because it paused, which has not finished;
 * - 2: refused by a SiteChorus rule or validation;
 * - 3: a language, post or term was not found.
 */
final class Output {

	public const SCHEMA_VERSION = 1;

	public const EXIT_FAILED       = 1;
	public const EXIT_NOT_FINISHED = 1;
	public const EXIT_REFUSED      = 2;
	public const EXIT_NOT_FOUND    = 3;

	/**
	 * Run a command body and print its result or its error.
	 *
	 * @param callable      $body    Command body returning the result, or null when it printed its own output.
	 * @phpstan-param callable(): (array<string,mixed>|null) $body
	 * @param callable|null $code_of The exit code of a printed result, for a result that can end with another code than 0.
	 * @phpstan-param (callable(array<string,mixed>): int)|null $code_of
	 */
	public static function run( callable $body, ?callable $code_of = null ): void {
		try {
			$result = $body();
		} catch ( ServiceError $error ) {
			self::print_json(
				array(
					'schema_version' => self::SCHEMA_VERSION,
					'error'          => ErrorForReader::of( $error, Actor::command_line() )->to_array(),
				)
			);
			WP_CLI::halt( self::exit_code( $error ) );
		}

		if ( null === $result ) {
			return;
		}

		self::print_json( array( 'schema_version' => self::SCHEMA_VERSION ) + $result );
		$code = null === $code_of ? 0 : $code_of( $result );

		if ( 0 !== $code ) {
			WP_CLI::halt( $code );
		}
	}

	/**
	 * Exit code for a service error.
	 *
	 * @param ServiceError $error Error.
	 * @return int
	 */
	public static function exit_code( ServiceError $error ): int {
		return match ( $error->kind ) {
			ErrorKind::NotFound => self::EXIT_NOT_FOUND,
			ErrorKind::Failed   => self::EXIT_FAILED,
			default             => self::EXIT_REFUSED,
		};
	}

	/**
	 * Print data as pretty JSON.
	 *
	 * @param array<string,mixed> $data Data.
	 */
	private static function print_json( array $data ): void {
		WP_CLI::line( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}
