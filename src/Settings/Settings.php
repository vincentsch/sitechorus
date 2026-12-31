<?php
/**
 * Site settings value object.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Settings;

/**
 * The site's SiteChorus settings. Immutable; use the `with_*` methods to change a value.
 *
 * @phpstan-type GlossaryEntry array{term:string,translations:array<string,string>,note:string}
 * @phpstan-type TranslationNote array{form_of_address:string,instructions:string,readers?:string,measurements:string,local_facts:string}
 * @phpstan-type AutoUpdate array{on:bool,by:int,since:string}
 * @phpstan-type SourceSettings array{monthly_cap?:int|null,quality?:string,auto_update?:AutoUpdate}
 * @phpstan-type EditionBases array{taxonomies?:array<string,string>,post_types?:array<string,string>,author?:string,search?:string,page?:string,front?:string}
 * @phpstan-type PreviousBases array{taxonomies?:array<string,list<string>>,post_types?:array<string,list<string>>,author?:list<string>,search?:list<string>,page?:list<string>,front?:list<string>}
 * @phpstan-type Suggestion array{enabled:bool,position:string,home_when_missing:bool,texts:array<string,array<string,string>>}
 * @phpstan-type Setup array{translate_by_hand:bool,switcher_placed:bool}
 * @phpstan-type RoleRights array{translate:bool,manage:bool}
 */
final class Settings {

	/**
	 * Ways to address readers a translation can use.
	 */
	public const FORMS_OF_ADDRESS = array( 'default', 'formal', 'informal' );

	/**
	 * Most glossary entries a site may have.
	 */
	public const GLOSSARY_LIMIT = 500;

	/**
	 * Longest instructions per language, in characters.
	 */
	public const INSTRUCTIONS_LIMIT = 1000;

	/**
	 * Value of a translation note's `readers` for readers in many countries.
	 */
	public const READERS_EVERYWHERE = 'everywhere';

	/**
	 * Longest country or region in a translation note's `readers`, in characters.
	 */
	public const READERS_PLACE_LIMIT = 60;

	/**
	 * How a translation writes measurements (`measurements`): the original's
	 * values with the readers' units in brackets (the default), the readers'
	 * units with the original's values in brackets, or as the original
	 * writes them.
	 */
	public const MEASUREMENTS = array( 'original_first', 'readers_first', 'as_written' );

	/**
	 * How a translation treats facts that hold in one country
	 * (`local_facts`): say which country they apply to (the default), or
	 * keep them as the original states them.
	 */
	public const LOCAL_FACTS = array( 'explain', 'keep' );

	/**
	 * Address parts with one translated base each, besides taxonomies and
	 * post types. `front` is the fixed start of the permalink structure
	 * (`thema` of `/thema/%postname%/`), which posts, date archives and the
	 * archives built with it start with.
	 */
	public const SINGLE_BASES = array( 'author', 'search', 'page', 'front' );

	/**
	 * Address parts with a translated base per taxonomy or post type.
	 */
	public const TYPE_BASES = array( 'taxonomies', 'post_types' );

	/**
	 * Most previous values kept per translated base.
	 */
	public const PREVIOUS_BASES_LIMIT = 5;

	/**
	 * Value of `x_default` that leaves `x-default` out.
	 */
	public const X_DEFAULT_NONE = 'none';

	/**
	 * Qualities a translation source may be set to (`sources.<id>.quality`).
	 */
	public const SOURCE_QUALITIES = array( 'economy', 'standard' );

	/**
	 * Positions of the suggestion bar.
	 */
	public const SUGGESTION_POSITIONS = array( 'bottom', 'top' );

	/**
	 * Texts of the suggestion bar a person may change, per edition.
	 */
	public const SUGGESTION_TEXTS = array( 'message', 'home_message', 'go', 'close' );

	/**
	 * Longest text of the suggestion bar, in characters.
	 */
	public const SUGGESTION_TEXT_LIMIT = 200;

	/**
	 * The suggestion bar's settings by default: off.
	 */
	public const SUGGESTION_DEFAULTS = array(
		'enabled'           => false,
		'position'          => 'bottom',
		'home_when_missing' => false,
		'texts'             => array(),
	);

	/**
	 * Setup checklist answers a person gave: "I will translate by hand"
	 * (step 2) and "Place it myself" (step 3). Both off by default.
	 */
	public const SETUP_FLAGS = array( 'translate_by_hand', 'switcher_placed' );

	/**
	 * The setup answers by default: none given.
	 */
	public const SETUP_DEFAULTS = array(
		'translate_by_hand' => false,
		'switcher_placed'   => false,
	);

	/**
	 * Rights a role can have: translate, and manage languages and settings.
	 */
	public const ROLE_RIGHTS = array( 'translate', 'manage' );

