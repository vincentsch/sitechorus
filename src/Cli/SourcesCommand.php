<?php
/**
 * `wp sitechorus sources`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Security\Actor;
use SiteChorus\Sources\DeepL\DeepLSource;
use SiteChorus\Sources\SourceService;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * Translation sources: list them, show one, change its settings, test it,
 * save or remove the DeepL key, and connect UnSpar with a team API key or
 * disconnect it. Connecting UnSpar by OAuth needs a browser and stays in
 * wp-admin (Settings → Translation sources).
 *
 * Prints JSON unless `--format=table`; exit codes: 0 success or dry run,
 * 1 invalid arguments, 2 refused, 3 not found.
 */
final class SourcesCommand {

	/**
	 * Where the key commands read the key from: standard input, unless a
	 * test gives another stream.
	 *
	 * @var resource|null
	 */
	private $input;

	/**
	 * Create the command.
	 *
	 * @param resource|null $input Stream to read keys from instead of standard input.
	 */
	public function __construct( $input = null ) {
		$this->input = is_resource( $input ) ? $input : null;
	}

	/**
	 * List the translation sources, as `GET /sources` does. Contacts no
	 * provider.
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
	 *     wp sitechorus sources list
	 *     wp sitechorus sources list --format=table
	 *
	 * @subcommand list
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $table ): ?array {
				$items = ( new SourceService() )->list( Actor::command_line() );

				if ( ! $table ) {
					return array( 'items' => $items );
				}

				WP_CLI\Utils\format_items( 'table', array_map( array( self::class, 'row' ), $items ), array( 'id', 'label', 'ready', 'reason', 'next_step' ) );

				return null;
			}
		);
	}

	/**
	 * Show one translation source, as `GET /sources/{id}` does. For UnSpar
	 * it includes the team, credits, free words, this month's usage and the
	 * connection, for DeepL the saved key's last characters, the plan's use
	 * and which notes DeepL follows per language, all from the last check;
	 * it contacts no provider.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source ID, such as `deepl`, `unspar` or `wordpress-ai`.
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
	 *     wp sitechorus sources show unspar
	 *     wp sitechorus sources show deepl
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function show( array $args, array $assoc_args ): void {
		$id    = (string) ( $args[0] ?? '' );
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $id, $table ): ?array {
				$source = ( new SourceService() )->get( Actor::command_line(), $id );

				if ( UnSparSource::ID === $id && UnSparSource::REASON_NOT_CONNECTED === ( $source['reason'] ?? null ) ) {
					$source['next_step'] = __( 'Connect UnSpar in wp-admin under SiteChorus → Settings → Translation sources (it needs a browser), or connect with a team API key: wp sitechorus sources unspar key.', 'sitechorus' );
				}

				if ( ! $table ) {
					return $source;
				}

				WP_CLI\Utils\format_items( 'table', array( self::row( $source ) ), array( 'id', 'label', 'ready', 'reason', 'next_step' ) );

				return null;
			}
		);
	}

	/**
	 * Change a source's settings, as `PATCH /sources/{id}` does.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source ID.
	 *
	 * [--monthly-cap=<cap>]
	 * : Monthly cap in the source's unit (characters for DeepL, credits for UnSpar, words for WordPress AI), or `none`.
	 *
	 * [--quality=<quality>]
	 * : UnSpar's quality.
	 * ---
	 * options:
	 *   - economy
	 *   - standard
	 * ---
	 *
	 * [--auto-update=<state>]
	 * : Automatic updates of a source that translates in runs. Turning them on needs --user: the automatic runs are started for that person.
	 * ---
	 * options:
	 *   - on
	 *   - off
	 * ---
	 *
	 * [--dry-run]
	 * : Show what would change without changing it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus sources set unspar --monthly-cap=50 --quality=standard
	 *     wp sitechorus sources set deepl --monthly-cap=500000
	 *     wp sitechorus sources set wordpress-ai --monthly-cap=none
	 *     wp sitechorus sources set deepl --auto-update=on --user=lena
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		$id      = (string) ( $args[0] ?? '' );
		$dry_run = true === ( $assoc_args['dry-run'] ?? false );
		$changes = array();

		if ( array_key_exists( 'monthly-cap', $assoc_args ) ) {
			$cap = (string) $assoc_args['monthly-cap'];

			if ( 'none' !== $cap && 1 !== preg_match( '/^\d{1,12}$/', $cap ) ) {
				WP_CLI::error( 'Use a whole number for --monthly-cap, or none.' );
			}

			$changes['monthly_cap'] = 'none' === $cap ? null : (int) $cap;
		}

		if ( isset( $assoc_args['quality'] ) ) {
			$changes['quality'] = (string) $assoc_args['quality'];
		}

		if ( isset( $assoc_args['auto-update'] ) ) {
			$changes['auto_update'] = 'on' === $assoc_args['auto-update'];

			if ( $changes['auto_update'] && get_current_user_id() < 1 ) {
				WP_CLI::error( 'Automatic updates run for the person who turns them on. Add --user=<login> to name that person.' );
			}
		}

		if ( array() === $changes ) {
			WP_CLI::error( 'Name at least one of --monthly-cap, --quality and --auto-update.' );
		}

		Output::run( static fn (): array => ( new SourceService() )->update( Actor::command_line(), $id, $changes, $dry_run ) );
	}

	/**
	 * Test a source, as `POST /sources/{id}/test` does. This contacts the
	 * provider: for UnSpar it reads the team, credits and usage; for DeepL
	 * it reads the plan's use and the languages DeepL translates, which
	 * uses no characters.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus sources test unspar
	 *     wp sitechorus sources test deepl
	 *
	 * @param string[] $args Positional arguments.
	 * @phpstan-param list<string> $args
	 */
	public function test( array $args ): void {
		$id = (string) ( $args[0] ?? '' );

		Output::run( static fn (): array => ( new SourceService() )->test( Actor::command_line(), $id, false ) );
	}

