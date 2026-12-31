<?php
/**
 * Reads the wpml-config.xml files of the active theme and plugins.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Wpml;

use SimpleXMLElement;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Options\TranslatableOptions;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\TranslationSettingsInput;

/**
 * Themes and plugins written for WPML declare in a `wpml-config.xml` in
 * their root folder which of their custom fields, types, taxonomies, block
 * attributes and option values hold text to translate, and which data to
 * copy as it is. SiteChorus reads those files as defaults (`FileRules`).
 *
 * - Files: the parent theme, the active theme, then each active plugin (and
 *   each network-activated plugin), in that order. The files of the SEO
 *   plugins SiteChorus works with directly (`INTEGRATED_PLUGINS`) are
 *   listed as `skipped`: their fields follow SiteChorus's own rules. The first file that
 *   declares a rule wins; later files' different rules for the same name
 *   are listed as conflicts.
 * - Safety: at most 1 MB per file, parsed with libxml without network
 *   access, entity substitution or DTD loading; a file that declares
 *   entities is refused. A file that cannot be read is skipped and named
 *   in the result, never fatal.
 * - Understood: `custom-fields` and `custom-term-fields` (`translate`,
 *   `copy`, `copy-once`, which means `copy` here, and `ignore`),
 *   `custom-types` and `taxonomies` (`translate="1"`), `gutenberg-blocks`
 *   (`translate="1"`, top-level `<key name="…"/>` attributes) and
 *   `admin-texts` (option names and nested key paths). Every other section
 *   is listed as ignored; entries SiteChorus cannot honour (wildcards,
 *   regular expressions, nested or link block attributes, translated term
 *   fields, admin texts longer than a site text may be) as not supported.
 *
 * @phpstan-type Declaration array{meta_keys:array<string,string>,term_meta_keys:array<string,string>,post_types:list<string>,taxonomies:list<string>,blocks:array<string,list<string>>,options:list<string>,unsupported:list<array{section:string,name:string,reason:string}>,ignored:list<string>}
 * @phpstan-type Source array{file:string,plugin:string}
 * @phpstan-type Rule array{rule:string,file:string,plugin:string}
 * @phpstan-type Origin array{file:string,plugin:string}
 * @phpstan-type Document array{version:int,files:list<array{file:string,plugin:string,status:string,error:string}>,meta_keys:array<string,Rule>,term_meta_keys:array<string,Rule>,post_types:array<string,Origin>,taxonomies:array<string,Origin>,blocks:array<string,array{attributes:list<string>,file:string,plugin:string}>,options:array<string,Origin>,unsupported:list<array{section:string,name:string,reason:string,file:string}>,ignored:list<array{section:string,file:string}>,conflicts:list<array{section:string,name:string,file:string}>}
 */
final class ConfigReader {

	/**
	 * The file's name in a theme's or plugin's root folder.
	 */
	public const FILE_NAME = 'wpml-config.xml';

	/**
	 * Largest file read, in bytes.
	 */
	public const MAX_BYTES = 1048576;

	/**
	 * Version of the stored result's shape.
	 */
	public const VERSION = 1;

	/**
	 * Longest admin text registered as a site text, in characters (a site
	 * text's own limit).
	 */
	public const ADMIN_TEXT_LIMIT = 1000;

	/**
	 * Plugin folders whose files are skipped: SiteChorus works with these
	 * SEO plugins directly (`Seo\Integrations`), and their files would
	 * translate or copy the same fields a second time, including the
	 * canonical addresses, redirects and focus keyphrases the integrations
	 * never copy.
	 */
	public const INTEGRATED_PLUGINS = array( 'wordpress-seo', 'seo-by-rank-math', 'autodescription' );

	/**
	 * Rules of `custom-fields` and `custom-term-fields`, by WPML action.
	 */
	private const FIELD_ACTIONS = array(
		'translate' => FileRules::TRANSLATE,
		'copy'      => FileRules::COPY,
		'copy-once' => FileRules::COPY,
		'ignore'    => FileRules::IGNORE,
	);