	/**
	 * How long Activity keeps an entry (`keep_activity`). The daily cleanup
	 * deletes older entries; `forever` keeps them all.
	 */
	public const KEEP_ACTIVITY = array( '90_days', '1_year', '2_years', 'forever' );

	/**
	 * How long Activity keeps an entry by default.
	 */
	public const KEEP_ACTIVITY_DEFAULT = '1_year';

	/**
	 * How long a translation's previous change record is kept once a newer
	 * one replaced it (`keep_old_change_records`). The current record is
	 * always kept; `forever` keeps the previous one too.
	 */
	public const KEEP_OLD_CHANGE_RECORDS = array( '3_months', '1_year', 'forever' );

	/**
	 * How long a previous change record is kept by default.
	 */
	public const KEEP_OLD_CHANGE_RECORDS_DEFAULT = '1_year';

	/**
	 * Create settings.
	 *
	 * @param bool                          $delete_data_on_uninstall Whether uninstalling removes all SiteChorus data.
	 * @param list<string>|null             $translatable_post_types  Post types split per language; null for every public post type.
	 * @param list<string>|null             $translatable_taxonomies  Taxonomies split per language; null for every public taxonomy.
	 * @param array                         $glossary                 Terms that are always translated the same way.
	 * @param array<string,TranslationNote> $translation_notes        Form of address, instructions and the readers choices per edition ID.
	 * @param array                         $translatable_meta_keys   Custom fields (post meta keys) whose text is translated.
	 * @param bool                          $run_paid_jobs_without_confirmation Whether paid runs start without a confirmed estimate.
	 * @param array<string,SourceSettings>  $sources                  Settings per translation source ID: `monthly_cap` in the source's unit (absent for none) and `quality` for sources that offer one (absent for the default).
	 * @param array<string,EditionBases>    $bases                    Translated address bases per non-main edition ID.
	 * @param array<string,PreviousBases>   $bases_previous           Earlier translated bases per edition ID, newest first, which redirect.
	 * @param string|null                   $x_default                Edition whose version `x-default` points to, `none` to leave it out, null for the main edition.
	 * @param array                         $suggestion               The suggestion bar: `enabled`, `position`, `home_when_missing` and the `texts` a person changed per edition.
	 * @param array                         $setup                    Setup checklist answers: `translate_by_hand` and `switcher_placed`.
	 * @param array                         $copied_meta_keys         Custom fields (post meta keys) copied unchanged into new translations.
	 * @param array<string,RoleRights>|null $roles                    Who may translate and manage, by role name; null when never changed, so the defaults apply.
	 * @param array                         $ignored_meta_keys        Custom fields (post meta keys) a person chose to leave alone, so no theme's or plugin's file decides them.
	 * @param array                         $untranslated_post_types  Post types kept in their own language: their items are left untranslated in every other language.
	 * @param array                         $untranslated_taxonomies  Taxonomies kept in their own language.
	 * @param string                        $keep_activity            How long Activity keeps an entry, one of `KEEP_ACTIVITY`.
	 * @param string                        $keep_old_change_records  How long a translation's previous change record is kept, one of `KEEP_OLD_CHANGE_RECORDS`.
	 * @param bool                          $indexnow                 Whether search engines are told about new and changed pages through IndexNow.
	 * @param array                         $market_page_post_types   Post types a market language shows as market pages where it has no version of its own.
	 * @param array                         $market_page_taxonomies   Taxonomies whose term archives a market language shows where it has no version of the term.
	 * @phpstan-param list<string> $ignored_meta_keys
	 * @phpstan-param list<string> $market_page_post_types
	 * @phpstan-param list<string> $market_page_taxonomies
	 * @phpstan-param list<string> $untranslated_post_types
	 * @phpstan-param list<string> $untranslated_taxonomies
	 * @phpstan-param list<GlossaryEntry> $glossary
	 * @phpstan-param list<string> $copied_meta_keys
	 * @phpstan-param Suggestion $suggestion
	 * @phpstan-param Setup $setup
	 * @phpstan-param list<string> $translatable_meta_keys
	 */
	public function __construct(
		public readonly bool $delete_data_on_uninstall = false,
		public readonly ?array $translatable_post_types = null,
		public readonly ?array $translatable_taxonomies = null,
		public readonly array $glossary = array(),
		public readonly array $translation_notes = array(),
		public readonly array $translatable_meta_keys = array(),
		public readonly bool $run_paid_jobs_without_confirmation = false,
		public readonly array $sources = array(),
		public readonly array $bases = array(),
		public readonly array $bases_previous = array(),
		public readonly ?string $x_default = null,
		public readonly array $suggestion = self::SUGGESTION_DEFAULTS,
		public readonly array $setup = self::SETUP_DEFAULTS,
		public readonly array $copied_meta_keys = array(),
		public readonly ?array $roles = null,
		public readonly array $ignored_meta_keys = array(),
		public readonly array $untranslated_post_types = array(),
		public readonly array $untranslated_taxonomies = array(),
		public readonly string $keep_activity = self::KEEP_ACTIVITY_DEFAULT,
		public readonly string $keep_old_change_records = self::KEEP_OLD_CHANGE_RECORDS_DEFAULT,
		public readonly bool $indexnow = false,
		public readonly array $market_page_post_types = array(),
		public readonly array $market_page_taxonomies = array()
	) {
	}

