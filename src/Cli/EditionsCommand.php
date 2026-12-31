<?php
/**
 * `wp sitechorus editions`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Security\Actor;
use WP_CLI;

/**
 * Manage the site's languages (editions).
 *
 * Every command prints JSON with `schema_version`. Exit codes: 0 success or
 * dry run, 1 invalid arguments, 2 refused by a rule or validation, 3 not found.
 * Without `--user` the command line is trusted, as with every WP-CLI command;
 * with `--user` the command runs as that user and their permissions apply.
 */
final class EditionsCommand {

	/**
	 * Option names that map directly to edition fields.
	 */
	private const FIELD_OPTIONS = array(
		'language'         => 'language',
		'locale'           => 'locale',
		'name'             => 'name',
		'native-name'      => 'native_name',
		'direction'        => 'direction',
		'fallback-locale'  => 'fallback_locale',
		'fallback-edition' => 'fallback_edition',
		'flag'             => 'flag',
		'content-policy'   => 'content_policy',
		'update-rule'      => 'update_rule',
		'order'            => 'order',
		'state'            => 'state',
	);

	/**
	 * List every language, including hidden ones.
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
	 *     wp sitechorus editions list
	 *     wp sitechorus editions list --format=table
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		$table = 'table' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $table ): ?array {
				$data = ( new EditionService() )->list( Actor::command_line() );

				if ( ! $table ) {
					return $data;
				}

				$rows = array_map(
					static fn ( array $edition ): array => array(
						'id'                 => $edition['id'],
						'name'               => $edition['name'],
						'language'           => $edition['language'],
						'locale'             => $edition['locale'],
						'address'            => 'prefix' === $edition['address']['mode'] ? '/' . $edition['address']['prefix'] . '/' : ( $edition['address']['domain'] ?? '/' ),
						'state'              => $edition['state'],
						'main'               => $edition['id'] === $data['main_edition'] ? 'yes' : '',
						// The source that translates new pages and posts into it, empty when off.
						'auto_translate_new' => (string) ( $edition['auto_translate_new']['source'] ?? '' ),
					),
					$data['editions']
				);

				WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'name', 'language', 'locale', 'address', 'state', 'main', 'auto_translate_new' ) );

				return null;
			}
		);
	}

	/**
	 * Add a language. New languages start hidden.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Stable ID, lowercase, for example `de` or `de-at`. It never changes.
	 *
	 * --language=<tag>
	 * : BCP 47 language tag, for example `de` or `de-AT`.
	 *
	 * --locale=<locale>
	 * : WordPress locale, for example `de_DE`.
	 *
	 * --name=<name>
	 * : Name, for example `German`.
	 *
	 * [--native-name=<name>]
	 * : Name in the language itself, for example `Deutsch`.
	 *
	 * [--prefix=<prefix>]
	 * : Address prefix. Defaults to the ID, so `de` lives at `/de/`.
	 *
	 * [--domain=<domain>]
	 * : Own domain instead of a prefix.
	 *
	 * [--direction=<direction>]
	 * : `ltr` or `rtl`. Defaults to the language's direction.
	 *
	 * [--fallback-locale=<locale>]
	 * : Locale for missing translation files.
	 *
	 * [--fallback-edition=<id>]
	 * : Language used when content is missing.
	 *
	 * [--flag=<code>]
	 * : Flag code.
	 *
	 * [--market=<json>]
	 * : Market data as JSON, for example `{"country":"AT","currency":"EUR"}`.
	 *
	 * [--content-policy=<policy>]
	 * : `hide`, `fallback` or `market_pages`.
	 *
	 * [--update-rule=<rule>]
	 * : `publish`, `draft` or `flag_only`.
	 *
	 * [--order=<order>]
	 * : Display order.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus editions create de --language=de --locale=de_DE --name=German --native-name=Deutsch
	 *     wp sitechorus editions create fr --language=fr --locale=fr_FR --name=French --domain=example.fr --dry-run
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function create( array $args, array $assoc_args ): void {
		$input = array( 'id' => $args[0] ) + self::edition_input( $assoc_args );

		Output::run( static fn (): array => ( new EditionService() )->create( Actor::command_line(), $input, self::flag( $assoc_args, 'dry-run' ) ) );
	}

	/**
	 * Change a language. The ID never changes.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Language ID.
	 *
	 * [--language=<tag>]
	 * : BCP 47 language tag.
	 *
	 * [--locale=<locale>]
	 * : WordPress locale.
	 *
	 * [--name=<name>]
	 * : Name.
	 *
	 * [--native-name=<name>]
	 * : Name in the language itself.
	 *
	 * [--prefix=<prefix>]
	 * : Move the language to this address prefix.
	 *
	 * [--domain=<domain>]
	 * : Move the language to its own domain.
	 *
	 * [--root]
	 * : Move the main language to the site's own address.
	 *
	 * [--direction=<direction>]
	 * : `ltr` or `rtl`.
	 *
	 * [--fallback-locale=<locale>]
	 * : Locale for missing translation files; empty to clear.
	 *
	 * [--fallback-edition=<id>]
	 * : Language used when content is missing; empty to clear.
	 *
	 * [--flag=<code>]
	 * : Flag code; empty to clear.
	 *
	 * [--market=<json>]
	 * : Market details as JSON, such as
	 * `{"country":"AT","currency":"EUR","units":"metric","data":{"partner_tag":"at-21"}}`;
	 * `null` removes them (refused while the language shows market pages).
	 *
	 * [--content-policy=<policy>]
	 * : `hide`, `fallback` or `market_pages`.
	 *
	 * [--update-rule=<rule>]
	 * : `publish`, `draft` or `flag_only`.
	 *
	 * [--auto-translate-new=<source|off>]
	 * : Translate new pages and posts of the main language into this
	 * language automatically with a source that translates in runs, such as
	 * `deepl`, `unspar` or `wordpress-ai`, a few minutes after they are published, or
	 * `off`. Turning it on needs `--user`: the runs start for that person,
	 * without a confirmed estimate and within the source's monthly cap.
	 * Turning it off does not.
	 *
	 * [--order=<order>]
	 * : Display order.
	 *
	 * [--main]
	 * : Make this the main language. Choosing a different main language is
	 * not possible yet, so this is refused for any other language.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus editions update de --native-name="Deutsch" --dry-run
	 *     wp sitechorus editions update en --prefix=en
	 *     wp sitechorus editions update en --auto-translate-new=unspar --user=admin
	 *     wp sitechorus editions update en --auto-translate-new=off
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function update( array $args, array $assoc_args ): void {
		$changes = self::edition_input( $assoc_args );

		Output::run( static fn (): array => ( new EditionService() )->update( Actor::command_line(), $args[0], $changes, self::flag( $assoc_args, 'dry-run' ) ) );
	}

	/**
	 * Make a language live, so visitors can see it.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Language ID.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus editions launch de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function launch( array $args, array $assoc_args ): void {
		Output::run( static fn (): array => ( new EditionService() )->launch( Actor::command_line(), $args[0], self::flag( $assoc_args, 'dry-run' ) ) );
	}

	/**
	 * Hide a language from visitors. The main language cannot be hidden.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Language ID.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus editions hide de
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function hide( array $args, array $assoc_args ): void {
		Output::run( static fn (): array => ( new EditionService() )->hide( Actor::command_line(), $args[0], self::flag( $assoc_args, 'dry-run' ) ) );
	}

	/**
	 * Dismiss the offer to translate a language again ("Not now"), which
	 * Needs attention shows after its translation notes, glossary or market
	 * details changed.
	 * Its pages can still be translated again with `wp sitechorus translate
	 * --again`.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Language ID.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus editions dismiss-offer en
	 *
	 * @subcommand dismiss-offer
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function dismiss_offer( array $args, array $assoc_args ): void {
		Output::run( static fn (): array => ( new TranslateAgainOffers() )->dismiss( Actor::command_line(), $args[0], self::flag( $assoc_args, 'dry-run' ) ) );
	}

	/**
	 * Put the languages in a new order.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Every language ID exactly once, in the new order.
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus editions reorder en de fr
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function reorder( array $args, array $assoc_args ): void {
		Output::run( static fn (): array => ( new EditionService() )->reorder( Actor::command_line(), $args, self::flag( $assoc_args, 'dry-run' ) ) );
	}

	/**
	 * Delete a language. Shows what would happen unless you pass --apply.
	 *
	 * A language that still has content needs --reassign-to or
	 * --delete-content. Run the command without --apply first and read the
	 * report; with --apply it does exactly what the report says.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Language ID.
	 *
	 * [--reassign-to=<id>]
	 * : Move the language's posts and terms to this language. Objects whose
	 * translation group already has a member there are unlinked first.
	 *
	 * [--delete-content]
	 * : Move the language's posts to the trash (unlinked, in the main
	 * language) and delete its terms.
	 *
	 * [--apply]
	 * : Delete the language. Without it, nothing changes.
	 *
	 * ## EXAMPLES
	 *
	 *     # See what deleting French would do, then do it.
	 *     wp sitechorus editions delete fr --reassign-to=en
	 *     wp sitechorus editions delete fr --reassign-to=en --apply
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function delete( array $args, array $assoc_args ): void {
		$reassign = isset( $assoc_args['reassign-to'] ) && is_string( $assoc_args['reassign-to'] ) ? $assoc_args['reassign-to'] : null;

		Output::run(
			static fn (): array => ( new EditionService() )->delete(
				Actor::command_line(),
				$args[0],
				$reassign,
				self::flag( $assoc_args, 'delete-content' ),
				! self::flag( $assoc_args, 'apply' )
			)
		);
	}

	/**
	 * Edition fields from command options.
	 *
	 * @param array<string,string|bool> $assoc_args Options.
	 * @return array<string,mixed>
	 */
	private static function edition_input( array $assoc_args ): array {
		$input = array();

		foreach ( self::FIELD_OPTIONS as $option => $field ) {
			if ( array_key_exists( $option, $assoc_args ) ) {
				$input[ $field ] = is_bool( $assoc_args[ $option ] ) ? '' : $assoc_args[ $option ];
			}
		}

		$addresses = array_intersect( array( 'prefix', 'domain', 'root' ), array_keys( $assoc_args ) );

		if ( count( $addresses ) > 1 ) {
			WP_CLI::error( 'Use only one of --prefix, --domain and --root.' );
		}

		if ( isset( $assoc_args['root'] ) ) {
			$input['address'] = array( 'mode' => 'root' );
		} elseif ( isset( $assoc_args['domain'] ) ) {
			$input['address'] = array(
				'mode'   => 'domain',
				'domain' => (string) $assoc_args['domain'],
			);
		} elseif ( isset( $assoc_args['prefix'] ) ) {
			$input['address'] = array(
				'mode'   => 'prefix',
				'prefix' => (string) $assoc_args['prefix'],
			);
		}

		if ( isset( $assoc_args['main'] ) ) {
			$input['main'] = $assoc_args['main'];
		}

		// Like --update-rule, with `off` for null.
		if ( array_key_exists( 'auto-translate-new', $assoc_args ) ) {
			$value                       = is_bool( $assoc_args['auto-translate-new'] ) ? '' : (string) $assoc_args['auto-translate-new'];
			$input['auto_translate_new'] = 'off' === $value ? null : $value;
		}

		if ( array_key_exists( 'market', $assoc_args ) ) {
			$market = json_decode( (string) $assoc_args['market'], true );

			if ( null === $market && 'null' !== trim( (string) $assoc_args['market'] ) ) {
				WP_CLI::error( '--market must be JSON, for example {"country":"AT","currency":"EUR"}, or null.' );
			}

			$input['market'] = $market;
		}

		return $input;
	}

	/**
	 * Whether a flag is set.
	 *
	 * @param array<string,string|bool> $assoc_args Options.
	 * @param string                    $name       Flag.
	 * @return bool
	 */
	private static function flag( array $assoc_args, string $name ): bool {
		return (bool) WP_CLI\Utils\get_flag_value( $assoc_args, $name, false );
	}
}
