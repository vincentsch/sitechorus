<?php
/**
 * What happens to each custom field in translations.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;

/**
 * Decides each custom field (post meta key): translated as a part, copied
 * into new translations as it is, or left alone.
 *
 * 1. A key in one of the person's lists (`translatable_meta_keys`,
 *    `copied_meta_keys`, `ignored_meta_keys`) gets that rule, source
 *    `person`.
 * 2. Otherwise a rule a theme's or plugin's `wpml-config.xml` declares
 *    (`Compat\Wpml\FileRules`), source `wpml`, with the file and its
 *    theme or plugin.
 * 3. Otherwise the key is left alone, source `default`.
 *
 * `PostCopier` (copies) and `PostSegmenter` (which fields become parts)
 * ask these rules, so copies, runs and the segments workflow all follow
 * them; the filter `sitechorus_translatable_meta_keys` still adjusts the
 * translated keys per post type afterwards. File rules are never written
 * into the settings.
 *
 * @phpstan-type FieldRule array{rule:string,source:string,file?:string,plugin?:string}
 */
final class FieldRules {

	public const TRANSLATE = FileRules::TRANSLATE;
	public const COPY      = FileRules::COPY;
	public const IGNORE    = FileRules::IGNORE;

	public const SOURCE_PERSON  = 'person';
	public const SOURCE_FILE    = 'wpml';
	public const SOURCE_DEFAULT = 'default';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The files' rules by key.
	 *
	 * @var array<string,array{rule:string,file:string,plugin:string}>
	 */
	private array $files;

	/**
	 * Create the rules.
	 *
	 * @param Settings|null                                                   $settings Settings, the stored ones by default.
	 * @param array<string,array{rule:string,file:string,plugin:string}>|null $files    The files' rules by key, the stored ones by default.
	 */
	public function __construct( ?Settings $settings = null, ?array $files = null ) {
		$this->settings = $settings ?? ( new SettingsStore() )->get();
		$this->files    = $files ?? FileRules::meta_keys();
	}

	/**
	 * The rule of one custom field.
	 *
	 * @param string $key Post meta key.
	 * @return array<string,string>
	 * @phpstan-return FieldRule
	 */
	public function for_meta_key( string $key ): array {
		foreach ( $this->person_lists() as $rule => $keys ) {
			if ( in_array( $key, $keys, true ) ) {
				return array(
					'rule'   => $rule,
					'source' => self::SOURCE_PERSON,
				);
			}
		}

		$file = $this->files[ $key ] ?? null;

		if ( null !== $file ) {
			return array(
				'rule'   => $file['rule'],
				'source' => self::SOURCE_FILE,
				'file'   => $file['file'],
				'plugin' => $file['plugin'],
			);
		}

		return array(
			'rule'   => self::IGNORE,
			'source' => self::SOURCE_DEFAULT,
		);
	}

	/**
	 * Keys whose text is translated.
	 *
	 * @return list<string>
	 */
	public function translated_keys(): array {
		return $this->keys_with( self::TRANSLATE );
	}

	/**
	 * Keys copied into new translations as they are.
	 *
	 * @return list<string>
	 */
	public function copied_keys(): array {
		return $this->keys_with( self::COPY );
	}

	/**
	 * The files' rules in effect: those of keys the person has not decided.
	 *
	 * @return array<string,array{rule:string,file:string,plugin:string}>
	 */
	public function from_files(): array {
		$decided = array_merge( ...array_values( $this->person_lists() ) );

		return array_diff_key( $this->files, array_flip( $decided ) );
	}

	/**
	 * Keys with a rule: the person's first, then the files'.
	 *
	 * @param string $rule Rule.
	 * @return list<string>
	 */
	private function keys_with( string $rule ): array {
		$keys = $this->person_lists()[ $rule ];

		foreach ( $this->from_files() as $key => $file ) {
			if ( $rule === $file['rule'] ) {
				$keys[] = (string) $key;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * The person's lists by rule.
	 *
	 * @return array{translate:list<string>,copy:list<string>,ignore:list<string>}
	 */
	private function person_lists(): array {
		return array(
			self::TRANSLATE => $this->settings->translatable_meta_keys,
			self::COPY      => $this->settings->copied_meta_keys,
			self::IGNORE    => $this->settings->ignored_meta_keys,
		);
	}
}