	/**
	 * Sections the reader understands.
	 */
	private const SECTIONS = array( 'custom-fields', 'custom-term-fields', 'custom-types', 'taxonomies', 'gutenberg-blocks', 'admin-texts' );

	/**
	 * A block name.
	 */
	private const BLOCK_PATTERN = '/^[a-z0-9][a-z0-9-]*\/[a-z0-9][a-z0-9-]*$/';

	/**
	 * A block attribute name.
	 */
	private const ATTRIBUTE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_-]{0,99}$/';

	/**
	 * One segment of an admin text's key path (an option name or array key).
	 */
	private const OPTION_SEGMENT_PATTERN = '/^[A-Za-z0-9_\-.:]{1,191}$/';

	/**
	 * The files of this site, in reading order: the parent theme, the active
	 * theme, then the active plugins.
	 *
	 * @return list<array{path:string,file:string,plugin:string,skipped?:bool}>
	 */
	public static function site_files(): array {
		$found = array();
		$seen  = array();
		$add   = static function ( string $folder, string $owner, bool $skipped = false ) use ( &$found, &$seen ): void {
			$path = rtrim( $folder, '/\\' ) . '/' . self::FILE_NAME;

			if ( '' === $folder || isset( $seen[ $path ] ) || ! is_file( $path ) ) {
				return;
			}

			$seen[ $path ] = true;
			$found[]       = array(
				'path'   => $path,
				'file'   => self::relative( $path ),
				'plugin' => $owner,
			) + ( $skipped ? array( 'skipped' => true ) : array() );
		};

		$stylesheet = get_stylesheet();
		$template   = get_template();

		if ( '' !== $template && $template !== $stylesheet ) {
			$add( get_template_directory(), self::theme_name( $template ) );
		}

		if ( '' !== $stylesheet ) {
			$add( get_stylesheet_directory(), self::theme_name( $stylesheet ) );
		}

		foreach ( self::active_plugins() as $plugin ) {
			$folder = dirname( $plugin );

			// A plugin made of one file in the plugins folder has no root folder of its own.
			if ( '.' === $folder || '' === $folder ) {
				continue;
			}

			$add( WP_PLUGIN_DIR . '/' . $folder, self::plugin_name( $plugin ), in_array( $folder, self::INTEGRATED_PLUGINS, true ) );
		}

		return $found;
	}

	/**
	 * Read this site's files into the stored result's shape.
	 *
	 * @return array<string,mixed>
	 * @phpstan-return Document
	 */
	public static function read_site(): array {
		$read = array();

		foreach ( self::site_files() as $source ) {
			$read[] = array(
				'file'   => $source['file'],
				'plugin' => $source['plugin'],
			) + ( empty( $source['skipped'] ) ? self::read_file( $source['path'] ) : self::failed( 'skipped', 'SiteChorus works with this plugin directly, so its file is not used.' ) );
		}

		return self::merge(
			$read,
			static function ( string $key ): ?string {
				$path   = explode( '/', $key );
				$option = (string) array_shift( $path );

				return TranslatableOptions::text_at( get_option( $option ), $path );
			}
		);
	}

	/**
	 * One file: its declaration, or why it could not be read.
	 *
	 * @param string $path File path.
	 * @return array{declaration:array<string,mixed>|null,status:string,error:string}
	 * @phpstan-return array{declaration:Declaration|null,status:string,error:string}
	 */
	public static function read_file( string $path ): array {
		$size = is_readable( $path ) ? filesize( $path ) : false;

		if ( false === $size ) {
			return self::failed( 'broken', 'The file cannot be read.' );
		}

		if ( $size > self::MAX_BYTES ) {
			return self::failed( 'too_large', 'The file is larger than 1 MB.' );
		}

		$xml = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file in a theme or plugin folder.

		if ( false === $xml ) {
			return self::failed( 'broken', 'The file cannot be read.' );
		}

		return self::parse( $xml );
	}

	/**
	 * Parse one file's text.
	 *
	 * @param string $xml The file's text.
	 * @return array{declaration:array<string,mixed>|null,status:string,error:string}
	 * @phpstan-return array{declaration:Declaration|null,status:string,error:string}
	 */
	public static function parse( string $xml ): array {
		if ( strlen( $xml ) > self::MAX_BYTES ) {
			return self::failed( 'too_large', 'The file is larger than 1 MB.' );
		}

		if ( 1 === preg_match( '/<!ENTITY/i', $xml ) ) {
			return self::failed( 'broken', 'The file declares entities, which SiteChorus does not read.' );
		}

		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return self::failed( 'broken', 'PHP\'s XML support (SimpleXML) is not installed.' );
		}

		$previous = libxml_use_internal_errors( true );

		try {
			// No LIBXML_NOENT or LIBXML_DTDLOAD: entities are not substituted and no DTD is loaded.
			$root   = simplexml_load_string( $xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA );
			$errors = libxml_get_errors();
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		if ( false === $root ) {
			$first = $errors[0] ?? null;
			$line  = null === $first ? '' : sprintf( ' (line %d: %s)', $first->line, trim( $first->message ) );

			return self::failed( 'broken', 'The file is not valid XML' . $line . '.' );
		}

		if ( 'wpml-config' !== $root->getName() ) {
			return self::failed( 'broken', 'The file\'s root element is not <wpml-config>.' );
		}

		return array(
			'declaration' => self::declaration( $root ),
			'status'      => 'read',
			'error'       => '',
		);
	}

	/**
	 * Merge the files read, in order, into the stored result.
	 *
	 * @param array                     $read         Each file: `file`, `plugin`, and what `read_file()` returned.
	 * @phpstan-param list<array{file:string,plugin:string,declaration:Declaration|null,status:string,error:string}> $read
	 * @param callable(string): ?string $current_text The current value of an admin text by key, null when it is not text.
	 * @return array<string,mixed>
	 * @phpstan-return Document
	 */
	public static function merge( array $read, callable $current_text ): array {
		$result = self::empty_result();

		foreach ( $read as $entry ) {
			$origin            = array(
				'file'   => $entry['file'],
				'plugin' => $entry['plugin'],
			);
			$result['files'][] = $origin + array(
				'status' => $entry['status'],
				'error'  => $entry['error'],
			);
			$declared          = $entry['declaration'];

			if ( null === $declared ) {
				continue;
			}

			foreach ( array( 'meta_keys', 'term_meta_keys' ) as $section ) {
				foreach ( $declared[ $section ] as $key => $rule ) {
					$key   = (string) $key;
					$known = $result[ $section ][ $key ] ?? null;

					if ( null === $known ) {
						$result[ $section ][ $key ] = array( 'rule' => $rule ) + $origin;
					} elseif ( $known['rule'] !== $rule ) {
						$result['conflicts'][] = array(
							'section' => $section,
							'name'    => $key,
							'file'    => $entry['file'],
						);
					}
				}
			}

			foreach ( array( 'post_types', 'taxonomies' ) as $section ) {
				foreach ( $declared[ $section ] as $name ) {
					$result[ $section ][ $name ] ??= $origin;
				}
			}

			foreach ( $declared['blocks'] as $block => $attributes ) {
				$known = $result['blocks'][ $block ] ?? array( 'attributes' => array() ) + $origin;

				$known['attributes']        = array_values( array_unique( array_merge( $known['attributes'], $attributes ) ) );
				$result['blocks'][ $block ] = $known;
			}

			foreach ( $declared['options'] as $key ) {
				if ( isset( $result['options'][ $key ] ) ) {
					continue;
				}

				$text = $current_text( $key );

				if ( null !== $text && mb_strlen( $text ) > self::ADMIN_TEXT_LIMIT ) {
					$result['unsupported'][] = array(
						'section' => 'admin-texts',
						'name'    => $key,
						'reason'  => 'too_long',
						'file'    => $entry['file'],
					);
					continue;
				}

				$result['options'][ $key ] = $origin;
			}

			foreach ( $declared['unsupported'] as $item ) {
				$result['unsupported'][] = $item + array( 'file' => $entry['file'] );
			}

			foreach ( $declared['ignored'] as $section ) {
				$result['ignored'][] = array(
					'section' => $section,
					'file'    => $entry['file'],
				);
			}
		}//end foreach

		foreach ( array( 'meta_keys', 'term_meta_keys', 'post_types', 'taxonomies', 'blocks', 'options' ) as $section ) {
			ksort( $result[ $section ] );
		}

		return $result;
	}

	/**
	 * A result with no file read.
	 *
	 * @return array<string,mixed>
	 * @phpstan-return Document
	 */
	public static function empty_result(): array {
		return array(
			'version'        => self::VERSION,
			'files'          => array(),
			'meta_keys'      => array(),
			'term_meta_keys' => array(),
			'post_types'     => array(),
			'taxonomies'     => array(),
			'blocks'         => array(),
			'options'        => array(),
			'unsupported'    => array(),
			'ignored'        => array(),
			'conflicts'      => array(),
		);
	}

	/**
	 * What one parsed file declares.
	 *
	 * @param SimpleXMLElement $root The `wpml-config` element.
	 * @return array<string,mixed>
	 * @phpstan-return Declaration
	 */
	private static function declaration( SimpleXMLElement $root ): array {
		$found = array(
			'meta_keys'      => array(),
			'term_meta_keys' => array(),
			'post_types'     => array(),
			'taxonomies'     => array(),
			'blocks'         => array(),
			'options'        => array(),
			'unsupported'    => array(),
			'ignored'        => array(),
		);

		foreach ( $root->children() as $section ) {
			$name = $section->getName();

			if ( ! in_array( $name, self::SECTIONS, true ) ) {
				if ( ! in_array( $name, $found['ignored'], true ) ) {
					$found['ignored'][] = $name;
				}
				continue;
			}

			match ( $name ) {
				'custom-fields'      => self::fields( $section, 'custom-field', 'custom-fields', $found['meta_keys'], $found['unsupported'] ),
				'custom-term-fields' => self::fields( $section, 'custom-term-field', 'custom-term-fields', $found['term_meta_keys'], $found['unsupported'] ),
				'custom-types'       => self::types( $section, 'custom-type', TranslatableTypes::EXCLUDED_POST_TYPES, $found['post_types'] ),
				'taxonomies'         => self::types( $section, 'taxonomy', TranslatableTypes::EXCLUDED_TAXONOMIES, $found['taxonomies'] ),
				'gutenberg-blocks'   => self::blocks( $section, $found['blocks'], $found['unsupported'] ),
				'admin-texts'        => self::admin_texts( $section, array(), $found['options'], $found['unsupported'] ),
			};
		}//end foreach

		// Term fields to translate: terms have no custom fields as parts.
		foreach ( $found['term_meta_keys'] as $key => $rule ) {
			if ( FileRules::TRANSLATE === $rule ) {
				unset( $found['term_meta_keys'][ $key ] );
				$found['unsupported'][] = array(
					'section' => 'custom-term-fields',
					'name'    => (string) $key,
					'reason'  => 'term_field_translation',
				);
			}
		}

		$found['options'] = array_values( array_unique( $found['options'] ) );

		return $found;
	}

	/**
	 * Custom field rules of a section.
	 *
	 * @param SimpleXMLElement                $section     Section.
	 * @param string                          $element     Entry element name.
	 * @param string                          $name        Section name.
	 * @param array<string,string>            $rules       Rules found, by key.
	 * @param array<int,array<string,string>> $unsupported Entries not supported.
	 * @phpstan-param list<array{section:string,name:string,reason:string}> $unsupported
	 */
	private static function fields( SimpleXMLElement $section, string $element, string $name, array &$rules, array &$unsupported ): void {
		foreach ( $section->{$element} as $field ) {
			$key    = trim( (string) $field );
			$action = strtolower( trim( (string) ( $field['action'] ?? '' ) ) );
			$rule   = self::FIELD_ACTIONS[ $action ] ?? null;

			if ( '' === $key || null === $rule || isset( $rules[ $key ] ) ) {
				continue;
			}

			$reason = self::field_problem( $key );

			if ( null !== $reason ) {
				$unsupported[] = array(
					'section' => $name,
					'name'    => $key,
					'reason'  => $reason,
				);
				continue;
			}

			$rules[ $key ] = $rule;
		}//end foreach
	}

	/**
	 * Why a custom field name cannot be honoured, or null.
	 *
	 * @param string $key Field name.
	 * @return string|null
	 */
	private static function field_problem( string $key ): ?string {
		if ( str_contains( $key, '*' ) ) {
			return 'wildcard';
		}

		if ( strlen( $key ) > 255 ) {
			return 'invalid_name';
		}

		foreach ( TranslationSettingsInput::RESERVED_META_PREFIXES as $prefix ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return 'reserved';
			}
		}

		return null;
	}

	/**
	 * Post types or taxonomies declared with `translate="1"`.
	 *
	 * @param SimpleXMLElement $section  Section.
	 * @param string           $element  Entry element name.
	 * @param array            $excluded Names that can never be translatable.
	 * @phpstan-param list<string> $excluded
	 * @param array            $names    Names found.
	 * @phpstan-param list<string> $names
	 */
	private static function types( SimpleXMLElement $section, string $element, array $excluded, array &$names ): void {
		foreach ( $section->{$element} as $type ) {
			$name = trim( (string) $type );

			if ( '1' === trim( (string) ( $type['translate'] ?? '' ) ) && Settings::is_type_name( $name ) && ! in_array( $name, $excluded, true ) && ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}
	}

	/**
	 * Block attributes of blocks declared with `translate="1"`: top-level
	 * `<key name="…"/>` elements. Inner HTML (`<xpath>`) follows the block
	 * rules SiteChorus already has.
	 *
	 * @param SimpleXMLElement                $section     Section.
	 * @param array<string,list<string>>      $blocks      Attributes found, by block name.
	 * @param array<int,array<string,string>> $unsupported Entries not supported.
	 * @phpstan-param list<array{section:string,name:string,reason:string}> $unsupported
	 */
	private static function blocks( SimpleXMLElement $section, array &$blocks, array &$unsupported ): void {
		foreach ( $section->{'gutenberg-block'} as $block ) {
			$type = trim( (string) ( $block['type'] ?? '' ) );

			if ( '1' !== trim( (string) ( $block['translate'] ?? '' ) ) || 1 !== preg_match( self::BLOCK_PATTERN, $type ) ) {
				continue;
			}

			foreach ( $block->key as $key ) {
				$attribute = trim( (string) ( $key['name'] ?? '' ) );
				$reason    = null;

				if ( $key->count() > 0 || '' !== trim( (string) ( $key['encoding'] ?? '' ) ) ) {
					$reason = 'nested';
				} elseif ( 'regex' === trim( (string) ( $key['search-method'] ?? '' ) ) ) {
					$reason = 'regex';
				} elseif ( str_contains( $attribute, '*' ) ) {
					$reason = 'wildcard';
				} elseif ( '' !== trim( (string) ( $key['type'] ?? '' ) ) ) {
					$reason = 'link';
				} elseif ( 1 !== preg_match( self::ATTRIBUTE_PATTERN, $attribute ) ) {
					$reason = 'invalid_name';
				}

				if ( null !== $reason ) {
					$unsupported[] = array(
						'section' => 'gutenberg-blocks',
						'name'    => $type . '/' . ( '' === $attribute ? '?' : $attribute ),
						'reason'  => $reason,
					);
					continue;
				}

				$blocks[ $type ] ??= array();

				if ( ! in_array( $attribute, $blocks[ $type ], true ) ) {
					$blocks[ $type ][] = $attribute;
				}
			}//end foreach
		}//end foreach
	}

	/**
	 * Admin text key paths: each leaf `<key name="…"/>` below `admin-texts`,
	 * its option name first.
	 *
	 * @param SimpleXMLElement                $node        Section or key.
	 * @param array                           $path        Path so far.
	 * @phpstan-param list<string> $path
	 * @param array                           $keys        Keys found.
	 * @phpstan-param list<string> $keys
	 * @param array<int,array<string,string>> $unsupported Entries not supported.
	 * @phpstan-param list<array{section:string,name:string,reason:string}> $unsupported
	 */
	private static function admin_texts( SimpleXMLElement $node, array $path, array &$keys, array &$unsupported ): void {
		foreach ( $node->key as $key ) {
			$segment = trim( (string) ( $key['name'] ?? '' ) );
			$here    = array_merge( $path, array( $segment ) );
			$name    = implode( '/', $here );

			if ( str_contains( $segment, '*' ) ) {
				$unsupported[] = array(
					'section' => 'admin-texts',
					'name'    => $name,
					'reason'  => 'wildcard',
				);
				continue;
			}

			if ( 1 !== preg_match( self::OPTION_SEGMENT_PATTERN, $segment ) ) {
				$unsupported[] = array(
					'section' => 'admin-texts',
					'name'    => $name,
					'reason'  => 'invalid_name',
				);
				continue;
			}

			if ( $key->key->count() > 0 ) {
				self::admin_texts( $key, $here, $keys, $unsupported );
				continue;
			}

			$keys[] = $name;
		}//end foreach
	}

	/**
	 * A file that could not be read.
	 *
	 * @param string $status `broken`, `too_large` or `skipped`.
	 * @param string $error  Why, in English (developers read it in the stored result).
	 * @return array{declaration:null,status:string,error:string}
	 */
	private static function failed( string $status, string $error ): array {
		return array(
			'declaration' => null,
			'status'      => $status,
			'error'       => $error,
		);
	}

	/**
	 * Active plugins of the site, network-activated ones included, by main file.
	 *
	 * @return list<string>
	 */
	private static function active_plugins(): array {
		$plugins = get_option( 'active_plugins', array() );
		$plugins = is_array( $plugins ) ? array_values( array_filter( $plugins, 'is_string' ) ) : array();

		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );

			foreach ( is_array( $network ) ? array_keys( $network ) : array() as $plugin ) {
				if ( ! in_array( (string) $plugin, $plugins, true ) ) {
					$plugins[] = (string) $plugin;
				}
			}
		}

		return $plugins;
	}

	/**
	 * A plugin's name from its header, else its folder.
	 *
	 * @param string $plugin Main file, relative to the plugins folder.
	 * @return string
	 */
	private static function plugin_name( string $plugin ): string {
		$file    = WP_PLUGIN_DIR . '/' . $plugin;
		$headers = is_readable( $file ) ? get_file_data( $file, array( 'name' => 'Plugin Name' ), 'plugin' ) : array();
		$name    = trim( (string) ( $headers['name'] ?? '' ) );

		return '' === $name ? dirname( $plugin ) : $name;
	}

	/**
	 * A theme's name, else its folder.
	 *
	 * @param string $stylesheet Theme folder.
	 * @return string
	 */
	private static function theme_name( string $stylesheet ): string {
		$name = trim( (string) wp_get_theme( $stylesheet )->get( 'Name' ) );

		return '' === $name ? $stylesheet : $name;
	}

	/**
	 * A file's path from the WordPress folder, such as
	 * `wp-content/plugins/garden-shop-extras/wpml-config.xml`.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private static function relative( string $path ): string {
		$path = wp_normalize_path( $path );

		foreach ( array( ABSPATH, dirname( WP_CONTENT_DIR ) . '/' ) as $base ) {
			$base = wp_normalize_path( $base );

			if ( str_starts_with( $path, $base ) ) {
				return ltrim( substr( $path, strlen( $base ) ), '/' );
			}
		}

		return basename( dirname( $path ) ) . '/' . basename( $path );
	}
}
