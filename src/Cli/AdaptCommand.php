<?php
/**
 * `wp sitechorus adapt`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Make an adapted version of a page or post.
 */
final class AdaptCommand {

	/**
	 * Make an adapted version of a page or post for a language, as `POST /content/post/{id}/translations` with `role: "adaptation"` does.
	 *
	 * An adapted version starts as a draft copy and differs from its source
	 * on purpose, such as the Austrian version of a German page. Its source
	 * is the version the language's market page shows, whichever version of
	 * the page you name; without one it is the page you name. Changes of
	 * the source show on What changed, but no run and no automatic update
	 * ever writes the adapted version. Once published, it answers at the
	 * address of the market page. Prints JSON; exit codes: 0 success or dry
	 * run, 1 invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post ID of the page or post to adapt.
	 *
	 * --edition=<id>
	 * : The language of the adapted version.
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
	 *     wp sitechorus adapt 41 --edition=de-at --dry-run
	 *     wp sitechorus adapt 41 --edition=de-at
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the page or post by its ID, for example: 41.' );
		}

		$id      = (int) $args[0];
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run(
			static function () use ( $id, $edition, $dry_run ): array {
				$report = ( new PostCopier() )->copy( Actor::command_line(), $id, $edition, 'draft', $dry_run, role: GroupMeta::ROLE_ADAPTATION );

				return array(
					'action'  => $report['action'],
					'dry_run' => $dry_run,
					'changed' => true,
				) + $report;
			}
		);
	}
}
