<?php
/**
 * `wp sitechorus media`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Actor;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * The texts of media files in each language, and the image versions a
 * language's pages show instead of an image.
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success or
 * dry run, 1 invalid arguments, 2 refused by a rule or validation, 3 not found.
 * Without `--user` the command line is trusted, as with every WP-CLI command;
 * with `--user` the command runs as that user and their permissions apply.
 */
final class MediaCommand {

	/**
	 * Show the alt text, caption, title and description of a media file in every language, as `GET /media/{id}/texts` does.
	 *
	 * `main` holds the main language's texts, the file's own fields in
	 * WordPress. `editions` holds each other language's own texts, null where
	 * the main language's text shows instead (`from_main`).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID of the media file.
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
	 *     wp sitechorus media texts 57
	 *     wp sitechorus media texts 57 --format=table
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function texts( array $args, array $assoc_args ): void {
		$id    = self::id( $args );
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $id, $table ): ?array {
				$media = ( new MediaTextsService() )->get( Actor::command_line(), $id );

				if ( ! $table ) {
					return self::json( $media );
				}

				WP_CLI\Utils\format_items( 'table', self::rows( $media ), array_merge( array( 'edition' ), MediaTexts::FIELDS, array( 'from_main' ) ) );

				return null;
			}
		);
	}

	/**
	 * Set or remove the texts of a media file in a language other than the main one, as `PUT /media/{id}/texts/{edition}` does.
	 *
	 * A text sets the language's own. An empty value (`--alt=`) removes it,
	 * so the main language's text shows instead. Texts not named stay as they
	 * are. Each text is at most 1,000 characters. The main language's texts
	 * are the file's own fields: change them in the WordPress media library.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID of the media file.
	 *
	 * --edition=<edition>
	 * : The language, for example `de`.
	 *
	 * [--alt=<text>]
	 * : Alt text. Empty to remove it.
	 *
	 * [--caption=<text>]
	 * : Caption. Empty to remove it.
	 *
	 * [--title=<text>]
	 * : Title. Empty to remove it.
	 *
	 * [--description=<text>]
	 * : Description. Empty to remove it.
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
	 *     wp sitechorus media set-texts 57 --edition=de --alt="Tomatenpflanzen im Hochbeet" --caption=
	 *
	 * @subcommand set-texts
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set_texts( array $args, array $assoc_args ): void {
		$id      = self::id( $args );
		$edition = (string) ( $assoc_args['edition'] ?? '' );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		Output::run(
			static function () use ( $id, $edition, $assoc_args, $dry_run ): array {
				$report          = self::set( Actor::command_line(), $id, $edition, $assoc_args, $dry_run );
				$report['media'] = is_array( $report['media'] ?? null ) ? self::json( $report['media'] ) : $report['media'];

				return $report;
			}
		);
	}

	/**
	 * Show the image versions of an image, as `GET /media/{id}/versions` does.
	 *
	 * An image version is another image from the media library that a
	 * language's pages show wherever the image appears, with the image's own
	 * texts in that language. `versions` lists the languages with a version,
	 * `version_of` the languages where this image stands in for another one.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID of the image.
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
	 *     wp sitechorus media versions 57
	 *     wp sitechorus media versions 57 --format=table
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function versions( array $args, array $assoc_args ): void {
		$id    = self::id( $args );
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $id, $table ): ?array {
				$versions = ( new MediaVersionsService() )->get( Actor::command_line(), $id );

				if ( ! $table ) {
					return $versions;
				}

				WP_CLI\Utils\format_items( 'table', self::version_rows( $versions ), array( 'edition', 'shows', 'id', 'title' ) );
				WP_CLI::log( $versions['sentence'] );

				return null;
			}
		);
	}

	/**
	 * Set the image a language's pages show instead of an image, as `PUT /media/{id}/versions/{edition}` does.
	 *
	 * The language's front-end pages then show the other image wherever this
	 * one appears (featured images, content, galleries, the logo, the site
	 * icon, the images SEO plugins print), with this image's texts in that
	 * language. Use it for images with words in them. The main language
	 * always shows the image itself.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID of the image.
	 *
	 * --edition=<edition>
	 * : The language, for example `en`.
	 *
	 * --image=<id>
	 * : Attachment ID of the image to show instead.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus media set-version 57 --edition=en --image=58 --dry-run
	 *
	 * @subcommand set-version
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set_version( array $args, array $assoc_args ): void {
		$id      = self::id( $args );
		$edition = is_string( $assoc_args['edition'] ?? null ) ? $assoc_args['edition'] : '';
		$image   = is_string( $assoc_args['image'] ?? null ) && 1 === preg_match( '/^[1-9][0-9]*$/', $assoc_args['image'] ) ? (int) $assoc_args['image'] : null;
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( '' === $edition ) {
			WP_CLI::error( 'Name the language with --edition.' );
		}

		if ( null === $image ) {
			WP_CLI::error( 'Name the image to show instead by its attachment ID, for example --image=58.' );
		}

		Output::run( static fn (): array => ( new MediaVersionsService() )->set( Actor::command_line(), $id, $edition, $image, $dry_run ) );
	}

	/**
	 * Remove an image's version in a language, so its pages show the image itself again, as `DELETE /media/{id}/versions/{edition}` does.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Attachment ID of the image.
	 *
	 * --edition=<edition>
	 * : The language, for example `en`.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus media remove-version 57 --edition=en
	 *
	 * @subcommand remove-version
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function remove_version( array $args, array $assoc_args ): void {
		$id      = self::id( $args );
		$edition = is_string( $assoc_args['edition'] ?? null ) ? $assoc_args['edition'] : '';
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( '' === $edition ) {
			WP_CLI::error( 'Name the language with --edition.' );
		}

		Output::run( static fn (): array => ( new MediaVersionsService() )->remove( Actor::command_line(), $id, $edition, $dry_run ) );
	}

	/**
	 * One table row per language with a version, and per language where
	 * the image stands in for another one.
	 *
	 * @param array<string,mixed> $versions The image versions of an image.
	 * @return list<array<string,string>>
	 */
	public static function version_rows( array $versions ): array {
		$rows = array();

		foreach ( is_array( $versions['versions'] ?? null ) ? $versions['versions'] : array() as $entry ) {
			$rows[] = array(
				'edition' => (string) ( $entry['edition'] ?? '' ),
				'shows'   => 'version',
				'id'      => (string) ( $entry['image']['id'] ?? '' ),
				'title'   => (string) ( $entry['image']['title'] ?? '' ),
			);
		}

		foreach ( is_array( $versions['version_of'] ?? null ) ? $versions['version_of'] : array() as $entry ) {
			$rows[] = array(
				'edition' => (string) ( $entry['edition'] ?? '' ),
				'shows'   => 'instead of',
				'id'      => (string) ( $entry['image']['id'] ?? '' ),
				'title'   => (string) ( $entry['image']['title'] ?? '' ),
			);
		}

		return $rows;
	}