	/**
	 * Settings with every value at its default.
	 *
	 * @return self
	 */
	public static function defaults(): self {
		return new self();
	}

	/**
	 * Build settings from stored data. Missing or invalid values fall back to their defaults.
	 *
	 * @param array<mixed> $data Stored settings.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$defaults = self::defaults();

		return new self(
			is_bool( $data['delete_data_on_uninstall'] ?? null )
				? $data['delete_data_on_uninstall']
				: $defaults->delete_data_on_uninstall,
			self::type_list( $data['translatable_post_types'] ?? null ),
			self::type_list( $data['translatable_taxonomies'] ?? null ),
			self::stored_glossary( $data['glossary'] ?? null ),
			self::stored_notes( $data['translation_notes'] ?? null ),
			self::stored_meta_keys( $data['translatable_meta_keys'] ?? null ),
			true === ( $data['run_paid_jobs_without_confirmation'] ?? null ),
			self::stored_sources( $data['sources'] ?? null ),
			self::stored_bases( $data['bases'] ?? null ),
			self::stored_previous_bases( $data['bases_previous'] ?? null ),
			self::stored_x_default( $data['x_default'] ?? null ),
			self::stored_suggestion( $data['suggestion'] ?? null ),
			self::stored_setup( $data['setup'] ?? null ),
			self::stored_meta_keys( $data['copied_meta_keys'] ?? null ),
			self::stored_roles( $data['roles'] ?? null ),
			self::stored_meta_keys( $data['ignored_meta_keys'] ?? null ),
			self::type_list( $data['untranslated_post_types'] ?? null ) ?? array(),
			self::type_list( $data['untranslated_taxonomies'] ?? null ) ?? array(),
			self::one_of( $data['keep_activity'] ?? null, self::KEEP_ACTIVITY, self::KEEP_ACTIVITY_DEFAULT ),
			self::one_of( $data['keep_old_change_records'] ?? null, self::KEEP_OLD_CHANGE_RECORDS, self::KEEP_OLD_CHANGE_RECORDS_DEFAULT ),
			true === ( $data['indexnow'] ?? null ),
			self::type_list( $data['market_page_post_types'] ?? null ) ?? array(),
			self::type_list( $data['market_page_taxonomies'] ?? null ) ?? array()
		);
	}

	/**
	 * Whether a value is a valid post type or taxonomy name.
	 *
	 * @param mixed $name Name.
	 * @return bool
	 */
	public static function is_type_name( mixed $name ): bool {
		return is_string( $name ) && 1 === preg_match( '/^[a-z0-9_-]{1,32}$/', $name );
	}

	/**
	 * Settings as plain data.
	 *
	 * @return array{delete_data_on_uninstall:bool,translatable_post_types:list<string>|null,translatable_taxonomies:list<string>|null,glossary:list<GlossaryEntry>,translation_notes:array<string,TranslationNote>,translatable_meta_keys:list<string>,run_paid_jobs_without_confirmation:bool,sources:array<string,SourceSettings>,bases:array<string,EditionBases>,bases_previous:array<string,PreviousBases>,x_default:string|null,suggestion:Suggestion,setup:Setup,copied_meta_keys:list<string>,roles:array<string,RoleRights>|null,ignored_meta_keys:list<string>,untranslated_post_types:list<string>,untranslated_taxonomies:list<string>,keep_activity:string,keep_old_change_records:string,indexnow:bool,market_page_post_types:list<string>,market_page_taxonomies:list<string>}
	 */
	public function to_array(): array {
		return array(
			'delete_data_on_uninstall'           => $this->delete_data_on_uninstall,
			'translatable_post_types'            => $this->translatable_post_types,
			'translatable_taxonomies'            => $this->translatable_taxonomies,
			'glossary'                           => $this->glossary,
			'translation_notes'                  => $this->translation_notes,
			'translatable_meta_keys'             => $this->translatable_meta_keys,
			'run_paid_jobs_without_confirmation' => $this->run_paid_jobs_without_confirmation,
			'sources'                            => $this->sources,
			'bases'                              => $this->bases,
			'bases_previous'                     => $this->bases_previous,
			'x_default'                          => $this->x_default,
			'suggestion'                         => $this->suggestion,
			'setup'                              => $this->setup,
			'copied_meta_keys'                   => $this->copied_meta_keys,
			'roles'                              => $this->roles,
			'ignored_meta_keys'                  => $this->ignored_meta_keys,
			'untranslated_post_types'            => $this->untranslated_post_types,
			'untranslated_taxonomies'            => $this->untranslated_taxonomies,
			'keep_activity'                      => $this->keep_activity,
			'keep_old_change_records'            => $this->keep_old_change_records,
			'indexnow'                           => $this->indexnow,
			'market_page_post_types'             => $this->market_page_post_types,
			'market_page_taxonomies'             => $this->market_page_taxonomies,
		);
	}

