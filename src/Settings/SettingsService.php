<?php
/**
 * Reads and changes settings for people and tools.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Settings;

use SiteChorus\Admin\Labels;
use SiteChorus\Compat\Wpml\FileRules;
use SiteChorus\Content\Backfill;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\OwnCounts;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\TranslateAgainOffers;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\Bases;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Seo\IndexNowSenders;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;

/**
 * The settings service. When a post type or taxonomy becomes translatable,
 * its existing content is assigned to the main edition in the background.
 */
final class SettingsService {

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $store;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Create the service.
	 *
	 * @param SettingsStore|null   $store    Settings storage.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 * @param EditionRegistry|null $editions Editions.
	 */
	public function __construct( ?SettingsStore $store = null, ?Policy $policy = null, ?ActivityLog $activity = null, ?EditionRegistry $editions = null ) {
		$this->store    = $store ?? new SettingsStore();
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
		$this->editions = $editions ?? new EditionRegistry();
	}

	/**
	 * Current settings, with the post types and taxonomies translated now.
	 *
	 * @param Actor $actor Actor.
	 * @return array<string,mixed>
	 */
	public function get( Actor $actor ): array {
		$this->policy->require_read_settings( $actor );

		return $this->data( $this->store->get(), $actor );
	}

	/**
	 * Change settings.
	 *
	 * @param Actor               $actor   Actor.
	 * @param array<string,mixed> $changes `delete_data_on_uninstall` (bool), `translatable_post_types` and `translatable_taxonomies` (lists, or null for the default, which leaves out WooCommerce's products and their taxonomies), `untranslated_post_types` and `untranslated_taxonomies` (the types kept in their own language; lists, null for none), `market_page_post_types` (the post types market languages show as market pages; translatable, public types and WooCommerce's products only), `market_page_taxonomies` (the taxonomies whose term archives they show; translatable, public ones and those of WooCommerce's products only), `glossary`, `translation_notes`, `translatable_meta_keys`, `bases` (replaces the entry of each edition it names), `x_default` (an edition's ID, hidden or live, `none`, or null for the main edition), `indexnow` (`{ "enabled": bool }`: whether search engines are told about new and changed pages through IndexNow), `suggestion` (the suggestion bar; the fields it names change), `setup` (the setup checklist answers `translate_by_hand` and `switcher_placed`; the fields it names change), `copied_meta_keys` (custom fields copied unchanged into new translations), `ignored_meta_keys` (custom fields a person chose to leave alone), `roles` (who may translate and manage, by role name; roles it does not name keep theirs), `run_paid_jobs_without_confirmation` (bool), `keep_activity` (how long Activity keeps an entry) and `keep_old_change_records` (how long a translation's previous change record is kept). Source settings change through `SourceService`.
	 * @param bool                $dry_run Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,fields:list<string>,notes_changed:list<string>,settings:array<string,mixed>,summary:list<string>}
	 */
	public function update( Actor $actor, array $changes, bool $dry_run = false ): array {
		$this->policy->require_change_settings( $actor );

		$before   = $this->store->get();
		$settings = $before;
		$input    = new TranslationSettingsInput( $this->editions->all() );
		$bases    = null;
		$problems = array();
		$roles    = null;

		foreach ( $changes as $field => $value ) {
			if ( 'delete_data_on_uninstall' === $field && is_bool( $value ) ) {
				$settings = $settings->with_delete_data_on_uninstall( $value );
			} elseif ( 'translatable_post_types' === $field ) {
				$settings = $settings->with_translatable_post_types( $this->type_list( $field, $value, TranslatableTypes::EXCLUDED_POST_TYPES ) );
			} elseif ( 'translatable_taxonomies' === $field ) {
				$settings = $settings->with_translatable_taxonomies( $this->type_list( $field, $value, TranslatableTypes::EXCLUDED_TAXONOMIES ) );
			} elseif ( 'untranslated_post_types' === $field ) {
				$settings = $settings->with_untranslated_post_types( $this->type_list( $field, $value, TranslatableTypes::EXCLUDED_POST_TYPES ) ?? array() );
			} elseif ( 'untranslated_taxonomies' === $field ) {
				$settings = $settings->with_untranslated_taxonomies( $this->type_list( $field, $value, TranslatableTypes::EXCLUDED_TAXONOMIES ) ?? array() );
			} elseif ( 'market_page_post_types' === $field ) {
				$settings = $settings->with_market_page_post_types( $this->type_list( $field, $value, array() ) ?? array() );
			} elseif ( 'market_page_taxonomies' === $field ) {
				$settings = $settings->with_market_page_taxonomies( $this->type_list( $field, $value, array() ) ?? array() );
			} elseif ( 'glossary' === $field ) {
				$settings = $settings->with_glossary( $input->glossary( $value ) );
			} elseif ( 'translation_notes' === $field ) {
				$settings = $settings->with_translation_notes( $input->translation_notes( $value ) );
			} elseif ( 'translatable_meta_keys' === $field ) {
				$settings = $settings->with_translatable_meta_keys( $input->meta_keys( $value ) );
			} elseif ( 'copied_meta_keys' === $field ) {
				$settings = $settings->with_copied_meta_keys( $input->meta_keys( $value, 'copied_meta_keys' ) );
			} elseif ( 'ignored_meta_keys' === $field ) {
				$settings = $settings->with_ignored_meta_keys( $input->meta_keys( $value, 'ignored_meta_keys' ) );
			} elseif ( 'roles' === $field ) {
				$roles = $this->roles( $settings->roles, $value );

				if ( isset( $roles['problems'] ) ) {
					$problems = array_merge( $problems, $roles['problems'] );
				} elseif ( Capabilities::rights( $settings->roles ) !== $roles['value'] ) {
					$settings = $settings->with_roles( $roles['value'] );
				}
			} elseif ( 'bases' === $field ) {
				$bases    = $this->bases_input( $settings );
				$settings = $settings->with_bases( ...$bases->apply( $value, $settings->bases, $settings->bases_previous ) );
			} elseif ( 'x_default' === $field ) {
				$x_default = $this->x_default( $value );

				if ( null === $x_default ) {
					$settings = $settings->with_x_default( null );
				} elseif ( is_string( $x_default ) ) {
					$settings = $settings->with_x_default( $x_default );
				} else {
					$problems[] = $x_default;
				}
			} elseif ( 'suggestion' === $field ) {
				$suggestion = $this->suggestion( $settings->suggestion, $value );

				if ( isset( $suggestion['problems'] ) ) {
					$problems = array_merge( $problems, $suggestion['problems'] );
				} else {
					$settings = $settings->with_suggestion( $suggestion['value'] );
				}
			} elseif ( 'setup' === $field ) {
				$setup = $this->setup( $settings->setup, $value );

				if ( isset( $setup['problems'] ) ) {
					$problems = array_merge( $problems, $setup['problems'] );
				} else {
					$settings = $settings->with_setup( $setup['value'] );
				}
			} elseif ( 'run_paid_jobs_without_confirmation' === $field && is_bool( $value ) ) {
				$settings = $settings->with_run_paid_jobs_without_confirmation( $value );
			} elseif ( 'keep_activity' === $field || 'keep_old_change_records' === $field ) {
				$keep = $this->keep( $field, $value );

				if ( is_array( $keep ) ) {
					$problems[] = $keep;
				} elseif ( 'keep_activity' === $field ) {
					$settings = $settings->with_keep_activity( $keep );
				} else {
					$settings = $settings->with_keep_old_change_records( $keep );
				}
			} elseif ( 'indexnow' === $field ) {
				$indexnow = $this->indexnow( $value );

				if ( is_bool( $indexnow ) ) {
					$settings = $settings->with_indexnow( $indexnow );
				} else {
					$problems[] = $indexnow;
				}
			} elseif ( 'sources' === $field ) {
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_setting',
					__( 'Change the settings of a translation source through its own address, PATCH /sources/{id}.', 'sitechorus' ),
					array( 'field' => $field )
				);
				throw $refusal;
			} elseif ( 'delete_data_on_uninstall' === $field || 'run_paid_jobs_without_confirmation' === $field ) {
				$refusal = $this->invalid( $field );
				throw $refusal;
			} else {
				$refusal = ServiceError::invalid(
					'sitechorus_unknown_field',
					/* translators: %s: Field name. */
					sprintf( __( 'The settings have no field called "%s".', 'sitechorus' ), (string) $field ),
					array( 'field' => $field )
				);
				throw $refusal;
			}//end if
		}//end foreach

