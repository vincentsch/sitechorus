<?php
/**
 * The rules themes and plugins declare in their wpml-config.xml.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Wpml;

use SiteChorus\Content\Backfill;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\FieldRules;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Settings\Settings;
use SiteChorus\Storage\ActivityLog;

/**
 * The stored result of `ConfigReader` and the defaults it supplies.
 *
 * - Storage: the whole result, with the file that declared each rule, in
 *   the not-autoloaded option `sitechorus_wpml_config` (JSON), read only
 *   where a copy, the segmenter, the settings or the API need it. What
 *   every request needs (the file types and taxonomies, the admin texts,
 *   and which other rule sets exist) is kept in the autoloaded
 *   `sitechorus_wpml_defaults`, read from `wp_load_alloptions()` only, so
 *   front-end requests make no query for it. That option also names the
 *   SiteChorus version that last read the files.
 * - Refresh: on theme switch, plugin activation and deactivation (when
 *   the list of active plugins changes), after updates
 *   (`upgrader_process_complete`), and on the first admin page or
 *   WP-CLI command after SiteChorus itself changed version or the theme
 *   and active plugins changed unseen (`sources_fingerprint()`). Nothing is
 *   parsed on a front-end request.
 * - Defaults only: custom fields go through `Content\FieldRules`, where a
 *   person's own setting wins; file types and taxonomies join
 *   `Content\TranslatableTypes`' default set, so they count only while the
 *   setting is null; block attributes, admin texts and term fields to copy
 *   register through `sitechorus_translatable_block_attributes`,
 *   `sitechorus_translatable_options` and
 *   `sitechorus_copyable_term_meta_keys`. File rules are never written into
 *   the settings.
 * - Inert while WPML itself is active.
 *
 * @phpstan-import-type Document from ConfigReader
 * @phpstan-type Defaults array{read_by:string,sources:string,post_types:array<string,string>,taxonomies:array<string,string>,options:array<string,string>,has:list<string>}
 */
final class FileRules {

	public const TRANSLATE = 'translate';
	public const COPY      = 'copy';
	public const IGNORE    = 'ignore';

	/**
	 * Option with the whole stored result (not autoloaded).
	 */
	public const OPTION = 'sitechorus_wpml_config';

	/**
	 * Option with what every request needs (autoloaded).
	 */
	public const DEFAULTS_OPTION = 'sitechorus_wpml_defaults';

	/**
	 * Activity action recorded when the result changes.
	 */
	public const ACTIVITY = 'wpml_config_read';

	/**
	 * The stored result read in this request, by site.
	 *
	 * @var array<int,array<string,mixed>>
	 * @phpstan-var array<int,Document>
	 */
	private static array $stored = array();