	/**
	 * Copy with a different uninstall data policy.
	 *
	 * @param bool $delete Whether uninstalling removes all SiteChorus data.
	 * @return self
	 */
	public function with_delete_data_on_uninstall( bool $delete ): self {
		return $this->copy( array( 'delete_data_on_uninstall' => $delete ) );
	}

	/**
	 * Copy with different translatable post types.
	 *
	 * @param list<string>|null $post_types Post types, null for the default.
	 * @return self
	 */
	public function with_translatable_post_types( ?array $post_types ): self {
		return $this->copy( array( 'translatable_post_types' => $post_types ) );
	}

	/**
	 * Copy with different translatable taxonomies.
	 *
	 * @param list<string>|null $taxonomies Taxonomies, null for the default.
	 * @return self
	 */
	public function with_translatable_taxonomies( ?array $taxonomies ): self {
		return $this->copy( array( 'translatable_taxonomies' => $taxonomies ) );
	}

	/**
	 * Copy with different post types kept in their own language.
	 *
	 * @param array $post_types Post types.
	 * @phpstan-param list<string> $post_types
	 * @return self
	 */
	public function with_untranslated_post_types( array $post_types ): self {
		return $this->copy( array( 'untranslated_post_types' => $post_types ) );
	}

	/**
	 * Copy with different post types shown as market pages.
	 *
	 * @param array $post_types Post types.
	 * @phpstan-param list<string> $post_types
	 * @return self
	 */
	public function with_market_page_post_types( array $post_types ): self {
		return $this->copy( array( 'market_page_post_types' => $post_types ) );
	}

	/**
	 * Copy with different taxonomies whose term archives are market pages.
	 *
	 * @param array $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @return self
	 */
	public function with_market_page_taxonomies( array $taxonomies ): self {
		return $this->copy( array( 'market_page_taxonomies' => $taxonomies ) );
	}

	/**
	 * Copy with different taxonomies kept in their own language.
	 *
	 * @param array $taxonomies Taxonomies.
	 * @phpstan-param list<string> $taxonomies
	 * @return self
	 */
	public function with_untranslated_taxonomies( array $taxonomies ): self {
		return $this->copy( array( 'untranslated_taxonomies' => $taxonomies ) );
	}

	/**
	 * Copy with a different glossary.
	 *
	 * @param array $glossary Glossary entries.
	 * @phpstan-param list<GlossaryEntry> $glossary
	 * @return self
	 */
	public function with_glossary( array $glossary ): self {
		return $this->copy( array( 'glossary' => $glossary ) );
	}

	/**
	 * Copy with different translation notes.
	 *
	 * @param array<string,TranslationNote> $notes Notes per edition ID.
	 * @return self
	 */
	public function with_translation_notes( array $notes ): self {
		return $this->copy( array( 'translation_notes' => $notes ) );
	}

	/**
	 * Copy with different translatable custom fields.
	 *
	 * @param array $meta_keys Post meta keys.
	 * @phpstan-param list<string> $meta_keys
	 * @return self
	 */
	public function with_translatable_meta_keys( array $meta_keys ): self {
		return $this->copy( array( 'translatable_meta_keys' => $meta_keys ) );
	}

	/**
	 * Copy with different custom fields copied into new translations.
	 *
	 * @param array $meta_keys Post meta keys.
	 * @phpstan-param list<string> $meta_keys
	 * @return self
	 */
	public function with_copied_meta_keys( array $meta_keys ): self {
		return $this->copy( array( 'copied_meta_keys' => $meta_keys ) );
	}

	/**
	 * Copy with different custom fields a person chose to leave alone.
	 *
	 * @param array $meta_keys Post meta keys.
	 * @phpstan-param list<string> $meta_keys
	 * @return self
	 */
	public function with_ignored_meta_keys( array $meta_keys ): self {
		return $this->copy( array( 'ignored_meta_keys' => $meta_keys ) );
	}

