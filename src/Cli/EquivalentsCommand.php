<?php
/**
 * `wp sitechorus equivalents`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\Equivalents;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Name the pages that stand for a page in other languages.
 */
final class EquivalentsCommand {

	/**
	 * The word that removes an equivalent, as the API's null does.
	 */
	private const NONE = 'none';

	/**
	 * Set or remove the equivalents of a page or post, as `PUT /content/post/{id}/equivalents` does.
	 *
	 * An equivalent is another page that stands for this one in a language,
	 * such as the review of an Austrian shop for the review of a German
	 * one. The language switcher leads there where the page has no version;
	 * search engines are not told. The other page gets this one back when
	 * it has none in this page's language yet. Languages you do not name
	 * keep theirs. Prints JSON; exit codes: 0 success or dry run, 1 invalid
	 * arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post ID.
	 *
	 * <equivalent>...
	 * : A language ID with the post ID of its equivalent, such as `de-at=123`, or with `none` to remove it.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus equivalents set 41 de-at=123 --dry-run
	 *     wp sitechorus equivalents set 41 de-at=123
	 *     wp sitechorus equivalents set 41 de-at=none
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the page or post by its ID, for example: 41 de-at=123.' );
		}

		$changes = array();

		foreach ( array_slice( $args, 1 ) as $pair ) {
			list( $edition, $id ) = array_pad( explode( '=', $pair, 2 ), 2, '' );

			if ( '' === $edition || ( self::NONE !== $id && 1 !== preg_match( '/^[1-9][0-9]*$/', $id ) ) ) {
				WP_CLI::error( sprintf( 'Name each equivalent as <language>=<post ID>, or <language>=%1$s to remove it, not "%2$s".', self::NONE, $pair ) );
			}

			$changes[ $edition ] = self::NONE === $id ? null : (int) $id;
		}

		$ref     = ObjectRef::post( (int) $args[0] );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run(
			static function () use ( $ref, $changes, $dry_run ): array {
				$report = ( new Equivalents() )->set( Actor::command_line(), $ref, $changes, $dry_run );

				// An empty map is an object in JSON too.
				$report['equivalents'] = (object) $report['equivalents'];

				return $report;
			}
		);
	}
}
