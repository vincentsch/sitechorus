<?php
/**
 * `wp sitechorus import`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Import\Polylang\ImportPlanner;
use SiteChorus\Import\Polylang\ImportRecords;
use SiteChorus\Import\Polylang\ImportService;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Take a site over from Polylang: preview what an import does, run it here
 * with its verification, and read an import.
 *
 * Every command prints JSON with `schema_version` by default, the answer
 * of `POST /imports/polylang` and `GET /imports/{id}`; `--format=table`
 * prints the report's sections as text for people. Progress goes to
 * STDERR. Exit codes: 0 success or preview, 1 invalid arguments, 2
 * refused (nothing to import is 3, not found). Without `--user` the
 * command line is trusted, as with every WP-CLI command; with `--user`
 * the command runs as that user, who needs the right to manage SiteChorus.
 */
final class ImportCommand {

	/**
	 * Preview or run an import from Polylang.
	 *
	 * Reads Polylang's data from the database (Polylang may be active,
	 * inactive or deleted) and never changes it. Without `--dry-run` the
	 * import asks for confirmation, switches Polylang off and works through
	 * every batch here, then prints the import with its verification.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Print the report and change nothing.
	 *
	 * [--content-policy=<policy>]
	 * : What every language other than the main one lists where its own version is missing: `hide` (only its own pages; the switcher links its home where a page has no version) or `fallback` (the main language's page, kept out of search engines). Without it, `hide`, and a language SiteChorus already has keeps its own.
	 * ---
	 * options:
	 *   - hide
	 *   - fallback
	 * ---
	 *
	 * [--yes]
	 * : Start without asking.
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
	 *     wp sitechorus import polylang --dry-run --format=table
	 *     wp sitechorus import polylang --yes
	 *     wp sitechorus import polylang --content-policy=fallback --yes
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function polylang( array $args, array $assoc_args ): void {
		unset( $args );

		$table   = 'table' === ( $assoc_args['format'] ?? 'json' );
		$dry_run = isset( $assoc_args['dry-run'] ) && false !== $assoc_args['dry-run'];
		$yes     = isset( $assoc_args['yes'] ) && false !== $assoc_args['yes'];
		$policy  = isset( $assoc_args['content-policy'] ) ? (string) $assoc_args['content-policy'] : '';

		if ( '' !== $policy && ! in_array( $policy, ImportPlanner::CONTENT_POLICIES, true ) ) {
			WP_CLI::error( '--content-policy must be hide or fallback.' );
		}

		Output::run(
			static function () use ( $table, $dry_run, $yes, $policy ): ?array {
				$service  = new ImportService();
				$actor    = Actor::command_line();
				$policies = '' === $policy ? array() : self::every_language( $service, $actor, $policy );
				$preview  = $service->preview( $actor, $policies );

				if ( $dry_run ) {
					if ( $table ) {
						self::print_report( $preview['report'] );
						WP_CLI::line( 'Nothing was changed.' );

						return null;
					}

					return $preview + array( 'summary' => $preview['report']['changes'] );
				}

				if ( ! $yes ) {
					foreach ( $preview['report']['outside_changes'] as $sentence ) {
						RunFlow::say( (string) $sentence );
					}

					RunFlow::say( 'Nothing of Polylang is deleted.' );
					WP_CLI::confirm( 'Import from Polylang?' );
				}

				// Polylang is active and its code is loaded in this process: the batches run in a new one, without it.
				$elsewhere = defined( 'POLYLANG_VERSION' ) && null !== ImportPlanner::plugin_file();
				$import    = $service->start( $actor, false, $policies );

				if ( $elsewhere ) {
					RunFlow::say( 'Polylang is switched off. The import continues in a new process without it.' );
					WP_CLI::runcommand(
						'sitechorus import resume ' . $import['id'] . ( $table ? ' --format=table' : '' ),
						array(
							'launch'     => true,
							'exit_error' => true,
							'return'     => false,
						)
					);

					return null;
				}

				$import = self::run_here( $service, $actor, (string) $import['id'] );

				if ( $table ) {
					self::print_import( $import );

					return null;
				}

				return $import;
			}
		);
	}

	/**
	 * Continue an import in this process until it ends, for example after
	 * the site lost its background actions.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Import ID.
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
	 *     wp sitechorus import resume 01JD5A7K3Q8R2M4N6P8S0T2V4W
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function resume( array $args, array $assoc_args ): void {
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );
		$id    = (string) ( $args[0] ?? '' );

		Output::run(
			static function () use ( $table, $id ): ?array {
				$import = self::run_here( new ImportService(), Actor::command_line(), $id );

				if ( $table ) {
					self::print_import( $import );

					return null;
				}

				return $import;
			}
		);
	}

	/**
	 * Show an import: its status, progress, counts, verification and report.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Import ID.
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
	 *     wp sitechorus import show 01JD5A7K3Q8R2M4N6P8S0T2V4W --format=table
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function show( array $args, array $assoc_args ): void {
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );
		$id    = (string) ( $args[0] ?? '' );

		Output::run(
			static function () use ( $table, $id ): ?array {
				$import = ( new ImportService() )->get( Actor::command_line(), $id );

				if ( $table ) {
					self::print_import( $import );

					return null;
				}

				return $import;
			}
		);
	}

	/**
	 * One content policy for every language other than the main one.
	 *
	 * @param ImportService $service Service.
	 * @param Actor         $actor   Actor.
	 * @param string        $policy  `hide` or `fallback`.
	 * @return array<string,string>
	 */
	private static function every_language( ImportService $service, Actor $actor, string $policy ): array {
		$policies = array();

		foreach ( $service->preview( $actor )['report']['languages'] as $language ) {
			if ( true !== $language['main'] ) {
				$policies[ (string) $language['code'] ] = $policy;
			}
		}

		return $policies;
	}