	/**
	 * Change the texts named in the options.
	 *
	 * @param Actor                     $actor      Actor.
	 * @param int                       $id         Attachment ID.
	 * @param string                    $edition    Edition ID.
	 * @param array<string,string|bool> $assoc_args Options.
	 * @param bool                      $dry_run    Only report.
	 * @return array<string,mixed>
	 */
	public static function set( Actor $actor, int $id, string $edition, array $assoc_args, bool $dry_run ): array {
		return ( new MediaTextsService() )->update( $actor, $id, $edition, self::changes( $assoc_args ), $dry_run );
	}

	/**
	 * The texts the options name: a value sets the text, an empty value
	 * removes it (null), and texts not named are left out.
	 *
	 * @param array<string,string|bool> $assoc_args Options.
	 * @return array<string,string|null>
	 * @throws ServiceError When a text option has no value, as in `--alt` without `=`.
	 */
	public static function changes( array $assoc_args ): array {
		$changes = array();

		foreach ( MediaTexts::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $assoc_args ) ) {
				continue;
			}

			$value = $assoc_args[ $field ];

			if ( ! is_string( $value ) ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: %s: Option name, such as "alt". */
					sprintf( __( 'Give --%1$s a value, such as --%1$s="…", or --%1$s= to remove the text.', 'sitechorus' ), $field ),
					array( 'params' => array( $field => __( 'This option needs a value.', 'sitechorus' ) ) )
				);
				throw $refusal;
			}

			$changes[ $field ] = '' === $value ? null : $value;
		}

		return $changes;
	}

	/**
	 * One table row per language, the main language first.
	 *
	 * @param array<string,mixed> $media Texts of a media file.
	 * @return list<array<string,string>>
	 */
	public static function rows( array $media ): array {
		$main = is_array( $media['main'] ?? null ) ? $media['main'] : array();
		$rows = array();

		$row = array( 'edition' => (string) ( $main['edition'] ?? '' ) );
		foreach ( MediaTexts::FIELDS as $field ) {
			$row[ $field ] = (string) ( $main[ $field ] ?? '' );
		}
		$row['from_main'] = '';
		$rows[]           = $row;

		foreach ( is_array( $media['editions'] ?? null ) ? $media['editions'] : array() as $edition => $texts ) {
			$texts = is_array( $texts ) ? $texts : array();
			$row   = array( 'edition' => (string) $edition );

			foreach ( MediaTexts::FIELDS as $field ) {
				$row[ $field ] = is_string( $texts[ $field ] ?? null ) ? $texts[ $field ] : '';
			}

			$row['from_main'] = implode( ', ', is_array( $texts['from_main'] ?? null ) ? $texts['from_main'] : array() );
			$rows[]           = $row;
		}

		return $rows;
	}

	/**
	 * The attachment ID argument.
	 *
	 * @param string[] $args Positional arguments.
	 * @phpstan-param list<string> $args
	 * @return int
	 */
	private static function id( array $args ): int {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $args[0] ?? '' ) ) {
			WP_CLI::error( 'Name the media file by its attachment ID, for example 57.' );
		}

		return (int) $args[0];
	}

	/**
	 * The texts as JSON: `editions` stays an object when there are none.
	 *
	 * @param array<string,mixed> $media Texts of a media file.
	 * @return array<string,mixed>
	 */
	private static function json( array $media ): array {
		$media['editions'] = (object) ( is_array( $media['editions'] ?? null ) ? $media['editions'] : array() );

		return $media;
	}
}