	/**
	 * Copy with who may translate and manage, by role name.
	 *
	 * @param array<string,RoleRights> $roles Rights by role name.
	 * @return self
	 */
	public function with_roles( array $roles ): self {
		return $this->copy( array( 'roles' => self::stored_roles( $roles ) ) );
	}

	/**
	 * Copy with paid runs starting with or without a confirmed estimate.
	 *
	 * @param bool $allowed Whether paid runs start without confirmation.
	 * @return self
	 */
	public function with_run_paid_jobs_without_confirmation( bool $allowed ): self {
		return $this->copy( array( 'run_paid_jobs_without_confirmation' => $allowed ) );
	}

	/**
	 * Copy with a different time Activity keeps an entry.
	 *
	 * @param string $keep One of `KEEP_ACTIVITY`.
	 * @return self
	 */
	public function with_keep_activity( string $keep ): self {
		return $this->copy( array( 'keep_activity' => self::one_of( $keep, self::KEEP_ACTIVITY, self::KEEP_ACTIVITY_DEFAULT ) ) );
	}

	/**
	 * Copy with a different time a previous change record is kept.
	 *
	 * @param string $keep One of `KEEP_OLD_CHANGE_RECORDS`.
	 * @return self
	 */
	public function with_keep_old_change_records( string $keep ): self {
		return $this->copy( array( 'keep_old_change_records' => self::one_of( $keep, self::KEEP_OLD_CHANGE_RECORDS, self::KEEP_OLD_CHANGE_RECORDS_DEFAULT ) ) );
	}

	/**
	 * Copy with a source's monthly cap.
	 *
	 * @param string   $source Source ID.
	 * @param int|null $cap    Cap in the source's unit, null for none.
	 * @return self
	 */
	public function with_monthly_cap( string $source, ?int $cap ): self {
		return $this->with_source_setting( $source, 'monthly_cap', $cap );
	}

	/**
	 * Copy with a source's quality, for sources that offer more than one.
	 *
	 * @param string      $source  Source ID.
	 * @param string|null $quality Quality, such as `economy`; null for the source's default.
	 * @return self
	 */
	public function with_quality( string $source, ?string $quality ): self {
		return $this->with_source_setting( $source, 'quality', $quality );
	}

	/**
	 * Copy with automatic updates of a source turned on by a person at a
	 * time, or off (null).
	 *
	 * @param string          $source Source ID.
	 * @param AutoUpdate|null $auto   `{ on: true, by: <user ID>, since: <ISO 8601> }`, null for off.
	 * @return self
	 */
	public function with_auto_update( string $source, ?array $auto ): self {
		return $this->with_source_setting( $source, 'auto_update', $auto );
	}

	/**
	 * Copy with one setting of a source; an entry without settings is dropped.
	 *
	 * @param string                       $source Source ID.
	 * @param string                       $field  `monthly_cap`, `quality` or `auto_update`.
	 * @param int|string|array<mixed>|null $value  Value, null to remove it.
	 * @return self
	 */
	private function with_source_setting( string $source, string $field, int|string|array|null $value ): self {
		$sources = $this->sources;
		$entry   = $sources[ $source ] ?? array();

		if ( null === $value ) {
			unset( $entry[ $field ] );
		} else {
			$entry[ $field ] = $value;
		}

		if ( array() === $entry ) {
			unset( $sources[ $source ] );
		} else {
			ksort( $entry );
			$sources[ $source ] = self::stored_sources( array( $source => $entry ) )[ $source ] ?? array();
		}

		ksort( $sources );

		return $this->copy( array( 'sources' => $sources ) );
	}

	/**
	 * Copy with different translated bases and their earlier values.
	 *
	 * @param array<string,EditionBases>  $bases    Translated bases per edition ID.
	 * @param array<string,PreviousBases> $previous Earlier bases per edition ID.
	 * @return self
	 */
	public function with_bases( array $bases, array $previous ): self {
		return $this->copy(
			array(
				'bases'          => self::stored_bases( $bases ),
				'bases_previous' => self::stored_previous_bases( $previous ),
			)
		);
	}

	/**
	 * Copy with a different edition for `x-default`.
	 *
	 * @param string|null $x_default Edition ID, `none`, or null for the main edition.
	 * @return self
	 */
	public function with_x_default( ?string $x_default ): self {
		return $this->copy( array( 'x_default' => $x_default ) );
	}

	/**
	 * Copy with search engines told about changes through IndexNow, or not.
	 *
	 * @param bool $on Whether SiteChorus tells search engines about new and changed pages.
	 * @return self
	 */
	public function with_indexnow( bool $on ): self {
		return $this->copy( array( 'indexnow' => $on ) );
	}

