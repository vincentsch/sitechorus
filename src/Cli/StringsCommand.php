<?php
/**
 * `wp sitechorus strings`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Api\Cursor;
use SiteChorus\Api\StringsController;
use SiteChorus\Security\Actor;
use SiteChorus\Strings\StringsService;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * Texts of the active theme and plugins and of the site, translated per
 * language: list them, scan for them, and translate one.
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success or
 * dry run, 1 invalid arguments, 2 refused by a rule or validation, 3 not found.
 * Without `--user` the command line is trusted, as with every WP-CLI command;
 * with `--user` the command runs as that user and their permissions apply.
 */
final class StringsCommand {

	/**
	 * List texts with their translation in one language, as `GET /strings` does.
	 *
	 * ## OPTIONS
	 *
	 * [--edition=<edition>]
	 * : The language. Default: the first language that is not the main one.
	 *
	 * [--status=<status>]
	 * : Only untranslated or translated texts (a language pack's translation counts).
	 * ---
	 * default: all
	 * options:
	 *   - untranslated
	 *   - translated
	 *   - all
	 * ---
	 *
	 * [--domain=<domain>]
	 * : Only texts of this text domain, or of the theme or plugin with this slug.
	 *
	 * [--search=<words>]
	 * : Words in the original or the translation.
	 *
	 * [--gettext-context=<words>]
	 * : Words in the text's gettext context, without regard to case, as `context` does in `GET /strings` (WP-CLI keeps `--context` for itself). To find button texts, use --gettext-context=button.
	 *
	 * [--shown=<where>]
	 * : Only texts visitors see on the site's pages, or also those only the editors show (theme.json labels, pattern titles, patterns no template uses).
	 * ---
	 * default: all
	 * options:
	 *   - visitors
	 *   - all
	 * ---
	 *
	 * [--limit=<number>]
	 * : Texts per page, at most 200.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--cursor=<cursor>]
	 * : `next_cursor` of the previous page.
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
	 *     wp sitechorus strings list --edition=de --status=untranslated
	 *     wp sitechorus strings list --edition=de --status=untranslated --shown=visitors
	 *     wp sitechorus strings list --edition=de --search="Read more" --format=table
	 *     wp sitechorus strings list --edition=de --gettext-context=button
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $assoc_args, $table ): ?array {
				$after  = 0;
				$cursor = (string) ( $assoc_args['cursor'] ?? '' );

				if ( '' !== $cursor ) {
					$position = Cursor::decode( $cursor, StringsController::CURSOR, array( 'id' ) );

					if ( ! is_int( $position['id'] ) ) {
						$refusal = Cursor::invalid();
						throw $refusal;
					}

					$after = $position['id'];
				}

				$service = new StringsService();
				$page    = $service->list(
					Actor::command_line(),
					array(
						'edition' => (string) ( $assoc_args['edition'] ?? '' ),
						'status'  => (string) ( $assoc_args['status'] ?? 'all' ),
						'domain'  => (string) ( $assoc_args['domain'] ?? '' ),
						'search'  => (string) ( $assoc_args['search'] ?? '' ),
						'context' => (string) ( $assoc_args['gettext-context'] ?? '' ),
						'shown'   => (string) ( $assoc_args['shown'] ?? 'all' ),
					),
					max( 1, min( 200, (int) ( $assoc_args['limit'] ?? StringsService::PAGE_SIZE ) ) ),
					$after
				);

				if ( $table ) {
					$rows = array();

					foreach ( $page['items'] as $item ) {
						$translation = is_array( $item['translation'] ) ? $item['translation'] : ( is_array( $item['language_pack'] ) ? $item['language_pack'] : array() );
						$rows[]      = array(
							'id'            => $item['id'],
							'text'          => $item['text'],
							'context'       => (string) $item['context'],
							'translation'   => is_array( $translation['plural'] ?? null ) ? implode( ' | ', $translation['plural'] ) : (string) ( $translation['text'] ?? '' ),
							'translated_by' => (string) $item['translated_by'],
							'domain'        => $item['domain'],
						);
					}

					WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'text', 'context', 'translation', 'translated_by', 'domain' ) );

					return null;
				}

				return array(
					'items'       => $page['items'],
					'next_cursor' => null === $page['next'] ? null : Cursor::encode( StringsController::CURSOR, array( 'id' => $page['next'] ) ),
					'edition'     => $page['edition'],
					'counts'      => $page['counts'],
					'files'       => $service->files(),
					'next_step'   => $page['next_step'],
				);
			}
		);
	}

	/**
	 * Collect the texts of the active theme and plugins and the texts the site added, as `POST /strings/scan` does.
	 *
	 * Runs the whole scan now and prints its result; with `--background` it
	 * is queued like the screen's and the API's.
	 *
	 * ## OPTIONS
	 *
	 * [--background]
	 * : Queue the scan instead of running it now.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus strings scan
	 *     wp sitechorus strings scan --background
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function scan( array $args, array $assoc_args ): void {
		unset( $args );

		$dry_run    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$background = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'background', false );

		Output::run(
			static function () use ( $dry_run, $background ): array {
				$service = new StringsService();

				if ( $dry_run || $background ) {
					return $service->scan( Actor::command_line(), $dry_run );
				}

				return array(
					'action'  => StringsService::ACTION_SCAN,
					'dry_run' => false,
					'changed' => true,
					'scan'    => $service->scan_now( Actor::command_line() ),
				);
			}
		);
	}

	/**
	 * Translate a text into a language, or remove its translation, as `PUT /strings/{id}/translations/{edition}` does.
	 *
	 * Give one text, or one per plural form for a text with plural forms. An
	 * empty text (`""`) removes the translation, so the language pack's or
	 * the original shows. Placeholders such as `%s` must stay.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The text's ID from `wp sitechorus strings list`.
	 *
	 * <text>...
	 * : The translation, or one text per plural form.
	 *
	 * --edition=<edition>
	 * : The language, for example `de`.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus strings set 412 "Weiterlesen" --edition=de
	 *     wp sitechorus strings set 415 "%d Kommentar" "%d Kommentare" --edition=de
	 *     wp sitechorus strings set 412 "" --edition=de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		$id      = array_shift( $args );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run(
			static function () use ( $id, $args, $edition, $dry_run ): array {
				if ( null === $id || 1 !== preg_match( '/^[1-9][0-9]*$/', $id ) ) {
					$refusal = ServiceError::invalid(
						'sitechorus_invalid_parameter',
						__( 'Name the text by its ID, a positive whole number from "wp sitechorus strings list".', 'sitechorus' ),
						array( 'params' => array( 'id' => __( 'A positive whole number.', 'sitechorus' ) ) )
					);
					throw $refusal;
				}

				$service = new StringsService();
				$string  = $service->string( (int) $id );
				$body    = $string->has_plural() ? array( 'plural' => array_values( $args ) ) : array( 'text' => implode( ' ', $args ) );

				return $service->set( Actor::command_line(), (int) $id, $edition, $body, $dry_run );
			}
		);
	}
}
