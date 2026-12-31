<?php
/**
 * JSON schemas of the export.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Export\Exporter;
use SiteChorus\Settings\Settings;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\StringTranslation;

/**
 * The schema of the document `Export\Exporter` builds, as JSON Schema
 * 2020-12 for OpenAPI 3.1 (part of `Schemas::components()`) and as a file of
 * its own for readers outside the plugin, `docs/export-schema.json`.
 *
 * Unlike the API's other answers, every object with fixed fields refuses
 * fields it does not name, so a field added to the export without its
 * description here fails the tests. Maps keyed by language, role, option,
 * taxonomy or post type describe their values.
 */
final class ExportSchemas {

	/**
	 * Where the API's component schemas live in the OpenAPI document.
	 */
	private const COMPONENTS = '#/components/schemas/';

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		return array(
			'Export'         => self::export(),
			'ExportEdition'  => self::edition(),
			'ExportMarket'   => self::market(),
			'ExportMember'   => self::member(),
			'ExportImage'    => self::image(),
			'ExportText'     => self::text(),
			'ExportSettings' => self::settings(),
		);
	}

	/**
	 * The schema as a document of its own: `Export` and every component it
	 * refers to under `$defs`.
	 *
	 * @param string $version Plugin version.
	 * @return array<string,mixed>
	 */
	public static function standalone( string $version ): array {
		$components = Schemas::components();
		$open       = array( 'Export' );
		$defs       = array();

		while ( array() !== $open ) {
			$name = array_shift( $open );

			if ( ! isset( $defs[ $name ] ) ) {
				$defs[ $name ] = self::with_local_references( $components[ $name ], $open );
			}
		}

		return array(
			'$schema'     => 'https://json-schema.org/draft/2020-12/schema',
			'title'       => 'SiteChorus export',
			'description' => 'The export of SiteChorus ' . $version . ' (format ' . Exporter::FORMAT . '): what `GET /wp-json/sitechorus/v1/export`, "Download the export" under Settings → Data and privacy and `wp sitechorus export` give. This file describes the export of the plugin version that wrote it, so validate an export with the file of the version in its `plugin_version`. Later versions may add fields within this format: readers ignore fields they do not know. A field that changes its meaning gets a new format.',
			'$ref'        => '#/$defs/Export',
			'$defs'       => $defs,
		);
	}

	/**
	 * A schema whose references point to `$defs` instead of the OpenAPI
	 * document's components.
	 *
	 * @param array<int|string,mixed> $schema Schema.
	 * @param string[]                $names  Receives the names of the components it refers to.
	 * @phpstan-param list<string> $names
	 * @return array<int|string,mixed>
	 */
	private static function with_local_references( array $schema, array &$names ): array {
		foreach ( $schema as $key => $value ) {
			if ( is_array( $value ) ) {
				$schema[ $key ] = self::with_local_references( $value, $names );
			} elseif ( '$ref' === $key && is_string( $value ) ) {
				$name           = substr( $value, strlen( self::COMPONENTS ) );
				$names[]        = $name;
				$schema[ $key ] = '#/$defs/' . $name;
			}
		}

		return $schema;
	}

	/**
	 * The document.
	 *
	 * @return array<string,mixed>
	 */
	private static function export(): array {
		$kind = array(
			'type' => 'string',
			'enum' => ObjectRef::KINDS,
		);
		$id   = self::id( 'Post or term ID on this site.' );

		return self::fixed(
			array(
				'format'            => array(
					'type'        => 'string',
					'const'       => Exporter::FORMAT,
					'description' => 'Name of the format. Later versions may add fields within it, so readers ignore fields they do not know; a field that changes its meaning gets a new format.',
				),
				'exported_at'       => self::time( 'When the export was made.' ),
				'site'              => array(
					'type'        => 'string',
					'description' => 'The site\'s address.',
				),
				'plugin_version'    => array(
					'type'        => 'string',
					'description' => 'The SiteChorus version that made the export.',
				),
				'editions'          => self::items( self::ref( 'ExportEdition' ), 'Every language, hidden ones included, in the site\'s order.' ),
				'groups'            => self::items(
					self::fixed(
						array(
							'id'      => array( 'type' => 'string' ),
							'members' => self::items( self::ref( 'ExportMember' ), 'In the order of the languages.' ),
						)
					),
					'The translation groups: which posts, and which terms, are versions of each other. By ID.'
				),
				'provenance'        => self::items(
					self::fixed(
						array(
							'kind'      => $kind,
							'id'        => $id,
							'source_id' => self::nullable( self::id( 'ID of the post or term it was made from; null when none is stored.' ) ),
							'origin'    => self::nullable(
								array(
									'type'        => 'string',
									'pattern'     => '^(' . GroupMeta::ORIGIN_HUMAN . '|' . GroupMeta::ORIGIN_AGENT . '|' . GroupMeta::ORIGIN_IMPORTED . '|' . GroupMeta::MACHINE_PREFIX . '.+)$',
									'description' => 'Where it came from, written once when it was made, so edits and updates never change it: `human` (a person), `agent` (a coding agent), `imported` (another plugin\'s translation), or `machine:` and the translation source that wrote it, such as `machine:deepl`. Null when none is stored.',
								)
							),
						)
					),
					'Where the members of the groups came from, for every member with a stored source or origin. Posts before terms, by ID.'
				),
				'left_untranslated' => self::items(
					self::fixed(
						array(
							'kind' => $kind,
							'id'   => $id,
						) + self::found() + array(
							'editions' => self::strings( 'IDs of the languages it is left untranslated in.' ),
						)
					),
					'Posts and terms left in their own language on purpose, each with what finds it on another site. Whole post types and taxonomies kept in their own language are in `settings`. Posts before terms, by ID.'
				),
				'not_in_market'     => self::items(
					self::fixed(
						array(
							'kind' => $kind,
							'id'   => $id,
						) + self::found() + array(
							'editions' => self::strings( 'IDs of the market languages it is left out of.' ),
						)
					),
					'Posts left out of a market language on purpose ("Leave out of German (Austria)"), each with what finds it on another site: the language does not show them as market pages. The mark is stored with the original of a group, or with a post that is linked to nothing, and counts for the whole group. By ID.'
				),
				'market_only'       => self::items( self::ref( 'ExportMember' ), 'Posts kept only in their own language ("Only in German (Austria)"), with the role `market_only`: they belong to no group and no other language shows them or asks for a version. By ID.' ),
				'equivalents'       => self::items(
					self::fixed(
						array(
							'kind' => $kind,
							'id'   => $id,
						) + self::found() + array(
							'equivalents' => self::map(
								self::fixed( array( 'id' => $id ) + self::found() ),
								'By language ID, the post that serves the same purpose there without being a translation, with what finds it on another site. One that no longer exists is left out.'
							),
						)
					),
					'Posts with an equivalent in another language, each with what finds it on another site. Each entry is written as stored, so a pair set through SiteChorus is listed from both sides; only a target that no longer exists is left out. By ID.'
				),
				'menus'             => self::items(
					self::fixed(
						array(
							'id'       => self::id( 'Menu ID on this site.' ),
							'slug'     => array(
								'type'        => 'string',
								'description' => 'The menu\'s slug, which tells menus with the same name apart.',
							),
							'name'     => array( 'type' => 'string' ),
							'versions' => self::map(
								self::fixed(
									array(
										'id'   => self::id( 'Menu ID on this site.' ),
										'slug' => array( 'type' => 'string' ),
										'name' => array( 'type' => 'string' ),
									)
								),
								'The menu\'s version per language ID.'
							),
						)
					),
					'The menus with a version in another language, by ID. Their items are in WordPress\'s own export.'
				),
				'media'             => self::items( self::ref( 'ExportImage' ), 'The images with texts in another language or with a version of their own for it, by ID.' ),
				'strings'           => self::items( self::ref( 'ExportText' ), 'The theme, plugin and site texts with at least one stored translation, by domain, context and original. Other texts are left out: a scan finds them again.' ),
				'site_texts'        => self::map(
					self::map( array( 'type' => 'string' ), 'Texts by option name, such as `blogname` (the site title) and `blogdescription` (the tagline), or by an option name and a path into an array option.' ),
					'The site\'s own texts in other languages, by language ID.'
				),
				'settings'          => self::ref( 'ExportSettings' ),
			),
			'Everything SiteChorus knows about a site. IDs are this site\'s; `guid`, `path` and `file` find the same post, term or image on another site with the same content. Times are in UTC. Every list has a fixed order, so two exports of an unchanged site differ only in `exported_at`. The pages, menus and images themselves are in WordPress\'s own export (Tools → Export). Left out are keys, passwords and tokens, everything about people, what SiteChorus rebuilds by itself, and runs, Activity and change records.'
		);
	}

	/**
	 * One language.
	 *
	 * @return array<string,mixed>
	 */
	private static function edition(): array {
		$mode = static fn ( array $modes ): array => array(
			'type' => 'string',
			'enum' => $modes,
		);

		return self::fixed(
			array(
				'id'                 => array(
					'type'        => 'string',
					'description' => 'The language\'s ID on this site, such as `de`. Every other section uses it.',
				),
				'main'               => array(
					'type'        => 'boolean',
					'description' => 'Whether it is the site\'s main language.',
				),
				'language'           => array(
					'type'        => 'string',
					'description' => 'BCP 47 language tag.',
				),
				'locale'             => array(
					'type'        => 'string',
					'description' => 'WordPress locale.',
				),
				'fallback_locale'    => self::nullable(
					array(
						'type'        => 'string',
						'description' => 'WordPress locale whose theme and plugin translations stand in for missing ones.',
					)
				),
				'name'               => array( 'type' => 'string' ),
				'native_name'        => array( 'type' => 'string' ),
				'direction'          => array(
					'type' => 'string',
					'enum' => Edition::DIRECTIONS,
				),
				'address'            => self::fixed(
					array(
						'mode'   => $mode( EditionAddress::MODES ),
						'prefix' => array( 'type' => 'string' ),
						'domain' => array( 'type' => 'string' ),
					),
					'Where the language lives: the site\'s own address (`root`), a path `prefix` or a `domain` of its own.',
					array( 'mode' )
				),
				'fallback_edition'   => self::nullable(
					array(
						'type'        => 'string',
						'description' => 'ID of the language whose version stands in first where one is missing; null for the main language\'s.',
					)
				),
				'state'              => array(
					'type'        => 'string',
					'enum'        => Edition::STATES,
					'description' => '`live`, or `hidden` from visitors.',
				),
				'flag'               => self::nullable( array( 'type' => 'string' ) ),
				'market'             => array(
					'anyOf'       => array(
						self::ref( 'ExportMarket' ),
						array( 'type' => 'null' ),
					),
					'description' => 'The market details of the language, or null for a plain language and for stored details without a valid country.',
				),
				'content_policy'     => array(
					'type'        => 'string',
					'enum'        => Edition::CONTENT_POLICIES,
					'description' => 'What its lists and menus show where a page has no version in it: `hide` leaves the page out, `fallback` shows the version in `fallback_edition`, or else the main language\'s, and `market_pages` (only with `market`) shows the chosen kinds of pages of its fallback language at its own address as market pages.',
				),
				'update_rule'        => array(
					'type'        => 'string',
					'enum'        => Edition::UPDATE_RULES,
					'description' => 'What happens when a translation source updates a translation: `publish` saves it, `draft` keeps it waiting for a person, `flag_only` only marks the translation as outdated.',
				),
				'order'              => array( 'type' => 'integer' ),
				'previous_addresses' => self::items(
					self::fixed(
						array(
							'mode'   => $mode( array( EditionAddress::PREFIX, EditionAddress::DOMAIN ) ),
							'prefix' => array( 'type' => 'string' ),
							'domain' => array( 'type' => 'string' ),
							'until'  => self::time( 'When the language left it.' ),
						),
						'',
						array( 'mode', 'until' )
					),
					'Earlier prefixes and domains that redirect to the current address, newest first.'
				),
			)
		);
	}

	/**
	 * One member of a translation group, or one post kept only in its own
	 * language.
	 *
	 * @return array<string,mixed>
	 */
	private static function member(): array {
		return self::fixed(
			array(
				'kind'    => array(
					'type' => 'string',
					'enum' => ObjectRef::KINDS,
				),
				'id'      => self::id( 'Post or term ID on this site.' ),
				'edition' => array(
					'type'        => 'string',
					'description' => 'ID of its language.',
				),
				'role'    => array(
					'type'        => 'string',
					'enum'        => GroupMeta::ROLES,
					'description' => 'Its role. In a group: the `original`, a `translation` or an `adaptation` (its text differs on purpose, so nothing updates it by itself). `market_only` is the role of a post kept only in its own language, which has no group: such posts are listed in `market_only`.',
				),
			) + array_merge(
				self::found(),
				array(
					'status' => self::nullable(
						array(
							'type'        => 'string',
							'description' => 'The post\'s status: `publish`, `draft`, `pending`, `private`, `future`, `trash`, or one another plugin adds. Null for a term. A version in the trash is a member until it is unlinked or deleted.',
						)
					),
				)
			)
		);
	}

	/**
	 * What finds a post or term on another site: its type, GUID, path and
	 * status.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function found(): array {
		return array(
			'type'   => array(
				'type'        => 'string',
				'description' => 'Post type or taxonomy, such as `page` or `category`.',
			),
			'guid'   => self::nullable(
				array(
					'type'        => 'string',
					'description' => 'WordPress\'s GUID of the post, which its own export and import keep. Null for a term.',
				)
			),
			'path'   => self::nullable(
				array(
					'type'        => 'string',
					'description' => 'The slugs of its parents and then its own, as stored, without the language\'s prefix or domain and without other words of its address such as `category`. A post in the trash, and a parent in the trash, count with the slug they had before, which they get back when they are restored. Null for a draft without a slug.',
				)
			),
			'status' => self::nullable(
				array(
					'type'        => 'string',
					'description' => 'The post\'s status: `publish`, `draft`, `pending`, `private`, `future`, `trash`, or one another plugin adds. Null for a term.',
				)
			),
		);
	}

	/**
	 * One image.
	 *
	 * @return array<string,mixed>
	 */
	private static function image(): array {
		$id   = self::id( 'Attachment ID on this site.' );
		$guid = array(
			'type'        => 'string',
			'description' => 'WordPress\'s GUID of the attachment.',
		);
		$file = self::nullable(
			array(
				'type'        => 'string',
				'description' => 'The file in the uploads folder, such as `2026/11/team.jpg`; null when none is stored.',
			)
		);

		return self::fixed(
			array(
				'id'       => $id,
				'guid'     => $guid,
				'file'     => $file,
				'texts'    => self::map(
					self::fixed(
						array(
							'alt'         => array( 'type' => 'string' ),
							'caption'     => array( 'type' => 'string' ),
							'title'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
						),
						'',
						array()
					),
					'The image\'s texts in other languages, by language ID; only the ones that are stored.'
				),
				'versions' => self::map(
					self::fixed(
						array(
							'id'   => $id,
							'guid' => $guid,
							'file' => $file,
						)
					),
					'The image shown instead of it, by language ID.'
				),
			)
		);
	}

	/**
	 * One theme, plugin or site text with its translations.
	 *
	 * @return array<string,mixed>
	 */
	private static function text(): array {
		return self::fixed(
			array(
				'domain'       => array(
					'type'        => 'string',
					'description' => 'Text domain.',
				),
				'context'      => self::nullable(
					array(
						'type'        => 'string',
						'description' => 'Gettext context; null for none.',
					)
				),
				'original'     => array(
					'type'        => 'string',
					'description' => 'The original, the singular for a text with plural forms.',
				),
				'plural'       => self::nullable(
					array(
						'type'        => 'string',
						'description' => 'The plural original; null for a text without plural forms.',
					)
				),
				'source_kind'  => array(
					'type'        => 'string',
					'enum'        => CatalogueString::SOURCE_KINDS,
					'description' => 'What the text was found in.',
				),
				'source_slug'  => array(
					'type'        => 'string',
					'description' => 'Folder name of the theme or plugin, such as `twentytwentyfive`.',
				),
				'translations' => self::map(
					self::fixed(
						array(
							'text'       => array(
								'type'        => array( 'string', 'array' ),
								'description' => 'The translation, or the list of its plural forms for a text with plural forms.',
								'items'       => array( 'type' => 'string' ),
							),
							'origin'     => array(
								'type'        => 'string',
								'enum'        => StringTranslation::ORIGINS,
								'description' => 'Who wrote it: a `person`, a `run` of a translation source or an `import`.',
							),
							'updated_at' => self::time( 'When it was written.' ),
						)
					),
					'By language ID.'
				),
			)
		);
	}

	/**
	 * The settings.
	 *
	 * @return array<string,mixed>
	 */
	private static function settings(): array {
		$text  = array( 'type' => 'string' );
		$words = self::strings( '' );
		$flag  = array( 'type' => 'boolean' );
		$types = static fn ( string $description ): array => self::nullable( self::strings( $description . '; null while SiteChorus decides.' ) );
		$bases = static fn ( array $value, string $description ): array => self::map(
			self::fixed(
				array(
					'taxonomies' => self::map( $value, 'By taxonomy.' ),
					'post_types' => self::map( $value, 'By post type.' ),
					'author'     => $value,
					'search'     => $value,
					'page'       => $value,
					'front'      => $value,
				),
				'',
				array()
			),
			$description
		);

		return self::fixed(
			array(
				'translatable_post_types'            => $types( 'Post types with languages' ),
				'translatable_taxonomies'            => $types( 'Taxonomies with languages' ),
				'untranslated_post_types'            => self::strings( 'Post types kept in their own language on purpose.' ),
				'untranslated_taxonomies'            => self::strings( 'Taxonomies kept in their own language on purpose.' ),
				'translatable_meta_keys'             => self::strings( 'Custom fields whose text is translated.' ),
				'copied_meta_keys'                   => self::strings( 'Custom fields copied unchanged into new translations.' ),
				'ignored_meta_keys'                  => self::strings( 'Custom fields left alone.' ),
				'glossary'                           => self::items(
					self::fixed(
						array(
							'term'         => $text,
							'translations' => self::map( $text, 'By language ID.' ),
							'note'         => $text,
						)
					),
					'Terms that are always translated the same way, in the site\'s order. `term` is in the main language.'
				),
				'translation_notes'                  => self::map(
					self::fixed(
						array(
							'form_of_address' => array(
								'type' => 'string',
								'enum' => Settings::FORMS_OF_ADDRESS,
							),
							'instructions'    => $text,
							'readers'         => array(
								'type'        => 'string',
								'description' => '`everywhere`, or the country or region where the readers live; absent for the language\'s default: the country of its own market details (`editions[].market.country`), else the region of its tag, else many countries.',
							),
							'measurements'    => array(
								'type' => 'string',
								'enum' => Settings::MEASUREMENTS,
							),
							'local_facts'     => array(
								'type' => 'string',
								'enum' => Settings::LOCAL_FACTS,
							),
						),
						'',
						array( 'form_of_address', 'instructions', 'measurements', 'local_facts' )
					),
					'The translation notes of each language, by language ID. A language without an entry uses the defaults.'
				),
				'bases'                              => $bases( $text, 'Translated words in addresses, by language ID. `front` is the fixed start of the permalink structure and `page` the word for further pages of a list.' ),
				'bases_previous'                     => $bases( $words, 'Earlier words in addresses, which still redirect, by language ID.' ),
				'x_default'                          => self::nullable(
					array(
						'type'        => 'string',
						'description' => 'ID of the language search engines show to people whose language the site does not have, or `none`; null for the main language.',
					)
				),
				'suggestion'                         => self::fixed(
					array(
						'enabled'           => $flag,
						'position'          => array(
							'type' => 'string',
							'enum' => Settings::SUGGESTION_POSITIONS,
						),
						'home_when_missing' => $flag,
						'texts'             => self::map(
							self::fixed(
								array(
									'message'      => $text,
									'home_message' => $text,
									'go'           => $text,
									'close'        => $text,
								),
								'',
								array()
							),
							'Changed texts by language ID; only the ones that are stored.'
						),
					),
					'The bar that suggests a visitor\'s language.'
				),
				'setup'                              => self::fixed(
					array(
						'translate_by_hand' => $flag,
						'switcher_placed'   => $flag,
					),
					'Answers to the setup checklist.'
				),
				'roles'                              => array(
					'type'                 => array( 'object', 'null' ),
					'description'          => 'Who may translate and who may manage languages and settings, by role name; null while the defaults apply.',
					'additionalProperties' => self::fixed(
						array(
							'translate' => $flag,
							'manage'    => $flag,
						)
					),
				),
				'run_paid_jobs_without_confirmation' => $flag,
				'keep_activity'                      => array(
					'type' => 'string',
					'enum' => Settings::KEEP_ACTIVITY,
				),
				'keep_old_change_records'            => array(
					'type' => 'string',
					'enum' => Settings::KEEP_OLD_CHANGE_RECORDS,
				),
				'delete_data_on_uninstall'           => $flag,
				'indexnow'                           => array(
					'type'        => 'boolean',
					'description' => 'Whether search engines are told about new and changed pages. The key is never in the export.',
				),
				'market_page_post_types'             => self::strings( 'Post types a market language (`content_policy: "market_pages"`) shows as market pages.' ),
				'market_page_taxonomies'             => self::strings( 'Taxonomies whose archives a market language shows as market pages.' ),
			),
			'The site\'s settings. Those of the translation sources are left out.'
		);
	}

	/**
	 * A language's market details as the export writes them: every field,
	 * also those the API fills in by default, so an export reads the same
	 * whatever the API's `Market` adds later.
	 *
	 * @return array<string,mixed>
	 */
	private static function market(): array {
		return self::fixed(
			array(
				'country'  => array(
					'type'        => 'string',
					'pattern'     => '^[A-Z]{2}$',
					'description' => 'ISO 3166-1 country code, such as `AT`. It may differ from the region of the language\'s tag.',
				),
				'currency' => self::nullable(
					array(
						'type'        => 'string',
						'pattern'     => '^[A-Z]{3}$',
						'description' => 'ISO 4217 currency code, such as `EUR`, or null for none.',
					)
				),
				'units'    => array(
					'type'        => 'string',
					'enum'        => array( 'metric', 'imperial' ),
					'description' => 'The units its pages use.',
				),
				'data'     => self::map(
					array( 'type' => array( 'string', 'number', 'boolean' ) ),
					'Extra details themes and plugins read (`sitechorus_market()`), by short lowercase key: text, numbers, or true and false, which keep their type. An object also when there are none.'
				),
			),
			'The market details of a language: the country it is for, its currency, its units and the extra details themes and plugins read.'
		);
	}

	/**
	 * An object with fixed fields and no others.
	 *
	 * @param array<string,array<string,mixed>> $properties  Fields.
	 * @param string                            $description Description, empty for none.
	 * @param string[]|null                     $required    Fields that are always there, null for all.
	 * @phpstan-param list<string>|null $required
	 * @return array<string,mixed>
	 */
	private static function fixed( array $properties, string $description = '', ?array $required = null ): array {
		$schema   = self::described( array( 'type' => 'object' ), $description );
		$required = $required ?? array_keys( $properties );

		if ( array() !== $required ) {
			$schema['required'] = $required;
		}

		return $schema + array(
			'additionalProperties' => false,
			'properties'           => $properties,
		);
	}

	/**
	 * An object keyed by language, role, option, taxonomy or post type.
	 *
	 * @param array<string,mixed> $value       Schema of each value.
	 * @param string              $description Description.
	 * @return array<string,mixed>
	 */
	private static function map( array $value, string $description ): array {
		return array(
			'type'                 => 'object',
			'description'          => $description,
			'additionalProperties' => $value,
		);
	}

	/**
	 * A list.
	 *
	 * @param array<string,mixed> $item        Schema of each item.
	 * @param string              $description Description, empty for none.
	 * @return array<string,mixed>
	 */
	private static function items( array $item, string $description ): array {
		return self::described( array( 'type' => 'array' ), $description ) + array( 'items' => $item );
	}

	/**
	 * A list of strings.
	 *
	 * @param string $description Description, empty for none.
	 * @return array<string,mixed>
	 */
	private static function strings( string $description ): array {
		return self::items( array( 'type' => 'string' ), $description );
	}

	/**
	 * A WordPress ID.
	 *
	 * @param string $description Description.
	 * @return array<string,mixed>
	 */
	private static function id( string $description ): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		);
	}

	/**
	 * A time in UTC.
	 *
	 * @param string $description Description.
	 * @return array<string,mixed>
	 */
	private static function time( string $description ): array {
		return array(
			'type'        => 'string',
			'format'      => 'date-time',
			'description' => $description,
		);
	}

	/**
	 * A schema that also allows null.
	 *
	 * @param array<string,mixed> $schema Schema with one type.
	 * @return array<string,mixed>
	 */
	private static function nullable( array $schema ): array {
		$schema['type'] = array( $schema['type'], 'null' );

		return $schema;
	}

	/**
	 * A schema with a description, unless it is empty.
	 *
	 * @param array<string,mixed> $schema      Schema.
	 * @param string              $description Description.
	 * @return array<string,mixed>
	 */
	private static function described( array $schema, string $description ): array {
		return '' === $description ? $schema : $schema + array( 'description' => $description );
	}

	/**
	 * A reference to a component schema.
	 *
	 * @param string $name Component name.
	 * @return array<string,string>
	 */
	private static function ref( string $name ): array {
		return array( '$ref' => self::COMPONENTS . $name );
	}
}