	/**
	 * Translated bases of an edition; empty when it uses the main edition's.
	 *
	 * @param string $edition Edition ID.
	 * @return EditionBases
	 */
	public function bases_of( string $edition ): array {
		return $this->bases[ $edition ] ?? array();
	}

	/**
	 * Earlier translated bases of an edition.
	 *
	 * @param string $edition Edition ID.
	 * @return PreviousBases
	 */
	public function previous_bases_of( string $edition ): array {
		return $this->bases_previous[ $edition ] ?? array();
	}

	/**
	 * A source's monthly cap, null for none.
	 *
	 * @param string $source Source ID.
	 * @return int|null
	 */
	public function monthly_cap( string $source ): ?int {
		return $this->sources[ $source ]['monthly_cap'] ?? null;
	}

	/**
	 * A source's chosen quality, null for its default.
	 *
	 * @param string $source Source ID.
	 * @return string|null
	 */
	public function quality( string $source ): ?string {
		return $this->sources[ $source ]['quality'] ?? null;
	}

	/**
	 * Automatic updates of a source: who turned them on and when, null
	 * when they are off.
	 *
	 * @param string $source Source ID.
	 * @return AutoUpdate|null
	 */
	public function auto_update( string $source ): ?array {
		return $this->sources[ $source ]['auto_update'] ?? null;
	}

	/**
	 * The sources with automatic updates on.
	 *
	 * @return list<string>
	 */
	public function auto_update_sources(): array {
		$ids = array();

		foreach ( $this->sources as $id => $entry ) {
			if ( isset( $entry['auto_update'] ) ) {
				$ids[] = (string) $id;
			}
		}

		return $ids;
	}

	/**
	 * The translation note of an edition, with defaults when none is set.
	 * `readers` is absent while the language's default applies, which its
	 * market details and its language tag decide
	 * (`Sources\TranslationNotes::default_readers()`).
	 *
	 * @param string $edition Edition ID.
	 * @return TranslationNote
	 */
	public function translation_note( string $edition ): array {
		return $this->translation_notes[ $edition ] ?? self::default_note();
	}

	/**
	 * A translation note with every value at its default.
	 *
	 * @return TranslationNote
	 */
	public static function default_note(): array {
		return array(
			'form_of_address' => 'default',
			'instructions'    => '',
			'measurements'    => self::MEASUREMENTS[0],
			'local_facts'     => self::LOCAL_FACTS[0],
		);
	}

	/**
	 * A copy with some values changed.
	 *
	 * @param array<string,mixed> $changes Values by field.
	 * @return self
	 */
	private function copy( array $changes ): self {
		$values = array_merge( $this->to_array(), $changes );

		return new self(
			$values['delete_data_on_uninstall'],
			$values['translatable_post_types'],
			$values['translatable_taxonomies'],
			$values['glossary'],
			$values['translation_notes'],
			$values['translatable_meta_keys'],
			$values['run_paid_jobs_without_confirmation'],
			$values['sources'],
			$values['bases'],
			$values['bases_previous'],
			$values['x_default'],
			$values['suggestion'],
			$values['setup'],
			$values['copied_meta_keys'],
			$values['roles'],
			$values['ignored_meta_keys'],
			$values['untranslated_post_types'],
			$values['untranslated_taxonomies'],
			$values['keep_activity'],
			$values['keep_old_change_records'],
			$values['indexnow'],
			$values['market_page_post_types'],
			$values['market_page_taxonomies']
		);
	}

	/**
	 * A stored choice, or the default when it is not one of the choices.
	 *
	 * @param mixed    $value    Stored value.
	 * @param string[] $choices  Allowed values.
	 * @phpstan-param list<string> $choices
	 * @param string   $fallback Default.
	 * @return string
	 */
	private static function one_of( mixed $value, array $choices, string $fallback ): string {
		return is_string( $value ) && in_array( $value, $choices, true ) ? $value : $fallback;
	}

	/**
	 * A stored list of type names, or null for the default.
	 *
	 * @param mixed $value Stored value.
	 * @return list<string>|null
	 */
	private static function type_list( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		return array_values( array_unique( array_filter( $value, array( self::class, 'is_type_name' ) ) ) );
	}

	/**
	 * Copy with other suggestion bar settings.
	 *
	 * @param array $suggestion The suggestion bar's settings.
	 * @phpstan-param Suggestion $suggestion
	 * @return self
	 */
	public function with_suggestion( array $suggestion ): self {
		return $this->copy( array( 'suggestion' => $suggestion ) );
	}

	/**
	 * Copy with other setup checklist answers.
	 *
	 * @param array $setup `translate_by_hand` and `switcher_placed`.
	 * @phpstan-param Setup $setup
	 * @return self
	 */
	public function with_setup( array $setup ): self {
		return $this->copy( array( 'setup' => $setup ) );
	}