	/**
	 * Connect UnSpar with a team API key, or disconnect it.
	 *
	 * `key` reads the key from standard input, so it stays out of the shell
	 * history; the key is checked with UnSpar, stored encrypted and never
	 * shown again. It ends a connection made in the browser. `disconnect`
	 * ends this site's connection in UnSpar (with a team key, UnSpar removes
	 * the site and the key stays valid) and forgets it. On a copy of the
	 * site, or for a connection that has already ended, it only forgets it
	 * here. Its summary says which, in both modes.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - key
	 *   - disconnect
	 * ---
	 *
	 * [--dry-run]
	 * : Show what would happen without contacting UnSpar or changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus sources unspar key < unspar-key.txt
	 *     wp sitechorus sources unspar disconnect
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function unspar( array $args, array $assoc_args ): void {
		$action  = (string) ( $args[0] ?? '' );
		$dry_run = true === ( $assoc_args['dry-run'] ?? false );

		if ( 'disconnect' === $action ) {
			Output::run( static fn (): array => ( new SourceService() )->disconnect_unspar( Actor::command_line(), $dry_run ) );
			return;
		}

		if ( 'key' !== $action ) {
			WP_CLI::error( 'Use key or disconnect.' );
		}

		$key = $this->read_key();

		Output::run(
			static function () use ( $key, $dry_run ): array {
				if ( '' === $key ) {
					$refusal = ServiceError::invalid( 'sitechorus_unspar_key_invalid', __( 'Send the team API key on standard input, such as: wp sitechorus sources unspar key < unspar-key.txt', 'sitechorus' ) );
					throw $refusal;
				}

				return ( new SourceService() )->update( Actor::command_line(), UnSparSource::ID, array( 'api_key' => $key ), $dry_run );
			}
		);
	}

	/**
	 * Save the site's DeepL API key, or remove it.
	 *
	 * `key` reads the key from standard input, so it stays out of the shell
	 * history. DeepL checks it first and nothing is saved when it refuses;
	 * the key is stored encrypted and never shown again. It replaces a key
	 * saved before. `remove-key` forgets the key, the plan's use, the
	 * languages and the glossaries' IDs on this site without contacting
	 * DeepL; glossaries SiteChorus made in the DeepL account stay there.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - key
	 *   - remove-key
	 * ---
	 *
	 * [--dry-run]
	 * : Check the input and show what would happen without contacting DeepL or changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus sources deepl key < deepl-key.txt
	 *     wp sitechorus sources deepl remove-key
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function deepl( array $args, array $assoc_args ): void {
		$action  = (string) ( $args[0] ?? '' );
		$dry_run = true === ( $assoc_args['dry-run'] ?? false );

		if ( 'remove-key' === $action ) {
			Output::run( static fn (): array => ( new SourceService() )->update( Actor::command_line(), DeepLSource::ID, array( 'api_key' => null ), $dry_run ) );
			return;
		}

		if ( 'key' !== $action ) {
			WP_CLI::error( 'Use key or remove-key.' );
		}

		$key = $this->read_key();

		Output::run(
			static function () use ( $key, $dry_run ): array {
				if ( '' === $key ) {
					$refusal = ServiceError::invalid( 'sitechorus_deepl_key_invalid', __( 'Send the DeepL API key on standard input, such as: wp sitechorus sources deepl key < deepl-key.txt', 'sitechorus' ) );
					throw $refusal;
				}

				return ( new SourceService() )->update( Actor::command_line(), DeepLSource::ID, array( 'api_key' => $key ), $dry_run );
			}
		);
	}

	/**
	 * The key sent on standard input, without the line break a file or
	 * `echo` adds.
	 *
	 * @return string
	 */
	private function read_key(): string {
		return trim( (string) stream_get_contents( $this->input ?? STDIN ) );
	}

	/**
	 * A source as a table row.
	 *
	 * @param array<string,mixed> $source Source.
	 * @return array<string,string>
	 */
	private static function row( array $source ): array {
		$ready = $source['ready'] ?? null;

		return array(
			'id'        => (string) ( $source['id'] ?? '' ),
			'label'     => (string) ( $source['label'] ?? '' ),
			'ready'     => true === $ready ? 'yes' : ( false === $ready ? 'no' : 'not checked' ),
			'reason'    => is_string( $source['reason'] ?? null ) ? $source['reason'] : '',
			'next_step' => is_string( $source['next_step'] ?? null ) ? $source['next_step'] : '',
		);
	}
}