		if ( array_key_exists( 'market_page_post_types', $changes ) || array_key_exists( 'translatable_post_types', $changes ) ) {
			$settings = $this->market_page_types( $settings, array_key_exists( 'market_page_post_types', $changes ) );
		}

		if ( array_key_exists( 'market_page_taxonomies', $changes ) || array_key_exists( 'translatable_taxonomies', $changes ) ) {
			$settings = $this->market_page_taxonomies( $settings, array_key_exists( 'market_page_taxonomies', $changes ) );
		}

		$meta_fields = array( 'translatable_meta_keys', 'copied_meta_keys', 'ignored_meta_keys' );
		$meta_named  = array_values( array_intersect( $meta_fields, array_map( 'strval', array_keys( $changes ) ) ) );

		if ( array() !== $meta_named ) {
			$input->check_meta_overlap(
				array(
					'translatable_meta_keys' => $settings->translatable_meta_keys,
					'copied_meta_keys'       => $settings->copied_meta_keys,
					'ignored_meta_keys'      => $settings->ignored_meta_keys,
				),
				$meta_named
			);
		}

		$problems = array_merge( $input->problems(), null === $bases ? array() : $bases->problems(), $problems );

		if ( array() !== $problems ) {
			$refusal = ServiceError::validation( $problems );
			throw $refusal;
		}

		if ( null !== $settings->roles && $settings->roles !== $before->roles ) {
			$this->check_someone_manages( Capabilities::rights( $before->roles ), $settings->roles );
		}