	/**
	 * Stored setup answers; anything but `true` reads as not given.
	 *
	 * @param mixed $value Stored value.
	 * @return array
	 * @phpstan-return Setup
	 */
	public static function stored_setup( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();

		return array(
			'translate_by_hand' => true === ( $value['translate_by_hand'] ?? null ),
			'switcher_placed'   => true === ( $value['switcher_placed'] ?? null ),
		);
	}

	/**
	 * The suggestion bar texts a person changed for an edition.
	 *
	 * @param string $edition Edition ID.
	 * @return array<string,string>
	 */
	public function suggestion_texts( string $edition ): array {
		return $this->suggestion['texts'][ $edition ] ?? array();
	}

	/**
	 * Stored suggestion bar settings; invalid values read as the defaults.
	 *
	 * @param mixed $value Stored value.
	 * @return array
	 * @phpstan-return Suggestion
	 */
	public static function stored_suggestion( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		$texts = array();

		foreach ( is_array( $value['texts'] ?? null ) ? $value['texts'] : array() as $edition => $entry ) {
			if ( ! is_string( $edition ) || ! is_array( $entry ) ) {
				continue;
			}

			foreach ( self::SUGGESTION_TEXTS as $key ) {
				if ( is_string( $entry[ $key ] ?? null ) && '' !== $entry[ $key ] ) {
					$texts[ $edition ][ $key ] = $entry[ $key ];
				}
			}
		}

		return array(
			'enabled'           => true === ( $value['enabled'] ?? null ),
			'position'          => in_array( $value['position'] ?? null, self::SUGGESTION_POSITIONS, true ) ? (string) $value['position'] : 'bottom',
			'home_when_missing' => true === ( $value['home_when_missing'] ?? null ),
			'texts'             => $texts,
		);
	}

