<?php
/**
 * `wp sitechorus settings`.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Cli;

use SiteChorus\Security\Actor;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Support\ServiceError;
use WP_CLI;

/**
 * Read and change the SiteChorus settings.
 */
final class SettingsCommand {

	/**
	 * Options of `settings set` and the settings field each changes. A
	 * later field joins with a line here and its entry under OPTIONS.
	 */
	private const FIELDS = array(
		'keep-activity'           => 'keep_activity',
		'keep-old-change-records' => 'keep_old_change_records',
		'translatable-post-types' => 'translatable_post_types',
		'translatable-taxonomies' => 'translatable_taxonomies',
	);

	/**
	 * Options that take names separated by commas, or `default` for the
	 * default list.
	 */
	private const LISTS = array( 'translatable-post-types', 'translatable-taxonomies' );

	/**
	 * Show the settings, as `GET /settings` returns them.
	 *
	 * Includes the read-only `translated_now`, `rule_sources` (the rules
	 * in effect that came from a theme's or plugin's `wpml-config.xml`,
	 * with the file and the theme or plugin that declared each) and
	 * `type_notes` (with WooCommerce, what a translated product and a
	 * translated product category, tag, brand or attribute does not get).
	 * Prints JSON unless `--format=yaml`.
	 * Exit codes: 0 success, 1 invalid arguments, 2 refused.
	 *
	 * ## OPTIONS
	 *
	 * [<field>]
	 * : Show only this field, such as `rule_sources`.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus settings get
	 *     wp sitechorus settings get rule_sources
	 *     wp sitechorus settings get type_notes
	 *     wp sitechorus settings get | jq '.rule_sources.meta_keys'
	 *
	 * @param string[]             $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void {
		$field = $args[0] ?? null;
		$yaml  = 'yaml' === ( $assoc_args['format'] ?? 'json' );

		Output::run(
			static function () use ( $field, $yaml ): ?array {
				$settings = ( new SettingsService() )->get( Actor::command_line() );

				if ( null !== $field ) {
					if ( ! array_key_exists( $field, $settings ) ) {
						$refusal = ServiceError::invalid(
							'sitechorus_unknown_field',
							/* translators: %s: Field name. */
							sprintf( __( 'The settings have no field called "%s".', 'sitechorus' ), $field ),
							array( 'field' => $field )
						);
						throw $refusal;
					}

					$settings = array( $field => $settings[ $field ] );
				}

				if ( $yaml ) {
					WP_CLI::print_value( json_decode( (string) wp_json_encode( $settings ), true ), array( 'format' => 'yaml' ) );
					return null;
				}

				return $settings;
			}
		);
	}

	/**
	 * Change settings, as `PATCH /settings` does, and print its answer.
	 *
	 * A value that is not allowed is refused like `PATCH /settings`
	 * refuses it, with `sitechorus_invalid_setting` naming the allowed
	 * values. Exit codes: 0 success or dry run, 1 invalid arguments,
	 * 2 refused.
	 *
	 * ## OPTIONS
	 *
	 * [--keep-activity=<value>]
	 * : How long Activity keeps an entry: 90_days, 1_year, 2_years or forever. Older entries are deleted once a day; the records of who erased personal data and who changed rights are kept.
	 *
	 * [--keep-old-change-records=<value>]
	 * : How long a translation's previous baseline is kept once a newer one replaced it: 3_months, 1_year or forever.
	 *
	 * [--translatable-post-types=<types>]
	 * : Post types that are translated, separated by commas, or default for the default list: every public post type except WooCommerce's products, and the parts a site is built from. The list replaces the one before.
	 *
	 * [--translatable-taxonomies=<taxonomies>]
	 * : Taxonomies that are translated, separated by commas, or default for the default list: every public taxonomy except those only WooCommerce's products use. The list replaces the one before.
	 *
	 * [--dry-run]
	 * : Show what would change without changing it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitechorus settings set --keep-activity=90_days
	 *     wp sitechorus settings set --keep-activity=forever --keep-old-change-records=3_months --dry-run
	 *     wp sitechorus settings set --translatable-post-types=post,page,product --dry-run
	 *     wp sitechorus settings set --translatable-post-types=default
	 *
	 * @param string[]                  $args       Positional arguments.
	 * @phpstan-param list<string> $args
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		unset( $args );
		$dry_run = true === ( $assoc_args['dry-run'] ?? false );
		$changes = array();

		foreach ( self::FIELDS as $option => $field ) {
			if ( array_key_exists( $option, $assoc_args ) ) {
				$value             = $assoc_args[ $option ];
				$changes[ $field ] = in_array( $option, self::LISTS, true ) ? self::names( (string) $value ) : $value;
			}
		}

		if ( array() === $changes ) {
			WP_CLI::error( 'Name at least one of --' . implode( ', --', array_keys( self::FIELDS ) ) . '.' );
		}

		Output::run( static fn (): array => ( new SettingsService() )->update( Actor::command_line(), $changes, $dry_run ) );
	}

	/**
	 * The names of a list option; null for the default list. An empty name
	 * stays in, so the service refuses it.
	 *
	 * @param string $value Value of the option.
	 * @return list<string>|null
	 */
	private static function names( string $value ): ?array {
		return 'default' === trim( $value ) ? null : array_map( 'trim', explode( ',', $value ) );
	}
}
