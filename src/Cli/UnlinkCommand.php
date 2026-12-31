<?php
/**
 * `wp sitechorus unlink`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Take a post or term out of its translation group.
 */
final class UnlinkCommand {

	/**
	 * Unlink a post or term from its translations. Shows what would happen unless you pass --apply.
	 *
	 * Unlinking removes the recorded relationship, so the command only
	 * previews by default. If the original leaves, the member in the main
	 * language (or else the oldest) becomes the original. A group left with
	 * one member is removed. Prints JSON; exit codes: 0 success or preview,
	 * 1 invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <kind>
	 * : What to unlink.
	 * ---
	 * options:
	 *   - post
	 *   - term
	 * ---
	 *
	 * <id>
	 * : Post ID or term ID.
	 *
	 * [--apply]
	 * : Unlink. Without it, nothing changes.
	 *
	 * ## EXAMPLES
	 *
	 *     # See what unlinking post 34 would do, then do it.
	 *     wp sitechorus unlink post 34
	 *     wp sitechorus unlink post 34 --apply
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		list( $kind, $id ) = array_pad( $args, 2, '' );

		if ( ! in_array( $kind, ObjectRef::KINDS, true ) ) {
			WP_CLI::error( 'The first argument must be post or term.' );
		}

		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $id ) ) {
			WP_CLI::error( sprintf( 'Invalid ID "%s".', $id ) );
		}

		$apply = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'apply', false );

		Output::run( static fn (): array => ( new TranslationGroups() )->unlink( Actor::command_line(), new ObjectRef( $kind, (int) $id ), ! $apply ) );
	}
}
