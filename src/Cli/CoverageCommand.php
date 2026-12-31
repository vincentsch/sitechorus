<?php
/**
 * `wp sitechorus coverage`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\Coverage;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * How far each language is translated.
 */
final class CoverageCommand {

	/**
	 * Columns of the table.
	 */
	public const COLUMNS = array( 'edition', 'kind', 'type', 'total', 'up_to_date', 'outdated', 'missing', 'draft', 'unknown_baseline', 'needs_update', 'conflicts', 'words_to_translate', 'words_outdated' );

	/**
	 * Show how far each language is translated, as `GET /coverage` does.
	 *
	 * For each language, the originals and unlinked posts and terms of other
	 * languages are counted by the status of their translation. Posts and
	 * terms have rows of their own; `media` counts per language the images
	 * that need texts. Prints JSON (`{ by, items, counted, media }`) unless
	 * `--format=table`; exit codes: 0 success, 1 invalid arguments, 2 refused.
	 *
	 * ## OPTIONS
	 *
	 * [--by=<grouping>]
	 * : One row per language (`edition`), or per language and post type or taxonomy (`type`).
	 * ---
	 * default: edition
	 * options:
	 *   - edition
	 *   - type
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
	 *     wp sitechorus coverage
	 *     wp sitechorus coverage --by=type --format=table
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$by    = $assoc_args['by'] ?? Coverage::BY_EDITION;
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $by, $table ): ?array {
				$coverage = new Coverage();
				$rows     = $coverage->rows( Actor::command_line(), $by );

				if ( $table ) {
					WP_CLI\Utils\format_items( 'table', $rows, self::COLUMNS );
					return null;
				}

				return array(
					'by'      => $by,
					'items'   => $rows,
					'counted' => $coverage->counted(),
					'media'   => $coverage->media( Actor::command_line() ),
				);
			}
		);
	}
}