		$old = $before->to_array();
		$new = $settings->to_array();
		// Earlier bases follow the bases; only the fields a caller sets are reported.
		$fields = array_values( array_filter( array_keys( $new ), static fn ( string $field ): bool => 'bases_previous' !== $field && $old[ $field ] !== $new[ $field ] ) );
		$offers = new TranslateAgainOffers( $this->policy, $this->activity, $this->editions );
		// The languages whose sources get other lines or glossary entries, the same on both calls.
		$instructions        = array() !== array_intersect( $fields, array( 'translation_notes', 'glossary' ) );
		$instruction_changes = $instructions ? $offers->changes( $before, $settings ) : array();
		$notes_changed       = array_keys( $instruction_changes );

		if ( ! $dry_run && array() !== $fields ) {
			$this->store->save( $settings );
			EditionTerms::attach_post_types();
			( new Backfill() )->start_for_new_types();

			// Choosing WooCommerce's products for market pages gives them a language too.
			if ( array() !== array_intersect( $fields, array( 'translatable_post_types', 'translatable_taxonomies' ) ) || ( new TranslatableTypes( null, $before ) )->keys() !== ( new TranslatableTypes( null, $settings ) )->keys() ) {
				( new OwnCounts() )->rebuild();
			}

			// A language whose sources now get other lines or glossary entries offers to translate its pages again, naming which changed.
			if ( array() !== $instruction_changes ) {
				$offers->record_changes( $actor, $instruction_changes, $offers->causes( $before, $settings, $instruction_changes ) );
			}

			$others = array_values( array_diff( $fields, array( 'roles' ) ) );

			if ( in_array( 'roles', $fields, true ) && null !== $settings->roles ) {
				Capabilities::apply( $settings->roles );
				$this->record_roles( $actor, Capabilities::rights( $before->roles ), $settings->roles );
			}

			if ( array() !== $others ) {
				$this->activity->record(
					$actor,
					'settings_changed',
					self::change_sentence( $others, $before->setup, $settings->setup ),
					null,
					'',
					'',
					array( 'fields' => $others )
				);
			}

			if ( in_array( 'indexnow', $fields, true ) ) {
				IndexNow::setting_changed( $settings->indexnow );
			}

			// The market pages of a kind just chosen go out through IndexNow when that is on.
			if ( array() !== array_diff( $settings->market_page_post_types, $before->market_page_post_types ) || array() !== array_diff( $settings->market_page_taxonomies, $before->market_page_taxonomies ) ) {
				IndexNow::market_kinds_added();
			}
		}//end if

		$summary = $this->summary( $fields, $before, $settings, array_key_exists( 'x_default', $changes ), $dry_run );

		if ( $instructions ) {
			// What the change leads to follows the sentence about the change itself.
			array_splice( $summary, 1, 0, array( $offers->change_sentence( $instruction_changes, $dry_run ) ) );
		}

