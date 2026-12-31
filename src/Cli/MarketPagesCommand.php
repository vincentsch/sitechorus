<?php
/**
 * `wp sitechorus market-pages`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationState;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * The pages and archives a language shows as market pages, and leaving a
 * page out.
 */
final class MarketPagesCommand {

	/**
	 * List the pages, posts and archives a language shows as market pages, as `GET /content?edition=<id>&status=market_page` does.
	 *
	 * A language with market details that shows market pages shows the
	 * chosen kinds of pages, and the archives of the chosen categories, tags
	 * and other terms, of the nearest language of its fallback chain
	 * that shares its base language, at its own address, where it has no
	 * version of its own. Each item's
	 * `translations.<id>.url` is its market address. Prints JSON; exit
	 * codes: 0 success, 1 invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * --edition=<id>
	 * : The market language.
	 *
	 * [--kind=<kind>]
	 * : Only pages and posts, or only archives of terms.
	 * ---
	 * options:
	 *   - post
	 *   - term
	 * ---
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
	 *     wp sitechorus market-pages list --edition=de-at
	 *     wp sitechorus market-pages list --edition=de-at --kind=term
	 *     wp sitechorus market-pages list --edition=de-at --format=table
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_pages( array $args, array $assoc_args ): void {
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$kind    = (string) ( $assoc_args['kind'] ?? '' );
		$table   = 'table' === ( $assoc_args['format'] ?? 'json' );

		if ( '' === $edition ) {
			WP_CLI::error( 'Name the market language with --edition, for example --edition=de-at.' );
		}

		Output::run(
			static function () use ( $edition, $kind, $table ): ?array {
				$catalog = new ContentCatalog();
				$items   = array();
				$after   = null;

				do {
					$page  = $catalog->list(
						Actor::command_line(),
						array_filter(
							array(
								'edition' => $edition,
								'status'  => TranslationState::STATUS_MARKET_PAGE,
								'kind'    => $kind,
							)
						),
						200,
						$after,
						! $table
					);
					$items = array_merge( $items, $page['items'] );
					$after = $page['next'];
				} while ( null !== $after );

				if ( ! $table ) {
					return array(
						'edition' => $edition,
						'count'   => count( $items ),
						'items'   => $items,
					);
				}

				$rows = array();

				foreach ( $items as $item ) {
					$entry  = (array) ( $item['translations'] ?? array() );
					$entry  = (array) ( $entry[ $edition ] ?? array() );
					$rows[] = array(
						'kind'    => $item['kind'],
						'id'      => $item['id'],
						'type'    => $item['type'],
						'title'   => $item['title'],
						'edition' => $item['edition'],
						'url'     => $entry['url'] ?? '',
					);
				}

				WP_CLI\Utils\format_items( 'table', $rows, array( 'kind', 'id', 'type', 'title', 'edition', 'url' ) );

				return null;
			}
		);
	}

	/**
	 * Leave a page out of a market language, or show it there again, as `POST /content/post/{id}/market-page` does.
	 *
	 * Leaving it out applies to the original's whole group in that
	 * language: its market address then leads to its own address, and it is
	 * left untranslated there (`left_untranslated_by: "market"`). It can be
	 * set before the language shows market pages. Prints JSON; exit codes:
	 * 0 success or dry run, 1 invalid arguments, 2 refused, 3 not found.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The original's post ID.
	 *
	 * --edition=<id>
	 * : The market language.
	 *
	 * [--undo]
	 * : Show it in the market language again.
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
	 *     wp sitechorus market-pages leave-out 41 --edition=de-at
	 *     wp sitechorus market-pages leave-out 41 --edition=de-at --undo
	 *
	 * @subcommand leave-out
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function leave_out( array $args, array $assoc_args ): void {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the original by its post ID, for example: 41.' );
		}

		$ref     = new ObjectRef( ObjectRef::POST, (int) $args[0] );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$undo    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'undo', false );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run( static fn (): array => ( new MarketPages() )->set_shown( Actor::command_line(), $ref, $edition, $undo, $dry_run ) );
	}
}
