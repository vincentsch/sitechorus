<?php
/**
 * `wp sitechorus status`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Content\SiteStatus;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Where each language stands, in one line each.
 */
final class StatusCommand {

	/**
	 * Show one short summary per language, the setup checklist and what needs you.
	 *
	 * Counts posts and terms together. Prints JSON unless `--format=table`:
	 * `editions` (each with the counts and a `summary` sentence), and from
	 * the same service as `GET /status` and the Overview `setup` (the
	 * checklist, null for users who cannot manage SiteChorus), `attention`
	 * (at most eight things that need a person), `running_jobs` and
	 * `warnings`. The table lists the languages.
	 * Exit codes: 0 success, 1 invalid arguments, 2 refused.
	 *
	 * ## OPTIONS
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
	 *     wp sitechorus status
	 *     wp sitechorus status --format=table
	 *     wp sitechorus status | jq '.setup.steps[] | select(.current)'
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $table ): ?array {
				if ( $table ) {
					$coverage = ( new SiteStatus() )->coverage();
					WP_CLI\Utils\format_items( 'table', self::editions( $coverage->rows( Actor::command_line() ), $coverage->media( Actor::command_line() ) ), array( 'edition', 'name', 'state', 'up_to_date', 'outdated', 'missing', 'draft', 'unknown_baseline', 'conflicts', 'words_to_translate', 'images_missing' ) );
					return null;
				}

				return self::report( Actor::command_line() );
			}
		);
	}

	/**
	 * The JSON answer: per-language summaries, and the setup checklist,
	 * what needs a person, the runs working now and the warnings from the
	 * service behind `GET /status`.
	 *
	 * @param Actor $actor Who asks.
	 * @return array{editions:list<array<string,mixed>>,setup:mixed,attention:mixed,running_jobs:mixed,warnings:mixed}
	 */
	public static function report( Actor $actor ): array {
		$status = new SiteStatus();
		$site   = $status->status( $actor );

		return array(
			'editions'     => self::editions( $status->coverage()->rows( $actor ), $status->coverage()->media( $actor ) ),
			'setup'        => $site['setup'],
			'attention'    => $site['attention'],
			'running_jobs' => $site['running_jobs'],
			'warnings'     => $site['warnings'],
		);
	}

	/**
	 * Coverage rows summed per edition, with a sentence each, and the images
	 * that need texts in each language (`images_missing`, 0 for the main
	 * language).
	 *
	 * @param list<array<string,mixed>> $rows  Coverage rows by edition.
	 * @param list<array<string,mixed>> $media Images per language (`Coverage::media()`).
	 * @return list<array<string,mixed>>
	 */
	public static function editions( array $rows, array $media = array() ): array {
		$registry = new EditionRegistry();
		$counts   = array( 'total', 'up_to_date', 'outdated', 'missing', 'draft', 'unknown_baseline', 'needs_update', 'conflicts', 'words_to_translate', 'words_outdated' );
		$summed   = array();

		foreach ( $rows as $row ) {
			$id = (string) $row['edition'];

			if ( ! isset( $summed[ $id ] ) ) {
				$edition       = $registry->get( $id );
				$summed[ $id ] = array(
					'edition' => $id,
					'name'    => $edition->name,
					'state'   => $edition->state,
					'main'    => $registry->main()->id === $id,
				) + array_fill_keys( $counts, 0 );
			}

			foreach ( $counts as $count ) {
				$summed[ $id ][ $count ] += (int) $row[ $count ];
			}
		}

		$missing = array_column( $media, 'missing', 'edition' );

		foreach ( $summed as $id => $edition ) {
			$summed[ $id ]['images_missing'] = (int) ( $missing[ $id ] ?? 0 );
			$summed[ $id ]['summary']        = self::sentence( $edition );
		}

		return array_values( $summed );
	}

	/**
	 * One sentence about a language.
	 *
	 * @param array<string,mixed> $edition Summed counts.
	 * @return string
	 */
	private static function sentence( array $edition ): string {
		$parts = array(
			/* translators: %s: Number of items. */
			sprintf( __( '%s up to date', 'sitechorus' ), number_format_i18n( (int) $edition['up_to_date'] ) ),
			/* translators: %s: Number of items. */
			sprintf( __( '%s outdated', 'sitechorus' ), number_format_i18n( (int) $edition['outdated'] ) ),
			/* translators: %s: Number of items. */
			sprintf( __( '%s missing', 'sitechorus' ), number_format_i18n( (int) $edition['missing'] ) ),
		);

		if ( (int) $edition['draft'] > 0 ) {
			/* translators: %s: Number of items. */
			$parts[] = sprintf( _n( '%s draft', '%s drafts', (int) $edition['draft'], 'sitechorus' ), number_format_i18n( (int) $edition['draft'] ) );
		}

		if ( (int) $edition['unknown_baseline'] > 0 ) {
			/* translators: %s: Number of items. */
			$parts[] = sprintf( __( '%s not checked yet', 'sitechorus' ), number_format_i18n( (int) $edition['unknown_baseline'] ) );
		}

		$sentence = sprintf(
			/* translators: 1: Language name, 2: State, "live" or "hidden", 3: Counts, separated by commas, 4: Number of words. */
			__( '%1$s (%2$s): %3$s; %4$s words to translate.', 'sitechorus' ),
			(string) $edition['name'],
			'live' === $edition['state'] ? __( 'live', 'sitechorus' ) : __( 'hidden', 'sitechorus' ),
			implode( ', ', $parts ),
			number_format_i18n( (int) $edition['words_to_translate'] )
		);

		if ( (int) $edition['conflicts'] > 0 ) {
			/* translators: %s: Number of pages. */
			$sentence .= ' ' . sprintf( _n( '%s page needs a decision.', '%s pages need a decision.', (int) $edition['conflicts'], 'sitechorus' ), number_format_i18n( (int) $edition['conflicts'] ) );
		}

		return $sentence;
	}
}