	/**
	 * Work through an import here, with progress on STDERR.
	 *
	 * @param ImportService $service Service.
	 * @param Actor         $actor   Actor.
	 * @param string        $id      Import ID.
	 * @return array<string,mixed>
	 */
	private static function run_here( ImportService $service, Actor $actor, string $id ): array {
		$shown = '';

		return $service->run_here(
			$actor,
			$id,
			static function ( array $import ) use ( &$shown ): void {
				$line = sprintf( 'Importing… %d of %d done.', (int) $import['progress']['done'], (int) $import['progress']['total'] );

				if ( $line !== $shown && in_array( $import['status'], ImportRecords::ACTIVE, true ) ) {
					RunFlow::say( $line );
					$shown = $line;
				}
			}
		);
	}

	/**
	 * Print an import as text.
	 *
	 * @param array<string,mixed> $import Import.
	 */
	private static function print_import( array $import ): void {
		$verification = is_array( $import['verification'] ?? null ) ? $import['verification'] : array();

		WP_CLI::line( sprintf( 'Import %1$s: %2$s, %3$d of %4$d done.', (string) $import['id'], str_replace( '_', ' ', (string) $import['status'] ), (int) $import['progress']['done'], (int) $import['progress']['total'] ) );

		if ( true === ( $verification['passed'] ?? null ) ) {
			WP_CLI::line( 'Verification passed: everything matches Polylang.' );
		} elseif ( false === ( $verification['passed'] ?? null ) ) {
			WP_CLI::line( sprintf( 'Verification found %d problems:', (int) ( $verification['problem_count'] ?? 0 ) ) );

			foreach ( is_array( $verification['problems'] ?? null ) ? $verification['problems'] : array() as $problem ) {
				WP_CLI::line( '  - ' . (string) ( $problem['message'] ?? '' ) . ' Next: ' . (string) ( $problem['next_step']['text'] ?? '' ) );
			}
		}

		if ( is_array( $import['error'] ?? null ) ) {
			WP_CLI::line( sprintf( 'Stopped at the %1$s step: %2$s', (string) $import['error']['step'], (string) $import['error']['message'] ) );
		}

		WP_CLI::line( '' );
		WP_CLI::line( 'Counts' );

		foreach ( is_array( $import['counts'] ?? null ) ? $import['counts'] : array() as $name => $count ) {
			WP_CLI::line( sprintf( '  %-20s %s', str_replace( '_', ' ', (string) $name ), number_format( (int) $count ) ) );
		}

		self::lines( 'Skipped', array_map( static fn ( array $item ): string => (string) ( $item['message'] ?? '' ), is_array( $import['skipped'] ?? null ) ? $import['skipped'] : array() ) );

		WP_CLI::line( '' );
		WP_CLI::line( 'Next: ' . (string) ( $import['next_step']['text'] ?? '' ) );
	}