		return array(
			'action'        => 'update_settings',
			'dry_run'       => $dry_run,
			'changed'       => array() !== $fields,
			'fields'        => $fields,
			'notes_changed' => $notes_changed,
			'settings'      => $this->data( $settings, $actor ),
			'summary'       => $summary,
		);
	}

	/**
	 * What a change of the settings does, in sentences: the change itself
	 * in the words Activity uses ("Changed the translation notes."; on a dry run
	 * "Would change the translation notes."), then the sentences of the fields
	 * that have their own: what a translation of WooCommerce's products does
	 * not get, when they are translated from now on, IndexNow turned on or
	 * off, and an x-default language that is still hidden. `update()` puts
	 * what a change of the notes or the glossary leads to right after the
	 * first sentence.
	 *
	 * @param string[] $fields    Changed fields.
	 * @phpstan-param list<string> $fields
	 * @param Settings $before    Settings before.
	 * @param Settings $after     Settings after.
	 * @param bool     $x_default Whether the change names `x_default`.
	 * @param bool     $dry_run   Whether nothing changes yet.
	 * @return list<string>
	 */
	private function summary( array $fields, Settings $before, Settings $after, bool $x_default, bool $dry_run ): array {
		if ( array() === $fields ) {
			$summary = array( $dry_run ? __( 'Nothing would change.', 'sitechorus' ) : __( 'Nothing changed.', 'sitechorus' ) );
		} else {
			$summary = array( self::change_sentence( $fields, $before->setup, $after->setup, $dry_run ) );
		}

		$notes   = TranslatableTypes::notes();
		$old     = new TranslatableTypes( null, $before );
		$new     = new TranslatableTypes( null, $after );
		$summary = array_merge(
			$summary,
			array_values( array_unique( array_intersect_key( $notes['post_types'], array_flip( array_diff( $new->listed_post_types(), $old->listed_post_types() ) ) ) ) ),
			array_values( array_unique( array_intersect_key( $notes['taxonomies'], array_flip( array_diff( $new->listed_taxonomies(), $old->listed_taxonomies() ) ) ) ) )
		);

		if ( in_array( 'indexnow', $fields, true ) ) {
			$summary[] = match ( true ) {
				$after->indexnow && $dry_run => __( 'SiteChorus would tell search engines about new and changed pages (IndexNow).', 'sitechorus' ),
				$after->indexnow             => __( 'SiteChorus now tells search engines about new and changed pages (IndexNow).', 'sitechorus' ),
				$dry_run                     => __( 'SiteChorus would no longer tell search engines about changes (IndexNow).', 'sitechorus' ),
				default                      => __( 'SiteChorus no longer tells search engines about changes (IndexNow).', 'sitechorus' ),
			};

			$limit = $after->indexnow ? IndexNow::limit_sentence( IndexNowSenders::active() ) : null;

			if ( null !== $limit ) {
				$summary[] = $limit;
			}
		}

		$hidden = $x_default && is_string( $after->x_default ) ? $this->editions->find( $after->x_default ) : null;

		if ( null !== $hidden && ! $hidden->is_live() ) {
			/* translators: %s: Language name, such as "English". */
			$summary[] = sprintf( __( '%1$s is hidden. Pages get no x-default link until %1$s goes live.', 'sitechorus' ), $hidden->name );
		}

		return $summary;
	}

	/**
	 * Settings as data, with the types translated now and what a translation
	 * of WooCommerce's products does not get, as a person may read them (the IndexNow key's address only with the right to
	 * manage).
	 *
	 * @param Settings $settings Settings.
	 * @param Actor    $reader   Who reads them.
	 * @return array<string,mixed>
	 */
	private function data( Settings $settings, Actor $reader ): array {
		$types = new TranslatableTypes( null, $settings );

		$data = $settings->to_array();

		// Maps keyed by edition or source stay JSON objects when they are empty.
		$data['translation_notes'] = (object) $data['translation_notes'];
		$data['sources']           = (object) $data['sources'];
		$data['bases']             = (object) array_map( array( self::class, 'bases_object' ), $data['bases'] );
		$data['bases_previous']    = (object) array_map( array( self::class, 'bases_object' ), $data['bases_previous'] );
		$data['bases_active']      = Bases::current()->active();
		$data['bases_main']        = self::bases_object( ( new Bases( $settings, true ) )->main_entry() );
		$data['suggestion']        = array_merge( $data['suggestion'], array( 'texts' => (object) array_map( static fn ( array $texts ): object => (object) $texts, $data['suggestion']['texts'] ) ) );
		$data['roles']             = (object) Capabilities::rights( $settings->roles );
		$data['glossary']          = array_map(
			static fn ( array $entry ): array => array_merge( $entry, array( 'translations' => (object) $entry['translations'] ) ),
			$data['glossary']
		);
		$data['indexnow']          = IndexNow::view( $settings, $reader );

		return $data + array(
			'translated_now' => array(
				'post_types' => $types->listed_post_types(),
				'taxonomies' => $types->listed_taxonomies(),
			),
			'rule_sources'   => FileRules::rule_sources( $settings ),
			'type_notes'     => array_map( static fn ( array $notes ): object => (object) $notes, TranslatableTypes::notes() ),
		);
	}

	/**
	 * New rights by role from input: the roles it names change (each right
	 * it names), every other role keeps its rights. Unknown roles and rights
	 * are problems.
	 *
	 * @param array<string,array{translate:bool,manage:bool}>|null $stored The stored setting.
	 * @param mixed                                                $value  Input.
	 * @return array{value:array<string,array{translate:bool,manage:bool}>}|array{problems:list<array{code:string,field:string,message:string}>}
	 */
	private function roles( ?array $stored, mixed $value ): array {
		$rights   = Capabilities::rights( $stored );
		$problems = array();
		$problem  = static function ( string $field, string $message ) use ( &$problems ): void {
			$problems[] = array(
				'code'    => 'sitechorus_invalid_setting',
				'field'   => $field,
				'message' => $message,
			);
		};

		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			$problem( 'roles', __( 'Send the roles as an object with translate and manage per role name.', 'sitechorus' ) );

			return array( 'problems' => $problems );
		}

		foreach ( $value as $role => $entry ) {
			$field = 'roles.' . $role;

			if ( ! isset( $rights[ (string) $role ] ) ) {
				/* translators: %s: Role name. */
				$problem( $field, sprintf( __( 'This site has no role called "%s".', 'sitechorus' ), (string) $role ) );
				continue;
			}

			if ( ! is_array( $entry ) || ( array() !== $entry && array_is_list( $entry ) ) ) {
				$problem( $field, __( 'Send the role\'s rights as an object with translate and manage.', 'sitechorus' ) );
				continue;
			}

			foreach ( $entry as $right => $granted ) {
				if ( ! in_array( $right, Settings::ROLE_RIGHTS, true ) ) {
					$problem( $field . '.' . $right, __( 'A role has the rights translate and manage.', 'sitechorus' ) );
				} elseif ( ! is_bool( $granted ) ) {
					$problem( $field . '.' . $right, __( 'Use true or false.', 'sitechorus' ) );
				} else {
					$rights[ (string) $role ][ $right ] = $granted;
				}
			}
		}//end foreach

		return array() === $problems ? array( 'value' => $rights ) : array( 'problems' => $problems );
	}

	/**
	 * Refuse a change of roles that leaves no role able to manage, so a site
	 * can never lock itself out.
	 *
	 * @param array<string,array{translate:bool,manage:bool}> $before Rights before the change.
	 * @param array<string,array{translate:bool,manage:bool}> $after  Rights after it.
	 * @throws ServiceError `sitechorus_invalid_setting` naming the role that lost manage.
	 */
	private function check_someone_manages( array $before, array $after ): void {
		foreach ( $after as $rights ) {
			if ( $rights['manage'] ) {
				return;
			}
		}

		$lost = 'administrator';

		foreach ( $before as $role => $rights ) {
			if ( $rights['manage'] && isset( $after[ $role ] ) ) {
				$lost = $role;
				break;
			}
		}

		$message = __( 'At least one role must manage languages and settings, or nobody could change them again.', 'sitechorus' );

		$refusal = new ServiceError(
			'sitechorus_invalid_setting',
			$message,
			ErrorKind::Invalid,
			array(
				'errors'    => array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'roles.' . $lost . '.manage',
						'message' => $message,
					),
				),
				'next_step' => array( 'text' => __( 'Give another role manage first.', 'sitechorus' ) ),
			)
		);
		throw $refusal;
	}

	/**
	 * Record a change of who may translate and manage, one sentence per
	 * changed right.
	 *
	 * @param Actor                                           $actor  Actor.
	 * @param array<string,array{translate:bool,manage:bool}> $before Rights before.
	 * @param array<string,array{translate:bool,manage:bool}> $after  Rights after.
	 */
	private function record_roles( Actor $actor, array $before, array $after ): void {
		$sentences = array();
		$changes   = array();

		foreach ( $after as $role => $rights ) {
			$old  = $before[ $role ] ?? array(
				'translate' => false,
				'manage'    => false,
			);
			$name = translate_user_role( (string) ( wp_roles()->role_names[ $role ] ?? $role ) );

			if ( $old === $rights ) {
				continue;
			}

			$changes[ $role ] = $rights;

			if ( $old['translate'] !== $rights['translate'] ) {
				$sentences[] = $rights['translate']
					/* translators: %s: Role name, such as "Editor". */
					? sprintf( __( '%s can now translate.', 'sitechorus' ), $name )
					/* translators: %s: Role name, such as "Editor". */
					: sprintf( __( '%s can no longer translate.', 'sitechorus' ), $name );
			}

			if ( $old['manage'] !== $rights['manage'] ) {
				$sentences[] = $rights['manage']
					/* translators: %s: Role name, such as "Editor". */
					? sprintf( __( '%s can now manage languages and settings.', 'sitechorus' ), $name )
					/* translators: %s: Role name, such as "Editor". */
					: sprintf( __( '%s can no longer manage languages and settings.', 'sitechorus' ), $name );
			}
		}//end foreach

		$this->activity->record(
			$actor,
			'roles_changed',
			trim( __( 'Changed who can translate.', 'sitechorus' ) . ' ' . implode( ' ', $sentences ) ),
			null,
			'',
			'',
			array( 'roles' => $changes )
		);
	}

	/**
	 * What a settings change did, in one sentence that starts with its verb,
	 * as an activity entry needs: "Changed the glossary and the words in
	 * addresses." The setup checklist's answers alone say what the person
	 * chose: "Chose to translate by hand."; with other settings they are
	 * one of the settings changed. On a dry run the same words say what
	 * would change: "Would change the glossary and the words in
	 * addresses.", "Would choose to translate by hand."
	 *
	 * @param string[] $fields  Changed fields.
	 * @phpstan-param list<string> $fields
	 * @param array    $before  Setup answers before.
	 * @phpstan-param array{translate_by_hand:bool,switcher_placed:bool} $before
	 * @param array    $after   Setup answers after.
	 * @phpstan-param array{translate_by_hand:bool,switcher_placed:bool} $after
	 * @param bool     $dry_run Whether nothing changes yet.
	 * @return string
	 */
	private static function change_sentence( array $fields, array $before, array $after, bool $dry_run = false ): string {
		if ( array( 'setup' ) === $fields ) {
			$by_hand = $after['translate_by_hand'] && ! $before['translate_by_hand'];
			$placed  = $after['switcher_placed'] && ! $before['switcher_placed'];

			if ( $by_hand && $placed ) {
				return $dry_run
					? __( 'Would choose to translate by hand and to place the language switcher on the site by hand.', 'sitechorus' )
					: __( 'Chose to translate by hand and to place the language switcher on the site by hand.', 'sitechorus' );
			}

			if ( $by_hand ) {
				return $dry_run ? __( 'Would choose to translate by hand.', 'sitechorus' ) : __( 'Chose to translate by hand.', 'sitechorus' );
			}

			if ( $placed ) {
				return $dry_run
					? __( 'Would choose to place the language switcher on the site by hand.', 'sitechorus' )
					: __( 'Chose to place the language switcher on the site by hand.', 'sitechorus' );
			}
		}

		$changed = $fields;

		// The Content tab saves both lists together.
		if ( array() === array_diff( array( 'translatable_post_types', 'translatable_taxonomies' ), $changed ) ) {
			$changed = array_values( array_diff( $changed, array( 'translatable_taxonomies' ) ) );
			$changed = array_map( static fn ( string $field ): string => 'translatable_post_types' === $field ? 'translatable_types' : $field, $changed );
		}

		if ( array() === array_diff( array( 'untranslated_post_types', 'untranslated_taxonomies' ), $changed ) ) {
			$changed = array_values( array_diff( $changed, array( 'untranslated_taxonomies' ) ) );
			$changed = array_map( static fn ( string $field ): string => 'untranslated_post_types' === $field ? 'untranslated_types' : $field, $changed );
		}

		$named = wp_sprintf_l( '%l', array_map( array( Labels::class, 'setting' ), $changed ) );

		return $dry_run
			/* translators: %s: The settings that would change, such as "the glossary and who can translate". */
			? sprintf( __( 'Would change %s.', 'sitechorus' ), $named )
			/* translators: %s: The settings that changed, such as "the glossary and who can translate". */
			: sprintf( __( 'Changed %s.', 'sitechorus' ), $named );
	}

	/**
	 * A new `x_default` from input: null for the main edition, an edition's
	 * ID, hidden or live, `none`, or the problem with the value. A hidden
	 * language prints no x-default link until it goes live: the links name
	 * only versions in live languages.
	 *
	 * @param mixed $value Input.
	 * @return string|array{code:string,field:string,message:string}|null
	 */
	private function x_default( mixed $value ): string|array|null {
		if ( null === $value || Settings::X_DEFAULT_NONE === $value ) {
			return $value;
		}

		$edition = is_string( $value ) ? $this->editions->find( $value ) : null;

		if ( null !== $edition ) {
			return $edition->id;
		}

		return array(
			'code'    => 'sitechorus_invalid_setting',
			'field'   => 'x_default',
			'message' => __( 'Choose one of your languages for x-default, or "none" to leave it out.', 'sitechorus' ),
		);
	}

	/**
	 * The new `indexnow` from input, `{ "enabled": bool }`, or the problem
	 * with the value.
	 *
	 * @param mixed $value Input.
	 * @return bool|array{code:string,field:string,message:string}
	 */
	private function indexnow( mixed $value ): bool|array {
		if ( is_array( $value ) && array() !== array_diff( array_map( 'strval', array_keys( $value ) ), array( 'enabled' ) ) ) {
			return array(
				'code'    => 'sitechorus_invalid_setting',
				'field'   => 'indexnow',
				'message' => __( 'Only "enabled" can be changed.', 'sitechorus' ),
			);
		}

		if ( is_array( $value ) && is_bool( $value['enabled'] ?? null ) ) {
			return $value['enabled'];
		}

		return array(
			'code'    => 'sitechorus_invalid_setting',
			'field'   => 'indexnow',
			'message' => __( 'Send "indexnow" as {"enabled": true} or {"enabled": false}.', 'sitechorus' ),
		);
	}

	/**
	 * How long something is kept, from input: one of the field's choices,
	 * or the problem that names them.
	 *
	 * @param string $field `keep_activity` or `keep_old_change_records`.
	 * @param mixed  $value Input.
	 * @return string|array{code:string,field:string,message:string}
	 */
	private function keep( string $field, mixed $value ): string|array {
		$choices = 'keep_activity' === $field ? Settings::KEEP_ACTIVITY : Settings::KEEP_OLD_CHANGE_RECORDS;

		if ( is_string( $value ) && in_array( $value, $choices, true ) ) {
			return $value;
		}

		return array(
			'code'    => 'sitechorus_invalid_setting',
			'field'   => $field,
			'message' => 'keep_activity' === $field
				/* translators: %s: The allowed values, such as "90_days, 1_year, 2_years, forever". */
				? sprintf( __( 'Choose how long activity is kept: one of %s.', 'sitechorus' ), implode( ', ', $choices ) )
				/* translators: %s: The allowed values, such as "3_months, 1_year, forever". */
				: sprintf( __( 'Choose how long old change records are kept: one of %s.', 'sitechorus' ), implode( ', ', $choices ) ),
		);
	}

	/**
	 * New setup checklist answers from input: the flags it names change,
	 * the other stays. Every problem is listed.
	 *
	 * @param array $current Current answers.
	 * @phpstan-param array{translate_by_hand:bool,switcher_placed:bool} $current
	 * @param mixed $value   Input.
	 * @return array{value:array{translate_by_hand:bool,switcher_placed:bool}}|array{problems:list<array{code:string,field:string,message:string}>}
	 */
	private function setup( array $current, mixed $value ): array {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return array(
				'problems' => array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'setup',
						'message' => __( 'The setup answers must be an object with translate_by_hand and switcher_placed.', 'sitechorus' ),
					),
				),
			);
		}

		$problems = array();

		foreach ( $value as $key => $flag ) {
			if ( ! in_array( $key, Settings::SETUP_FLAGS, true ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'setup.' . $key,
					/* translators: %s: Field name. */
					'message' => sprintf( __( 'The setup answers have no field called "%s".', 'sitechorus' ), (string) $key ),
				);
			} elseif ( ! is_bool( $flag ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'setup.' . $key,
					'message' => __( 'Use true or false.', 'sitechorus' ),
				);
			} else {
				$current[ $key ] = $flag;
			}
		}

		return array() === $problems ? array( 'value' => $current ) : array( 'problems' => $problems );
	}

	/**
	 * New suggestion bar settings from input: the fields it names change
	 * (`texts` per edition and text: a text sets it, null or an empty text
	 * removes it, `null` for an edition removes all of its texts), the
	 * others stay. Every problem is listed.
	 *
	 * @param array $current Current settings of the bar.
	 * @phpstan-param array{enabled:bool,position:string,home_when_missing:bool,texts:array<string,array<string,string>>} $current
	 * @param mixed $value   Input.
	 * @return array{value:array{enabled:bool,position:string,home_when_missing:bool,texts:array<string,array<string,string>>}}|array{problems:list<array{code:string,field:string,message:string}>}
	 */
	private function suggestion( array $current, mixed $value ): array {
		$problems = array();
		$problem  = static function ( string $field, string $message ) use ( &$problems ): void {
			$problems[] = array(
				'code'    => 'sitechorus_invalid_setting',
				'field'   => $field,
				'message' => $message,
			);
		};

		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			$problem( 'suggestion', __( 'The suggestion bar\'s settings must be an object.', 'sitechorus' ) );

			return array( 'problems' => $problems );
		}

		foreach ( $value as $key => $item ) {
			$field = 'suggestion.' . $key;

			if ( 'enabled' === $key || 'home_when_missing' === $key ) {
				if ( is_bool( $item ) ) {
					$current[ $key ] = $item;
				} else {
					$problem( $field, __( 'Use true or false.', 'sitechorus' ) );
				}
			} elseif ( 'position' === $key ) {
				if ( in_array( $item, Settings::SUGGESTION_POSITIONS, true ) ) {
					$current['position'] = $item;
				} else {
					$problem( $field, __( 'Choose "top" or "bottom" for the suggestion bar.', 'sitechorus' ) );
				}
			} elseif ( 'texts' === $key ) {
				if ( ! is_array( $item ) || ( array() !== $item && array_is_list( $item ) ) ) {
					$problem( $field, __( 'The texts must be an object with an entry per language.', 'sitechorus' ) );
					continue;
				}

				foreach ( $item as $edition => $texts ) {
					$edition_field = $field . '.' . $edition;

					if ( ! is_string( $edition ) || ! $this->editions->has( $edition ) ) {
						$problem( $edition_field, __( 'There is no language with this ID on the site.', 'sitechorus' ) );
						continue;
					}

					if ( null === $texts ) {
						unset( $current['texts'][ $edition ] );
						continue;
					}

					if ( ! is_array( $texts ) || ( array() !== $texts && array_is_list( $texts ) ) ) {
						$problem( $edition_field, __( 'The texts of a language must be an object.', 'sitechorus' ) );
						continue;
					}

					foreach ( $texts as $name => $text ) {
						$text_field = $edition_field . '.' . $name;

						if ( ! in_array( $name, Settings::SUGGESTION_TEXTS, true ) ) {
							/* translators: %s: Text names, separated by commas. */
							$problem( $text_field, sprintf( __( 'The suggestion bar has these texts: %s.', 'sitechorus' ), implode( ', ', Settings::SUGGESTION_TEXTS ) ) );
						} elseif ( null === $text || '' === $text ) {
							unset( $current['texts'][ $edition ][ $name ] );
						} elseif ( ! is_string( $text ) ) {
							$problem( $text_field, __( 'Use a text, or an empty text to go back to the default.', 'sitechorus' ) );
						} elseif ( mb_strlen( $text ) > Settings::SUGGESTION_TEXT_LIMIT ) {
							/* translators: %d: Most characters allowed. */
							$problem( $text_field, sprintf( __( 'Use at most %d characters.', 'sitechorus' ), Settings::SUGGESTION_TEXT_LIMIT ) );
						} else {
							$clean = sanitize_text_field( $text );

							if ( '' === $clean ) {
								unset( $current['texts'][ $edition ][ $name ] );
							} else {
								$current['texts'][ $edition ][ $name ] = $clean;
							}
						}
					}//end foreach

					if ( array() === ( $current['texts'][ $edition ] ?? array() ) ) {
						unset( $current['texts'][ $edition ] );
					}
				}//end foreach
			} else {
				$problem( $field, __( 'The suggestion bar has the settings enabled, position, home_when_missing and texts.', 'sitechorus' ) );
			}//end if
		}//end foreach

		if ( array() !== $problems ) {
			return array( 'problems' => $problems );
		}

		return array( 'value' => Settings::stored_suggestion( $current ) );
	}

	/**
	 * The checker for a change of the translated bases.
	 *
	 * @param Settings $settings Settings the change applies to.
	 * @return BasesInput
	 */
	private function bases_input( Settings $settings ): BasesInput {
		$editions = $this->editions->all();
		$prefixes = array();

		foreach ( $editions as $edition ) {
			if ( EditionAddress::PREFIX === $edition->address->mode && null !== $edition->address->prefix ) {
				$prefixes[] = $edition->address->prefix;
			}
		}

		$main = new Bases( $settings, true );

		return new BasesInput(
			$this->editions->main()->id,
			array_map( static fn ( Edition $edition ): string => $edition->id, $editions ),
			$prefixes,
			$main->main_bases(),
			$main->base_fronts()
		);
	}

	/**
	 * An edition's bases with their maps as JSON objects.
	 *
	 * @param array<string,mixed> $entry Bases of an edition.
	 * @return object
	 */
	private static function bases_object( array $entry ): object {
		foreach ( Settings::TYPE_BASES as $group ) {
			if ( isset( $entry[ $group ] ) ) {
				$entry[ $group ] = (object) $entry[ $group ];
			}
		}

		return (object) $entry;
	}

	/**
	 * A list of type names from input.
	 *
	 * @param string   $field    Field.
	 * @param mixed    $value    Input.
	 * @param string[] $excluded Names that are never allowed.
	 * @phpstan-param list<string> $excluded
	 * @return list<string>|null
	 * @throws ServiceError When the list is invalid.
	 */
	private function type_list( string $field, mixed $value, array $excluded ): ?array {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_array( $value ) || array() !== array_filter( $value, static fn ( mixed $name ): bool => ! Settings::is_type_name( $name ) ) ) {
			$refusal = $this->invalid( $field );
			throw $refusal;
		}

		$refused = array_values( array_intersect( $value, $excluded ) );

		if ( array() !== $refused ) {
			$refusal = ServiceError::invalid(
				'sitechorus_type_not_translatable',
				/* translators: %s: Type names, separated by commas. */
				sprintf( __( 'These types can never be translated: %s. Media files are shared by every language.', 'sitechorus' ), implode( ', ', $refused ) ),
				array(
					'field' => $field,
					'types' => $refused,
				)
			);
			throw $refusal;
		}

		return array_values( array_unique( $value ) );
	}

	/**
	 * Market pages are shown for translatable, public post types only:
	 * media files and the parts a site is built from are never pages of a
	 * market. A post type no longer translatable after a change of
	 * `translatable_post_types` simply drops out of the list. WooCommerce's
	 * products need not be named there: a market page shows the one product
	 * (`TranslatableTypes::only_for_markets()`).
	 *
	 * @param Settings $settings Settings after the change.
	 * @param bool     $named    Whether the change names `market_page_post_types`.
	 * @return Settings
	 * @throws ServiceError When a named type cannot be a market page.
	 */
	private function market_page_types( Settings $settings, bool $named ): Settings {
		$translatable = ( new TranslatableTypes( null, $settings ) )->post_types();
		$refused      = array();

		foreach ( $settings->market_page_post_types as $type ) {
			$object = get_post_type_object( $type );

			if ( in_array( $type, TranslatableTypes::EXCLUDED_POST_TYPES, true ) || in_array( $type, TranslatableTypes::SITE_BUILDING_POST_TYPES, true ) || null === $object || ! $object->public || ! in_array( $type, $translatable, true ) ) {
				$refused[] = $type;
			}
		}

		if ( array() === $refused ) {
			return $settings;
		}

		if ( ! $named ) {
			// Types that stop being translated stop being market pages too.
			return $settings->with_market_page_post_types( array_values( array_diff( $settings->market_page_post_types, $refused ) ) );
		}

		$refusal = ServiceError::invalid(
			'sitechorus_invalid_setting',
			/* translators: %s: Post type names, separated by commas. */
			sprintf( __( 'Only translated, public kinds of content can be market pages, so these cannot: %s. Media files and the parts a site is built from never can.', 'sitechorus' ), implode( ', ', $refused ) ),
			array(
				'field' => 'market_page_post_types',
				'types' => $refused,
			)
		);
		throw $refusal;
	}

	/**
	 * Term archives are market pages for translatable, public taxonomies
	 * and those of WooCommerce's products only. A taxonomy no longer translatable after a change of
	 * `translatable_taxonomies` simply drops out of the list.
	 *
	 * @param Settings $settings Settings after the change.
	 * @param bool     $named    Whether the change names `market_page_taxonomies`.
	 * @return Settings
	 * @throws ServiceError When a named taxonomy has no archives a market can show.
	 */
	private function market_page_taxonomies( Settings $settings, bool $named ): Settings {
		$accepted = array_values( array_intersect( $settings->market_page_taxonomies, MarketTerms::offered( $settings ) ) );
		$refused  = array_values( array_diff( $settings->market_page_taxonomies, $accepted ) );

		if ( array() === $refused || ! $named ) {
			// Taxonomies that stop being translated stop having market pages too.
			return array() === $refused ? $settings : $settings->with_market_page_taxonomies( $accepted );
		}

		$refusal = ServiceError::invalid(
			'sitechorus_invalid_setting',
			/* translators: %s: Taxonomy names, separated by commas. */
			sprintf( __( 'Only the archives of translated, public categories, tags and other terms can be market pages, so these cannot: %s.', 'sitechorus' ), implode( ', ', $refused ) ),
			array(
				'field' => 'market_page_taxonomies',
				'types' => $refused,
			)
		);
		throw $refusal;
	}

	/**
	 * Error for an invalid value.
	 *
	 * @param string $field Field.
	 * @return ServiceError
	 */
	private function invalid( string $field ): ServiceError {
		return ServiceError::invalid(
			'sitechorus_invalid_setting',
			/* translators: %s: Field name. */
			sprintf( __( 'The value for "%s" is not valid.', 'sitechorus' ), $field ),
			array( 'field' => $field )
		);
	}
}
