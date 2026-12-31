<?php
/**
 * `wp sitechorus site-texts`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Options\SiteTextsService;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * The site title, the tagline and other site texts in each language.
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success or
 * dry run, 1 invalid arguments, 2 refused by a rule or validation, 3 not found.
 * Without `--user` the command line is trusted, as with every WP-CLI command;
 * with `--user` the command runs as that user and their permissions apply.
 */
final class SiteTextsCommand {

	/**
	 * List every site text in every language, as `GET /site-texts` does.
	 *
	 * `main` is the main language's text, the site's own option. Each other
	 * language has its own text, or null where the main text shows.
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
	 *     wp sitechorus site-texts list
	 *     wp sitechorus site-texts list --format=table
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
			static function () use ( $table ): ?array {
				$texts = ( new SiteTextsService() )->get( Actor::command_line() );

				if ( ! $table ) {
					$texts['texts'] = self::json( $texts['texts'] );

					return $texts;
				}

				$rows    = array();
				$columns = array( 'key', 'label', $texts['main_edition'] );

				foreach ( $texts['texts'] as $text ) {
					$row = array(
						'key'                  => (string) $text['key'],
						'label'                => (string) $text['label'],
						$texts['main_edition'] => (string) ( $text['main'] ?? '' ),
					);

					foreach ( is_array( $text['editions'] ) ? $text['editions'] : array() as $edition => $value ) {
						$row[ (string) $edition ] = is_string( $value ) ? $value : '';
						$columns[]                = (string) $edition;
					}

					$rows[] = $row;
				}

				WP_CLI\Utils\format_items( 'table', $rows, array_values( array_unique( $columns ) ) );

				return null;
			}
		);
	}

	/**
	 * Set or remove site texts of a language other than the main one, as `PUT /site-texts/{edition}` does.
	 *
	 * Each text is `<key>=<text>`. An empty text (`blogname=`) removes the
	 * language's own, so the main text shows. Texts not named stay as they
	 * are. The main language's texts are the site's own: change them under
	 * Settings → General.
	 *
	 * ## OPTIONS
	 *
	 * <text>...
	 * : One or more `<key>=<text>`, such as `blogdescription="Gemüse aus unserem Garten"`.
	 *
	 * --edition=<edition>
	 * : The language, for example `de`.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus site-texts set --edition=de blogdescription="Gemüse aus unserem Garten" blogname=
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run(
			static function () use ( $args, $edition, $dry_run ): array {
				$report          = ( new SiteTextsService() )->update( Actor::command_line(), $edition, array( 'texts' => self::texts( $args ) ), $dry_run );
				$report['texts'] = is_array( $report['texts'] ?? null ) ? self::json( $report['texts'] ) : $report['texts'];

				return $report;
			}
		);
	}

	/**
	 * The texts named as `<key>=<text>`: an empty text removes it (null).
	 *
	 * @param string[] $args Positional arguments.
	 * @phpstan-param list<string> $args
	 * @return array<string,string|null>
	 * @throws ServiceError When an argument has no `=`.
	 */
	public static function texts( array $args ): array {
		$texts = array();

		foreach ( $args as $arg ) {
			$parts = explode( '=', $arg, 2 );

			if ( 2 !== count( $parts ) || '' === $parts[0] ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: %s: The argument as given. */
					sprintf( __( 'Write each site text as <key>=<text>, such as blogname="Mein Blog", or blogname= to remove it. "%s" has no "=".', 'sitechorus' ), $arg ),
					array( 'params' => array( 'text' => __( 'Each text needs a key and an equals sign.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}

			$texts[ $parts[0] ] = '' === $parts[1] ? null : $parts[1];
		}

		return $texts;
	}

	/**
	 * Texts as JSON: `editions` stays an object when there are no other languages.
	 *
	 * @param array<int,mixed> $texts Texts.
	 * @return list<mixed>
	 */
	private static function json( array $texts ): array {
		return array_values(
			array_map(
				static function ( mixed $text ): mixed {
					if ( is_array( $text ) && is_array( $text['editions'] ?? null ) ) {
						$text['editions'] = (object) $text['editions'];
					}

					return $text;
				},
				$texts
			)
		);
	}
}