	/**
	 * A stored `x_default`: an edition ID or `none`; anything else reads as
	 * the main edition.
	 *
	 * @param mixed $value Stored value.
	 * @return string|null
	 */
	private static function stored_x_default( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value ) ? $value : null;
	}

	/**
	 * Stored glossary entries; malformed entries are left out.
	 *
	 * @param mixed $value Stored value.
	 * @return list<GlossaryEntry>
	 */
	private static function stored_glossary( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$entries = array();

		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['term'] ?? null ) || '' === $entry['term'] ) {
				continue;
			}

			$translations = array();

			foreach ( is_array( $entry['translations'] ?? null ) ? $entry['translations'] : array() as $edition => $text ) {
				if ( is_string( $edition ) && is_string( $text ) && '' !== $text ) {
					$translations[ $edition ] = $text;
				}
			}

			$entries[] = array(
				'term'         => $entry['term'],
				'translations' => $translations,
				'note'         => is_string( $entry['note'] ?? null ) ? $entry['note'] : '',
			);
		}

		return array_slice( $entries, 0, self::GLOSSARY_LIMIT );
	}

	/**
	 * Stored translation notes: valid values are kept, malformed ones fall
	 * back to the defaults, and a `readers` that is no valid place or
	 * `everywhere` is dropped, so the language's default applies.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string,TranslationNote>
	 */
	private static function stored_notes( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$notes = array();

		foreach ( $value as $edition => $note ) {
			if ( ! is_string( $edition ) || ! is_array( $note ) ) {
				continue;
			}

			$form         = $note['form_of_address'] ?? 'default';
			$measurements = $note['measurements'] ?? null;
			$local_facts  = $note['local_facts'] ?? null;
			$entry        = array(
				'form_of_address' => in_array( $form, self::FORMS_OF_ADDRESS, true ) ? $form : 'default',
				'instructions'    => is_string( $note['instructions'] ?? null ) ? $note['instructions'] : '',
			);
			$readers      = self::stored_readers( $note['readers'] ?? null );

			if ( null !== $readers ) {
				$entry['readers'] = $readers;
			}

			$entry['measurements'] = in_array( $measurements, self::MEASUREMENTS, true ) ? (string) $measurements : self::MEASUREMENTS[0];
			$entry['local_facts']  = in_array( $local_facts, self::LOCAL_FACTS, true ) ? (string) $local_facts : self::LOCAL_FACTS[0];

			$notes[ $edition ] = $entry;
		}//end foreach

		return $notes;
	}

	/**
	 * A stored `readers`: `everywhere` or a place of 1 to 60 characters;
	 * null for anything else, which means the language's default.
	 *
	 * @param mixed $value Stored value.
	 * @return string|null
	 */
	private static function stored_readers( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );

		return '' === $value || mb_strlen( $value ) > self::READERS_PLACE_LIMIT ? null : $value;
	}

	/**
	 * Stored source settings; malformed entries are left out.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string,SourceSettings>
	 */
	private static function stored_sources( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$sources = array();

		foreach ( $value as $id => $settings ) {
			$cap     = is_array( $settings ) ? ( $settings['monthly_cap'] ?? null ) : null;
			$quality = is_array( $settings ) ? ( $settings['quality'] ?? null ) : null;
			$auto    = is_array( $settings ) ? ( $settings['auto_update'] ?? null ) : null;
			$entry   = array();

			if ( is_int( $cap ) && $cap >= 0 ) {
				$entry['monthly_cap'] = $cap;
			}

			if ( is_string( $quality ) && in_array( $quality, self::SOURCE_QUALITIES, true ) ) {
				$entry['quality'] = $quality;
			}

			if ( is_array( $auto ) && true === ( $auto['on'] ?? null ) && is_int( $auto['by'] ?? null ) && $auto['by'] > 0 && is_string( $auto['since'] ?? null ) && '' !== $auto['since'] ) {
				$entry['auto_update'] = array(
					'on'    => true,
					'by'    => $auto['by'],
					'since' => $auto['since'],
				);
			}

			if ( is_string( $id ) && array() !== $entry ) {
				$sources[ $id ] = $entry;
			}
		}//end foreach

		return $sources;
	}

	/**
	 * Stored translated bases: slug paths by edition, without empty values.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string,EditionBases>
	 */
	private static function stored_bases( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$bases = array();

		foreach ( $value as $edition => $entry ) {
			if ( ! is_string( $edition ) || ! is_array( $entry ) ) {
				continue;
			}

			$clean = array();

			foreach ( self::TYPE_BASES as $group ) {
				$map = array();

				foreach ( is_array( $entry[ $group ] ?? null ) ? $entry[ $group ] : array() as $name => $base ) {
					if ( self::is_type_name( $name ) && is_string( $base ) && '' !== $base ) {
						$map[ $name ] = $base;
					}
				}

				if ( array() !== $map ) {
					ksort( $map );
					$clean[ $group ] = $map;
				}
			}

			foreach ( self::SINGLE_BASES as $key ) {
				if ( is_string( $entry[ $key ] ?? null ) && '' !== $entry[ $key ] ) {
					$clean[ $key ] = $entry[ $key ];
				}
			}

			if ( array() !== $clean ) {
				$bases[ $edition ] = $clean;
			}
		}//end foreach

		ksort( $bases );

		return $bases;
	}

	/**
	 * Stored earlier bases: lists of slug paths by edition, newest first.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string,PreviousBases>
	 */
	private static function stored_previous_bases( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = static fn ( mixed $values ): array => is_array( $values )
			? array_slice( array_values( array_unique( array_filter( $values, static fn ( mixed $base ): bool => is_string( $base ) && '' !== $base ) ) ), 0, self::PREVIOUS_BASES_LIMIT )
			: array();

		$previous = array();

		foreach ( $value as $edition => $entry ) {
			if ( ! is_string( $edition ) || ! is_array( $entry ) ) {
				continue;
			}

			$clean = array();

			foreach ( self::TYPE_BASES as $group ) {
				$map = array();

				foreach ( is_array( $entry[ $group ] ?? null ) ? $entry[ $group ] : array() as $name => $values ) {
					$values = $list( $values );

					if ( self::is_type_name( $name ) && array() !== $values ) {
						$map[ $name ] = $values;
					}
				}

				if ( array() !== $map ) {
					ksort( $map );
					$clean[ $group ] = $map;
				}
			}

			foreach ( self::SINGLE_BASES as $key ) {
				$values = $list( $entry[ $key ] ?? null );

				if ( array() !== $values ) {
					$clean[ $key ] = $values;
				}
			}

			if ( array() !== $clean ) {
				$previous[ $edition ] = $clean;
			}
		}//end foreach

		ksort( $previous );

		return $previous;
	}

	/**
	 * Stored rights by role name; null when none were ever stored.
	 *
	 * @param mixed $value Stored value.
	 * @return array<string,RoleRights>|null
	 */
	private static function stored_roles( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$roles = array();

		foreach ( $value as $role => $rights ) {
			if ( is_string( $role ) && '' !== $role && is_array( $rights ) ) {
				$roles[ $role ] = array(
					'translate' => true === ( $rights['translate'] ?? null ),
					'manage'    => true === ( $rights['manage'] ?? null ),
				);
			}
		}

		return $roles;
	}

	/**
	 * Stored custom field keys.
	 *
	 * @param mixed $value Stored value.
	 * @return list<string>
	 */
	private static function stored_meta_keys( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( $value, static fn ( mixed $key ): bool => is_string( $key ) && '' !== $key ) ) );
	}
}