	/**
	 * The defaults option as read last, with its raw value.
	 *
	 * @var array{raw:string,defaults:array<string,mixed>}|null
	 * @phpstan-var array{raw:string,defaults:Defaults}|null
	 */
	private static ?array $defaults = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'switch_theme', array( self::class, 'refresh_now' ), 10, 0 );
		// Activating and deactivating plugins change these options (after `deactivated_plugin` runs).
		add_action( 'update_option_active_plugins', array( self::class, 'refresh_now' ), 10, 0 );
		add_action( 'add_option_active_plugins', array( self::class, 'refresh_now' ), 10, 0 );
		add_action( 'update_site_option_active_sitewide_plugins', array( self::class, 'refresh_now' ), 10, 0 );
		add_action( 'upgrader_process_complete', array( self::class, 'refresh_now' ), 20, 0 );
		add_action( 'admin_init', array( self::class, 'refresh_when_new' ), 5, 0 );
		add_action( 'cli_init', array( self::class, 'refresh_when_new' ), 10, 0 );

		add_filter( 'sitechorus_translatable_block_attributes', array( self::class, 'block_attributes' ), 5, 2 );
		add_filter( 'sitechorus_translatable_options', array( self::class, 'admin_texts' ), 5, 1 );
		add_filter( 'sitechorus_copyable_term_meta_keys', array( self::class, 'term_fields' ), 5, 2 );
	}

	/**
	 * Whether WPML itself is loaded.
	 *
	 * @return bool
	 */
	public static function wpml_is_active(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * Read the files again now.
	 */
	public static function refresh_now(): void {
		self::refresh( RequestContext::is_cli() ? Actor::command_line() : Actor::system() );
	}

	/**
	 * Read the files when this SiteChorus version has not read them yet
	 * (the first admin page or WP-CLI command after an update).
	 */
	public static function refresh_when_new(): void {
		$defaults = self::defaults();

		if ( wp_doing_ajax() || self::wpml_is_active() || ( SITECHORUS_VERSION === $defaults['read_by'] && self::sources_fingerprint() === $defaults['sources'] ) ) {
			return;
		}

		self::refresh_now();
	}

	/**
	 * A fingerprint of where the files are read from: the theme, its
	 * parent and the active plugins. From options WordPress loads on every
	 * request anyway, so checking it costs no query. A change the reading
	 * hooks did not see (a plugin activated network-wide while another site
	 * of the network was served, a plugin folder removed) reads the files
	 * again on the next admin page.
	 *
	 * @return string
	 */
	public static function sources_fingerprint(): string {
		$plugins = get_option( 'active_plugins', array() );
		$network = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array();

		return md5(
			(string) wp_json_encode(
				array(
					get_stylesheet(),
					get_template(),
					is_array( $plugins ) ? array_values( $plugins ) : array(),
					is_array( $network ) ? array_keys( $network ) : array(),
				)
			)
		);
	}

	/**
	 * Read the files, store the result and record activity when it changed.
	 *
	 * @param Actor $actor Who caused the reading.
	 * @return array<string,mixed> The result.
	 * @phpstan-return Document
	 */
	public static function refresh( Actor $actor ): array {
		if ( self::wpml_is_active() ) {
			return ConfigReader::empty_result();
		}

		$before = self::stored();
		$result = ConfigReader::read_site();

		self::save( $result );

		if ( $result !== $before ) {
			$counts = self::counts( $result );

			( new ActivityLog() )->record(
				$actor,
				self::ACTIVITY,
				sprintf(
					/* translators: 1: Number of files, 2: Number of rules. */
					_n( 'Read the WPML settings of themes and plugins: %1$d file, %2$d rules.', 'Read the WPML settings of themes and plugins: %1$d files, %2$d rules.', $counts['files'], 'sitechorus' ),
					$counts['files'],
					$counts['meta_keys'] + $counts['term_meta_keys'] + $counts['post_types'] + $counts['taxonomies'] + $counts['blocks'] + $counts['options']
				),
				null,
				'',
				'',
				array( 'counts' => $counts )
			);

			if ( $result['post_types'] !== $before['post_types'] || $result['taxonomies'] !== $before['taxonomies'] ) {
				EditionTerms::attach_post_types();
				( new Backfill() )->start_for_new_types();
				( new OwnCounts() )->rebuild();
			}
		}//end if

		return $result;
	}

	/**
	 * Store a result: the whole of it, and what every request needs.
	 *
	 * @param array<string,mixed> $result Result.
	 * @phpstan-param Document $result
	 */
	public static function save( array $result ): void {
		$has = array();

		foreach ( array( 'meta_keys', 'term_meta_keys', 'blocks' ) as $section ) {
			if ( array() !== $result[ $section ] ) {
				$has[] = $section;
			}
		}

		$defaults = array(
			'read_by'    => SITECHORUS_VERSION,
			'sources'    => self::sources_fingerprint(),
			'post_types' => array_map( static fn ( array $origin ): string => $origin['plugin'], $result['post_types'] ),
			'taxonomies' => array_map( static fn ( array $origin ): string => $origin['plugin'], $result['taxonomies'] ),
			'options'    => array_map( static fn ( array $origin ): string => $origin['plugin'], $result['options'] ),
			'has'        => $has,
		);

		if ( array() === $result['files'] ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), false );
		}

		update_option( self::DEFAULTS_OPTION, (string) wp_json_encode( $defaults, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), true );
		self::forget();
	}

	/**
	 * Forget what was read in this request.
	 */
	public static function forget(): void {
		self::$stored   = array();
		self::$defaults = null;
		TranslatableOptions::forget();
	}

	/**
	 * The whole stored result; an empty one when nothing was read or WPML
	 * is active.
	 *
	 * @return array<string,mixed>
	 * @phpstan-return Document
	 */
	public static function stored(): array {
		if ( self::wpml_is_active() ) {
			return ConfigReader::empty_result();
		}

		$site = get_current_blog_id();

		if ( ! isset( self::$stored[ $site ] ) ) {
			$raw                   = get_option( self::OPTION, '' );
			$data                  = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
			self::$stored[ $site ] = is_array( $data ) && ConfigReader::VERSION === ( $data['version'] ?? null ) ? self::shaped( $data ) : ConfigReader::empty_result();
		}

		return self::$stored[ $site ];
	}

	/**
	 * What every request needs, from the autoloaded option.
	 *
	 * @return array<string,mixed>
	 * @phpstan-return Defaults
	 */
	public static function defaults(): array {
		$empty = array(
			'read_by'    => '',
			'sources'    => '',
			'post_types' => array(),
			'taxonomies' => array(),
			'options'    => array(),
			'has'        => array(),
		);

		if ( self::wpml_is_active() ) {
			return $empty;
		}

		$all = wp_load_alloptions();
		$raw = $all[ self::DEFAULTS_OPTION ] ?? null;

		if ( ! is_string( $raw ) ) {
			return $empty;
		}

		if ( null !== self::$defaults && self::$defaults['raw'] === $raw ) {
			return self::$defaults['defaults'];
		}

		$data = json_decode( $raw, true );
		$map  = static fn ( mixed $value ): array => is_array( $value ) ? array_map( 'strval', array_filter( $value, 'is_scalar' ) ) : array();

		$defaults = ! is_array( $data ) ? $empty : array(
			'read_by'    => is_string( $data['read_by'] ?? null ) ? $data['read_by'] : '',
			'sources'    => is_string( $data['sources'] ?? null ) ? $data['sources'] : '',
			'post_types' => $map( $data['post_types'] ?? null ),
			'taxonomies' => $map( $data['taxonomies'] ?? null ),
			'options'    => $map( $data['options'] ?? null ),
			'has'        => array_values( $map( $data['has'] ?? null ) ),
		);

		self::$defaults = array(
			'raw'      => $raw,
			'defaults' => $defaults,
		);

		return $defaults;
	}

	/**
	 * Post types the files make translatable, with the name of the theme
	 * or plugin that declared each.
	 *
	 * @return array<string,string>
	 */
	public static function post_types(): array {
		return self::defaults()['post_types'];
	}

	/**
	 * Taxonomies the files make translatable, with their declaring theme or plugin.
	 *
	 * @return array<string,string>
	 */
	public static function taxonomies(): array {
		return self::defaults()['taxonomies'];
	}

	/**
	 * Custom field rules of the files, by key; the full result is read only
	 * when the files declare any.
	 *
	 * @return array<string,array{rule:string,file:string,plugin:string}>
	 */
	public static function meta_keys(): array {
		if ( ! in_array( 'meta_keys', self::defaults()['has'], true ) ) {
			return array();
		}

		$seo = SeoPlugins::active();

		if ( null === $seo ) {
			return self::stored()['meta_keys'];
		}

		// The active SEO plugin's fields follow SiteChorus's own rules for it.
		$rules = $seo->post_copy_rules();
		$owned = array_merge( $seo->tracked_meta_keys(), $rules['copied'], $rules['never'] );

		return array_diff_key( self::stored()['meta_keys'], array_flip( $owned ) );
	}

	/**
	 * `sitechorus_translatable_block_attributes`: add the attributes a file
	 * declares for the block.
	 *
	 * @param mixed $attributes Attribute names.
	 * @param mixed $name       Block name.
	 * @return mixed
	 */
	public static function block_attributes( mixed $attributes, mixed $name ): mixed {
		if ( ! is_array( $attributes ) || ! is_string( $name ) || ! in_array( 'blocks', self::defaults()['has'], true ) ) {
			return $attributes;
		}

		$declared = self::stored()['blocks'][ $name ]['attributes'] ?? array();

		return array() === $declared ? $attributes : array_values( array_unique( array_merge( $attributes, $declared ) ) );
	}

	/**
	 * `sitechorus_translatable_options`: the admin texts the files declare,
	 * each labelled with its key and the declaring theme or plugin.
	 *
	 * @param mixed $options Registered site texts.
	 * @return mixed
	 */
	public static function admin_texts( mixed $options ): mixed {
		$declared = self::defaults()['options'];

		if ( ! is_array( $options ) || array() === $declared ) {
			return $options;
		}

		foreach ( $declared as $key => $plugin ) {
			$options[] = array(
				'key'   => (string) $key,
				/* translators: 1: Option name and path, such as "garden_shop_settings/banner_title", 2: Plugin or theme name. */
				'label' => sprintf( __( '%1$s (%2$s)', 'sitechorus' ), (string) $key, $plugin ),
			);
		}

		return $options;
	}

	/**
	 * `sitechorus_copyable_term_meta_keys`: the term fields the files copy.
	 *
	 * @param mixed $keys Keys.
	 * @param mixed $term Term.
	 * @return mixed
	 */
	public static function term_fields( mixed $keys, mixed $term ): mixed {
		unset( $term );

		if ( ! is_array( $keys ) || ! in_array( 'term_meta_keys', self::defaults()['has'], true ) ) {
			return $keys;
		}

		foreach ( self::stored()['term_meta_keys'] as $key => $rule ) {
			if ( self::COPY === $rule['rule'] && ! in_array( $key, $keys, true ) ) {
				$keys[] = (string) $key;
			}
		}

		return $keys;
	}

	/**
	 * The rules from files that are in effect with some settings, for
	 * `GET /settings`: custom fields the person has not decided, the file
	 * types and taxonomies while the person has not chosen a list (and they
	 * are registered), and the admin texts registered as site texts.
	 *
	 * @param Settings $settings Settings.
	 * @return array{meta_keys:object,post_types:object,taxonomies:object,options:object}
	 */
	public static function rule_sources( Settings $settings ): array {
		$stored = self::stored();
		$source = static fn ( array $origin, string $rule ): array => array(
			'rule'   => $rule,
			'file'   => $origin['file'],
			'plugin' => $origin['plugin'],
		);
		$found  = array(
			'meta_keys'  => array(),
			'post_types' => array(),
			'taxonomies' => array(),
			'options'    => array(),
		);

		foreach ( ( new FieldRules( $settings, $stored['meta_keys'] ) )->from_files() as $key => $rule ) {
			$found['meta_keys'][ $key ] = $source( $rule, $rule['rule'] );
		}

		if ( null === $settings->translatable_post_types ) {
			// WooCommerce's products are never among the defaults, so a file that declares them has no effect.
			foreach ( $stored['post_types'] as $type => $origin ) {
				if ( in_array( (string) $type, TranslatableTypes::default_post_types(), true ) ) {
					$found['post_types'][ $type ] = $source( $origin, self::TRANSLATE );
				}
			}
		}

		if ( null === $settings->translatable_taxonomies ) {
			foreach ( $stored['taxonomies'] as $taxonomy => $origin ) {
				if ( in_array( (string) $taxonomy, TranslatableTypes::default_taxonomies(), true ) ) {
					$found['taxonomies'][ $taxonomy ] = $source( $origin, self::TRANSLATE );
				}
			}
		}

		foreach ( $stored['options'] as $key => $origin ) {
			if ( null !== TranslatableOptions::find( (string) $key ) ) {
				$found['options'][ $key ] = $source( $origin, self::TRANSLATE );
			}
		}

		return array_map( static fn ( array $map ): object => (object) $map, $found );
	}

	/**
	 * Counts of a result, for the activity entry.
	 *
	 * @param array<string,mixed> $result Result.
	 * @phpstan-param Document $result
	 * @return array{files:int,broken:int,meta_keys:int,term_meta_keys:int,post_types:int,taxonomies:int,blocks:int,options:int,unsupported:int,ignored:int}
	 */
	public static function counts( array $result ): array {
		return array(
			'files'          => count( $result['files'] ),
			'broken'         => count( array_filter( $result['files'], static fn ( array $file ): bool => in_array( $file['status'], array( 'broken', 'too_large' ), true ) ) ),
			'meta_keys'      => count( $result['meta_keys'] ),
			'term_meta_keys' => count( $result['term_meta_keys'] ),
			'post_types'     => count( $result['post_types'] ),
			'taxonomies'     => count( $result['taxonomies'] ),
			'blocks'         => count( $result['blocks'] ),
			'options'        => count( $result['options'] ),
			'unsupported'    => count( $result['unsupported'] ),
			'ignored'        => count( $result['ignored'] ),
		);
	}

	/**
	 * A stored result with every section in place.
	 *
	 * @param array<mixed> $data Decoded option.
	 * @return array<string,mixed>
	 * @phpstan-return Document
	 */
	private static function shaped( array $data ): array {
		$result = ConfigReader::empty_result();

		foreach ( $result as $section => $empty ) {
			if ( 'version' !== $section && is_array( $data[ $section ] ?? null ) ) {
				$result[ $section ] = $data[ $section ];
			}
		}

		/**
		 * The stored sections, each an array as the reader wrote it.
		 *
		 * @phpstan-var Document $result
		 */
		return $result;
	}
}