	/**
	 * Print a report's sections as text.
	 *
	 * @param array<string,mixed> $report Report.
	 */
	private static function print_report( array $report ): void {
		$have = array();

		foreach ( is_array( $report['languages'] ?? null ) ? $report['languages'] : array() as $language ) {
			$have[] = sprintf(
				'%1$s (%2$s, %3$s, %4$s): %5$s, %6$s at %7$s%8$s.',
				(string) $language['name'],
				(string) $language['code'],
				(string) $language['locale'],
				(string) $language['address'],
				'create' === $language['action'] ? 'added' : 'kept',
				(string) $language['state'],
				(string) $language['edition']['address_text'],
				true === $language['main'] ? ', main language' : ''
			);
		}

		foreach ( is_array( $report['content']['types'] ?? null ) ? $report['content']['types'] : array() as $type ) {
			$parts = array();

			foreach ( is_array( $type['languages'] ) ? $type['languages'] : array() as $code => $counts ) {
				$parts[] = sprintf( '%1$s %2$d (%3$d published, %4$d drafts)', (string) $code, (int) $counts['items'], (int) $counts['published'], (int) $counts['drafts'] );
			}

			$have[] = sprintf( '%1$s: %2$s; %3$d groups, %4$d linked pairs, %5$d without a language.', (string) $type['label'], array() === $parts ? '-' : implode( ', ', $parts ), (int) $type['groups'], (int) $type['linked_pairs'], (int) $type['without_language'] );
		}

		foreach ( is_array( $report['menus'] ?? null ) ? $report['menus'] : array() as $menu ) {
			$have[] = sprintf( 'Menu at %1$s: %2$s with %3$d other languages, %4$d switcher items.', (string) $menu['location_name'], (string) ( $menu['menu_name'] ?? $menu['menu'] ), count( (array) $menu['versions'] ), (int) $menu['switcher_items'] );
		}

		$have[] = sprintf( 'Texts: %1$d site titles and taglines, %2$d other texts.', (int) ( $report['strings']['site_texts'] ?? 0 ), (int) ( $report['strings']['catalogue'] ?? 0 ) );

		self::lines( 'What you have', $have );
		self::lines( 'What stays the same', (array) ( $report['stays_the_same'] ?? array() ) );
		self::lines( 'What will change', (array) ( $report['changes'] ?? array() ) );
		self::lines( 'What is not taken over', (array) ( $report['not_taken_over'] ?? array() ) );
		self::lines( 'Skipped', array_map( static fn ( array $item ): string => (string) ( $item['message'] ?? '' ), is_array( $report['skipped'] ?? null ) ? $report['skipped'] : array() ) );
		self::lines( 'What blocks the import', array_map( static fn ( array $reason ): string => (string) $reason['message'] . ' Next: ' . (string) $reason['next_step']['text'], is_array( $report['blocking'] ?? null ) ? $report['blocking'] : array() ) );
		self::lines( 'How to go back', array( (string) ( $report['going_back'] ?? '' ) ) );
	}

	/**
	 * A heading and its lines; nothing when there are none.
	 *
	 * @param string       $heading Heading.
	 * @param array<mixed> $lines   Lines.
	 */
	private static function lines( string $heading, array $lines ): void {
		$lines = array_values( array_filter( array_map( 'strval', $lines ), static fn ( string $line ): bool => '' !== $line ) );

		if ( array() === $lines ) {
			return;
		}

		WP_CLI::line( '' );
		WP_CLI::line( $heading );

		foreach ( $lines as $line ) {
			WP_CLI::line( '  - ' . $line );
		}
	}
}
