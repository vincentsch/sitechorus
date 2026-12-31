<?php
/**
 * `wp sitechorus conflicts`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Jobs\PostRuns;
use SiteChorus\Security\Actor;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\SyncReport;
use SiteChorus\Sync\TranslationActions;
use WP_CLI;

/**
 * Decisions: parts edited by hand whose original changed or was removed.
 *
 * Exit codes: 0 success or dry run, 1 invalid arguments, 2 refused, 3 not found.
 */
final class ConflictsCommand {

	/**
	 * List the decisions of a translation.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post the translation is made from, usually the original.
	 *
	 * --edition=<edition>
	 * : The language of the translation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus conflicts list 41 --edition=en
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		$id      = self::post_id( $args[0] ?? '' );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$table   = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $id, $edition, $table ): ?array {
				$report = ( new SyncReport() )->for_edition( Actor::command_line(), $id, $edition );

				if ( $table ) {
					WP_CLI\Utils\format_items( 'table', $report['conflicts'], array( 'key', 'reason', 'before', 'after', 'translation' ) );
					return null;
				}

				return array(
					'source_id'      => $report['source_id'],
					'edition'        => $edition,
					'translation_id' => $report['translation_id'],
					'conflicts'      => $report['conflicts'],
				);
			}
		);
	}

	/**
	 * Settle a decision: keep the text edited by hand, save a new text, or take a new translation of the part.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The post the translation is made from, usually the original.
	 *
	 * --edition=<edition>
	 * : The language of the translation.
	 *
	 * --part=<key>
	 * : The decision's key, from `conflicts list`.
	 *
	 * [--keep]
	 * : Keep the text edited by hand and accept the original's new version.
	 *
	 * [--text=<text>]
	 * : Save this text as the person's own, with the original's markers.
	 *
	 * [--take]
	 * : Translate the part anew with a translation source (a part the original no longer has is removed). The text edited by hand stays until the new text is applied.
	 *
	 * [--source=<source>]
	 * : With --take: the translation source. Defaults to the source that last updated the translation.
	 *
	 * [--quality=<quality>]
	 * : With --take and UnSpar: economy (one pass) or standard (adds a review pass). Default: the quality of the UnSpar card.
	 *
	 * [--yes]
	 * : With --take: start a paid run without asking.
	 *
	 * [--wait]
	 * : With --take: work through the run here until it ends. A run that pauses while its source cannot translate ends the wait with exit code 1.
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
	 *     wp sitechorus conflicts resolve 41 --edition=en --part=blocks/3/p --keep
	 *     wp sitechorus conflicts resolve 41 --edition=en --part=blocks/3/p --text="Water in the <1>morning</1>."
	 *     wp sitechorus conflicts resolve 41 --edition=en --part=blocks/3/p --take --source=wordpress-ai --yes --wait
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function resolve( array $args, array $assoc_args ): void {
		$id      = self::post_id( $args[0] ?? '' );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$key     = (string) ( $assoc_args['part'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$chosen  = array_filter(
			array(
				Conflicts::KEEP => (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'keep', false ),
				Conflicts::TEXT => isset( $assoc_args['text'] ),
				Conflicts::TAKE => (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'take', false ),
			)
		);

		if ( 1 !== count( $chosen ) ) {
			WP_CLI::error( 'Choose one of --keep, --text=<text> or --take.' );
		}

		$resolution = (string) array_key_first( $chosen );
		$text       = isset( $assoc_args['text'] ) ? (string) $assoc_args['text'] : null;

		if ( Conflicts::TAKE === $resolution ) {
			$source  = isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : null;
			$yes     = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false );
			$wait    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'wait', false );
			$options = isset( $assoc_args['quality'] ) ? array( 'quality' => (string) $assoc_args['quality'] ) : array();

			Output::run(
				static fn (): array => RunFlow::run(
					static fn ( bool $dry, ?string $estimate ): array => ( new PostRuns() )->take( Actor::command_line(), $id, $edition, $key, $source, $estimate, $dry, $options ),
					$dry_run,
					$yes,
					$wait
				),
				RunFlow::exit_code( ... )
			);
			return;
		}

		Output::run( static fn (): array => ( new TranslationActions() )->resolve_conflict( Actor::command_line(), $id, $edition, $key, $resolution, $text, $dry_run ) );
	}

	/**
	 * A post ID argument.
	 *
	 * @param string $arg Argument.
	 * @return int
	 */
	private static function post_id( string $arg ): int {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $arg ) ) {
			WP_CLI::error( 'Name the post by its ID, for example 41.' );
		}

		return (int) $arg;
	}
}
