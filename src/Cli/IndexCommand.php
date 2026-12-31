<?php
/**
 * `wp sitechorus index`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\Index;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Manage the language index.
 */
final class IndexCommand {

	/**
	 * Rebuild the language index from the languages and translation groups stored with posts and terms.
	 *
	 * The index is a fast copy of that data, so rebuilding is always safe.
	 * It also recounts each term's published posts of its own language.
	 * Prints JSON with the number of rows added, removed and changed.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would change without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus index rebuild --dry-run
	 *     wp sitechorus index rebuild
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function rebuild( array $args, array $assoc_args ): void {
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new Index() )->rebuild( Actor::command_line(), $dry_run ) );
	}
}
